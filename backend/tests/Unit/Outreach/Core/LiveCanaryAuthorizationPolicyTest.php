<?php

namespace Tests\Unit\Outreach\Core;

use App\Services\Outreach\Core\PolicyLadder;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LiveCanaryAuthorizationPolicyTest extends TestCase
{
    use LoadsOutreachFixtures;

    private static function input(array $patch = []): array
    {
        return array_replace_recursive(self::fixture('policy-ladder-cases')['baseInput'], [
            'channel' => 'whatsapp_template',
            'flags' => ['mode' => 'live', 'sendsEnabledInCode' => true],
            'budget' => ['dailyBudgetMicros' => 40000, 'costMicros' => 12500, 'channelDailyCap' => 3],
            'brakes' => ['marketingAgentPaused' => true],
            PolicyLadder::LIVE_CANARY_AUTHORIZATION => true,
        ], $patch);
    }

    public function test_la_opcion_explicita_observa_la_pausa_sin_levantarla(): void
    {
        $input = self::input();
        $r = PolicyLadder::decide($input);
        self::assertTrue($r['allowed']);
        self::assertContains(['level' => 'N2', 'reason' => 'marketing_agent_paused'], $r['warnings']);
        self::assertTrue($input['brakes']['marketingAgentPaused']);
        self::assertTrue($input['flags']['sendsEnabledInCode']);
    }

    public function test_sin_opcion_o_false_la_semantica_historica_sigue_negando(): void
    {
        $input = self::input();
        unset($input[PolicyLadder::LIVE_CANARY_AUTHORIZATION]);
        $legacy = PolicyLadder::decide($input);
        self::assertSame($legacy, PolicyLadder::decide($input + [PolicyLadder::LIVE_CANARY_AUTHORIZATION => false]));
        self::assertSame('N2', $legacy['level']);
        self::assertSame(['marketing_agent_paused'], $legacy['reasons']);
        self::assertTrue($legacy['waitsForRelease']);
    }

    public static function outsideScope(): array
    {
        return [
            'shadow' => [['flags' => ['mode' => 'shadow']]],
            'off' => [['flags' => ['mode' => 'off']]],
            'unknown_mode' => [['flags' => ['mode' => 'unrecognized']]],
            'closed_gate' => [['flags' => ['sendsEnabledInCode' => false]]],
            'assisted' => [['channel' => 'assisted:whatsapp']],
        ];
    }

    #[DataProvider('outsideScope')]
    public function test_fuera_del_alcance_no_se_relaja_la_pausa(array $patch): void
    {
        $r = PolicyLadder::decide(self::input($patch));
        self::assertFalse($r['allowed']);
        self::assertSame('N2', $r['level']);
        self::assertContains('marketing_agent_paused', $r['reasons']);
        self::assertNotContains(['level' => 'N2', 'reason' => 'marketing_agent_paused'], $r['warnings']);
    }

    public static function mandatoryBrakes(): array
    {
        return [
            'global' => [['brakes' => ['global' => true]], 'outreach_brake_global'],
            'channel' => [['brakes' => ['channel' => true]], 'outreach_brake_channel'],
            'strategy' => [['brakes' => ['strategy' => true]], 'outreach_brake_strategy'],
            'abort_latch' => [['brakes' => ['ultronAbortLatch' => true]], 'ultron_abort_latch'],
            'suppression' => [['globalSuppression' => true], 'global_suppression'],
            'human_control' => [['conversation' => ['humanInControl' => true]], 'human_in_control'],
            'master_off' => [['flags' => ['master' => false]], 'master_flag_off'],
            'no_consent' => [['consent' => ['whatsapp' => null]], 'no_consent_for_purpose_channel'],
            'revoked' => [['consent' => ['whatsapp' => 'denied']], 'consent_denied'],
            'opt_out' => [['optOut' => ['commercial' => true]], 'commercial_opt_out'],
            'minor' => [['subject' => ['isMinor' => true]], 'subject_minor'],
            'unknown_identity' => [['identity' => ['whatsapp' => false]], 'no_whatsapp_identity'],
        ];
    }

    #[DataProvider('mandatoryBrakes')]
    public function test_la_observacion_no_omite_los_demas_frenos(array $patch, string $reason): void
    {
        $r = PolicyLadder::decide(self::input($patch));
        self::assertFalse($r['allowed']);
        self::assertContains($reason, $r['reasons']);
    }

    public static function invalidOptions(): array
    {
        return [['true'], [1], [null], [[]]];
    }

    #[DataProvider('invalidOptions')]
    public function test_una_marca_ilegible_no_se_interpreta_como_autorizacion(mixed $value): void
    {
        $input = self::input();
        $input[PolicyLadder::LIVE_CANARY_AUTHORIZATION] = $value;
        $this->expectException(InvalidArgumentException::class);
        PolicyLadder::decide($input);
    }
}
