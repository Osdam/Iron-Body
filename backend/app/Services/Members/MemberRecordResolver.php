<?php

namespace App\Services\Members;

use App\Models\Member;
use App\Models\User;
use App\Services\Identity\IdentityLinkService;
use App\Services\Workforce\EmployeeRegistration;
use App\Support\DocumentNormalizer;

/**
 * ¿Qué ficha de socio es la de este documento? SOLO LEE.
 *
 * Una «ficha» es un `users` más su `members` (si lo tiene: hay usuarios del
 * CRM sin ficha de la app). Lo usa el registro unificado de empleados
 * ({@see EmployeeRegistration}) para no duplicar personas: dar el acceso de
 * empleado en la ficha equivocada, o crear una segunda ficha para alguien que
 * ya tiene una, es justo lo que el registro tiene que impedir.
 *
 * NUNCA ELIGE. Con dos candidatos responde `document_duplicate` y quien llama
 * bloquea: adivinar aquí es dar la puerta gratuita a otra persona. Tampoco
 * corrige nada: un documento distinto en el usuario y en la ficha de la app es
 * `document_mismatch`, y se arregla en Miembros.
 *
 * Los documentos se comparan con {@see DocumentNormalizer} (el de las
 * identidades: solo alfanumérico, en mayúsculas). Los guardados no siempre lo
 * están: `members.document_number` respeta mayúsculas y minúsculas y algunos
 * `users.document` antiguos llevan puntos o espacios (#1022 y #7720 en
 * producción). Por eso se buscan las tres formas y se confirma cada candidato
 * normalizándolo en PHP.
 */
final class MemberRecordResolver
{
    public const DOCUMENT_MISSING = 'document_missing';

    public const DOCUMENT_MISMATCH = 'document_mismatch';

    public const DOCUMENT_DUPLICATE = 'document_duplicate';

    public function __construct(private readonly IdentityLinkService $identities) {}

    /**
     * La ficha de un documento, o ninguna. Con más de un candidato no hay
     * ficha: hay conflicto.
     *
     * @return array{user: ?User, member: ?Member, conflict: null|'document_duplicate'}
     */
    public function forDocument(string $document): array
    {
        $normalized = DocumentNormalizer::normalize($document);
        if ($normalized === null) {
            return ['user' => null, 'member' => null, 'conflict' => null];
        }

        // 1. La ficha de la app (exacta y después sin mayúsculas, confirmada
        //    con el normalizador de identidades): la misma búsqueda que la
        //    comprobación previa del alta de Personal.
        $member = $this->identities->memberForDocument($document);
        $candidates = [];
        if ($member !== null) {
            // Una ficha de la app sin usuario no puede llevar acceso de
            // empleado (cuelga de `users`): crearle otra sería duplicarla.
            if ($member->user_id === null) {
                return ['user' => null, 'member' => null, 'conflict' => self::DOCUMENT_DUPLICATE];
            }
            $candidates[(int) $member->user_id] = true;
        }

        // 2 y 3. El usuario del CRM: exacto, sin mayúsculas y con formato.
        foreach ($this->usersWithDocument($document, $normalized) as $userId) {
            $candidates[$userId] = true;
        }

        if (count($candidates) > 1) {
            return ['user' => null, 'member' => null, 'conflict' => self::DOCUMENT_DUPLICATE];
        }
        if ($candidates === []) {
            return ['user' => null, 'member' => null, 'conflict' => null];
        }

        $user = User::query()->find(array_key_first($candidates));
        if ($user === null) {
            return ['user' => null, 'member' => null, 'conflict' => null];
        }

        return [
            'user' => $user,
            'member' => Member::query()->where('user_id', $user->id)->first(),
            'conflict' => null,
        ];
    }

    /**
     * El documento de una ficha y si sirve para registrarla: tiene que existir,
     * ser el mismo en el usuario y en la ficha de la app, y llevar de vuelta a
     * ESTA ficha y a ninguna otra.
     *
     * @return array{document: ?string, conflict: null|'document_missing'|'document_mismatch'|'document_duplicate'}
     */
    public function documentOf(User $user): array
    {
        $member = Member::query()->where('user_id', $user->id)->first();
        $userDocument = DocumentNormalizer::normalize($user->document);
        $memberDocument = $member !== null ? DocumentNormalizer::normalize($member->document_number) : null;

        if ($userDocument === null && $memberDocument === null) {
            return ['document' => null, 'conflict' => self::DOCUMENT_MISSING];
        }
        // Con ficha de la app, los dos tienen que decir lo mismo: si uno falta
        // o no coincide, no se elige ninguno.
        if ($member !== null && $userDocument !== $memberDocument) {
            return ['document' => null, 'conflict' => self::DOCUMENT_MISMATCH];
        }

        $document = (string) ($userDocument ?? $memberDocument);
        $resolved = $this->forDocument($document);
        if ($resolved['conflict'] !== null || $resolved['user']?->id !== $user->id) {
            return ['document' => null, 'conflict' => self::DOCUMENT_DUPLICATE];
        }

        return ['document' => $document, 'conflict' => null];
    }

    /**
     * Usuarios cuyo documento es este, escrito como sea. Las variantes con
     * formato se filtran en PHP: son pocas (2 en producción el 2026-12-08) y
     * así la consulta es la misma en SQLite y en PostgreSQL.
     *
     * @return list<int>
     */
    private function usersWithDocument(string $document, string $normalized): array
    {
        $exact = Member::normalizeDocumentNumber($document);

        $ids = User::query()
            ->where(function ($q) use ($exact, $normalized): void {
                if ($exact !== null) {
                    $q->where('document', $exact);
                }
                $q->orWhereRaw('upper(document) = ?', [$normalized]);
            })
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $formatted = User::query()
            ->where(fn ($q) => $q->where('document', 'like', '%.%')
                ->orWhere('document', 'like', '% %')
                ->orWhere('document', 'like', '%-%'))
            ->get(['id', 'document'])
            ->filter(fn (User $u): bool => DocumentNormalizer::normalize($u->document) === $normalized)
            ->map(fn (User $u): int => (int) $u->id)
            ->all();

        return array_values(array_unique([...$ids, ...$formatted]));
    }
}
