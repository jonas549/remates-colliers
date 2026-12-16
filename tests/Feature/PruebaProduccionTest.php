<?php

namespace Tests\Feature;

use App\Models\Configuracion;
use App\Models\Lote;
use App\Models\NotificacionLog;
use App\Models\Postor;
use App\Models\PruebaProduccion;
use App\Models\Puja;
use App\Models\Remate;
use App\Models\User;
use App\Pruebas\Reloj;
use App\Pruebas\RespaldoBase;
use App\Publico\Catalogo;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * colliers:prueba-produccion y su limpieza (09/12). La carga HTTP va por Http::pool como en producción, pero cada
 * petición se atiende dentro de esta misma aplicación (Http::fake → kernel), con sesiones reales en la base.
 * El reloj se adelanta en vez de esperar y, al adelantarlo, corre lo mismo que el cron: colliers:liquidar.
 */
class PruebaProduccionTest extends TestCase
{
    use RefreshDatabase;

    private string $carpeta;

    private string $almacen;

    private string $almacenOriginal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->carpeta = storage_path('framework/testing/tiempo-real-pp-' . getmypid());
        config(['colliers.tiempo_real.carpeta' => $this->carpeta, 'session.driver' => 'database', 'mail.default' => 'array']);
        $this->app->forgetInstance(\App\Subastas\Difusion\Emisor::class);
        // Respaldo e informes a una carpeta temporal, nunca al storage real.
        $this->almacenOriginal = storage_path();
        $this->almacen = storage_path('framework/testing/almacen-pp-' . getmypid());
        File::ensureDirectoryExists($this->almacen);
        $this->app->useStoragePath($this->almacen);
        $this->app->instance(Reloj::class, new class extends Reloj
        {
            public function ahora(): CarbonImmutable
            {
                return CarbonImmutable::now('UTC');
            }

            public function dormir(float $segundos): void
            {
                $nuevo = CarbonImmutable::now('UTC')->addMilliseconds((int) max(1, round($segundos * 1000)));
                Carbon::setTestNow($nuevo);
                CarbonImmutable::setTestNow($nuevo);
                // Lo que hace el cron cada minuto (schedule:run → colliers:liquidar; la cola es síncrona en pruebas).
                Artisan::call('colliers:liquidar');
            }
        });
        $this->viajar('2026-12-10 15:00:00');
    }

    protected function tearDown(): void
    {
        $this->app->useStoragePath($this->almacenOriginal);
        File::deleteDirectory($this->carpeta);
        File::deleteDirectory($this->almacen);
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function viajar(string $fecha): void
    {
        $momento = CarbonImmutable::parse($fecha, 'UTC');
        Carbon::setTestNow($momento);
        CarbonImmutable::setTestNow($momento);
    }

    /** Cada petición del pool se atiende con el kernel de la aplicación, como si llegara por la red. */
    private function servidorEnProceso(): void
    {
        Http::fake(function (PeticionHttp $peticion) {
            $ruta = (string) parse_url($peticion->url(), PHP_URL_PATH);
            if (str_starts_with($ruta, '/tiempo-real/')) {
                $archivo = $this->carpeta . '/' . basename($ruta);

                return is_file($archivo) ? Http::response(file_get_contents($archivo), 200, ['Content-Type' => 'application/json']) : Http::response('', 404);
            }
            $cookies = [];
            foreach (explode(';', $peticion->header('Cookie')[0] ?? '') as $par) {
                [$nombre, $valor] = array_pad(explode('=', trim($par), 2), 2, '');
                if ($nombre !== '') {
                    $cookies[$nombre] = urldecode($valor);
                }
            }
            $server = ['REMOTE_ADDR' => '10.20.30.40'];
            foreach ($peticion->headers() as $nombre => $valores) {
                $clave = strtoupper(str_replace('-', '_', $nombre));
                $server[in_array($clave, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $clave : 'HTTP_' . $clave] = $valores[0];
            }
            $simulada = \Illuminate\Http\Request::create($peticion->url(), $peticion->method(),
                $peticion->isForm() ? $peticion->data() : [], $cookies, [], $server, $peticion->isJson() ? $peticion->body() : null);
            // Entre peticiones de usuarios distintos no puede quedar nada en memoria: guardia y sesión, de cero.
            $this->app['auth']->forgetGuards();
            $this->app['session']->forgetDrivers();
            $this->app->forgetInstance('session.store');
            $respuesta = $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->handle($simulada);
            $cabeceras = $respuesta->headers->allPreserveCaseWithoutCookies();
            $cabeceras['Set-Cookie'] = array_map(fn ($c) => (string) $c, $respuesta->headers->getCookies());

            return Http::response((string) $respuesta->getContent(), $respuesta->getStatusCode(), $cabeceras);
        });
    }

    /** Datos reales que la prueba no puede tocar. */
    private function datosReales(): array
    {
        $cliente = User::create(['name' => 'Cliente Real', 'email' => 'cliente@empresa.cl', 'password' => 'clave-real-larga-1', 'rol' => User::ROL_POSTOR, 'estado' => User::ESTADO_ACTIVO]);
        Postor::create(['user_id' => $cliente->id, 'nombres' => 'Cliente', 'apellidos' => 'Real', 'rut' => '11111111-1']);
        $remate = Remate::create(['folio' => 'R-2026-001', 'slug' => 'remate-real', 'titulo' => 'Departamento real en Providencia',
            'estado' => Remate::ESTADO_PUBLICADO, 'inicio_en' => CarbonImmutable::now('UTC')->addDays(3), 'duracion_lote_segundos' => 1800,
            'publicado_en' => CarbonImmutable::now('UTC')]);
        Lote::create(['remate_id' => $remate->id, 'orden' => 1, 'titulo' => 'Depto real', 'direccion' => 'Av. Real 1', 'comuna' => 'Providencia',
            'region' => 'Región Metropolitana', 'tipo_propiedad' => 'Departamento', 'precio_base' => 150_000_000]);
        $remate->programarLotes();

        return ['cliente' => $cliente->fresh(), 'remate' => $remate->fresh()];
    }

    private function correr(array $opciones = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('colliers:prueba-produccion', $opciones + [
            '--usuarios' => 4, '--minutos' => 1, '--correo' => 'pruebas@subastas.colliers.cl',
            '--intervalo' => 5, '--espera' => 120, '--url' => 'http://localhost', '--confirmar' => true,
        ]);
    }

    public function test_prueba_completa_en_produccion_oculta_verificada_y_sin_correos_fuera_del_buzon(): void
    {
        // El cliente HTTP descarta las cookies vencidas según el reloj REAL: con una fecha fija ya pasada, el ingreso da 419.
        $this->viajar((new \DateTimeImmutable('tomorrow 15:00', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'));
        $reales = $this->datosReales();
        $antes = RespaldoBase::conteos();
        $this->servidorEnProceso();
        $this->app['env'] = 'production';

        $codigo = Artisan::call('colliers:prueba-produccion', ['--usuarios' => 4, '--minutos' => 1, '--correo' => 'pruebas@subastas.colliers.cl',
            '--intervalo' => 5, '--espera' => 120, '--url' => 'http://localhost', '--confirmar' => true]);
        // El informe se lee del archivo: el reloj de prueba llama a Artisan (colliers:liquidar) y pisa Artisan::output().
        $salida = (string) @file_get_contents((string) PruebaProduccion::value('informe'));
        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString('Resultado general: APROBADA', $salida, $salida);

        $prueba = PruebaProduccion::sole();
        $this->assertSame(PruebaProduccion::ESTADO_TERMINADA, $prueba->estado);
        $this->assertSame($antes, $prueba->conteos_antes, 'los conteos se toman antes de crear nada');

        // Respaldo PHP/PDO antes de empezar, con estructura y datos reales.
        $this->assertFileExists($prueba->respaldo);
        $sql = function_exists('gzdecode') && str_ends_with($prueba->respaldo, '.gz') ? gzdecode(file_get_contents($prueba->respaldo)) : file_get_contents($prueba->respaldo);
        $this->assertStringContainsString('CREATE TABLE', $sql);
        $this->assertStringContainsString("'remate-real'", $sql);
        $this->assertStringNotContainsString('prueba-tecnica-', $sql, 'el respaldo es de antes de la prueba');

        // Remate de prueba marcado, oculto y cerrado por el flujo normal.
        $remate = Remate::findOrFail($prueba->remate_id);
        $lote = $remate->lotes()->sole();
        $this->assertTrue($remate->es_demostracion);
        $this->assertSame(Remate::ESTADO_FINALIZADO, $remate->estado);
        $this->assertSame(Lote::ESTADO_ADJUDICADO, $lote->estado);
        $this->assertSame((int) Puja::where('lote_id', $lote->id)->max('monto'), (int) $lote->precio_actual);
        $this->assertGreaterThan(4, Puja::where('lote_id', $lote->id)->count());
        $this->assertNotContains($remate->slug, array_column(Catalogo::listado(), 'slug'));
        $this->get('/')->assertOk()->assertDontSee($remate->folio)->assertDontSee('PRUEBA TÉCNICA');
        $this->get('/remates?q=prueba')->assertDontSee('PRUEBA TÉCNICA');
        $this->get("/remates/{$remate->slug}")->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/remates/remate-real')->assertOk()->assertHeaderMissing('X-Robots-Tag');

        // Postores de prueba marcados y fuera de los conteos de clientes.
        $this->assertSame(4, User::where('es_prueba', true)->count());
        $this->assertSame(1, Postor::reales()->count());

        // Correos del cierre: ganador, no ganadores y administración, todos al buzón de prueba.
        $tipos = NotificacionLog::pluck('tipo')->countBy()->all();
        $this->assertSame(1, $tipos['AdjudicacionAviso'] ?? 0);
        $this->assertGreaterThanOrEqual(1, $tipos['NoAdjudicadoAviso'] ?? 0);
        $this->assertSame(1, $tipos['ResumenRemateAviso'] ?? 0);
        $this->assertSame('pruebas+admin@subastas.colliers.cl', NotificacionLog::where('tipo', 'ResumenRemateAviso')->value('destinatario'));
        $enviados = app('mailer')->getSymfonyTransport()->messages();
        $this->assertNotEmpty($enviados);
        foreach ($enviados as $mensaje) {
            foreach ($mensaje->getEnvelope()->getRecipients() as $destino) {
                $this->assertMatchesRegularExpression('/^pruebas\+[a-z0-9]+@subastas\.colliers\.cl$/', $destino->getAddress());
            }
        }

        // Informe en texto plano guardado en storage/app/private/pruebas.
        $this->assertFileExists($prueba->informe);
        $this->assertStringStartsWith(storage_path('app/private/pruebas'), $prueba->informe);
        $informe = file_get_contents($prueba->informe);
        foreach (['p95 ms', 'puja ', 'tiempo_real_json', 'Pujas rechazadas por regla', '[OK]    Precio final = puja válida más alta',
            '[OK]    Ninguna puja fuera de plazo', '[OK]    JSON de tiempo real coherente con la base', '[OK]    Pujas enviadas después del cierre: todas rechazadas'] as $texto) {
            $this->assertStringContainsString($texto, $informe);
        }
        $this->assertStringNotContainsString('[FALLA]', $informe);

        // Los datos reales siguen intactos y colliers:remate-demo sigue negándose en producción.
        $this->assertEquals($reales['cliente']->updated_at, $reales['cliente']->fresh()->updated_at);
        $this->assertSame($reales['remate']->estado, $reales['remate']->fresh()->estado);
        $this->artisan('colliers:remate-demo')->expectsOutputToContain('No se crean remates de prueba en producción')->assertFailed();

        // B: la limpieza deja la base con las mismas filas que antes.
        $this->artisan('colliers:prueba-produccion:limpiar')->expectsOutputToContain('diferencia 0 en todas las tablas')->assertSuccessful();
        $this->assertSame($antes, RespaldoBase::conteos());
        $this->assertSame(0, Remate::where('es_demostracion', true)->count());
        $this->assertSame(0, User::where('es_prueba', true)->count());
        $this->assertSame(0, PruebaProduccion::count());
        $this->assertFileDoesNotExist($this->carpeta . "/{$remate->slug}.json");
        $this->assertNotNull($reales['remate']->fresh());
        $this->assertNotNull($reales['cliente']->fresh());
        $this->assertStringContainsString('LIMPIEZA DE LA PRUEBA', file_get_contents($prueba->informe));
    }

    public function test_bloquea_correos_fuera_del_buzon_mientras_la_prueba_esta_activa_y_se_apaga_sola(): void
    {
        $prueba = PruebaProduccion::create(['estado' => PruebaProduccion::ESTADO_EN_CURSO, 'correo' => 'pruebas@subastas.colliers.cl',
            'correos_bloqueados' => [], 'activa_hasta' => CarbonImmutable::now('UTC')->addMinutes(20)]);

        Mail::raw('hola', fn ($m) => $m->to('cliente@empresa.cl')->subject('Real'));
        Mail::raw('hola', fn ($m) => $m->to('pruebas+3@subastas.colliers.cl')->bcc('auditor@empresa.cl')->subject('Mixto'));
        Mail::raw('hola', fn ($m) => $m->to('pruebas+3@subastas.colliers.cl')->subject('Prueba'));
        Mail::raw('hola', fn ($m) => $m->to('PRUEBAS@subastas.colliers.cl')->subject('Buzón'));
        Mail::raw('hola', fn ($m) => $m->to('pruebasx@subastas.colliers.cl')->subject('Parecido'));

        $asuntos = collect(app('mailer')->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all();
        $this->assertSame(['Prueba', 'Buzón'], $asuntos);
        $bloqueados = $prueba->fresh()->correos_bloqueados;
        $this->assertCount(3, $bloqueados);
        $this->assertSame(['cliente@empresa.cl'], $bloqueados[0]['destinatarios']);

        // Pasada `activa_hasta` (por ejemplo, si el comando se cortó), el correo vuelve a la normalidad.
        $this->viajar('2026-12-10 15:30:00');
        Mail::raw('hola', fn ($m) => $m->to('cliente@empresa.cl')->subject('Después'));
        $this->assertContains('Después', collect(app('mailer')->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all());

        // Una prueba terminada tampoco bloquea.
        $this->viajar('2026-12-10 15:05:00');
        $prueba->forceFill(['estado' => PruebaProduccion::ESTADO_TERMINADA])->save();
        Mail::raw('hola', fn ($m) => $m->to('otro@empresa.cl')->subject('Terminada'));
        $this->assertContains('Terminada', collect(app('mailer')->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all());
    }

    public function test_no_empieza_con_una_prueba_sin_limpiar_ni_con_opciones_invalidas(): void
    {
        PruebaProduccion::create(['estado' => PruebaProduccion::ESTADO_FALLIDA, 'correo' => 'pruebas@subastas.colliers.cl']);
        $this->correr()->expectsOutputToContain('prueba anterior sin limpiar')->assertFailed();
        PruebaProduccion::query()->delete();

        $this->correr(['--correo' => 'pruebas+1@subastas.colliers.cl'])->expectsOutputToContain('sin «+»')->assertFailed();
        $this->correr(['--usuarios' => 1])->assertFailed();
        $this->artisan('colliers:prueba-produccion', ['--url' => 'http://localhost'])->expectsConfirmation('¿Empezar la prueba?', 'no')->assertFailed();
        $this->assertSame(0, Remate::count());
        $this->assertSame(0, PruebaProduccion::count());
    }

    public function test_la_limpieza_no_borra_nada_si_un_registro_no_es_de_la_prueba(): void
    {
        $reales = $this->datosReales();
        $prueba = PruebaProduccion::create(['estado' => PruebaProduccion::ESTADO_TERMINADA, 'correo' => 'pruebas@subastas.colliers.cl',
            'conteos_antes' => RespaldoBase::conteos(), 'ids' => ['users' => [$reales['cliente']->id], 'remates' => [], 'lotes' => [], 'postores' => []]]);

        $this->artisan('colliers:prueba-produccion:limpiar')->expectsOutputToContain('no se borra nada')->assertFailed();
        $this->assertNotNull($reales['cliente']->fresh());

        $prueba->forceFill(['ids' => ['remates' => [$reales['remate']->id]]])->save();
        $this->artisan('colliers:prueba-produccion:limpiar')->expectsOutputToContain('no se borra nada')->assertFailed();
        $this->assertNotNull($reales['remate']->fresh());
        $this->assertSame(1, PruebaProduccion::count());
    }

    public function test_la_limpieza_dice_claramente_si_los_conteos_no_vuelven_a_cero(): void
    {
        $prueba = PruebaProduccion::create(['estado' => PruebaProduccion::ESTADO_TERMINADA, 'correo' => 'pruebas@subastas.colliers.cl',
            'conteos_antes' => RespaldoBase::conteos(), 'ids' => []]);
        // Actividad real durante la prueba: un usuario nuevo se registró.
        User::create(['name' => 'Nuevo', 'email' => 'nuevo@empresa.cl', 'password' => 'clave-real-larga-1', 'rol' => User::ROL_POSTOR, 'estado' => User::ESTADO_ACTIVO]);

        $this->artisan('colliers:prueba-produccion:limpiar')
            ->expectsOutputToContain('DIFERENCIA DISTINTA DE 0')
            ->expectsOutputToContain('los conteos NO coinciden')
            ->assertSuccessful();
        $this->assertSame(0, PruebaProduccion::whereKey($prueba->id)->count());
    }

    // ───────────────────────────── C: UF ─────────────────────────────

    /** Http::fake acumula reglas (gana la primera): cada escenario parte con un cliente nuevo. */
    private function falsear(array $reglas): void
    {
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstances();
        Http::fake($reglas);
    }

    public function test_uf_desde_la_cmf_con_respaldo_en_mindicador_y_orden_configurable(): void
    {
        config(['colliers.uf.cmf_api_key' => 'clave-cmf', 'colliers.uf.fuentes' => ['cmf', 'mindicador']]);
        $this->falsear([
            'api.cmfchile.cl/*' => Http::response(['UFs' => [['Valor' => '39.643,59', 'Fecha' => '2026-12-10']]]),
            'mindicador.cl/*' => Http::response('no debería consultar', 500),
        ]);
        $this->artisan('colliers:actualizar-uf')->expectsOutputToContain('fuente: cmf')->assertSuccessful();
        $this->assertSame(39643.59, (float) Configuracion::valor('uf_valor'));
        $this->assertSame('2026-12-10', Configuracion::valor('uf_fecha'));
        Http::assertSent(fn (PeticionHttp $r) => str_contains($r->url(), 'apikey=clave-cmf') && str_contains($r->url(), 'formato=json'));

        // CMF caída (timeout, como mindicador.cl desde producción): reintenta y pasa a mindicador.
        $intentosCmf = 0;
        $this->falsear([
            'api.cmfchile.cl/*' => function (PeticionHttp $r) use (&$intentosCmf) {
                $intentosCmf++;

                return Http::failedConnection('cURL error 28: Operation timed out')($r);
            },
            'mindicador.cl/*' => Http::response(['serie' => [['fecha' => '2026-12-11T03:00:00.000Z', 'valor' => 39650.12]]]),
        ]);
        $this->artisan('colliers:actualizar-uf --forzar')->expectsOutputToContain('fuente: mindicador')->assertSuccessful();
        $this->assertSame(39650.12, (float) Configuracion::valor('uf_valor'));
        $this->assertSame(2, $intentosCmf, 'la CMF se reintenta una vez antes de pasar a la siguiente fuente');

        // Sin key se salta la CMF; con el orden invertido, mindicador va primero.
        config(['colliers.uf.cmf_api_key' => null]);
        $this->falsear(['mindicador.cl/*' => Http::response(['serie' => [['fecha' => '2026-12-12T03:00:00.000Z', 'valor' => 39660.00]]])]);
        $this->artisan('colliers:actualizar-uf --forzar')->expectsOutputToContain('sin CMF_API_KEY')->assertSuccessful();
        Http::assertNotSent(fn (PeticionHttp $r) => str_contains($r->url(), 'cmfchile'));

        config(['colliers.uf.cmf_api_key' => 'clave-cmf', 'colliers.uf.fuentes' => ['mindicador', 'cmf']]);
        $this->falsear(['mindicador.cl/*' => Http::response(['serie' => [['fecha' => '2026-12-12T03:00:00.000Z', 'valor' => 39660.00]]])]);
        $this->artisan('colliers:actualizar-uf --forzar')->expectsOutputToContain('fuente: mindicador')->assertSuccessful();

        // Ninguna responde: falla, dice por qué y mantiene el último valor.
        $this->falsear(['*' => Http::response('caído', 503)]);
        $this->artisan('colliers:actualizar-uf --forzar')->expectsOutputToContain('Ninguna fuente de UF respondió')->assertFailed();
        $this->assertSame(39660.0, (float) Configuracion::valor('uf_valor'));
    }

    public function test_diagnostico_avisa_si_la_uf_tiene_mas_de_dos_dias(): void
    {
        $this->viajar('2026-12-09 15:00:00');
        Configuracion::guardar('uf_valor', '39500.00');
        Configuracion::guardar('uf_fecha', '2026-11-21');
        $this->artisan('colliers:diagnostico')->expectsOutputToContain('UF desactualizada: es del 2026-11-21, hace 18 días');

        Configuracion::guardar('uf_fecha', '2026-12-07');
        $this->artisan('colliers:diagnostico')->expectsOutputToContain('UF del 2026-12-07 (hace 2 día(s))');

        Configuracion::guardar('uf_fuente', 'manual');
        Configuracion::guardar('uf_fecha', '2026-11-21');
        $this->artisan('colliers:diagnostico')->doesntExpectOutputToContain('UF desactualizada');
    }
}
