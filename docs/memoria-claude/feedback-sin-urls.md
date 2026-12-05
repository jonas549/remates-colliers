---
name: feedback-sin-urls
description: "Colliers: criterio de Jonas para toda pantalla — si hay que escribir una URL o saber algo que la pantalla no dice, está mal; la pantalla nunca muestra un estado falso"
metadata: 
  node_type: memory
  type: feedback
  originSessionId: 6e8e3840-63ab-499a-9404-4b0c2ba8caff
  modified: 2026-09-21T18:06:44.297Z
---

Criterio de Jonas (2026-09-21) para todo el proyecto: «esto es para clientes. Si algo necesita que alguien escriba una
URL o sepa algo que la pantalla no dice, está mal». Quien prueba es una persona, no un script: si tiene que buscar un dato
o adivinar un paso, la pantalla está mal hecha. Y una pantalla nunca muestra un estado falso (si está habilitado, dice
habilitado).

**Why:** el postor de prueba veía «Sin inscripciones / Bloqueado» siendo falso, había que escribir la URL de la sala y la
clave estaba escondida en una frase; el recorrido automático no lo detectó porque hacía `goto(url)`.
**Regla de verificación (Jonas, 21/09, «NO MÁS ERRORES»):** antes de reportar algo como listo, correr
`node tools/comparar/recorrido-roles.mjs` (admin, martillero, postores y espectador en sesiones separadas, solo clics)
y que esté en verde; si un rol necesita que le expliquen algo o escribir una URL, no está listo. Elegir siempre por
folio/texto visible, nunca «la primera tarjeta» (así se probó otro remate y pareció un bug que no era).

**How to apply:** datos que hay que usar (claves, correos, enlaces) visibles y con botón Copiar; cada paso con un botón o
enlace; los recorridos en navegador (`tools/comparar/*.mjs`) no escriben URL: hacen clic, copian y pegan. Al terminar una
pantalla, revisar que ningún estado mostrado sea falso para ningún tipo de usuario. Ver [[progreso-colliers]].
