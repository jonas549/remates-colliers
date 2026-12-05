---
name: decisiones-colliers-20-09
description: "Decisiones de Jonas del 20/09 para Colliers: alcance del martillero, «06 Usuarios», habilitación única configurable y apagada, PDF de reportes fuera de alcance, aviso de lote aprobado"
metadata: 
  node_type: memory
  type: project
  modified: 2026-09-20T22:48:24.691Z
  originSessionId: 1dc8939d-ab70-45b8-b965-f962b32ef852
---

Decisiones de Jonas del 2026-09-20, tras probar el ciclo completo en el sandbox (8 puntos). No re-litigarlas:

- **Martillero:** ve solo los remates a su cargo (listado y panel en vivo) y la ficha de esos en **modo lectura**.
  Crear, editar, publicar, cancelar y mover lotes es solo de administración.
- **Usuarios internos:** pantalla propia **«06 Usuarios»** en el menú lateral, solo administradores. Separada de
  Configuración (ahí van valores, no personas) y de Postores (ahí van clientes). Las cuentas internas **no se borran**:
  se desactivan, porque quedan remates y bitácora a su nombre.
- **Habilitación única:** se construye el interruptor igual, **apagado por defecto y con el monto vacío**, para poder
  mostrarle la opción funcionando a Colliers; el monto lo fija el cliente, no nosotros. Activar el modo sin monto está
  bloqueado a propósito. Volver al modo por remate no borra nada.
- **PDF de reportes: fuera de alcance.** No está en el acta; si el cliente lo pide después, se agrega. El botón se quitó.
- **Aviso de cambio de lote en la sala:** el 20/09 quedó como estaba; el 21/09 pidió que el cambio sea evidente → destacado, primero, con el resultado para cada postor y «LOTE N DE M» en franja y cabecera.
- **«Cerrar el remate completo» (21/09):** lo decide Jonas después; NO implementarlo todavía. Hoy el panel cierra el lote que corre y los siguientes abren a su hora fija.
- **Subastas de prueba:** el botón del panel es para probar sin llenar el formulario; queda fuera de producción y los
  remates marcados como demostración no tocan sitio público, reportes ni correos.

**Why:** son criterios de alcance y de producto que él ya cerró; volver a preguntarlos hace perder tiempo.
**How to apply:** al retomar, leer también [[progreso-colliers]]; las decisiones anteriores están en
[[proyecto-colliers-fase3]].
