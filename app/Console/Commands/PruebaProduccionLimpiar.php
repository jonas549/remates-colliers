<?php

namespace App\Console\Commands;

use App\Models\PruebaProduccion;
use App\Pruebas\LimpiarPrueba;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Borra SOLO lo creado por `colliers:prueba-produccion` (según los id registrados) y compara los conteos de todas las
 * tablas con los de antes de la prueba. La diferencia debe ser 0; si no lo es, lo dice tabla por tabla.
 */
class PruebaProduccionLimpiar extends Command
{
    protected $signature = 'colliers:prueba-produccion:limpiar
        {--id= : Solo esta prueba (por defecto, todas las registradas)}
        {--forzar : Limpiar aunque el lote de prueba no haya cerrado}';

    protected $description = 'Borra lo creado por la prueba de producción y compara los conteos con los de antes';

    public function handle(LimpiarPrueba $limpiar): int
    {
        if (! Schema::hasTable('pruebas_produccion')) {
            $this->error('Falta la migración de pruebas_produccion (php artisan migrate --force).');

            return self::FAILURE;
        }
        $pruebas = PruebaProduccion::when($this->option('id'), fn ($q, $id) => $q->whereKey((int) $id))->orderBy('id')->get();
        if ($pruebas->isEmpty()) {
            $this->info('No hay pruebas registradas: nada que limpiar.');

            return self::SUCCESS;
        }

        $resultado = self::SUCCESS;
        foreach ($pruebas as $prueba) {
            try {
                $r = $limpiar->limpiar($prueba, (bool) $this->option('forzar'));
            } catch (DomainException $e) {
                $this->error("Prueba #{$prueba->id}: {$e->getMessage()}");
                $resultado = self::FAILURE;

                continue;
            }
            $this->line($r['texto']);
            if ($r['residuos'] > 0) {
                $this->error("Quedaron {$r['residuos']} residuos de la prueba #{$prueba->id}.");
                $resultado = self::FAILURE;
            } elseif ($r['diferencia_total'] === 0) {
                $this->info("Prueba #{$prueba->id} limpia: diferencia 0 en todas las tablas.");
            } else {
                $this->warn("Prueba #{$prueba->id} limpia, pero los conteos NO coinciden con los de antes (diferencia total {$r['diferencia_total']}): ver el detalle arriba.");
            }
        }

        return $resultado;
    }
}
