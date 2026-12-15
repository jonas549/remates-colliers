<?php

namespace App\Models;

use App\Casts\FechaUtc;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/** Intento fallido de `colliers:actualizar-uf` (15/12). También queda en el log de la aplicación. */
#[Table('uf_fallos')]
#[WithoutTimestamps]
#[Fillable(['ocurrido_en', 'forzado', 'motivo', 'fuentes', 'valor_vigente', 'fecha_vigente'])]
class UfFallo extends Model
{
    protected function casts(): array
    {
        return [
            'ocurrido_en' => FechaUtc::class,
            'forzado' => 'boolean',
            'fuentes' => 'array',
            'valor_vigente' => 'float',
        ];
    }
}
