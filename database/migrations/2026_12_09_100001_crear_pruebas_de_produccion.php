<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Prueba de punta a punta en producción (09/12, pedido de Valentina antes del remate piloto).
 *
 * - `pruebas_produccion`: tabla de control con los id de TODO lo que crea `colliers:prueba-produccion`, los conteos de
 *   las tablas antes de empezar y el estado de la prueba. `colliers:prueba-produccion:limpiar` borra solo lo registrado
 *   aquí y al final borra también la fila de control (el informe queda en storage/app/private/pruebas).
 * - `users.es_prueba`: marca inequívoca de los postores de esa prueba (además del remate con `es_demostracion`).
 *
 * Migración aditiva: tabla nueva y columna con valor por defecto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pruebas_produccion', function (Blueprint $table) {
            $table->id();
            // preparando | en_curso | terminada | fallida (la fila se borra al limpiar)
            $table->string('estado', 20)->index();
            // Buzón al que pueden ir los correos mientras dure la prueba (y sus variantes con «+»).
            $table->string('correo');
            $table->unsignedBigInteger('remate_id')->nullable()->index();
            $table->json('parametros')->nullable();
            $table->json('ids')->nullable();
            $table->longText('conteos_antes')->nullable();
            $table->string('respaldo')->nullable();
            $table->string('informe')->nullable();
            $table->json('correos_bloqueados')->nullable();
            // El bloqueo de correos se apaga solo pasada esta hora, aunque el comando se haya cortado a mitad.
            $table->dateTime('activa_hasta')->nullable();
            $table->dateTime('terminada_en')->nullable();
            $table->datetimes();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('es_prueba')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['es_prueba']);
            $table->dropColumn('es_prueba');
        });
        Schema::dropIfExists('pruebas_produccion');
    }
};
