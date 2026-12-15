<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Valor de la UF desde fuentes públicas, en el orden de `colliers.uf.fuentes` (09/12).
 *
 * - `cmf`: API de la Comisión para el Mercado Financiero (api.cmfchile.cl). Necesita CMF_API_KEY (gratuita). Devuelve
 *   `{"UFs":[{"Valor":"39.643,59","Fecha":"2026-12-09"}]}`, con el valor en formato chileno.
 * - `sii`: página anual del Servicio de Impuestos Internos, sin key (15/12). Es HTML: se lee el día de hoy en la tabla del mes.
 * - `mindicador`: mindicador.cl, sin key. No responde desde el servidor de producción (curl 28), por eso va última.
 *
 * Cada fuente tiene timeout corto y un reintento; si falla se pasa a la siguiente. La UF es solo referencia visual.
 */
class FuentesUf
{
    public const URL_CMF = 'https://api.cmfchile.cl/api-sbifv3/recursos_api/uf';

    /** Una página por año; trae la UF publicada hasta el día 9 del mes siguiente. */
    public const URL_SII = 'https://www.sii.cl/valores_y_fechas/uf/uf%d.htm';

    public const URL_MINDICADOR = 'https://mindicador.cl/api/uf';

    public const DISPONIBLES = ['cmf', 'sii', 'mindicador'];

    private const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    /** @var array<string, string> Por qué falló cada fuente consultada. */
    public array $errores = [];

    /**
     * @return array{valor: float, fecha: string, fuente: string}
     *
     * @throws RuntimeException si ninguna fuente respondió
     */
    public function obtener(): array
    {
        $this->errores = [];
        $fuentes = array_values(array_intersect((array) config('colliers.uf.fuentes'), self::DISPONIBLES));
        if ($fuentes === []) {
            $fuentes = self::DISPONIBLES;
        }
        foreach ($fuentes as $fuente) {
            if ($fuente === 'cmf' && blank(config('colliers.uf.cmf_api_key'))) {
                $this->errores['cmf'] = 'sin CMF_API_KEY en el .env';

                continue;
            }
            try {
                [$valor, $fecha] = match ($fuente) {
                    'cmf' => $this->cmf(),
                    'sii' => $this->sii(),
                    'mindicador' => $this->mindicador(),
                };
                if ($valor < 1000 || $valor > 1_000_000) {
                    throw new RuntimeException("valor fuera de rango ({$valor})");
                }

                return ['valor' => $valor, 'fecha' => $fecha, 'fuente' => $fuente];
            } catch (Throwable $e) {
                $this->errores[$fuente] = mb_substr($this->sinClave($e->getMessage()), 0, 300);
            }
        }

        throw new RuntimeException('Ninguna fuente de UF respondió: ' . collect($this->errores)->map(fn ($e, $f) => "{$f}: {$e}")->join(' · '));
    }

    /** @return array{0: float, 1: string} */
    private function cmf(): array
    {
        $datos = $this->http()->get(self::URL_CMF, ['apikey' => config('colliers.uf.cmf_api_key'), 'formato' => 'json'])->throw()->json();
        $fila = $datos['UFs'][0] ?? null;
        if (! is_array($fila) || ! isset($fila['Valor'], $fila['Fecha'])) {
            throw new RuntimeException('respuesta inesperada de la CMF' . (isset($datos['Mensaje']) ? ': ' . $datos['Mensaje'] : ''));
        }

        return [$this->desdeFormatoChileno((string) $fila['Valor']), CarbonImmutable::parse((string) $fila['Fecha'], 'America/Santiago')->toDateString()];
    }

    /**
     * Cada mes es un `<div id='mes_diciembre'>` con pares `<th><strong>15</strong></th><td>41.550,02</td>`. Solo vale el
     * día de hoy: si no está publicado es un fallo, nunca se toma el valor de otro día.
     *
     * @return array{0: float, 1: string}
     */
    private function sii(): array
    {
        $hoy = CarbonImmutable::now('America/Santiago');
        $html = $this->http()->accept('text/html')->get(sprintf(self::URL_SII, $hoy->year))->throw()->body();

        $mes = self::MESES[$hoy->month - 1];
        if (! preg_match('/id=["\']mes_' . $mes . '["\'].*?<\/table>/is', $html, $tabla)) {
            throw new RuntimeException("la página del SII no trae la tabla de {$mes} de {$hoy->year}");
        }
        $celda = '/<th[^>]*>\s*(?:<strong>)?\s*' . $hoy->day . '\s*(?:<\/strong>)?\s*<\/th>\s*<td[^>]*>\s*(\d{1,3}(?:\.\d{3})*,\d{2})\s*<\/td>/i';
        if (! preg_match($celda, $tabla[0], $dia)) {
            throw new RuntimeException("el SII no publica la UF del {$hoy->toDateString()}");
        }

        return [$this->desdeFormatoChileno($dia[1]), $hoy->toDateString()];
    }

    /** @return array{0: float, 1: string} */
    private function mindicador(): array
    {
        $respuesta = $this->http()->get(self::URL_MINDICADOR)->throw();
        $valor = $respuesta->json('serie.0.valor');
        $fecha = $respuesta->json('serie.0.fecha');
        if (! is_numeric($valor) || ! is_string($fecha)) {
            throw new RuntimeException('respuesta inesperada de mindicador.cl');
        }

        return [(float) $valor, CarbonImmutable::parse($fecha)->setTimezone('America/Santiago')->toDateString()];
    }

    /** «39.643,59» → 39643.59 */
    private function desdeFormatoChileno(string $valor): float
    {
        return (float) str_replace(['.', ','], ['', '.'], $valor);
    }

    /** Los errores de conexión traen la URL completa, con la key de la CMF: el mensaje va al panel, al log y a la base. */
    private function sinClave(string $mensaje): string
    {
        return preg_replace('/(apikey=)[^&\s"\']+/i', '$1***', $mensaje) ?? '';
    }

    private function http(): \Illuminate\Http\Client\PendingRequest
    {
        $timeout = max(2, (int) config('colliers.uf.timeout', 6));

        // Un reintento a los 500 ms (también ante timeout de conexión); errores 4xx no se reintentan.
        return Http::acceptJson()->connectTimeout($timeout)->timeout($timeout)
            ->retry(2, 500, fn (Throwable $e) => ! ($e instanceof \Illuminate\Http\Client\RequestException && $e->response->clientError()), throw: true);
    }
}
