<?php

/*
|--------------------------------------------------------------------------
| Autorizaciones de contacto por canal (C9; Enmienda C9 del contrato H9)
|--------------------------------------------------------------------------
| Lo lee App\Services\Outreach\Run\OutreachConsentConfig. Lo decide el
| PROPIETARIO con su asesoría (P9-14, P9-15); nada de esto lo fija el código.
|
| EL TEXTO LEGAL que la persona acepta, por finalidad (WhatsApp). HOY NO
| EXISTE: mientras una finalidad no tenga versión y texto válidos, registrar y
| confirmar autorizaciones de esa finalidad responden 409
| `consent_legal_text_missing` y no escriben nada (falla cerrado). Retirar y
| rechazar funcionan siempre. La huella que se guarda es el sha256 del texto
| EXACTO (bytes tal cual, sin normalizar): cambiar una coma es otro texto y
| necesita otra versión.
|  - versión: `^[A-Za-z0-9][A-Za-z0-9._:/-]{0,47}$` (p. ej.
|    `c9-whatsapp-comercial/2026-12-01.1`);
|  - texto: UTF-8, de 1 a 4 000 caracteres, sin controles salvo el salto de línea.
|
| LAS FUENTES admitidas para REGISTRAR (D7): un subconjunto de las del libro
| (`contract_checkbox`, `reception_form`, `member_request`). Retirar admite
| siempre las tres.
*/

return [
    // Perfil acelerado: solo el libro C9 confirmado autoriza WhatsApp comercial.
    // Apagado por defecto para conservar el perfil anterior. Un valor explícito
    // ilegible exige prueba, nunca rebaja el control. No afecta ULTRON General.
    'require_confirmed_whatsapp_commercial' => env('OUTREACH_CONSENT_REQUIRE_CONFIRMED_WHATSAPP_COMMERCIAL', false) !== false,

    // Perfil independiente: nunca hereda el texto ni las autorizaciones de vencimiento.
    'profiles' => [
        'enabled' => env('OUTREACH_CONSENT_PROFILES_ENABLED', false) === true,
        'total_access_offer' => [
            'version' => env('OUTREACH_CONSENT_TOTAL_ACCESS_VERSION'),
            'text' => env('OUTREACH_CONSENT_TOTAL_ACCESS_TEXT'),
            // Registro de servidor aprobado, UUID de estrategia -> versión y hash exactos.
            'strategies' => json_decode((string) env('OUTREACH_CONSENT_TOTAL_ACCESS_STRATEGIES_JSON', '{}'), true),
        ],
    ],

    'legal' => [
        'commercial' => [
            'version' => env('OUTREACH_CONSENT_LEGAL_COMMERCIAL_VERSION'),
            'text' => env('OUTREACH_CONSENT_LEGAL_COMMERCIAL_TEXT'),
        ],
        'collections' => [
            'version' => env('OUTREACH_CONSENT_LEGAL_COLLECTIONS_VERSION'),
            'text' => env('OUTREACH_CONSENT_LEGAL_COLLECTIONS_TEXT'),
        ],
        'service' => [
            'version' => env('OUTREACH_CONSENT_LEGAL_SERVICE_VERSION'),
            'text' => env('OUTREACH_CONSENT_LEGAL_SERVICE_TEXT'),
        ],
    ],

    'sources' => ['contract_checkbox', 'reception_form', 'member_request'],
];
