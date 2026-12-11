<?php

namespace App\Http\Controllers\Crm\CommercialAutomation;

use App\Http\Controllers\Controller;
use App\Services\Outreach\Run\OutreachAccess;
use App\Services\Outreach\Run\OutreachException;
use App\Services\Outreach\Run\OutreachWhatsappDestinationPreparation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;

final class OutreachWhatsappDestinationController extends Controller
{
    public const ROUTES = [
        ['GET', 'whatsapp-destinations/preparation', OutreachAccess::VIEW],
        ['POST', 'whatsapp-destinations/preparation', OutreachAccess::CONSENTS_CONFIRM],
    ];

    public const ROUTE_COUNT = 2;

    public static function authorizationMap(): array
    {
        $map = [];
        foreach (self::ROUTES as [$method, $path, $permission]) {
            $map["{$method} api/admin/commercial-automation/{$path}"] = $permission;
        }

        return $map;
    }

    public static function routes(): void
    {
        Route::get('whatsapp-destinations/preparation', [self::class, 'show'])->middleware('throttle:ultron-studio-read');
        Route::post('whatsapp-destinations/preparation', [self::class, 'store'])->middleware('throttle:ultron-studio-write');
    }

    /** memberId es members.id; no se confunde con users.id de la API C9 anterior. */
    public function show(Request $request, OutreachWhatsappDestinationPreparation $preparation): JsonResponse
    {
        OutreachAccess::require($request, OutreachAccess::VIEW);
        $data = self::validated($request->query(), ['memberId' => ['required', 'integer', 'min:1', 'max:999999999999'], 'legalProfile' => ['sometimes', 'nullable', 'in:total_access_offer']]);

        return response()->json($preparation->status($request, (int) $data['memberId'], $data['legalProfile'] ?? null));
    }

    public function store(Request $request, OutreachWhatsappDestinationPreparation $preparation): JsonResponse
    {
        OutreachAccess::require($request, OutreachAccess::CONSENTS_CONFIRM);
        $data = self::validated($request->all(), [
            'memberId' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'legalProfile' => ['sometimes', 'nullable', 'in:total_access_offer'],
            'mode' => ['required', 'in:create,reuse'],
            'leadId' => ['sometimes', 'required_if:mode,reuse', 'integer', 'min:1', 'max:999999999999'],
            'phoneRef' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'clientRequestId' => ['required', 'string', 'uuid'],
            'authorizationReference' => ['required', 'string', 'min:10', 'max:180'],
            'evidence' => ['required', 'string', 'min:10', 'max:300'],
            'identityAttested' => ['required', 'accepted'],
            'numberOwnershipAttested' => ['required', 'accepted'],
        ]);
        if (array_diff(array_keys($request->all()), array_keys($data)) !== []) {
            throw OutreachException::invalid(['destination' => ['unsupported_fields']]);
        }
        $data['memberId'] = (int) $data['memberId'];
        if (isset($data['leadId'])) {
            $data['leadId'] = (int) $data['leadId'];
        }
        // accepted admite 'yes'/1; el servicio solo acepta true explícito.
        $data['identityAttested'] = filter_var($data['identityAttested'], FILTER_VALIDATE_BOOLEAN);
        $data['numberOwnershipAttested'] = filter_var($data['numberOwnershipAttested'], FILTER_VALIDATE_BOOLEAN);
        $result = $preparation->prepare($request, $data);
        $status = $result['http'];
        unset($result['http']);

        return response()->json($result, $status);
    }

    private static function validated(array $data, array $rules): array
    {
        $validation = Validator::make($data, $rules);
        if ($validation->fails()) {
            throw OutreachException::invalid(array_map(static fn (): array => ['invalid'], $validation->errors()->toArray()));
        }

        return $validation->validated();
    }
}
