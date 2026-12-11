<?php

namespace App\Services\Outreach\Run\Canary;

/** Perfil cerrado del ejercicio. Las pruebas inyectan un doble en Tests/Support. */
interface CanaryScope
{
    public function profile(): array;
}
