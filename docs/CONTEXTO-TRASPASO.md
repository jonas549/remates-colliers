# CONTEXTO COMPLETO — Remates Colliers · Fase 3

> Traspaso para **Claude Code en otro equipo**, donde el proyecto no está. Preparado el **05/12/2026** a partir de
> `CLAUDE.md`, `docs/BACKLOG.md`, `docs/PROGRESO.md`, `docs/RENDIMIENTO-SIN-OPCACHE.md`, `docs/MANUAL-DE-PRUEBAS.md`,
> `docs/QA-CHECKLIST.md`, los registros `docs/progreso/*.md` y la memoria persistente de Claude.
>
> ⚠️ **Este archivo NO va al repositorio.** Trae datos del sandbox (nombre de la base, usuario, rutas) que no se
> versionan porque el repositorio es **público**. No contiene contraseñas ni claves: esas las tiene Jonas.

---

## 0. Instrucciones para Claude Code (leer primero)

1. Responde **en español**, directo. Jonas prefiere que le digas **lo que está mal** antes que confirmarle lo que ya
   cree, incluso si el error está en su propio `CLAUDE.md`.
2. Si tienes el repositorio clonado, lee en este orden: `CLAUDE.md` → `docs/PROGRESO.md` → `docs/BACKLOG.md` →
   el último `docs/progreso/AAAA-MM-DD.md` (el último es `2026-10-23.md`; el 05/11 no tiene registro escrito).
   **Si `docs/BACKLOG.md` y `CLAUDE.md` §8/§10 no coinciden, manda `docs/BACKLOG.md`.**
3. **Nunca `git push` a `main` sin aprobación explícita de Jonas.** Cada push despliega al servidor en ≤ 5 minutos.
4. **Objetivo inmediato: salida a producción la semana del 07/12/2026.** Ver §14 (Bloque R) y §15 (pendientes).
5. Las decisiones listadas en §6 están **cerradas**: no se re-litigan.
6. No inventes funcionalidad. Si algo no está definido, va a «Decisiones pendientes» del BACKLOG y se sigue.

---

## 1. Qué es el proyecto

Plataforma de **subastas inmobiliarias en vivo** para **Colliers Chile**. Los postores pujan en vivo mientras ven al
martillero por una transmisión de **YouTube embebida** (iframe).

- **Aplicación a medida en Laravel, sin WordPress** (acta del 25/08). `remates.colliers.cl` queda como página
  informativa y **no se integra**. Esta app es la **fuente de verdad** del catálogo.
- Panel de administración propio, subdominio aparte.
- Diseño: lo entregó **Ángel** con Claude Design (plantillas `<x-dc>` + React/Babel por unpkg). Se **reimplementó**
  en Blade: escritorio 1:1 píxel a píxel (1120, 1280, 1366, 1440); tablet/móvil como referencia visual, pero tiene que
  funcionar bien (criterio: un administrador aprueba una garantía desde el celular).
- Cliente: Colliers. Contacto mencionado: **Sebastián** (lista de campos del registro), **Christopher** (correo con
  el tope de 10 postores concurrentes, infraestructura de Colliers).
- Repositorio: `https://github.com/jonas549/remates-colliers` (**público**). Rama única: `main`.
- Último commit conocido: `1432f23` (05/11/2026, visor de fotos de la ficha), **subido** con aprobación de Jonas.
  91 commits en total.

---

## 2. Stack y entorno

| | |
|---|---|
| Framework | **Laravel 13** + **Fortify** (sin vistas propias; las vistas salen del diseño) |
| Frontend | Blade + CSS propio (sin Tailwind) + **Alpine.js** + Leaflet (mapa), compilado con **Vite** |
| PHP | **8.4** (servidor 8.4.24) · Composer 2.10.2 |
| Base | **MariaDB** en el servidor (sandbox 11.4.13). Local: **SQLite** para desarrollo; MySQL 8.4 de Laragon para `composer test:mysql` y concurrencia |
| Hosting | **BanaHosting**, cPanel / **LiteSpeed** (no Apache, no Nginx). **Hosting compartido, no VPS** |
| Local | Windows + **Laragon** (`http://remates-colliers.test`) |
| Paquetes | `laravel/fortify`, `maatwebsite/excel` 4.0 (no autodescubierto: se registra solo al exportar) |
| Dev | Playwright (con Chrome instalado, `channel: 'chrome'`), pixelmatch, pngjs, PHPUnit 12 |

### Restricciones duras del hosting

- **Sin Supervisor**: no hay procesos persistentes. **Colas por cron** (`queue:work --stop-when-empty`).
- **Vite NO se compila en el servidor**: `public/build/` se commitea. El hook `.githooks/pre-commit` compila y rechaza
  el commit si `public/build` no coincide (se activa con `npm install`, script `prepare` → `git config core.hooksPath .githooks`).
- **El deploy corre `migrate` pero no `db:seed`**: todo dato sembrado va en el comando idempotente `colliers:instalar`.
- **Handler PHP 8.4** versionado en `public/.htaccess` dentro de `<IfModule LiteSpeed>`:
  `application/x-httpd-ea-php84`. El deploy (`git reset --hard`) revierte cambios manuales: todo va por el repo.
- **OPcache APAGADO en el sandbox** (no se activa desde cPanel). **Es BLOQUEANTE para un remate en vivo** (ver §14).
- **No hay GitHub Actions** y no se configuran.
- **Nada de CDN**: fuentes y librerías viajan en el repo. Excepciones aprobadas: iframe de YouTube, mosaicos de
  OpenStreetMap, Google reCAPTCHA v2.

---

## 3. Reglas de negocio confirmadas por el cliente (cerradas)

**Acceso:** subastas visibles públicamente. Para **pujar**: (1) registrado, (2) cuenta aprobada por Colliers,
(3) **garantía aprobada para ese remate**. Todo eso está en una sola clase: `App\Postores\Habilitacion`.

**Registro:** base nueva y vacía; el postor se registra → confirma correo → Colliers revisa y aprueba/rechaza (con
correo). Campos provisionales (~20 del diseño, persona natural/jurídica, documentos), **lista definitiva pendiente del
cliente**. Obligatorios: teléfono, dirección, comuna, región (16 regiones + «Otra / extranjero»); opcionales: fecha de
nacimiento, nacionalidad, estado civil, origen; poder obligatorio para jurídica.

**Garantías:** **10 % del valor mínimo**, configurable (el diseño mostraba ~4 %: manda el acta). **Proceso 100 %
manual y externo** (vale a la vista o transferencia). **NO hay pasarela de pago y no se implementa.** Un administrador
la aprueba a mano. Estados: pendiente, en revisión, aprobada, rechazada.

**Pujas:** **CLP** (la UF solo como referencia visual). Incremento mínimo **CLP 100.000** configurable (global y por
remate). Botones rápidos **100k / 500k / 1M**. Campo «Otro» respetando el mínimo. **Modal de confirmación obligatorio.**
El postor ve si va ganando o lo superaron. Tiempo real.

**Cierre:** temporizador fijo. **NO HAY ANTI-SNIPING** (confirmado en mayúsculas en el acta; no implementarlo «por si
acaso»). Validez por **hora de recepción en el servidor**; adjudicación en T + **margen de liquidación** (2 s por
defecto, configurable; **5 s recomendado sin OPcache**). Cierre anticipado por administrador. Al cerrar: ganador
automático y aviso al adjudicatario y a la administración. Si no se concreta, **se crea una subasta nueva** (no se reabre).

**Streaming:** canal de YouTube dedicado de Colliers, id del video por remate desde el panel. YouTube tiene 10–30 s
de retraso: **el cronómetro y el precio de la plataforma son la fuente oficial** y la pantalla lo dice.

**Reportes:** desempeño comercial, participación, dinámica (tiempo de cierre), generales (volumen, por categoría).
Exportables (CSV y XLSX) y comparables entre períodos. **PDF fuera de alcance.**

**Carga:** máximo **10 postores concurrentes**; **espectadores sin tope** (por eso el tiempo real es un JSON estático).

---

## 4. Arquitectura clave (lo que no se puede romper)

### El punto crítico: dos pujas en el mismo segundo
- `DB::transaction` con **`lockForUpdate` sobre la fila del LOTE** (precio actual, ganador, `cierra_en`), 5 reintentos
  ante deadlock. Endpoint `POST /remates/{remate}/lotes/{lote}/pujas`.
- **MySQL/MariaDB es la fuente de verdad**; el canal de tiempo real solo transmite.
- Tabla `pujas`: **nunca se borra ni se edita** (el modelo lo impide). Solo aceptadas, con hora de servidor (µs), IP, UA.
- **Intentos rechazados** en `puja_intentos`, escritos **fuera de la transacción**.
- **Hora de recepción** desde `REQUEST_TIME_FLOAT` (middleware `HoraRecepcion`), antes de arrancar Laravel.
- **Cierre perezoso:** un lote está cerrado cuando `ahora ≥ cierra_en`. Lo materializa de forma idempotente el primero
  que lo detecta (puja, `GET /remates/{remate}/estado`, carga de página o cron `colliers:liquidar`). Clase `Liquidador`.
- **Reintento de conexión** solo en la puja ante errores 1040/1203/1226/2002/2006, cada 0,5 s hasta 1,5 s.
- Rate limit: 30 pujas/min por postor (decisión de Jonas, 21/10).

### Tiempo real sin websockets
- **JSON estático por remate** servido por LiteSpeed (`/tiempo-real/{slug}.json`), escrito de forma atómica (temporal +
  rename) bajo `flock` por remate; nunca retrocede. Clientes consultan cada ~1 s (sala) / 2 s (ficha pública).
- Capa abstraída `App\Subastas\Difusion\Emisor` (hoy JSON estático; Pusher sería otra clase).
- **Sin identidades en el JSON**: «Postor #N» (orden de inscripción de la garantía). En inglés «Bidder #N».
- `public/hora.php` (sin Laravel) para sincronizar el reloj; `/hora` de respaldo.
- `public/presencia.php` (sin Laravel): latido cada 15 s con token HMAC derivado de `APP_KEY`, archivo por remate en
  `storage/app/presencia`. El JSON público lleva solo el número de conectados; los nombres solo por
  `GET /admin/subastas/{id}/presencia` (administración y martillero del remate). Clase `App\Subastas\PresenciaSala`.
- Emisión **síncrona**, nunca por la cola.
- Lotes con **horario fijo**: cada lote abre a su `abre_en`; la apertura se materializa como el cierre y reescribe el JSON.

### Otros
- **Modelo siempre con lotes** (un remate de una propiedad = un lote; sin navegación de lotes en la UI).
- **RUT cifrado con índice ciego** (HMAC con subclave de `APP_KEY`). **Perder `APP_KEY` = datos ilegibles.**
- **Fechas en UTC** en la base, mostradas en `America/Santiago`. `APP_TIMEZONE=UTC`.
- **Montos como enteros en pesos.**
- `users` guarda credenciales y rol (admin, martillero, editor, postor); datos del postor en `postores`, `empresas`,
  `postor_documentos`.
- **Permisos en un solo lugar:** `App\Autenticacion\Permisos::MAPA` (rutas con `permiso:x`, menú y botones preguntan ahí).
- **2FA por correo** solo para Administración (`Permisos::MAPA['dos_pasos']`). Emergencia:
  `php artisan colliers:codigo-ingreso correo@...`.
- **Idioma:** sitio público en español sin prefijo y en inglés bajo `/en` (rutas registradas dos veces, nombres `en.x`,
  `App\Support\UrlLocalizada`, middleware `EstablecerIdioma`, cookie `idioma`). Textos en `lang/es` y `lang/en` con las
  mismas claves (886 cadenas); JS por `t()`. **Panel y correos siempre en español.**
- **Seguridad:** `ForzarHttps` (301/308 + HSTS 1 año), `CabecerasSeguridad` con CSP (sin scripts en línea;
  `unsafe-eval` por Alpine), reCAPTCHA v2 solo si hay claves, archivos privados en `storage/app/private`.
  `NoIndexar` pone `X-Robots-Tag: noindex, nofollow` **fuera de producción**.
- **Configuración autoadministrable** en tabla `configuraciones`, editable en «05 Configuración» (9 secciones: Remates
  y pujas · Garantías · Correo (SMTP) · Plantillas de correo · Notificaciones · Registro de correos · Seguridad · Sitio ·
  Sistema). Regla: si hay que hacer deploy para cambiar un número, está mal.
- **Migraciones solo aditivas** (nunca renombrar ni borrar columnas), con `down()` siempre.

### Menú del panel
01 Dashboard · 02 Subastas · 03 Postores · 04 Reportes · 05 Configuración · 06 Usuarios (solo administradores).

### Roles
- **Administración:** todo.
- **Martillero:** solo sus remates (listado, «Tus remates», panel en vivo, ficha en modo lectura). Crear/editar/publicar/cancelar es de administración.
- **Editor** (permisos **a confirmar con el cliente**): crear/editar remates, lotes, fotos, documentos, visitas,
  publicar y despublicar, Configuración → Sitio. No ve postores, garantías, reportes, panel en vivo, usuarios.
- **Postor.**

---

## 5. Estado del avance (BACKLOG al 23/10 + 05/11)

| Bloque | Nombre | Estado | Avance |
|---|---|---|---|
| A | Entorno y servidor | Completo | 5/5 |
| T | Diseño a Blade | Completo | 12/12 |
| B | Base Laravel | Completo | 20/20 |
| C | Modelo de datos | Completo | 12/12 |
| J | Motor de subastas ⚠️ | En progreso | 34/38 |
| D | Autenticación y registro | En progreso | 14/17 |
| K | Sala de puja | En progreso | 20/21 |
| I | Remates y lotes + martillero | Completo | 20/20 |
| V | Configuración y SMTP | En progreso | 12/14 |
| G | Postores | Completo | 8/8 |
| H | Garantías | En progreso | 10/12 |
| M | Notificaciones | En progreso | 7/8 |
| N | Sitio público | En progreso | 26/27 (+ visor de fotos 05/11) |
| L | Streaming | Completo | 4/4 |
| E/F | Componentes y panel | En progreso | 3/5 |
| O | Reportes | En progreso | 8/9 |
| P | Seguridad | En progreso | 8/13 |
| Q | QA y carga | Pendiente | 0/6 |
| R | **Despliegue a producción** ⚠️ | Pendiente (**OPcache bloqueante**) | 0/11 |
| S | Documentación | Pendiente | 0/4 |

Casi todo lo que falta en J, D, K, V, H, M, O y P **se prueba en el sandbox (Jonas)** o **espera al cliente**.

Pruebas al 23/10: **PHPUnit 237** (SQLite 235 + 2 saltadas; MySQL 237/237). Navegador: `recorrido-roles` 58/58,
`registro-acceso` 33/33. El 05/11 se agregó `tools/comparar/galeria-visor.mjs`.

### Historial corto
- 15/09: Bloque T cerrado (11 pantallas 1:1), infraestructura de deploy.
- 16/09: servidor conectado, hook de assets, C completo, J núcleo con concurrencia real, D, K.
- 17/09: rendimiento sin OPcache, K, I, V, G, H, M, N, O; QA de Jonas en sandbox (37 casos OK).
- 20/09: QA de Jonas, 8 puntos (martillero, cierre anticipado, registro que no pierde nada, subasta de prueba, «06 Usuarios», habilitación única).
- 21/09: folio demasiado largo (500 en sandbox), `composer test:mysql`, `1040 Too many connections`, reintento en la puja, experiencia de prueba sin URL, sandbox sin clave, recorrido de los tres roles.
- 18/10: favicon, menú/pie al sitio corporativo, presencia en la sala.
- 20/10: sitio público en inglés.
- 21/10: QA de Jonas en sandbox (18 hallazgos en 4 grupos): aviso de conexión, HTTPS, CSP, SEO, etc.
- 22/10: cabecera/pie, rol Editor, 2FA, reCAPTCHA v2 (reemplaza Turnstile), 16 regiones, medición por tramos → **hallazgo: sin OPcache se pierden pujas**.
- 23/10: documentos al día, límite de envíos del registro (20/h por IP), OPcache declarado bloqueante. Push.
- 05/11: visor de fotos de la ficha (las miniaturas no hacían nada). Push aprobado.

---

## 6. Decisiones cerradas por Jonas (no re-litigar)

**15–16/09:** Laravel 13 + Fortify; modelo siempre con lotes; JSON estático; margen 2 s configurable; WordPress fuera;
orden T → B → C → J → D → K → I → V → G → H → M → N → L → E/F → O → P → Q → R → S; pantallas de autenticación sin diseño
reutilizan el diseño del Login (`x-acceso.marco`); bloqueo tras 5 intentos durante 15 min con el contador **en tabla**;
sandbox con `APP_ENV=staging`; `colliers:remate-demo` se niega en production; OpenStreetMap en gris; fotos de muestra
Unsplash (créditos en `public/img/demo/CREDITOS.md`).

**Alcance del diseño:** DENTRO: «avísame», recordatorio, `.ics`, mapa, documentos, recomendados, canal de Colliers.
FUERA: favoritos, agendar visita (→ «Coordinar visita» por correo), contador «personas viendo», PDF de reportes.
Filtro «Garantía requerida» oculto (activable).

**20/09:** martillero solo sus remates; «06 Usuarios» separado (cuentas internas no se borran, se desactivan);
habilitación única construida **apagada y con monto vacío** (lo fija el cliente; no se activa sin monto); PDF de
reportes fuera; subastas de prueba solo fuera de producción y sin tocar sitio público, reportes ni correos.
**«Cerrar el remate completo»: NO implementar todavía** (lo decide Jonas).

**21/09:** sandbox de acceso libre (sin clave), noindex fuera de producción. Criterio general: **«esto es para
clientes. Si algo necesita que alguien escriba una URL o sepa algo que la pantalla no dice, está mal»**; ninguna
pantalla muestra un estado falso.

**17/09 (correos):** sin correo de «puja superada»; al cerrar el lote, «Resultado del lote» a quienes no ganaron;
un solo resumen a la administración al cerrar el remate; la bienvenida es el correo de confirmación.

**18/10:** presencia solo en la sala; postor ve el número, martillero/admin ven nombres (nombre y apellido o razón
social, nunca RUT ni correo); nombres nunca en el JSON público; menú/pie enlazan solo páginas reales de
activosespeciales.colliers.cl en pestaña nueva; favicon aprobado.

**20/10 (inglés):** solo el exterior; `/en`; cookie que solo actúa al entrar por `/`; conmutador en todas las cabeceras;
correos siempre en español; contenido del panel en español también en `/en`; documentos «(in Spanish)». Glosario:
auction, lot, bidder, auctioneer, bid deposit, bid, awarded, seller (principal), starting price, minimum bid increment,
deposit deadline, bank draft (vale a la vista), auction terms and conditions.

**21/10:** límite de pujas 30/min; porcentaje «+7,3%» sin texto «sobre la base»; el video viaja en el estado y aparece
sin recargar; imagen para compartir = archivo reemplazable (`public/img/compartir.png` o `compartir.jpg`).

**22/10:** 2FA solo Administración; rol Editor (permisos a confirmar); pie igual al corporativo (contacto con el
correo de Configuración, Facebook agregado); ficha sin bloque de visitas vacío.

**23/10:** **OPcache es BLOQUEANTE para el remate en vivo; lo activa Jonas; no se toca el motor.** La «puja en vuelo»
es una propuesta **condicionada** (solo si con OPcache activo se vuelven a perder pujas).

### Supuestos vigentes (mientras el cliente no defina)
Garantía por remate sobre la suma de bases · horario fijo de lotes · cierre anticipado adjudica la mejor puja ·
una empresa = una cuenta · una persona = una cuenta (RUT único) · feed «Postor #N» · edición de condiciones solo antes de
abrir el primer lote · reportes por lote terminado.

---

## 7. Reglas de trabajo con Jonas

- **Sin push a `main` hasta aprobación explícita.** Commit local está bien.
- **Nunca reescribir historial ni `push --force`.** Nunca commitear `.env`. Nada de secretos, nombres de base ni
  usuarios en archivos versionados.
- **Cada tarea terminada actualiza `docs/BACKLOG.md` en el mismo commit** (casilla, conteo, «Dónde vamos»,
  decisiones). Al cerrar el día: `docs/PROGRESO.md` + `docs/progreso/AAAA-MM-DD.md`.
- **`[x]` solo verificado ejecutándolo** (pruebas, arnés o recorrido en navegador). Leer código no cuenta. Lo que
  solo se comprueba en el servidor queda `[ ]` con «(Jonas)».
- **Antes de decir «listo»: `node tools/comparar/recorrido-roles.mjs` en verde.** Los recorridos hacen clics; no
  escriben URL. Elegir siempre por folio o texto visible, nunca «la primera tarjeta».
- **Nada de agentes de QA**: las pruebas finales las hace Jonas.
- **Pasos para el servidor:** numerados, con comandos exactos para pegar en la terminal de cPanel y la salida
  esperada, sin explicaciones largas. Nunca dar por hecho algo del servidor sin su salida.
- **Arnés visual liviano:** un proceso por ancho (`--anchos N`), escritorio primero, avisar antes para que libere
  memoria, apagar servidores al terminar.
- Decisiones reversibles y de bajo riesgo: se toman y se reportan. Se pregunta solo por reglas de negocio, modelo de
  datos o acciones irreversibles. Pantallas que el diseño no tiene: se pregunta.
- Si un cambio necesita que Jonas corra algo en el servidor, **avisarlo explícitamente**.
- Commits con mensaje descriptivo en español, uno por bloque o punto.

---

## 8. Instalar el proyecto en otro equipo

```bash
git clone https://github.com/jonas549/remates-colliers.git
cd remates-colliers
composer install
npm install                       # activa el hook pre-commit (script "prepare")
cp .env.example .env
# Local rápido con SQLite: DB_CONNECTION=sqlite y crear database/database.sqlite
php artisan key:generate          # SOLO en local. En el servidor jamás regenerarla
php artisan migrate:fresh --seed  # el seeder de desarrollo solo corre en local/testing
npm run build
php artisan serve                 # http://127.0.0.1:8000
```

Requisitos: PHP 8.4 con extensiones (pdo_mysql, pdo_sqlite, mbstring, gd, zip, xmlwriter, iconv, simplexml,
xmlreader, zlib, intl recomendable), Composer, Node, Chrome instalado (para los recorridos). En Windows, Laragon.

**Lo que NO está en el repo** (y no habrá en el otro equipo): los prototipos `colliers-subastas-invitado-main/` y
`colliers-subastas-usuario-main/` (necesarios para el arnés 1:1), el acta del 18/08 (`Reunión Colliers Fase 3 -
Preguntas clave .docx`), el acta del 25/08, la evidencia de QA zip y el `.env` real. Sin los prototipos no se puede
correr `npm run comparar`; el resto funciona.

### Cuentas del seeder (solo local; clave de todas: `colliers-local-2026`)
- Administración: `admin@colliers.test` en `/admin/ingresar` (el 2FA en local va al log; `tools/comparar/segundo-factor.mjs` lo lee).
- Martillero: `mossandon@colliers.test` · Editor: `editor@colliers.test`.
- Postores aprobados con garantía en el remate en vivo `apoquindo`: `mpgonzalez@correo.test`, `contacto@andes.test`,
  `camila.ortiz@correo.test`. En revisión: `rsalas@correo.test`.
- Entrada directa local: `/revision/entrar/{rol}` (y `?usuario=correo`); índice `/revision` (solo local).
- Correos en local: `storage/logs/laravel.log` (`MAIL_MAILER=log`).

---

## 9. Comandos

### Artisan propios (`app/Console/Commands`)
| Comando | Para qué |
|---|---|
| `colliers:instalar` | Idempotente. Siembra configuración por defecto, plantillas, catálogos; crea el primer admin con `COLLIERS_ADMIN_*` si no hay. **Todo paso de instalación futuro va aquí**, nunca manual |
| `colliers:puede-desplegar` | Sale **75** = no desplegar: archivo `storage/app/bloquear-deploy`, o remate en curso / que abre en los próximos 30 min |
| `colliers:diagnostico` | Extensiones, entorno, base (incl. conexiones y límites), permisos, assets, cachés, latido del cron, margen bajo, `post_max_size`, dependencias de desarrollo |
| `colliers:liquidar` | Respaldo del cierre perezoso (cada minuto por el programador) |
| `colliers:crear-usuario admin\|martillero\|editor correo Nombre` | Usuario interno con clave temporal de un solo uso |
| `colliers:codigo-ingreso correo` | Emergencia: código 2FA por terminal si el correo del servidor no funciona |
| `colliers:remate-demo [--martillero=correo]` | Remate de demostración (3 lotes, postores aprobados). **Se niega en production** |
| `colliers:actualizar-uf` | UF desde mindicador.cl (cada hora si la fuente es automática) |
| `colliers:recordatorios` | Recordatorios antes del remate (cada 10 min) |
| `colliers:limpiar-temporales` | Borra adjuntos de registros abandonados (04:10 diario) |

### Programador (`routes/console.php`) — UNA sola línea de cron: `schedule:run` cada minuto
Latido del programador · `colliers:liquidar` (1 min) · `queue:work --stop-when-empty --max-time=50 --tries=3 --backoff=60`
(1 min) · `colliers:actualizar-uf` (hora) · `colliers:recordatorios` (10 min) · `colliers:limpiar-temporales` (04:10).
**Toda tarea periódica nueva va aquí, nunca como cron adicional.**

### Pruebas
```bash
composer test                                  # PHPUnit en SQLite (config:clear + artisan test)
composer test:mysql                            # misma suite contra MySQL estricto (phpunit.mysql.xml)
PRUEBAS_DB_PORT=3307 composer test:mysql       # si el MySQL de Laragon escucha en el 3307
```
**Antes de subir algo que escribe en la base, correr también `composer test:mysql`**: SQLite no valida el largo de
`VARCHAR` (así se escapó el folio de 22 caracteres).

MySQL de Laragon a mano:
`C:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysqld.exe --defaults-file=.../my.ini` y apagar con `mysqladmin -uroot shutdown`.

### Recorridos en navegador (`tools/comparar/*.mjs`, Chrome real con Playwright, contra `php artisan serve`)
- **`recorrido-roles.mjs`** (admin, martillero, dos postores y espectador, solo clics) — obligatorio antes de «listo».
- `registro-acceso.mjs`, `sala-real.mjs` (sala contra el motor; reinicia la base local), `panel-remates.mjs`,
  `panel-configuracion.mjs`, `panel-usuarios.mjs`, `rol-editor.mjs`, `dos-pasos.mjs`, `seguridad.mjs` (CSP),
  `captcha.mjs`, `ingles.mjs`, `sitio-publico.mjs`, `filtros-interaccion.mjs`, `cuenta-postor.mjs`,
  `recorrido-garantia.mjs`, `reportes.mjs`, `cierre-espectador.mjs`, `qa-visibles.mjs`, `galeria-visor.mjs`,
  `ingreso-servidor.mjs` (staging en local: `COLLIERS_FORZAR_HTTPS=false COLLIERS_CODIGO_POR_LOG=true`),
  `antes-despues.mjs antes|despues`, `sin-original.mjs`, `usabilidad.mjs`.
- Ayudante: `php tools/comparar/sala-ayudante.php reiniciar` (base desde cero, solo local) y
  `php tools/comparar/sala-ayudante.php codigo CORREO` (último código 2FA del log).
- Uno a la vez; cerrar Chrome al terminar.

### Arnés visual 1:1 (necesita los prototipos e internet)
```bash
php -S 127.0.0.1:8081 -t .                     # prototipos
php artisan serve                              # aplicación
npm run comparar -- <pantalla> --anchos 1440   # DETALLE=1 para zonas y táctiles; un ancho por proceso
```
Salida: `tools/comparar/salida/<pantalla>/<variante>/<ancho>-{original,laravel,diff}.png`. Comparación 1:1 de la sala:
`?demo=1` (solo local).

### Concurrencia y rendimiento (local; Apache de Laragon + mod_php, NUNCA `artisan serve`)
```bash
php tools/concurrencia/servidor.php            # puerto 8090, OPcache, config en caché
php tools/concurrencia/prueba.php 20           # recrea la base colliers_concurrencia y verifica invariantes
CONCURRENCIA_OPCACHE=0 CONCURRENCIA_NUCLEOS=2 php tools/concurrencia/servidor.php
php tools/rendimiento/medir.php 10 5
php tools/rendimiento/tramos.php 6             # tramos de la puja (Server-Timing con COLLIERS_MEDIR_PUJA=true)
CONCURRENCIA_MARGEN=5 php tools/concurrencia/prueba.php 10
```
⚠️ `prueba.php` y `medir.php` **recrean su base: nunca apuntarlos al sandbox ni a producción.**
Para el servidor real (solo GET, sin tocar datos):
`php tools/sandbox/medir-servidor.php https://rematescolliers.sandboxdelta.com`

### Git y build
```bash
npm run build                  # si tocas resources/css|js|fonts, vite.config.js o package*.json
git add -A public/build        # el build va en el commit (el hook lo verifica)
git commit -m "..."            # mensaje en español; NO push sin aprobación de Jonas
```

---

## 10. Servidor sandbox y deploy

| | |
|---|---|
| Dominio | `https://rematescolliers.sandboxdelta.com` (acceso libre, noindex) |
| Ruta | `/home/oywadfan/remates-colliers` · Document Root `/home/oywadfan/remates-colliers/public` |
| Base | MariaDB **11.4.13**, base `<base-sandbox>`, usuario `<usuario-sandbox>` (la contraseña la pone Jonas; **nunca pedirla ni escribirla**) |
| Git en el servidor | alias SSH **`github-colliers`** (hay otro proyecto en ese servidor; **no usar `github.com`**): `git@github-colliers:jonas549/remates-colliers.git` |
| Handler | `application/x-httpd-ea-php84` (versionado en `public/.htaccess`) |
| Entorno | `APP_ENV=staging` |
| PHP en terminal | si `php -v` no da 8.4: `/opt/cpanel/ea-php84/root/usr/bin/php` |

### Cómo se despliega
1. Push a `main` (con aprobación de Jonas).
2. Cron cada **5 minutos**: `~/scripts/deploy-colliers.sh`.
3. El script: `php artisan colliers:puede-desplegar` (si sale 75, termina y reintenta en el próximo ciclo; tolera que el
   comando no exista) → `git reset --hard origin/main` → `composer install` (ideal: `--no-dev --optimize-autoloader`)
   → `php artisan migrate --force` → `php artisan optimize:clear` → `php artisan colliers:instalar` → `php artisan optimize`.
4. Log: `~/scripts/deploy-colliers.log` (`tail -n 30 ~/scripts/deploy-colliers.log`).
5. Cron aparte cada minuto: `cd /home/oywadfan/remates-colliers && php artisan schedule:run >> /dev/null 2>&1`
   (con la ruta completa del PHP 8.4).

Claude **no** tiene acceso al servidor: solo lo ve por HTTP (curl). No puede leer el log de deploy ni entrar al panel.
Para saber si un deploy entró: comparar el nombre de los assets en `/build/assets/app-*.js` con `public/build/manifest.json`
local. Deploy observado: entra ~4 min después del push.

### Instalación inicial que se hizo en el sandbox (sirve de plantilla para producción)
1. Clonar con `github-colliers` en la ruta.
2. `.env` completo (ver §14.2).
3. `composer install --no-dev --optimize-autoloader`
4. `php artisan key:generate` **(una sola vez; respaldar `APP_KEY` al instante)**
5. `php artisan migrate --force`
6. Permisos de escritura de `storage` y `bootstrap/cache`
7. `php artisan storage:link`
8. `php artisan colliers:instalar`
9. `php artisan optimize`
10. `php artisan colliers:diagnostico` (tras 2–3 min debe mostrar el latido del cron OK)
11. Document Root apuntando a `/public`; cron de deploy y cron de `schedule:run`.

---

## 11. Riesgos conocidos

1. 🛑 **OPcache apagado = pujas válidas perdidas.** Medido el 22/10 (escenario D: pujas 400 ms antes de T y
   liquidaciones en T + margen, 2 núcleos): sin OPcache se perdieron 2–7 pujas con 10 postores y margen 2 s, 8 con 20,
   11 con 20 y margen 5 s; **con OPcache, 0**. ~95 % del tiempo es compilar Laravel (607 archivos, ~7 MB de PHP por
   petición). **Ningún margen lo arregla. No se hace un remate en vivo sin OPcache.**
2. ⚠️ **La base compartida deja de aceptar conexiones** (sandbox 21/09: `1040 Too many connections`, `2002`). Si pasa en
   un remate, ninguna puja entra mientras dure, el lote cierra igual. Hay que medir `max_connections` /
   `max_user_connections`, pedir el límite al hosting de producción, definir con Colliers qué dicen las bases si la
   plataforma falla, y bajar «espectadores que avisan» del 100 % (recomendado 10 %).
3. **`APP_KEY`**: si se pierde o regenera, el RUT cifrado y el índice ciego quedan ilegibles. **Nunca `key:generate` dos veces en un servidor.**
4. **2FA sin correo saliente** = nadie de Administración entra. Probar el SMTP **antes**.
5. `post_max_size` bajo: el registro (3 documentos de 5 MB) no llega. Recomendado `post_max_size=64M`, `upload_max_filesize=20M`.

---

## 12. Trampas del entorno (ya nos pasaron)

- **Git Bash:** `sed` y `node -e` se comen las barras invertidas de PHP (`\App\...`): editar PHP con la herramienta
  Edit. Backticks dentro de comillas dobles se ejecutan; heredocs largos fallan → escribir el script con Write.
  Argumentos que empiezan con `/` se convierten en rutas de Windows (`/en` → `C:/Program Files/Git/en`): usar
  `MSYS_NO_PATHCONV=1` o quitar la barra. `sed` falla con emojis.
- **`python` abre la tienda de Windows y cuelga**: no usarlo.
- **Detener `php artisan serve` deja vivo el `php -S` hijo** en el puerto: cerrar lo que escuche antes de levantar otro.
- **Playwright:** `channel: 'chrome'`, `waitUntil: 'load'` (no `networkidle`: YouTube nunca queda inactivo),
  `clock.setFixedTime` (no `pauseAt`).
- Comentarios CSS con `*/` dentro rompen el build de Vite.
- Medición a 375 px puede dar 43,99 px mientras cargan fuentes: repetir antes de dar por mala un área táctil.
- Blade no reconoce una directiva pegada a una palabra (`texto@endif`).
- `assertSessionHasErrors` reinicia la sesión; `$request->file()` cachea archivos; `UploadedFile::fake()->create('x.pdf')`
  son bytes al azar (la regla `mimes` mira el contenido).
- Arreglos con `+` en PHP conservan la clave de la izquierda: usar `array_replace`.
- GD descomprime la foto entera (~5 bytes por píxel): `App\Support\Imagenes` calcula la memoria antes.
- Borrar un usuario exige borrar su rastro (`access_logs`, `notificaciones_log` con `restrict`).
- Las pruebas no escriben en el `storage` real (presencia con carpeta por proceso).
- mod_php es multihilo: leer `.env` por petición no es seguro → configuración en caché.
- Windows: `public/storage` no lo detecta `is_dir`; `rename` sobre archivo retenido falla (el emisor reintenta).
- Antes de refactorizar vistas: foto del HTML de todas las páginas con hora y base fijas y comparar antes/después.
- Para saber si una diferencia del arnés es nueva: medir el commit anterior (`git stash -u`, checkout, medir, volver).

---

## 13. Mapa de documentos del repo

| Archivo | Qué es |
|---|---|
| `CLAUDE.md` | Reglas del proyecto (§3 negocio, §4 entorno, §5 punto crítico, §6 técnicas, §7 decisiones) |
| `docs/BACKLOG.md` | **Estado vivo** de cada tarea, decisiones pendientes y supuestos |
| `docs/PROGRESO.md` | Punto de retome: §0 estado, §1 jornadas, §2 respaldos, reglas y trampas |
| `docs/progreso/AAAA-MM-DD.md` | Registro de cada jornada (15/09, 16/09, 17/09, 20/09, 21/09, 18/10, 20/10, 21/10, 22/10, 23/10) |
| `docs/RENDIMIENTO-SIN-OPCACHE.md` | Mediciones y por qué OPcache es bloqueante (§9 manda) |
| `docs/MANUAL-DE-PRUEBAS.md` | Paso a paso para probar en el sandbox (preparar servidor, configurar, remate, postores, pujas) |
| `docs/QA-CHECKLIST.md` | 60+ casos de QA (QA-01 … ) con resultado |
| `docs/qa/2026-09-17-sandbox/REPORTE.md` | QA de Jonas del 17/09 con capturas |
| `docs/progreso/2026-09-21.md` §11 | Plan de prueba de los tres roles en el sandbox |
| `public/img/demo/CREDITOS.md` | Créditos de las fotos de muestra |

---

## 14. Bloque R — Salida a producción (lo de la semana que viene)

### 14.1 Lista del BACKLOG (todas `[ ]`)
- [ ] Dominio definitivo (subdominio de Colliers) y HTTPS
- [ ] `.env` de producción: `APP_DEBUG=false`, `APP_ENV=production` (así el sitio se indexa)
- [ ] Handler PHP 8.4 activo
- [ ] Respaldo de `APP_KEY` y `.env` fuera del servidor
- [ ] Respaldo periódico de la base
- [ ] Bloqueo de deploy con remate en curso activo en el script (`colliers:puede-desplegar`)
- [ ] Verificación con `colliers:diagnostico`
- [ ] Riesgo de conexiones a la base (ver §11.2)
- [ ] 🛑 **OPcache activo** en el servidor del remate. Se da por cumplido cuando (1) el panel, Configuración → Sistema,
      dice **«OPcache (web): Activo»** (no basta `php -m` en la terminal: la consola puede usar otro PHP), y (2) se
      repite la medición con OPcache (`COLLIERS_MEDIR_PUJA=true`, `tools/sandbox/medir-servidor.php`) **sin pujas perdidas**.
      Si cPanel tiene «Select PHP Version» (CloudLinux), OPcache es una casilla; eso implica cambiar el handler a
      `alt-php84` en `public/.htaccess` (versionado) y probarlo antes en el sandbox.
- [ ] «Puja en vuelo»: **solo** si con OPcache se vuelven a perder pujas (diseño en `docs/progreso/2026-10-22.md`)
- [ ] Verificar OPcache en producción antes del primer remate real y fijar el margen según la latencia medida

### 14.2 `.env` de producción (plantilla sin secretos)
```
APP_NAME="Remates Colliers"
APP_ENV=production
APP_KEY=                      # key:generate UNA vez y respaldar
APP_DEBUG=false
APP_URL=https://<subdominio-definitivo>
APP_LOCALE=es
APP_FALLBACK_LOCALE=es
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=warning
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=<base>
DB_USERNAME=<usuario>
DB_PASSWORD=<la pone Jonas>
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
CACHE_STORE=database
QUEUE_CONNECTION=database
MAIL_MAILER=log               # el SMTP real se configura desde el panel (Configuración → Correo)
MAIL_FROM_ADDRESS="remates@colliers.cl"
COLLIERS_ADMIN_NOMBRE="Administrador Colliers"
COLLIERS_ADMIN_EMAIL=<correo>
COLLIERS_ADMIN_CLAVE=<12+ caracteres; borrar después del primer ingreso>
COLLIERS_LIMITE_POST=
COLLIERS_SITIO_PRODUCCION=https://activosespeciales.colliers.cl
COLLIERS_ZONA_VISUALIZACION=America/Santiago
RECAPTCHA_SITE_KEY=<dominio de producción registrado en la consola de reCAPTCHA>
RECAPTCHA_SECRET_KEY=
```
Con `APP_ENV=production`: desaparece el noindex, la franja «Crear subasta de prueba» no aparece y
`colliers:remate-demo` se niega. `ForzarHttps`, HSTS y CSP quedan activos por defecto.

### 14.3 Orden sugerido para la salida
1. Definir hosting/dominio de producción y confirmar que **OPcache para la web** se puede activar ahí. Si no, no hay remate en vivo.
2. Crear base y usuario MariaDB; medir/pedir `max_user_connections`.
3. Deploy key + alias SSH (como `github-colliers`), clonar, `.env`, instalación inicial (§10).
4. Handler PHP en `public/.htaccess` (si el de producción no es `ea-php84`, cambiarlo por commit, probado antes en sandbox).
5. MultiPHP INI: `post_max_size=64M`, `upload_max_filesize=20M`; OPcache activo.
6. Script de deploy con `colliers:puede-desplegar` antes del reset y `colliers:instalar` + `optimize` después; cron de
   deploy y cron de `schedule:run`.
7. Panel → Configuración → Correo: SMTP real, «Probar conexión» y «Enviar correo de prueba» **que llegue** (sin esto el 2FA deja fuera a Administración).
8. Configuración → Remates y pujas: margen de liquidación (5 s si hay dudas), espectadores que avisan 10 %.
9. Datos bancarios, contacto, enlaces, textos legales, UF.
10. `colliers:diagnostico` limpio; Configuración → Sistema con OPcache Activo, cron < 3 min, cola OK.
11. Medición con `tools/sandbox/medir-servidor.php https://<dominio>` y prueba de punta a punta con los tres roles.
12. Respaldos: `APP_KEY` + `.env` fuera del servidor; respaldo periódico de la base.
13. Borrar `COLLIERS_ADMIN_CLAVE` del `.env` tras el primer ingreso.

### 14.4 Bloque S (documentación, pendiente)
Manual del administrador y del martillero · Guía del postor · Documentación técnica · Procedimiento de operación del
servidor (deploy, bloqueo, respaldo, diagnóstico).

---

## 15. Pendientes

### De Jonas en el sandbox
OPcache + medición · claves `RECAPTCHA_SITE_KEY` / `RECAPTCHA_SECRET_KEY` (dominio registrado) · probar el código 2FA
(y «recordar dispositivo» / olvidarlo en Sesiones activas) · crear un Editor y recorrerlo · sala con video y presencia
bajo LiteSpeed · log de la CSP sin «CSP bloqueó» · `post_max_size` / `upload_max_filesize` · imagen de 1200 × 630 de
Colliers · descargas de reportes (extensiones zip/xmlwriter/iconv/simplexml/xmlreader/zlib) · SMTP real y entrega en
bandeja · paso automático al siguiente lote y cierre anticipado con ganador real · transporte con espectadores simulados ·
medición de límites (EP, CPU, `max_execution_time`, cron, HTTP saliente) · primer ingreso del admin (D) · revisión de
las pantallas nuevas de Configuración por Ángel.

### Necesitan decisión de Jonas
«Cerrar el remate completo» (no implementar todavía) · selector de comuna dependiente de la región · leer cuenta y
garantía antes del bloqueo del lote (después de medir con OPcache) · ¿sirven así el mensaje del martillero, el
formulario «Crear subasta» (REGIÓN agregada, garantía en %) y las descargas CSV/XLSX? · activar el filtro «Garantía
requerida» · qué se revisa en «Revisión de registros de acceso» (P) · qué dicen las bases si la plataforma falla
durante un remate · subir el acta del 25/08.

### Del cliente (no bloquean)
Campos exactos del registro · máquina de estados única (propuesta del 15/09 en `CLAUDE.md` §7) · cierre anticipado
(¿adjudica o anula?) · varios lotes: garantía por remate o lote y base del 10 % · varios lotes: horario fijo o
encadenado · identidad en el feed · destino de la garantía del perdedor · monto de la habilitación única · permisos del
Editor · gráficos y columnas de reportes · registro de extranjeros sin RUT · texto «la versión en español rige»
(`remate.documentos.version_que_rige`) · lista de términos en inglés.

### Código sin decisión pendiente, pero grande (no hecho)
P: auditoría de policies y consultas filtradas por dueño en todos los controladores · E/F: extraer componentes Blade y
tablas/formularios reutilizables (exige el arnés 1:1 completo, que necesita los prototipos) · S: los cuatro documentos ·
Q: carga, punta a punta en sandbox, varios lotes, arnés sobre datos reales.

---

## 16. Contradicciones y cosas desactualizadas que hay que saber

1. **`CLAUDE.md` §4 dice «el código no puede depender de OPcache»**; desde el 23/10 Jonas decidió que **OPcache es
   bloqueante**. Manda la decisión del 23/10. `CLAUDE.md` no se editó (es el archivo de reglas de Jonas): conviene
   corregirlo antes de producción para que ninguna sesión futura lo lea al revés.
2. **`CLAUDE.md` §8 y §10 están desactualizados** (dicen I, V, G… «Pendiente»). Manda `docs/BACKLOG.md`.
3. **`docs/PROGRESO.md` y el BACKLOG llegan al 23/10**; lo del 05/11 (visor de fotos, subido) está solo en el BACKLOG
   (bloque N y «Dónde vamos»), sin `docs/progreso/2026-11-05.md`. La línea del 05/11 en el BACKLOG dice «en local y sin
   push», pero ya se subió.
4. `.env.example` trae `DB_CONNECTION=mysql`, pero el desarrollo local se hizo con SQLite.
5. `README.md` es el genérico de Laravel (no documenta nada del proyecto).
6. Varios ítems del BACKLOG que dependen del sandbox llevan semanas en `[ ]` (OPcache, reCAPTCHA, 2FA, SMTP real): antes
   de producción hay que cerrarlos o declarar explícitamente que se salta.
