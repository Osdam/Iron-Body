<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EMPLEADOS UNIFICADOS (PLAN §3.1 y §7): EL ACCESO DE EMPLEADO SABE DE QUIÉN ES.
 *
 * `employee_accesses` cuelga de la ficha de socio (`user_id`): es la puerta
 * gratuita del torniquete. Personal —kiosco, jornada, Supervisión— cuelga de
 * la persona (`identities`, por documento). Nada decía que una fila de acceso
 * es «el acceso laboral de ESTA persona», y por ese hueco nació una puerta de
 * empleado sin Personal (caso del 2026-12-08). `identity_id` es ese vínculo,
 * explícito:
 *
 *  · NULL = acceso heredado o de comisiones, que se comporta exactamente como
 *    hasta ahora. SIN RELLENO: las filas existentes quedan en NULL; el vínculo
 *    solo lo escribe el registro como empleado.
 *  · UNIQUE (`employee_accesses_identity_id_unique`): como mucho un acceso por
 *    persona (I1); el UNIQUE de `user_id` ya da uno por ficha. PostgreSQL 14 y
 *    SQLite tratan los NULL como distintos, así que las filas heredadas
 *    conviven. El índice sirve además de índice de la FK en el lado hijo.
 *  · FK → `identities` ON DELETE RESTRICT: la convención de las tablas que
 *    cuelgan de una identidad (staff_profiles, workdays, códigos del kiosco).
 *    Las identidades no se borran ni se fusionan.
 *
 * I2 (una fila `commission` nunca lleva vínculo) la mantiene el servicio, no
 * esta migración.
 *
 * PostgreSQL 14: columna anulable sin valor por defecto, así que no reescribe
 * la tabla. El ALTER toma ACCESS EXCLUSIVE un instante sobre
 * `employee_accesses` (la lee la puerta en cada sincronización) y la FK pide
 * SHARE ROW EXCLUSIVE sobre `identities` (frena sus escrituras, no sus
 * lecturas ni sus FOR UPDATE) mientras valida unas pocas filas, todas NULL.
 * Si la sesión no trae `lock_timeout` (el de `ironbody-migrate` es de 5 s),
 * `SET LOCAL lock_timeout = '5s'`, como 2026_11_23_100001: con una transacción
 * larga delante cae limpia (55P03), se deshace entera y se reintenta, en vez
 * de encolar detrás el tráfico de la puerta. Los privilegios no se tocan.
 *
 * SQLite (solo pruebas): la llave reconstruye la tabla con sus datos, su
 * llave de `user_id` y sus índices (todos totales), como en las demás
 * migraciones que añaden una FK a una tabla existente.
 *
 * Reversible y aditiva: el código anterior ignora la columna. `down()` quita
 * la llave, el índice y la columna; no borra filas, pero pierde las marcas de
 * vínculo, que se recuperan volviendo a registrar. En producción, mejor no
 * bajarla.
 */
return new class extends Migration
{
    public const LOCK_TIMEOUT = '5s';

    public function up(): void
    {
        $this->bounded(static function (): void {
            Schema::table('employee_accesses', function (Blueprint $table): void {
                $table->unsignedBigInteger('identity_id')->nullable()->after('user_id');
                $table->unique('identity_id');
                $table->foreign('identity_id')->references('id')->on('identities')->restrictOnDelete();
            });
        });
    }

    public function down(): void
    {
        $this->bounded(static function (): void {
            Schema::table('employee_accesses', function (Blueprint $table): void {
                $table->dropForeign(['identity_id']);
                $table->dropUnique(['identity_id']);
                $table->dropColumn('identity_id');
            });
        });
    }

    /**
     * En PostgreSQL, el ALTER con su límite de espera, en una transacción (un
     * SAVEPOINT dentro de la del migrador): SET LOCAL vale hasta su final. En
     * SQLite, tal cual, como lo corre el migrador (sin transacción de esquema).
     */
    private function bounded(Closure $alter): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $alter();

            return;
        }
        DB::transaction(function () use ($alter): void {
            $this->boundLockWait();
            $alter();
        });
    }

    /**
     * Sin un límite en la sesión, esta migración no espera más de
     * LOCK_TIMEOUT por un cerrojo. Si la sesión ya trae uno, manda ese.
     */
    private function boundLockWait(): void
    {
        $sentencia = "SET LOCAL lock_timeout = '".self::LOCK_TIMEOUT."'";
        if (DB::connection()->pretending()) {
            DB::statement($sentencia);

            return;
        }
        if ((string) DB::scalar("SELECT current_setting('lock_timeout')") === '0') {
            DB::statement($sentencia);
        }
    }
};
