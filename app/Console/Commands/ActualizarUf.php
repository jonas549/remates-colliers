<?php

namespace App\Console\Commands;

use App\Models\Configuracion;
use App\Models\UfFallo;
use App\Support\FuentesUf;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Actualiza el valor de la UF cuando la fuente configurada es automática (Bloque V). El programador lo ejecuta cada
 * hora; solo consulta si el valor guardado no es el de hoy. Desde el 09/12 prueba varias fuentes en orden
 * (App\Support\FuentesUf: CMF, SII y mindicador.cl): mindicador.cl no responde desde el servidor de producción.
 * Si ninguna responde, el valor anterior se mantiene (la UF es solo referencia visual) y colliers:diagnostico avisa
 * cuando pasa de 2 días. Desde el 15/12 cada fallo queda en el log y en la tabla `uf_fallos`, y el panel avisa si la UF
 * tiene más de 1 día de atraso (App\Support\AvisoUf).
 */
class ActualizarUf extends Command
{
    protected $signature = 'colliers:actualizar-uf {--forzar : Consultar aunque la fuente sea manual o el valor ya sea de hoy}';

    protected $description = 'Actualiza la UF de referencia (CMF, SII o mindicador.cl, en el orden configurado)';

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
            $this->registrarFallo($e->getMessage(), $fuentes->errores, $forzar);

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

    /** El programador descarta el código de salida de la tarea: sin esto el fallo no deja rastro. */
    private function registrarFallo(string $motivo, array $porFuente, bool $forzado): void
    {
        $valor = Configuracion::valor('uf_valor');
        $fecha = Configuracion::valor('uf_fecha') ?: null;
        Log::error('La UF no se pudo actualizar', [
            'fuentes' => $porFuente, 'forzado' => $forzado, 'valor_vigente' => $valor, 'fecha_vigente' => $fecha,
        ]);

        try {
            UfFallo::create([
                'ocurrido_en' => now('UTC'), 'forzado' => $forzado, 'motivo' => $motivo, 'fuentes' => $porFuente,
                'valor_vigente' => $valor, 'fecha_vigente' => $fecha,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
