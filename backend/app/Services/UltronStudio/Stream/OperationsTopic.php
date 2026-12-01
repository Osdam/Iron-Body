<?php

namespace App\Services\UltronStudio\Stream;

use App\Models\MarketingAgentSetting;
use App\Services\Marketing\MarketingAgentSwitch;
use Illuminate\Support\Facades\DB;

/**
 * El tema `ultron.operations` del canal (Centro de Operaciones de ULTRON, contrato 01-12-2026, §6): una fila nueva
 * del historial de operaciones (`ultron_operation_events`, de solo inserción, por `id`) avisa al panel de que RELEA
 * el estado por `GET api/admin/ultron/operations`. Permiso: el de `GET api/admin/ultron/operations/events`
 * (`ultron.operations_view`).
 *
 * `data`: {type: `operations.changed`, id: uuid del evento, state: el evento (`slot.assigned`, `brake.engaged`…),
 * at, ref: la `operations_version` actual}. Sin personas, teléfonos, motivos ni datos.
 *
 * Los rechazos de la admisión automática (`slot.auto_rejected`) no viajan: no cambian el estado y, con la automática
 * encendida, harían releer al panel con cada entrante.
 */
final class OperationsTopic implements StreamCountable, StreamTopic
{
    public const NAME = 'ultron.operations';

    public const TYPE = 'operations.changed';

    /** Lo que no cambia el estado y no se anuncia. */
    public const SILENT = ['slot.auto_rejected'];

    public function name(): string
    {
        return self::NAME;
    }

    public function permission(): string
    {
        return 'ultron.operations_view';
    }

    public function listRoute(): ?string
    {
        return 'GET api/admin/ultron/operations/events';
    }

    public function cursor(): string
    {
        return (string) (int) DB::table('ultron_operation_events')->max('id');
    }

    public function countThrough(string $cursor): int
    {
        $hasta = StreamCursors::id($cursor) ?? (int) $this->cursor();

        return (int) DB::table('ultron_operation_events')->where('id', '<=', $hasta)->whereNotIn('event', self::SILENT)->count();
    }

    public function since(string $cursor, int $limit): array
    {
        $desde = StreamCursors::id($cursor) ?? (int) $this->cursor();
        $filas = DB::table('ultron_operation_events')
            ->where('id', '>', $desde)
            ->whereNotIn('event', self::SILENT)
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'uuid', 'event', 'created_at']);
        if ($filas->isEmpty()) {
            return [];
        }
        $version = (int) (MarketingAgentSetting::query()->whereKey(MarketingAgentSwitch::ROW_ID)->value('operations_version') ?? 0);

        $eventos = [];
        foreach ($filas as $f) {
            $eventos[] = new StreamEvent((string) $f->id, [
                'type' => self::TYPE,
                'id' => (string) $f->uuid,
                'state' => (string) $f->event,
                'at' => StreamCursors::iso($f->created_at),
                'ref' => (string) $version,
            ]);
        }

        return $eventos;
    }
}
