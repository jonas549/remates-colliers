---
name: decisiones-colliers-20-10-idioma
description: "Sitio público en inglés (20/10): decisiones de Jonas (solo exterior, /en, cookie, correos en español, conmutador en todas las cabeceras, glosario) y cómo quedó construido"
metadata:
  node_type: memory
  type: project
  originSessionId: 096fa2da-0bba-451e-8b55-0156f72067f1
  modified: 2026-10-20T20:08:30.252Z
---

Inglés del sitio público, pedido y cerrado el 2026-10-20. No re-litigar:

- **Solo el exterior** (público, sala, registro, mi cuenta, errores, pie). Panel, correos y modelo de datos NO se tocan.
- Laravel nativo, **prefijo `/en`**, español sin prefijo, direcciones en español también bajo `/en`.
- Conmutador a la misma página; **cookie** con la última elección, que solo actúa al entrar por la portada `/`.
- Conmutador también en las cabeceras de ingreso, registro, mi cuenta y sala: la misma pieza del diseño, no una nueva.
- **Correos siempre en español** (sin columna de idioma ni plantillas en inglés). Asuntos de `mailto` a Colliers en español.
- Contenido del administrador sale en español en ambos idiomas; sin campos en inglés en el panel.
- Documentos y bases con «(in Spanish)»; la línea «la versión en español rige» es `remate.documentos.version_que_rige`
  (texto pendiente del cliente).
- Rechazos con «(hora de Santiago)» en español; «Bidder #N» en el feed; `/en/mi-cuenta/sesiones` en inglés para un
  admin es aceptable.
- Estilo: inglés neutro; errores y rechazos cortos y directos; no se traducen regiones, comunas ni direcciones.
- Glosario aprobado: auction, lot, bidder, auctioneer, bid deposit, bid, awarded, seller (principal), starting price,
  minimum bid increment, deposit deadline, bank draft (vale a la vista), auction terms and conditions.
- Registro de extranjeros sin RUT: **pendiente**, Jonas lo consulta con el cliente; no cambiar nada.

Cómo quedó (para no rehacerlo): rutas públicas y Fortify registradas dos veces (nombres `en.x`), `App\Support\UrlLocalizada`
elige la ruta del idioma, middleware global `EstablecerIdioma`, `x-publico.idioma` (conmutador), textos JS por `t()` desde
`<script id="textos-js">`, datos (tipo, ocupación, opciones del registro) se guardan en español y se traducen al mostrarlos,
`Formato` por idioma (miles con coma, «9 Sep 2026, 12:00 (Santiago time)»).

**Why:** alcance cerrado por Jonas.
**How to apply:** todo texto nuevo del sitio público va a `lang/es` y `lang/en` con las mismas claves; revisar `/en` con
`tools/comparar/ingles.mjs`. Ver [[progreso-colliers]].
