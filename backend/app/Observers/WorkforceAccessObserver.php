<?php

namespace App\Observers;

use App\Models\StaffProfile;
use App\Models\Trainer;
use App\Services\Workforce\EmployeeAccessSync;
use Illuminate\Database\Eloquent\Model;

/**
 * La puerta VINCULADA sigue al perfil laboral, venga el cambio del camino que
 * venga (contrato §7.6.6): Personal, la ficha del entrenador, activar o
 * desactivar, borrar. Un observer y no una llamada en cada controlador por la
 * misma razón que {@see WorkforceProfileObserver}: la baja de entrenadores
 * tiene varios caminos y uno olvidado dejaría una puerta abierta a quien ya no
 * trabaja aquí.
 *
 * Se registra DESPUÉS de WorkforceProfileObserver (retención y jornada), no
 * comparte código con él y no escribe nada al CREAR un perfil. Lo que hace
 * vive en {@see EmployeeAccessSync}.
 */
final class WorkforceAccessObserver
{
    public function __construct(private readonly EmployeeAccessSync $sync) {}

    public function updated(Model $model): void
    {
        if ($model instanceof StaffProfile) {
            if ($model->wasChanged('status') || $model->wasChanged('positions')) {
                $this->sync->afterStaffChanged($model);
            }

            return;
        }

        // Solo la baja: reactivar a un entrenador no le devuelve la puerta.
        if ($model instanceof Trainer && $model->wasChanged('status') && ! $model->isActive()) {
            $this->sync->afterTrainerDeactivated($model);
        }
    }

    public function deleted(Model $model): void
    {
        if ($model instanceof StaffProfile) {
            $this->sync->afterStaffDeleted($model);
        } elseif ($model instanceof Trainer) {
            $this->sync->afterTrainerDeactivated($model);
        }
    }
}
