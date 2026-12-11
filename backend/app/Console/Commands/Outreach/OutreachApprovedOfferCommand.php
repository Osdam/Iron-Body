<?php

namespace App\Console\Commands\Outreach;

use App\Models\Admin;
use App\Services\Outreach\Run\Offers\ApprovedOfferAuthorization;
use App\Services\Outreach\Run\Offers\ApprovedOfferDenied;
use Illuminate\Console\Command;
use Throwable;

/** Official business-source procedure; no operation sends, opens Gate or grants LIVE. */
final class OutreachApprovedOfferCommand extends Command
{
    protected $signature = 'outreach:approved-offer
        {action : status|prepare|approve|bind-strategy|revoke}
        {--by= : Genuine CRM actor}
        {--uuid= : Existing approved-offer UUID}
        {--request= : Idempotent preparation UUID}
        {--strategy-version= : Authentic frozen strategy-version UUID}
        {--evidence= : Private JSON proposal or authentic approval references}
        {--reason= : Authentic revocation reason, 10-300 characters}';

    protected $description = 'Prepares and reviews only the exact TOTAL ACCESS business offer; all sending gates stay independent.';

    public function handle(ApprovedOfferAuthorization $authority): int
    {
        try {
            $action = (string) $this->argument('action');
            if ($action === 'status') {
                $result = $authority->status();
            } else {
                $id = $this->option('by');
                if (! is_string($id) || ! ctype_digit($id) || ! ($actor = Admin::find((int) $id))) {
                    throw new ApprovedOfferDenied('approved_offer_actor_required');
                }
                $result = match ($action) {
                    'prepare' => $authority->prepare($actor, (string) $this->option('request'), $this->evidence()),
                    'approve' => $authority->approve($actor, (string) $this->option('uuid'), $this->evidence()),
                    'bind-strategy' => $authority->bindStrategy($actor, (string) $this->option('uuid'), (string) $this->option('strategy-version')),
                    'revoke' => $authority->revoke($actor, (string) $this->option('uuid'), (string) $this->option('reason')),
                    default => throw new ApprovedOfferDenied('approved_offer_action_invalid'),
                };
            }
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (ApprovedOfferDenied $e) {
            $this->error('NO SE APLICA: '.$e->reason);

            return 2;
        } catch (Throwable) {
            $this->error('NO SE APLICA: approved_offer_operation_unverifiable; review private evidence.');

            return 1;
        }
    }

    private function evidence(): array
    {
        $path = $this->option('evidence');
        if (! is_string($path) || realpath($path) !== $path || ! is_file($path) || is_link($path) || filesize($path) > 32768 || (fileperms($path) & 0007) !== 0) {
            throw new ApprovedOfferDenied('approved_offer_private_evidence_required');
        }
        $data = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || array_is_list($data)) {
            throw new ApprovedOfferDenied('approved_offer_evidence_invalid');
        }

        return $data;
    }
}
