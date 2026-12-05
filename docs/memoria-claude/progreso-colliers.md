---
name: progreso-colliers
description: "Punto de retome Colliers: leer docs/PROGRESO.md, docs/BACKLOG.md y el último docs/progreso/AAAA-MM-DD.md; estado al 23/10/2026 (todo subido hasta 2b42b6f, OPcache bloqueante)"
metadata:
  node_type: memory
  type: project
  originSessionId: 40019bdd-2f1d-488d-aae9-36a02ab7de45
  modified: 2026-11-05T16:22:54.703Z
---

Al empezar cada sesión: leer `docs/PROGRESO.md` (retome, reglas, trampas), `docs/BACKLOG.md` (estado vivo de cada
tarea) y el último `docs/progreso/AAAA-MM-DD.md` (el último es 2026-10-23.md).

05/11/2026: subido `1432f23` (visor de fotos de la ficha, bug de Jonas; prueba `tools/comparar/galeria-visor.mjs`,
aprobado y empujado por Jonas). PROGRESO.md y docs/progreso/2026-11-05.md aún sin escribir.

Estado al 23/10/2026: **todo subido** a `main` hasta `2b42b6f` (push 11:41 UTC, aprobado por Jonas; incluye `0d7ae0a`
regiones y `226cc1f` medición por tramos). Nada local sin push. Suite: SQLite 237 (235+2), MySQL 237/237.
Navegador: recorrido-roles 58/58, registro-acceso 33/33.

Decisión de Jonas (23/10): **OPcache es BLOQUEANTE para el remate en vivo** (sin él se pierden pujas válidas en el
cierre); lo activa él, no tocar el motor. «Puja en vuelo» = propuesta condicionada a medir en el sandbox con OPcache y
volver a perder pujas. `CLAUDE.md` §4 todavía dice «el código no puede depender de OPcache»: contradicción señalada a
Jonas, no editada.

Pendiente de Jonas: OPcache + medición en sandbox, claves de reCAPTCHA (Turnstile ya no existe), código del 2FA, crear
Editor, sala con video y presencia, log de CSP, imagen 1200×630. Lista de lo que espera decisión: `docs/progreso/2026-10-23.md` «Queda fuera».

Trampa: detener la tarea de `php artisan serve` deja vivo el `php -S` hijo; cerrar lo que escuche en el puerto antes de
levantar otro servidor. MySQL de Laragon se levanta con
`C:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysqld.exe --defaults-file=.../my.ini` y se apaga con `mysqladmin -uroot shutdown`.
La base local de desarrollo es SQLite; MySQL solo para `composer test:mysql`. `sed` de Git Bash falla con emojis (usar Edit).

Ver [[decisiones-colliers-22-10]] y [[servidor-sandbox-colliers]].
