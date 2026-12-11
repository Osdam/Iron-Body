<?php

namespace App\Services\Outreach\Run\Canary;

use RuntimeException;

final class CanaryAuthorizationDenied extends RuntimeException
{
    public function __construct(public readonly string $reason = 'canary_authorization_unverifiable')
    {
        parent::__construct($reason);
    }
}
