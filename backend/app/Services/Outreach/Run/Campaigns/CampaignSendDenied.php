<?php

namespace App\Services\Outreach\Run\Campaigns;

final class CampaignSendDenied extends \RuntimeException
{
    public function __construct(public readonly string $reason = 'campaign_send_not_authorized')
    {
        parent::__construct($reason);
    }
}
