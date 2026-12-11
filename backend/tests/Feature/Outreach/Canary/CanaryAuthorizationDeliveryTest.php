<?php

namespace Tests\Feature\Outreach\Canary;

use App\Models\MarketingMessage;
use App\Services\Marketing\MarketingAgentSwitch;
use App\Services\Marketing\WhatsappOutboxService;
use App\Services\Outreach\Run\Channels\ChannelAttempt;
use App\Services\Outreach\Run\Channels\WhatsappTemplateChannel;
use App\Services\Outreach\Run\OutreachPublishedStrategies;
use App\Services\Outreach\Run\OutreachReplay;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\OutreachStop;
use App\Services\Outreach\Run\WhatsappC9Authorization;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Outreach\Canary\Support\CanaryWorld;
use Tests\TestCase;

class CanaryAuthorizationDeliveryTest extends TestCase
{
    use CanaryWorld;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-12 18:01:00', 'UTC'));
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->forgetCanaryFacts();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ready(): array
    {
        $world = $this->approveCanary($this->fixedCanaryWorld());
        $this->app->instance(WhatsappC9Authorization::class, new WhatsappC9Authorization(static fn (): bool => true));
        $this->app->instance(WhatsappRetrySafety::class, new WhatsappRetrySafety(static fn (): bool => true));
        $planner = $this->openPlanner();
        $planner->sweep(now(), true);
        $plan = $planner->planDue(now());
        $this->assertSame(3, $plan['planned'], json_encode($plan));
        $this->assertSame(3, DB::table('outreach_jobs')->count());
        $world['jobs'] = DB::table('outreach_jobs')->orderBy('id')->get()->all();
        Carbon::setTestNow(now()->addMinutes(15));

        return $world + ['planner' => $planner];
    }

    private function graph(callable $respond): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => $respond]);
    }

    private function acceptedGraph(): void
    {
        $n = 0;
        $this->graph(static function ($request) use (&$n) {
            return Http::response(['contacts' => [['input' => $request['to'], 'wa_id' => $request['to']]], 'messages' => [['id' => 'wamid.CANARY_QA.'.(++$n)]]], 200);
        });
    }

    public function test_tres_plantillas_autorizadas_con_general_pausado_reservan_y_se_aceptan_una_vez(): void
    {
        $world = $this->ready();
        $protected = $this->protectedCanaryState();
        $this->acceptedGraph();
        $r = $this->openDispatcher()->dispatch(now(), null, true);
        $this->assertSame(3, $r['claimed'], json_encode($r));
        $this->assertSame(['started' => 3], $r['results'], json_encode($r));
        $this->assertSame(3, MarketingMessage::count());
        $this->assertSame(3, MarketingMessage::query()->where('status', 'sent')->count());
        $this->assertSame(3, DB::table('outreach_canary_claims')->count());
        $this->assertSame($protected, $this->protectedCanaryState());
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertSentCount(3);

        $claims = DB::table('outreach_canary_claims')->orderBy('id')->get()->toJson();
        $budget = DB::table('outreach_budget_counters')->orderBy('id')->get()->toJson();
        foreach (MarketingMessage::query()->orderBy('id')->get() as $message) {
            $phone = $world['members'][array_search($message->correlation_id, array_column($world['jobs'], 'uuid'), true)]['phone'];
            $result = app(WhatsappOutboxService::class)->deliver($message, $phone);
            $this->assertTrue($result['sent']);
        }
        $world['planner']->sweep(now(), true);
        $world['planner']->planDue(now());
        $this->assertSame(0, $this->openDispatcher()->dispatch(now(), null, true)['claimed']);
        $this->assertSame(3, DB::table('outreach_jobs')->count());
        $this->assertSame($claims, DB::table('outreach_canary_claims')->orderBy('id')->get()->toJson());
        $this->assertSame($budget, DB::table('outreach_budget_counters')->orderBy('id')->get()->toJson());
        Http::assertSentCount(3);
        foreach (DB::table('outreach_decisions')->get(['uuid']) as $d) {
            $this->assertSame(OutreachReplay::SAME, (new OutreachReplay)->replay($d->uuid)['result']);
        }
    }

    private function waitingRetry(): array
    {
        $world = $this->ready();
        $this->graph(static fn () => Http::response(['error' => ['code' => 130429, 'message' => 'Synthetic QA rate limit']], 429));
        $r = $this->openDispatcher()->dispatch(now(), 1, true);
        $this->assertSame(1, $r['claimed']);
        $message = MarketingMessage::query()->sole();
        $this->assertSame('failed', $message->status);
        $this->assertSame(1, (int) $message->send_attempts);
        $this->assertNotNull($message->next_attempt_at);
        Carbon::setTestNow(now()->addMinutes(2));
        $jobIndex = array_search($message->correlation_id, array_column($world['jobs'], 'uuid'), true);

        return $world + ['message' => $message, 'target' => $world['members'][$jobIndex]];
    }

    public function test_429_reintenta_el_mismo_mensaje_sin_nueva_plaza_contacto_o_reserva(): void
    {
        $world = $this->waitingRetry();
        $before = DB::table('outreach_canary_claims')->count();
        $budgets = DB::table('outreach_budget_counters')->orderBy('id')->get()->toJson();
        $this->acceptedGraph();
        $r = app(WhatsappOutboxService::class)->deliver($world['message']->fresh(), $world['target']['phone']);
        $this->assertTrue($r['sent'], json_encode($r));
        $this->assertSame($before, DB::table('outreach_canary_claims')->count());
        $this->assertSame($budgets, DB::table('outreach_budget_counters')->orderBy('id')->get()->toJson());
        $this->assertSame(1, MarketingMessage::count());
        Http::assertSentCount(1); // La factory se reinició tras el primer 429.
    }

    public function test_reordenar_claves_json_no_cambia_el_payload_ni_crea_otra_reserva(): void
    {
        $w = $this->waitingRetry();
        $message = $w['message']->fresh();
        $metadata = $message->metadata;
        $metadata['template'] = array_reverse($metadata['template'], true);
        $message->metadata = array_reverse($metadata, true);
        $message->save();
        $this->acceptedGraph();
        $result = app(WhatsappOutboxService::class)->deliver($message->fresh(), $w['target']['phone']);
        $this->assertTrue($result['sent'], json_encode($result));
        $this->assertSame(1, DB::table('outreach_canary_claims')->count());
        Http::assertSentCount(1);
    }

    public static function retryBlockers(): array
    {
        return array_map(static fn ($x) => [$x], ['revoke', 'c9', 'phone', 'optout', 'human', 'hours', 'expiry', 'flag_off', 'general_changed', 'stop']);
    }

    #[DataProvider('retryBlockers')]
    public function test_cada_reintento_revalida_y_no_envia_tras_perder_la_autorizacion(string $case): void
    {
        $w = $this->waitingRetry();
        $id = $w['target']['member'];
        match ($case) {
            'revoke' => $w['authority']->revokeAll('QA synthetic revocation', $w['accounts']['caro']->id),
            'c9' => $this->revokeConsent(['member_id' => $id, 'subject_key' => 'm:'.$id, 'phone_ref' => $w['target']['phone_ref'], 'created_at' => now()]),
            'phone' => DB::table('members')->where('id', $id)->update(['phone' => '3005550999']),
            'optout' => DB::table('marketing_leads')->where('id', $w['target']['lead'])->update(['do_not_contact' => true]),
            'human' => DB::table('marketing_conversations')->where('lead_id', $w['target']['lead'])->update(['human_takeover' => true]),
            'hours' => config(['outreach.own_hours' => '16:00-17:00']),
            'expiry' => Carbon::setTestNow(Carbon::parse('2026-12-12 18:50:00', 'UTC')),
            'flag_off' => config(['outreach.canary_authorization.enabled' => false]),
            'general_changed' => DB::table('marketing_agent_settings')->where('id', 1)->update(['paused' => false]),
            'stop' => app(OutreachStop::class)->stopAll('QA synthetic global stop', null),
        };
        $this->acceptedGraph();
        $r = app(WhatsappOutboxService::class)->deliver($w['message']->fresh(), $w['target']['phone']);
        $this->assertFalse($r['sent'], json_encode($r));
        $this->assertFalse($r['retryable']);
        $this->assertSame(1, DB::table('outreach_canary_claims')->count(), 'la plaza no se recicla');
        Http::assertNothingSent();
    }

    public function test_repetir_pausa_global_estando_ya_pausado_revoca_y_audita_sin_reactivar_general(): void
    {
        $w = $this->waitingRetry();
        $before = DB::table('marketing_agent_settings')->where('id', 1)->first();
        $request = Request::create('/ops/qa/pause', 'POST');
        $request->attributes->set('auth_admin', $w['accounts']['caro']);
        app(MarketingAgentSwitch::class)->set(true, $request);
        $after = DB::table('marketing_agent_settings')->where('id', 1)->first();
        $this->assertEquals($before, $after, 'Una nueva parada no reescribe la pausa de General ya existente.');
        $this->acceptedGraph();
        $this->assertFalse(app(WhatsappOutboxService::class)->deliver($w['message']->fresh(), $w['target']['phone'])['sent']);
        $this->assertGreaterThan(0, DB::table('outreach_canary_events')->where('kind', 'revoked')->count());
        Http::assertNothingSent();
    }

    public function test_respuesta_de_transporte_ambigua_detiene_y_no_reintenta_ni_recicla_plaza(): void
    {
        $w = $this->ready();
        $this->graph(static fn () => throw new ConnectionException('Synthetic QA transport ambiguity'));
        $this->openDispatcher()->dispatch(now(), 1, true);
        $message = MarketingMessage::query()->sole();
        $this->assertSame('dead', $message->status);
        $this->assertSame('delivery_outcome_unknown', $message->last_error_message);
        $this->assertSame('unknown', data_get($message->metadata, 'outbox_delivery.state'));
        $this->assertNull($message->next_attempt_at);
        $this->assertSame(1, DB::table('outreach_canary_claims')->count());
        $this->acceptedGraph();
        $jobIndex = array_search($message->correlation_id, array_column($w['jobs'], 'uuid'), true);
        $r = app(WhatsappOutboxService::class)->deliver($message->fresh(), $w['members'][$jobIndex]['phone']);
        $this->assertFalse($r['sent']);
        $this->assertFalse($r['retryable']);
        Http::assertNothingSent();
        $this->assertSame(1, DB::table('outreach_canary_claims')->count());
    }

    public function test_queja_de_un_canario_revoca_todo_antes_del_primer_plan(): void
    {
        $w = $this->approveCanary($this->fixedCanaryWorld());
        $planner = $this->openPlanner();
        $planner->sweep(now(), true);
        $this->commercialEvent('complaint_created', now()->subSecond()->format('Y-m-d H:i:s'), $w['members'][2]['member']);
        $plan = $planner->planDue(now());
        $this->assertSame(0, $plan['planned']);
        $this->assertSame('revoked', DB::table('outreach_canary_authorizations')->value('status'));
        $this->assertSame(0, DB::table('outreach_jobs')->count());
        $this->assertSame(0, DB::table('outreach_canary_claims')->count());
        Http::assertNothingSent();
    }

    public static function dispatchPaths(): array
    {
        return [['inline'], ['worker']];
    }

    #[DataProvider('dispatchPaths')]
    public function test_queja_de_un_canario_impide_despachar_a_los_otros_dos(string $path): void
    {
        $w = $this->ready();
        $this->commercialEvent('complaint_created', now()->subSecond()->format('Y-m-d H:i:s'), $w['members'][2]['member']);
        $this->acceptedGraph();
        if ($path === 'inline') {
            $this->openDispatcher()->dispatch(now(), null, true);
        } else {
            foreach ($w['jobs'] as $job) {
                DB::table('outreach_jobs')->where('id', $job->id)->update(['status' => 'claimed', 'claimed_at' => now(), 'status_changed_at' => now()]);
            }
            foreach ($w['jobs'] as $job) {
                $this->openDispatcher()->process($job->id, now());
            }
        }
        $this->assertSame('revoked', DB::table('outreach_canary_authorizations')->value('status'));
        $this->assertSame(0, MarketingMessage::count());
        $this->assertSame(0, DB::table('outreach_canary_claims')->count());
        Http::assertNothingSent();
    }

    public function test_baja_c9_en_n1_revoca_todo_aunque_el_canal_rechace_antes_de_dispatch(): void
    {
        $w = $this->ready();
        $target = $w['members'][0];
        $this->revokeConsent(['member_id' => $target['member'], 'subject_key' => $target['key'], 'phone_ref' => $target['phone_ref'], 'created_at' => now()]);
        $job = $w['jobs'][0];
        $enrollment = DB::table('outreach_enrollments')->where('id', $job->enrollment_id)->first();
        $live = (new OutreachPublishedStrategies)->liveVersion($job->strategy_version_id, 'canary');
        $result = (new WhatsappTemplateChannel(static fn () => true))->attempt($job, $enrollment, $live, now()->toDateTimeImmutable());
        $this->assertSame(ChannelAttempt::FAILED_TO_START, $result->status);
        $this->assertSame('revoked', DB::table('outreach_canary_authorizations')->value('status'));
        $this->assertSame(0, MarketingMessage::count());
        $this->assertSame(0, DB::table('outreach_canary_claims')->count());
        Http::assertNothingSent();
    }

    public static function forgedPayloads(): array
    {
        return array_map(static fn ($x) => [$x], ['kind', 'name', 'language', 'category', 'hash', 'parameters', 'body', 'recipient', 'sender', 'direction', 'correlation', 'job', 'required', 'conversation']);
    }

    #[DataProvider('forgedPayloads')]
    public function test_el_permiso_no_es_un_pase_para_cambiar_payload_o_enviar_texto_libre(string $case): void
    {
        $w = $this->waitingRetry();
        $message = $w['message']->fresh();
        $metadata = $message->metadata;
        match ($case) {
            'kind' => $metadata['kind'] = 'reply',
            'name' => $metadata['template']['name'] = 'otra_plantilla_no_autorizada',
            'language' => $metadata['template']['language'] = 'es',
            'category' => $metadata['template']['category'] = 'utility',
            'hash' => $metadata['template']['hash'] = str_repeat('a', 64),
            'parameters' => $metadata['template']['parameters'] = ['Otro contenido', 'Otro vencimiento'],
            'recipient' => $metadata['recipient'] = '573005550999',
            'job' => $metadata['outreach_job_uuid'] = $w['jobs'][2]->uuid,
            'required' => $metadata['canary_authorization_required'] = false,
            default => null,
        };
        $message->metadata = $metadata;
        match ($case) {
            'body' => $message->body = 'Texto libre sintético que no pertenece a la plantilla autorizada.',
            'sender' => $message->sender_type = 'human',
            'direction' => $message->direction = 'inbound',
            'correlation' => $message->correlation_id = (string) Str::uuid(),
            'conversation' => $message->conversation_id = $this->conversation($w['members'][2]['lead']),
            default => null,
        };
        $message->save();
        $this->acceptedGraph();
        $r = app(WhatsappOutboxService::class)->deliver($message->fresh(), $w['target']['phone']);
        $this->assertFalse($r['sent'], json_encode($r));
        $this->assertFalse($r['retryable']);
        $this->assertSame(1, DB::table('outreach_canary_claims')->count());
        Http::assertNothingSent();
    }
}
