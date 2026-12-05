---
name: servidor-sandbox-colliers
description: "Datos no secretos del sandbox de Colliers (dominio, base, usuario, alias SSH, handler PHP, MariaDB) y su estado verificado; no van al repo público"
metadata: 
  node_type: memory
  type: reference
  originSessionId: 747b4315-b434-45d4-bf0a-6076af2945ab
  modified: 2026-10-20T20:08:38.916Z
---

Datos del sandbox (Jonas, 15–16/09/2026):

- Dominio: `rematescolliers.sandboxdelta.com` (https), de acceso libre desde el 21/09 (la clave `COLLIERS_ACCESO_CLAVE` se quitó; noindex fuera de producción)
- Base MariaDB **11.4.13**: `<base-sandbox>`; usuario `<usuario-sandbox>` (contraseña la pone Jonas; nunca pedirla ni escribirla)
- Ruta: `/home/oywadfan/remates-colliers`; Document Root: `/home/oywadfan/remates-colliers/public`
- Clonar con alias SSH `github-colliers` (hay otro proyecto en ese servidor; no usar `github.com`)
- Handler PHP 8.4 en cPanel/LiteSpeed: `application/x-httpd-ea-php84` (versionado en `public/.htaccess`; Jonas quitó el bloque que lo reaplicaba en su script)
- Deploy: cron cada 5 min con `git reset --hard`, `colliers:puede-desplegar` antes y `colliers:instalar` después; cron de `schedule:run` cada minuto
- Verificado 16/09: diagnóstico sin avisos, latido del cron a 38 s, migraciones de C en `Ran` (entonces con clave de acceso; ya no tiene)
- Hecho después: `APP_ENV=staging` y cabeceras LiteSpeed del JSON (17/09). OPcache apagado y no activable desde cPanel
- Deploy observado el 20/10: entró 4 min después del push. Claude solo ve el sandbox por HTTP (curl): NO puede leer
  `~/scripts/deploy-colliers.log` ni correr comandos ni entrar al panel (sin credenciales). Lo del servidor lo confirma Jonas.
- Al 20/10 el sandbox no tenía remates publicados: para probar fichas o la sala hay que crear una subasta de prueba desde el panel.
- Para saber si un deploy ya entró: buscar algo nuevo por HTTP (p. ej. el nombre de los assets en `/build/assets/app-*.js`
  contra `public/build/manifest.json` local).

**Why:** el repositorio es público; estos datos no se versionan.
**How to apply:** usarlos al dar pasos para el servidor. Cualquier cambio manual en archivos versionados se pierde con el deploy: todo va por el repo. Ver [[progreso-colliers]].
