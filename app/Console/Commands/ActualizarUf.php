<?php

namespace App\Console\Commands;

use App\Models\Configuracion;
use App\Support\FuentesUf;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Actualiza el valor de la UF cuando la fuente configurada es automática (Bloque V). El programador lo ejecuta cada
 * hora; solo consulta si el valor guardado no es el de hoy. Desde el 09/12 prueba varias fuentes en orden
 * (App\Support\FuentesUf: CMF y mindicador.cl): mindicador.cl no responde desde el servidor de producción.
 * Si ninguna responde, el valor anterior se mantiene (la UF es solo referencia visual) y colliers:diagnostico avisa
 * cuando pasa de 2 días.
 */
class ActualizarUf extends Command
{
    protected $signature = 'colliers:actualizar-uf {--forzar : Consultar aunque la fuente sea manual o el valor ya sea de hoy}';

    protected $description = 'Actualiza la UF de referencia (CMF o mindicador.cl, en el orden configurado)';

    /** @deprecated Se mantiene por compatibilidad; las URL están en App\Support\FuentesUf. */
    public const URL = FuentesUf::URL_MINDICADOR;

    public function handle(FuentesUf $fuentes): int
    {
        $forzar = (bool) $this->option('forzar');
        if (! $forzar && Configuracion::valor('uf_fuente') !== 'mindicador') {
            $this->line('Fuente manual: no se consulta.');

            return self::SUCCESS;
        }
        $hoy = CarbonImmutable::now('America/Santiago')->toDateString();
        if (! $forzar && Configuracion::valor('uf_fecha') === $hoy && Configuracion::valor('uf_valor')) {
            $this->line("La UF ya es la de hoy ({$hoy}).");

            return self::SUCCESS;
        }

        try {
            ['valor' => $valor, 'fecha' => $dia, 'fuente' => $fuente] = $fuentes->obtener();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($fuentes->errores as $nombre => $error) {
            $this->warn("Fuente {$nombre} sin respuesta: {$error}");
        }

        Configuracion::guardar('uf_valor', number_format($valor, 2, '.', ''));
        Configuracion::guardar('uf_fecha', $dia);
        $this->info("UF del {$dia}: $" . number_format($valor, 2, ',', '.') . " (fuente: {$fuente})");

        return self::SUCCESS;
    }
}
