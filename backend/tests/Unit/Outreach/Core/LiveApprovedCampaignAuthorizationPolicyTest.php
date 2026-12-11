<?php

namespace Tests\Unit\Outreach\Core;

use App\Services\Outreach\Core\OutreachCatalog;
use App\Services\Outreach\Core\PolicyLadder;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The new server proof only scopes the existing WhatsApp pause; every other gate remains authoritative. */
class LiveApprovedCampaignAuthorizationPolicyTest extends TestCase
{
    use LoadsOutreachFixtures;

    private static function input(array $patch = []): array
    {
        return array_replace_recursive(self::fixture('policy-ladder-cases')['baseInput'], [
            'channel' => 'whatsapp_template',
            'flags' => ['mode' => 'live', 'sendsEnabledInCode' => true],
            'budget' => ['dailyBudgetMicros' => 40000, 'costMicros' => 12500, 'channelDailyCap' => 3],
            'brakes' => ['marketingAgentPaused' => true],
            PolicyLadder::LIVE_CAMPAIGN_AUTHORIZATION => true,
        ], $patch);
    }

    public function test_explicit_campaign_proof_keeps_general_paused_and_records_the_exception(): void
    {
        $input = self::input();
        $before = $input;
        $result = PolicyLadder::decide($input);
        self::assertTrue($result['allowed']);
        self::assertContains(['level' => 'N2', 'reason' => 'marketing_agent_paused'], $result['warnings']);
        self::assertSame($before, $input, 'The pure decision cannot change General, Gate or any input.');
        self::assertTrue($input['brakes']['marketingAgentPaused']);
        self::assertArrayNotHasKey(PolicyLadder::LIVE_CANARY_AUTHORIZATION, $input, 'The new proof never needs the old expiry-canary permission.');
    }

    public function test_absent_and_false_are_exactly_neutral_for_legacy_decisions(): void
    {
        $input = self::input();
        unset($input[PolicyLadder::LIVE_CAMPAIGN_AUTHORIZATION]);
        $absent = PolicyLadder::decide($input);
        self::assertSame($absent, PolicyLadder::decide($input + [PolicyLadder::LIVE_CAMPAIGN_AUTHORIZATION => false]));
        self::assertFalse($absent['allowed']);
        self::assertSame('N2', $absent['level']);
        self::assertSame(['marketing_agent_paused'], $absent['reasons']);
        self::assertTrue($absent['waitsForRelease']);
        self::assertNotContains(['level' => 'N2', 'reason' => 'marketing_agent_paused'], $absent['warnings']);
    }

    public static function outsideScope(): array
    {
        return [
            ...LiveCanaryAuthorizationPolicyTest::outsideScope(),
            'voice_automatic' => [['channel' => 'voice_call']],
            'voice_assisted' => [['channel' => 'assisted:voice']],
            'voice_emergency' => [['channel' => 'voice_call', 'brakes' => ['voiceBrake' => true]]],
        ];
    }

    #[DataProvider('outsideScope')]
    public function test_outside_live_whatsapp_with_open_gate_the_new_proof_changes_nothing(array $patch): void
    {
        $input = self::input($patch);
        $result = PolicyLadder::decide($input);
        unset($input[PolicyLadder::LIVE_CAMPAIGN_AUTHORIZATION]);
        self::assertSame(PolicyLadder::decide($input), $result);
        self::assertNotContains(['level' => 'N2', 'reason' => 'marketing_agent_paused'], $result['warnings']);
    }

    public static function mandatoryControls(): array
    {
        return [
            ...LiveCanaryAuthorizationPolicyTest::mandatoryBrakes(),
            'unknown_human_control' => [['conversation' => ['humanInControl' => null]], 'human_in_control'],
            'legacy_autonomy' => [['flags' => ['legacyAutonomy' => true]], 'legacy_autonomy_on'],
            'legacy_followups' => [['flags' => ['legacyFollowupsScheduler' => true], 'strategy' => ['trigger' => 'lead.followup_due']], 'legacy_followups_active'],
            'do_not_contact' => [['optOut' => ['doNotContact' => true]], 'do_not_contact'],
            'sibling_do_not_contact' => [['optOut' => ['siblingDoNotContact' => true]], 'do_not_contact_sibling'],
            'unknown_consent' => [['consent' => ['whatsapp' => 'unknown']], 'no_consent_for_purpose_channel'],
            'unknown_person' => [['subject' => ['known' => false]], 'unknown_subject'],
            'daily_person_contact' => [['history' => [['at' => '2026-11-10T14:00:00Z', 'medium' => 'whatsapp', 'purpose' => 'commercial', 'source' => 'outreach']]], 'daily_contact_limit'],
            'weekly_person_contact' => [['history' => [
                ['at' => '2026-11-08T15:00:00Z', 'medium' => 'whatsapp', 'purpose' => 'commercial', 'source' => 'outreach'],
                ['at' => '2026-11-05T15:00:00Z', 'medium' => 'whatsapp', 'purpose' => 'commercial', 'source' => 'outreach'],
            ]], 'weekly_contact_limit'],
            'minimum_interval' => [['history' => [['at' => '2026-11-09T15:00:00Z', 'medium' => 'whatsapp', 'purpose' => 'commercial', 'source' => 'outreach']]], 'min_hours_between_contacts'],
            'other_channel_contact' => [['history' => [['at' => '2026-11-05T15:00:00Z', 'medium' => 'voice', 'purpose' => 'commercial', 'source' => 'voice_call']]], 'cross_channel_week_rule'],
            'shared_phone_daily_contact' => [['phone' => ['refs' => [str_repeat('a', 64)], 'contacts' => [['at' => '2026-11-10T14:00:00Z', 'phoneRef' => str_repeat('a', 64)]]]], 'daily_contact_limit'],
            'template_missing_approval' => [['step' => ['templateApproved' => false]], 'template_not_approved'],
            'template_wrong_category' => [['step' => ['templateCategoryMatches' => false]], 'template_category_mismatch'],
            'unapproved_source' => [['studio' => ['referenceValid' => false]], 'studio_reference_invalid'],
            'incompatible_catalog' => [['studio' => ['catalogCompatible' => false]], 'catalog_incompatible'],
            'global_r02_still_blocks' => [['studio' => ['templateViolations' => ['R-02']]], 'template_violates_restriction'],
            'channel_off' => [['flags' => ['channelEnabled' => false]], 'channel_disabled'],
            'channel_not_live' => [['flags' => ['channelLive' => false]], 'channel_not_live'],
            'budget_zero' => [['budget' => ['dailyBudgetMicros' => 0]], 'budget_zero'],
            'price_zero' => [['budget' => ['costMicros' => 0]], 'budget_zero'],
            'cap_zero' => [['budget' => ['channelDailyCap' => 0]], 'budget_zero'],
            'budget_consumed' => [['budget' => ['reservedTodayMicros' => 37500]], 'budget_exhausted'],
            'daily_channel_cap' => [['budget' => ['channelUsedToday' => 3]], 'channel_daily_cap'],
            'strategy_unpublished' => [['strategy' => ['published' => false]], 'strategy_not_published'],
            'strategy_paused' => [['strategy' => ['paused' => true]], 'strategy_paused'],
            'chain_unreadable' => [['strategy' => ['chainReadable' => false]], 'chain_unreadable'],
            'canary_scope' => [['strategy' => ['part' => 'canary', 'inCanaryScope' => false]], 'canary_scope_mismatch'],
            'touch_cap' => [['strategy' => ['touches' => 6]], 'max_touches_reached'],
            'strategy_daily_cap' => [['strategy' => ['usedToday' => 50]], 'strategy_daily_cap'],
            'expired_window' => [['strategy' => ['enrollmentWindowEndsAt' => '2026-11-10T15:00:00Z']], 'enrollment_window_over'],
            'human_request' => [['context' => ['humanRequestedRecently' => true]], 'human_requested_recently'],
            'complaint' => [['context' => ['complaintRecently' => true]], 'complaint_recent'],
            'exclusion' => [['context' => ['exclusions' => 'true']], 'context_changed'],
        ];
    }

    #[DataProvider('mandatoryControls')]
    public function test_campaign_permission_never_lifts_another_required_control(array $patch, string $reason): void
    {
        $result = PolicyLadder::decide(self::input($patch));
        self::assertFalse($result['allowed']);
        self::assertContains($reason, $result['reasons']);
    }

    public static function schedules(): array
    {
        return [
            'weekday_close' => [['now' => '2026-11-11T00:00:00Z'], 'calendar_outside_legal_hours'],
            'weekday_before_open' => [['now' => '2026-11-10T12:59:59Z'], 'calendar_outside_legal_hours'],
            'saturday_close' => [['now' => '2026-11-14T20:00:00Z'], 'calendar_outside_legal_hours'],
            'sunday' => [['now' => '2026-11-15T15:00:00Z'], 'calendar_sunday'],
            'holiday' => [['now' => '2026-11-16T15:00:00Z'], 'calendar_holiday'],
            'own_hours' => [['ownHours' => ['weekdays' => [660, 720], 'saturday' => null]], 'calendar_outside_own_hours'],
            'invalid_own_hours' => [['ownHours' => 'invalid'], 'calendar_outside_own_hours'],
            'strategy_window' => [['strategy' => ['schedule' => ['days' => [1, 2, 3, 4, 5, 6], 'windows' => [['from' => 660, 'to' => 720]]]]], 'outside_strategy_schedule'],
            'strategy_day' => [['strategy' => ['schedule' => ['days' => [1, 3, 4, 5, 6], 'windows' => [['from' => 480, 'to' => 1140]]]]], 'outside_strategy_schedule'],
        ];
    }

    #[DataProvider('schedules')]
    public function test_calendar_and_each_narrower_schedule_still_block(array $patch, string $reason): void
    {
        $result = PolicyLadder::decide(self::input($patch));
        self::assertFalse($result['allowed']);
        self::assertContains($reason, $result['reasons']);
    }

    private static function generalInput(array $patch = []): array
    {
        return self::input(array_replace_recursive([
            'studio' => ['canaryOnly' => true],
            'strategy' => ['part' => 'rest', 'trigger' => OutreachCatalog::DATED_CAMPAIGN_EVENT, 'inCanaryScope' => false],
        ], $patch));
    }

    public function test_only_authorized_dated_general_scope_records_canary_only_reference_as_warning(): void
    {
        $input = self::generalInput();
        $before = $input;
        $result = PolicyLadder::decide($input);
        self::assertTrue($result['allowed']);
        self::assertContains(['level' => 'N3', 'reason' => 'canary_only_declared'], $result['warnings']);
        self::assertContains(['level' => 'N2', 'reason' => 'marketing_agent_paused'], $result['warnings']);
        self::assertSame($before, $input);
        self::assertTrue($input['studio']['canaryOnly'], 'The Studio declaration is preserved.');
        self::assertTrue($input['brakes']['marketingAgentPaused'], 'ULTRON General is still paused.');
    }

    public static function outsideGeneralScope(): array
    {
        return [
            'marker_absent' => [[], true],
            'marker_false' => [[PolicyLadder::LIVE_CAMPAIGN_AUTHORIZATION => false], false],
            'different_trigger' => [['strategy' => ['trigger' => 'membership.expiring_window']], false],
            'canary_part' => [['strategy' => ['part' => 'canary']], false],
            'closed_gate' => [['flags' => ['sendsEnabledInCode' => false]], false],
            'mode_off' => [['flags' => ['mode' => 'off']], false],
            'assisted_whatsapp' => [['channel' => 'assisted:whatsapp'], false],
            'automatic_voice' => [['channel' => 'voice_call'], false],
        ];
    }

    #[DataProvider('outsideGeneralScope')]
    public function test_canary_only_still_denies_every_other_general_scope(array $patch, bool $removeMarker): void
    {
        // Isolate N3 from the unrelated General pause; OFF still correctly stops earlier in N2.
        $input = self::generalInput(array_replace_recursive(['brakes' => ['marketingAgentPaused' => false]], $patch));
        if ($removeMarker) {
            unset($input[PolicyLadder::LIVE_CAMPAIGN_AUTHORIZATION]);
        }
        $result = PolicyLadder::decide($input);
        self::assertFalse($result['allowed']);
        self::assertNotContains(['level' => 'N3', 'reason' => 'canary_only_declared'], $result['warnings']);
        self::assertContains(($patch['flags']['mode'] ?? null) === 'off' ? 'mode_off' : 'canary_only_declared', $result['reasons']);
    }

    public static function otherN3Restrictions(): array
    {
        return [
            'reference_invalid' => [['studio' => ['referenceValid' => false]], 'studio_reference_invalid'],
            'catalog_invalid' => [['studio' => ['catalogCompatible' => false]], 'catalog_incompatible'],
            'payment_link_disabled' => [['studio' => ['paymentLinksEnabled' => false], 'step' => ['usesPaymentLink' => true]], 'payment_links_disabled'],
            'amount_r01' => [['studio' => ['templateViolations' => ['R-01']]], 'template_violates_restriction'],
            'other_discount_r02' => [['studio' => ['templateViolations' => ['R-02']]], 'template_violates_restriction'],
            'url_r03' => [['studio' => ['templateViolations' => ['R-03']]], 'template_violates_restriction'],
            'promise_r06' => [['studio' => ['templateViolations' => ['R-06']]], 'template_violates_restriction'],
        ];
    }

    #[DataProvider('otherN3Restrictions')]
    public function test_general_scope_does_not_relax_any_other_n3_rule(array $patch, string $reason): void
    {
        $result = PolicyLadder::decide(self::generalInput($patch));
        self::assertFalse($result['allowed']);
        self::assertSame('N3', $result['level']);
        self::assertContains($reason, $result['reasons']);
        self::assertContains(['level' => 'N3', 'reason' => 'canary_only_declared'], $result['warnings']);
    }

    public static function invalidOptions(): array
    {
        return [...LiveCanaryAuthorizationPolicyTest::invalidOptions(), ['false'], [0], [0.0], [new \stdClass]];
    }

    #[DataProvider('invalidOptions')]
    public function test_only_a_boolean_server_proof_is_accepted(mixed $value): void
    {
        $input = self::input();
        $input[PolicyLadder::LIVE_CAMPAIGN_AUTHORIZATION] = $value;
        $this->expectException(InvalidArgumentException::class);
        PolicyLadder::decide($input);
    }
}
