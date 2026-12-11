<?php

namespace App\Console\Commands\Outreach;

use App\Models\Admin;
use App\Services\Outreach\Run\Canary\CanaryAuthorization;
use App\Services\Outreach\Run\Canary\CanaryAuthorizationDenied;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Throwable;

/** Procedimiento oficial, sin bandera de apertura ni envío. No acepta teléfonos o destinatarios arbitrarios. */
final class OutreachCanaryAuthorizationCommand extends Command
{
    protected $signature = 'outreach:canary-authorization
        {action : status|prepare|approve|revoke}
        {--by= : ID de cuenta CRM auténtica con permiso y persona verificada}
        {--uuid= : autorización que se aprueba o revoca}
        {--request= : UUID idempotente de la preparación}
        {--expires-at= : fecha UTC RFC3339 dentro de la ventana del ejercicio}
        {--evidence= : fichero JSON privado con referencias y confirmaciones auténticas}
        {--reason=operator_stop : código de la revocación}';

    protected $description = 'Prepara, aprueba o revoca el permiso canario cerrado; no abre Gate, cambia modos ni envía mensajes.';

    public function handle(CanaryAuthorization $authority): int
    {
        try {
            $action = (string) $this->argument('action');
            if ($action === 'status') {
                $result = $authority->status();
            } else {
                $by = $this->option('by');
                if (! is_string($by) || ! ctype_digit($by) || ! ($admin = Admin::find((int) $by))) {
                    throw new CanaryAuthorizationDenied('canary_actor_required');
                }
                $result = match ($action) {
                    'prepare' => $authority->prepare($admin, $this->expires(), $this->evidence(), (string) $this->option('request')),
                    'approve' => $authority->approve((string) $this->option('uuid'), $admin, $this->evidence()),
                    'revoke' => ['revoked' => $authority->revoke((string) $this->option('uuid'), $admin, (string) $this->option('reason'))],
                    default => throw new CanaryAuthorizationDenied('canary_action_invalid'),
                };
            }
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (CanaryAuthorizationDenied $e) {
            $this->error('NO SE APLICA: '.$e->reason);

            return 2;
        } catch (Throwable) {
            $this->error('NO SE APLICA: canary_operation_unverifiable; conservar evidencia privada y revisar.');

            return 1;
        }
    }

    private function expires(): DateTimeImmutable
    {
        $value = $this->option('expires-at');
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|\+00:00)$/D', $value)) {
            throw new CanaryAuthorizationDenied('canary_expiry_invalid');
        }
        $at = new DateTimeImmutable($value);
        if ($at->format('Y-m-d\TH:i:s') !== substr($value, 0, 19)) {
            throw new CanaryAuthorizationDenied('canary_expiry_invalid');
        }

        return $at;
    }

    private function evidence(): array
    {
        $path = $this->option('evidence');
        if (! is_string($path) || ! is_file($path) || is_link($path) || realpath($path) !== $path || filesize($path) > 16384 || (fileperms($path) & 0007) !== 0) {
            throw new CanaryAuthorizationDenied('canary_private_evidence_required');
        }
        $evidence = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($evidence) || array_is_list($evidence)) {
            throw new CanaryAuthorizationDenied('canary_evidence_invalid');
        }

        return $evidence;
    }
}
