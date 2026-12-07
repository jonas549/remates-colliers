<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Bloque B · infraestructura de deploy: comandos, acceso libre con noindex y páginas de error. */
class InfraestructuraTest extends TestCase
{
    use RefreshDatabase;

    public function test_instalar_crea_el_primer_administrador_una_sola_vez(): void
    {
        config([
            'colliers.admin.email' => 'admin@colliers.test',
            'colliers.admin.clave' => 'una-clave-muy-larga',
            'colliers.admin.nombre' => 'Admin Prueba',
        ]);

        $this->artisan('colliers:instalar')->assertSuccessful();
        $this->artisan('colliers:instalar')->assertSuccessful();

        $this->assertSame(1, User::where('rol', User::ROL_ADMIN)->count());
        $admin = User::where('email', 'admin@colliers.test')->first();
        $this->assertTrue($admin->debe_cambiar_clave);
        $this->assertNotSame('una-clave-muy-larga', $admin->password);
    }

    public function test_instalar_no_crea_administrador_con_clave_corta(): void
    {
        config(['colliers.admin.email' => 'admin@colliers.test', 'colliers.admin.clave' => 'corta']);

        $this->artisan('colliers:instalar')->assertSuccessful();

        $this->assertSame(0, User::count());
    }

    public function test_puede_desplegar_responde_75_con_bloqueo_manual(): void
    {
        $archivo = storage_path('framework/testing/bloquear-deploy');
        @mkdir(dirname($archivo), 0777, true);
        config(['colliers.bloqueo_deploy' => $archivo]);
        @unlink($archivo);

        $this->artisan('colliers:puede-desplegar')->assertExitCode(0);

        file_put_contents($archivo, 'mantención');
        $this->artisan('colliers:puede-desplegar')->assertExitCode(75);
        unlink($archivo);
    }

    public function test_diagnostico_se_ejecuta_y_revisa_la_base(): void
    {
        $this->artisan('colliers:diagnostico')->expectsOutputToContain('Base de datos');
    }

    public function test_el_sitio_es_de_acceso_libre_y_fuera_de_produccion_no_se_indexa(): void
    {
        // La clave de acceso al sandbox se quitó (21/09): no hay pantalla intermedia ni ruta /acceso.
        $this->get('/')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/ingresar')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/admin')->assertRedirect(route('admin.ingresar'));
        $this->get('/acceso')->assertNotFound();

        // En producción los remates son públicos: se indexan.
        $this->app['env'] = 'production';
        $this->get('/ingresar')->assertOk()->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_sesion_vencida_en_una_accion_por_fetch_responde_en_espanol(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@colliers.test', 'password' => 'x-clave-larga-1', 'rol' => User::ROL_ADMIN, 'estado' => User::ESTADO_ACTIVO]);

        // Sin el middleware que omite CSRF en pruebas: simula el token vencido.
        $this->app->instance(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class, new class($this->app, $this->app['encrypter']) extends \Illuminate\Foundation\Http\Middleware\PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $this->actingAs($admin)->postJson('/admin/postores/1/aprobar')->assertStatus(419)
            ->assertJson(['mensaje' => 'Tu sesión expiró. Recarga la página para continuar.']);
    }

    public function test_pagina_404_en_espanol(): void
    {
        $this->get('/esta-pagina-no-existe')->assertNotFound()->assertSee('No encontramos esta página');
    }

    /** QA 21/10, 4.4: GET a una ruta que solo recibe POST mostraba la página de Symfony en inglés. */
    public function test_pagina_405_propia_en_el_sitio_y_en_el_panel(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'admin405@colliers.test', 'password' => 'x-clave-larga-1', 'rol' => User::ROL_ADMIN, 'estado' => User::ESTADO_ACTIVO]);
        $this->actingAs($admin)->get('/admin/usuarios/crear')->assertStatus(405)
            ->assertSee('Esta página no se abre directamente')->assertSee('Volver al panel')
            ->assertSee('href="' . route('admin.dashboard') . '"', false)->assertDontSee('MethodNotAllowedHttpException');

        auth()->logout();
        $this->get('/csp-informe')->assertStatus(405)->assertSee('Esta página no se abre directamente')->assertSee('Volver a los remates');
    }

    public function test_la_raiz_es_el_listado_y_remates_redirige(): void
    {
        $this->get('/')->assertOk()->assertSee('Cargar más remates');
        $this->get('/remates')->assertRedirect('/')->assertStatus(301);
    }

    public function test_programador_incluye_latido_y_cola(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('latido-programador')
            ->expectsOutputToContain('liquidar-lotes')
            ->expectsOutputToContain('cola-por-minuto')
            ->expectsOutputToContain('recordatorios')
            ->expectsOutputToContain('actualizar-uf')
            ->expectsOutputToContain('limpiar-temporales');
    }

    /** Producción (sinc.cl) deshabilita proc_open y popen: ninguna tarea puede lanzarse como proceso aparte. */
    public function test_ninguna_tarea_del_programador_lanza_un_proceso(): void
    {
        $eventos = app(\Illuminate\Console\Scheduling\Schedule::class)->events();

        $this->assertCount(6, $eventos);
        foreach ($eventos as $evento) {
            $this->assertInstanceOf(\Illuminate\Console\Scheduling\CallbackEvent::class, $evento, $evento->getSummaryForDisplay());
            $this->assertNull($evento->command, $evento->getSummaryForDisplay());
        }
    }

    /** La tarea de la cola corre queue:work dentro del mismo proceso, con las opciones de siempre. */
    public function test_la_cola_del_programador_corre_en_el_mismo_proceso(): void
    {
        \Illuminate\Support\Facades\Artisan::shouldReceive('call')->once()->with('queue:work', [
            '--stop-when-empty' => true,
            '--max-time' => 50,
            '--tries' => 3,
            '--backoff' => 60,
        ])->andReturn(0);

        $cola = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($evento) => $evento->description === 'cola-por-minuto');
        $cola->run($this->app);
    }

    public function test_crear_martillero_con_clave_temporal_de_un_solo_uso(): void
    {
        $this->artisan('colliers:crear-usuario martillero m.ossandon@colliers.test M. Ossandón')
            ->expectsOutputToContain('Martillero creado: m.ossandon@colliers.test')
            ->expectsOutputToContain('Clave temporal')
            ->assertSuccessful();

        $user = User::where('email', 'm.ossandon@colliers.test')->sole();
        $this->assertSame(User::ROL_MARTILLERO, $user->rol);
        $this->assertSame('M. Ossandón', $user->name);
        $this->assertTrue($user->debe_cambiar_clave);

        $this->artisan('colliers:crear-usuario martillero m.ossandon@colliers.test Otro')->assertFailed();
        $this->artisan('colliers:crear-usuario postor otro@colliers.test Postor')->assertFailed();
    }
}
