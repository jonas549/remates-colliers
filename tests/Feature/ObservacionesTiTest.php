<?php

namespace Tests\Feature;

use App\Models\Configuracion;
use App\Models\Lote;
use App\Models\Remate;
use App\Models\UfFallo;
use App\Models\User;
use App\Support\YouTube;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Observaciones de TI de Colliers sobre producción (15/12): UF, video de YouTube y borrado de horarios de visita. */
class ObservacionesTiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00', 'America/Santiago'));
        $this->carpeta = storage_path('framework/testing/observaciones-' . getmypid());
        config(['colliers.tiempo_real.carpeta' => $this->carpeta]);
        $this->app->forgetInstance(\App\Subastas\Difusion\Emisor::class);
        Configuracion::sembrarDefectos();
        $this->admin = $this->usuario(User::ROL_ADMIN);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function usuario(string $rol): User
    {
        return User::create(['name' => ucfirst($rol), 'email' => "{$rol}@colliers.test", 'password' => 'x-clave-larga-1', 'rol' => $rol, 'estado' => User::ESTADO_ACTIVO]);
    }

    private function uf(string $valor, string $fecha, string $fuente = 'mindicador'): void
    {
        Configuracion::guardar('uf_fuente', $fuente);
        Configuracion::guardar('uf_valor', $valor);
        Configuracion::guardar('uf_fecha', $fecha);
    }

    private function guardarSitio(array $cambios): \Illuminate\Testing\TestResponse
    {
        $config = [];
        foreach (Configuracion::camposDe('sitio') as $clave => $datos) {
            if (empty($datos['solo_lectura'])) {
                $config[$clave] = $datos['tipo'] === 'booleano' ? (Configuracion::valor($clave) ? '1' : '0') : Configuracion::valor($clave);
            }
        }

        return $this->actingAs($this->admin)->put(route('admin.configuracion.update', 'sitio'), ['config' => $cambios + $config]);
    }

    // ───────────────────────────── 1: UF ─────────────────────────────

    public function test_cada_fallo_de_la_uf_queda_en_el_log_y_en_la_base_sin_la_key(): void
    {
        $this->uf('41509.95', '2026-12-10');
        config(['colliers.uf.cmf_api_key' => 'clave-secreta', 'colliers.uf.fuentes' => ['cmf', 'mindicador']]);
        // El mensaje real de cURL trae la URL completa, con la key.
        Http::fake([
            'api.cmfchile.cl/*' => fn ($r) => Http::failedConnection('cURL error 28: Operation timed out for ' . $r->url())($r),
            'mindicador.cl/*' => Http::response('caído', 503),
        ]);
        Log::spy();

        // Como la corre el programador: Artisan::call, sin mirar el código de salida.
        Artisan::call('colliers:actualizar-uf');
        $this->assertStringNotContainsString('clave-secreta', Artisan::output());

        $fallo = UfFallo::sole();
        $this->assertFalse($fallo->forzado);
        $this->assertSame('2026-12-15 15:00:00', $fallo->ocurrido_en->format('Y-m-d H:i:s'));
        $this->assertSame(['cmf', 'mindicador'], collect($fallo->fuentes)->keys()->sort()->values()->all());
        $this->assertStringContainsString('cURL error 28', $fallo->fuentes['cmf']);
        $this->assertStringContainsString('apikey=***', $fallo->fuentes['cmf']);
        $this->assertStringNotContainsString('clave-secreta', json_encode($fallo->getAttributes()));
        $this->assertSame(41509.95, $fallo->valor_vigente);
        $this->assertStringStartsWith('2026-12-10', $fallo->fecha_vigente);
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($mensaje, $contexto) => $mensaje === 'La UF no se pudo actualizar'
            && $contexto['fecha_vigente'] === '2026-12-10' && ! str_contains(json_encode($contexto), 'clave-secreta'));

        Artisan::call('colliers:actualizar-uf', ['--forzar' => true]);
        $this->assertSame([false, true], UfFallo::orderBy('id')->pluck('forzado')->all(), 'cada intento fallido deja su fila');
        $this->assertSame(41509.95, (float) Configuracion::valor('uf_valor'), 'se mantiene el último valor');
    }

    public function test_una_actualizacion_correcta_no_registra_fallo(): void
    {
        config(['colliers.uf.cmf_api_key' => 'clave', 'colliers.uf.fuentes' => ['cmf']]);
        Http::fake(['api.cmfchile.cl/*' => Http::response(['UFs' => [['Valor' => '41.550,02', 'Fecha' => '2026-12-15']]])]);
        $this->artisan('colliers:actualizar-uf')->assertSuccessful();
        $this->assertSame(0, UfFallo::count());
        $this->assertSame('2026-12-15', Configuracion::valor('uf_fecha'));
    }

    public function test_si_la_base_no_acepta_el_fallo_igual_queda_el_log_y_la_tarea_termina(): void
    {
        $this->uf('41509.95', '2026-12-10');
        UfFallo::creating(fn () => throw new \RuntimeException('tabla inexistente'));
        Http::fake(['*' => Http::response('caído', 503)]);
        Log::spy();
        $this->artisan('colliers:actualizar-uf')->expectsOutputToContain('Ninguna fuente de UF respondió')->assertFailed();
        Log::shouldHaveReceived('error')->withArgs(fn ($mensaje) => $mensaje === 'La UF no se pudo actualizar')->once();
    }

    public function test_cargar_la_uf_a_mano_actualiza_la_fecha_solo_si_cambia_el_valor(): void
    {
        $this->uf('41509.95', '2026-12-10', 'manual');

        // Se guarda otro campo de la misma pantalla: la UF sigue siendo del 10.
        $this->guardarSitio(['contacto_telefono' => '+56 2 1111 1111'])->assertSessionHas('estado');
        $this->assertSame('2026-12-10', Configuracion::valor('uf_fecha'));

        // 22:30 del 15 en Santiago ya es 16 en UTC: manda la fecha de Santiago.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 22:30', 'America/Santiago'));
        $this->guardarSitio(['uf_valor' => '41550.02'])->assertSessionHas('estado');
        $this->assertSame(41550.02, Configuracion::valor('uf_valor'));
        $this->assertSame('2026-12-15', Configuracion::valor('uf_fecha'));

        // Vaciarla (no mostrar UF) no deja una fecha suelta.
        $this->guardarSitio(['uf_valor' => ''])->assertSessionHas('estado');
        $this->assertSame('', Configuracion::valor('uf_fecha'));
    }

    public function test_el_panel_avisa_con_mas_de_un_dia_de_atraso(): void
    {
        $sitio = route('admin.configuracion.seccion', 'sitio');
        $this->actingAs($this->admin);

        foreach (['2026-12-15', '2026-12-14', '2026-12-16'] as $alDia) {
            $this->uf('41550.02', $alDia);
            $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-aviso-uf', false);
        }

        $this->uf('41500.00', '2026-12-13');
        $this->get(route('admin.dashboard'))->assertSee('La UF está atrasada 2 días: el sitio muestra la del 13-12-2026.');

        UfFallo::create(['ocurrido_en' => CarbonImmutable::now('UTC'), 'motivo' => 'Ninguna fuente de UF respondió: cmf: sin CMF_API_KEY en el .env']);
        $this->get($sitio)->assertSee('data-aviso-uf', false)->assertSee('Último intento fallido: 15-12, 12:00')->assertSee('sin CMF_API_KEY en el .env');
        $this->get(route('admin.configuracion.seccion', 'remates'))->assertDontSee('data-aviso-uf', false);

        // También con fuente manual, que es cuando depende de una persona.
        $this->uf('41500.00', '2026-12-10', 'manual');
        $this->get(route('admin.dashboard'))->assertSee('atrasada 5 días')->assertSee('La fuente es manual');

        // El Editor entra por Subastas y puede corregirla; el martillero no, y no ve el aviso.
        $this->actingAs($this->usuario(User::ROL_EDITOR))->get(route('admin.subastas'))->assertOk()->assertSee('data-aviso-uf', false);
        $martillero = $this->actingAs($this->usuario(User::ROL_MARTILLERO));
        $martillero->get(route('admin.subastas'))->assertOk()->assertDontSee('data-aviso-uf', false);
        $martillero->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-aviso-uf', false);
    }

    // ───────────────────────────── 3: YouTube ─────────────────────────────

    public static function enlaces(): array
    {
        return [
            'solo el ID' => ['jfKfPfyJRdk', 'jfKfPfyJRdk'],
            'watch' => ['https://www.youtube.com/watch?v=jfKfPfyJRdk', 'jfKfPfyJRdk'],
            'watch con parámetros' => ['https://www.youtube.com/watch?app=desktop&v=jfKfPfyJRdk&t=30s&list=PL1', 'jfKfPfyJRdk'],
            'móvil y con espacios' => ['  https://m.youtube.com/watch?v=jfKfPfyJRdk ', 'jfKfPfyJRdk'],
            'sin https' => ['youtube.com/watch?v=jfKfPfyJRdk', 'jfKfPfyJRdk'],
            'youtu.be' => ['https://youtu.be/jfKfPfyJRdk?si=AbCdEf', 'jfKfPfyJRdk'],
            'live' => ['https://www.youtube.com/live/jfKfPfyJRdk?feature=share', 'jfKfPfyJRdk'],
            'embed' => ['https://www.youtube.com/embed/jfKfPfyJRdk', 'jfKfPfyJRdk'],
            'embed nocookie' => ['https://www.youtube-nocookie.com/embed/jfKfPfyJRdk?rel=0', 'jfKfPfyJRdk'],
            'canal' => ['https://www.youtube.com/@collierscl', null],
            'canal en vivo' => ['https://www.youtube.com/@collierscl/live', null],
            'embed del canal' => ['https://www.youtube.com/embed/live_stream?channel=UC123', null],
            'lista' => ['https://www.youtube.com/embed/videoseries?list=PL1', null],
            'otro sitio' => ['https://vimeo.com/watch?v=jfKfPfyJRdk', null],
            'dominio parecido' => ['https://youtube.com.malo.cl/watch?v=jfKfPfyJRdk', null],
            'ID con código' => ['https://youtu.be/"><script>', null],
            'v como arreglo' => ['https://www.youtube.com/watch?v[]=jfKfPfyJRdk', null],
            'vacío' => ['', null],
        ];
    }

    #[DataProvider('enlaces')]
    public function test_extrae_el_id_del_enlace_de_youtube(string $texto, ?string $id): void
    {
        $this->assertSame($id, YouTube::id($texto));
    }

    public function test_el_formulario_acepta_el_enlace_al_crear_y_al_editar(): void
    {
        $this->actingAs($this->admin)->post('/admin/subastas', [
            'direccion' => 'Av. Providencia 2410', 'comuna' => 'Providencia', 'region' => 'Región Metropolitana', 'tipo_propiedad' => 'Departamento',
            'precio_base' => '120.000.000', 'accion' => 'borrador', 'youtube_video_id' => 'https://www.youtube.com/live/jfKfPfyJRdk?si=x',
        ])->assertSessionHasNoErrors();
        $remate = Remate::sole();
        $this->assertSame('jfKfPfyJRdk', $remate->youtube_video_id);

        $ruta = route('admin.remates.update', $remate);
        $this->put($ruta, ['titulo' => 'T', 'youtube_video_id' => 'https://youtu.be/dQw4w9WgXcQ'])->assertSessionHasNoErrors();
        $this->assertSame('dQw4w9WgXcQ', $remate->fresh()->youtube_video_id);

        $this->put($ruta, ['titulo' => 'T', 'youtube_video_id' => 'https://www.youtube.com/@collierscl'])->assertSessionHasErrors('youtube_video_id');
        $this->put($ruta, ['titulo' => 'T', 'youtube_video_id' => ['x']])->assertSessionHasErrors('youtube_video_id');
        $this->assertSame('dQw4w9WgXcQ', $remate->fresh()->youtube_video_id);

        $this->put($ruta, ['titulo' => 'T', 'youtube_video_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($remate->fresh()->youtube_video_id);
    }

    public function test_el_pie_usa_el_canal_del_panel_y_collierscl_de_respaldo(): void
    {
        $this->get('/')->assertOk()->assertSee('href="https://www.youtube.com/@collierscl"', false);

        $this->guardarSitio(['enlace_canal_youtube' => 'https://www.youtube.com/@rematescolliers'])->assertSessionHas('estado');
        $pagina = $this->get('/')->assertOk();
        $pagina->assertSee('href="https://www.youtube.com/@rematescolliers"', false)->assertDontSee('youtube.com/@collierscl', false);
        $this->get('/en')->assertOk()->assertSee('href="https://www.youtube.com/@rematescolliers"', false);

        $this->guardarSitio(['enlace_canal_youtube' => ''])->assertSessionHas('estado');
        $this->get('/')->assertSee('href="https://www.youtube.com/@collierscl"', false);
    }

    // ───────────────────────────── 4: horario de visita ─────────────────────────────

    public function test_borrar_un_horario_de_visita_pide_confirmacion_y_borra_solo_ese(): void
    {
        $remate = Remate::create(['folio' => 'R-2026-001', 'slug' => 'r-1', 'titulo' => 'Los Boldos', 'estado' => Remate::ESTADO_BORRADOR]);
        $lote = Lote::create(['remate_id' => $remate->id, 'orden' => 1, 'titulo' => 'Los Boldos 2190', 'direccion' => 'Los Boldos 2190', 'precio_base' => 100000000]);
        $visita = fn (string $dia) => $lote->visitas()->create([
            'inicia_en' => CarbonImmutable::parse("{$dia} 11:00", 'America/Santiago')->utc(), 'termina_en' => CarbonImmutable::parse("{$dia} 13:00", 'America/Santiago')->utc(),
        ]);
        [$primera, $segunda] = [$visita('2026-12-18'), $visita('2026-12-19')];

        $html = $this->actingAs($this->admin)->get(route('admin.lotes.edit', [$remate, $lote]))->assertOk()
            ->assertSee('Borrar el horario de visita')->assertSee('11:00 – 13:00</strong> en Los Boldos 2190', false)->getContent();

        // El formulario que borra solo existe dentro del modal, que se abre con «Eliminar».
        $accion = 'action="' . route('admin.lotes.visitas.destroy', [$remate, $lote, $primera->id]) . '"';
        $this->assertSame(1, substr_count($html, $accion));
        $this->assertMatchesRegularExpression('/@click="borrar = true">Eliminar<\/button>\s*(?:<!--.*?-->\s*)?<template x-if="borrar">\s*<div class="admin-modal"[^>]*>\s*<form method="POST" ' . preg_quote($accion, '/') . '/', $html);

        $this->delete(route('admin.lotes.visitas.destroy', [$remate, $lote, $primera->id]))->assertSessionHas('estado', 'Horario de visita eliminado.');
        $this->assertSame([$segunda->id], $lote->visitas()->pluck('id')->all());
    }
}
