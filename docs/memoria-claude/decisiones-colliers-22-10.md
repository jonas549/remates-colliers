---
name: decisiones-colliers-22-10
description: "Última tanda de Jonas (22/10): 2FA por correo solo Administración, rol Editor (permisos a confirmar con cliente), pie igual al corporativo, visitas; cómo quedó construido"
metadata:
  node_type: memory
  type: project
  originSessionId: 4cd5cef3-c0d9-414e-a4dc-31aee434cc00
  modified: 2026-10-22T18:46:45.171Z
---

Decisiones de Jonas del 2026-10-22. No re-litigar:

- **2FA por correo solo para Administración** por ahora; extender por rol = agregar a `Permisos::MAPA['dos_pasos']`.
  Sin correo saliente nadie de Administración entra: emergencia `php artisan colliers:codigo-ingreso correo`.
- **Rol Editor**: permisos propuestos por Jonas, **a confirmar con el cliente**; todo en `App\Autenticacion\Permisos::MAPA`.
- **Pie** = el de activosespeciales.colliers.cl: contacto con el correo de Configuración (no el personal de Sebastián),
  Facebook agregado, Nosotros fuera del pie (sigue en la cabecera). Expertos enlaza; Propiedades e Investigación fuera.
- Ficha: sin horarios no hay bloque de visitas; «Coordinar visita» junto a «Bases y condiciones».
- OPcache lo activa Jonas en el servidor (no es tarea de Claude).

Recorridos en navegador: el código del 2FA se lee del log local con `tools/comparar/segundo-factor.mjs`.

**Why:** alcance cerrado por Jonas. **How to apply:** ver [[progreso-colliers]].
