<?php

namespace Tests\Support;

use App\Models\MarketingMessage;
use App\Services\Marketing\MarketingKnowledgeBaseService;
use App\Services\Marketing\SalesIntents;
use App\Services\Marketing\Ultron\CommercialTurnPolicy;
use App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler;
use App\Services\Marketing\Ultron\UltronDecideToken;
use App\Services\Marketing\Ultron\UltronPlansOverview;
use App\Services\Marketing\Ultron\UltronTurnPolicyReader;
use App\Services\UltronStudio\StudioPromptBundle;

/**
 * A compiler-8 turn already in flight when compiler 9 is deployed.
 *
 * Production does not offer an old publication under a new compiler. These
 * regression tests instead retain the real current decision and explicitly
 * issue its historical stamp with compile(..., 8), so check/commit continue
 * exercising their old-token compatibility. This is never a generation or
 * acceptance measurement, nor an assertion that today's decide offers c8.
 */
trait HistoricalListTurn
{
    protected function historicalListTurn(array $decide, MarketingMessage $message): array
    {
        if (($decide['studio_prompts']['mode'] ?? null) !== 'studio') {
            return $decide;
        }
        $verified = app(UltronDecideToken::class)->peek($decide['decide_token'], (int) $message->conversation_id, (int) $message->id);
        $this->assertTrue($verified['valid']);
        $extra = $verified['extra'];
        $stamp = $extra['sp'];
        $governed = array_replace(UltronPromptCompiler::BASELINE, [
            UltronPromptCompiler::TONE => $stamp['t'] ?? UltronPromptCompiler::BASELINE[UltronPromptCompiler::TONE],
            UltronPromptCompiler::MAX_CHARS => $stamp['n'] ?? UltronPromptCompiler::BASELINE[UltronPromptCompiler::MAX_CHARS],
        ]);
        $compiled = UltronPromptCompiler::compile($governed, 8);
        $this->assertSame(8, $compiled['compiler'], 'historical list regression uses a genuinely compiled c8 bundle');
        $extra['sp']['h'] = $compiled['bundleHash'];
        if (isset($extra['sp']['k'])) {
            $extra['sp']['k'] = 8;
        }
        $decide['studio_prompts']['compiler'] = 8;
        $decide['studio_prompts']['bundle_hash'] = $compiled['bundleHash'];
        $decide['studio_prompts']['roles'] = $compiled['roles'];
        // P1-P4 deliberately changed today's decision. Reconstruct the old
        // policy with its actual pure implementation, not merely a k=8 label
        // over the current policy/authority. This fixture is never acceptance.
        $catalog = app(MarketingKnowledgeBaseService::class)->activePlans();
        $conversation = $message->conversation;
        $policy = app(UltronTurnPolicyReader::class)->read($conversation, (string) $message->body,
            (string) ($decide['decision']['intent'] ?? SalesIntents::UNKNOWN), $catalog)['policy'];
        $projection = [];
        foreach (array_keys($decide['context']['commercial_turn_policy']) as $key) {
            if (! in_array($key, ['commercial_policy', 'plans_overview'], true)) {
                $projection[$key] = $policy[$key] ?? null;
            }
        }
        unset($extra['po']);
        if (($extra['sp']['m'] ?? null) === 'studio' && ($extra['sp']['o'] ?? null) === 1
            && CommercialTurnPolicy::pideElPanorama((string) $message->body, $policy, $decide['context']['resolved_reference'] ?? [])) {
            $selected = UltronPlansOverview::select($policy, $catalog);
            if (count($selected) >= UltronPlansOverview::MIN_MARKERS) {
                $extra['po'] = $selected;
                $projection['plans_overview'] = ['plans' => UltronPlansOverview::items($selected, $catalog, false),
                    'price_asked' => ($decide['decision']['intent'] ?? null) === SalesIntents::PRICING_QUESTION
                        || CommercialTurnPolicy::preguntaPorPrecio((string) $message->body)];
            }
        }
        $decide['context']['commercial_turn_policy'] = $projection;
        unset($extra['cc'], $decide['context']['commercial_runtime'], $decide['context']['commercial_facts']);
        $this->assertArrayNotHasKey('commercial_policy', $decide['context']['commercial_turn_policy']);
        $this->assertArrayNotHasKey('commercial_runtime', $decide['context']);
        $this->assertArrayNotHasKey('cc', $extra);
        $decide['decide_token'] = app(UltronDecideToken::class)->issue((int) $message->conversation_id, (int) $message->id,
            $decide['commercial_phase'], $decide['allowed_transitions'], $decide['knowledge_version'], $extra)['token'];

        return $decide;
    }

    protected static function historicalListBundle(array $governed, ?string $version = null, ?string $contentHash = null): array
    {
        $compiled = UltronPromptCompiler::compile($governed, 8);
        $bundle = StudioPromptBundle::rolesFor($governed, $version, $contentHash);
        $bundle['roles'] = $compiled['roles'];
        $bundle['bundleHash'] = $compiled['bundleHash'];
        $bundle['sp']['h'] = $compiled['bundleHash'];
        if (isset($bundle['sp']['k'])) {
            $bundle['sp']['k'] = 8;
        }

        return $bundle;
    }
}
