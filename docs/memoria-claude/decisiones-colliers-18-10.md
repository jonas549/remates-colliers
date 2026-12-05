---
name: decisiones-colliers-18-10
description: "Decisiones de Jonas del 18/10 para Colliers: presencia solo en la sala, nombre o empresa sin RUT/correo, menú solo con páginas reales de producción"
metadata:
  node_type: memory
  type: project
  originSessionId: b021329c-056f-4e12-94ca-1b4c51f29f30
  modified: 2026-10-18T16:42:51.572Z
---

Decisiones de Jonas (2026-10-18), QA de favicon, menú y presencia. No re-litigarlas:

- **Presencia:** solo la sala de pujas (no el detalle público). Postor ve solo el número; martillero y administración ven
  la lista. Sin marca de habilitado/no habilitado (a la sala solo entra quien está habilitado).
- **Nombre en la lista:** nombre y apellido del postor; si puja por una empresa, solo la razón social. Nunca RUT ni correo.
- **Nombres nunca en el JSON público** (LiteSpeed lo entrega a cualquiera): van por un endpoint de Laravel del panel.
  Arquitectura del latido la dejó a criterio técnico → `public/presencia.php` sin Laravel, token HMAC, archivo en storage.
- **Menú/pie:** enlazar solo lo que tiene página en activosespeciales.colliers.cl (Servicios, Nosotros, privacidad,
  términos, redes), `target=_blank rel=noopener`. Expertos, Propiedades, Investigación, Artículos, Carreras, Accionistas:
  **sin enlace**. Nunca mandar a la portada como relleno. Los enlaces de Configuración → Sitio mandan cuando tienen valor.
- **Favicon** aprobado tal cual (512 px del sitio de producción; bordes suaves, se avisó).

**Why:** criterios de producto que él cerró.
**How to apply:** ver [[progreso-colliers]].
