<?php

namespace App\Console\Commands\Outreach;

use App\Models\Admin;
use App\Services\Outreach\Run\DatedCampaignDraft;
use App\Services\Outreach\Run\DatedCampaignPreparation;
use App\Services\UltronStudio\StudioPersonBindings;
use App\Support\Access\CrmPermission;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Previsualización oficial RO, sin alta de estrategia, contactos o consentimientos. */
final class OutreachCampaignPreparationCommand extends Command
{
    protected $signature = 'outreach:campaign-preparation
        {--by= : Cuenta CRM activa, vinculada y con acceso a estrategias y socios}
        {--campaign-key= : Clave propuesta de campaña, sin inventar su contenido}
        {--on= : Fecha de preparación de campaña YYYY-MM-DD en Bogotá}
        {--plans=15,22 : IDs históricos de planes, no modifica su catálogo vendible}
        {--include-ids : Incluye IDs internos y pagos fuente; guardar sólo en archivo privado}
        {--offer-id= : ID real de la fuente de oferta para preparar su borrador}
        {--draft-input= : JSON privado de decisiones auténticas de estrategia; no activa nada}';

    protected $description = 'Previsualiza una cohorte histórica y fecha sin publicar, planificar trabajos ni enviar.';

    public function handle(DatedCampaignPreparation $preparation): int
    {
        if (! DatedCampaignPreparation::enabled()) {
            $this->line(json_encode(['enabled' => false, 'read_only' => true, 'operational_strategy' => false, 'reason' => 'campaign_preparation_disabled'], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $cacheDriver = config('cache.default');
        config(['cache.default' => 'array']);
        $initial = DB::transactionLevel();
        $started = false;
        try {
            if (DB::getDriverName() === 'pgsql' && $initial !== 0) {
                throw new InvalidArgumentException('campaign_read_only_transaction_required');
            }
            DB::beginTransaction();
            $started = true;
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                DB::statement("SET LOCAL statement_timeout='30s'");
            }
            $by = $this->option('by');
            $admin = is_string($by) && ctype_digit($by) ? Admin::find((int) $by) : null;
            if (! $admin || ! $admin->isActive() || ! CrmPermission::allows($admin, 'ultron.strategies_edit')
                || ! CrmPermission::allows($admin, 'members.view') || StudioPersonBindings::personOf((int) $admin->id) === null) {
                throw new InvalidArgumentException('campaign_preparation_actor_denied');
            }
            $raw = (string) $this->option('plans');
            if (! preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*){0,49}$/D', $raw)) {
                throw new InvalidArgumentException('historical_plan_ids_invalid');
            }
            $ids = array_map('intval', explode(',', $raw));
            $result = $preparation->preview((string) $this->option('campaign-key'), (string) $this->option('on'), $ids, now()->toDateTimeImmutable());
            $result['generated_at_utc'] = now()->utc()->toIso8601String();
            if ($this->option('offer-id') !== null || $this->option('draft-input') !== null) {
                $offerId = $this->option('offer-id');
                if ($offerId !== null && (! is_string($offerId) || ! ctype_digit($offerId) || (int) $offerId < 1)) {
                    throw new InvalidArgumentException('campaign_offer_id_invalid');
                }
                $path = $this->option('draft-input');
                $choices = [];
                if ($path !== null) {
                    if (! is_string($path) || ! is_file($path) || is_link($path) || realpath($path) !== $path || filesize($path) > 32768 || (fileperms($path) & 0007) !== 0) {
                        throw new InvalidArgumentException('campaign_draft_private_input_required');
                    }
                    $choices = json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                    if (! is_array($choices) || array_is_list($choices)) {
                        throw new InvalidArgumentException('campaign_draft_input_invalid');
                    }
                }
                $result['strategy_draft'] = app(DatedCampaignDraft::class)->prepare($offerId === null ? null : (int) $offerId, $choices);
            }
            if (! $this->option('include-ids')) {
                unset($result['history']['subjects']);
            }
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (InvalidArgumentException $e) {
            $this->error('NO SE PREPARA: '.$e->getMessage());

            return 2;
        } catch (Throwable) {
            $this->error('NO SE PREPARA: campaign_preparation_unverifiable; conservar evidencia privada y revisar.');

            return 1;
        } finally {
            config(['cache.default' => $cacheDriver]);
            if ($started && DB::transactionLevel() > $initial) {
                DB::rollBack();
            }
        }
    }
}
