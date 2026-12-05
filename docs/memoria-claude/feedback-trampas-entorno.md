---
name: feedback-trampas-entorno
description: "Colliers en Windows/Git Bash: trampas que rompieron cosas el 20/10 (barras invertidas en node -e/sed, rutas /x convertidas, python abre la tienda) y cómo verificar sin romper el español"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 096fa2da-0bba-451e-8b55-0156f72067f1
  modified: 2026-10-20T20:08:47.829Z
---

Trampas del entorno local (Windows + Git Bash) que costaron tiempo el 2026-10-20:

- `node -e` y `sed` con barras invertidas de PHP (`\App\Support\...`) las pierden: rompieron `User.php` en pleno trabajo
  de 6 agentes. Para editar código PHP con namespaces, usar la herramienta Edit, no shell.
- Git Bash convierte argumentos y variables que empiezan con `/` en rutas de Windows (`/en` → `C:/Program Files/Git/en`).
  Pasar valores sin barra inicial o usar `MSYS_NO_PATHCONV=1`.
- `python` abre el instalador de la tienda de Windows y cuelga el comando: no usarlo.
- Antes de migrar o refactorizar vistas: foto del HTML de todas las páginas con hora y base fijas (test temporal con
  `travelTo` + `DesarrolloSeeder`, recorrido por enlaces) y comparar antes/después. Así se probó que el español no cambió.
- Para saber si una diferencia del arnés visual es nueva: medir el commit anterior (`git stash -u`, `git checkout <commit> -- .`,
  medir, volver y `stash pop`), y limpiar archivos de build que queden agregados.

**Why:** errores reales de la jornada del 20/10; Jonas pide no repetir errores ([[feedback-sin-urls]]).
**How to apply:** ver también las trampas de `docs/PROGRESO.md` §2. Relacionado: [[progreso-colliers]].
