@php
    use App\Models\Remate;
    use App\Remates\FormularioRemate;
    use App\Support\Formato;

    $f = $formulario;
    // El martillero del remate abre esta ficha en modo lectura: ve horario, lotes y documentos, no los edita.
    $puedeEditar = $puedeEditar ?? true;
    // Publicar, cancelar y el panel en vivo tienen permiso propio (Permisos, 22/10): el editor publica y despublica, no cancela.
    $puedePublicar = auth()->user()?->tienePermiso('remates.publicar');
    $puedeCerrar = auth()->user()?->tienePermiso('remates.cerrar');
    $puedeEnVivo = auth()->user()?->tienePermiso('en_vivo') || $remate->martillero_id === auth()->id();
    $editable = $editable && $puedeEditar;
    $campo = fn (string $nombre) => $errors->has($nombre) ? 'es-invalido' : '';
    $estadoLote = ['programado' => ['Programado', 'proximo'], 'abierto' => ['Abierto', 'vivo'], 'liquidando' => ['Liquidando', 'revision'], 'adjudicado' => ['Adjudicado', 'adjudicada'], 'desierto' => ['Desierto', 'cerrado'], 'cerrado' => ['Cerrado', 'cerrado'], 'incumplido' => ['Incumplido', 'rechazada']];
    $puedeCancelar = in_array($vista, [Remate::VISTA_BORRADOR, Remate::VISTA_PROXIMO], true);
    $puedeRepublicar = in_array($vista, [Remate::VISTA_CERRADO, Remate::VISTA_ADJUDICADO, Remate::VISTA_CANCELADO], true);
    $publico = in_array($vista, [Remate::VISTA_PROXIMO, Remate::VISTA_EN_VIVO, Remate::VISTA_ADJUDICADO, Remate::VISTA_CERRADO], true);
@endphp
<x-layouts.admin seccion="subastas" :titulo="$remate->folio" clase-cuerpo="placeholder-claro">
    <div x-data="{ cancelar: false, borrar: false }" @keydown.escape.window="cancelar = false; borrar = false">
        <div class="admin-encabezado">
            <div class="admin-encabezado__texto">
                <div class="admin-gestion__migas"><a href="{{ route('admin.subastas') }}">Subastas</a> / {{ $remate->folio }}</div>
                <div class="admin-encabezado__kicker">SUBASTA {{ $remate->folio }} · <span class="badge-admin badge-admin--{{ $fila['tono'] }}">{{ mb_strtoupper($fila['estado']) }}</span></div>
                <h1 class="admin-encabezado__titulo admin-encabezado__titulo--con-bajada">{{ $fila['direccion'] }}</h1>
                <div class="admin-encabezado__bajada">
                    {{ $remate->lotes->count() === 1 ? '1 lote' : $remate->lotes->count() . ' lotes' }} · base {{ Formato::clp($fila['base']) }} · garantía {{ Formato::clp($fila['garantia']) }}
                    · inicio {{ $fila['inicio'] }}@if ($remate->remateOrigen) · nuevo remate de <a href="{{ route('admin.remates.show', $remate->remateOrigen) }}">{{ $remate->remateOrigen->folio }}</a>@endif
                    @foreach ($remate->republicaciones as $nuevo) · republicado en <a href="{{ route('admin.remates.show', $nuevo) }}">{{ $nuevo->folio }}</a>@endforeach
                </div>
            </div>
            <div class="admin-encabezado__acciones">
                @if ($puedePublicar && $remate->estado === Remate::ESTADO_BORRADOR)
                    <form method="POST" action="{{ route('admin.remates.publicar', $remate) }}" class="formulario-en-linea">
                        @csrf
                        <button type="submit" class="admin-boton-toggle" @disabled($faltan !== [])>Publicar</button>
                    </form>
                @endif
                {{-- Despublicar (22/10): vuelve a borrador un remate próximo sin inscritos; con inscritos, se cancela. --}}
                @if ($puedePublicar && $vista === Remate::VISTA_PROXIMO && $remate->estado === Remate::ESTADO_PUBLICADO)
                    @if ($remate->garantias->isEmpty())
                        <form method="POST" action="{{ route('admin.remates.despublicar', $remate) }}" class="formulario-en-linea"
                            x-data @submit="if (! confirm('¿Despublicar {{ $remate->folio }}? Vuelve a borrador y deja de verse en el sitio.')) $event.preventDefault()">
                            @csrf
                            <button type="submit" class="admin-boton-borde">Despublicar</button>
                        </form>
                    @elseif (! $puedeCerrar)
                        <span class="admin-gestion__nota">Tiene postores inscritos: para sacarlo del sitio, administración tiene que cancelarlo.</span>
                    @endif
                @endif
                @if ($puedeEnVivo && in_array($vista, [Remate::VISTA_EN_VIVO, Remate::VISTA_PROXIMO, Remate::VISTA_ADJUDICADO, Remate::VISTA_CERRADO], true))
                    <a href="{{ route('admin.remates.en-vivo', $remate) }}" class="admin-boton-borde">Panel en vivo</a>
                @endif
                @if ($publico)
                    <a href="{{ route('remates.show', $remate->slug) }}" class="admin-boton-borde" target="_blank" rel="noopener">Ver en el sitio</a>
                @endif
                @if ($puedeEditar && $puedeRepublicar)
                    <form method="POST" action="{{ route('admin.remates.republicar', $remate) }}" class="formulario-en-linea">
                        @csrf
                        <button type="submit" class="admin-boton-borde">Crear remate nuevo</button>
                    </form>
                @endif
                @if ($puedeCerrar && $puedeCancelar)
                    <button type="button" class="admin-accion admin-accion--peligro" @click="cancelar = true">Cancelar remate</button>
                @endif
                {{-- Borrar remate (10/12): solo administración y nunca en vivo (el controlador no lo entrega en ese caso). --}}
                @if ($borrado)
                    <button type="button" class="admin-accion admin-accion--peligro" @click="borrar = true">Borrar remate</button>
                @endif
            </div>
        </div>

        <x-admin.avisos />

        <div class="admin-gestion">
            {{-- Postores de la subasta de prueba, con su clave al lado solo recién creada o regenerada (21/09). --}}
            @if ($postoresPrueba !== [])
                @include('admin.remates._postores-prueba', ['postores' => $postoresPrueba, 'clave' => $clavePrueba])
            @endif
            @if ($faltan !== [])
                <div class="admin-faltan">
                    <strong>Para publicar falta:</strong>
                    <ul>
                        @foreach ($faltan as $falta)
                            <li>{{ $falta }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @if ($remate->estado === Remate::ESTADO_CANCELADO)
                <div class="admin-aviso admin-aviso--error">Cancelado el {{ Formato::fecha($remate->cancelado_en) }}. Motivo: {{ $remate->motivo_cancelacion }}</div>
            @endif

            {{-- 01 · Datos y condiciones --}}
            <div class="admin-gestion__bloque" id="datos-y-condiciones">
                <div class="admin-seccion__cabeza"><h2 class="admin-seccion__titulo">Datos y condiciones</h2></div>
                @unless ($editable)
                    @if ($puedeEditar)
                        <p class="admin-gestion__nota">El remate ya comenzó o terminó: el horario y las condiciones económicas quedan fijos. Se pueden cambiar el título, la descripción, el martillero y el video.</p>
                    @endif
                @endunless
                @unless ($puedeEditar)
                    {{-- Martillero: los mismos datos, sin formulario. Crear y editar remates es de administración. --}}
                    <p class="admin-gestion__nota">Estás a cargo de este remate. Los datos los edita la administración; desde aquí trabajas con el panel en vivo.</p>
                    <div class="admin-gestion__lectura">
                        <div class="admin-ficha__dato"><span class="admin-ficha__k">Título</span><span class="admin-ficha__v">{{ $remate->titulo }}</span></div>
                        <div class="admin-ficha__dato"><span class="admin-ficha__k">Inicio del remate</span><span class="admin-ficha__v">{{ Formato::fecha($remate->inicio_en) }}</span></div>
                        <div class="admin-ficha__dato"><span class="admin-ficha__k">Cierre de garantías</span><span class="admin-ficha__v">{{ $remate->cierre_garantias_en ? Formato::fecha($remate->cierre_garantias_en) : 'Sin fijar' }}</span></div>
                        <div class="admin-ficha__dato"><span class="admin-ficha__k">Duración de cada lote</span><span class="admin-ficha__v">{{ $remate->duracion_lote_segundos ? intdiv($remate->duracion_lote_segundos, 60) . ' min' : $f['duracion'] . ' min (global)' }}</span></div>
                        <div class="admin-ficha__dato"><span class="admin-ficha__k">Pausa entre lotes</span><span class="admin-ficha__v">{{ intdiv($remate->pausa_entre_lotes_segundos, 60) }} min</span></div>
                        <div class="admin-ficha__dato"><span class="admin-ficha__k">Incremento mínimo</span><span class="admin-ficha__v">{{ Formato::clp($remate->incremento_minimo ?: $f['incremento']) }}</span></div>
                        <div class="admin-ficha__dato"><span class="admin-ficha__k">Video de YouTube</span><span class="admin-ficha__v">{{ $remate->youtube_video_id ?: 'Sin cargar' }}</span></div>
                        @if ($remate->descripcion)
                            <p class="admin-gestion__nota">{{ $remate->descripcion }}</p>
                        @endif
                    </div>
                @else
                <form method="POST" action="{{ route('admin.remates.update', $remate) }}" class="admin-form admin-form--plano">
                    @csrf
                    @method('PUT')
                    <div class="admin-form__interior">
                        <div class="admin-form__grilla">
                            <label class="admin-form__campo admin-form__campo--ancho {{ $campo('titulo') }}"><span class="admin-form__etiqueta">TÍTULO</span><input name="titulo" value="{{ old('titulo', $remate->titulo) }}" class="admin-form__input" maxlength="200"></label>
                            <label class="admin-form__campo admin-form__campo--ancho {{ $campo('descripcion') }}"><span class="admin-form__etiqueta">DESCRIPCIÓN DEL REMATE (OPCIONAL)</span><textarea name="descripcion" class="admin-form__textarea" maxlength="5000">{{ old('descripcion', $remate->descripcion) }}</textarea></label>
                            <label class="admin-form__campo {{ $campo('martillero_id') }}"><span class="admin-form__etiqueta">MARTILLERO</span>
                                <select name="martillero_id" class="admin-form__input">
                                    <option value="">Sin asignar</option>
                                    @foreach ($f['martilleros'] as $id => $nombre)
                                        <option value="{{ $id }}" @selected((string) old('martillero_id', $remate->martillero_id) === (string) $id)>{{ $nombre }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="admin-form__campo {{ $campo('youtube_video_id') }}"><span class="admin-form__etiqueta">VIDEO DE YOUTUBE (ENLACE O ID)</span><input name="youtube_video_id" value="{{ old('youtube_video_id', $remate->youtube_video_id) }}" placeholder="https://www.youtube.com/watch?v=jfKfPfyJRdk" class="admin-form__input"></label>
                            <label class="admin-form__campo {{ $campo('inicio_en') }}"><span class="admin-form__etiqueta">INICIO DEL REMATE (HORA DE SANTIAGO)</span><input type="datetime-local" name="inicio_en" value="{{ old('inicio_en', FormularioRemate::local($remate->inicio_en)) }}" class="admin-form__input" @disabled(! $editable)><span class="admin-form__ayuda">Abre el primer lote; los demás siguen con su duración y la pausa.</span></label>
                            <label class="admin-form__campo {{ $campo('cierre_garantias_en') }}"><span class="admin-form__etiqueta">CIERRE DE GARANTÍAS</span><input type="datetime-local" name="cierre_garantias_en" value="{{ old('cierre_garantias_en', FormularioRemate::local($remate->cierre_garantias_en)) }}" class="admin-form__input" @disabled(! $editable)><span class="admin-form__ayuda">Hasta cuándo se recibe la garantía; va <strong>antes</strong> del inicio. Vacío: {{ \App\Models\Configuracion::valor('garantias_cierre_horas_antes') }} h antes del inicio al publicar.</span></label>
                            <label class="admin-form__campo {{ $campo('duracion_minutos') }}"><span class="admin-form__etiqueta">DURACIÓN DE CADA LOTE (MIN)</span><input name="duracion_minutos" value="{{ old('duracion_minutos', $remate->duracion_lote_segundos ? intdiv($remate->duracion_lote_segundos, 60) : '') }}" placeholder="{{ $f['duracion'] }} (global)" inputmode="numeric" class="admin-form__input" @disabled(! $editable)></label>
                            <label class="admin-form__campo {{ $campo('pausa_minutos') }}"><span class="admin-form__etiqueta">PAUSA ENTRE LOTES (MIN)</span><input name="pausa_minutos" value="{{ old('pausa_minutos', intdiv($remate->pausa_entre_lotes_segundos, 60)) }}" inputmode="numeric" class="admin-form__input" @disabled(! $editable)></label>
                            <label class="admin-form__campo {{ $campo('incremento_minimo') }}"><span class="admin-form__etiqueta">INCREMENTO MÍNIMO (CLP)</span><input name="incremento_minimo" value="{{ old('incremento_minimo', $remate->incremento_minimo) }}" placeholder="{{ $f['incremento'] }} (global)" inputmode="numeric" class="admin-form__input" @disabled(! $editable)></label>
                            <label class="admin-form__campo {{ $campo('porcentaje_garantia') }}"><span class="admin-form__etiqueta">GARANTÍA (% DEL PRECIO BASE)</span><input name="porcentaje_garantia" value="{{ old('porcentaje_garantia', Formato::campo($remate->porcentaje_garantia)) }}" placeholder="{{ Formato::campo($f['porcentaje']) }} (global)" inputmode="decimal" class="admin-form__input" @disabled(! $editable)></label>
                        </div>
                        <x-admin.errores />
                        <div class="admin-form__botones admin-form__botones--compactos">
                            <button type="submit" class="admin-form__publicar">Guardar datos</button>
                        </div>
                    </div>
                </form>
                @endunless
            </div>

            {{-- 02 · Lotes --}}
            <div class="admin-gestion__bloque">
                <div class="admin-seccion__cabeza">
                    <h2 class="admin-seccion__titulo">Lotes</h2>
                    @if ($editable)
                        <a href="{{ route('admin.lotes.create', $remate) }}" class="admin-seccion__enlace">Agregar lote →</a>
                    @endif
                </div>
                <div class="admin-tabla-scroll">
                    <table class="admin-tabla">
                        <thead>
                            <tr><th>LOTE</th><th>ESTADO</th><th>PRECIO BASE</th><th>ACTUAL / FINAL</th><th>ABRE</th><th>CIERRA</th><th>FOTOS</th><th></th></tr>
                        </thead>
                        <tbody>
                            @forelse ($remate->lotes as $lote)
                                <tr>
                                    <td>
                                        <div class="admin-tabla__principal">{{ $lote->orden }}. {{ $lote->direccion ?: $lote->titulo }}</div>
                                        <div class="admin-tabla__secundario">{{ collect([$lote->tipo_propiedad, $lote->comuna])->filter()->join(' · ') }}</div>
                                    </td>
                                    <td><span class="badge-admin badge-admin--{{ $estadoLote[$lote->estado][1] ?? 'cerrado' }}">{{ mb_strtoupper($estadoLote[$lote->estado][0] ?? $lote->estado) }}</span></td>
                                    <td class="es-num">{{ Formato::clp($lote->precio_base) }}</td>
                                    <td class="es-fuerte">{{ $lote->precio_actual ? Formato::clp($lote->precio_actual) : '—' }}</td>
                                    <td>{{ Formato::fechaCorta($lote->abre_en) }}</td>
                                    <td>{{ Formato::fechaCorta($lote->cierra_en) }}@if ($lote->nota_cierre)<div class="admin-tabla__secundario">Cierre anticipado: {{ $lote->nota_cierre }}</div>@endif</td>
                                    <td class="es-num">{{ $lote->imagenes->count() }}</td>
                                    <td class="admin-gestion__acciones-lote">
                                        @if ($editable && $remate->lotes->count() > 1)
                                            @unless ($loop->first)
                                                <form method="POST" action="{{ route('admin.lotes.mover', [$remate, $lote]) }}" class="formulario-en-linea">
                                                    @csrf
                                                    <input type="hidden" name="direccion" value="subir">
                                                    <button type="submit" class="admin-accion" aria-label="Subir lote {{ $lote->orden }}">↑ Subir</button>
                                                </form>
                                            @endunless
                                            @unless ($loop->last)
                                                <form method="POST" action="{{ route('admin.lotes.mover', [$remate, $lote]) }}" class="formulario-en-linea">
                                                    @csrf
                                                    <input type="hidden" name="direccion" value="bajar">
                                                    <button type="submit" class="admin-accion" aria-label="Bajar lote {{ $lote->orden }}">↓ Bajar</button>
                                                </form>
                                            @endunless
                                        @endif
                                        @if ($puedeEditar)
                                            <a href="{{ route('admin.lotes.edit', [$remate, $lote]) }}" class="admin-accion">Editar</a>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="8">Sin lotes todavía.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="admin-gestion__nota">Horario fijo: cada lote abre al cerrar el anterior más la pausa. El orden, el precio base y la duración se editan solo antes de que abra el primer lote.</p>
            </div>

            {{-- 03 · Documentos --}}
            <div class="admin-gestion__bloque">
                <div class="admin-seccion__cabeza"><h2 class="admin-seccion__titulo">Documentos descargables</h2></div>
                @forelse ($remate->documentos as $documento)
                    <div class="admin-fila">
                        <div>
                            <div class="admin-fila__principal">{{ $documento->titulo }}</div>
                            <div class="admin-fila__secundario">
                                {{ $documento->lote ? 'Lote ' . $documento->lote->orden : 'Todo el remate' }} ·
                                {{ $documento->publico ? 'Público' : 'Solo postores con garantía aprobada' }} ·
                                {{ strtoupper(pathinfo($documento->nombre_original, PATHINFO_EXTENSION)) }} · {{ Formato::numero(($documento->tamano_bytes ?? 0) / 1024) }} KB
                            </div>
                        </div>
                        <div class="admin-acciones">
                            <a href="{{ route('admin.documentos.descargar', [$remate, $documento]) }}" class="admin-accion">Descargar</a>
                            @if ($puedeEditar)
                                <form method="POST" action="{{ route('admin.documentos.destroy', [$remate, $documento]) }}" class="formulario-en-linea" x-data @submit="if (! confirm('¿Eliminar este documento?')) $event.preventDefault()">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="admin-accion admin-accion--peligro">Eliminar</button>
                                </form>
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="admin-vacio">Sin documentos. Las bases del remate, el procedimiento y los certificados se suben aquí.</div>
                @endforelse
                @if ($puedeEditar)
                <form method="POST" action="{{ route('admin.documentos.store', $remate) }}" enctype="multipart/form-data" class="admin-form admin-form--plano">
                    @csrf
                    <div class="admin-form__interior">
                        <div class="admin-form__grilla">
                            <label class="admin-form__campo {{ $campo('titulo') }}"><span class="admin-form__etiqueta">TÍTULO DEL DOCUMENTO</span><input name="titulo" placeholder="Bases especiales del remate" class="admin-form__input" maxlength="200" required></label>
                            <label class="admin-form__campo"><span class="admin-form__etiqueta">CORRESPONDE A</span>
                                <select name="lote_id" class="admin-form__input">
                                    <option value="">Todo el remate</option>
                                    @foreach ($remate->lotes as $lote)
                                        <option value="{{ $lote->id }}">Lote {{ $lote->orden }} · {{ $lote->direccion }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="admin-form__campo {{ $campo('archivo') }}"><span class="admin-form__etiqueta">ARCHIVO (PDF, IMAGEN, WORD O EXCEL · HASTA 20 MB)</span><input type="file" name="archivo" required accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx"></label>
                            <label class="admin-form__campo admin-form__check"><input type="checkbox" name="publico" value="1" checked><span>Público (si no, solo postores con garantía aprobada)</span></label>
                        </div>
                        <div class="admin-form__botones admin-form__botones--compactos">
                            <button type="submit" class="admin-form__borrador">Subir documento</button>
                        </div>
                    </div>
                </form>
                @endif
            </div>
        </div>

        @if ($puedeCerrar)
        <template x-if="cancelar">
            <div class="admin-modal" role="dialog" aria-modal="true" aria-labelledby="titulo-cancelar">
                <form method="POST" action="{{ route('admin.remates.cancelar', $remate) }}" class="admin-modal__caja" x-init="$nextTick(() => $el.querySelector('.admin-modal__cancelar').focus())">
                    @csrf
                    <div class="admin-modal__cabeza">
                        <div class="admin-modal__kicker">ACCIÓN IRREVERSIBLE</div>
                        <h2 class="admin-modal__titulo" id="titulo-cancelar">Cancelar el remate</h2>
                    </div>
                    <div class="admin-modal__cuerpo">
                        <p class="admin-modal__texto">Vas a cancelar <strong>{{ $fila['direccion'] }}</strong>. Sale del sitio y no acepta más inscripciones. Un remate cancelado no se reabre: para rematar de nuevo, crea un remate nuevo.</p>
                        <label>
                            <span class="admin-modal__etiqueta">MOTIVO</span>
                            <textarea name="motivo" required maxlength="500" class="admin-modal__textarea" placeholder="Ej.: instrucción del mandante, retiro de la propiedad"></textarea>
                        </label>
                        <div class="admin-modal__botones">
                            <button type="submit" class="admin-modal__confirmar">Cancelar remate</button>
                            <button type="button" class="admin-modal__cancelar" @click="cancelar = false">Volver</button>
                        </div>
                    </div>
                </form>
            </div>
        </template>
        @endif

        @if ($borrado)
        @php
            $cuenta = fn (int $n, string $uno, string $varios) => $n . ' ' . ($n === 1 ? $uno : $varios);
        @endphp
        <template x-if="borrar">
            <div class="admin-modal" role="dialog" aria-modal="true" aria-labelledby="titulo-borrar">
                <form method="POST" action="{{ route('admin.remates.destroy', $remate) }}" class="admin-modal__caja" x-data="{ folio: '' }"
                    x-init="$nextTick(() => ($el.querySelector('input[name=folio]') ?? $el.querySelector('.admin-modal__cancelar')).focus())">
                    @csrf
                    @method('DELETE')
                    <div class="admin-modal__cabeza">
                        <div class="admin-modal__kicker">ACCIÓN IRREVERSIBLE</div>
                        <h2 class="admin-modal__titulo" id="titulo-borrar">Borrar el remate</h2>
                    </div>
                    <div class="admin-modal__cuerpo">
                        @if ($borrado['impedimento'])
                            <p class="admin-modal__texto">{{ $borrado['impedimento'] }}</p>
                            <div class="admin-modal__botones">
                                <button type="button" class="admin-modal__cancelar" @click="borrar = false">Volver</button>
                            </div>
                        @else
                            <p class="admin-modal__texto">Vas a borrar <strong>{{ $remate->folio }} {{ $remate->titulo }}</strong> con sus
                                {{ $cuenta($borrado['pujas'], 'puja', 'pujas') }}, {{ $cuenta($borrado['garantias'], 'garantía', 'garantías') }}
                                y {{ $cuenta($borrado['documentos'], 'documento', 'documentos') }}. No se puede deshacer.</p>
                            <p class="admin-modal__texto">Antes de borrar se guarda un respaldo de los datos en el servidor. Las fotos y los documentos se borran.
                                @if ($borrado['republicaciones'] !== [])
                                    {{ implode(', ', $borrado['republicaciones']) }} se {{ count($borrado['republicaciones']) === 1 ? 'mantiene' : 'mantienen' }}, pero deja{{ count($borrado['republicaciones']) === 1 ? '' : 'n' }} de mostrar que {{ count($borrado['republicaciones']) === 1 ? 'viene' : 'vienen' }} de este remate.
                                @endif
                            </p>
                            <label>
                                <span class="admin-modal__etiqueta">PARA CONFIRMAR, ESCRIBE EL FOLIO {{ $remate->folio }}</span>
                                <input name="folio" x-model="folio" required autocomplete="off" spellcheck="false" class="admin-modal__input" placeholder="{{ $remate->folio }}">
                            </label>
                            <div class="admin-modal__botones">
                                <button type="submit" class="admin-modal__confirmar" :disabled="folio.trim() !== @js($remate->folio)">Borrar remate</button>
                                <button type="button" class="admin-modal__cancelar" @click="borrar = false">Volver</button>
                            </div>
                        @endif
                    </div>
                </form>
            </div>
        </template>
        @endif
    </div>
</x-layouts.admin>
