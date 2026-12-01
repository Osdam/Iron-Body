<?php

namespace Tests\Feature\Marketing;

use App\Models\Admin;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\UltronCanarySlot;
use App\Services\Marketing\Ultron\Operations\CanarySlots;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * LA RESERVA DE PLAZAS bajo carrera REAL (contrato 01-12-2026, §5.1): procesos del sistema operativo distintos, cada
 * uno con su sesión de PostgreSQL y su caché (el cerrojo de la conversación de cada uno no ve al de los demás: aquí
 * solo protegen la base, el cerrojo consultivo y los índices parciales).
 *
 * La barrera: la prueba retiene el cerrojo consultivo de la reserva (de sesión) hasta ver en `pg_locks` a TODOS los
 * trabajadores esperándolo, y entonces lo suelta. Así se garantiza que compiten de verdad, no en fila.
 *
 * Solo en PostgreSQL desechable (`ultron_ops_*` en 127.0.0.1). En SQLite no hay dos sesiones: se omite.
 */
class UltronCanarySlotsPostgresConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as private migrateDisposableDatabase;
    }

    public function runDatabaseMigrations(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }
        $db = config('database.connections.pgsql');
        $this->assertSame('127.0.0.1', $db['host']);
        $this->assertStringStartsWith('ultron_ops_', $db['database']);
        $this->migrateDisposableDatabase();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'pgsql') {
            $this->markTestSkipped('Requiere un PostgreSQL local y desechable (ultron_ops_*) y varias sesiones confirmadas.');
        }
        DB::table('marketing_agent_settings')->where('id', 1)->update(['scope' => 'canary', 'general_activated_at' => null]);
    }

    private function conversacion(string $telefono): MarketingConversation
    {
        $lead = MarketingLead::create(['channel' => 'whatsapp', 'source' => 'inbound', 'phone' => $telefono,
            'meta_user_id' => '57'.$telefono, 'name' => 'Sintético '.$telefono, 'status' => MarketingLead::STATUS_NEW]);

        return MarketingConversation::create(['lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open',
            'ai_enabled' => true, 'human_takeover' => false, 'last_inbound_at' => now()]);
    }

    /**
     * Lanza un trabajador por conversación, todos a la vez contra la barrera, y devuelve lo que contestó cada uno.
     *
     * @param  list<int>  $conversaciones
     * @return list<array<string,mixed>>
     */
    private function carrera(array $conversaciones): array
    {
        $admin = Admin::create(['name' => 'Carrera', 'email' => 'carrera-'.uniqid().'@ironbody.test', 'password' => 'secret-password',
            'role' => Admin::ROLE_SUPER_ADMIN, 'status' => 'active']);
        $folder = storage_path('test-results/ultron-ops-b-slots-race-'.Str::uuid());
        mkdir($folder, 0700, true);
        $db = config('database.connections.pgsql');
        $env = ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'APP_DEBUG' => 'false',
            'APP_CONFIG_CACHE' => $folder.'/no-cached-config.php', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '',
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $db['port'], 'DB_DATABASE' => $db['database'],
            'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => (string) ($db['password'] ?? ''),
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null'];

        // La barrera: la reserva queda retenida por ESTA sesión hasta que todos esperen.
        DB::select('SELECT pg_advisory_lock(?)', [CanarySlots::RESERVATION_LOCK_KEY]);
        $procesos = [];
        try {
            foreach ($conversaciones as $id) {
                $p = new Process([PHP_BINARY, base_path('tests/fixtures/marketing/canary-slots-concurrency-worker.php'),
                    (string) $id, (string) $admin->id, (string) Str::uuid(), $folder], base_path(), $env, timeout: 30);
                $p->start();
                $procesos[] = $p;
            }
            $limite = microtime(true) + 20;
            while (count(glob($folder.'/ready-*') ?: []) < count($procesos) && microtime(true) < $limite) {
                usleep(10000);
            }
            $this->assertCount(count($procesos), glob($folder.'/ready-*') ?: [], 'todos los trabajadores arrancaron');
            touch($folder.'/go');
            $esperando = 0;
            while (microtime(true) < $limite) {
                $esperando = (int) DB::selectOne("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND NOT granted")->n;
                if ($esperando >= count($procesos)) {
                    break;
                }
                usleep(10000);
            }
            $this->assertSame(count($procesos), $esperando, 'todos compiten a la vez por la reserva');
        } finally {
            DB::select('SELECT pg_advisory_unlock(?)', [CanarySlots::RESERVATION_LOCK_KEY]);
        }

        $salidas = [];
        foreach ($procesos as $p) {
            $p->wait();
            $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());
            $salidas[] = json_decode(trim($p->getOutput()), true, 512, JSON_THROW_ON_ERROR);
        }
        $this->assertCount(count($procesos), array_unique(array_column($salidas, 'backendPid')), 'una sesión de PostgreSQL por trabajador');
        file_put_contents($folder.'/result.json', json_encode($salidas, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $salidas;
    }

    public function test_la_ultima_plaza_es_de_uno_solo_y_nunca_se_pasa_la_capacidad(): void
    {
        DB::table('marketing_agent_settings')->where('id', 1)->update(['canary_capacity' => 3]);
        foreach ([1, 2] as $no) {
            $c = $this->conversacion('300000020'.$no);
            UltronCanarySlot::query()->create(['uuid' => (string) Str::uuid(), 'slot_no' => $no, 'conversation_id' => $c->id, 'lead_id' => $c->lead_id,
                'origin' => 'manual', 'pinned' => false, 'assigned_by_type' => 'system', 'assigned_at' => now(), 'reason' => 'previa']);
        }
        $candidatas = [];
        foreach (range(1, 8) as $i) {
            $candidatas[] = (int) $this->conversacion('31000002'.str_pad((string) $i, 2, '0', STR_PAD_LEFT))->id;
        }

        $salidas = $this->carrera($candidatas);

        $ganadoras = array_values(array_filter($salidas, fn (array $s) => $s['ok'] === true));
        $this->assertCount(1, $ganadoras, json_encode($salidas));
        $this->assertSame(3, $ganadoras[0]['slot_no'], 'la plaza libre más baja');
        foreach (array_filter($salidas, fn (array $s) => $s['ok'] !== true) as $s) {
            $this->assertSame('slot_not_eligible', $s['code']);
            $this->assertSame(['capacity_full'], $s['blockers']);
        }
        $this->assertSame(3, UltronCanarySlot::query()->active()->count(), 'nunca más ocupadas que la capacidad');
        $this->assertSame(1, (int) DB::table('ultron_operation_events')->where('event', 'slot.assigned')->count());
    }

    public function test_la_misma_conversacion_a_la_vez_recibe_una_sola_plaza(): void
    {
        DB::table('marketing_agent_settings')->where('id', 1)->update(['canary_capacity' => 5]);
        $c = $this->conversacion('3200000300');

        $salidas = $this->carrera(array_fill(0, 6, (int) $c->id));

        $ganadoras = array_values(array_filter($salidas, fn (array $s) => $s['ok'] === true));
        $this->assertCount(1, $ganadoras, json_encode($salidas));
        foreach (array_filter($salidas, fn (array $s) => $s['ok'] !== true) as $s) {
            $this->assertSame(['already_assigned'], $s['blockers']);
        }
        $this->assertSame(1, UltronCanarySlot::query()->active()->where('conversation_id', $c->id)->count());
        $this->assertSame(1, UltronCanarySlot::query()->count());
    }
}
