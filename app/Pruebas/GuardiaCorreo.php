<?php

namespace App\Pruebas;

use App\Models\PruebaProduccion;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Throwable;

/**
 * Bloqueo de correos durante `colliers:prueba-produccion` (09/12).
 *
 * Mientras hay una prueba activa, todo correo con algún destinatario (to, cc o bcc) fuera del buzón de prueba se
 * ABORTA (devolver false en MessageSending cancela el envío en Laravel) y queda registrado en la fila de control y en
 * el log. Corre en todos los procesos: la web, la cola del cron y la terminal.
 *
 * Efecto buscado y conocido: durante la prueba (≈ duración + 15 min) tampoco salen los correos de usuarios reales
 * (por ejemplo el código de ingreso de un administrador). Quedan en el informe para reenviarlos si hiciera falta.
 * La prueba se apaga sola en `activa_hasta` aunque el comando se corte.
 */
class GuardiaCorreo
{
    public function handle(MessageSending $evento): ?bool
    {
        $prueba = PruebaProduccion::activa();
        if ($prueba === null) {
            return null;
        }

        $mensaje = $evento->message;
        $destinatarios = array_map(fn (Address $a) => $a->getAddress(),
            [...$mensaje->getTo(), ...$mensaje->getCc(), ...$mensaje->getBcc()]);
        $ajenos = array_values(array_filter($destinatarios, fn (string $d) => ! $prueba->permite($d)));
        if ($ajenos === [] && $destinatarios !== []) {
            return null;
        }

        try {
            $fila = $prueba->fresh();
            $bloqueados = $fila?->correos_bloqueados ?? [];
            $bloqueados[] = [
                'en' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
                'destinatarios' => $destinatarios,
                'asunto' => mb_substr((string) $mensaje->getSubject(), 0, 200),
            ];
            $fila?->forceFill(['correos_bloqueados' => $bloqueados])->save();
            Log::warning('Prueba de producción: correo bloqueado (destinatario fuera del buzón de prueba).', [
                'prueba' => $prueba->id, 'destinatarios' => $destinatarios, 'asunto' => $mensaje->getSubject(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        return false;
    }
}
