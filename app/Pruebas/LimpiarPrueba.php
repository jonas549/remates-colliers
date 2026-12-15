<?php

namespace App\Pruebas;

use App\Models\PruebaProduccion;
use App\Models\Remate;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Borra SOLO lo que creó una prueba de producción, según los id registrados en `pruebas_produccion`, y compara los
 * conteos de todas las tablas con los guardados antes de la prueba (09/12).
 *
 * Antes de borrar comprueba que cada registro sea de verdad de la prueba (remate marcado de prueba, usuarios con
 * `es_prueba` y correo del buzón de prueba): si algo no calza, no borra nada.
 */
class LimpiarPrueba
{
    /**
     * @return array{texto: string, diferencia_total: int, residuos: int}
     */
    public function limpiar(PruebaProduccion $prueba, bool $forzar = false): array
    {
        $ahora = CarbonImmutable::now('UTC');
        $remateIds = $prueba->idsDe('remates');
        $loteIds = $prueba->idsDe('lotes');
        $userIds = $prueba->idsDe('users');
        $postorIds = $prueba->idsDe('postores');

        // 1. Comprobaciones: nada que no sea de la prueba.
        $remates = Remate::whereIn('id', $remateIds)->get();
        if ($remates->contains(fn (Remate $r) => ! $r->es_demostracion)) {
            throw new DomainException('Un remate registrado no está marcado como de prueba: no se borra nada.');
        }
        $usuarios = User::whereIn('id', $userIds)->get();
        if ($usuarios->contains(fn (User $u) => ! $u->es_prueba || ! $prueba->permite($u->email) || $u->rol !== User::ROL_POSTOR)) {
            throw new DomainException('Un usuario registrado no es un postor de prueba del buzón: no se borra nada.');
        }
        if (DB::table('lotes')->whereIn('id', $loteIds)->whereNotIn('remate_id', $remateIds)->exists()
            || DB::table('postores')->whereIn('id', $postorIds)->whereNotIn('user_id', $userIds)->exists()) {
            throw new DomainException('Hay lotes o postores registrados que no pertenecen a la prueba: no se borra nada.');
        }
        $abierto = DB::table('lotes')->whereIn('id', $loteIds)->whereNotIn('estado', \App\Models\Lote::ESTADOS_TERMINALES)
            ->where('cierra_en', '>', $ahora->subMinutes(2)->format('Y-m-d H:i:s'))->exists();
        if ($abierto && ! $forzar) {
            throw new DomainException('El lote de prueba todavía no cierra (o cerró hace menos de 2 minutos). Espera o usa --forzar.');
        }

        $emails = $usuarios->pluck('email')->all();
        $ips = DB::table('access_logs')->whereIn('user_id', $userIds)->whereNotNull('ip')->distinct()->pluck('ip')->all();
        $slugs = $remates->pluck('slug')->all();
        $borrado = [];

        // 2. Borrado, en orden de dependencias, en una sola transacción.
        DB::transaction(function () use ($prueba, $remateIds, $loteIds, $userIds, $postorIds, $emails, &$borrado) {
            $b = function (string $tabla, callable $filtro) use (&$borrado) {
                $n = $filtro(DB::table($tabla))->delete();
                $borrado[$tabla] = ($borrado[$tabla] ?? 0) + $n;
            };
            $b('adjudicaciones', fn ($q) => $q->whereIn('lote_id', $loteIds));
            // La tabla de pujas solo crece en un remate real (el modelo lo impide). Aquí se borra por consulta y solo
            // lo de los lotes de prueba, ya comprobados arriba.
            $b('pujas', fn ($q) => $q->whereIn('lote_id', $loteIds));
            $b('puja_intentos', fn ($q) => $q->whereIn('lote_id', $loteIds)->orWhereIn('user_id', $userIds));
            $b('lote_imagenes', fn ($q) => $q->whereIn('lote_id', $loteIds));
            $b('lote_visitas', fn ($q) => $q->whereIn('lote_id', $loteIds));
            $b('garantias', fn ($q) => $q->whereIn('remate_id', $remateIds)->orWhereIn('user_id', $userIds));
            $b('documentos', fn ($q) => $q->whereIn('remate_id', $remateIds));
            $b('suscripciones', fn ($q) => $q->whereIn('remate_id', $remateIds)->orWhereIn('user_id', $userIds)->orWhereIn('email', $emails));
            $b('notificaciones_log', fn ($q) => $q->whereIn('user_id', $userIds)
                ->orWhere(fn ($s) => $s->where('created_at', '>=', $prueba->created_at)->where('destinatario', $prueba->correoCon('admin')))
                ->orWhere(fn ($s) => $s->where('notificable_type', (new Remate)->getMorphClass())->whereIn('notificable_id', $remateIds)));
            $b('lotes', fn ($q) => $q->whereIn('id', $loteIds));
            $b('remates', fn ($q) => $q->whereIn('id', $remateIds));

            $b('codigos_ingreso', fn ($q) => $q->whereIn('user_id', $userIds));
            $b('dispositivos_confiables', fn ($q) => $q->whereIn('user_id', $userIds));
            $b('access_logs', fn ($q) => $q->whereIn('user_id', $userIds)->orWhere('user_agent', EjecutorPrueba::USER_AGENT));
            $b('sessions', fn ($q) => $q->whereIn('user_id', $userIds)->orWhere('user_agent', EjecutorPrueba::USER_AGENT));
            $b('password_reset_tokens', fn ($q) => $q->whereIn('email', $emails));
            $b('postor_documentos', fn ($q) => $q->whereIn('postor_id', $postorIds));
            $b('postores', fn ($q) => $q->whereIn('id', $postorIds));
            $b('users', fn ($q) => $q->whereIn('id', $userIds));
        });

        // 3. Contadores de límite de peticiones de estos postores (caché en base): las claves son conocidas.
        $borrado['cache'] = $this->limpiarCache($userIds, $emails, $ips);

        // 4. Archivos: JSON de tiempo real y presencia del remate.
        $archivos = 0;
        foreach ([...($prueba->ids['archivos_rutas'] ?? []),
            ...array_map(fn ($s) => rtrim((string) config('colliers.tiempo_real.carpeta'), '/\\') . DIRECTORY_SEPARATOR . $s . '.json', $slugs),
            ...array_map(fn ($id) => rtrim((string) config('colliers.presencia.carpeta'), '/\\') . DIRECTORY_SEPARATOR . $id . '.json', $remateIds),
        ] as $ruta) {
            if (is_file($ruta) && @unlink($ruta)) {
                $archivos++;
            }
        }

        // 5. La fila de control también se va (los conteos «antes» se tomaron sin ella).
        $conteosAntes = $prueba->conteos_antes ?? [];
        $informe = $prueba->informe;
        $id = $prueba->id;
        $bloqueados = count($prueba->correos_bloqueados ?? []);
        $prueba->delete();
        $borrado['pruebas_produccion'] = 1;

        // 6. Residuos (debe ser 0) y comparación de conteos.
        $residuos = DB::table('remates')->whereIn('id', $remateIds)->count() + DB::table('lotes')->whereIn('id', $loteIds)->count()
            + DB::table('users')->whereIn('id', $userIds)->count() + DB::table('postores')->whereIn('id', $postorIds)->count()
            + DB::table('pujas')->whereIn('lote_id', $loteIds)->count() + DB::table('garantias')->whereIn('user_id', $userIds)->count()
            + DB::table('sessions')->whereIn('user_id', $userIds)->count() + DB::table('access_logs')->whereIn('user_id', $userIds)->count()
            + DB::table('notificaciones_log')->whereIn('user_id', $userIds)->count();

        $despues = RespaldoBase::conteos();
        $diferencias = [];
        foreach (array_unique([...array_keys($conteosAntes), ...array_keys($despues)]) as $tabla) {
            $d = ($despues[$tabla] ?? 0) - ($conteosAntes[$tabla] ?? 0);
            if ($d !== 0) {
                $diferencias[$tabla] = $d;
            }
        }
        $total = array_sum(array_map('abs', $diferencias));

        $l = [];
        $l[] = '';
        $l[] = 'LIMPIEZA DE LA PRUEBA #' . $id . ' · ' . $ahora->setTimezone('America/Santiago')->format('d-m-Y H:i:s') . ' (hora de Santiago)';
        $l[] = str_repeat('=', 60);
        $l[] = 'Filas borradas por tabla:';
        foreach (array_filter($borrado) as $tabla => $n) {
            $l[] = sprintf('  %-24s %d', $tabla, $n);
        }
        $l[] = "Archivos borrados: {$archivos} (JSON de tiempo real y presencia)";
        $l[] = "Residuos de la prueba en la base: {$residuos}" . ($residuos === 0 ? ' (ninguno)' : ' ← REVISAR');
        $l[] = '';
        $l[] = 'Comparación de conteos con los de antes de la prueba (' . count($despues) . ' tablas):';
        if ($diferencias === []) {
            $l[] = '  Diferencia: 0 en todas las tablas. La base quedó con las mismas filas que antes de la prueba.';
        } else {
            $l[] = "  DIFERENCIA DISTINTA DE 0 en " . count($diferencias) . ' tabla(s):';
            foreach ($diferencias as $tabla => $d) {
                $l[] = sprintf('  %-24s %+d%s', $tabla, $d, $this->explicacion($tabla));
            }
            $l[] = '  Las tablas marcadas «actividad» cambian solas con el uso normal del sitio (sesiones, caché, cola, accesos';
            $l[] = '  de usuarios reales durante la prueba); los residuos de la prueba se cuentan arriba y deben ser 0.';
        }
        if ($bloqueados > 0) {
            $l[] = "Correos reales bloqueados durante la prueba: {$bloqueados} (detalle en el informe de la prueba).";
        }
        $l[] = 'Quedan a propósito, fuera de la base: el respaldo previo (storage/app/private/respaldos) y el informe';
        $l[] = '(storage/app/private/pruebas). Los id autoincrementales no se reutilizan: quedan saltos en la numeración.';
        $texto = implode("\n", $l) . "\n";

        try {
            if ($informe && is_file($informe)) {
                File::append($informe, $texto);
            }
            File::ensureDirectoryExists(storage_path('app/private/pruebas'), 0750);
            File::put(storage_path('app/private/pruebas/limpieza-' . $id . '-' . $ahora->format('Ymd-His') . '.txt'), $texto);
        } catch (Throwable $e) {
            report($e);
        }

        return ['texto' => $texto, 'diferencia_total' => $total, 'residuos' => $residuos];
    }

    /** Claves de los limitadores de pujas e ingreso de estos postores (ThrottleRequests las guarda como md5). */
    private function limpiarCache(array $userIds, array $emails, array $ips): int
    {
        if (config('cache.default') !== 'database') {
            return 0;
        }
        $claves = [];
        foreach ($userIds as $id) {
            $claves[] = md5('pujas' . 'puja:' . $id);
        }
        foreach ($ips as $ip) {
            $claves[] = md5('login' . 'ip:' . $ip);
            foreach ($emails as $email) {
                $claves[] = md5('login' . \Illuminate\Support\Str::transliterate(mb_strtolower($email) . '|' . $ip));
                $claves[] = \Illuminate\Support\Str::transliterate(mb_strtolower($email) . '|' . $ip);
            }
        }
        $prefijo = (string) config('cache.prefix');
        $todas = [];
        foreach ($claves as $c) {
            $todas[] = $prefijo . $c;
            $todas[] = $prefijo . $c . ':timer';
        }
        $tabla = (string) config('cache.stores.database.table', 'cache');

        return array_sum(array_map(fn ($trozo) => DB::table($tabla)->whereIn('key', $trozo)->delete(), array_chunk($todas, 500)));
    }

    private function explicacion(string $tabla): string
    {
        $actividad = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'access_logs', 'notificaciones_log', 'codigos_ingreso', 'dispositivos_confiables', 'puja_intentos', 'suscripciones', 'password_reset_tokens', 'uf_fallos'];

        return in_array($tabla, $actividad, true) ? '  (actividad: cambia con el uso normal del sitio)' : '  ← REVISAR';
    }
}
