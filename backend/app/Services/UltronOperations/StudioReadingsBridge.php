<?php

namespace App\Services\UltronOperations;

use App\Models\UltronStudio\StudioVersion;
use App\Services\Marketing\Ultron\Prompts\UltronPromptCompiler;
use App\Services\UltronStudio\StudioEngineReadings;
use App\Services\UltronStudio\StudioVersionStatus;
use Illuminate\Support\Facades\DB;

/**
 * EL PUENTE de SOLO LECTURA del Centro de Operaciones hacia el Studio (contrato 01-12-2026, §6.1 y §6.6).
 *
 * La frontera «el motor no lee el Studio» (`UltronEngineIsolationTest`) se respeta: el Centro de Operaciones es un
 * plano de CONTROL, no el motor de turnos, y lo único que necesita del Studio —qué versión está en canario y cuál
 * publicada, la cabeza de la cadena y si la parte `rest` verifica con el compilador desplegado— lo lee AQUÍ, en un
 * solo fichero fuera de las zonas del motor y con referencias exactas (como el puente de la automatización
 * comercial). Nada de lo que corre en un turno (emisor, `decide`, commit, outbox) lo llama.
 *
 * Solo lecturas: ni escrituras ni bloqueos. La verificación de la cabeza (contrato, huella y firma) es la del propio
 * Studio ({@see StudioEngineReadings::publication()}); aquí solo se añade la comparación del compilador.
 */
final class StudioReadingsBridge
{
    public function __construct(private readonly StudioEngineReadings $readings) {}

    /**
     * El bloque `versions` de `GET ultron/operations` (contrato §6.1). Propaga un fallo de lectura: quien llama lo
     * convierte en `unavailable_reason`.
     *
     * @return array{canary:?array{version8:string,label:string,status:string}, published:?array{version8:string,label:string,status:string}, head_seq:?int, compiler_ok:?bool, unavailable_reason:?string}
     */
    public function versions(): array
    {
        $describe = static fn (?StudioVersion $v): ?array => $v === null ? null : [
            'version8' => substr((string) $v->uuid, 0, 8),
            'label' => (string) $v->label,
            'status' => (string) $v->status,
        ];
        $cabeza = $this->head();

        return [
            'canary' => $describe(StudioVersion::query()->where('status', StudioVersionStatus::Canary->value)->first(['uuid', 'label', 'status'])),
            'published' => $describe(StudioVersion::query()->where('status', StudioVersionStatus::Published->value)->first(['uuid', 'label', 'status'])),
            'head_seq' => $cabeza === null ? null : (int) $cabeza->seq,
            'compiler_ok' => $cabeza === null ? null : self::compilerOk($cabeza),
            'unavailable_reason' => null,
        ];
    }

    /**
     * La comprobación `published_version` de la lista previa (contrato §6.6): hay una versión PUBLISHED; la cabeza
     * verifica; su parte `rest` es esa versión; y, en `/2`, la base y el compilador firmados son los del código y lo
     * firmado compila a la misma huella. Propaga un fallo de lectura (quien llama lo da por `unknown`).
     *
     * @return array{0:bool, 1:string} [ok, detalle]
     */
    public function publishedForRest(): array
    {
        $publicada = StudioVersion::query()->where('status', StudioVersionStatus::Published->value)->first(['uuid', 'label', 'content_hash']);
        if ($publicada === null) {
            return [false, 'No hay ninguna versión PUBLISHED: el resto recibiría Legacy.'];
        }
        $descripcion = $this->readings->publication();
        $verificada = $descripcion['head'];
        if ($verificada === null || ! $verificada['hashOk'] || ! $verificada['signatureOk'] || ! $verificada['parseOk']) {
            return [false, 'La cabeza de la cadena de publicaciones no verifica.'];
        }
        if (! $descripcion['parts']['rest']) {
            return [false, 'La parte «rest» de la cabeza está vacía: el resto recibiría Legacy.'];
        }

        $cabeza = $this->head();
        $entrada = is_string($cabeza?->effective_json ?? null) ? json_decode($cabeza->effective_json, true) : null;
        $resto = is_array($entrada) ? ($entrada['rest'] ?? null) : null;
        if (! is_array($resto)) {
            return [false, 'No se pudo leer la parte «rest» de la cabeza.'];
        }
        if (! hash_equals((string) $publicada->content_hash, (string) ($resto['contentHash'] ?? ''))) {
            return [false, 'La parte «rest» de la cabeza no es la versión PUBLISHED.'];
        }
        $prompts = $resto['prompts'] ?? null;
        $gobernado = $resto['governed'] ?? null;
        if (! is_array($prompts) || ! is_array($gobernado)) {
            return [false, 'La parte «rest» no lleva prompts gobernados (contrato /1): el resto recibiría Legacy.'];
        }
        if (($prompts['base'] ?? null) !== UltronPromptCompiler::BASE || ($prompts['compiler'] ?? null) !== UltronPromptCompiler::VERSION) {
            return [false, 'El compilador o la base firmados no coinciden con los del código desplegado.'];
        }
        $paquete = UltronPromptCompiler::compile($gobernado);
        if (! hash_equals((string) $paquete['bundleHash'], (string) ($prompts['bundleHash'] ?? ''))) {
            return [false, 'Lo firmado no compila a la misma huella con el código desplegado.'];
        }

        return [true, 'PUBLISHED «'.mb_substr((string) $publicada->label, 0, 60).'» en la entrada '.(int) $cabeza->seq.', compilador '.UltronPromptCompiler::VERSION.'.'];
    }

    /** La cabeza de la cadena (el `seq` mayor), o null. */
    private function head(): ?object
    {
        return DB::table('ultron_studio_publications')->orderByDesc('seq')->first(['seq', 'effective_json']);
    }

    /** ¿Cada parte de la cabeza firmó la base y el compilador del código? Null si ninguna lleva prompts (`/1`). */
    private static function compilerOk(object $cabeza): ?bool
    {
        $entrada = is_string($cabeza->effective_json ?? null) ? json_decode($cabeza->effective_json, true) : null;
        if (! is_array($entrada)) {
            return false;
        }
        $conPrompts = 0;
        foreach (['canary', 'rest'] as $parte) {
            $p = is_array($entrada[$parte] ?? null) ? ($entrada[$parte]['prompts'] ?? null) : null;
            if (! is_array($p)) {
                continue;
            }
            $conPrompts++;
            if (($p['base'] ?? null) !== UltronPromptCompiler::BASE || ($p['compiler'] ?? null) !== UltronPromptCompiler::VERSION) {
                return false;
            }
        }

        return $conPrompts === 0 ? null : true;
    }
}
