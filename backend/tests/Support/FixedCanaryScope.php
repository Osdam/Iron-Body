<?php

namespace Tests\Support;

use App\Services\Outreach\Run\Canary\CanaryScope;

/** Datos sintéticos del banco; ninguna configuración ni API de producción lo registra. */
final readonly class FixedCanaryScope implements CanaryScope
{
    public function __construct(private array $value) {}

    public function profile(): array
    {
        return $this->value;
    }
}
