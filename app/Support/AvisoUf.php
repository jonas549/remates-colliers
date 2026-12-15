<?php

namespace App\Support;

use App\Models\Configuracion;
use App\Models\UfFallo;
use Carbon\CarbonImmutable;
use Throwable;

/** Aviso del panel cuando la UF publicada está atrasada (15/12, observación de TI de Colliers). */
class AvisoUf
{
    /** Días entre la fecha de la UF publicada y hoy en Santiago; null si no hay fecha legible. */
    public static function diasDeAtraso(): ?int
    {
        $fecha = (string) Configuracion::valor('uf_fecha');
        if ($fecha === '') {
            return null;
        }
        try {
            $dia = CarbonImmutable::parse($fecha, Formato::ZONA)->startOfDay();
        } catch (Throwable) {
            return null;
        }

        return max(0, (int) round($dia->diffInDays(CarbonImmutable::now(Formato::ZONA)->startOfDay(), false)));
    }

    /** Qué avisar, o null si la UF está al día. Sin valor y con fuente manual no avisa: es la forma de no mostrar UF. */
    public static function mensaje(): ?string
    {
        $automatica = Configuracion::valor('uf_fuente') === 'mindicador';
        if (Sitio::uf() === null) {
            return $automatica ? 'La UF no tiene valor: el sitio no muestra referencias en UF.' : null;
        }
        $dias = self::diasDeAtraso();
        if ($dias === null) {
            return 'La UF publicada no tiene fecha: no se puede saber si está vigente.';
        }
        if ($dias <= (int) config('colliers.uf.dias_aviso_panel', 1)) {
            return null;
        }
        $fecha = Formato::dia(CarbonImmutable::parse((string) Configuracion::valor('uf_fecha'), Formato::ZONA));

        return "La UF está atrasada {$dias} días: el sitio muestra la del {$fecha}."
            . ($automatica ? ' La actualización automática no está funcionando.' : ' La fuente es manual: hay que cargar el valor de hoy.');
    }

    /** Último intento fallido; null si no hay o si la tabla todavía no existe (código nuevo, migración pendiente). */
    public static function ultimoFallo(): ?UfFallo
    {
        try {
            return UfFallo::query()->latest('ocurrido_en')->latest('id')->first();
        } catch (Throwable) {
            return null;
        }
    }
}
