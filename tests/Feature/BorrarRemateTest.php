<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\Adjudicacion;
use App\Models\Configuracion;
use App\Models\Documento;
use App\Models\Garantia;
use App\Models\Lote;
use App\Models\NotificacionLog;
use App\Models\Postor;
use App\Models\Puja;
use App\Models\PujaIntento;
use App\Models\Remate;
use App\Models\User;
use App\Remates\BorrarRemate;
use App\Subastas\Liquidador;
use App\Support\Rut;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** «Borrar remate» del panel (10/12): cualquier remate fuera de vivo, con respaldo JSON y registro en la bitácora. */
class BorrarRemateTest extends TestCase
{
    use RefreshDatabase;

    private string $carpeta;

    private User $admin;

    private User $editor;

    private User $martillero;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-20 15:00:00', 'UTC'));
        $this->carpeta = storage_path('framework/testing/borrar-' . getmypid());
        config(['colliers.tiempo_real.carpeta' => $this->carpeta]);
        $this->app->forgetInstance(\App\Subastas\Difusion\Emisor::class);
        Configuracion::sembrarDefectos();
        Storage::fake('public');
        Storage::fake('local');

        $this->admin = User::create(['name' => 'Carolina Méndez', 'email' => 'admin@colliers.test', 'password' => 'x-clave-larga-1', 'rol' => User::ROL_ADMIN, 'estado' => User::ESTADO_ACTIVO]);
        $this->editor = User::create(['name' => 'Paula Riquelme', 'email' => 'editor@colliers.test', 'password' => 'x-clave-larga-1', 'rol' => User::ROL_EDITOR, 'estado' => User::ESTADO_ACTIVO]);
        $this->martillero = User::create(['name' => 'M. Ossandón', 'email' => 'm@colliers.test', 'password' => 'x-clave-larga-1', 'rol' => User::ROL_MARTILLERO, 'estado' => User::ESTADO_ACTIVO]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_el_admin_borra_un_remate_cerrado_sin_dejar_residuos_y_con_los_usuarios_intactos(): void
    {
        $remate = $this->rematePublicado();
        $otro = $this->rematePublicado('otro');
        $lote = $remate->lotes()->sole();

        // Fotos, visita y documento con archivo, como se suben desde el panel.
        $this->actingAs($this->admin)->post(route('admin.lotes.imagenes.store', [$remate, $lote]), ['imagenes' => [UploadedFile::fake()->image('foto.jpg', 800, 600)]]);
        $this->actingAs($this->admin)->post(route('admin.lotes.visitas.store', [$remate, $lote]), ['inicia_en' => '2026-09-22T11:00', 'termina_en' => '2026-09-22T13:00']);
        $this->actingAs($this->admin)->post(route('admin.documentos.store', $remate), [
            'titulo' => 'Bases', 'archivo' => UploadedFile::fake()->create('bases.pdf', 50, 'application/pdf'), 'publico' => '1',
        ]);
        $foto = $lote->imagenes()->sole()->ruta;
        $documento = Documento::where('remate_id', $remate->id)->sole()->ruta;
        Storage::disk('public')->assertExists($foto);
        Storage::disk('local')->assertExists($documento);

        $ana = $this->postorHabilitado($remate, 'Ana');
        $beto = $this->postorHabilitado($remate, 'Beto');
        $carla = $this->postorHabilitado($otro, 'Carla');
        DB::table('suscripciones')->insert(['email' => 'aviso@correo.test', 'remate_id' => $remate->id, 'token' => str_repeat('a', 40), 'created_at' => now(), 'updated_at' => now()]);
        NotificacionLog::create(['user_id' => $ana->id, 'tipo' => 'RecordatorioRemateAviso', 'destinatario' => $ana->email, 'estado' => 'enviada',
            'notificable_type' => $remate->getMorphClass(), 'notificable_id' => $remate->id]);

        // En vivo: dos pujas aceptadas y un intento rechazado (bajo el incremento).
        CarbonImmutable::setTestNow($remate->inicio_en->addMinutes(5));
        $url = "/remates/{$remate->slug}/lotes/{$lote->id}/pujas";
        $this->actingAs($ana)->postJson($url, ['monto' => 120000000])->assertCreated();
        $this->actingAs($beto)->postJson($url, ['monto' => 120000001])->assertStatus(422);
        $this->actingAs($beto)->postJson($url, ['monto' => 120100000])->assertCreated();
        $this->assertFileExists("{$this->carpeta}/{$remate->slug}.json");

        // Cerrado y adjudicado.
        CarbonImmutable::setTestNow($lote->fresh()->cierra_en->addMinute());
        app(Liquidador::class)->liquidarVencidos($remate);
        $this->assertSame(Remate::VISTA_ADJUDICADO, $remate->fresh()->estadoVisible());
        $this->assertSame(2, Puja::count());
        $this->assertSame(1, PujaIntento::count());
        $this->assertSame(1, Adjudicacion::count());

        $usuarios = User::count();
        $postores = Postor::count();
        // El recordatorio de arriba más los avisos de la adjudicación (al ganador y a administración).
        $notificaciones = NotificacionLog::count();
        $this->assertGreaterThan(1, $notificaciones);

        // La ficha ofrece el botón y el modal dice qué se borra.
        $this->actingAs($this->admin)->get(route('admin.remates.show', $remate))->assertOk()
            ->assertSee('Borrar remate')
            ->assertSee("Vas a borrar <strong>{$remate->folio} {$remate->titulo}</strong> con sus", false)
            ->assertSee('2 pujas')->assertSee('2 garantías')->assertSee('1 documento');

        $respuesta = $this->actingAs($this->admin)->delete(route('admin.remates.destroy', $remate), ['folio' => $remate->folio]);
        $respuesta->assertRedirect(route('admin.subastas'));
        $mensaje = session('estado');
        $this->assertMatchesRegularExpression('/^Remate ' . preg_quote($remate->folio, '/') . ' borrado\. Respaldo: remate-' . preg_quote($remate->folio, '/') . '-\d{8}-\d{6}\.json$/', $mensaje);

        // Ni una fila del remate en ninguna tabla.
        $this->assertNull(Remate::find($remate->id));
        $this->assertSame(0, Lote::where('remate_id', $remate->id)->count());
        $this->assertSame(0, Puja::where('lote_id', $lote->id)->count());
        $this->assertSame(0, PujaIntento::where('lote_id', $lote->id)->count());
        $this->assertSame(0, Adjudicacion::count());
        $this->assertSame(0, Garantia::where('remate_id', $remate->id)->count());
        $this->assertSame(0, DB::table('suscripciones')->where('remate_id', $remate->id)->count());
        $this->assertSame(0, DB::table('lote_imagenes')->where('lote_id', $lote->id)->count());
        $this->assertSame(0, DB::table('lote_visitas')->where('lote_id', $lote->id)->count());
        $this->assertSame(0, Documento::where('remate_id', $remate->id)->count());
        $this->assertSame(0, NotificacionLog::count(), 'los correos del remate, sus lotes, garantías y adjudicaciones');
        Storage::disk('public')->assertMissing($foto);
        Storage::disk('local')->assertMissing($documento);
        $this->assertFileDoesNotExist("{$this->carpeta}/{$remate->slug}.json");

        // Usuarios y postores intactos; el otro remate y su garantía también.
        $this->assertSame($usuarios, User::count());
        $this->assertSame($postores, Postor::count());
        $this->assertNotNull($ana->fresh()?->postor);
        $this->assertNotNull($otro->fresh());
        $this->assertSame(1, Garantia::where('remate_id', $otro->id)->where('user_id', $carla->id)->count());

        // Respaldo con todas las filas, y registro en la bitácora.
        $archivo = 'respaldos/' . substr($mensaje, strrpos($mensaje, ' ') + 1);
        Storage::disk('local')->assertExists($archivo);
        $respaldo = json_decode(Storage::disk('local')->get($archivo), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($remate->folio, $respaldo['remate']['folio']);
        $this->assertSame($this->admin->email, $respaldo['borrado_por']['email']);
        foreach (['remates' => 1, 'lotes' => 1, 'pujas' => 2, 'puja_intentos' => 1, 'garantias' => 2, 'adjudicaciones' => 1,
            'suscripciones' => 1, 'documentos' => 1, 'lote_imagenes' => 1, 'lote_visitas' => 1, 'notificaciones_log' => $notificaciones] as $tabla => $n) {
            $this->assertCount($n, $respaldo['tablas'][$tabla], $tabla);
        }
        $this->assertSame(120100000, (int) $respaldo['tablas']['adjudicaciones'][0]['monto']);

        $registro = AccessLog::where('evento', BorrarRemate::EVENTO)->sole();
        $this->assertSame($this->admin->id, $registro->user_id);
        $this->assertSame($remate->folio, $registro->detalle['folio']);
        $this->assertSame($remate->titulo, $registro->detalle['titulo']);
        $this->assertSame($archivo, $registro->detalle['respaldo']);
        $this->assertNotNull($registro->created_at);

        // Fuera del sitio público y del panel.
        $this->get(route('remates.show', $remate->slug))->assertNotFound();
        $this->get('/')->assertOk()->assertDontSee($remate->folio)->assertSee($otro->lotes()->first()->direccion);
        $this->actingAs($this->admin)->get('/admin/subastas')->assertOk()->assertDontSee($remate->folio)->assertSee($otro->folio);
        $this->actingAs($this->admin)->get(route('admin.remates.show', $remate->id))->assertNotFound();
    }

    public function test_el_editor_y_el_martillero_reciben_403_y_no_ven_el_boton(): void
    {
        $remate = $this->rematePublicado();

        foreach ([$this->editor, $this->martillero] as $user) {
            $this->actingAs($user)->delete(route('admin.remates.destroy', $remate), ['folio' => $remate->folio])->assertForbidden();
            $this->actingAs($user)->get(route('admin.remates.show', $remate))->assertOk()->assertDontSee('Borrar remate');
        }
        $this->assertNotNull($remate->fresh());
        $this->assertSame([], Storage::disk('local')->allFiles('respaldos'));
        $this->assertSame(0, AccessLog::where('evento', BorrarRemate::EVENTO)->count());
    }

    public function test_un_folio_mal_escrito_no_borra_nada(): void
    {
        $remate = $this->rematePublicado();
        $this->postorHabilitado($remate);

        foreach (['', strtolower($remate->folio), $remate->folio . '1', 'R-2026-999'] as $folio) {
            $this->actingAs($this->admin)->delete(route('admin.remates.destroy', $remate), ['folio' => $folio])
                ->assertRedirect(route('admin.remates.show', $remate))
                ->assertSessionHas('error', "El folio no coincide. Para borrar, escribe exactamente {$remate->folio}.");
        }

        $this->assertNotNull($remate->fresh());
        $this->assertSame(1, $remate->lotes()->count());
        $this->assertSame(1, $remate->garantias()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('respaldos'));
        $this->assertSame(0, AccessLog::where('evento', BorrarRemate::EVENTO)->count());
    }

    public function test_un_remate_en_vivo_no_se_puede_borrar(): void
    {
        $remate = $this->rematePublicado();
        $sinPujas = $this->rematePublicado('dos');
        $lote = $remate->lotes()->sole();
        $ana = $this->postorHabilitado($remate);
        CarbonImmutable::setTestNow($remate->inicio_en->addMinutes(2));
        $this->actingAs($ana)->postJson("/remates/{$remate->slug}/lotes/{$lote->id}/pujas", ['monto' => 120000000])->assertCreated();

        $this->actingAs($this->admin)->get(route('admin.remates.show', $remate))->assertOk()->assertDontSee('Borrar remate');
        $this->actingAs($this->admin)->delete(route('admin.remates.destroy', $remate), ['folio' => $remate->folio])
            ->assertSessionHas('error', fn (string $e) => str_contains($e, 'está en vivo'));

        $this->assertNotNull($remate->fresh());
        $this->assertSame(1, Puja::count());
        $this->assertSame([], Storage::disk('local')->allFiles('respaldos'));

        // Ya abierto aunque nadie haya pujado: también es en vivo.
        $this->assertSame(0, $sinPujas->lotes()->sole()->total_pujas);
        $this->actingAs($this->admin)->delete(route('admin.remates.destroy', $sinPujas), ['folio' => $sinPujas->folio])->assertSessionHas('error');
        $this->assertNotNull($sinPujas->fresh());
    }

    public function test_se_borra_en_borrador_publicado_y_cancelado(): void
    {
        $borrador = $this->remate('borrador', 'borrador');
        $publicado = $this->rematePublicado('publicado');
        $cancelado = $this->rematePublicado('cancelado');
        $this->actingAs($this->admin)->post(route('admin.remates.cancelar', $cancelado), ['motivo' => 'Retiro'])->assertSessionHas('estado');

        foreach ([$borrador, $publicado, $cancelado] as $remate) {
            $this->actingAs($this->admin)->get(route('admin.remates.show', $remate))->assertOk()->assertSee('Borrar remate');
            $this->actingAs($this->admin)->delete(route('admin.remates.destroy', $remate), ['folio' => $remate->folio])
                ->assertRedirect(route('admin.subastas'))->assertSessionHas('estado');
            $this->assertNull($remate->fresh(), $remate->folio);
        }
        $this->assertSame(3, AccessLog::where('evento', BorrarRemate::EVENTO)->count());
        $this->assertCount(3, Storage::disk('local')->allFiles('respaldos'));
    }

    public function test_borrar_el_original_deja_el_remate_republicado_sin_enlace_y_con_sus_archivos_compartidos(): void
    {
        $remate = $this->rematePublicado();
        $lote = $remate->lotes()->sole();
        $this->actingAs($this->admin)->post(route('admin.lotes.imagenes.store', [$remate, $lote]), ['imagenes' => [UploadedFile::fake()->image('foto.jpg', 800, 600)]]);
        $foto = $lote->imagenes()->sole()->ruta;
        CarbonImmutable::setTestNow($lote->cierra_en->addMinute());
        app(Liquidador::class)->liquidarVencidos($remate);
        $this->actingAs($this->admin)->post(route('admin.remates.republicar', $remate))->assertSessionHas('estado');
        $nuevo = Remate::where('remate_origen_id', $remate->id)->sole();

        $this->actingAs($this->admin)->get(route('admin.remates.show', $remate))->assertSee("{$nuevo->folio} se mantiene");
        $this->actingAs($this->admin)->delete(route('admin.remates.destroy', $remate), ['folio' => $remate->folio])->assertSessionHas('estado');

        $nuevo->refresh();
        $this->assertNull($nuevo->remate_origen_id);
        $this->assertNull($nuevo->lotes()->sole()->lote_origen_id);
        // La foto la sigue usando el remate nuevo: no se borra del disco.
        $this->assertSame($foto, $nuevo->lotes()->sole()->imagenes()->sole()->ruta);
        Storage::disk('public')->assertExists($foto);
    }

    public function test_una_habilitacion_unica_constituida_desde_el_remate_impide_borrarlo(): void
    {
        $remate = $this->rematePublicado();
        $user = $this->postorHabilitado($remate);
        Garantia::where('remate_id', $remate->id)->delete();
        Garantia::habilitacionUnica($remate, $user, 5000000)->forceFill(['estado' => Garantia::ESTADO_APROBADA])->save();

        $this->actingAs($this->admin)->get(route('admin.remates.show', $remate))->assertSee('habilitación única');
        $this->actingAs($this->admin)->delete(route('admin.remates.destroy', $remate), ['folio' => $remate->folio])
            ->assertSessionHas('error', fn (string $e) => str_contains($e, 'habilitación única'));
        $this->assertNotNull($remate->fresh());
        $this->assertSame([], Storage::disk('local')->allFiles('respaldos'));
    }

    public function test_un_remate_de_prueba_se_borra_con_sus_postores_por_las_dos_vias(): void
    {
        // Vía nueva: borra también los postores @demo.colliers.test.
        $this->actingAs($this->admin)->post(route('admin.remates.crear-prueba'), ['lotes' => 2, 'postores' => 2]);
        $prueba = Remate::where('es_demostracion', true)->sole();
        $real = $this->postorHabilitado($this->rematePublicado());
        $this->assertSame(2, User::where('email', 'like', '%@demo.colliers.test')->count());

        $this->actingAs($this->admin)->delete(route('admin.remates.destroy', $prueba), ['folio' => $prueba->folio])
            ->assertRedirect(route('admin.subastas'))->assertSessionHas('estado');
        $this->assertNull($prueba->fresh());
        $this->assertSame(0, User::where('email', 'like', '%@demo.colliers.test')->count());
        $this->assertNotNull($real->fresh());
        $this->assertSame(2, AccessLog::where('evento', BorrarRemate::EVENTO)->sole()->detalle['conteos']['postores_de_prueba']);

        // Vía de siempre («Borrar subasta de prueba»): igual que antes, sin respaldo.
        $this->actingAs($this->admin)->post(route('admin.remates.crear-prueba'), ['lotes' => 1, 'postores' => 2]);
        $otra = Remate::where('es_demostracion', true)->sole();
        $this->actingAs($this->admin)->delete(route('admin.remates.borrar-prueba', $otra))
            ->assertRedirect(route('admin.subastas'))->assertSessionHas('estado', "Subasta de prueba {$otra->folio} borrada con sus postores.");
        $this->assertNull($otra->fresh());
        $this->assertSame(0, User::where('email', 'like', '%@demo.colliers.test')->count());
        $this->assertFileDoesNotExist("{$this->carpeta}/{$otra->slug}.json");
        $this->assertCount(1, Storage::disk('local')->allFiles('respaldos'));
    }

    private function rematePublicado(string $sufijo = ''): Remate
    {
        return $this->remate('publicar', $sufijo);
    }

    private function remate(string $accion, string $sufijo = ''): Remate
    {
        $this->actingAs($this->admin)->post('/admin/subastas', [
            'accion' => $accion,
            'direccion' => 'Av. Providencia 2410' . ($sufijo ? " {$sufijo}" : ''), 'comuna' => 'Providencia', 'region' => 'Región Metropolitana',
            'tipo_propiedad' => 'Departamento', 'superficie_util' => '82,5', 'ocupacion' => 'Desocupada', 'precio_base' => '120.000.000',
            'incremento_minimo' => '', 'porcentaje_garantia' => '', 'inicio_en' => '2026-09-25T12:00', 'duracion_minutos' => '30',
            'cierre_garantias_en' => '', 'martillero_id' => $this->martillero->id, 'youtube_video_id' => 'jfKfPfyJRdk',
        ])->assertSessionHasNoErrors();

        return Remate::latest('id')->firstOrFail();
    }

    private function postorHabilitado(Remate $remate, string $nombre = 'Postor'): User
    {
        static $n = 0;
        $n++;
        $user = User::create(['name' => $nombre, 'email' => "b{$n}@correo.test", 'password' => 'x-clave-larga-1', 'rol' => User::ROL_POSTOR, 'estado' => User::ESTADO_ACTIVO]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $cuerpo = (string) (41000000 + $n);
        Postor::create(['user_id' => $user->id, 'nombres' => $nombre, 'apellidos' => 'Prueba', 'rut' => $cuerpo . Rut::digitoVerificador($cuerpo)])
            ->forceFill(['estado' => Postor::ESTADO_APROBADO])->save();
        Garantia::paraRemate($remate, $user)->forceFill(['estado' => Garantia::ESTADO_APROBADA])->save();

        return $user;
    }
}
