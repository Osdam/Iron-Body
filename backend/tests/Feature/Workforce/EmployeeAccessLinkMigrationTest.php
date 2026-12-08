<?php

namespace Tests\Feature\Workforce;

use App\Models\EmployeeAccess;
use App\Models\Identity;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * La migración 2026_12_08_100001: `employee_accesses.identity_id`, el vínculo
 * explícito entre el acceso de empleado y la persona (PLAN «Empleados
 * unificados» §3.1 y §7), en los dos motores.
 *
 *  - la columna es BIGINT anulable, con UNIQUE propio y FK a `identities`
 *    ON DELETE RESTRICT (en SQLite, comprobado con PRAGMA: Laravel reconstruye
 *    la tabla para la llave y la suite la aplica);
 *  - las filas que ya existían quedan en NULL y sin ningún otro cambio;
 *  - varios accesos sin vínculo conviven; dos con la misma persona, no;
 *  - una persona con acceso vinculado no se puede borrar;
 *  - down() deja la tabla como estaba (columnas, índices, llaves y filas) y
 *    up() la rehace igual.
 */
class EmployeeAccessLinkMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_08_100001_add_identity_id_to_employee_accesses_table.php';

    private const UNIQUE = 'employee_accesses_identity_id_unique';

    private const FOREIGN = 'employee_accesses_identity_id_foreign';

    public function test_la_columna_es_nula_con_indice_unico_y_llave_a_identidades(): void
    {
        $columna = collect(Schema::getColumns('employee_accesses'))->firstWhere('name', 'identity_id');
        $this->assertNotNull($columna, 'la columna existe');
        $this->assertTrue($columna['nullable'], 'la columna es anulable');
        $this->assertNull($columna['default'], 'sin valor por defecto');

        $indice = collect(Schema::getIndexes('employee_accesses'))->firstWhere('name', self::UNIQUE);
        $this->assertNotNull($indice, 'el índice único existe con su nombre');
        $this->assertSame(['identity_id'], $indice['columns']);
        $this->assertTrue($indice['unique']);

        $llave = collect(Schema::getForeignKeys('employee_accesses'))->first(fn (array $f) => $f['columns'] === ['identity_id']);
        $this->assertNotNull($llave, 'la llave existe');
        $this->assertSame('identities', $llave['foreign_table']);
        $this->assertSame(['id'], $llave['foreign_columns']);
        $this->assertSame('restrict', $llave['on_delete']);

        if ($this->pg()) {
            $columna = DB::selectOne(
                "SELECT format_type(atttypid, atttypmod) AS tipo, attnotnull FROM pg_attribute
                  WHERE attrelid = 'employee_accesses'::regclass AND attname = 'identity_id' AND NOT attisdropped"
            );
            $this->assertSame('bigint', $columna->tipo);
            $this->assertFalse((bool) $columna->attnotnull);
            $this->assertSame([
                self::FOREIGN => ['f', 'FOREIGN KEY (identity_id) REFERENCES identities(id) ON DELETE RESTRICT'],
                self::UNIQUE => ['u', 'UNIQUE (identity_id)'],
            ], $this->restriccionesPg());

            return;
        }

        // SQLite: lo que de verdad creó Laravel 12 y si la llave se aplica.
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'), 'la suite aplica las llaves en SQLite');
        $indices = collect(DB::select("PRAGMA index_list('employee_accesses')"))->keyBy('name');
        $this->assertTrue($indices->has(self::UNIQUE), 'PRAGMA index_list trae el índice');
        $this->assertSame(1, (int) $indices[self::UNIQUE]->unique);
        $this->assertSame(0, (int) $indices[self::UNIQUE]->partial, 'índice total');
        $this->assertSame(['identity_id'], collect(DB::select("PRAGMA index_info('".self::UNIQUE."')"))->pluck('name')->all());
        $llave = collect(DB::select("PRAGMA foreign_key_list('employee_accesses')"))->firstWhere('from', 'identity_id');
        $this->assertNotNull($llave, 'PRAGMA foreign_key_list trae la llave');
        $this->assertSame('identities', $llave->table);
        $this->assertSame('id', $llave->to);
        $this->assertSame('RESTRICT', $llave->on_delete);
        // La reconstrucción conserva la llave de la ficha, con su cascada.
        $deUsuario = collect(DB::select("PRAGMA foreign_key_list('employee_accesses')"))->firstWhere('from', 'user_id');
        $this->assertSame(['users', 'id', 'CASCADE'], [$deUsuario->table, $deUsuario->to, $deUsuario->on_delete]);
    }

    public function test_las_filas_que_ya_existian_quedan_en_null_y_sin_otro_cambio(): void
    {
        $migracion = $this->migracion();
        $migracion->down();
        $this->assertFalse(Schema::hasColumn('employee_accesses', 'identity_id'));

        // Las formas de producción: manual con puerta acotada, de comisiones y revocada.
        $ahora = now()->startOfSecond();
        $base = ['created_at' => $ahora, 'updated_at' => $ahora];
        foreach ([
            ['position' => 'Asesor', 'source' => 'manual', 'active' => true,
                'starts_on' => '2026-12-01', 'ends_on' => '2027-12-31', 'access_days' => json_encode([1, 3, 5]),
                'access_windows' => json_encode([['from' => '14:00', 'to' => '17:00', 'label' => null]]),
                'note' => 'Turno de tarde', 'granted_by' => 1, 'granted_by_name' => 'administradora'],
            ['position' => 'Entrenador', 'source' => 'commission', 'active' => true, 'ends_on' => '2026-12-31'],
            ['position' => 'prueba', 'source' => 'manual', 'active' => false, 'revoked_at' => $ahora, 'revoked_by_name' => 'Dueño Iron Body'],
        ] as $fila) {
            DB::table('employee_accesses')->insert($base + ['user_id' => $this->usuario()] + $fila);
        }
        $antes = $this->filas();
        $this->assertCount(3, $antes);

        $migracion->up();

        $this->assertSame([null, null, null], DB::table('employee_accesses')->orderBy('id')->pluck('identity_id')->all());
        $this->assertSame($antes, $this->filas(), 'ninguna otra columna ni fila cambia');
    }

    public function test_varios_accesos_sin_vinculo_conviven_con_uno_vinculado(): void
    {
        $persona = Identity::create(['document_normalized' => '1075000101']);
        foreach (range(1, 3) as $i) {
            EmployeeAccess::create(['user_id' => $this->usuario(), 'position' => "Heredado {$i}", 'source' => 'manual']);
        }
        EmployeeAccess::create(['user_id' => $this->usuario(), 'position' => 'Comisión', 'source' => 'commission', 'ends_on' => '2026-12-31']);
        EmployeeAccess::create(['user_id' => $this->usuario(), 'identity_id' => $persona->id, 'position' => 'Recepción', 'source' => 'manual']);

        $this->assertSame(4, EmployeeAccess::query()->whereNull('identity_id')->count());
        $this->assertSame(1, EmployeeAccess::query()->where('identity_id', $persona->id)->count());
    }

    public function test_dos_accesos_con_la_misma_persona_violan_el_indice_unico(): void
    {
        $persona = Identity::create(['document_normalized' => '1075000202']);
        $primero = EmployeeAccess::create(['user_id' => $this->usuario(), 'identity_id' => $persona->id, 'position' => 'Recepción', 'source' => 'manual']);
        $otroUsuario = $this->usuario();

        // Al crear la segunda fila…
        $choque = $this->falla(fn () => EmployeeAccess::create([
            'user_id' => $otroUsuario, 'identity_id' => $persona->id, 'position' => 'Recepción', 'source' => 'manual',
        ]));
        $this->assertInstanceOf(UniqueConstraintViolationException::class, $choque);
        $this->assertStringContainsString($this->pg() ? self::UNIQUE : 'employee_accesses.identity_id', $choque->getMessage());

        // …y al vincular una heredada que ya existía.
        $heredada = EmployeeAccess::create(['user_id' => $otroUsuario, 'position' => 'Asesor', 'source' => 'manual']);
        $choque = $this->falla(fn () => DB::table('employee_accesses')->where('id', $heredada->id)->update(['identity_id' => $persona->id]));
        $this->assertInstanceOf(UniqueConstraintViolationException::class, $choque);

        $this->assertSame([$primero->id], EmployeeAccess::query()->where('identity_id', $persona->id)->pluck('id')->all());
        $this->assertNull($heredada->fresh()->identity_id, 'la heredada sigue sin vínculo');
    }

    public function test_la_llave_impide_borrar_una_persona_con_acceso_y_vincular_una_que_no_existe(): void
    {
        $this->assertTrue($this->pg() || (int) DB::scalar('PRAGMA foreign_keys') === 1, 'el motor aplica las llaves');
        $persona = Identity::create(['document_normalized' => '1075000303']);
        $acceso = EmployeeAccess::create(['user_id' => $this->usuario(), 'identity_id' => $persona->id, 'position' => 'Aseo y mantenimiento', 'source' => 'manual']);

        $this->assertViolacionDeLlave($this->falla(fn () => DB::table('identities')->where('id', $persona->id)->delete()));
        $this->assertTrue(Identity::query()->whereKey($persona->id)->exists(), 'la persona sigue');
        $this->assertSame($persona->id, $acceso->fresh()->identity_id, 'y su acceso sigue vinculado');

        $inexistente = (int) Identity::query()->max('id') + 1000;
        $this->assertViolacionDeLlave($this->falla(fn () => EmployeeAccess::create([
            'user_id' => $this->usuario(), 'identity_id' => $inexistente, 'position' => 'Recepción', 'source' => 'manual',
        ])));

        // Lo que frena el borrado es el vínculo: una persona sin acceso sí se borra.
        $sinAcceso = Identity::create(['document_normalized' => '1075000304']);
        $this->assertSame(1, DB::table('identities')->where('id', $sinAcceso->id)->delete());
    }

    public function test_el_modelo_escribe_y_lee_el_vinculo_y_updateorcreate_por_usuario_no_lo_toca(): void
    {
        $persona = Identity::create(['document_normalized' => '1075000404']);
        $usuario = $this->usuario();
        $acceso = EmployeeAccess::create(['user_id' => $usuario, 'identity_id' => $persona->id, 'position' => 'Recepción', 'source' => 'manual']);

        $this->assertSame($persona->id, $acceso->fresh()->identity_id);
        $this->assertTrue($acceso->fresh()->identity->is($persona));
        $this->assertNull(EmployeeAccess::create(['user_id' => $this->usuario(), 'position' => 'Asesor'])->identity, 'sin vínculo, null');

        // Así escriben hoy el PUT de Miembros y el piso de comisiones (y el código
        // anterior tras un rollback del despliegue): por user_id, sin identity_id.
        EmployeeAccess::query()->updateOrCreate(['user_id' => $usuario], ['position' => 'Otro cargo', 'active' => false]);
        $this->assertSame($persona->id, $acceso->fresh()->identity_id, 'el vínculo sobrevive');
        $this->assertSame('Otro cargo', $acceso->fresh()->position);
    }

    public function test_down_deja_la_tabla_como_estaba_y_up_la_rehace_igual(): void
    {
        $persona = Identity::create(['document_normalized' => '1075000505']);
        $vinculado = $this->usuario();
        EmployeeAccess::create(['user_id' => $vinculado, 'identity_id' => $persona->id, 'position' => 'Recepción', 'source' => 'manual', 'ends_on' => '2027-12-31']);
        EmployeeAccess::create(['user_id' => $this->usuario(), 'position' => 'Asesor', 'source' => 'manual', 'access_days' => [1, 2]]);
        EmployeeAccess::create(['user_id' => $this->usuario(), 'position' => 'Entrenador', 'source' => 'commission', 'ends_on' => '2026-12-31']);

        $conVinculo = $this->esquema();
        $filas = $this->filas();
        $migracion = $this->migracion();

        $migracion->down();

        // Exactamente lo de antes de la migración: lo mismo, menos la columna, su índice y su llave.
        $this->assertFalse(Schema::hasColumn('employee_accesses', 'identity_id'));
        $this->assertSame($this->sinVinculo($conVinculo), $this->esquema());
        if ($this->pg()) {
            $this->assertSame([], $this->restriccionesPg());
        } else {
            $this->assertSame([], DB::select("SELECT name FROM sqlite_master WHERE name = '".self::UNIQUE."'"));
            $this->assertNull(collect(DB::select("PRAGMA foreign_key_list('employee_accesses')"))->firstWhere('from', 'identity_id'));
        }
        $this->assertSame($filas, $this->filas(), 'down() no borra ni cambia filas');
        $this->assertTrue(Identity::query()->whereKey($persona->id)->exists(), 'ni personas');

        $migracion->up();

        $this->assertSame($conVinculo, $this->esquema(), 'up() rehace el mismo esquema');
        $this->assertSame($filas, $this->filas());
        // Lo único que se pierde al bajar son las marcas de vínculo.
        $this->assertSame(0, EmployeeAccess::query()->whereNotNull('identity_id')->count());

        // Y la tabla sigue funcionando: se vuelve a vincular y la cascada de la ficha sigue.
        EmployeeAccess::query()->where('user_id', $vinculado)->update(['identity_id' => $persona->id]);
        $this->assertSame(1, EmployeeAccess::query()->where('identity_id', $persona->id)->count());
        User::query()->whereKey($vinculado)->delete();
        $this->assertSame(0, EmployeeAccess::query()->where('user_id', $vinculado)->count(), 'borrar la ficha borra su acceso, como hoy');
    }

    // ── Andamio ─────────────────────────────────────────────────────────────

    private function migracion(): object
    {
        return require database_path('migrations/'.self::MIGRATION);
    }

    private function pg(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }

    private function usuario(): int
    {
        return User::factory()->create()->id;
    }

    /**
     * Columnas, índices y llaves de la tabla, comparables entre motores y entre
     * reconstrucciones (SQLite no nombra las llaves).
     *
     * @return array{columns: list<array<string, mixed>>, indexes: list<array<string, mixed>>, foreign_keys: list<array<string, mixed>>}
     */
    private function esquema(): array
    {
        return [
            'columns' => collect(Schema::getColumns('employee_accesses'))
                ->map(fn (array $c) => Arr::only($c, ['name', 'type', 'nullable', 'default', 'auto_increment']))
                ->sortBy('name')->values()->all(),
            'indexes' => collect(Schema::getIndexes('employee_accesses'))
                ->map(fn (array $i) => Arr::only($i, ['name', 'columns', 'unique', 'primary']))
                ->sortBy('name')->values()->all(),
            'foreign_keys' => collect(Schema::getForeignKeys('employee_accesses'))
                ->map(fn (array $f) => Arr::only($f, ['name', 'columns', 'foreign_table', 'foreign_columns', 'on_update', 'on_delete']))
                ->sortBy(fn (array $f) => implode(',', $f['columns']))->values()->all(),
        ];
    }

    /** El esquema de la tabla sin la columna nueva, su índice ni su llave. */
    private function sinVinculo(array $esquema): array
    {
        return [
            'columns' => array_values(array_filter($esquema['columns'], fn (array $c) => $c['name'] !== 'identity_id')),
            'indexes' => array_values(array_filter($esquema['indexes'], fn (array $i) => ! in_array('identity_id', $i['columns'], true))),
            'foreign_keys' => array_values(array_filter($esquema['foreign_keys'], fn (array $f) => $f['columns'] !== ['identity_id'])),
        ];
    }

    /** @return list<array<string, mixed>> todas las filas, sin la columna nueva */
    private function filas(): array
    {
        return DB::table('employee_accesses')->orderBy('id')->get()
            ->map(fn (object $f) => Arr::except((array) $f, ['identity_id']))
            ->all();
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function restriccionesPg(): array
    {
        return collect(DB::select(
            "SELECT conname, contype, pg_get_constraintdef(oid) AS def FROM pg_constraint
              WHERE conrelid = 'employee_accesses'::regclass AND conname IN (?, ?) ORDER BY conname",
            [self::FOREIGN, self::UNIQUE]
        ))->mapWithKeys(fn (object $r) => [$r->conname => [(string) $r->contype, $r->def]])->all();
    }

    /** Ejecuta en un SAVEPOINT (en PostgreSQL el error no aborta la transacción de la prueba) y devuelve el error. */
    private function falla(\Closure $escritura): QueryException
    {
        try {
            DB::transaction($escritura);
        } catch (QueryException $e) {
            return $e;
        }
        $this->fail('La base aceptó una escritura que la migración tenía que impedir.');
    }

    private function assertViolacionDeLlave(QueryException $e): void
    {
        if ($this->pg()) {
            $this->assertSame('23503', $e->errorInfo[0], $e->getMessage());

            return;
        }
        $this->assertStringContainsString('FOREIGN KEY constraint failed', $e->getMessage());
    }
}
