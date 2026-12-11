<?php

namespace Tests\Feature\Outreach\Canary;

use App\Models\MarketingMessage;
use App\Services\Marketing\OutreachTemplateMessage;
use App\Services\Marketing\WhatsappOutboxService;
use App\Services\Outreach\Facts\WhatsappRecipient;
use App\Services\Outreach\Run\Canary\CanaryAuthorizationDenied;
use App\Services\Outreach\Run\OutreachSendGate;
use App\Services\Outreach\Run\WhatsappRetrySafety;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Outreach\Canary\Support\CanaryWorld;
use Tests\TestCase;

/** Sin RefreshDatabase: los subprocesos deben ver los datos confirmados de un banco nuevo. */
class CanaryAuthorizationPostgresRaceTest extends TestCase
{
    use CanaryWorld;

    private string $directory;

    private array $children = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Carrera real: requiere banco PostgreSQL QA nuevo.');
        }
        $db = config('database.connections.'.config('database.default'));
        $this->assertSame('127.0.0.1', $db['host']);
        $this->assertSame('55432', (string) $db['port']);
        $this->assertMatchesRegularExpression('/^subs_bea_qa_canary_[a-z0-9_]+$/D', $db['database']);
        $this->assertSame(0, DB::table('outreach_canary_authorizations')->count(), 'Usar una base recién migrada, nunca reutilizar datos.');
        $this->assertSame(0, DB::table('members')->count());
        Carbon::setTestNow(Carbon::parse('2026-12-12 18:01:00', 'UTC'));
        Http::preventStrayRequests();
        $this->directory = sys_get_temp_dir().'/canary-qa-pg-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as [$process, $pipes]) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
        }
        $this->forgetCanaryFacts();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function waitFor(string $path): void
    {
        $until = microtime(true) + 20;
        while (! is_file($path)) {
            if (microtime(true) > $until) {
                $this->fail('Subproceso QA no alcanzó la barrera '.basename($path));
            }
            usleep(10000);
        }
    }

    private function worker(string $context, string $operation, int $messageId, string $name): int
    {
        $marker = $this->directory.'/'.$name;
        $process = proc_open([PHP_BINARY, __DIR__.'/Support/canary-worker.php', $context, $operation, (string) $messageId, $marker],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), getenv());
        $this->assertIsResource($process);
        fclose($pipes[0]);
        unset($pipes[0]);
        $this->children[] = [$process, $pipes, $marker];
        $index = array_key_last($this->children);
        $this->waitFor($marker.'.ready');

        return $index;
    }

    private function go(int $child): void
    {
        touch($this->children[$child][2].'.go');
    }

    private function releaseTogether(int $a, int $b): void
    {
        // El proceso padre retiene el mismo advisory lock: ambos hijos deben
        // estar vivos y esperando la autoridad antes de soltar la barrera.
        DB::selectOne('SELECT pg_advisory_lock(20261212,913)');
        try {
            $this->go($a);
            $this->go($b);
            $this->waitFor($this->children[$a][2].'.attempting');
            $this->waitFor($this->children[$b][2].'.attempting');
            usleep(100000);
            $this->assertTrue(proc_get_status($this->children[$a][0])['running']);
            $this->assertTrue(proc_get_status($this->children[$b][0])['running']);
        } finally {
            DB::selectOne('SELECT pg_advisory_unlock(20261212,913)');
        }
    }

    private function workerResult(int $child): array
    {
        [$process, $pipes] = $this->children[$child];
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        unset($this->children[$child]);
        $this->assertSame(0, $exit, $stderr.' '.$stdout);
        $this->assertSame('', $stderr);
        $value = json_decode(trim($stdout), true);
        $this->assertIsArray($value, $stdout);

        return $value;
    }

    private function message(array $world, object $job, int $index): MarketingMessage
    {
        $m = $world['members'][$index];
        $content = json_decode(DB::table('ultron_studio_message_templates')->where('id', $world['template'])->value('content_json'), true);
        $values = app(WhatsappRecipient::class)->markers($m['key'], $m['lead'], $content['variables'], now(), config('legal.brand', ''));
        $this->assertSame([], $values['missing']);
        $params = array_map(fn ($v) => $values['values'][$v], $content['variables']);
        $body = preg_replace_callback('/\{\{(\d+)\}\}/u', fn ($x) => $params[(int) $x[1] - 1], $content['bodyPreview']);
        $template = new OutreachTemplateMessage($content['metaName'], $content['language'], $content['category'], $world['profile']['template_hash'], $params, $body);
        $conversation = DB::table('marketing_conversations')->where('lead_id', $m['lead'])->value('id') ?? $this->conversation($m['lead']);

        return MarketingMessage::query()->create(['conversation_id' => $conversation, 'direction' => 'outbound', 'sender_type' => 'ai',
            'body' => $body, 'status' => 'pending', 'correlation_id' => $job->uuid,
            'metadata' => $template->metadata($job->uuid) + ['recipient' => $m['phone'], 'canary_authorization_required' => true]]);
    }

    private function competingReceiptRace(array $world, object $job, MarketingMessage $message, string $context): void
    {
        $this->app->instance(WhatsappRetrySafety::class, new WhatsappRetrySafety(static fn (): bool => true));
        $world['authority']->withHttpFence($message, $world['members'][0]['phone'], static fn () => ['ok' => true, 'message_id' => 'wamid.CANARY_QA.PG_RECEIPT']);
        // Inyección de fallo SÓLO QA: H9 dejó una clasificación fallida antes
        // del recibo local, aunque el journal del permiso conserva aceptación.
        // Con un started normal, N1 ya impediría llegar al lead-lock del
        // segundo trabajo (daily_contact_limit). Se prueba también la defensa
        // inferior ante ese estado inconsistente, sin saltarse N1 ni C9.
        DB::table('outreach_jobs')->where('id', $job->id)->update(['status' => 'failed_to_start', 'status_changed_at' => now()]);
        // Un segundo intento sintético del MISMO target. El permiso no puede
        // reservarlo aunque un llamador entregue un trabajo H9 estructuralmente válido.
        $copy = (array) DB::table('outreach_jobs')->where('id', $job->id)->first();
        unset($copy['id']);
        $copy['uuid'] = (string) Str::uuid();
        $copy['attempt'] = (int) $copy['attempt'] + 1;
        $copy['idempotency_key'] = hash('sha256', 'QA-ADVERSARIAL-'.$copy['uuid']);
        $copy['status'] = 'planned';
        $copy['claimed_at'] = null;
        $copy['marketing_message_id'] = null;
        $competitor = DB::table('outreach_jobs')->insertGetId($copy);
        DB::table('outreach_jobs')->where('id', $competitor)->update(['status' => 'claimed', 'claimed_at' => now(), 'status_changed_at' => now()]);
        DB::table('outreach_jobs')->where('id', $competitor)->update(['status' => 'dispatching', 'status_changed_at' => now()]);
        $config = json_decode(file_get_contents($context), true);
        $config['competing_job_uuid'] = $copy['uuid'];
        $config['approved_template_metadata'] = $message->metadata;
        // Segundo fallo sintético: metadata manipulada como «reply». N1 no
        // la interpreta como contacto proactivo, pero el claim persistente
        // conserva el mensaje original y jamás admite una segunda plaza.
        $metadata = $message->metadata;
        $metadata['kind'] = 'reply';
        $message->metadata = $metadata;
        $message->save();
        file_put_contents($context, json_encode($config, JSON_THROW_ON_ERROR));
        $dispatch = $this->worker($context, 'competing_dispatch', $message->id, 'lock-dispatch');
        $this->go($dispatch);
        $this->waitFor($this->directory.'/lock-dispatch.lead_locked');
        $receipt = $this->worker($context, 'receipt', $message->id, 'lock-receipt');
        $this->go($receipt);
        $this->waitFor($this->directory.'/lock-receipt.attempting');
        usleep(100000);
        $this->assertFileDoesNotExist($this->directory.'/lock-receipt.finished');
        $this->assertTrue(proc_get_status($this->children[$receipt][0])['running']);
        touch($this->directory.'/lock-dispatch.release_lead');
        $dispatched = $this->workerResult($dispatch);
        $reconciled = $this->workerResult($receipt);
        $this->assertFalse($dispatched['sent']);
        $this->assertFalse($dispatched['will_retry']);
        $this->assertTrue($reconciled['sent']);
        $this->assertSame('wamid.CANARY_QA.PG_RECEIPT', $message->fresh()->meta_message_id);
        $this->assertSame(1, DB::table('outreach_canary_claims')->count());
        $this->assertSame(3, MarketingMessage::count(), 'El intento competidor no deja otro mensaje.');
        echo "\nPG LOCK INVERSION: synthetic H9 failed + kind tamper; receipt versus another job, 1 claim, 0 extra HTTP, both processes complete.\n";
        Http::assertNothingSent();
    }

    public function test_dos_procesos_reservan_una_vez_y_parar_espera_el_http_en_curso_sin_permitir_otro(): void
    {
        $world = $this->approveCanary($this->fixedCanaryWorld());
        $planner = $this->openPlanner();
        $planner->sweep(now(), true);
        $this->assertSame(3, $planner->planDue(now())['planned']);
        Carbon::setTestNow(now()->addMinutes(15));
        $jobs = DB::table('outreach_jobs')->orderBy('id')->get();
        foreach ($jobs as $job) {
            DB::table('outreach_jobs')->where('id', $job->id)->update(['status' => 'claimed', 'claimed_at' => now(), 'status_changed_at' => now()]);
            DB::table('outreach_jobs')->where('id', $job->id)->update(['status' => 'dispatching', 'status_changed_at' => now()]);
        }
        $messages = [];
        foreach ($jobs as $i => $job) {
            $messages[] = $this->message($world, $job, $i);
        }
        $context = $this->directory.'/context.json';
        $config = [];
        foreach (['outreach', 'outreach_consents', 'meta', 'commercial', 'legal'] as $key) {
            $config[$key] = config($key);
        }
        $stopPath = getenv('CANARY_QA_STOP_PATH') ?: 'brake';
        $this->assertContains($stopPath, ['brake', 'off']);
        file_put_contents($context, json_encode(['backend' => base_path(), 'profile' => $world['profile'], 'configuration' => $config, 'now' => now()->toIso8601String(), 'stop_path' => $stopPath], JSON_THROW_ON_ERROR));

        // La misma clave/job/mensaje se procesa simultáneamente: una sola reserva.
        $a = $this->worker($context, 'bind', $messages[0]->id, 'bind-a');
        $b = $this->worker($context, 'bind', $messages[0]->id, 'bind-b');
        $this->releaseTogether($a, $b);
        $ra = $this->workerResult($a);
        $rb = $this->workerResult($b);
        $this->assertLessThan(min($ra['ended'], $rb['ended']), max($ra['began'], $rb['began']), 'Debe haber solapamiento real entre procesos.');
        $this->assertTrue($ra['ok']);
        $this->assertTrue($rb['ok']);
        $this->assertSame(1, DB::table('outreach_canary_claims')->count());
        $this->assertSame(12500, (int) DB::table('outreach_canary_authorizations')->value('reserved_micros'));
        $this->competingReceiptRace($world, $jobs[0], $messages[0], $context);

        // Dos mensajes distintos no pueden apropiarse del mismo trabajo/target.
        $competitor = $this->message($world, $jobs[1], 1);
        $a = $this->worker($context, 'bind', $messages[1]->id, 'compete-a');
        $b = $this->worker($context, 'bind', $competitor->id, 'compete-b');
        $this->releaseTogether($a, $b);
        $ra = $this->workerResult($a);
        $rb = $this->workerResult($b);
        $this->assertLessThan(min($ra['ended'], $rb['ended']), max($ra['began'], $rb['began']));
        $this->assertSame(1, (int) $ra['ok'] + (int) $rb['ok']);
        $this->assertSame(2, DB::table('outreach_canary_claims')->count());
        $this->assertTrue($world['authority']->bindMessage($jobs[2]->uuid, $messages[2], $world['members'][2]['phone'], now()->toDateTimeImmutable()));
        $this->assertSame(3, DB::table('outreach_canary_claims')->count());
        $this->assertSame(3, (int) DB::table('outreach_canary_authorizations')->value('reserved_units'));
        $this->assertSame(37500, (int) DB::table('outreach_canary_authorizations')->value('reserved_micros'));

        // Falso HTTP retenido dentro del fence: parada concurrente no da ACK prematuro.
        $sender = $this->worker($context, 'fence', $messages[2]->id, 'send');
        $this->go($sender);
        $this->waitFor($this->directory.'/send.inside');
        $inside = json_decode(file_get_contents($this->directory.'/send.inside'), true);
        $this->assertSame(0, $inside['transactionLevel'], 'El HTTP no mantiene una transacción de datos.');
        $stop = $this->worker($context, 'revoke', 0, 'stop');
        $this->go($stop);
        $this->waitFor($this->directory.'/stop.revoking');
        $until = microtime(true) + 5;
        while (DB::table('outreach_canary_authorizations')->value('status') !== 'revoked' && microtime(true) < $until) {
            usleep(10000);
        }
        $this->assertSame('revoked', DB::table('outreach_canary_authorizations')->value('status'), 'La intención de PARAR se confirma antes de esperar el HTTP en vuelo.');
        usleep(250000);
        $this->assertFileDoesNotExist($this->directory.'/stop.ack');
        $this->assertTrue(proc_get_status($this->children[$stop][0])['running']);
        touch($this->directory.'/send.release');
        $sent = $this->workerResult($sender);
        $stopped = $this->workerResult($stop);
        $this->assertTrue($sent['ok']);
        $this->assertSame(1, $stopped['revoked']);
        $this->assertGreaterThanOrEqual((float) file_get_contents($this->directory.'/send.http_done'), (float) file_get_contents($this->directory.'/stop.ack'));
        $this->assertSame('revoked', DB::table('outreach_canary_authorizations')->value('status'));
        $this->assertSame('accepted', DB::table('outreach_canary_claims')->where('marketing_message_id', $messages[2]->id)->value('state'));
        // Caída simulada después de guardar el ID de Meta y antes del recibo
        // del Inbox: la recuperación utiliza ese ID, aun estando revocado.
        $this->assertNull($messages[2]->fresh()->meta_message_id);
        $receipt = app(WhatsappOutboxService::class)->deliver($messages[2]->fresh(), $world['members'][2]['phone']);
        $this->assertTrue($receipt['sent']);
        $this->assertSame('wamid.CANARY_QA.PG_FENCE', $messages[2]->fresh()->meta_message_id);
        $called = false;
        try {
            $pending = MarketingMessage::query()->findOrFail(DB::table('outreach_canary_claims')->where('state', 'reserved')->value('marketing_message_id'));
            $world['authority']->withHttpFence($pending, data_get($pending->metadata, 'recipient'), function () use (&$called) {
                $called = true;

                return ['ok' => true];
            });
            $this->fail('La parada debe bloquear un HTTP nuevo aunque ya estuviese reservado.');
        } catch (CanaryAuthorizationDenied) {
            $this->assertFalse($called);
        }
        $this->assertSame(3, DB::table('outreach_canary_claims')->count());
        $this->assertSame(37500, (int) DB::table('outreach_canary_authorizations')->value('reserved_micros'));
        $this->assertFalse(OutreachSendGate::sendsEnabledInCode());
        Http::assertNothingSent();
        echo "\nPG RACE [{$stopPath}]: same-job=1 claim; competing messages=1 winner; total=3/37500; STOP intent before wait, ACK after fake HTTP; no HTTP after ACK.\n";
    }
}
