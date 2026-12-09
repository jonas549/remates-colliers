<?php

namespace App\Models;

use App\Casts\FechaUtc;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Fila de control de una prueba de punta a punta en producción (`colliers:prueba-produccion`, 09/12).
 *
 * Guarda los id de todo lo que la prueba crea (para que `colliers:prueba-produccion:limpiar` borre SOLO eso), los
 * conteos de todas las tablas antes de empezar y el buzón de prueba. Mientras está `en_curso` y no pasó `activa_hasta`,
 * App\Pruebas\GuardiaCorreo bloquea todo correo que no vaya a ese buzón.
 */
class PruebaProduccion extends Model
{
    protected $table = 'pruebas_produccion';

    protected $guarded = ['id'];

    public const ESTADO_PREPARANDO = 'preparando';

    public const ESTADO_EN_CURSO = 'en_curso';

    public const ESTADO_TERMINADA = 'terminada';

    public const ESTADO_FALLIDA = 'fallida';

    protected function casts(): array
    {
        return [
            'parametros' => 'array',
            'ids' => 'array',
            'conteos_antes' => 'array',
            'correos_bloqueados' => 'array',
            'activa_hasta' => FechaUtc::class,
            'terminada_en' => FechaUtc::class,
        ];
    }

    /**
     * Prueba con el bloqueo de correos encendido: en curso (o preparándose) y sin pasar `activa_hasta`.
     * Si la tabla no existe todavía (migración pendiente) no hay prueba: el correo normal no puede romperse por esto.
     */
    public static function activa(?CarbonImmutable $ahora = null): ?self
    {
        try {
            if (! Schema::hasTable('pruebas_produccion')) {
                return null;
            }
            $ahora ??= CarbonImmutable::now('UTC');

            return self::whereIn('estado', [self::ESTADO_PREPARANDO, self::ESTADO_EN_CURSO])
                ->where('activa_hasta', '>', $ahora->format('Y-m-d H:i:s'))
                ->latest('id')->first();
        } catch (Throwable) {
            return null;
        }
    }

    /** Prueba (no limpiada) a la que pertenece este remate, si es uno de prueba. */
    public static function deRemate(Remate $remate): ?self
    {
        if (! $remate->es_demostracion) {
            return null;
        }
        try {
            return self::where('remate_id', $remate->id)->latest('id')->first();
        } catch (Throwable) {
            return null;
        }
    }

    /** ¿Esta dirección es el buzón de prueba o una variante suya con «+» (pruebas+1@…, pruebas+admin@…)? */
    public function permite(string $direccion): bool
    {
        return self::coincideConBuzon($direccion, $this->correo);
    }

    public static function coincideConBuzon(string $direccion, string $buzon): bool
    {
        [$local, $dominio] = array_pad(explode('@', mb_strtolower(trim($buzon)), 2), 2, '');
        [$dirLocal, $dirDominio] = array_pad(explode('@', mb_strtolower(trim($direccion)), 2), 2, '');
        if ($local === '' || $dominio === '' || $dirDominio !== $dominio) {
            return false;
        }

        return $dirLocal === $local || str_starts_with($dirLocal, $local . '+');
    }

    /** Variante del buzón con etiqueta: pruebas+3@…, pruebas+admin@… */
    public function correoCon(string $etiqueta): string
    {
        [$local, $dominio] = explode('@', mb_strtolower($this->correo), 2);

        return "{$local}+{$etiqueta}@{$dominio}";
    }

    /** Agrega un id a la lista registrada (se guarda al instante: si el comando se corta, la limpieza lo encuentra). */
    public function registrar(string $tipo, int|array $id): void
    {
        $ids = $this->ids ?? [];
        foreach ((array) $id as $uno) {
            $ids[$tipo][] = (int) $uno;
        }
        $ids[$tipo] = array_values(array_unique($ids[$tipo] ?? []));
        $this->ids = $ids;
        $this->save();
    }

    /** @return list<int> */
    public function idsDe(string $tipo): array
    {
        return array_map('intval', $this->ids[$tipo] ?? []);
    }
}
