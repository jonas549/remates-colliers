---
name: feedback-sin-push
description: "Colliers: no hacer push a main hasta que Jonas revise y apruebe; desarrollo y BD 100% locales"
metadata: 
  node_type: memory
  type: feedback
  originSessionId: bcf4be39-edb0-4e00-89a2-abc042887db5
  modified: 2026-09-15T16:26:52.710Z
---

Todo el desarrollo de Colliers Fase 3 es local (entorno y base de datos locales). Commitear en local está bien, pero NO hacer `git push` a `main` hasta que Jonas lo apruebe explícitamente.

**Why:** El cron del servidor despliega `main` al sandbox cada 5 minutos; Jonas quiere revisar antes (2026-09-15). Ya se habían empujado 3 commits del Bloque T por una instrucción anterior de "commit y push".

**How to apply:** Al cerrar cada pantalla: commit local y reporte; preguntar/esperar aprobación antes de cualquier push. Ver [[proyecto-colliers-fase3]].
