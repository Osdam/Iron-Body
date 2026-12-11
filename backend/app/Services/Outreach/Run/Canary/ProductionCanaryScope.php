<?php

namespace App\Services\Outreach\Run\Canary;

final readonly class ProductionCanaryScope implements CanaryScope
{
    public function profile(): array
    {
        return [
            'exercise_key' => 'wa-expiry-v1-20261212',
            'version_uuid' => '84b66c79-7111-488e-bb4f-b332b041dd4c',
            'content_hash' => 'b6270ed50ce2c8232f37dc62710ac9b1d1a6d88d2ab37beca92e07fa61bf955d',
            'template_uuid' => '105ba413-5cb8-4a20-8239-73ee4dd53631',
            'template_hash' => '31f40ce7d70cc63ba2b321d793421f16620771dfe02e4f417a0c5c699b04ab6d',
            'member_ids' => [913, 5846, 6431], 'canary_ids' => [2, 3, 4],
            'waba_id' => '1381789767207733', 'phone_number_id' => '1223144674217717',
            'legal_version' => 'c9-wa-comercial/2026-12-10.2',
            'legal_hash' => '353d28f15d8a034f74a26c5fc143436e72bfcf130ad78038f9db4bcde54b9ab8',
        ];
    }
}
