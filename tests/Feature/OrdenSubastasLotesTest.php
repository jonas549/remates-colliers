<?php

namespace Tests\Feature;

use App\Models\Adjudicacion;
use App\Models\Configuracion;
use App\Models\Garantia;
use App\Models\Lote;
use App\Models\Postor;
use App\Models\Remate;
use App\Models\User;
use App\Support\Rut;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Observación de TI (12/2026): que se entienda qué lotes pertenecen a cada subasta, en el panel (A) y en el sitio público (B). */
class OrdenSubastasLotesTest extends TestCase
{
    use RefreshDatabase;

    private string $carpeta;

    private User $admin;

    private User $martillero;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-20 15:00:00', 'UTC'));
        $this->carpeta = storage_path('framework/testing/orden-' . getmypid());
        config(['colliers.tiempo_real.carpeta' => $this->carpeta]);
        $this->app->forgetInstance(\App\Subastas\Difusion\Emisor::class);
        Configuracion::sembrarDefectos();
        $this->admin = User::create(['name' => 'Carolina Méndez', 'email' => 'admin@colliers.test', 'password' => 'x-clave-larga-1', 'rol' => User::ROL_ADMIN, 'estado' => User::ESTADO_ACTIVO]);
        $this->martillero = User::create(['name' => 'M. Ossandón', 'email' => 'm@colliers.test', 'password' => 'x-clave-larga-1', 'rol' => User::ROL_MARTILLERO, 'estado' => User::ESTADO_ACTIVO]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Remate con N lotes de 30 min y 5 de pausa. Se crean en orden inverso: el orden lo manda el campo `orden`, no el id. */
    private function remate(string $slug, int $lotes, string $estado = Remate::ESTADO_PUBLICADO, int $minutos = 1440): Remate
    {
        $remate = Remate::create([
            'folio' => 'R-' . strtoupper($slug), 'slug' => $slug, 'titulo' => "Cartera {$slug}", 'estado' => $estado,
            'inicio_en' => CarbonImmutable::now('UTC')->addMinutes($minutos), 'martillero_id' => $this->martillero->id,
            'duracion_lote_segundos' => 1800, 'pausa_entre_lotes_segundos' => 300,
        ]);
        foreach (range($lotes, 1) as $n) {
            Lote::create([
                'remate_id' => $remate->id, 'orden' => $n, 'titulo' => "Lote {$n}", 'direccion' => "Calle {$slug} {$n}00", 'comuna' => 'Ñuñoa',
                'region' => 'Región Metropolitana', 'tipo_propiedad' => $n === 2 ? 'Oficina' : 'Departamento', 'precio_base' => $n * 10000000,
            ]);
        }
        $remate->programarLotes();

        return $remate;
    }

    private function postor(): User
    {
        $user = User::create(['name' => 'Postor Uno', 'email' => 'p1@correo.test', 'password' => 'x-clave-larga-1', 'rol' => User::ROL_POSTOR, 'estado' => User::ESTADO_ACTIVO]);
        $user->forceFill(['email_verified_at' => now()])->save();
        Postor::create(['user_id' => $user->id, 'nombres' => 'Postor', 'apellidos' => 'Uno', 'rut' => '70000001' . Rut::digitoVerificador('70000001')])
            ->forceFill(['estado' => Postor::ESTADO_APROBADO])->save();

        return $user->fresh();
    }

    // ── A · Panel ─────────────────────────────────────────────────────────────

    public function test_el_listado_del_panel_trae_los_lotes_de_cada_subasta_en_su_orden(): void
    {
        $tres = $this->remate('tres', 3);
        $uno = $this->remate('uno', 1);

        $this->actingAs($this->admin)->get('/admin/subastas')->assertOk()
            ->assertSee('Lotes de la subasta')
            ->assertViewHas('subastas', function (array $subastas) use ($tres, $uno) {
                $porId = collect($subastas)->keyBy('id');
                $lotes = $porId[$tres->id]['lotesDetalle'];
                $this->assertSame(['1 de 3', '2 de 3', '3 de 3'], array_column($lotes, 'posicion'));
                $this->assertSame(['Calle tres 100', 'Calle tres 200', 'Calle tres 300'], array_column($lotes, 'direccion'));
                $this->assertSame(['$10.000.000', '$20.000.000', '$30.000.000'], array_column($lotes, 'base'));
                $this->assertSame(['Programado', 'Programado', 'Programado'], array_column($lotes, 'estado'));
                $this->assertSame('Oficina · Ñuñoa', $lotes[1]['detalle']);
                $this->assertSame($tres->lotes()->get()->map(fn (Lote $l) => route('admin.lotes.edit', [$tres, $l]))->all(), array_column($lotes, 'ficha'));

                // Un solo lote: se muestra igual.
                $this->assertSame(['1 de 1'], array_column($porId[$uno->id]['lotesDetalle'], 'posicion'));

                return true;
            });
        // El enlace del listado abre la ficha.
        $this->get(route('admin.lotes.edit', [$tres, $tres->lotes()->first()]))->assertOk();
    }

    public function test_el_estado_del_lote_sigue_al_reloj_y_al_remate_cancelado(): void
    {
        // Comenzó hace 40 min: el lote 1 (30 min) ya venció y el 2 (abre a los 35) corre, aunque el motor aún no lo haya anotado.
        $vivo = $this->remate('vivo', 3, Remate::ESTADO_PUBLICADO, -40);
        $cancelado = $this->remate('cancelado', 2, Remate::ESTADO_CANCELADO);
        $cerrado = $this->remate('cerrado', 2, Remate::ESTADO_FINALIZADO, -600);
        $cerrado->lotes()->where('orden', 1)->update(['estado' => Lote::ESTADO_ADJUDICADO]);
        $cerrado->lotes()->where('orden', 2)->update(['estado' => Lote::ESTADO_DESIERTO]);

        $this->actingAs($this->admin)->get('/admin/subastas')->assertOk()
            ->assertViewHas('subastas', function (array $subastas) use ($vivo, $cancelado, $cerrado) {
                $estados = collect($subastas)->mapWithKeys(fn (array $s) => [$s['id'] => array_column($s['lotesDetalle'], 'estado')]);
                $this->assertSame(['Liquidando', 'Abierto', 'Programado'], $estados[$vivo->id]);
                $this->assertSame(['Cancelado', 'Cancelado'], $estados[$cancelado->id]);
                $this->assertSame(['Adjudicado', 'Desierto'], $estados[$cerrado->id]);

                return true;
            });
    }

    public function test_el_martillero_ve_los_lotes_sin_enlace_a_una_ficha_que_no_puede_abrir(): void
    {
        $remate = $this->remate('suyo', 2);

        $this->actingAs($this->martillero)->get('/admin/subastas')->assertOk()
            ->assertViewHas('subastas', fn (array $s) => array_column($s[0]['lotesDetalle'], 'ficha') === [null, null]);
        $this->get(route('admin.lotes.edit', [$remate, $remate->lotes()->first()]))->assertForbidden();
    }

    public function test_el_listado_del_panel_no_consulta_por_cada_subasta_ni_por_cada_lote(): void
    {
        $contar = function (): int {
            Configuracion::olvidar();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get('/admin/subastas')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->remate('base', 1);
        $contar(); // la primera petición crea la sesión
        $conUna = $contar();
        foreach (range(1, 6) as $n) {
            $this->remate("r{$n}", 4);
        }

        $this->assertSame($conUna, $contar(), 'El número de consultas no depende de cuántas subastas o lotes haya');
    }

    public function test_la_ficha_del_lote_dice_a_que_subasta_pertenece_con_enlace(): void
    {
        $remate = $this->remate('tres', 3);

        $this->actingAs($this->admin)->get(route('admin.lotes.edit', [$remate, $remate->lotes()->where('orden', 2)->first()]))->assertOk()
            ->assertSee('<a href="' . route('admin.remates.show', $remate) . '">Subasta R-TRES</a> · Lote 2 de 3', false);
        $uno = $this->remate('uno', 1);
        $this->get(route('admin.lotes.edit', [$uno, $uno->lotes()->first()]))->assertOk()->assertSee('Subasta R-UNO</a> · Lote 1 de 1', false);
        // Un lote que todavía no existe no tiene lugar en la subasta.
        $this->get(route('admin.lotes.create', $remate))->assertOk()->assertDontSee('admin-lote-indicador', false);
    }

    // ── B · Sitio público ─────────────────────────────────────────────────────

    public function test_la_ficha_publica_lista_los_lotes_de_la_subasta_en_orden_y_destaca_el_vigente(): void
    {
        $remate = $this->remate('tres', 3);
        $remate->lotes()->where('orden', 1)->update(['estado' => Lote::ESTADO_DESIERTO]);

        // 21/09 a las 15:00 UTC = 12:00 en Santiago; lotes de 30 min con 5 de pausa.
        $html = $this->get('/remates/tres')->assertOk()
            ->assertSee('Lotes de esta subasta')
            ->assertSeeInOrder(['Calle tres 100', 'Departamento · Ñuñoa', '$10.000.000', '21-09-2026, 12:30',
                'Calle tres 200', 'Oficina · Ñuñoa', '$20.000.000', '21-09-2026, 13:05',
                'Calle tres 300', 'Departamento · Ñuñoa', '$30.000.000', '21-09-2026, 13:40'])
            ->assertSee('Lote 2 de 3 de la <a href="#lotes-de-la-subasta">subasta R-TRES</a>', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, 'detalle-lotes__fila es-actual'));
        $this->assertStringContainsString('Calle tres 200', Str::between($html, 'detalle-lotes__fila es-actual', 'El lote que estás viendo'));

        $this->get('/en/remates/tres')->assertOk()->assertSee('Lots in this auction')->assertSee('Lot 2 of 3 in <a', false)->assertSee('The lot you are viewing');
    }

    public function test_con_un_solo_lote_la_ficha_publica_queda_como_el_diseno(): void
    {
        $this->remate('uno', 1);

        $this->get('/remates/uno')->assertOk()->assertDontSee('Lotes de esta subasta')->assertDontSee('lote-de-subasta', false);
    }

    public function test_el_recuadro_dice_que_el_precio_base_es_la_suma_de_los_lotes(): void
    {
        // Próximo, en vivo y cerrado: en los tres el recuadro muestra la suma (10 + 20 + 30 millones).
        $estados = ['proximo' => [Remate::ESTADO_PUBLICADO, 1440], 'vivo' => [Remate::ESTADO_PUBLICADO, -10], 'cerrado' => [Remate::ESTADO_FINALIZADO, -600]];
        foreach ($estados as $nombre => [$estado, $minutos]) {
            foreach ([3, 1] as $n) {
                $remate = $this->remate("{$nombre}{$n}", $n, $estado, $minutos);
                if ($nombre === 'cerrado') {
                    $remate->lotes()->update(['estado' => Lote::ESTADO_DESIERTO]);
                }
                [$suma, $es, $en] = $n === 3
                    ? ['$60.000.000', 'precio base de los 3 lotes', 'starting price of all 3 lots']
                    : ['$10.000.000', 'precio base', 'starting price'];
                foreach (['' => $es, '/en' => $en] as $idioma => $etiqueta) {
                    $monto = $idioma ? str_replace('.', ',', $suma) : $suma;
                    $html = $this->get("{$idioma}/remates/{$nombre}{$n}")->assertOk()->getContent();
                    $caja = Str::squish(strip_tags('<div ' . Str::before(Str::after($html, 'class="detalle-remate__cuerpo"'), 'class="recomendados"')));
                    $this->assertMatchesRegularExpression('/(^|[^\p{L}])' . $etiqueta . '\s*' . preg_quote($monto, '/') . '/iu', $caja, "{$nombre}, {$n} lote(s), {$idioma}");
                }
            }
        }
    }

    public function test_listado_destacado_login_y_recomendados_dicen_que_el_precio_base_es_la_suma(): void
    {
        $this->remate('tres', 3, minutos: 1440);
        $this->remate('uno', 1, minutos: 2880);

        foreach (['' => ['PRECIO BASE DE LOS 3 LOTES', 'Precio base de los 3 lotes', 'PRECIO BASE'], '/en' => ['STARTING PRICE OF ALL 3 LOTS', 'Starting price of all 3 lots', 'STARTING PRICE']] as $idioma => [$varios, $frase, $simple]) {
            // Tarjeta y tabla: el dato llega al navegador; con un lote no hay etiqueta propia y la vista usa la del diseño.
            $html = $this->get($idioma ?: '/')->assertOk()->assertViewHas('remates', function (array $remates) use ($varios, $frase) {
                $porId = collect($remates)->keyBy('id');
                $this->assertSame([60000000, $varios, $frase], [$porId['tres']['precio'], $porId['tres']['baseLotes'], $porId['tres']['lotes']['base']]);
                $this->assertSame([10000000, null, null], [$porId['uno']['precio'], $porId['uno']['baseLotes'], $porId['uno']['lotes']]);

                return true;
            })->getContent();
            $this->assertStringContainsString('x-text="l.lotes.base"', $html);
            $this->assertStringContainsString("listado__hero-dato-etiqueta\">{$varios}</div>", $html, 'Destacado de la portada');

            // Recomendados: en la ficha de uno se ofrece el otro.
            $this->assertStringContainsString("tarjeta__precio-etiqueta\">{$varios}</div>", $this->get("{$idioma}/remates/uno")->assertOk()->getContent());
            $this->assertStringContainsString("tarjeta__precio-etiqueta\">{$simple}</div>", $this->get("{$idioma}/remates/tres")->assertOk()->getContent());
            $this->assertStringContainsString("acceso__foto-dato-etiqueta\">{$varios}</div>", $this->get("{$idioma}/ingresar")->assertOk()->getContent());
        }
    }

    public function test_el_destacado_de_un_solo_lote_queda_como_el_diseno(): void
    {
        $this->remate('uno', 1);

        $this->get('/')->assertOk()->assertSee('listado__hero-dato-etiqueta">PRECIO BASE</div>', false)->assertDontSee('PRECIO BASE DE LOS');
        $this->get('/ingresar')->assertOk()->assertSee('acceso__foto-dato-etiqueta">PRECIO BASE</div>', false);
    }

    public function test_la_descripcion_al_compartir_dice_que_el_precio_base_es_la_suma(): void
    {
        $estados = ['proximo' => [Remate::ESTADO_PUBLICADO, 1440], 'vivo' => [Remate::ESTADO_PUBLICADO, -10], 'cerrado' => [Remate::ESTADO_FINALIZADO, -600]];
        foreach ($estados as $nombre => [$estado, $minutos]) {
            $this->remate("{$nombre}3", 3, $estado, $minutos);
            $this->remate("{$nombre}1", 1, $estado, $minutos);
            $inicio = $nombre === 'cerrado' ? [', precio', ', starting'] : ['. Precio', '. Starting'];
            foreach ([
                "/remates/{$nombre}3" => "{$inicio[0]} base de los 3 lotes $60.000.000.", "/remates/{$nombre}1" => "{$inicio[0]} base $10.000.000.",
                "/en/remates/{$nombre}3" => "{$inicio[1]} price of all 3 lots $60,000,000.", "/en/remates/{$nombre}1" => "{$inicio[1]} price $10,000,000.",
            ] as $ruta => $texto) {
                $html = $this->get($ruta)->assertOk()->getContent();
                foreach (['name="description"', 'property="og:description"'] as $meta) {
                    $this->assertStringContainsString($texto, Str::between($html, "<meta {$meta} content=\"", '">'), "{$ruta} {$meta}");
                }
            }
        }
    }

    public function test_la_tarjeta_del_listado_nombra_las_direcciones_de_los_lotes(): void
    {
        $this->remate('uno', 1);
        $this->remate('tres', 3);
        $this->remate('cinco', 5);

        $this->get('/')->assertOk()->assertSee('tarjeta__lotes', false)->assertViewHas('remates', function (array $remates) {
            $porId = collect($remates)->keyBy('id');
            $this->assertNull($porId['uno']['lotes']);
            $this->assertSame(['Calle tres 100', 'Calle tres 200', 'Calle tres 300'], array_column($porId['tres']['lotes']['visibles'], 'direccion'));
            $this->assertSame('', $porId['tres']['lotes']['mas']);
            $this->assertSame(['Calle cinco 100', 'Calle cinco 200', 'Calle cinco 300'], array_column($porId['cinco']['lotes']['visibles'], 'direccion'));
            $this->assertSame('y 2 más', $porId['cinco']['lotes']['mas']);
            // El buscador encuentra también las direcciones que la tarjeta no alcanza a mostrar.
            $this->assertStringContainsString('Calle cinco 500', $porId['cinco']['lotes']['todos']);

            return true;
        });
    }

    public function test_los_remates_de_prueba_siguen_fuera_del_listado_publico_y_del_panel(): void
    {
        $this->remate('real', 2);
        $this->remate('prueba', 3)->forceFill(['es_demostracion' => true])->save();

        $this->get('/')->assertOk()->assertDontSee('Calle prueba')->assertViewHas('remates', fn (array $r) => array_column($r, 'id') === ['real']);
        $this->actingAs($this->admin)->get('/admin/subastas')->assertOk()->assertDontSee('Calle prueba')
            ->assertViewHas('subastas', fn (array $s) => array_column($s, 'slug') === ['real']);
    }

    public function test_sala_y_mi_cuenta_dicen_de_que_subasta_es_el_lote(): void
    {
        $remate = $this->remate('tres', 3, Remate::ESTADO_PUBLICADO, -10);
        $postor = $this->postor();
        $garantia = Garantia::paraRemate($remate, $postor);
        $garantia->forceFill(['estado' => Garantia::ESTADO_APROBADA])->save();
        $enlace = '<a href="' . route('remates.show', 'tres') . '">subasta R-TRES</a>';

        $this->actingAs($postor)->get('/remates/tres/sala')->assertOk()->assertSee('<span x-text="etiquetaLote"></span> de la ' . $enlace, false);

        $lote = $remate->lotes()->first();
        $lote->forceFill(['estado' => Lote::ESTADO_ADJUDICADO, 'precio_actual' => 11000000, 'ganador_id' => $postor->id])->save();
        $puja = $lote->pujas()->forceCreate(['lote_id' => $lote->id, 'user_id' => $postor->id, 'monto' => 11000000, 'recibida_en' => now('UTC')]);
        Adjudicacion::create(['lote_id' => $lote->id, 'user_id' => $postor->id, 'puja_id' => $puja->id, 'monto' => 11000000, 'cerrado_en' => now('UTC'), 'motivo_cierre' => 'tiempo', 'estado' => Adjudicacion::ESTADO_ADJUDICADO]);

        $this->get('/mi-cuenta')->assertOk()->assertSee('Calle tres 100 · Lote 1 de 3 de la ' . $enlace, false);
    }
}
