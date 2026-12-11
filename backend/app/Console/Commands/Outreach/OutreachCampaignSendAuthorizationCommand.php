<?php

namespace App\Console\Commands\Outreach;

use App\Models\Admin;
use App\Services\Outreach\Run\Campaigns\CampaignSendAuthorization;
use App\Services\Outreach\Run\Campaigns\CampaignSendDenied;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Throwable;

/** Aprobación de ENVÍO independiente: ningún mandato abre Gate/modo/canales ni entrega un mensaje. */
final class OutreachCampaignSendAuthorizationCommand extends Command
{
    protected $signature = 'outreach:campaign-send-authorization
        {action : status|prepare|approve|revoke}
        {--by= : Cuenta auténtica con persona verificada}
        {--offer-id= : PK de fuente aprobada por procedimiento oficial}
        {--part= : canary|general}
        {--members= : IDs canónicos separados por coma, sin teléfonos}
        {--daily-cap= : Cupo diario aprobado}
        {--budget-micros= : Presupuesto base USD en enteros de millonésima}
        {--expires-at= : Caducidad UTC RFC3339}
        {--request= : UUID de preparación idempotente}
        {--uuid= : Autorización existente}
        {--evidence= : JSON privado con referencias auténticas}
        {--reason= : Motivo auténtico de revocación}';

    protected $description = 'Prepara/revisa permiso separado de envío TOTAL ACCESS. Nace OFF y no activa ni envía.';

    public function handle(CampaignSendAuthorization $authority): int
    {
        try {
            $action = (string) $this->argument('action');
            if ($action === 'status') {
                $result = $authority->status();
            } else {
                $id = $this->option('by');
                if (! is_string($id) || ! ctype_digit($id) || ! ($actor = Admin::find((int) $id))) {
                    throw new CampaignSendDenied('campaign_actor_required');
                }
                $result = match ($action) {
                    'prepare' => $authority->prepare($actor, $this->integer('offer-id'), (string) $this->option('part'), $this->members(), $this->integer('daily-cap'), $this->integer('budget-micros'), $this->expires(), (string) $this->option('request'), $this->evidence()),
                    'approve' => $authority->approve($actor, (string) $this->option('uuid'), $this->evidence()),
                    'revoke' => ['revoked' => $authority->revoke($actor, (string) $this->option('uuid'), (string) $this->option('reason'))],
                    default => throw new CampaignSendDenied('campaign_action_invalid'),
                };
            }
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (CampaignSendDenied $e) {
            $this->error('NO SE APLICA: '.$e->reason);

            return 2;
        } catch (Throwable) {
            $this->error('NO SE APLICA: campaign_operation_unverifiable; conservar evidencia privada y revisar.');

            return 1;
        }
    }

    private function integer(string $name): int
    {
        $v = $this->option($name);
        if (! is_string($v) || ! ctype_digit($v) || strlen($v) > 9 || (int) $v < 1) {
            throw new CampaignSendDenied('campaign_integer_required');
        }

        return (int) $v;
    }

    private function members(): array
    {
        $v = $this->option('members');
        if (! is_string($v) || ! preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*){2,55}$/D', $v)) {
            throw new CampaignSendDenied('campaign_member_ids_required');
        }
        $ids = array_map('intval', explode(',', $v));
        if (count(array_unique($ids)) !== count($ids)) {
            throw new CampaignSendDenied('campaign_duplicate_member');
        }

        return $ids;
    }

    private function expires(): DateTimeImmutable
    {
        $v = $this->option('expires-at');
        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|\+00:00)$/D', $v)) {
            throw new CampaignSendDenied('campaign_utc_required');
        }
        $at = new DateTimeImmutable($v);
        if ($at->format('Y-m-d\TH:i:s') !== substr($v, 0, 19)) {
            throw new CampaignSendDenied('campaign_utc_invalid');
        }

        return $at;
    }

    private function evidence(): array
    {
        $p = $this->option('evidence');
        if (! is_string($p) || realpath($p) !== $p || ! is_file($p) || is_link($p) || filesize($p) > 32768 || (fileperms($p) & 0007) !== 0) {
            throw new CampaignSendDenied('campaign_private_evidence_required');
        }
        $a = json_decode(file_get_contents($p), true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($a) || array_is_list($a)) {
            throw new CampaignSendDenied('campaign_evidence_invalid');
        }

        return $a;
    }
}
