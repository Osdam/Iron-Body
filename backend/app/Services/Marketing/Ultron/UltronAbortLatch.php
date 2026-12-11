<?php

namespace App\Services\Marketing\Ultron;

use App\Models\Incident;
use App\Models\UltronAbort;
use App\Services\IronGuard\IncidentRecorder;
use App\Services\Observability\ChannelLog;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * El freno de emergencia, y las dos reglas que lo hacen fiable.
 *
 * REGLA 1 — sólo apaga. Nada de lo que hay aquí puede ENCENDER ULTRON: si el
 * entorno lo tiene apagado, soltar el freno no arranca nada. Por eso puede
 * accionarlo un detector automático sin que eso sea un riesgo: lo peor que
 * puede hacer un fallo de esta clase es dejar el sistema quieto.
 *
 * REGLA 2 — soltarlo es humano. `release()` exige un nombre y no hay ningún
 * camino que lo llame solo. Un freno que se suelta a sí mismo cuando el síntoma
 * deja de verse es un freno que se suelta justo cuando el problema se vuelve
 * intermitente, que es cuando más daño hace.
 *
 * Vive en la base y no en caché a propósito: un `cache:clear` no puede volver a
 * poner en marcha un canario que alguien paró, y los doce workers ven la misma
 * fila sin tener que enterarse de nada.
 *
 * REGLA 3 — si no se puede leer, está echado (H6). {@see engaged()} es la
 * pregunta de todas las puertas, y ante CUALQUIER error de la base responde
 * «parado», deja un ERROR en el registro y abre (o suma a) un incidente de
 * IRON GUARD de una sola clase. Antes fallaba abierto: con la base caída o la
 * tabla sin permisos ULTRON seguía contestando sin freno, al revés que la
 * pausa. Un freno que no se puede comprobar no es un freno suelto.
 */
class UltronAbortLatch
{
    /** La clase del incidente de IRON GUARD cuando el freno no se puede leer (agrupa por clase, no por ocurrencia). */
    public const INCIDENT_KIND = 'ultron.abort.unreadable';

    /**
     * ¿Está parado? Falla CERRADO: si la base no responde, sí.
     */
    public function engaged(): bool
    {
        try {
            return UltronAbort::open()->exists();
        } catch (Throwable $e) {
            $this->reportUnreadable($e);

            return true;
        }
    }

    /**
     * La parada viva, si la hay. Es para enseñarla, accionar y soltar; las
     * puertas preguntan a {@see engaged()}, que falla cerrado.
     */
    public function current(): ?UltronAbort
    {
        try {
            return UltronAbort::open()->latest('id')->first();
        } catch (QueryException $e) {
            /*
             * Solo para enseñar, accionar o soltar: aquí no se decide si ULTRON
             * contesta (eso es {@see engaged()}, que con este mismo error da
             * «parado»). Se deja constancia ruidosa de que el freno no se lee.
             */
            ChannelLog::warning('ultron.abort.unavailable', ['error_class' => class_basename($e)]);

            return null;
        }
    }

    /**
     * Acciona el freno. Idempotente: si ya estaba parado devuelve esa parada y
     * no abre otra, porque dos detectores no son dos incidentes.
     *
     * @param  array<string,mixed>  $evidence  Ids, nunca contenido de conversación.
     */
    public function engage(string $reason, string $by, array $evidence = []): UltronAbort
    {
        app(CanaryAuthorization::class)->requestEmergency('ultron_abort_latch');
        app(CampaignSendAuthorization::class)->requestEmergency('ultron_abort_latch');

        return app(CanaryAuthorization::class)->withEmergencyFence(function () use ($reason, $by, $evidence): UltronAbort {
            app(CanaryAuthorization::class)->revokeAll('ultron_abort_latch');
            if ($vigente = $this->current()) {
                return $vigente;
            }

            $abort = UltronAbort::create([
                'reason' => $reason,
                'engaged_by' => $by,
                'engaged_at' => now(),
                'evidence' => $evidence ?: null,
            ]);

            ChannelLog::warning('ultron.abort.engaged', [
                'abort_id' => $abort->id,
                'reason' => $reason,
                'engaged_by' => $by,
            ]);

            return $abort;
        });
    }

    /**
     * Suelta el freno. Devuelve la parada soltada, o null si no había ninguna.
     *
     * @throws \InvalidArgumentException si nadie firma
     */
    public function release(string $by, ?string $note = null): ?UltronAbort
    {
        $by = trim($by);

        if ($by === '') {
            throw new \InvalidArgumentException('Soltar el freno de ULTRON exige un nombre: no se suelta «automáticamente».');
        }

        $abort = $this->current();

        if ($abort === null) {
            return null;
        }

        $abort->forceFill([
            'released_at' => now(),
            'released_by' => $by,
            'release_note' => $note,
        ])->save();

        ChannelLog::warning('ultron.abort.released', [
            'abort_id' => $abort->id,
            'released_by' => $by,
        ]);

        return $abort;
    }

    /**
     * El ruido de un freno ilegible: un ERROR con la clase del fallo (nunca su
     * mensaje, que puede llevar SQL o el host) y el incidente de IRON GUARD,
     * deduplicado por clase en {@see IncidentRecorder}: mil lecturas fallidas
     * son un incidente con mil ocurrencias. Si tampoco se puede abrir —con la
     * base caída es lo esperable—, queda el ERROR: el freno ya está echado, que
     * es lo que protege, y esto es solo el aviso.
     */
    private function reportUnreadable(Throwable $e): void
    {
        ChannelLog::error('ultron.abort.unreadable', ['error_class' => class_basename($e)]);

        try {
            app(IncidentRecorder::class)->record([
                'source' => 'ultron',
                'kind' => self::INCIDENT_KIND,
                'title' => 'No se pudo leer el freno de ULTRON: queda frenado hasta que se pueda leer',
                'severity' => Incident::SEVERITY_HIGH,
                'evidence' => ['error_class' => class_basename($e)],
            ]);
        } catch (Throwable $incidente) {
            // Tragado a propósito: el ERROR de arriba ya avisa y el freno ya falla cerrado.
            ChannelLog::error('ultron.abort.unreadable_incident_failed', ['error_class' => class_basename($incidente)]);
        }
    }
}
