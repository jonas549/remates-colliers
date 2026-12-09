<?php

namespace App\Pruebas;

use App\Correo\Avisos;
use App\Models\Adjudicacion;
use App\Models\CodigoIngreso;
use App\Models\Configuracion;
use App\Models\Garantia;
use App\Models\Lote;
use App\Models\NotificacionLog;
use App\Models\Postor;
use App\Models\PruebaProduccion;
use App\Models\Puja;
use App\Models\PujaIntento;
use App\Models\Remate;
use App\Models\User;
use App\Subastas\Difusion\Emisor;
use App\Subastas\EstadoRemate;
use App\Support\Rut;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prueba de punta a punta en producción (09/12): remate de prueba oculto, N postores de prueba, carga real por HTTP con
 * Http::pool (curl_multi, sin procesos externos), cierre por el flujo normal (programador y cola) y verificación.
 *
 * Todo lo creado queda registrado en `pruebas_produccion` dentro de la misma transacción que lo crea: si el comando se
 * corta, `colliers:prueba-produccion:limpiar` sigue sabiendo exactamente qué borrar.
 */
class EjecutorPrueba
{
    public const USER_AGENT = 'ColliersPruebaProduccion/1.0 (+colliers:prueba-produccion)';

    /** Tipos de petición medidos, en el orden del informe, con los códigos HTTP que se esperan de cada uno. */
    private const ESPERADOS = [
        'ingreso_formulario' => [200],
        'ingreso_envio' => [302],
        'segundo_factor' => [200, 302],
        'sala' => [200],
        'tiempo_real_json' => [200],
        'puja' => [201, 422],
        'puja_fuera_de_plazo' => [422],
        'json_final' => [200],
    ];

    /** @var array<string, array{latencias: list<float>, estados: array<string, int>, errores: int}> */
    private array $metricas = [];

    /** @var array<string, int> Rechazos de puja por motivo (respuestas 422). */
    private array $rechazos = [];

    /** @var array<string, int> */
    private array $rechazosTardios = [];

    private int $pujasAceptadas = 0;

    private int $tardiasAceptadas = 0;

    private int $rondas = 0;

    /** @var list<string> */
    private array $incidencias = [];

    /** @var callable(string): void */
    private $avisar;

    public function __construct(
        private readonly RespaldoBase $respaldo,
        private readonly Emisor $emisor,
        private readonly Reloj $reloj,
    ) {}

    /**
     * @param  array{usuarios: int, minutos: int, correo: string, url: string, intervalo: float, espera: int}  $o
     * @param  callable(string): void  $avisar
     */
    public function ejecutar(array $o, callable $avisar): PruebaProduccion
    {
        $this->avisar = $avisar;
        $this->validar($o);

        // 1. Respaldo y conteos ANTES de crear nada.
        $avisar('Contando filas de todas las tablas…');
        $conteos = RespaldoBase::conteos();
        $avisar('Respaldando la base (PHP/PDO)…');
        $respaldo = $this->respaldo->exportar(storage_path('app/private/respaldos'));
        $avisar(sprintf('Respaldo: %s (%s, %d tablas, %d filas).', $respaldo['ruta'], $this->tamano($respaldo['bytes']), $respaldo['tablas'], $respaldo['filas']));

        $inicio = $this->reloj->ahora();
        $prueba = PruebaProduccion::create([
            'estado' => PruebaProduccion::ESTADO_PREPARANDO,
            'correo' => mb_strtolower($o['correo']),
            'parametros' => $o + ['inicio' => $inicio->format('Y-m-d H:i:s')],
            'ids' => [],
            'conteos_antes' => $conteos,
            'respaldo' => $respaldo['ruta'],
            'correos_bloqueados' => [],
            // Duración + espera del cierre y los correos + holgura: pasado esto el bloqueo de correos se apaga solo.
            'activa_hasta' => $inicio->addMinutes($o['minutos'])->addSeconds(2 * $o['espera'])->addMinutes(10),
        ]);
        $this->guardarControl($prueba);

        try {
            // 2. Remate, lote, postores y garantías (todo registrado en la fila de control, en la misma transacción).
            [$remate, $lote, $clientes] = $this->crear($prueba, $o, $inicio);
            $this->guardarControl($prueba);
            $avisar("Remate de prueba {$remate->folio} creado (oculto). Enlace directo: " . $this->url($o, "/remates/{$remate->slug}"));
            $avisar('Lote abre ' . $this->hora($lote->abre_en) . ' y cierra ' . $this->hora($lote->cierra_en) . ' (hora de Santiago).');
            $prueba->forceFill(['estado' => PruebaProduccion::ESTADO_EN_CURSO])->save();

            // 3. Carga por HTTP.
            $this->ingresar($clientes, $remate, $o);
            $this->pujar($clientes, $remate, $lote, $o);

            // 4. Cierre por el flujo normal: el programador (colliers:liquidar cada minuto) y la cola de correos.
            $this->esperarCierre($remate, $lote, $o);
            $this->esperarCorreos($prueba, $remate, $lote, $o);

            // 5. Verificación e informe.
            $json = $this->jsonFinal($clientes, $remate, $o);
            $verificaciones = $this->verificar($prueba, $remate->fresh(), $lote->fresh(), $json);
            $prueba->forceFill(['estado' => PruebaProduccion::ESTADO_TERMINADA, 'terminada_en' => $this->reloj->ahora(), 'activa_hasta' => $this->reloj->ahora()])->save();
        } catch (Throwable $e) {
            $this->incidencias[] = 'La prueba se detuvo por un error: ' . $e->getMessage();
            $prueba->forceFill(['estado' => PruebaProduccion::ESTADO_FALLIDA, 'terminada_en' => $this->reloj->ahora()])->save();
            $verificaciones = [['La prueba terminó completa', false, $e->getMessage()]];
            report($e);
        }

        $prueba->refresh();
        $texto = $this->informe($prueba, $respaldo, $verificaciones);
        $ruta = storage_path('app/private/pruebas/informe-' . $prueba->id . '-' . $inicio->format('Ymd-His') . '.txt');
        File::ensureDirectoryExists(dirname($ruta), 0750);
        File::put($ruta, $texto);
        $prueba->forceFill(['informe' => $ruta])->save();
        $this->guardarControl($prueba);

        return $prueba;
    }

    // ───────────────────────────── Preparación ─────────────────────────────

    private function validar(array $o): void
    {
        if ($o['usuarios'] < 2 || $o['usuarios'] > 50) {
            throw new DomainException('--usuarios va de 2 a 50.');
        }
        if ($o['minutos'] < 1 || $o['minutos'] > 60) {
            throw new DomainException('--minutos va de 1 a 60.');
        }
        if (! filter_var($o['correo'], FILTER_VALIDATE_EMAIL) || str_contains(explode('@', $o['correo'])[0], '+')) {
            throw new DomainException('--correo debe ser un buzón válido sin «+» (los postores usan buzón+1@, buzón+2@…).');
        }
        if ($o['intervalo'] < 1) {
            throw new DomainException('--intervalo es de 1 segundo o más.');
        }
        if (! preg_match('#^https?://#', $o['url'])) {
            throw new DomainException('--url debe empezar con http:// o https://.');
        }
        $pendiente = PruebaProduccion::latest('id')->first();
        if ($pendiente !== null) {
            throw new DomainException("Hay una prueba anterior sin limpiar (#{$pendiente->id}, {$pendiente->estado}). "
                . 'Corre primero: php artisan colliers:prueba-produccion:limpiar');
        }
        $prueba = new PruebaProduccion(['correo' => mb_strtolower($o['correo'])]);
        $correos = array_map(fn (int $i) => $prueba->correoCon((string) $i), range(1, $o['usuarios']));
        if (User::whereIn('email', $correos)->exists()) {
            throw new DomainException('Ya existen cuentas con los correos de prueba (' . $correos[0] . '…). No se toca nada.');
        }
    }

    /** @return array{0: Remate, 1: Lote, 2: list<ClienteWeb>} */
    private function crear(PruebaProduccion $prueba, array $o, CarbonImmutable $inicio): array
    {
        $sufijo = $inicio->setTimezone('America/Santiago')->format('ymd-Hi') . '-' . Str::lower(Str::random(3));
        $clave = Str::password(20, symbols: false);
        $apertura = $inicio->startOfSecond();

        return DB::transaction(function () use ($prueba, $o, $sufijo, $clave, $apertura) {
            $remate = Remate::create([
                // remates.folio es VARCHAR(20): «PP-» + 15 = 18.
                'folio' => 'PP-' . strtoupper($sufijo),
                // Enlace directo difícil de adivinar: el remate no se lista en ninguna parte.
                'slug' => 'prueba-tecnica-' . Str::lower(Str::random(12)),
                'titulo' => 'PRUEBA TÉCNICA · no es un remate real',
                'descripcion' => 'Remate creado por colliers:prueba-produccion para probar la plataforma. No es una oferta real.',
                'estado' => Remate::ESTADO_PUBLICADO,
                'inicio_en' => $apertura,
                'cierre_garantias_en' => $apertura->subMinute(),
                'duracion_lote_segundos' => $o['minutos'] * 60,
                'pausa_entre_lotes_segundos' => 0,
                'publicado_en' => $apertura,
            ]);
            // es_demostracion: fuera del listado, el buscador, la portada, los reportes y los recordatorios.
            $remate->forceFill(['es_demostracion' => true])->save();
            $prueba->forceFill(['remate_id' => $remate->id]);
            $prueba->registrar('remates', $remate->id);

            $lote = Lote::create([
                'remate_id' => $remate->id,
                'orden' => 1,
                'titulo' => 'Lote de prueba técnica',
                'direccion' => 'Dirección ficticia de prueba 123',
                'comuna' => 'Las Condes',
                'region' => 'Región Metropolitana',
                'tipo_propiedad' => 'Departamento',
                'superficie_util' => 80,
                'dormitorios' => 2,
                'banos' => 2,
                'estacionamientos' => 1,
                'bodega' => true,
                'ocupacion' => 'Desocupada',
                'precio_base' => 100_000_000,
            ]);
            $remate->programarLotes();
            $prueba->registrar('lotes', $lote->id);

            $clientes = [];
            for ($i = 1; $i <= $o['usuarios']; $i++) {
                $user = User::create([
                    'name' => "Postor de prueba {$i}", 'email' => $prueba->correoCon((string) $i), 'password' => $clave,
                    'rol' => User::ROL_POSTOR, 'estado' => User::ESTADO_ACTIVO,
                ]);
                $user->forceFill(['email_verified_at' => $apertura, 'es_prueba' => true])->save();
                $prueba->registrar('users', $user->id);

                $postor = Postor::create(['user_id' => $user->id, 'nombres' => 'Postor de prueba', 'apellidos' => (string) $i, 'rut' => $this->rutLibre()]);
                $postor->forceFill(['estado' => Postor::ESTADO_APROBADO, 'revisado_en' => $apertura])->save();
                $prueba->registrar('postores', $postor->id);

                $garantia = Garantia::paraRemate($remate, $user);
                $garantia->forceFill(['estado' => Garantia::ESTADO_APROBADA, 'revisado_en' => $apertura])->save();
                $prueba->registrar('garantias', $garantia->id);

                $clientes[] = new ClienteWeb($i, $user->id, $user->email, $clave);
            }

            // El JSON público del remate (el mismo que consulta el navegador cada ~1 s).
            $this->emisor->publicarEstado($remate);
            $ids = $prueba->ids;
            $ids['archivos_rutas'] = [rtrim((string) config('colliers.tiempo_real.carpeta'), '/\\') . DIRECTORY_SEPARATOR . $remate->slug . '.json'];
            $prueba->forceFill(['ids' => $ids])->save();

            return [$remate, $lote->fresh(), $clientes];
        });
    }

    /** RUT válido que no existe (rango alto, como los de «Crear subasta de prueba»). */
    private function rutLibre(): string
    {
        do {
            $cuerpo = (string) random_int(90_000_000, 99_999_999);
            $rut = $cuerpo . Rut::digitoVerificador($cuerpo);
        } while (Postor::porRut($rut)->exists());

        return $rut;
    }

    // ───────────────────────────── Carga HTTP ─────────────────────────────

    /** @param list<ClienteWeb> $clientes */
    private function ingresar(array $clientes, Remate $remate, array $o): void
    {
        ($this->avisar)("Ingreso de {$o['usuarios']} postores por el formulario real (con CSRF)…");
        $login = route('login', [], false);

        $this->pool('ingreso_formulario', $clientes, fn (PendingRequest $h, ClienteWeb $c) => $h->get($this->url($o, $login)),
            fn (ClienteWeb $c, Response $r) => $c->leerCsrf($r->body()));

        $respuestas = $this->pool('ingreso_envio', array_values(array_filter($clientes, fn (ClienteWeb $c) => $c->csrf !== null)),
            fn (PendingRequest $h, ClienteWeb $c) => $h->asForm()->post($this->url($o, $login), ['_token' => $c->csrf, 'usuario' => $c->email, 'password' => $c->clave]));

        $codigo = route('admin.ingresar.codigo', [], false);
        foreach ($clientes as $c) {
            $r = $respuestas[$c->numero] ?? null;
            $destino = $r instanceof Response ? (string) $r->header('Location') : '';
            if ($destino !== '' && str_contains($destino, $codigo)) {
                $this->segundoFactor($c, $destino, $o);
            } elseif ($r instanceof Response && $r->status() === 302 && ! str_ends_with(rtrim(parse_url($destino, PHP_URL_PATH) ?: '', '/'), $login)) {
                $c->conectado = true;
            } else {
                $this->incidencias[] = "El postor de prueba {$c->numero} no pudo ingresar (" . ($r instanceof Response ? "HTTP {$r->status()} → {$destino}" : 'sin respuesta') . ').';
            }
        }

        $conectados = array_values(array_filter($clientes, fn (ClienteWeb $c) => $c->conectado));
        ($this->avisar)(count($conectados) . " de {$o['usuarios']} postores ingresaron. Abriendo la sala…");
        $sala = route('sala.show', ['remate' => $remate->slug], false);
        $this->pool('sala', $conectados, fn (PendingRequest $h, ClienteWeb $c) => $h->get($this->url($o, $sala)),
            fn (ClienteWeb $c, Response $r) => $r->status() === 200 ? $c->leerCsrf($r->body()) : $c->conectado = false);
        foreach ($conectados as $c) {
            if (! $c->conectado) {
                $this->incidencias[] = "El postor de prueba {$c->numero} no pudo abrir la sala.";
            }
        }
    }

    /**
     * Segundo factor (hoy solo lo pide Administración; queda por si se extiende a postores). El código real solo existe
     * como hash: para ESTE usuario de prueba se reemplaza el hash por el de un código conocido y se envía ese.
     */
    private function segundoFactor(ClienteWeb $c, string $destino, array $o): void
    {
        $user = User::find($c->userId);
        $registro = $user?->es_prueba ? CodigoIngreso::where('user_id', $user->id)->latest('id')->first() : null;
        if ($registro === null) {
            $this->incidencias[] = "El postor de prueba {$c->numero} quedó en el segundo factor sin código en la base.";

            return;
        }
        $codigo = (string) random_int(100000, 999999);
        $registro->forceFill(['codigo_hash' => Hash::make($codigo)])->save();
        $url = str_starts_with($destino, 'http') ? $destino : $this->url($o, $destino);
        $this->pool('segundo_factor', [$c], fn (PendingRequest $h) => $h->get($url), fn (ClienteWeb $c, Response $r) => $c->leerCsrf($r->body()));
        $r = $this->pool('segundo_factor', [$c], fn (PendingRequest $h) => $h->asForm()->post($url, ['_token' => $c->csrf, 'codigo' => $codigo]))[$c->numero] ?? null;
        $c->conectado = $r instanceof Response && $r->status() === 302 && ! str_contains((string) $r->header('Location'), route('admin.ingresar.codigo', [], false));
    }

    /** @param list<ClienteWeb> $clientes */
    private function pujar(array $clientes, Remate $remate, Lote $lote, array $o): void
    {
        $activos = array_values(array_filter($clientes, fn (ClienteWeb $c) => $c->conectado));
        if (count($activos) < 2) {
            throw new DomainException('Menos de 2 postores de prueba pudieron entrar a la sala: no hay prueba de carga posible.');
        }
        $json = "/tiempo-real/{$remate->slug}.json";
        $pujas = route('pujas.store', ['remate' => $remate->slug, 'lote' => $lote->id], false);
        $incremento = $remate->incrementoMinimo();
        $limite = $lote->cierra_en->subMilliseconds(1500);
        ($this->avisar)(count($activos) . ' postores pujando cada ' . $o['intervalo'] . ' s hasta ' . $this->hora($lote->cierra_en) . '…');
        $ultimoAviso = $this->reloj->ahora();

        while ($this->reloj->ahora()->lessThan($limite)) {
            $comienzo = microtime(true);
            // Cada postor consulta el estado en tiempo real (como el navegador) y puja sobre la puja mínima que ve.
            $minima = null;
            $this->pool('tiempo_real_json', $activos, fn (PendingRequest $h) => $h->get($this->url($o, $json . '?_=' . $this->reloj->ahora()->format('Uv'))),
                function (ClienteWeb $c, Response $r) use (&$minima) {
                    $valor = $r->json('lotes.0.puja_minima');
                    if (is_int($valor)) {
                        $minima = max($minima ?? 0, $valor);
                    }
                });
            $minima ??= (int) $lote->fresh()->precio_base;
            if ($this->reloj->ahora()->greaterThanOrEqualTo($limite)) {
                break;
            }

            // Montos repetidos a propósito (de a tres): dos pujas del mismo monto en el mismo instante → solo una gana.
            $this->pool('puja', $activos,
                fn (PendingRequest $h, ClienteWeb $c) => $h->acceptJson()->withHeaders(['X-CSRF-TOKEN' => (string) $c->csrf, 'X-Requested-With' => 'XMLHttpRequest'])
                    ->post($this->url($o, $pujas), ['monto' => $minima + $incremento * (($c->numero + $this->rondas) % 3)]),
                function (ClienteWeb $c, Response $r) {
                    if ($r->status() === 201) {
                        $this->pujasAceptadas++;
                        $c->alias = $r->json('mi_alias') ?? $c->alias;
                    } elseif ($r->status() === 422) {
                        $motivo = (string) ($r->json('motivo') ?? 'sin_motivo');
                        $this->rechazos[$motivo] = ($this->rechazos[$motivo] ?? 0) + 1;
                    }
                });
            $this->rondas++;

            if ($this->reloj->ahora()->diffInSeconds($ultimoAviso, true) >= 30) {
                $ultimoAviso = $this->reloj->ahora();
                ($this->avisar)("  ronda {$this->rondas}: {$this->pujasAceptadas} pujas aceptadas, precio $" . number_format((int) $lote->fresh()->precio_actual, 0, ',', '.'));
            }
            $resto = $o['intervalo'] - (microtime(true) - $comienzo);
            $this->reloj->dormir(min($resto, max(0, $limite->diffInMilliseconds($this->reloj->ahora(), true) / 1000)));
        }

        // Pujas DESPUÉS del cierre (T + 0,4 s): todas deben rechazarse por hora de recepción.
        $this->reloj->dormir(max(0, $this->reloj->ahora()->diffInMilliseconds($lote->cierra_en->addMilliseconds(400), false) / 1000));
        $precio = (int) $lote->fresh()->precio_actual;
        $this->pool('puja_fuera_de_plazo', $activos,
            fn (PendingRequest $h, ClienteWeb $c) => $h->acceptJson()->withHeaders(['X-CSRF-TOKEN' => (string) $c->csrf, 'X-Requested-With' => 'XMLHttpRequest'])
                ->post($this->url($o, $pujas), ['monto' => $precio + $incremento * (1 + $c->numero)]),
            function (ClienteWeb $c, Response $r) {
                if ($r->status() === 201) {
                    $this->tardiasAceptadas++;
                } elseif ($r->status() === 422) {
                    $motivo = (string) ($r->json('motivo') ?? 'sin_motivo');
                    $this->rechazosTardios[$motivo] = ($this->rechazosTardios[$motivo] ?? 0) + 1;
                }
            });
        ($this->avisar)("Cierre: {$this->pujasAceptadas} pujas aceptadas en {$this->rondas} rondas.");
    }

    /** @param list<ClienteWeb> $clientes */
    private function jsonFinal(array $clientes, Remate $remate, array $o): ?array
    {
        $datos = null;
        $this->pool('json_final', array_slice($clientes, 0, 1),
            fn (PendingRequest $h) => $h->get($this->url($o, "/tiempo-real/{$remate->slug}.json?_=" . $this->reloj->ahora()->format('Uv'))),
            function (ClienteWeb $c, Response $r) use (&$datos) {
                $datos = $r->json();
            });

        return is_array($datos) ? $datos : null;
    }

    /**
     * Un grupo de peticiones simultáneas (Http::pool = curl_multi, sin procesos externos). Mide cada respuesta.
     *
     * @param  list<ClienteWeb>  $clientes
     * @param  callable(PendingRequest, ClienteWeb): mixed  $armar
     * @param  (callable(ClienteWeb, Response): mixed)|null  $despues
     * @return array<int, Response|Throwable>
     */
    private function pool(string $tipo, array $clientes, callable $armar, ?callable $despues = null): array
    {
        if ($clientes === []) {
            return [];
        }
        $comienzo = microtime(true);
        $resultados = Http::pool(function (Pool $pool) use ($clientes, $armar) {
            foreach ($clientes as $c) {
                $armar($pool->as((string) $c->numero)
                    ->withOptions(['allow_redirects' => false, 'http_errors' => false])
                    ->connectTimeout(10)->timeout(30)
                    ->withHeaders($c->cabeceras()), $c);
            }
        });
        $lote = (microtime(true) - $comienzo) * 1000;

        $porNumero = [];
        foreach ($clientes as $c) {
            $r = $resultados[(string) $c->numero] ?? null;
            $porNumero[$c->numero] = $r;
            $m = &$this->metricas[$tipo];
            $m ??= ['latencias' => [], 'estados' => [], 'errores' => 0];
            if (! $r instanceof Response) {
                $m['errores']++;
                $m['estados']['sin respuesta'] = ($m['estados']['sin respuesta'] ?? 0) + 1;
                unset($m);

                continue;
            }
            $total = $r->handlerStats()['total_time'] ?? null;
            $m['latencias'][] = is_numeric($total) && $total > 0 ? (float) $total * 1000 : $lote;
            $m['estados'][(string) $r->status()] = ($m['estados'][(string) $r->status()] ?? 0) + 1;
            if (! in_array($r->status(), self::ESPERADOS[$tipo], true)) {
                $m['errores']++;
            }
            unset($m);
            $c->absorber($r);
            if ($despues !== null) {
                $despues($c, $r);
            }
        }

        return $porNumero;
    }

    // ───────────────────────────── Cierre y correos ─────────────────────────────

    private function esperarCierre(Remate $remate, Lote $lote, array $o): void
    {
        ($this->avisar)('Esperando que el programador (cron de cada minuto) liquide el lote…');
        $hasta = $this->reloj->ahora()->addSeconds($o['espera']);
        while ($this->reloj->ahora()->lessThan($hasta)) {
            $actual = $lote->fresh();
            if (in_array($actual->estado, Lote::ESTADOS_TERMINALES, true) && $remate->fresh()->estado === Remate::ESTADO_FINALIZADO) {
                ($this->avisar)("Lote {$actual->estado}; remate finalizado.");

                return;
            }
            $this->reloj->dormir(5);
        }
        $this->incidencias[] = "El lote no quedó liquidado dentro de {$o['espera']} s después del cierre: revisar el cron (colliers:diagnostico).";
    }

    private function esperarCorreos(PruebaProduccion $prueba, Remate $remate, Lote $lote, array $o): void
    {
        ($this->avisar)('Esperando que la cola (cron) envíe los correos del cierre…');
        $hasta = $this->reloj->ahora()->addSeconds($o['espera']);
        while ($this->reloj->ahora()->lessThan($hasta)) {
            if ($this->faltantes($prueba, $lote->fresh()) === []) {
                return;
            }
            $this->reloj->dormir(10);
        }
        $this->incidencias[] = "Correos del cierre sin registrar después de {$o['espera']} s: " . implode('; ', $this->faltantes($prueba, $lote->fresh())) . '.';
    }

    /** @return array<string, array{tipo: string, destinatario: string}> Correos que el cierre debe generar (por plantilla activa). */
    private function esperados(PruebaProduccion $prueba, Lote $lote): array
    {
        $esperados = [];
        $adjudicacion = Adjudicacion::where('lote_id', $lote->id)->first();
        if ($lote->estado === Lote::ESTADO_ADJUDICADO && $adjudicacion) {
            if (Avisos::activo('adjudicacion')) {
                $email = (string) User::whereKey($adjudicacion->user_id)->value('email');
                $esperados["AdjudicacionAviso {$email}"] = ['tipo' => 'AdjudicacionAviso', 'destinatario' => $email];
            }
            if (Avisos::activo('no_adjudicado')) {
                $perdedores = Puja::where('lote_id', $lote->id)->where('user_id', '!=', $adjudicacion->user_id)->distinct()->pluck('user_id');
                foreach (User::whereIn('id', $perdedores)->pluck('email') as $email) {
                    $esperados["NoAdjudicadoAviso {$email}"] = ['tipo' => 'NoAdjudicadoAviso', 'destinatario' => $email];
                }
            }
        }
        if (Avisos::activo('resumen_remate')) {
            $admin = $prueba->correoCon('admin');
            $esperados["ResumenRemateAviso {$admin}"] = ['tipo' => 'ResumenRemateAviso', 'destinatario' => $admin];
        }

        return $esperados;
    }

    /** @return list<string> */
    private function faltantes(PruebaProduccion $prueba, Lote $lote): array
    {
        $registrados = $this->correosDeLaPrueba($prueba)->filter(fn (NotificacionLog $n) => $n->estado !== 'pendiente')
            ->map(fn (NotificacionLog $n) => "{$n->tipo} " . mb_strtolower($n->destinatario))->all();

        return array_values(array_diff(array_keys($this->esperados($prueba, $lote)), $registrados));
    }

    private function correosDeLaPrueba(PruebaProduccion $prueba): \Illuminate\Support\Collection
    {
        return NotificacionLog::where('created_at', '>=', $prueba->created_at)
            ->where(fn ($q) => $q->whereIn('user_id', $prueba->idsDe('users'))->orWhere('destinatario', $prueba->correoCon('admin')))
            ->orderBy('id')->get();
    }

    // ───────────────────────────── Verificación ─────────────────────────────

    /** @return list<array{0: string, 1: bool, 2: string}> */
    private function verificar(PruebaProduccion $prueba, Remate $remate, Lote $lote, ?array $json): array
    {
        $v = [];
        $pujas = Puja::where('lote_id', $lote->id)->orderBy('id')->get();
        $mejor = $pujas->sortByDesc('monto')->first();
        $incremento = $remate->incrementoMinimo();

        $v[] = ['Precio final = puja válida más alta', $mejor !== null && (int) $lote->precio_actual === (int) $mejor->monto,
            'precio ' . $this->clp($lote->precio_actual) . ' · mejor puja ' . $this->clp($mejor?->monto)];
        $v[] = ['Ganador del lote = autor de la puja más alta', $mejor !== null && $lote->ganador_id === $mejor->user_id, ''];
        $v[] = ['Pujas en la base = pujas aceptadas por HTTP', $pujas->count() === $this->pujasAceptadas && (int) $lote->total_pujas === $pujas->count(),
            "base {$pujas->count()} · HTTP 201 {$this->pujasAceptadas} · contador del lote {$lote->total_pujas}"];

        $creciente = true;
        $anterior = null;
        foreach ($pujas as $p) {
            if ($anterior !== null && ((int) $p->monto < (int) $anterior->monto + $incremento || $p->recibida_en->lessThan($anterior->recibida_en))) {
                $creciente = false;
            }
            $anterior = $p;
        }
        $v[] = ['Pujas sin duplicados y cada una ≥ anterior + incremento', $creciente && $pujas->pluck('monto')->unique()->count() === $pujas->count(), 'incremento ' . $this->clp($incremento)];
        $fuera = $pujas->filter(fn (Puja $p) => $p->recibida_en->greaterThanOrEqualTo($lote->cierra_en) || $p->recibida_en->lessThan($lote->abre_en))->count();
        $v[] = ['Ninguna puja fuera de plazo', $fuera === 0, "{$fuera} fuera del horario del lote"];
        // Las rondas terminan 1,5 s antes del cierre: un «lote cerrado» ahí es una puja válida perdida (sin OPcache,
        // docs/RENDIMIENTO-SIN-OPCACHE.md §9).
        $perdidas = $this->rechazos['lote_cerrado'] ?? 0;
        $v[] = ['Ninguna puja enviada antes del cierre se rechazó como «lote cerrado»', $perdidas === 0, "{$perdidas} rechazadas así"];
        $tardias = array_sum($this->rechazosTardios);
        $v[] = ['Pujas enviadas después del cierre: todas rechazadas', $this->tardiasAceptadas === 0 && ($this->rechazosTardios['lote_cerrado'] ?? 0) === $tardias && $tardias > 0,
            "{$tardias} rechazadas (" . $this->motivos($this->rechazosTardios) . "), {$this->tardiasAceptadas} aceptadas"];

        $intentos = PujaIntento::where('lote_id', $lote->id)->count();
        $rechazadas = array_sum($this->rechazos) + $tardias;
        $v[] = ['Intentos rechazados registrados (puja_intentos) = respuestas 422', $intentos === $rechazadas, "tabla {$intentos} · HTTP 422 {$rechazadas}"];

        $adjudicacion = Adjudicacion::where('lote_id', $lote->id)->first();
        $v[] = ['Lote adjudicado al ganador por el monto final', $lote->estado === Lote::ESTADO_ADJUDICADO && $adjudicacion !== null
            && $adjudicacion->user_id === $mejor?->user_id && (int) $adjudicacion->monto === (int) $mejor?->monto,
            "estado del lote: {$lote->estado}" . ($adjudicacion ? ' · adjudicado en ' . $this->clp($adjudicacion->monto) : '')];
        $v[] = ['Remate cerrado (finalizado)', $remate->estado === Remate::ESTADO_FINALIZADO, "estado: {$remate->estado}"];
        if ($adjudicacion) {
            $demora = $lote->cierra_en->diffInSeconds($adjudicacion->created_at, true);
            $v[] = ['Adjudicación materializada después del cierre + margen', $adjudicacion->created_at->greaterThanOrEqualTo($lote->cierra_en),
                sprintf('%d s después del cierre (margen configurado %d s; el cron corre cada minuto)', $demora, (int) Configuracion::valor('margen_liquidacion_segundos'))];
        }

        $alias = EstadoRemate::alias($remate);
        $jl = $json['lotes'][0] ?? null;
        $v[] = ['JSON de tiempo real coherente con la base', is_array($jl) && ($jl['estado'] ?? null) === $lote->estado
            && (int) ($jl['precio_actual'] ?? -1) === (int) $lote->precio_actual && (int) ($jl['total_pujas'] ?? -1) === (int) $lote->total_pujas
            && ($jl['ganador'] ?? null) === ($lote->ganador_id ? ($alias[$lote->ganador_id] ?? null) : null) && ($json['estado'] ?? null) === $remate->estado,
            is_array($jl) ? "JSON: {$jl['estado']} · " . $this->clp($jl['precio_actual'] ?? null) . " · {$jl['total_pujas']} pujas" : 'sin JSON'];

        $correos = $this->correosDeLaPrueba($prueba);
        $faltan = $this->faltantes($prueba, $lote);
        $v[] = ['Correos del cierre generados (ganador, no ganadores, administración)', $faltan === [],
            count($this->esperados($prueba, $lote)) . ' esperados' . ($faltan ? ' · faltan: ' . implode(', ', $faltan) : '')];
        $ajenos = $correos->reject(fn (NotificacionLog $n) => $prueba->permite($n->destinatario))->count();
        $v[] = ['Correos de la prueba solo al buzón de prueba', $ajenos === 0, "{$correos->count()} registrados, {$ajenos} a otras direcciones"];
        $noAceptados = $correos->whereNotIn('estado', ['aceptada', 'registrada'])->count();
        $v[] = ['Correos aceptados por el servidor de salida', $noAceptados === 0, "{$noAceptados} con otro estado"];
        $v[] = ['Peticiones HTTP sin errores', array_sum(array_column($this->metricas, 'errores')) === 0,
            array_sum(array_column($this->metricas, 'errores')) . ' errores'];

        return $v;
    }

    // ───────────────────────────── Informe ─────────────────────────────

    /** @param list<array{0: string, 1: bool, 2: string}> $verificaciones */
    private function informe(PruebaProduccion $prueba, array $respaldo, array $verificaciones): string
    {
        $p = $prueba->parametros;
        $remate = $prueba->remate_id ? Remate::find($prueba->remate_id) : null;
        $lote = $remate?->lotes()->first();
        $ok = collect($verificaciones)->every(fn ($v) => $v[1]) && $prueba->estado === PruebaProduccion::ESTADO_TERMINADA;
        $l = [];
        $l[] = 'INFORME DE PRUEBA EN PRODUCCIÓN · REMATES COLLIERS';
        $l[] = str_repeat('=', 60);
        $l[] = 'Resultado general: ' . ($ok ? 'APROBADA' : 'CON OBSERVACIONES');
        $l[] = 'Prueba #' . $prueba->id . ' · ' . $this->hora($prueba->created_at, 'd-m-Y H:i:s') . ' a ' . $this->hora($prueba->terminada_en, 'H:i:s') . ' (hora de Santiago)';
        $l[] = 'Sitio: ' . $p['url'] . ' · entorno ' . app()->environment();
        $l[] = '';
        $l[] = 'PARÁMETROS';
        $l[] = "- Postores de prueba concurrentes: {$p['usuarios']}";
        $l[] = "- Duración del lote: {$p['minutos']} min · intervalo entre rondas: {$p['intervalo']} s";
        $l[] = "- Buzón de prueba: {$prueba->correo} (postores {$prueba->correoCon('1')} …, administración {$prueba->correoCon('admin')})";
        if ($remate && $lote) {
            $l[] = "- Remate {$remate->folio}, 1 lote, precio base " . $this->clp($lote->precio_base) . ', incremento ' . $this->clp($remate->incrementoMinimo());
            $l[] = '- Lote abierto de ' . $this->hora($lote->abre_en, 'H:i:s') . ' a ' . $this->hora($lote->cierra_en, 'H:i:s');
            $l[] = '- Remate oculto: marcado de prueba, fuera del listado, buscador, portada, reportes y recordatorios; solo enlace directo.';
        }
        $l[] = '- Respaldo previo de la base: ' . basename($respaldo['ruta']) . ' (' . $this->tamano($respaldo['bytes']) . ", {$respaldo['tablas']} tablas, {$respaldo['filas']} filas)";
        $l[] = '';
        $l[] = 'CARGA HTTP (Http::pool, peticiones simultáneas)';
        $l[] = sprintf('%-22s %7s %7s %9s %9s %9s  %s', 'Tipo', 'Total', 'Errores', 'Prom. ms', 'p95 ms', 'Máx. ms', 'Códigos HTTP');
        foreach (array_keys(self::ESPERADOS) as $tipo) {
            if (! isset($this->metricas[$tipo])) {
                continue;
            }
            $m = $this->metricas[$tipo];
            $lat = $m['latencias'];
            sort($lat);
            $total = array_sum($m['estados']);
            $l[] = sprintf('%-22s %7d %7d %9s %9s %9s  %s', $tipo, $total, $m['errores'],
                $lat ? number_format(array_sum($lat) / count($lat), 0, ',', '.') : '-',
                $lat ? number_format($lat[max(0, (int) ceil(0.95 * count($lat)) - 1)], 0, ',', '.') : '-',
                $lat ? number_format(end($lat), 0, ',', '.') : '-',
                collect($m['estados'])->map(fn ($n, $c) => "{$c}×{$n}")->join(' '));
        }
        $l[] = '';
        $l[] = "Rondas de puja: {$this->rondas}";
        $l[] = "Pujas aceptadas: {$this->pujasAceptadas}";
        $l[] = 'Pujas rechazadas por regla: ' . array_sum($this->rechazos) . ($this->rechazos ? ' (' . $this->motivos($this->rechazos) . ')' : '');
        $l[] = 'Pujas enviadas después del cierre: ' . (array_sum($this->rechazosTardios) + $this->tardiasAceptadas) . ' (' . ($this->motivos($this->rechazosTardios) ?: '-') . ')';
        if ($lote) {
            $l[] = 'Precio final: ' . $this->clp($lote->precio_actual) . ' · ganador: ' . ($lote->ganador_id ? (EstadoRemate::alias($remate)[$lote->ganador_id] ?? '?') . ' (' . User::whereKey($lote->ganador_id)->value('email') . ')' : 'sin ganador');
        }
        $l[] = '';
        $l[] = 'VERIFICACIONES';
        foreach ($verificaciones as [$texto, $bien, $detalle]) {
            $l[] = ($bien ? '[OK]    ' : '[FALLA] ') . $texto . ($detalle !== '' ? " — {$detalle}" : '');
        }
        $l[] = '';
        $l[] = 'CORREOS';
        foreach ($this->correosDeLaPrueba($prueba) as $n) {
            $l[] = "- {$n->tipo} → {$n->destinatario} · {$n->estado}" . ($n->asunto ? " · «{$n->asunto}»" : '');
        }
        $bloqueados = $prueba->correos_bloqueados ?? [];
        $l[] = 'Correos bloqueados por ir fuera del buzón de prueba durante la prueba: ' . count($bloqueados);
        foreach ($bloqueados as $b) {
            $l[] = "  · {$b['en']} UTC → " . implode(', ', $b['destinatarios']) . " · «{$b['asunto']}»";
        }
        if ($this->incidencias) {
            $l[] = '';
            $l[] = 'INCIDENCIAS';
            foreach ($this->incidencias as $i) {
                $l[] = "- {$i}";
            }
        }
        $l[] = '';
        $l[] = 'Siguiente paso: php artisan colliers:prueba-produccion:limpiar (borra solo lo creado por esta prueba y compara los conteos).';

        return implode("\n", $l) . "\n";
    }

    // ───────────────────────────── Utilidades ─────────────────────────────

    /** Copia de la fila de control en storage: si la base se restaurara, igual se sabe qué creó la prueba. */
    private function guardarControl(PruebaProduccion $prueba): void
    {
        $ruta = storage_path('app/private/pruebas/prueba-' . $prueba->id . '.json');
        File::ensureDirectoryExists(dirname($ruta), 0750);
        File::put($ruta, json_encode($prueba->fresh()?->toArray() ?? $prueba->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function url(array $o, string $ruta): string
    {
        return rtrim($o['url'], '/') . '/' . ltrim($ruta, '/');
    }

    private function hora(?\Carbon\CarbonInterface $fecha, string $formato = 'd-m-Y H:i:s'): string
    {
        return $fecha ? $fecha->setTimezone('America/Santiago')->format($formato) : '-';
    }

    private function clp(int|string|null $monto): string
    {
        return $monto === null ? '-' : '$' . number_format((int) $monto, 0, ',', '.');
    }

    private function tamano(int $bytes): string
    {
        return $bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', '.') . ' MB' : number_format($bytes / 1024, 0, ',', '.') . ' KB';
    }

    /** @param array<string, int> $motivos */
    private function motivos(array $motivos): string
    {
        arsort($motivos);

        return collect($motivos)->map(fn ($n, $m) => "{$m}: {$n}")->join(', ');
    }
}
