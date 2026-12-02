<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Admin\TrainerAdminController;
use App\Http\Controllers\Controller;
use App\Http\Resources\TrainerResource;
use App\Models\MemberTrainerAssignment;
use App\Models\PaymentReclassification;
use App\Models\Trainer;
use App\Models\TrainerCommissionAgreement;
use App\Models\TrainerReview;
use App\Models\TrainerRole;
use App\Models\ValuationAppointment;
use App\Services\NotificationService;
use App\Services\RealtimeEvents;
use App\Services\Trainer\TrainerProfileService;
use App\Support\Access\AdminActor;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TrainerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if ($request->boolean('admin')) {
            return $this->adminIndex($request);
        }

        $trainers = Trainer::whereIn('status', ['active', 'Activo', 'activo'])
            ->with(['ratings'])
            ->get()
            ->sortByDesc(fn (Trainer $t) => $t->ratings->avg('rating'))
            ->values();

        return response()->json([
            'data' => TrainerResource::collection($trainers),
        ]);
    }

    private function adminIndex(Request $request)
    {
        $query = Trainer::query();

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = '%'.$request->input('search').'%';
            $query->where(function ($q) use ($term) {
                $q->where('full_name', 'like', $term)
                    ->orWhere('main_specialty', 'like', $term)
                    ->orWhere('email', 'like', $term);
            });
        }

        $items = $query
            ->withAvg('reviews', 'rating')
            ->withCount('reviews')
            ->withCount(['professionalSessions as active_sessions_count' => fn ($q) => $q->whereNull('revoked_at')])
            ->with(['reviews.member:id,full_name', 'roleAssignments'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json($items->map(fn ($t) => $this->serialize($t)));
    }

    public function show(Request $request, Trainer $trainer)
    {
        if ($request->boolean('admin')) {
            return response()->json($this->serialize($this->loadProfessional($trainer)));
        }

        if (! $trainer->isActive()) {
            abort(404);
        }

        $trainer->load(['reviews.member.user'])
            ->loadAvg('reviews', 'rating')
            ->loadCount('reviews');

        return response()->json([
            'ok' => true,
            'data' => array_merge(
                $this->serializeMobile($trainer, $this->rankPosition($trainer)),
                [
                    'reviews' => $trainer->reviews
                        ->sortByDesc('created_at')
                        ->values()
                        ->map(fn (TrainerReview $review): array => [
                            'id' => $review->id,
                            'member_id' => $review->member_id,
                            'member_name' => $review->member?->full_name ?: $review->member?->user?->name,
                            'rating' => (int) $review->rating,
                            'comment' => $review->comment,
                            'created_at' => optional($review->created_at)->toIso8601String(),
                        ])
                        ->all(),
                ]
            ),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validateInput($request, true);

        // Crear el entrenador Y vincular su identidad/rol en una sola transacción:
        // el mismo módulo /trainers queda integrado con el portal profesional, sin
        // CRUD ni tabla paralela. Idempotente y anti-duplicado por documento.
        $trainer = DB::transaction(function () use ($validated) {
            $trainer = Trainer::create($this->mapInput($validated));
            $this->syncProfessional($trainer, $validated);

            return $trainer;
        });

        // Notificación de entrenador creado (ADITIVO; no afecta la creación).
        app(NotificationService::class)->notifyTrainerCreated($trainer);

        return response()->json($this->serialize($this->loadProfessional($trainer)), 201);
    }

    public function update(Request $request, Trainer $trainer)
    {
        $validated = $this->validateInput($request, false);
        $confirm = $request->validate([
            'confirm_deactivation' => 'sometimes|boolean',
            'deactivation_reason' => 'sometimes|nullable|string|max:500',
        ]);
        $wasActive = $trainer->isActive();

        // Pasar a inactivo es la BAJA: la retención borra rostro y PIN y no
        // se deshace. Sin `confirm_deactivation` se rechaza sin tocar nada
        // (incidente del 30-11: dos toques en el botón de estado). Se decide
        // bajo cerrojo de la fila, con el estado que hay en ese momento.
        $rechazo = DB::transaction(function () use ($trainer, $validated, $confirm, &$wasActive): ?JsonResponse {
            $fila = Trainer::query()->whereKey($trainer->getKey())->lockForUpdate()->firstOrFail();
            $wasActive = $fila->isActive();
            $attributes = $this->mapInput($validated);
            if ($wasActive && array_key_exists('status', $attributes)
                && ! (clone $fila)->forceFill(['status' => $attributes['status']])->isActive()
                && ! ($confirm['confirm_deactivation'] ?? false)) {
                return TrainerAdminController::confirmationRequired($fila);
            }

            $trainer->setRawAttributes($fila->getAttributes(), true);
            $trainer->fill($attributes)->save();
            $this->syncProfessional($trainer, $validated);

            return null;
        });
        if ($rechazo !== null) {
            return $rechazo;
        }

        // Si la edición dejó al entrenador inactivo, se corta el acceso
        // profesional al instante (revoca sesiones). Conserva miembro/historial.
        app(TrainerProfileService::class)->revokeOnDeactivation(
            $trainer,
            $wasActive,
            'api_trainers',
            AdminActor::id($request),
            AdminActor::label($request),
            $confirm['deactivation_reason'] ?? null,
        );

        // Notificación de entrenador actualizado (ADITIVO; idempotente por hash).
        app(NotificationService::class)->notifyTrainerUpdated($trainer);

        return response()->json($this->serialize($this->loadProfessional($trainer)));
    }

    /**
     * Vincula el entrenador a su identidad (creándola si no existe, REUSANDO la
     * del miembro si comparten documento) y sincroniza roles si vienen en el
     * formulario. Es el puente del módulo /trainers existente con el portal.
     * Idempotente; nunca crea dos identidades para el mismo documento.
     */
    private function syncProfessional(Trainer $trainer, array $validated): void
    {
        $roles = array_key_exists('roles', $validated) ? ($validated['roles'] ?? []) : null;
        app(TrainerProfileService::class)->linkIdentityAndRoles($trainer, $roles, 'api_trainers');
    }

    private function loadProfessional(Trainer $trainer): Trainer
    {
        return $trainer->loadAvg('reviews', 'rating')
            ->loadCount('reviews')
            ->loadCount(['professionalSessions as active_sessions_count' => fn ($q) => $q->whereNull('revoked_at')])
            // Sin cargar `reviews` aquí, serialize() veía la relación descargada y
            // devolvía recentReviews=[]: el detalle del entrenador nunca mostraba
            // las calificaciones, aunque el listado sí.
            ->load(['roleAssignments', 'reviews.member:id,full_name']);
    }

    /**
     * Borra un entrenador SOLO si nada que la base protege cuelga de él. Si
     * algo lo impide, 409 con el motivo y la alternativa: desactivarlo.
     *
     * Lo que lo impide son las llaves RESTRICT, directas o al final de la
     * cascada de sus acuerdos de piso (comprobado en el catálogo de
     * PostgreSQL y de SQLite; el resto de llaves hacia `trainers` son CASCADE
     * o SET NULL):
     *   · sus valoraciones (`valuation_appointments.trainer_id`);
     *   · una reclasificación de cobros enlazada a uno de sus acuerdos o a un
     *     cobro de ellos (`payment_reclassifications.agreement_id` y
     *     `charge_id`). Es la constancia de una corrección contable y no se
     *     borra; antes, el borrado en cascada del acuerdo chocaba con ella y
     *     salía un 500.
     *
     * EL AVISO «Entrenador eliminado» SALE DESPUÉS DEL COMMIT, nunca antes.
     * Antes se emitía antes de borrar, y si el borrado fallaba quedaba un aviso
     * de algo que seguía existiendo. El modelo en memoria conserva nombre e id,
     * que es lo único que el aviso necesita. Lo que audita el observador al
     * borrar (WorkforceProfileObserver: retirada de rostro y PIN) corre dentro
     * de la transacción, así que tampoco queda si el borrado no se completa.
     *
     * Bajo cerrojo de la fila, como PlanController::destroy(): lo que se cree a
     * la vez apuntando a este entrenador espera a que se decida. Y si algo se
     * cuela entre la comprobación y el borrado —una reclasificación hecha en
     * ese instante, o una llave RESTRICT nueva que esto no conozca—, la
     * violación de llave foránea también responde 409, sin aviso.
     */
    public function destroy(Trainer $trainer)
    {
        try {
            $rechazo = DB::transaction(function () use ($trainer): ?JsonResponse {
                $fila = Trainer::query()->whereKey($trainer->id)->lockForUpdate()->first();
                if ($fila === null) {
                    return response()->json(['ok' => false, 'message' => 'El entrenador ya no existe.'], 404);
                }

                $motivo = $this->deletionBlocker($fila);
                if ($motivo !== null) {
                    return response()->json($motivo, 409);
                }

                $fila->delete();

                // Solo si la transacción se confirma. Sin transacción por fuera
                // (una petición HTTP) corre justo tras este commit; dentro de
                // otra, tras el de esa. `notifyTrainerDeleted` no lanza.
                DB::afterCommit(fn () => app(NotificationService::class)->notifyTrainerDeleted($fila));

                return null;
            });
        } catch (QueryException $e) {
            if (! $this->isForeignKeyViolation($e)) {
                throw $e;
            }
            $rechazo = response()->json([
                'ok' => false,
                'code' => 'trainer_has_history',
                'message' => 'Este entrenador tiene historial que impide eliminarlo. Desactívalo en lugar de eliminarlo.',
            ], 409);
        }

        return $rechazo ?? response()->json(null, 204);
    }

    /**
     * Por qué no se puede borrar este entrenador, o null si se puede.
     *
     * @return array{ok: false, code: string, message: string}|null
     */
    private function deletionBlocker(Trainer $trainer): ?array
    {
        // Sus asignaciones de socios son la trazabilidad de a quién atendió;
        // la llave es CASCADE y el borrado las perdería. Se da de baja.
        if (MemberTrainerAssignment::query()->where('trainer_id', $trainer->id)->exists()) {
            return [
                'ok' => false,
                'code' => 'trainer_has_members',
                'message' => 'Este entrenador tiene o tuvo socios asignados. Dalo de baja y transfiere sus socios en lugar de eliminarlo.',
            ];
        }

        // Sus acuerdos de piso arrastran cobros (CASCADE): es historia contable.
        if (TrainerCommissionAgreement::query()->where('trainer_id', $trainer->id)->exists()) {
            return [
                'ok' => false,
                'code' => 'trainer_has_agreements',
                'message' => 'Este entrenador tiene acuerdos de personalizados con su historial de cobros. Dalo de baja en lugar de eliminarlo.',
            ];
        }

        // Sus valoraciones son historial de socios y la FK no deja borrarlo.
        if (ValuationAppointment::query()->where('trainer_id', $trainer->id)->exists()) {
            return [
                'ok' => false,
                'code' => 'trainer_has_valuations',
                'message' => 'Este entrenador tiene valoraciones en la agenda o en su historial. Desactívalo en lugar de eliminarlo.',
            ];
        }

        // El cobro tiene su propia llave hacia la constancia: se mira también
        // por ahí, aunque hoy la reclasificación enlace siempre los dos.
        $reclasificado = PaymentReclassification::query()
            ->where(fn ($q) => $q
                ->whereHas('agreement', fn ($a) => $a->where('trainer_id', $trainer->id))
                ->orWhereHas('charge.agreement', fn ($a) => $a->where('trainer_id', $trainer->id)))
            ->exists();
        if ($reclasificado) {
            return [
                'ok' => false,
                'code' => 'trainer_has_reclassifications',
                'message' => 'Este entrenador tiene un piso que salió de reclasificar un cobro, y esa constancia contable no se borra. '
                    .'Desactívalo en lugar de eliminarlo.',
            ];
        }

        return null;
    }

    /**
     * 23503 es la violación de llave foránea en PostgreSQL. SQLite (la suite)
     * la reporta como el 23000 genérico de integridad y solo la distingue el
     * mensaje, igual que Laravel distingue allí las de unicidad.
     */
    private function isForeignKeyViolation(QueryException $e): bool
    {
        return (string) ($e->errorInfo[0] ?? '') === '23503'
            || str_contains((string) ($e->errorInfo[2] ?? ''), 'FOREIGN KEY constraint failed');
    }

    public function rate(Request $request, Trainer $trainer): JsonResponse
    {
        if (! $trainer->is_active) {
            abort(404);
        }

        $data = $request->validate([
            'rating' => 'required|numeric|min:1|max:5',
            'comment' => 'nullable|string|max:500',
        ], [
            'rating.min' => 'La calificación debe estar entre 1 y 5',
            'rating.max' => 'La calificación debe estar entre 1 y 5',
        ]);

        $member = $request->attributes->get('auth_member');

        $trainer->ratings()->updateOrCreate(
            ['member_id' => $member->id],
            [
                'rating' => round($data['rating'], 1),
                'comment' => $data['comment'] ?? null,
            ]
        );

        $trainer->load('ratings');

        // El ranking cambió → refresca el módulo para todos en vivo.
        RealtimeEvents::rankingChanged();

        // Aviso al CRM: es lo que recarga el módulo de Entrenadores en vivo
        // (rankingChanged solo llega a la app, no al panel).
        app(NotificationService::class)->notifyTrainerReviewed(
            $trainer,
            $member,
            $data['rating'],
            $data['comment'] ?? null,
        );

        return response()->json([
            'data' => new TrainerResource($trainer),
        ]);
    }

    public function review(Request $request, Trainer $trainer)
    {
        if (! $trainer->isActive()) {
            return response()->json([
                'message' => 'Solo puedes calificar entrenadores activos.',
            ], 422);
        }

        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $review = $trainer->reviews()->updateOrCreate(
            ['member_id' => $validated['member_id']],
            [
                'rating' => $validated['rating'],
                'comment' => $validated['comment'] ?? null,
            ]
        );

        $trainer->loadAvg('reviews', 'rating')->loadCount('reviews');

        // El ranking cambió → refresca el módulo para todos en vivo.
        RealtimeEvents::rankingChanged();

        app(NotificationService::class)->notifyTrainerReviewed(
            $trainer,
            $review->member,
            $validated['rating'],
            $validated['comment'] ?? null,
        );

        return response()->json([
            'ok' => true,
            'message' => 'Calificación registrada.',
            'data' => [
                'trainer_id' => $trainer->id,
                'member_id' => (int) $review->member_id,
                'rating' => (int) $review->rating,
                'comment' => $review->comment,
                'trainer_rating' => $this->ratingValue($trainer),
                'reviews_count' => (int) $trainer->reviews_count,
            ],
        ]);
    }

    private function validateInput(Request $request, bool $required): array
    {
        return $request->validate([
            'fullName' => $required ? 'required|string|max:255' : 'sometimes|string|max:255',
            'document' => 'sometimes|nullable|string|max:50',
            'phone' => 'sometimes|nullable|string|max:30',
            'email' => 'sometimes|nullable|email|max:255',
            'birthDate' => 'sometimes|nullable|date',
            'mainSpecialty' => 'sometimes|nullable|string|max:255',
            'specialties' => 'sometimes|nullable|array',
            'experienceYears' => 'sometimes|nullable|integer|min:0|max:80',
            'contractType' => 'sometimes|nullable|string|max:100',
            // Sede y roles profesionales (aditivos: el portal usa estos campos).
            'location' => 'sometimes|nullable|string|max:120',
            'roles' => 'sometimes|array',
            'roles.*' => ['string', Rule::in(TrainerRole::ALL)],
            'status' => 'sometimes|nullable|string|max:50',
            'rating' => 'sometimes|nullable|numeric|min:0|max:5',
            'bio' => 'sometimes|nullable|string',
            'certifications' => 'sometimes|nullable',
            'avatarUrl' => 'sometimes|nullable|string',
            'bannerUrl' => 'sometimes|nullable|string',
            'availability' => 'sometimes|nullable|array',
        ]);
    }

    private function mapInput(array $data): array
    {
        $out = [];
        $directMap = [
            'fullName' => 'full_name',
            'document' => 'document',
            'phone' => 'phone',
            'email' => 'email',
            'birthDate' => 'birth_date',
            'mainSpecialty' => 'main_specialty',
            'specialties' => 'specialties',
            'experienceYears' => 'experience_years',
            'contractType' => 'contract_type',
            'location' => 'location',
            'status' => 'status',
            'rating' => 'rating',
            'bio' => 'bio',
            'certifications' => 'certifications',
            'avatarUrl' => 'avatar_url',
            'bannerUrl' => 'banner_url',
            'availability' => 'availability',
        ];
        foreach ($directMap as $camel => $snake) {
            if (array_key_exists($camel, $data)) {
                $out[$snake] = $data[$camel];
            }
        }
        if (array_key_exists('certifications', $out) && is_array($out['certifications'])) {
            $out['certifications'] = json_encode(array_values(array_filter(array_map(
                fn (mixed $item): string => trim((string) $item),
                $out['certifications']
            ))));
        }

        return $out;
    }

    private function serialize(Trainer $t): array
    {
        // Se mandan TODAS las reseñas cargadas (antes solo 3): el CRM es la única
        // vista donde se puede leer lo que escriben los miembros, y truncar aquí
        // hacía imposible revisar el histórico de un entrenador.
        $recentReviews = $t->relationLoaded('reviews')
            ? $t->reviews
                ->sortByDesc('created_at')
                ->values()
                ->map(fn ($r) => [
                    'memberName' => $r->member?->full_name ?? 'Miembro',
                    'rating' => (float) $r->rating,
                    'comment' => $r->comment ?? '',
                    'createdAt' => optional($r->created_at)->toIso8601String(),
                ])
            : [];

        // Cuántas de esas reseñas traen texto. La tarjeta lo usa para distinguir
        // "nadie ha calificado" de "calificaron pero sin escribir nada", que es
        // justo la confusión de no ver ningún comentario.
        $withComment = collect($recentReviews)->filter(fn ($r) => trim((string) $r['comment']) !== '')->count();

        return [
            'id' => (string) $t->id,
            'fullName' => $t->full_name,
            'document' => $t->document ?? '',
            'phone' => $t->phone ?? '',
            'email' => $t->email ?? '',
            'birthDate' => optional($t->birth_date)->toDateString(),
            'mainSpecialty' => $t->main_specialty ?? '',
            'specialties' => $t->specialties ?? [],
            'experienceYears' => (int) $t->experience_years,
            'contractType' => $t->contract_type ?? '',
            'location' => $t->location ?? '',
            'status' => $t->status ?? 'active',
            // ── Portal profesional (aditivo) ─────────────────────────────────
            'identityId' => $t->identity_id,
            'roles' => $t->relationLoaded('roleAssignments') ? $t->roleNames() : [],
            'permissions' => $t->relationLoaded('roleAssignments') ? $t->permissions() : [],
            'portalAccess' => $t->relationLoaded('roleAssignments')
                && $t->isActive()
                && $t->roleNames() !== []
                && trim((string) $t->phone) !== '',
            'activeSessions' => (int) ($t->active_sessions_count ?? 0),
            'bio' => $t->bio ?? '',
            'certifications' => $t->certifications ?? '',
            'avatarUrl' => $t->avatar_url,
            'bannerUrl' => $t->banner_url,
            'availability' => $t->availability ?? [],
            'assignedClasses' => (int) $t->assigned_classes,
            'assignedMembers' => (int) $t->assigned_members,
            'reviewsAvgRating' => round((float) ($t->reviews_avg_rating ?? 0), 1),
            'reviewsCount' => (int) ($t->reviews_count ?? 0),
            'reviewsWithCommentCount' => $withComment,
            'recentReviews' => $recentReviews,
            'createdAt' => optional($t->created_at)->toIso8601String(),
            'updatedAt' => optional($t->updated_at)->toIso8601String(),
        ];
    }

    private function rankedActiveQuery(Request $request)
    {
        $query = Trainer::query()
            ->whereIn('status', ['active', 'Activo', 'activo'])
            ->withAvg('reviews', 'rating')
            ->withCount('reviews');

        if ($request->filled('specialty')) {
            $specialty = $request->input('specialty');
            $term = '%'.$specialty.'%';
            $query->where(function ($q) use ($specialty, $term) {
                $q->where('main_specialty', $specialty)
                    ->orWhere('main_specialty', 'like', $term)
                    ->orWhere('specialties', 'like', $term);
            });
        }

        if ($request->filled('search')) {
            $term = '%'.$request->input('search').'%';
            $query->where(function ($q) use ($term) {
                $q->where('full_name', 'like', $term)
                    ->orWhere('main_specialty', 'like', $term)
                    ->orWhere('bio', 'like', $term);
            });
        }

        return $query
            ->orderByDesc('reviews_avg_rating')
            ->orderByDesc('reviews_count')
            ->orderBy('full_name');
    }

    private function serializeMobile(Trainer $trainer, int $rankPosition): array
    {
        return [
            'id' => $trainer->id,
            'full_name' => $trainer->full_name,
            'specialty' => $trainer->main_specialty ?? '',
            'bio' => $trainer->bio ?? '',
            'photo_url' => $trainer->publicPhotoUrl(),
            'rating' => $this->ratingValue($trainer),
            'reviews_count' => (int) ($trainer->reviews_count ?? 0),
            'years_experience' => (int) $trainer->experience_years,
            'certifications' => $trainer->certificationsArray(),
            'is_active' => $trainer->isActive(),
            'rank_position' => $rankPosition,
        ];
    }

    private function ratingValue(Trainer $trainer): float
    {
        return round((float) ($trainer->reviews_avg_rating ?? 0), 1);
    }

    private function rankPosition(Trainer $trainer): int
    {
        $ids = $this->rankedActiveQuery(new Request)
            ->pluck('id')
            ->values();

        $index = $ids->search($trainer->id);

        return $index === false ? 0 : $index + 1;
    }
}
