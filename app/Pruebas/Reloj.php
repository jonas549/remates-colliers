<?php

namespace App\Pruebas;

use Carbon\CarbonImmutable;

/**
 * Hora y espera de la prueba de producción. Las pruebas automáticas la reemplazan por una que adelanta el reloj
 * (y corre el programador) en vez de esperar de verdad.
 */
class Reloj
{
    public function ahora(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    public function dormir(float $segundos): void
    {
        if ($segundos > 0) {
            usleep((int) round($segundos * 1_000_000));
        }
    }
}
