<?php

namespace App\Remates;

use App\Models\AccessLog;
use App\Models\Adjudicacion;
use App\Models\Documento;
use App\Models\Garantia;
use App\Models\Lote;
use App\Models\LoteImagen;
use App\Models\Puja;
use App\Models\Remate;
use App\Models\User;
use App\Subastas\Difusion\Emisor;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * «Borrar remate» del panel (pedido del cliente, 10/12): borra cualquier remate que no esté en vivo, con todo lo que
 * cuelga de él, en una sola transacción. Antes de borrar deja un respaldo JSON de todas las filas afectadas en
 * storage/app/private/respaldos y al terminar lo anota en la bitácora (access_logs, evento `remate_borrado`).
 *
 * Nunca borra usuarios ni postores reales. Si el remate es de prueba, borra además sus postores @demo.colliers.test,
 * igual que «Borrar subasta de prueba» (RemateDePrueba).
 *
 * Las pujas se borran por consulta: el modelo Puja impide borrarlas una a una, y eso sigue igual para todo lo demás.
 * Los comprobantes de garantía NO se borran del disco: son respaldo de un pago real y no van en el JSON; sus rutas
 * quedan en el respaldo (columna comprobante_ruta).
 */
class BorrarRemate
{
    public const EVENTO = 'remate_borrado';

    public function __construct(private readonly Emisor $emisor, private readonly RemateDePrueba $prueba) {}

    /**
     * Lo que se va a borrar, para el modal de confirmación.
     *
     * @return array{lotes: int, pujas: int, garantias: int, documentos: int, republicaciones: list<string>}
     */
    public function resumen(Remate $remate): array
    {
        $lotes = $remate->lotes()->pluck('id');

        return [
            'lotes' => $lotes->count(),
            'pujas' => Puja::whereIn('lote_id', $lotes)->count(),
            'garantias' => $remate->garantias()->count(),
            'documentos' => $remate->documentos()->count(),
            'republicaciones' => $remate->republicaciones()->orderBy('id')->pluck('folio')->all(),
        ];
    }

    /** Por qué este remate no se puede borrar ahora, o null si se puede. */
    public function impedimento(Remate $remate, ?CarbonInterface $ahora = null): ?string
    {
        if ($this->estaEnVivo($remate, $ahora)) {
            return "El remate {$remate->folio} está en vivo: no se puede borrar mientras se remata. Espera a que cierre el último lote.";
        }

        // Una habilitación única se constituye desde un remate pero vale para TODOS: borrarla con el remate dejaría a
        // esos postores sin habilitación en los demás remates, sin que nadie lo decida.
        $unicas = Garantia::where('remate_id', $remate->id)->where('alcance', Garantia::ALCANCE_UNICO)
            ->where('estado', '!=', Garantia::ESTADO_RECHAZADA)->count();
        if ($unicas > 0) {
            return "Desde {$remate->folio} se constituyeron {$unicas} " . ($unicas === 1 ? 'habilitación única' : 'habilitaciones únicas')
                . ', que valen para todos los remates. Borrarlo dejaría a esos postores sin habilitación: por ahora no se puede borrar.';
        }

        return null;
    }

    /** En vivo = ya abrió su primer lote y no terminaron todos, o algún lote está abierto o liquidando. */
    public function estaEnVivo(Remate $remate, ?CarbonInterface $ahora = null): bool
    {
        // Usa los lotes ya cargados si los hay (la ficha), igual que estadoVisible.
        $lotes = $remate->relationLoaded('lotes') ? $remate->lotes : $remate->lotes()->get();

        return $remate->estadoVisible($ahora) === Remate::VISTA_EN_VIVO
            || $lotes->contains(fn (Lote $l) => in_array($l->estado, [Lote::ESTADO_ABIERTO, Lote::ESTADO_LIQUIDANDO], true));
    }

    /**
     * Borra el remate. `$folioConfirmado` es lo que escribió quien borra: tiene que ser el folio exacto.
     *
     * @return array{folio: string, titulo: string, respaldo: string, archivo: string, conteos: array<string, int>}
     */
    public function borrar(Remate $remate, User $quien, string $folioConfirmado, ?string $ip = null, ?string $userAgent = null): array
    {
        if (trim($folioConfirmado) !== $remate->folio) {
            throw new DomainException("El folio no coincide. Para borrar, escribe exactamente {$remate->folio}.");
        }

        $respaldo = null;

        try {
            $resultado = DB::transaction(function () use ($remate, $quien, $ip, $userAgent, &$respaldo) {
                // Reintento por bloqueo mutuo: el respaldo del intento anterior se rehace con lo que hay ahora.
                if ($respaldo !== null) {
                    Storage::disk('local')->delete($respaldo);
                    $respaldo = null;
                }
                // Bloquea el remate y sus lotes (las mismas filas que bloquea el motor de pujas) y vuelve a revisar:
                // entre el clic y aquí pudo abrir un lote.
                $remate = Remate::whereKey($remate->id)->lockForUpdate()->firstOrFail();
                $loteIds = Lote::where('remate_id', $remate->id)->orderBy('id')->lockForUpdate()->pluck('id')->all();
                if (($motivo = $this->impedimento($remate)) !== null) {
                    throw new DomainException($motivo);
                }

                $filas = $this->filasAfectadas($remate, $loteIds);
                $respaldo = $this->guardarRespaldo($remate, $quien, $filas);

                $usuariosPrueba = $remate->es_demostracion
                    ? array_values(array_unique(array_merge(
                        array_column($filas['garantias'], 'user_id'),
                        array_column($filas['pujas'], 'user_id'),
                    )))
                    : [];

                // Los remates nuevos creados desde este («Crear remate nuevo») siguen existiendo: solo pierden el
                // enlace al original (la clave foránea es restrict). Quedan anotados en el respaldo.
                Remate::where('remate_origen_id', $remate->id)->update(['remate_origen_id' => null]);
                Lote::whereIn('lote_origen_id', $loteIds)->whereNotIn('id', $loteIds)->update(['lote_origen_id' => null]);

                // Orden por las claves foráneas: adjudicaciones → pujas; garantías y documentos → lotes → remate.
                Adjudicacion::whereIn('lote_id', $loteIds)->delete();
                $this->consultaNotificaciones($remate, $filas)?->delete();
                Puja::whereIn('lote_id', $loteIds)->delete();
                DB::table('puja_intentos')->whereIn('lote_id', $loteIds)->delete();
                Garantia::where('remate_id', $remate->id)->orWhereIn('lote_id', $loteIds)->delete();
                DB::table('suscripciones')->where('remate_id', $remate->id)->delete();
                LoteImagen::whereIn('lote_id', $loteIds)->delete();
                DB::table('lote_visitas')->whereIn('lote_id', $loteIds)->delete();
                Documento::where('remate_id', $remate->id)->orWhereIn('lote_id', $loteIds)->delete();
                Lote::whereIn('id', $loteIds)->delete();
                $remate->delete();

                $postoresPrueba = $usuariosPrueba === [] ? 0 : $this->prueba->borrarPostoresDePrueba($usuariosPrueba);

                $conteos = array_map('count', $filas) + ['postores_de_prueba' => $postoresPrueba];
                AccessLog::create([
                    'user_id' => $quien->id, 'email' => $quien->email, 'evento' => self::EVENTO,
                    'ip' => $ip, 'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 512),
                    'detalle' => [
                        'remate_id' => $remate->id, 'folio' => $remate->folio, 'titulo' => $remate->titulo,
                        'respaldo' => $respaldo, 'conteos' => $conteos,
                    ],
                ]);

                return ['remate' => $remate, 'filas' => $filas, 'conteos' => $conteos];
            }, 3);
        } catch (Throwable $e) {
            // Si no se borró nada, un respaldo suelto confundiría: se quita.
            if ($respaldo !== null) {
                Storage::disk('local')->delete($respaldo);
            }
            throw $e;
        }

        // Archivos y JSON público, recién después del commit (un rollback no devuelve un archivo borrado).
        $this->borrarArchivos($resultado['filas']);
        try {
            $this->emisor->retirarEstado($resultado['remate']);
        } catch (Throwable $e) {
            report($e);
        }

        return [
            'folio' => $resultado['remate']->folio,
            'titulo' => $resultado['remate']->titulo,
            'respaldo' => $respaldo,
            'archivo' => basename($respaldo),
            'conteos' => $resultado['conteos'],
        ];
    }

    /**
     * Todas las filas que se borran o cambian, tal como están en la base (sin casts: sirven para restaurar).
     *
     * @param  list<int>  $loteIds
     * @return array<string, list<array<string, mixed>>>
     */
    private function filasAfectadas(Remate $remate, array $loteIds): array
    {
        $tabla = fn (string $nombre, callable $filtro) => $filtro(DB::table($nombre))->orderBy('id')->get()
            ->map(fn ($fila) => (array) $fila)->all();

        $filas = [
            'remates' => $tabla('remates', fn ($q) => $q->where('id', $remate->id)),
            'lotes' => $tabla('lotes', fn ($q) => $q->whereIn('id', $loteIds)),
            'lote_imagenes' => $tabla('lote_imagenes', fn ($q) => $q->whereIn('lote_id', $loteIds)),
            'lote_visitas' => $tabla('lote_visitas', fn ($q) => $q->whereIn('lote_id', $loteIds)),
            'documentos' => $tabla('documentos', fn ($q) => $q->where('remate_id', $remate->id)->orWhereIn('lote_id', $loteIds)),
            'garantias' => $tabla('garantias', fn ($q) => $q->where('remate_id', $remate->id)->orWhereIn('lote_id', $loteIds)),
            'pujas' => $tabla('pujas', fn ($q) => $q->whereIn('lote_id', $loteIds)),
            'puja_intentos' => $tabla('puja_intentos', fn ($q) => $q->whereIn('lote_id', $loteIds)),
            'adjudicaciones' => $tabla('adjudicaciones', fn ($q) => $q->whereIn('lote_id', $loteIds)),
            'suscripciones' => $tabla('suscripciones', fn ($q) => $q->where('remate_id', $remate->id)),
        ];
        $filas['notificaciones_log'] = ($consulta = $this->consultaNotificaciones($remate, $filas)) === null ? []
            : $consulta->toBase()->orderBy('id')->get()->map(fn ($fila) => (array) $fila)->all();
        // Referencias que se desvinculan (no se borran): remates y lotes nuevos creados desde este.
        $filas['remates_republicados'] = $tabla('remates', fn ($q) => $q->where('remate_origen_id', $remate->id));
        $filas['lotes_republicados'] = $tabla('lotes', fn ($q) => $q->whereIn('lote_origen_id', $loteIds)->whereNotIn('id', $loteIds));

        return $filas;
    }

    /** Correos registrados sobre el remate, sus lotes, adjudicaciones o garantías (relación polimórfica, sin clave foránea). */
    private function consultaNotificaciones(Remate $remate, array $filas): ?\Illuminate\Database\Eloquent\Builder
    {
        $objetivos = [
            (new Remate)->getMorphClass() => [$remate->id],
            (new Lote)->getMorphClass() => array_column($filas['lotes'], 'id'),
            (new Adjudicacion)->getMorphClass() => array_column($filas['adjudicaciones'], 'id'),
            (new Garantia)->getMorphClass() => array_column($filas['garantias'], 'id'),
        ];

        return \App\Models\NotificacionLog::query()->where(function ($q) use ($objetivos) {
            foreach ($objetivos as $tipo => $ids) {
                if ($ids !== []) {
                    $q->orWhere(fn ($s) => $s->where('notificable_type', $tipo)->whereIn('notificable_id', $ids));
                }
            }
        });
    }

    /** Respaldo JSON en storage/app/private/respaldos, con PHP puro (en el hosting no hay mysqldump). Devuelve la ruta en el disco local. */
    private function guardarRespaldo(Remate $remate, User $quien, array $filas): string
    {
        $ahora = CarbonImmutable::now('UTC');
        $folio = preg_replace('/[^A-Za-z0-9_-]+/', '-', $remate->folio);
        $ruta = 'respaldos/remate-' . $folio . '-' . $ahora->setTimezone('America/Santiago')->format('Ymd-His') . '.json';
        if (Storage::disk('local')->exists($ruta)) {
            $ruta = substr($ruta, 0, -5) . '-' . bin2hex(random_bytes(3)) . '.json';
        }

        $contenido = json_encode([
            'tipo' => 'respaldo_remate_borrado',
            'version' => 1,
            'generado_en_utc' => $ahora->format('Y-m-d H:i:s'),
            'borrado_por' => ['id' => $quien->id, 'email' => $quien->email, 'nombre' => $quien->name],
            'remate' => ['id' => $remate->id, 'folio' => $remate->folio, 'titulo' => $remate->titulo, 'es_demostracion' => (bool) $remate->es_demostracion],
            'conteos' => array_map('count', $filas),
            'nota' => 'Filas tal como estaban en la base (fechas en UTC, montos en pesos). remates_republicados y lotes_republicados no se borraron: solo se puso en nulo su remate_origen_id / lote_origen_id. Los archivos de fotos y documentos se borraron; los comprobantes de garantía siguen en storage/app/private.',
            'tablas' => $filas,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        if (! Storage::disk('local')->put($ruta, $contenido)) {
            throw new RuntimeException('No se pudo guardar el respaldo en storage/app/private/respaldos: no se borró nada.');
        }

        return $ruta;
    }

    /** Fotos (disco público) y documentos (disco local) que ninguna otra fila usa: un remate republicado comparte archivos. */
    private function borrarArchivos(array $filas): void
    {
        try {
            foreach (array_unique(array_column($filas['lote_imagenes'], 'ruta')) as $ruta) {
                if (! str_starts_with($ruta, 'img/') && ! LoteImagen::where('ruta', $ruta)->exists()) {
                    Storage::disk('public')->delete($ruta);
                }
            }
            foreach (array_unique(array_column($filas['documentos'], 'ruta')) as $ruta) {
                if (! Documento::where('ruta', $ruta)->exists()) {
                    Storage::disk('local')->delete($ruta);
                }
            }
        } catch (Throwable $e) {
            // El remate ya se borró: un archivo que no se pudo quitar no lo revierte.
            report($e);
        }
    }
}
