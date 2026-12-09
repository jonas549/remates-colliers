<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fuera de producción (sandbox con APP_ENV=staging, local) ningún buscador indexa el sitio: el sandbox tiene datos de
 * prueba y es de acceso libre (la clave de acceso se quitó el 21/09, a pedido de Jonas). En producción no se toca:
 * los remates son públicos.
 */
class NoIndexar
{
    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);
        // También en producción, las páginas de un remate de prueba (09/12): solo se llega con el enlace directo.
        $remate = $request->route()?->parameter('remate');
        if (! app()->isProduction() || ($remate instanceof \App\Models\Remate && $remate->es_demostracion)) {
            $respuesta->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $respuesta;
    }
}
