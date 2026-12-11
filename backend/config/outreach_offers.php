<?php

return [
    // An approved business offer is not permission to send or to resume General.
    'enabled' => env('OUTREACH_APPROVED_OFFERS_ENABLED', false) === true,
];
