<?php

namespace App\Services\Outreach\Run\Offers;

use App\Exceptions\UltronStudioException;

final class ApprovedOfferDenied extends UltronStudioException
{
    public function __construct(public readonly string $reason = 'approved_offer_unverifiable')
    {
        parent::__construct('La oferta aprobada no está disponible para esta operación.', $reason, 409);
    }
}
