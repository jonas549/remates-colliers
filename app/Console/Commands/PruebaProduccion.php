<?php

namespace App\Console\Commands;

use App\Models\PruebaProduccion as Prueba;
use App\Pruebas\EjecutorPrueba;
use DomainException;
use Illuminate\Console\Command;

/**
 * Prueba de punta a punta en producción (09/12, exigida antes del remate piloto): respaldo, remate de prueba oculto,
 * N postores de prueba pujando por HTTP en paralelo, cierre por el programador y la cola, verificación e informe.
 *
 * Corre en la Terminal de cPanel, en un solo proceso (Http::pool = curl_multi): sin proc_open, popen ni exec.
 * Es la ÚNICA vía para crear un remate de prueba en producción; `colliers:remate-demo` sigue negándose ahí.
 * Después: `colliers:prueba-produccion:limpiar`.
 */
class PruebaProduccion extends Command
{
    protected $signature = 'colliers:prueba-produccion
        {--usuarios=10 : Postores de prueba pujando a la vez (2 a 50)}
        {--minutos=10 : Duración del lote (1 a 60)}
        {--correo=pruebas@subastas.colliers.cl : Buzón de prueba; los postores usan buzón+1@, buzón+2@… y la administración buzón+admin@}
        {--intervalo=5 : Segundos entre rondas de pujas}
        {--espera=360 : Segundos máximos de espera del cierre por el cron y de los correos por la cola}
        {--url= : Dirección del sitio (por defecto APP_URL)}
        {--confirmar : No preguntar antes de empezar}';

    protected $description = 'Prueba de carga y de punta a punta en producción con un remate de prueba oculto';

    public function handle(EjecutorPrueba $ejecutor): int
    {
        $opciones = [
            'usuarios' => (int) $this->option('usuarios'),
            'minutos' => (int) $this->option('minutos'),
            'correo' => trim((string) $this->option('correo')),
            'intervalo' => (float) $this->option('intervalo'),
            'espera' => max(60, (int) $this->option('espera')),
            'url' => rtrim((string) ($this->option('url') ?: config('app.url')), '/'),
        ];

        $this->warn('Prueba en ' . app()->environment() . " contra {$opciones['url']}:");
        $this->line("  · respaldo de la base y conteo de todas las tablas antes de crear nada;");
        $this->line("  · remate de prueba OCULTO con 1 lote de {$opciones['minutos']} min y {$opciones['usuarios']} postores de prueba;");
        $this->line("  · durante la prueba NINGÚN correo sale fuera de {$opciones['correo']} (los demás se bloquean y se registran);");
        $this->line('  · el cierre lo hace el cron (schedule:run): tiene que estar funcionando.');
        if (! $this->option('confirmar') && ! $this->confirm('¿Empezar la prueba?')) {
            $this->line('Cancelada. No se creó nada.');

            return self::FAILURE;
        }

        try {
            $prueba = $ejecutor->ejecutar($opciones, fn (string $texto) => $this->line($texto));
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->line((string) file_get_contents($prueba->informe));
        $this->info("Informe guardado en {$prueba->informe}");

        return $prueba->estado === Prueba::ESTADO_TERMINADA ? self::SUCCESS : self::FAILURE;
    }
}
