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
 * - `mindicador`: mindicador.cl, sin key. No responde desde el servidor de producción (curl 28), por eso va segunda.
 *
 * Cada fuente tiene timeout corto y un reintento; si falla se pasa a la siguiente. La UF es solo referencia visual.
 */
class FuentesUf
{
    public const URL_CMF = 'https://api.cmfchile.cl/api-sbifv3/recursos_api/uf';

    public const URL_MINDICADOR = 'https://mindicador.cl/api/uf';

    public const DISPONIBLES = ['cmf', 'mindicador'];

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
                [$valor, $fecha] = $fuente === 'cmf' ? $this->cmf() : $this->mindicador();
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
        // Formato chileno: «39.643,59» → 39643.59
        $valor = (float) str_replace(['.', ','], ['', '.'], (string) $fila['Valor']);

        return [$valor, CarbonImmutable::parse((string) $fila['Fecha'], 'America/Santiago')->toDateString()];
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
