---
name: proyecto-colliers-fase3
description: "Decisiones de Jonas para Colliers Fase 3 del 15/09 (lotes, JSON estático, Laravel 13, orden) y del 16/09 (pantallas auth con diseño Login, bloqueo 15 min, campos registro, staging, MariaDB en sandbox)"
metadata: 
  node_type: memory
  type: project
  originSessionId: bcf4be39-edb0-4e00-89a2-abc042887db5
  modified: 2026-10-20T20:08:40.391Z
---

Decisiones de Jonas (2026-09-15), respondiendo al diagnóstico inicial:

- Existe acta del 25/08 (no estaba en el repo; Jonas la sube): app a medida sin WordPress, panel propio, subdominio, 30 días, diseño de Ángel.
- Tope de 10 concurrentes = POSTORES (correo de Christopher, infra Colliers). Espectadores públicos sin tope.
- Laravel 13 (no 12) + Fortify (no Breeze). PHP 8.4.24 en servidor.
- Modelo SIEMPRE con lotes; remate de una propiedad = 1 lote, UI sin navegación de lotes en ese caso.
- Tiempo real: JSON estático servido por LiteSpeed, capa de eventos abstraída para poder pasar a Pusher; probar en sandbox.
- Validación contra hora de recepción; margen de liquidación configurable (2 s por defecto).
- WordPress se ignora; Laravel es fuente de verdad del catálogo.
- Todo valor de negocio configurable en tabla + panel (incremento global/por remate, % garantía 10, margen, login, plazos, banco, UF, legales, SMTP con prueba).
- Orden: T (diseño 1:1 a Blade, primero) → B → C → J núcleo → D → K → I → V (config/SMTP) → G → H → M → N → L → E/F → O → P → Q → R → S.
- Bloque T: el prototipo es referencia VISUAL, no de responsive. Escritorio (1120, 1440) = 1:1 píxel a píxel obligatorio; tablet/móvil = debe funcionar bien aunque el prototipo no, incluido admin (sidebar colapsable, tablas adaptables, formularios 1 columna; criterio: aprobar una garantía desde el celular). Diferencias en anchos chicos se reportan como error o mejora deliberada. Mismos tokens/tipos/espaciados. Decisiones visuales de fondo en móvil se proponen antes, no se inventan.
- Asumidos: bloqueo de deploy con remates en curso, UTC en BD, RUT cifrado con índice ciego en C, broadcast síncrono, tests de concurrencia con Apache/Nginx de Laragon + MariaDB, medir límites del sandbox.
- Pendientes con cliente (no bloquean): campos de registro (usar ~20 del diseño, extensible), máquina de estados única (propuesta mía), lista de features del diseño fuera del acta.

Decisiones de Jonas (2026-09-16):

- Pantallas de autenticación que el diseño no tiene (login admin, recuperar/restablecer/cambiar/confirmar clave, verificar correo, sesiones): reutilizan el diseño del Login.
- Bloqueo por intentos fallidos: 5 intentos (diseño) y 15 minutos por defecto, editable en V.
- Campos del registro: obligatorios teléfono, dirección, comuna, región; opcionales fecha nacimiento, nacionalidad, estado civil, origen; poder obligatorio para jurídica. Se mantienen hasta que Sebastián (cliente) mande la lista definitiva.
- El JSON público de estado de remates es público y sin identidades (el sandbox ya no tiene clave de acceso desde el 21/09).
- Concurrencia contra MariaDB: se prueba en el sandbox sobre el remate de demostración, no en local.
- Sandbox con APP_ENV=staging; `colliers:remate-demo` se niega en production.
- Supuestos míos aceptados para avanzar (cambiables sin migración destructiva): garantía por remate sobre suma de bases, horario fijo de lotes, cierre anticipado adjudica la mejor puja, una empresa = una cuenta, feed «Postor #N».

Hallazgos del material: el diseño es formato Claude Design (x-dc, React+Babel por unpkg, estilos en línea, responsive en JS 760/1120); carpeta usuario ⊇ invitado; styles.css "Industry" sí aplica reglas base globales (box-sizing, line-height, h1-h4 en Barlow Condensed cuando no hay font-family en línea).

**Why:** Condicionan toda la implementación.
**How to apply:** No re-litigar estas decisiones; ver [[feedback-directo]].
