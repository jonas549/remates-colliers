---
name: feedback-arnes-liviano
description: "Colliers: correr el arnés visual liviano (un proceso por ancho, escritorio primero) y avisar antes para que Jonas libere memoria"
metadata: 
  node_type: memory
  type: feedback
  originSessionId: 747b4315-b434-45d4-bf0a-6076af2945ab
  modified: 2026-09-16T21:19:35.543Z
---

Al correr `tools/comparar`, hacerlo liviano aunque tarde más: un proceso por ancho (`--anchos N`), escritorio primero y
móvil después, y apagar los servidores al terminar. Medido el 16/09: pico ~2,7 GB (Chrome 2,2 GB con el prototipo).

**Why:** el 15/09 el arnés se cayó a mitad por falta de memoria; Jonas pidió explícitamente que no vuelva a pasar
(2026-09-16: «si se puede hacer más liviano aunque tarde más, prefiero eso»).
**How to apply:** avisar antes de corridas largas; nunca paralelizar anchos. Ver [[progreso-colliers]].
