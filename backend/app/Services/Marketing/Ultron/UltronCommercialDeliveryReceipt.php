<?php

namespace App\Services\Marketing\Ultron;

use App\Models\MarketingAiAction;
use App\Models\MarketingConversation;
use App\Models\MarketingMessage;
use App\Models\Plan;
use App\Services\Marketing\MobileAppCatalog;
use App\Services\Marketing\SalesAgentDecisionSchema;
use App\Services\Marketing\SalesConversationReplyService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reconcile accepted delivery from its durable, server-owned execution context.
 * No inference, replacement text or live plan catalogue is read here. An
 * external provider acknowledgement is already persisted before this runs.
 */
final class UltronCommercialDeliveryReceipt
{
    public const CONTRACT = 'ultron-commercial-delivery/1';

    public function __construct(
        private readonly ConversationMemoryService $memory,
        private readonly LeadProfileService $profile,
    ) {}

    public function reconcile(MarketingMessage $outbound): void
    {
        $connection = $outbound->getConnectionName();
        DB::connection($connection)->transaction(function () use ($outbound, $connection): void {
            $message = MarketingMessage::on($connection)->find($outbound->id);
            if ($message === null || data_get($message->metadata, 'outbox_deferred') !== true
                || empty($message->meta_message_id) || ! in_array($message->status, ['sent', 'delivered', 'read'], true)) {
                return;
            }
            $actionId = filter_var(data_get($message->metadata, 'ai_action_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($actionId === false) {
                return;
            }
            $action = MarketingAiAction::on($connection)->whereKey($actionId)->lockForUpdate()->first();
            $context = data_get($action?->metadata, 'commercial_delivery_context');
            if ($context === null) {
                return; // Older/generic callers have no delivery journal to reconcile.
            }
            $context = self::readContext($context);
            $conversation = MarketingConversation::on($connection)->whereKey($message->conversation_id)->lockForUpdate()->first();
            $message = MarketingMessage::on($connection)->whereKey($message->id)->lockForUpdate()->firstOrFail();
            $source = MarketingMessage::on($connection)->find((int) $action->source_event_id);
            if ($conversation === null || $action->source_type !== UltronSource::INBOUND_MESSAGE
                || (int) $action->conversation_id !== (int) $conversation->id
                || (int) $action->lead_id !== (int) $conversation->lead_id
                || $source === null || (int) $source->conversation_id !== (int) $conversation->id
                || $source->direction !== MarketingMessage::DIRECTION_INBOUND
                || $source->sender_type !== MarketingMessage::SENDER_LEAD
                || $message->direction !== MarketingMessage::DIRECTION_OUTBOUND
                || empty($message->meta_message_id) || ! in_array($message->status, ['sent', 'delivered', 'read'], true)) {
                throw new InvalidArgumentException('commercial_delivery_source_mismatch');
            }
            $hash = hash('sha256', (string) $message->body);
            if (isset($context['body_sha256']) && ! hash_equals($context['body_sha256'], $hash)) {
                throw new InvalidArgumentException('commercial_delivery_body_mismatch');
            }
            $metadata = (array) $action->metadata;
            $recorded = $metadata['commercial_delivery_receipt'] ?? null;
            if ($recorded !== null) {
                if (($recorded['contract'] ?? null) !== self::CONTRACT || ($recorded['message_id'] ?? null) !== (int) $message->id) {
                    throw new InvalidArgumentException('commercial_delivery_receipt_conflict');
                }
                $this->markReceiptComplete($message);

                return;
            }
            // A receipt repairs durable facts, never rewinds a later customer
            // turn. The conversation lock serializes this check with every
            // other reconciliation; source ids give order independently of
            // callback time and questions that may legitimately be absent.
            $applyMemory = ! $this->hasNewerRecordedTurn($conversation, $action, $source);
            $at = now()->toIso8601String();
            $prices = [];
            $benefits = 0;
            $listedPlans = [];
            foreach ($context['plans'] as $entry) {
                $item = UltronPlansOverview::item((new Plan)->forceFill($entry));
                $singlePrice = $entry['id'] === $context['plan_id']
                    && str_contains((string) $message->body, (new SalesConversationReplyService)->formatCop((float) $entry['price']));
                // The fixed list names a plan in its own form («Name, $price COP»), journalled verbatim by the
                // commit. It proves the price only if it carries this entry's price and is in the accepted body.
                $listed = isset($entry['listed_as'])
                    && str_contains($entry['listed_as'], (new SalesConversationReplyService)->formatCop((float) $entry['price']))
                    && str_contains((string) $message->body, $entry['listed_as']);
                // A list entry: the model's list writes the canonical item, the fixed list its own form.
                if (str_contains((string) $message->body, $item) || $listed) {
                    $listedPlans[] = $entry['id'];
                }
                if (str_contains((string) $message->body, $item) || $singlePrice || $listed) {
                    $prices[] = $entry['id'];
                }
                // These are canonical facts confirmed as developed by the accepted
                // commercial evidence, not every benefit that happened to exist.
                foreach ($entry['benefits'] as $benefit) {
                    $benefits++;
                }
            }
            $app = $context['app_links_delivered'] && str_contains((string) $message->body, MobileAppCatalog::linksInline());
            if ($applyMemory) {
                $before = ConversationMemory::fromArray($context['before_memory']);
                $plan = null;
                foreach ($context['plans'] as $entry) {
                    if ($entry['id'] === $context['plan_id']) {
                        $plan = (new Plan)->forceFill($entry);
                    }
                }
                // A row journalled only because the body names its plan proves no delivery: it is not a plan
                // treated, it only tells the memory that the reply named several plans.
                $delivered = array_values(array_filter($context['plans'], static fn (array $entry): bool => $entry['id'] === $context['plan_id']
                    || $entry['benefits'] !== [] || isset($entry['listed_as'])
                    || str_contains((string) $message->body, UltronPlansOverview::item((new Plan)->forceFill($entry)))));
                $memory = $this->memory->recordSentTurn($conversation, $source, (string) $message->body, $plan,
                    $context['intent'], $context['resolution'], (int) $message->id, $context['last_resort'],
                    $context['tone'], acceptedPlans: $delivered, namedPlans: $context['plans']);
                foreach ($context['plans'] as $entry) {
                    if (in_array($entry['id'], $prices, true)) {
                        $memory->deliverPrice($entry['id'], $at, (int) $message->id);
                    }
                    foreach ($entry['benefits'] as $benefit) {
                        $memory->deliverBenefit($entry['id'], $benefit, $at);
                    }
                }
                // A list of several plans, the model's or the fixed one, leaves none of them in focus for a bare «sí».
                if (count($listedPlans) > 1) {
                    $memory->severalPlansListed($listedPlans, $at);
                }
                $conversation->forceFill(['memory' => $memory->toArray()])->save();
                $this->profile->absorb($conversation->fresh(), $source, $context['intent'], $before, $memory, acceptedPlans: $context['plans']);
                if ($app) {
                    $this->memory->recordAppLinksSent($conversation->fresh());
                }
            }
            $metadata['commercial_delivery_receipt'] = ['contract' => self::CONTRACT,
                'source_event_id' => (int) $source->id, 'memory_applied' => $applyMemory,
                'memory_skip_reason' => $applyMemory ? null : 'newer_turn_recorded',
                'message_id' => (int) $message->id, 'provider_message_id' => $message->meta_message_id,
                'body_sha256' => $hash, 'recorded_at' => $at, 'price_plan_ids' => $prices,
                'confirmed_benefits' => $benefits, 'app_links_delivered' => $app];
            $metadata['outbound'] = ['message_id' => (int) $message->id, 'provider_message_id' => $message->meta_message_id,
                'sent' => true, 'dry_run' => false, 'delivery_status' => $message->status];
            $action->forceFill(['status' => 'executed', 'metadata' => $metadata])->save();
            $this->markReceiptComplete($message);
        }, 1);
    }

    private function hasNewerRecordedTurn(MarketingConversation $conversation, MarketingAiAction $action, MarketingMessage $source): bool
    {
        if ((int) data_get($conversation->memory, 'last_user_question.message_id', 0) > (int) $source->id) {
            return true;
        }

        return $action->newQuery()->where('conversation_id', $conversation->id)
            ->where('source_type', UltronSource::INBOUND_MESSAGE)
            ->where('source_event_id', '>', $source->id)
            ->where(fn ($q) => $q->where('metadata->commercial_delivery_receipt->contract', self::CONTRACT)
                ->orWhere(fn ($accepted) => $accepted->where('metadata->outbound->sent', true)
                    ->whereNotNull('metadata->outbound->provider_message_id')
                    ->where('metadata->outbound->provider_message_id', '!=', '')))->exists();
    }

    private function markReceiptComplete(MarketingMessage $message): void
    {
        $metadata = (array) $message->metadata;
        $delivery = (array) ($metadata['outbox_delivery'] ?? []);
        $metadata['outbox_delivery'] = array_merge($delivery, ['receipt_pending' => false, 'receipt_state' => 'recorded', 'receipt_retry_at' => null]);
        $message->forceFill(['metadata' => $metadata])->save();
    }

    private static function readContext(mixed $context): array
    {
        $bad = static fn () => throw new InvalidArgumentException('commercial_delivery_context_invalid');
        if (! is_array($context) || ($context['contract'] ?? null) !== self::CONTRACT
            || ! in_array($context['intent'] ?? null, SalesAgentDecisionSchema::INTENTS, true)
            || ! array_key_exists('tone', $context) || ($context['tone'] !== null && ! is_string($context['tone']))
            || ! is_array($context['resolution'] ?? null) || ! is_bool($context['last_resort'] ?? null)
            || ! array_key_exists('plan_id', $context) || ($context['plan_id'] !== null && (! is_int($context['plan_id']) || $context['plan_id'] < 1))
            || ! is_array($context['plans'] ?? null) || ! array_is_list($context['plans']) || count($context['plans']) > 128
            || ! is_array($context['before_memory'] ?? null) || ! is_bool($context['app_links_delivered'] ?? null)) {
            $bad();
        }
        if (isset($context['body_sha256']) && (! is_string($context['body_sha256']) || preg_match('/^[a-f0-9]{64}$/D', $context['body_sha256']) !== 1)) {
            $bad();
        }
        $ids = [];
        foreach ($context['plans'] as $p) {
            if (! is_array($p) || ! is_int($p['id'] ?? null) || $p['id'] < 1 || isset($ids[$p['id']])
                || ! is_string($p['name'] ?? null) || trim($p['name']) === '' || mb_strlen($p['name']) > 255
                || ! is_numeric($p['price'] ?? null) || (float) $p['price'] <= 0
                || ! is_int($p['duration_days'] ?? null) || $p['duration_days'] < 1
                || ! is_array($p['benefits'] ?? null) || ! array_is_list($p['benefits']) || count($p['benefits']) > 64
                || (array_key_exists('listed_as', $p) && (! is_string($p['listed_as']) || trim($p['listed_as']) === '' || mb_strlen($p['listed_as']) > 512))) {
                $bad();
            }
            foreach ($p['benefits'] as $b) {
                if (! is_string($b) || trim($b) === '' || mb_strlen($b) > 2048) {
                    $bad();
                }
            }
            $ids[$p['id']] = true;
        }
        if ($context['plan_id'] !== null && ! isset($ids[$context['plan_id']])) {
            $bad();
        }

        return $context;
    }
}
