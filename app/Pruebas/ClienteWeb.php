<?php

namespace App\Pruebas;

use Illuminate\Http\Client\Response;

/**
 * Navegador mínimo de UN postor de prueba: guarda sus cookies y su token CSRF entre peticiones.
 *
 * Las cookies se manejan a mano (cabecera Cookie / Set-Cookie) y las redirecciones no se siguen solas: así el
 * comportamiento es el mismo con Http::pool real (curl_multi) y con Http::fake en las pruebas automáticas.
 */
class ClienteWeb
{
    /** @var array<string, string> */
    private array $cookies = [];

    public ?string $csrf = null;

    /** Alias con que lo ve el remate («Postor #N»), según las respuestas de sus pujas. */
    public ?string $alias = null;

    public bool $conectado = false;

    public function __construct(
        public readonly int $numero,
        public readonly int $userId,
        public readonly string $email,
        public readonly string $clave,
    ) {}

    /** @return array<string, string> */
    public function cabeceras(array $extra = []): array
    {
        $cabeceras = ['User-Agent' => EjecutorPrueba::USER_AGENT] + $extra;
        if ($this->cookies !== []) {
            $cabeceras['Cookie'] = implode('; ', array_map(fn ($n, $v) => "{$n}={$v}", array_keys($this->cookies), $this->cookies));
        }

        return $cabeceras;
    }

    /** Toma las cookies que fijó (o borró) la respuesta. */
    public function absorber(Response $respuesta): void
    {
        $lineas = [];
        foreach ($respuesta->headers() as $cabecera => $valores) {
            if (strtolower((string) $cabecera) === 'set-cookie') {
                $lineas = [...$lineas, ...(array) $valores];
            }
        }
        foreach ($lineas as $linea) {
            $partes = explode(';', (string) $linea);
            [$nombre, $valor] = array_pad(explode('=', trim($partes[0]), 2), 2, '');
            if ($nombre === '') {
                continue;
            }
            $borrar = $valor === '' || $valor === 'deleted';
            foreach (array_slice($partes, 1) as $atributo) {
                [$clave, $dato] = array_pad(explode('=', trim($atributo), 2), 2, '');
                if (strtolower($clave) === 'max-age' && (int) $dato <= 0) {
                    $borrar = true;
                }
                if (strtolower($clave) === 'expires' && ($t = strtotime($dato)) !== false && $t < time() - 60) {
                    $borrar = true;
                }
            }
            if ($borrar) {
                unset($this->cookies[$nombre]);
            } else {
                $this->cookies[$nombre] = $valor;
            }
        }
    }

    /** Token CSRF de una página (meta csrf-token o campo _token). */
    public function leerCsrf(string $html): ?string
    {
        if (preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/i', $html, $m)
            || preg_match('/name="_token"\s+value="([^"]+)"/i', $html, $m)) {
            $this->csrf = html_entity_decode($m[1]);
        }

        return $this->csrf;
    }
}
