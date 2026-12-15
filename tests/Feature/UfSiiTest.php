<?php

namespace Tests\Feature;

use App\Models\Configuracion;
use App\Models\UfFallo;
use App\Support\FuentesUf;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Peticion;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** El SII como fuente de la UF sin clave (15/12): CMF → SII → mindicador.cl. Nada de esto sale a internet. */
class UfSiiTest extends TestCase
{
    use RefreshDatabase;

    private const SII_2026 = 'www.sii.cl/valores_y_fechas/uf/uf2026.htm';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->hoy('2026-12-15 12:00');
        config(['colliers.uf.cmf_api_key' => null, 'colliers.uf.fuentes' => ['cmf', 'sii', 'mindicador']]);
        Configuracion::sembrarDefectos();
        Configuracion::guardar('uf_valor', '41000.00');
        Configuracion::guardar('uf_fecha', '2026-12-10');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function hoy(string $santiago): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($santiago, 'America/Santiago'));
    }

    /**
     * Página con la estructura real del SII (revisada el 15/12): BOM, meses del último al primero, tres columnas de días,
     * celdas vacías al final y, abajo, la tabla anual de exportación.
     *
     * @param  array<string, array<int, string>>  $meses
     */
    private function pagina(array $meses): string
    {
        $html = "\u{FEFF}<!doctype html>\n<html lang=\"es\"><body><h2 class=\"title\">UF</h2>\n<select><option value='12'>Diciembre</option></select>\n";
        foreach ($meses as $mes => $dias) {
            $html .= "<div class='meses' id='mes_{$mes}'>\n<div class='table-responsive'>\n<table class='table table-hover table-bordered'>\n<tbody>\n"
                . "   <tr>\n      <th colspan='6'><h2>" . ucfirst($mes) . "</h2></th>\n   </tr>\n";
            for ($fila = 1; $fila <= 11; $fila++) {
                $html .= "<tr>\n";
                foreach ([$fila, $fila + 10, $fila + 20] as $i => $dia) {
                    $existe = isset($dias[$dia]) && ($fila <= 10 || $i === 2);
                    $html .= "<th width='40'>" . ($existe ? "<strong>{$dia}</strong>" : '') . "</th>\n<td width='200'>" . ($existe ? $dias[$dia] : '') . "</td>\n";
                }
                $html .= "</tr>\n";
            }
            $html .= "</tbody>\n</table>\n</div>\n<br><br><br>\n</div>\n";
        }

        return $html . "<div class='meses' id='mes_all'><table id=\"table_export\"><tr>\n   <th style='text-align:center;'>15</th>\n   <td style='text-align:right;'>11.111,11</td>\n</tr></table></div></body></html>";
    }

    private function paginaDiciembre(): string
    {
        return $this->pagina([
            'diciembre' => [1 => '41.446,78', 5 => '41.474,35', 14 => '41.542,00', 15 => '41.550,02', 16 => '41.558,04', 25 => '41.630,28', 31 => '41.678,50'],
            'noviembre' => [1 => '41.252,94', 15 => '41.327,50', 30 => '41.439,89'],
        ]);
    }

    public function test_el_orden_por_defecto_es_cmf_sii_mindicador(): void
    {
        $this->assertSame(['cmf', 'sii', 'mindicador'], FuentesUf::DISPONIBLES);
        $this->assertStringContainsString("env('COLLIERS_UF_FUENTES', 'cmf,sii,mindicador')", file_get_contents(config_path('colliers.php')));
    }

    public function test_sin_key_de_la_cmf_usa_el_sii_y_no_consulta_las_demas(): void
    {
        Http::fake([self::SII_2026 => Http::response($this->paginaDiciembre(), 200, ['Content-Type' => 'text/html'])]);

        $this->artisan('colliers:actualizar-uf --forzar')->expectsOutputToContain('sin CMF_API_KEY')
            ->expectsOutputToContain('UF del 2026-12-15: $41.550,02 (fuente: sii)')->assertSuccessful();

        $this->assertSame(41550.02, (float) Configuracion::valor('uf_valor'));
        $this->assertSame('2026-12-15', Configuracion::valor('uf_fecha'));
        $this->assertSame(0, UfFallo::count());
        Http::assertSentCount(1);
        Http::assertSent(fn (Peticion $r) => $r->url() === 'https://www.sii.cl/valores_y_fechas/uf/uf2026.htm');
    }

    public function test_con_key_la_cmf_va_primero_y_si_cae_sigue_el_sii(): void
    {
        config(['colliers.uf.cmf_api_key' => 'clave-cmf']);
        $cmfCaida = false;
        Http::fake([
            'api.cmfchile.cl/*' => function () use (&$cmfCaida) {
                return $cmfCaida ? Http::response('caída', 503) : Http::response(['UFs' => [['Valor' => '41.550,02', 'Fecha' => '2026-12-15']]]);
            },
            self::SII_2026 => Http::response($this->paginaDiciembre()),
        ]);
        $this->artisan('colliers:actualizar-uf --forzar')->expectsOutputToContain('fuente: cmf')->assertSuccessful();
        Http::assertNotSent(fn (Peticion $r) => str_contains($r->url(), 'sii.cl'));

        $cmfCaida = true;
        $this->artisan('colliers:actualizar-uf --forzar')->expectsOutputToContain('fuente: sii')->assertSuccessful();
    }

    /** @return array<string, array{0: string, 1: string, 2: float, 3: string}> */
    public static function dias(): array
    {
        return [
            'un dígito: el 1 no se confunde con 11 ni 31' => ['2026-12-01 09:00', '2026-12-01', 41446.78, 'uf2026'],
            'el 5 no se confunde con 15 ni 25' => ['2026-12-05 09:00', '2026-12-05', 41474.35, 'uf2026'],
            'mismo día de otro mes' => ['2026-11-15 09:00', '2026-11-15', 41327.50, 'uf2026'],
            'noche de Santiago, ya 16 en UTC' => ['2026-12-15 22:30', '2026-12-15', 41550.02, 'uf2026'],
            'fin de año en Santiago, ya 2027 en UTC' => ['2026-12-31 22:30', '2026-12-31', 41678.50, 'uf2026'],
            'año nuevo' => ['2027-01-01 00:30', '2027-01-01', 41686.54, 'uf2027'],
        ];
    }

    #[DataProvider('dias')]
    public function test_toma_el_dia_de_hoy_en_santiago(string $ahora, string $fecha, float $valor, string $pagina): void
    {
        $this->hoy($ahora);
        Http::fake([
            self::SII_2026 => Http::response($this->paginaDiciembre()),
            'www.sii.cl/valores_y_fechas/uf/uf2027.htm' => Http::response($this->pagina(['enero' => [1 => '41.686,54', 9 => '41.750,91']])),
        ]);
        $this->artisan('colliers:actualizar-uf --forzar')->expectsOutputToContain('fuente: sii')->assertSuccessful();
        $this->assertSame($valor, (float) Configuracion::valor('uf_valor'));
        $this->assertSame($fecha, Configuracion::valor('uf_fecha'));
        Http::assertSent(fn (Peticion $r) => str_ends_with($r->url(), "{$pagina}.htm"));
    }

    public function test_si_el_sii_no_sirve_sigue_mindicador(): void
    {
        $respuesta = null;
        Http::fake([
            self::SII_2026 => function () use (&$respuesta) {
                return $respuesta;
            },
            'mindicador.cl/*' => Http::response(['serie' => [['fecha' => '2026-12-15T03:00:00.000Z', 'valor' => 41550.02]]]),
        ]);
        $casos = [
            'no publica la UF del 2026-12-15' => $this->pagina(['diciembre' => [14 => '41.542,00', 16 => '41.558,04']]),
            'no trae la tabla de diciembre de 2026' => $this->pagina(['noviembre' => [15 => '41.327,50']]),
            'sii sin respuesta: la página del SII no trae' => '<html><body>Sitio en mantención</body></html>',
            'valor fuera de rango' => $this->pagina(['diciembre' => [15 => '1,00']]),
        ];
        foreach ($casos as $motivo => $html) {
            $respuesta = Http::response($html);
            $this->artisan('colliers:actualizar-uf --forzar')->expectsOutputToContain($motivo)
                ->expectsOutputToContain('fuente: mindicador')->assertSuccessful();
        }
    }

    public function test_si_fallan_todas_queda_en_uf_fallos_con_el_motivo_del_sii(): void
    {
        $intentos = 0;
        Http::fake([
            self::SII_2026 => function (Peticion $r) use (&$intentos) {
                $intentos++;

                return Http::failedConnection('cURL error 28: Operation timed out')($r);
            },
            'mindicador.cl/*' => Http::response('caído', 503),
        ]);
        $this->artisan('colliers:actualizar-uf')->expectsOutputToContain('Ninguna fuente de UF respondió')->assertFailed();

        $fallo = UfFallo::sole();
        $this->assertSame(['cmf', 'mindicador', 'sii'], collect($fallo->fuentes)->keys()->sort()->values()->all());
        $this->assertStringContainsString('cURL error 28', $fallo->fuentes['sii']);
        $this->assertSame(2, $intentos, 'un reintento, como las demás fuentes');
        $this->assertSame(41000.0, (float) Configuracion::valor('uf_valor'), 'se mantiene el último valor');
        $this->assertSame('2026-12-10', Configuracion::valor('uf_fecha'));
    }

    public function test_el_diagnostico_no_pide_la_key_de_la_cmf_si_esta_el_sii(): void
    {
        $this->artisan('colliers:diagnostico')->expectsOutputToContain('automática (cmf, sii, mindicador)')->doesntExpectOutputToContain('CMF_API_KEY');

        config(['colliers.uf.fuentes' => ['cmf', 'mindicador']]);
        $this->artisan('colliers:diagnostico')->expectsOutputToContain('CMF_API_KEY');
    }
}
