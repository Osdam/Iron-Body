<?php

namespace Tests\Feature\Marketing;

use App\Models\Admin;
use App\Models\Incident;
use App\Models\MarketingAutomationEvent;
use App\Models\MarketingConversation;
use App\Models\MarketingLead;
use App\Models\MarketingMessage;
use App\Models\UltronCanarySlot;
use App\Models\UltronOperationEvent;
use App\Services\Marketing\Ultron\ScopeDecision;
use App\Services\Marketing\Ultron\UltronAbortLatch;
use App\Services\Marketing\Ultron\UltronScope;
use Carbon\CarbonInterface;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use ReflectionProperty;
use Tests\TestCase;

/**
 * El único criterio de alcance de ULTRON (Centro de Operaciones, 01-12-2026): precedencia, plazas, la variable vacía
 * que nunca autoriza, el fallo cerrado, las exclusiones del modo General, la no retroactividad, el presupuesto y la
 * migración de transición de la conversación canaria a la plaza 1.
 */
class UltronScopeTest extends TestCase
{
    use RefreshDatabase;

    private int $telefono = 3000000001;

    protected function setUp(): void
    {
        parent::setUp();
        config(['marketing.ultron.enabled' => true]);
    }

    private function scope(): UltronScope
    {
        return app(UltronScope::class);
    }

    private function conversacion(array $extra = []): MarketingConversation
    {
        $telefono = (string) $this->telefono++;
        $lead = MarketingLead::create([
            'channel' => 'whatsapp', 'source' => 'inbound', 'phone' => $telefono, 'meta_user_id' => '57'.$telefono,
            'name' => 'Prospecto', 'status' => MarketingLead::STATUS_NEW,
        ]);

        return MarketingConversation::create(array_merge([
            'lead_id' => $lead->id, 'channel' => 'whatsapp', 'status' => 'open', 'ai_enabled' => true, 'human_takeover' => false,
        ], $extra));
    }

    private function entrante(MarketingConversation $c, ?CarbonInterface $creado = null, ?array $metadata = null): MarketingMessage
    {
        $m = MarketingMessage::create(array_filter([
            'conversation_id' => $c->id, 'direction' => MarketingMessage::DIRECTION_INBOUND,
            'sender_type' => MarketingMessage::SENDER_LEAD, 'body' => 'hola', 'meta_message_id' => 'wamid.'.uniqid(), 'status' => 'received',
            'metadata' => $metadata,
        ], fn ($v) => $v !== null));
        if ($creado !== null) {
            $m->forceFill(['created_at' => $creado])->save();
        }

        return $m->refresh();
    }

    private function ajustes(array $valores): void
    {
        DB::table('marketing_agent_settings')->where('id', 1)->update($valores);
    }

    public function test_el_estado_por_defecto_de_las_pruebas_es_general_explicito(): void
    {
        $c = $this->conversacion();
        $d = $this->scope()->authorizes($c);

        $this->assertTrue($d->allowed);
        $this->assertSame(UltronScope::REASON_ADMITTED_GENERAL, $d->reason);
        $this->assertSame(ScopeDecision::MODE_GENERAL, $d->mode);
        $this->assertSame(ScopeDecision::PART_REST, $d->part);
        $this->assertSame(ScopeDecision::MODE_GENERAL, $this->scope()->effectiveMode());
    }

    public function test_en_canarios_solo_la_conversacion_con_plaza(): void
    {
        $c1 = $this->conversacion();
        $c2 = $this->conversacion();
        $plaza = $this->ultronSoloCanaria($c1);

        $d1 = $this->scope()->authorizes($c1);
        $this->assertTrue($d1->allowed);
        $this->assertSame(UltronScope::REASON_ADMITTED_SLOT, $d1->reason);
        $this->assertSame((int) $plaza->id, $d1->slotId);
        $this->assertSame(ScopeDecision::PART_CANARY, $d1->part);

        $d2 = $this->scope()->authorizes($c2);
        $this->assertFalse($d2->allowed);
        $this->assertSame('not_canary_conversation', $d2->reason);
        $this->assertNull($this->scope()->membership($c2));
    }

    public function test_canarios_sin_plazas_no_autoriza_a_nadie(): void
    {
        $c = $this->conversacion();
        $this->ultronSinAlcance();

        $this->assertFalse($this->scope()->authorizes($c)->allowed);
        $this->assertFalse($this->scope()->admitsTurn($c, $this->entrante($c))->allowed);
    }

    public function test_la_variable_de_la_canaria_no_se_lee_y_vacia_nunca_autoriza(): void
    {
        $c1 = $this->conversacion();
        $c2 = $this->conversacion();
        $this->ultronSoloCanaria($c1);

        config(['marketing.ultron.canary_conversation_id' => $c2->id]);
        $this->assertFalse($this->scope()->authorizes($c2)->allowed, 'la variable no da alcance');
        $this->assertTrue($this->scope()->authorizes($c1)->allowed, 'la plaza sí');

        $this->ultronSinAlcance();
        config(['marketing.ultron.canary_conversation_id' => null]);
        $this->assertFalse($this->scope()->authorizes($c1)->allowed, 'vacía no es «todos»');
        $this->assertFalse($this->scope()->authorizes($c2)->allowed, 'vacía no es «todos»');
    }

    public function test_precedencia_techo_freno_pausa(): void
    {
        $c = $this->conversacion();
        app(UltronAbortLatch::class)->engage('prueba', 'Tester');
        $this->ajustes(['paused' => true]);

        config(['marketing.ultron.enabled' => false]);
        $this->assertSame('ultron_disabled', $this->scope()->authorizes($c)->reason);

        config(['marketing.ultron.enabled' => true]);
        $this->assertSame('ultron_aborted', $this->scope()->authorizes($c)->reason);
        $this->assertSame(ScopeDecision::MODE_BRAKE, $this->scope()->effectiveMode());

        app(UltronAbortLatch::class)->release('Tester', 'fin de la prueba');
        $this->assertSame('agent_paused', $this->scope()->authorizes($c)->reason);
        $this->assertSame(ScopeDecision::MODE_OFF, $this->scope()->effectiveMode());
    }

    public function test_plaza_suspendida_deniega_y_no_tiene_pertenencia(): void
    {
        $c = $this->conversacion();
        $plaza = $this->ultronSoloCanaria($c);
        $plaza->forceFill(['suspended_at' => now(), 'suspend_reason' => 'silent_turn'])->save();

        $this->assertSame(UltronScope::REASON_SLOT_SUSPENDED, $this->scope()->authorizes($c)->reason);
        $this->assertSame(UltronScope::REASON_SLOT_SUSPENDED, $this->scope()->admitsTurn($c, $this->entrante($c))->reason);
        $this->assertNull($this->scope()->membership($c));
    }

    public function test_la_pertenencia_no_mira_el_freno_ni_la_pausa(): void
    {
        $c = $this->conversacion();
        $this->ultronSoloCanaria($c);
        app(UltronAbortLatch::class)->engage('prueba', 'Tester');
        $this->ajustes(['paused' => true]);

        $this->assertSame(ScopeDecision::PART_CANARY, $this->scope()->membership($c));
        $this->assertFalse($this->scope()->authorizes($c)->allowed);
    }

    public function test_sin_estado_legible_deniega(): void
    {
        $c = $this->conversacion();
        DB::table('marketing_agent_settings')->delete();

        $this->assertFalse($this->scope()->authorizes($c)->allowed);
        $this->assertSame(UltronScope::REASON_UNAVAILABLE, $this->scope()->authorizes($c)->reason);
        $this->assertFalse($this->scope()->admitsTurn($c, $this->entrante($c))->allowed);
        $this->assertNull($this->scope()->membership($c));
    }

    public function test_el_general_no_compite_con_la_atencion_humana(): void
    {
        $this->ajustes(['human_cooldown_minutes' => 60]);
        $admin = Admin::create(['name' => 'Asesor', 'email' => 'asesor-'.uniqid().'@ironbody.test', 'password' => 'secret-password', 'role' => Admin::ROLE_SUPER_ADMIN, 'status' => 'active']);

        $relevo = $this->conversacion(['human_takeover' => true, 'human_takeover_source' => 'system']);
        $asignada = $this->conversacion(['assigned_to_admin_id' => $admin->id]);
        $revision = $this->conversacion(['staff_review_pending' => true]);
        $humano = $this->conversacion();
        MarketingMessage::create([
            'conversation_id' => $humano->id, 'direction' => MarketingMessage::DIRECTION_OUTBOUND,
            'sender_type' => MarketingMessage::SENDER_HUMAN, 'body' => 'le atiende una persona', 'status' => 'sent',
        ]);
        $libre = $this->conversacion();

        $this->assertSame('human_takeover', $this->scope()->admitsTurn($relevo, $this->entrante($relevo))->reason);
        $this->assertSame('assigned_to_human', $this->scope()->admitsTurn($asignada, $this->entrante($asignada))->reason);
        $this->assertSame('staff_review_pending', $this->scope()->admitsTurn($revision, $this->entrante($revision))->reason);
        $this->assertSame('recent_human_intervention', $this->scope()->admitsTurn($humano, $this->entrante($humano))->reason);
        $this->assertTrue($this->scope()->admitsTurn($libre, $this->entrante($libre))->allowed);

        // Autorizar el ENVÍO no aplica las exclusiones de admisión: el aviso de derivación debe poder salir.
        $this->assertTrue($this->scope()->authorizes($revision)->allowed);
    }

    public function test_el_general_no_es_retroactivo(): void
    {
        $c = $this->conversacion();
        $this->ajustes(['general_activated_at' => now()->subHours(2), 'general_recency_minutes' => 15]);

        $antes = $this->entrante($c, now()->subHours(3));
        $this->assertSame('before_general_activation', $this->scope()->admitsTurn($c, $antes)->reason);

        $viejo = $this->entrante($c, now()->subMinutes(30));
        $this->assertSame('stale_inbound', $this->scope()->admitsTurn($c, $viejo)->reason);

        $nuevo = $this->entrante($c);
        $this->assertTrue($this->scope()->admitsTurn($c, $nuevo)->allowed);
    }

    public function test_el_general_sin_presupuesto_o_agotado_no_admite(): void
    {
        $c = $this->conversacion();
        $this->ajustes(['general_budget_turns_per_hour' => null]);
        $this->assertSame('general_budget_unset', $this->scope()->admitsTurn($c, $this->entrante($c))->reason);

        $this->ajustes(['general_budget_turns_per_hour' => 1, 'general_budget_turns_per_day' => 100]);
        $m = $this->entrante($c);
        DB::table('marketing_automation_events')->insert([
            'event_type' => MarketingAutomationEvent::TYPE_MESSAGE_RECEIVED, 'lead_id' => $c->lead_id, 'conversation_id' => $c->id,
            'message_id' => $m->id, 'payload_json' => '{}', 'status' => 'sent', 'idempotency_key' => 'k-'.uniqid(), 'attempts' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame('general_budget_exhausted', $this->scope()->admitsTurn($c, $this->entrante($c))->reason);
    }

    public function test_en_canarios_sin_plaza_y_con_la_automatica_apagada_no_admite(): void
    {
        $c = $this->conversacion();
        $this->ultronSinAlcance();
        $this->ajustes(['canary_auto_assign' => false]);

        $this->assertSame('not_canary_conversation', $this->scope()->admitsTurn($c, $this->entrante($c))->reason);
        $this->assertSame(0, UltronCanarySlot::query()->active()->count());
    }

    public function test_la_migracion_de_transicion_convierte_la_canaria_en_la_plaza_1_sin_ampliar(): void
    {
        $c = $this->conversacion();
        DB::table('ultron_canary_slots')->delete();
        $migracion = require database_path('migrations/2026_12_01_100005_seed_ultron_canary_slot_from_env.php');

        config(['marketing.ultron.canary_conversation_id' => null]);
        $migracion->up();
        $this->assertSame(0, UltronCanarySlot::query()->count(), 'vacía: ninguna plaza');
        $this->assertSame('canary', DB::table('marketing_agent_settings')->where('id', 1)->value('scope'), 'vacía: nunca General');

        config(['marketing.ultron.canary_conversation_id' => $c->id]);
        $migracion->up();
        $plaza = UltronCanarySlot::query()->active()->sole();
        $this->assertSame((int) $c->id, (int) $plaza->conversation_id);
        $this->assertSame(1, $plaza->slot_no);
        $this->assertTrue($plaza->pinned);
        $this->assertSame(UltronCanarySlot::ORIGIN_MIGRATED, $plaza->origin);
        $this->assertSame(ScopeDecision::MODE_CANARY, $this->scope()->effectiveMode());
        $this->assertFalse($this->scope()->authorizes($this->conversacion())->allowed, 'no amplía el alcance');
    }

    // ── R1 · la antigüedad es la de la persona, no la del job ───────────────

    /** Con la cola atascada, `created_at` es de ahora aunque la persona escribiera hace horas: manda la marca de Meta. */
    public function test_la_antiguedad_del_entrante_es_cuando_escribio_la_persona(): void
    {
        $c = $this->conversacion();
        $this->ajustes(['general_activated_at' => now()->subHours(3), 'general_recency_minutes' => 15]);
        $hace = fn (int $minutos): array => ['timestamp' => (string) now()->subMinutes($minutos)->getTimestamp()];

        $atascado = $this->entrante($c, null, $hace(120));
        $this->assertTrue($atascado->created_at->gt(now()->subMinute()), 'el job lo guardó ahora');
        $this->assertSame('stale_inbound', $this->scope()->admitsTurn($c, $atascado)->reason);

        $this->assertSame('before_general_activation', $this->scope()->admitsTurn($c, $this->entrante($c, null, $hace(240)))->reason);

        // Sin marca, no numérica, no positiva o en el futuro: se ignora y manda `created_at`.
        foreach ([null, ['timestamp' => 'ayer'], ['timestamp' => '0'], ['timestamp' => (string) now()->addHour()->getTimestamp()]] as $meta) {
            $this->assertTrue($this->scope()->admitsTurn($c, $this->entrante($c, null, $meta))->allowed, (string) json_encode($meta));
        }
        $this->assertTrue($this->scope()->admitsTurn($c, $this->entrante($c, null, $hace(1)))->allowed, 'una marca reciente');
    }

    public function test_la_admision_automatica_no_abre_plaza_con_un_entrante_viejo_guardado_tarde(): void
    {
        $c = $this->conversacion(['last_inbound_at' => now()]);
        $this->ultronSinAlcance();
        $this->ajustes(['canary_auto_assign' => true, 'canary_capacity' => 5]);

        $atascado = $this->entrante($c, null, ['timestamp' => (string) now()->subHours(2)->getTimestamp()]);
        $this->assertSame('not_canary_conversation', $this->scope()->admitsTurn($c->fresh(['lead']), $atascado)->reason);
        $this->assertSame(0, UltronCanarySlot::query()->active()->count());
        $this->assertSame('stale_inbound', UltronOperationEvent::query()->where('event', 'slot.auto_rejected')->where('conversation_id', $c->id)->value('reason'));

        // El mismo caso con un entrante recién escrito sí abre plaza: el rechazo era por la marca.
        $this->assertTrue($this->scope()->admitsTurn($c->fresh(['lead']), $this->entrante($c))->allowed);
        $this->assertSame(1, UltronCanarySlot::query()->active()->where('conversation_id', $c->id)->count());
    }

    // ── R2 · la atención humana manda también con plaza (D5/C.3) ────────────

    public function test_con_plaza_la_atencion_humana_deniega_el_turno_pero_no_el_envio(): void
    {
        $this->ajustes(['human_cooldown_minutes' => 60]);
        $admin = Admin::create(['name' => 'Asesor', 'email' => 'asesor-'.uniqid().'@ironbody.test', 'password' => 'secret-password', 'role' => Admin::ROLE_SUPER_ADMIN, 'status' => 'active']);

        $casos = [
            'human_takeover' => ['human_takeover' => true, 'human_takeover_source' => 'system'],
            'assigned_to_human' => ['assigned_to_admin_id' => $admin->id],
            'recent_human_intervention' => [],
        ];
        foreach ($casos as $motivo => $extra) {
            $c = $this->conversacion($extra);
            $this->ultronSoloCanaria($c);
            if ($motivo === 'recent_human_intervention') {
                MarketingMessage::create([
                    'conversation_id' => $c->id, 'direction' => MarketingMessage::DIRECTION_OUTBOUND,
                    'sender_type' => MarketingMessage::SENDER_HUMAN, 'body' => 'le atiende una persona', 'status' => 'sent',
                ]);
            }

            $d = $this->scope()->admitsTurn($c, $this->entrante($c));
            $this->assertSame([false, $motivo, ScopeDecision::MODE_CANARY], [$d->allowed, $d->reason, $d->mode], $motivo);
            $this->assertTrue($this->scope()->authorizes($c)->allowed, $motivo.': authorizes() no cambia (el aviso de derivación sale)');
        }
    }

    public function test_con_plaza_la_revision_pendiente_solo_deniega_en_las_plazas_automaticas(): void
    {
        foreach ([UltronCanarySlot::ORIGIN_MANUAL => true, UltronCanarySlot::ORIGIN_MIGRATED => true, UltronCanarySlot::ORIGIN_AUTO => false] as $origen => $atiende) {
            $c = $this->conversacion(['staff_review_pending' => true]);
            $this->ultronSoloCanaria($c)->forceFill(['origin' => $origen])->save();

            $d = $this->scope()->admitsTurn($c, $this->entrante($c));
            $this->assertSame($atiende ? [true, UltronScope::REASON_ADMITTED_SLOT] : [false, 'staff_review_pending'], [$d->allowed, $d->reason], $origen);
        }
    }

    /** Paridad: la canaria de hoy (#991), plaza `migrated` fijada y sin actividad humana, sigue admitida. */
    public function test_paridad_una_plaza_migrada_fijada_sin_actividad_humana_sigue_admitida(): void
    {
        $this->ajustes(['human_cooldown_minutes' => 1440]);
        $c = $this->conversacion();
        $plaza = $this->ultronSoloCanaria($c, pinned: true);
        $plaza->forceFill(['origin' => UltronCanarySlot::ORIGIN_MIGRATED])->save();
        MarketingMessage::create([
            'conversation_id' => $c->id, 'direction' => MarketingMessage::DIRECTION_OUTBOUND,
            'sender_type' => MarketingMessage::SENDER_AI, 'body' => 'respuesta de ULTRON', 'status' => 'sent',
        ]);

        $d = $this->scope()->admitsTurn($c, $this->entrante($c));
        $this->assertSame([true, UltronScope::REASON_ADMITTED_SLOT, (int) $plaza->id, ScopeDecision::PART_CANARY], [$d->allowed, $d->reason, $d->slotId, $d->part]);
    }

    // ── R5 · un alcance ilegible no es silencioso ───────────────────────────

    public function test_un_alcance_ilegible_deja_un_error_por_minuto_y_sitio_y_un_incidente_y_sigue_cerrado(): void
    {
        Log::spy();
        $c = $this->conversacion();
        $m = $this->entrante($c);
        $caida = true;
        DB::connection()->beforeExecuting(static function (string $sql, array $bindings, $conexion) use (&$caida): void {
            if ($caida && str_contains($sql, 'ultron_canary_slots')) {
                $pdo = new PDOException('SQLSTATE[08006]: could not connect to server');
                (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, '08006');

                throw new QueryException($conexion->getName(), $sql, $bindings, $pdo);
            }
        });
        $errores = fn (string $sitio) => fn (string $evento, array $contexto = []): bool => $evento === 'ultron.scope.unavailable'
            && ($contexto['site'] ?? null) === $sitio && ($contexto['error_class'] ?? null) === 'QueryException';

        foreach ([1, 2, 3] as $vez) {
            $this->assertSame(UltronScope::REASON_UNAVAILABLE, $this->scope()->authorizes($c)->reason, 'falla cerrado');
        }
        $this->assertSame(UltronScope::REASON_UNAVAILABLE, $this->scope()->admitsTurn($c, $m)->reason);
        $this->assertNull($this->scope()->membership($c));

        Log::shouldHaveReceived('error')->withArgs($errores('authorizes'))->once();
        Log::shouldHaveReceived('error')->withArgs($errores('admits_turn'))->once();
        Log::shouldHaveReceived('error')->withArgs($errores('membership'))->once();
        $incidente = Incident::query()->sole();
        $this->assertSame(['ultron', UltronScope::INCIDENT_KIND, Incident::SEVERITY_HIGH, 3], [$incidente->source, $incidente->kind, $incidente->severity, (int) $incidente->occurrences], 'deduplicado: un incidente');
        $this->assertSame('QueryException', $incidente->evidence['error_class'] ?? null, 'sin el mensaje del error');

        $this->travel(61)->seconds();
        $this->scope()->authorizes($c);
        Log::shouldHaveReceived('error')->withArgs($errores('authorizes'))->twice();

        $caida = false;
        $this->assertTrue($this->scope()->authorizes($c)->allowed, 'con la base de vuelta, se lee lo que hay');
    }
}
