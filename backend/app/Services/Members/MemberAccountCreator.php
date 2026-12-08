<?php

namespace App\Services\Members;

use App\Http\Controllers\Api\UserController;
use App\Models\Member;
use App\Models\User;
use App\Services\Workforce\EmployeeRegistration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * El alta de una ficha de socio: `users` + `members` + acudiente, TODO o NADA.
 *
 * Extraída TAL CUAL de {@see UserController} (`crear`, `deLaBaseDeDatos` y
 * `syncGuardian`, 2026-12-08) para que el alta de Miembros y la de Personal
 * con acceso de empleado ({@see EmployeeRegistration}) escriban la ficha de la
 * misma manera: una sola definición de qué es una ficha nueva, sin plan y sin
 * membresía. Las VALIDACIONES no viven aquí: cada entrada valida lo suyo antes
 * de llamar, y el alta de Miembros conserva las suyas donde estaban para no
 * cambiar ni una respuesta.
 */
final class MemberAccountCreator
{
    /**
     * Escribe el alta. TODO o NADA.
     *
     * El `User`, el `Member` y el acudiente nacen en la misma transacción: si
     * el correo o el documento chocan contra su índice único, no queda un
     * usuario sin ficha de socio ni una ficha sin usuario.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $guardian
     */
    public function create(array $validated, array $guardian, string $document, bool $isMinor): User
    {
        return DB::transaction(function () use ($validated, $guardian, $document, $isMinor): User {
            $user = User::create([
                'name' => $validated['fullName'],
                'email' => $validated['email'] ?? 'user-'.time().'-'.mt_rand(1000, 9999).'@ironbody.local',
                'password' => bcrypt('default-password'),
                'document' => $document,
                'phone' => $validated['phone'],
                'birth_date' => $validated['birthDate'] ?? null,
                'gender' => $validated['gender'] ?? null,
                'address' => $validated['address'] ?? null,
                'emergency_contact' => $validated['emergencyContact'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'status' => 'active',
                // plan / membresía NO se fijan al crear: se otorgan con pagos.
            ]);

            // Member vinculado para que la app reconozca al miembro por documento.
            $member = Member::create([
                'user_id' => $user->id,
                'full_name' => $validated['fullName'],
                'email' => $validated['email'] ?? null,
                'document_number' => $document,
                'phone' => $validated['phone'],
                'gender' => $validated['gender'] ?? null,
                'birth_date' => $validated['birthDate'] ?? null,
                'is_minor' => $isMinor,
                'status' => Member::STATUS_ACTIVE,
            ]);

            // Acudiente: igual que en la app, se guarda si es menor o si se
            // diligenció el nombre del responsable.
            $this->syncGuardian($member, $guardian);

            return $user;
        });
    }

    /**
     * Traduce una violación de unicidad a un 422 con el campo culpable.
     *
     * SOLO se traducen las restricciones que conocemos por su nombre. Convertir
     * cualquier QueryException en «correo duplicado» escondería el siguiente
     * fallo de base de datos detrás de un mensaje tranquilizador y falso, que es
     * peor que el 500 que estamos quitando.
     */
    public static function translateUniqueViolation(QueryException $e): \Throwable
    {
        // PostgreSQL dice 23505 y nombra el índice; SQLite —el motor de los
        // tests— dice 23000 y nombra la columna. Se aceptan los dos para que la
        // prueba cubra el mismo camino que corre en producción.
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        if ($sqlState !== '23505' && $sqlState !== '23000') {
            return $e;
        }

        $mensaje = $e->getMessage();
        $mencionado = static fn (string ...$claves): bool => array_reduce(
            $claves,
            static fn (bool $lleva, string $clave) => $lleva || str_contains($mensaje, $clave),
            false,
        );

        return match (true) {
            $mencionado('users_email_unique', 'users.email')
                => self::duplicado('email', 'Este correo ya está registrado.'),
            $mencionado('users_document_unique', 'members_document_number_unique', 'users.document', 'members.document_number')
                => self::duplicado('document', 'Ya existe un miembro registrado con ese documento.'),
            // Cualquier otra cosa sale como lo que es. Disfrazar un fallo real
            // de «dato duplicado» es peor que el 500 que estamos quitando.
            default => $e,
        };
    }

    /**
     * Crea/actualiza el acudiente del miembro (formato de menores). Igual que la
     * app: se guarda si hay nombre de responsable; si no, no se crea nada.
     *
     * @param  array<string,mixed>  $guardian  campos camelCase del CRM.
     */
    public function syncGuardian(Member $member, array $guardian): void
    {
        $name = trim((string) ($guardian['guardianFullName'] ?? ''));
        $document = trim((string) ($guardian['guardianDocument'] ?? ''));

        if ($name === '' || $document === '') {
            return;
        }

        $member->guardian()->updateOrCreate(
            ['member_id' => $member->id],
            [
                'guardian_full_name' => $name,
                'guardian_document_number' => $document,
                'guardian_phone' => $guardian['guardianPhone'] ?? null,
                'guardian_email' => $guardian['guardianEmail'] ?? null,
                'guardian_relationship' => $guardian['guardianRelationship'] ?? null,
                'guardian_accepts_responsibility' => (bool) ($guardian['guardianAccepts'] ?? false),
            ]
        );
    }

    /** Un 422 con `message` y `errors`, que es lo que el CRM sabe pintar. */
    private static function duplicado(string $campo, string $mensaje): ValidationException
    {
        return ValidationException::withMessages([$campo => [$mensaje]]);
    }
}
