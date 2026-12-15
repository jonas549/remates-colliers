<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;

/*
 * Programador de tareas. En el servidor hay UNA sola línea de cron que ejecuta `schedule:run` cada minuto;
 * toda tarea periódica nueva se agrega aquí, nunca como cron adicional (el hosting no tiene Supervisor).
 *
 * Todas las tareas son Schedule::call(fn () => Artisan::call(...)), NUNCA Schedule::command(): el hosting de
 * producción (sinc.cl) deshabilita proc_open y popen también en CLI, y Schedule::command() lanza cada comando
 * como proceso aparte (Symfony Process). Así todo corre dentro del mismo proceso de schedule:run.
 * Las tareas corren en orden: la cola va al final para que el resto no espere sus hasta 50 s.
 */

// Latido: permite a colliers:diagnostico confirmar que el cron está corriendo.
Schedule::call(function () {
    $archivo = config('colliers.latido_programador');
    File::ensureDirectoryExists(dirname($archivo));
    touch($archivo);
})->name('latido-programador')->everyMinute();

// Respaldo del cierre perezoso (Bloque J): liquida lotes vencidos que ninguna petición detectó.
Schedule::call(fn () => Artisan::call('colliers:liquidar'))
    ->name('liquidar-lotes')
    ->everyMinute()
    ->withoutOverlapping(5);

// UF de referencia (Bloque V): cada hora; solo consulta (CMF y luego mindicador.cl) si la fuente es automática y
// el valor no es de hoy. El comando registra sus fallos en el log y en `uf_fallos`: aquí se descarta su código de salida.
Schedule::call(fn () => Artisan::call('colliers:actualizar-uf'))
    ->name('actualizar-uf')
    ->hourly()
    ->withoutOverlapping(10);

// Recordatorios antes del remate (Bloque M): encola los correos; la cola de este mismo minuto los envía.
Schedule::call(fn () => Artisan::call('colliers:recordatorios'))
    ->name('recordatorios')
    ->everyTenMinutes()
    ->withoutOverlapping(10);

// Documentos de registros abandonados (Bloque D): el formulario los conserva entre intentos; a las 24 h se borran.
Schedule::call(fn () => Artisan::call('colliers:limpiar-temporales'))
    ->name('limpiar-temporales')
    ->dailyAt('04:10')
    ->withoutOverlapping(10);

// Cola de trabajos (correos y demás) procesada por cron: termina cuando la cola queda vacía y nunca dura más
// de 50 s, para no superponerse con la ejecución del minuto siguiente.
Schedule::call(fn () => Artisan::call('queue:work', [
    '--stop-when-empty' => true,
    '--max-time' => 50,
    '--tries' => 3,
    '--backoff' => 60,
]))
    ->name('cola-por-minuto')
    ->everyMinute()
    ->withoutOverlapping(5);
