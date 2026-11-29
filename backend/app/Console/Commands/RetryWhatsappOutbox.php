<?php

namespace App\Console\Commands;

use App\Models\MarketingMessage;
use App\Services\Marketing\MarketingMessageDispatcher;
use App\Services\Marketing\WhatsappOutboxService;
use App\Services\Observability\ChannelLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Context;
use Throwable;

/**
 * Reintenta los mensajes salientes cuyo fallo era pasajero.
 *
 * Sin esto, un 429 de Meta —que ocurre por diseño cuando se envía rápido—
 * dejaba al prospecto sin respuesta para siempre. Solo entran aquí los que
 * `WhatsappOutboxService` marcó como reintentables y cuya espera ya venció;
 * los definitivos (número sin WhatsApp, ventana de 24 h cerrada) quedan 'dead'
 * porque insistir no los arregla.
 *
 * Un mensaje con `meta_message_id` nunca se reenvía. La misma corrida puede
 * conciliar el recibo local de los nuevos journals comerciales ya aceptados.
 */
class RetryWhatsappOutbox extends Command
{
    protected $signature = 'marketing:retry-outbox
        {--limit= : Máximo por cola: envíos y conciliaciones locales}
        {--dry-run : Lista envíos y recibos pendientes sin enviar ni conciliar}';

    protected $description = 'Reintenta los mensajes de WhatsApp que fallaron por causas transitorias.';

    public function handle(WhatsappOutboxService $outbox, MarketingMessageDispatcher $dispatcher): int
    {
        $limit = (int) ($this->option('limit') ?? config('marketing.outbox.retry_batch', 50));
        $due = $outbox->due(max(1, $limit));
        $receiptsFailed = false;

        if ($this->option('dry-run')) {
            $receipts = $outbox->receiptsDue(max(1, $limit));
        } else {
            try {
                $recovered = $outbox->recoverReceipts(max(1, $limit));
                if ($recovered['considered'] > 0) {
                    ChannelLog::info('outbox.receipt_recovery', $recovered);
                    $this->info(sprintf('Recibos locales · registrados %d · pendientes %d', $recovered['recorded'], $recovered['pending']));
                }
            } catch (Throwable $e) {
                // La conciliación de recibos es un arreglo local: si falla, no
                // puede llevarse por delante el reintento de los 429/5xx de todo
                // el tráfico. No se oculta: queda en el log (solo la clase; el
                // mensaje de la excepción puede traer SQL y datos) y la orden
                // termina con fallo después de reintentar.
                $receiptsFailed = true;
                ChannelLog::error('outbox.receipt_recovery_failed', ['error_class' => class_basename($e)]);
                $this->error(sprintf('Recibos locales · la conciliación falló (%s); los reintentos de envío continúan.', class_basename($e)));
            }
        }

        if ($due->isEmpty() && (! $this->option('dry-run') || $receipts->isEmpty())) {
            $this->info('No hay mensajes pendientes de reintento.');

            return $receiptsFailed ? self::FAILURE : self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            if ($receipts->isNotEmpty()) {
                $this->table(['recibo local pendiente', 'estado'], $receipts->map(fn (MarketingMessage $m) => [$m->id, $m->status])->all());
            }
            $this->table(
                ['id', 'intentos', 'código', 'vencía'],
                $due->map(fn (MarketingMessage $m) => [
                    $m->id, $m->send_attempts, $m->last_error_code ?: '—',
                    $m->next_attempt_at?->diffForHumans(),
                ])->all(),
            );

            return self::SUCCESS;
        }

        $sent = 0;
        $stillFailing = 0;

        foreach ($due as $message) {
            // El hilo original: en el log, el reintento queda cosido al mensaje
            // entrante que provocó esta respuesta hace media hora.
            if (! empty($message->correlation_id)) {
                Context::add('correlation_id', (string) $message->correlation_id);
            }

            $to = $dispatcher->normalizePhone(data_get($message->metadata, 'recipient'));

            if ($to === null) {
                // Sin destinatario utilizable no hay reintento posible. Se cierra
                // en vez de dejarlo dando vueltas por la cola para siempre.
                $message->forceFill([
                    'status' => WhatsappOutboxService::STATUS_DEAD,
                    'last_error_message' => 'recipient_unavailable',
                    'next_attempt_at' => null,
                ])->save();
                $stillFailing++;

                continue;
            }

            $result = $outbox->deliver($message, $to);
            $result['sent'] ? $sent++ : $stillFailing++;
        }

        ChannelLog::info('outbox.retry_run', [
            'considered' => $due->count(),
            'sent' => $sent,
            'still_failing' => $stillFailing,
        ]);

        $this->info(sprintf(
            'Reintentados %d · entregados %d · siguen fallando %d',
            $due->count(), $sent, $stillFailing,
        ));

        return $receiptsFailed ? self::FAILURE : self::SUCCESS;
    }
}
