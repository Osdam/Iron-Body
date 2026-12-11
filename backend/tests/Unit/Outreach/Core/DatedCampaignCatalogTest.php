<?php

namespace Tests\Unit\Outreach\Core;

use App\Services\Outreach\Core\DecisionTrace;
use App\Services\Outreach\Core\FactSnapshot;
use App\Services\Outreach\Core\OutreachCatalog;
use App\Services\Outreach\Core\RelativeTime;
use App\Services\Outreach\Core\StrategyContent;
use App\Services\UltronStudio\StudioCatalog;
use PHPUnit\Framework\TestCase;

class DatedCampaignCatalogTest extends TestCase
{
    public function test_el_catalogo_y_trazas_legacy_no_cambian_al_cargar_extension(): void
    {
        $before = OutreachCatalog::export();
        $trace = DecisionTrace::build(['kind' => 'deny'], FactSnapshot::fromArray(['facts' => []]), RelativeTime::parseInstant('2026-12-11T21:00:00Z'));
        $new = OutreachCatalog::exportVersion(OutreachCatalog::CAMPAIGN_VERSION);
        $this->assertSame($before, OutreachCatalog::export());
        $this->assertSame('4dc263fab79b04ba9be7700686f31e07db039c6de232b2fd2a3ff46e387f7d7b', OutreachCatalog::hash());
        $this->assertNotContains(OutreachCatalog::DATED_CAMPAIGN_EVENT, array_column($before['events'], 'key'));
        $this->assertContains(OutreachCatalog::DATED_CAMPAIGN_EVENT, array_column($new['events'], 'key'));
        $this->assertSame($trace, DecisionTrace::build(['kind' => 'deny'], FactSnapshot::fromArray(['facts' => []]), RelativeTime::parseInstant('2026-12-11T21:00:00Z')));
        $newTrace = DecisionTrace::build(['kind' => 'deny'], FactSnapshot::fromArray(['facts' => []]), RelativeTime::parseInstant('2026-12-11T21:00:00Z'), [], [], OutreachCatalog::CAMPAIGN_VERSION);
        $this->assertSame(OutreachCatalog::hashVersion(OutreachCatalog::CAMPAIGN_VERSION), $newTrace['catalogHash']);
        $this->assertNotSame($trace['catalogHash'], $newTrace['catalogHash']);
    }

    public function test_ciclo_de_oferta_no_cambia_con_fecha_promocion_o_id_de_documento(): void
    {
        $cycle = OutreachCatalog::cycleKey(OutreachCatalog::DATED_CAMPAIGN_EVENT, ['campaign_key' => OutreachCatalog::DATED_CAMPAIGN_KEY], RelativeTime::parseInstant('2026-12-12T18:00:00Z'));
        $this->assertSame('campaign:'.OutreachCatalog::DATED_CAMPAIGN_KEY, $cycle);
        $this->assertSame($cycle, OutreachCatalog::cycleKey(OutreachCatalog::DATED_CAMPAIGN_EVENT, ['campaign_key' => OutreachCatalog::DATED_CAMPAIGN_KEY, 'offer_id' => 999], RelativeTime::parseInstant('2026-12-14T18:00:00Z')));
        $this->assertNull(OutreachCatalog::cycleKey(OutreachCatalog::DATED_CAMPAIGN_EVENT, ['campaign_key' => 'another_campaign'], RelativeTime::parseInstant('2026-12-14T18:00:00Z')));
        $this->assertNull(OutreachCatalog::cycleKey(OutreachCatalog::DATED_CAMPAIGN_EVENT, ['offer_id' => 1], RelativeTime::parseInstant('2026-12-14T18:00:00Z')));
    }

    public function test_trigger_acepta_solo_id_real_positivo_y_finalidad_comercial(): void
    {
        $content = $this->content();
        $r = StrategyContent::fromArray($content);
        $this->assertNotNull($r['canonical'], json_encode($r['errors']));
        $this->assertSame(OutreachCatalog::CAMPAIGN_VERSION, OutreachCatalog::versionForContent($r['canonical']));
        foreach ([0, -1, '1', null, 2147483648] as $bad) {
            $content['trigger']['params']['offer_id'] = $bad;
            $this->assertNull(StrategyContent::fromArray($content)['canonical']);
        }
        $content = $this->content();
        $content['purpose'] = 'collections';
        $this->assertNull(StrategyContent::fromArray($content)['canonical']);
        $this->assertSame('compatible', OutreachCatalog::compatibility([], [['key' => OutreachCatalog::DATED_CAMPAIGN_EVENT, 'keyVersion' => 1]])['result']);
    }

    private function content(): array
    {
        return [
            'format' => StrategyContent::FORMAT, 'goal' => 'reactivate', 'purpose' => 'commercial', 'priority' => 60,
            'trigger' => ['event' => OutreachCatalog::DATED_CAMPAIGN_EVENT, 'params' => ['offer_id' => 1]],
            'audience' => ['fact' => 'subject.is_minor', 'op' => 'eq', 'value' => false],
            'success' => ['fact' => 'membership.active', 'op' => 'eq', 'value' => true],
            'sequence' => [['id' => 'invitation', 'delay' => ['n' => 0, 'unit' => 'hours', 'from' => 'enrollment'], 'channels' => ['whatsapp_template'],
                'templates' => ['whatsapp_template' => ['uuid' => '00000000-0000-4000-8000-000000000001', 'hash' => str_repeat('a', 64)]]]],
            'limits' => ['maxTouches' => 1, 'newEnrollmentsPerDay' => 3, 'contactsPerDay' => 3, 'enrollmentDays' => 7, 'cooldownDays' => 0],
            'canary' => ['channel' => 'whatsapp'], 'studio' => ['kind' => 'baseline', 'catalogVersion' => StudioCatalog::VERSION, 'catalogHash' => StudioCatalog::hash()],
        ];
    }
}
