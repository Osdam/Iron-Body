<?php

use App\Services\Outreach\Run\OutreachConfig;
use App\Services\Outreach\Run\OutreachSendGate;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

// Snapshot puntual, sin red ni escrituras. Ejecutar desde backend/.
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (PHP_SAPI !== 'cli' || DB::getDriverName() !== 'pgsql') {
    throw new RuntimeException('Sonda prevista exclusivamente para CLI y PostgreSQL.');
}
Http::preventStrayRequests();
DB::beginTransaction();
DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
DB::statement("SET LOCAL statement_timeout = '10s'");
try {
    $counts = [];
    foreach (['outreach_runs', 'outreach_decisions', 'outreach_enrollments', 'outreach_jobs', 'outreach_outcomes', 'outreach_brakes', 'ultron_studio_person_bindings', 'ultron_studio_message_templates', 'ultron_studio_strategy_versions'] as $table) {
        $counts[$table] = Schema::hasTable($table) ? DB::table($table)->count() : null;
    }
    $versions = Schema::hasTable('ultron_studio_strategy_versions')
        ? DB::table('ultron_studio_strategy_versions')->whereIn('status', ['CANARY', 'PUBLISHED'])
            ->orderBy('id')->limit(100)->get(['id', 'uuid', 'status', 'content_hash', 'created_at', 'updated_at'])->all()
        : [];
    $publications = Schema::hasTable('ultron_studio_strategy_publications')
        ? DB::table('ultron_studio_strategy_publications')->whereIn('version_id', array_column($versions, 'id'))
            ->whereIn('action', ['publish', 'promote'])->orderBy('id')->get(['version_id', 'action', 'seq', 'created_at'])->all()
        : [];
    $jobs = Schema::hasTable('outreach_jobs')
        ? DB::table('outreach_jobs')->select('mode', 'part', 'channel', 'status')->selectRaw('COUNT(*) AS n')
            ->groupBy('mode', 'part', 'channel', 'status')->orderBy('mode')->orderBy('part')->orderBy('channel')->orderBy('status')->get()->all()
        : [];
    $result = [
        'format' => 'outreach-accelerated-readonly-snapshot/1',
        'observedAtUtc' => now()->utc()->toIso8601String(),
        'readOnly' => true,
        'continuousObservationCertified' => false,
        'readyToSendCertified' => false,
        'configuration' => [
            'enabled' => OutreachConfig::enabled(), 'mode' => OutreachConfig::mode(),
            'scheduler' => OutreachConfig::schedulerEnabled(), 'monitor' => OutreachConfig::monitorEnabled(),
            'whatsappEnabled' => OutreachConfig::whatsappEnabled(), 'dailyCap' => OutreachConfig::whatsappDailyCap(),
            'dailyBudgetMicros' => OutreachConfig::whatsappDailyBudgetMicros(),
            'priceMarketingMicros' => OutreachConfig::whatsappPriceMicros('marketing'),
            'priceUtilityMicros' => OutreachConfig::whatsappPriceMicros('utility'),
            'sendsEnabledInCode' => OutreachSendGate::sendsEnabledInCode(),
            'ownHours' => OutreachConfig::ownHoursRaw(),
            'strictConfirmedCommercialWhatsappConsent' => config('outreach_consents.require_confirmed_whatsapp_commercial', false) !== false,
        ],
        'counts' => $counts,
        'publishedVersions' => $versions,
        'publicationEvents' => $publications,
        'jobsByModePartChannelStatus' => $jobs,
        'notice' => 'Una salida es una observación puntual. No acredita horas de sombra ni aprobación, consentimiento o ausencia de restricciones de Meta.',
    ];
    // preventStrayRequests() impide la red sin depender de PHPUnit, ausente
    // del vendor de producción. Esta sonda solo lee configuración y tablas.
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
} finally {
    DB::rollBack();
}
