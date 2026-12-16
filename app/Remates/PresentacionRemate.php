<?php

namespace App\Remates;

use App\Models\Garantia;
use App\Models\Lote;
use App\Models\Remate;
use App\Support\Formato;
use Carbon\CarbonImmutable;

/** Datos de remates listos para las pantallas del panel (misma forma que usaban los datos de ejemplo del Bloque T). */
class PresentacionRemate
{
    public const ETIQUETAS_PANEL = [
        Remate::VISTA_BORRADOR => ['Borrador', 'borrador'],
        Remate::VISTA_PROXIMO => ['Próxima', 'proximo'],
        Remate::VISTA_EN_VIVO => ['En vivo', 'vivo'],
        Remate::VISTA_ADJUDICADO => ['Adjudicada', 'adjudicada'],
        Remate::VISTA_CERRADO => ['Cerrada', 'cerrado'],
        Remate::VISTA_CANCELADO => ['Cancelada', 'cerrado'],
    ];

    /** Estado del lote en el panel: etiqueta y tono del distintivo. */
    public const ETIQUETAS_LOTE = [
        Lote::ESTADO_PROGRAMADO => ['Programado', 'proximo'],
        Lote::ESTADO_ABIERTO => ['Abierto', 'vivo'],
        Lote::ESTADO_LIQUIDANDO => ['Liquidando', 'revision'],
        Lote::ESTADO_ADJUDICADO => ['Adjudicado', 'adjudicada'],
        Lote::ESTADO_DESIERTO => ['Desierto', 'cerrado'],
        Lote::ESTADO_CERRADO => ['Cerrado', 'cerrado'],
        Lote::ESTADO_INCUMPLIDO => ['Incumplido', 'rechazada'],
    ];

    /**
     * Lotes de un remate, en su orden, para desplegarlos bajo su fila en «Subastas». Usa los lotes ya cargados.
     *
     * @return list<array{id: int, posicion: string, orden: int, direccion: string, detalle: string, base: string, estado: string, tono: string}>
     */
    public static function lotes(Remate $remate, CarbonImmutable $ahora): array
    {
        $total = $remate->lotes->count();

        return $remate->lotes->map(function (Lote $l) use ($remate, $total, $ahora) {
            [$etiqueta, $tono] = self::estadoLote($remate, $l, $ahora);

            return [
                'id' => $l->id,
                'orden' => $l->orden,
                'posicion' => "{$l->orden} de {$total}",
                'direccion' => $l->direccion ?: $l->titulo,
                'detalle' => collect([$l->tipo_propiedad, $l->comuna])->filter()->join(' · '),
                'base' => Formato::clp($l->precio_base),
                'estado' => $etiqueta,
                'tono' => $tono,
            ];
        })->values()->all();
    }

    /**
     * Etiqueta y tono del lote. Como el motor abre y liquida al primer acceso o con el cron, entre medio manda el reloj: un
     * lote que ya abrió no se muestra «Programado». Los lotes de un remate cancelado no están programados para nada.
     *
     * @return array{0: string, 1: string}
     */
    public static function estadoLote(Remate $remate, Lote $lote, CarbonImmutable $ahora): array
    {
        $estado = $lote->estado;
        if (! in_array($estado, Lote::ESTADOS_TERMINALES, true)) {
            if ($remate->estado === Remate::ESTADO_CANCELADO) {
                return ['Cancelado', 'cerrado'];
            }
            if (in_array($remate->estado, [Remate::ESTADO_PUBLICADO, Remate::ESTADO_EN_CURSO], true)) {
                $estado = match (true) {
                    $lote->vencido($ahora) => Lote::ESTADO_LIQUIDANDO,
                    $lote->abre_en !== null && $ahora->greaterThanOrEqualTo($lote->abre_en) => Lote::ESTADO_ABIERTO,
                    default => $estado,
                };
            }
        }

        return self::ETIQUETAS_LOTE[$estado] ?? [$estado, 'cerrado'];
    }

    public static function direccion(Remate $remate): string
    {
        $lotes = $remate->lotes;

        return $lotes->count() === 1 ? ($lotes->first()->direccion ?: $remate->titulo) : $remate->titulo;
    }

    public static function comuna(Remate $remate): string
    {
        $comunas = $remate->lotes->pluck('comuna')->filter()->unique();

        return $comunas->count() > 1 ? $remate->lotes->count() . ' lotes' : (string) $comunas->first();
    }

    /** Fila de la tabla de Subastas del panel. */
    public static function fila(Remate $remate, CarbonImmutable $ahora): array
    {
        $vista = $remate->estadoVisible($ahora);
        [$etiqueta, $tono] = self::ETIQUETAS_PANEL[$vista];
        $lotes = $remate->lotes;
        $actual = $lotes->sum(fn (Lote $l) => (int) $l->precio_actual) ?: null;
        $garantias = $remate->garantias;
        $aprobadas = $garantias->where('estado', Garantia::ESTADO_APROBADA)->count();

        return [
            'id' => $remate->id,
            'slug' => $remate->slug,
            'folio' => $remate->folio . ($remate->es_demostracion ? ' · PRUEBA' : ''),
            'direccion' => self::direccion($remate),
            'comuna' => self::comuna($remate),
            'martillero' => $remate->martillero?->name ?? 'Sin martillero',
            'estado' => $etiqueta,
            'tono' => $tono,
            'vista' => $vista,
            'base' => (int) $lotes->sum('precio_base'),
            'actual' => $vista === Remate::VISTA_CERRADO ? null : $actual,
            'garantia' => $remate->montoGarantia((int) $lotes->sum('precio_base')),
            'inscritos' => $vista === Remate::VISTA_BORRADOR ? '—'
                : (in_array($vista, [Remate::VISTA_EN_VIVO, Remate::VISTA_ADJUDICADO, Remate::VISTA_CERRADO], true)
                    ? "{$aprobadas} habilitados" : $garantias->count() . ' inscritos'),
            'inicio' => Formato::fechaCorta($remate->abreEn(), $ahora),
            'cierre' => Formato::fechaCorta($remate->cierraEn(), $ahora),
            'lotes' => $lotes->count(),
        ];
    }
}
