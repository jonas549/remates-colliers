<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cada intento fallido de `colliers:actualizar-uf` (15/12, observación de TI de Colliers). El programador corre la tarea
 * con Artisan::call y descarta su código de salida: en producción la UF estuvo 5 días atrasada sin ningún rastro.
 * Migración aditiva: tabla nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uf_fallos', function (Blueprint $table) {
            $table->id();
            $table->dateTime('ocurrido_en')->index();
            // true: botón del panel o --forzar; false: la tarea de cada hora.
            $table->boolean('forzado')->default(false);
            $table->text('motivo');
            // Motivo por fuente consultada: {"cmf": "…", "mindicador": "…"}.
            $table->json('fuentes')->nullable();
            // La UF que el sitio siguió mostrando.
            $table->decimal('valor_vigente', 12, 2)->nullable();
            $table->date('fecha_vigente')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uf_fallos');
    }
};
