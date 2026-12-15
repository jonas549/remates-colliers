{{--
    UF atrasada (15/12, observación de TI): se ve donde entra cada rol que puede corregirla (dashboard, Subastas para el
    Editor) y en Configuración → Sitio, que además muestra el último intento fallido ($detalle).
--}}
@props(['detalle' => false])
@if (\App\Autenticacion\Permisos::configuracion(auth()->user(), 'sitio') && ($mensaje = \App\Support\AvisoUf::mensaje()))
    <div class="admin-avisos"><div class="admin-aviso admin-aviso--error" role="alert" data-aviso-uf>
        {{ $mensaje }}
        @if (! $detalle)
            <a href="{{ route('admin.configuracion.seccion', 'sitio') }}#uf">Revisar la UF</a>
        @elseif ($fallo = \App\Support\AvisoUf::ultimoFallo())
            <br>Último intento fallido: {{ \App\Support\Formato::diaHora($fallo->ocurrido_en) }}. {{ $fallo->motivo }}
        @endif
    </div></div>
@endif
