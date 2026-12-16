// Lotes de cada subasta en el panel y en el sitio público (observación de TI, 12/2026), en navegador real y con capturas.
//
// Requiere la aplicación en local (APP_ENV=local) con un remate publicado de 3 lotes y otro de 5.
//   LARAVEL_URL=http://127.0.0.1:8000 TRES=R-2026-141 CINCO=R-2026-142 node tools/comparar/orden-lotes.mjs
// Las capturas quedan en storage/app/private/capturas-orden-lotes/.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';

const URL = process.env.LARAVEL_URL || 'http://127.0.0.1:8000';
const TRES = process.env.TRES || 'R-2026-141';
const CINCO = process.env.CINCO || 'R-2026-142';
const SALIDA = path.resolve('storage/app/private/capturas-orden-lotes');
fs.mkdirSync(SALIDA, { recursive: true });
let fallas = 0;
const comprobar = (nombre, ok, detalle = '') => {
    if (!ok) fallas++;
    console.log(`${ok ? 'OK   ' : 'FALLA'} ${nombre}${detalle ? '  (' + detalle + ')' : ''}`);
};
const desborde = (p) => p.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
const alto = async (l) => Math.round((await l.boundingBox())?.height ?? 0);

const navegador = await chromium.launch({ channel: 'chrome' });
for (const [equipo, ancho, altoVentana] of [['escritorio', 1440, 900], ['celular', 375, 812]]) {
    const movil = ancho < 760;
    const contexto = await navegador.newContext({ viewport: { width: ancho, height: altoVentana }, hasTouch: movil, deviceScaleFactor: movil ? 2 : 1, locale: 'es-CL', timezoneId: 'America/Santiago' });
    const p = await contexto.newPage();
    const errores = [];
    p.on('pageerror', (e) => errores.push(e.message));
    // Con las animaciones de entrada terminadas: si no, la página sale a medio aparecer.
    const captura = async (nombre, donde = p) => {
        await p.waitForTimeout(900);
        await donde.screenshot({ path: path.join(SALIDA, `${nombre}-${equipo}.png`) });
    };

    // ── Sitio público ──
    await p.goto(URL, { waitUntil: 'load' });
    const tarjeta = (folioTitulo) => p.locator('.tarjeta', { hasText: folioTitulo });
    const t3 = tarjeta('Cartera Providencia y Ñuñoa');
    const t5 = tarjeta('Cartera Santiago Centro');
    // Las tarjetas se muestran de a 6.
    while (await p.locator('.listado__mas button').count()) await p.locator('.listado__mas button').click();
    await t3.scrollIntoViewIfNeeded();
    comprobar(`${equipo}: la tarjeta de 3 lotes nombra las 3 direcciones`, (await t3.locator('.tarjeta__lotes li').count()) === 3, (await t3.locator('.tarjeta__lotes').innerText()).replace(/\n/g, ' | '));
    comprobar(`${equipo}: la de 5 nombra 3 y dice «y 2 más»`, (await t5.locator('.tarjeta__lotes li').count()) === 4 && (await t5.innerText()).includes('y 2 más'));
    comprobar(`${equipo}: la tarjeta dice que el precio base es el de los 3 lotes`, (await t3.locator('.tarjeta__precio-etiqueta').innerText()) === 'PRECIO BASE DE LOS 3 LOTES');
    const deUno = p.locator('.tarjeta').filter({ hasNot: p.locator('.tarjeta__lotes') }).first();
    comprobar(`${equipo}: con un solo lote sigue diciendo «PRECIO BASE»`, (await deUno.locator('.tarjeta__precio-etiqueta').innerText()) === 'PRECIO BASE');
    comprobar(`${equipo}: listado sin scroll horizontal`, (await desborde(p)) <= 0);
    await p.waitForTimeout(600);
    await captura('4-tarjeta-listado-publico', t3);
    await captura('4b-tarjeta-listado-publico-5-lotes', t5);
    await p.fill('#buscar', 'Monjitas 565');
    comprobar(`${equipo}: buscar la dirección de un lote encuentra su subasta`, (await p.locator('.tarjeta').count()) === 1 && (await t5.count()) === 1);
    await p.fill('#buscar', 'Cartera');
    await p.waitForTimeout(500);
    comprobar(`${equipo}: la tarjeta de varios lotes no muestra datos de uno solo`, !/m²|Desocupada/.test(await t5.innerText()));
    await p.locator('.tarjeta').first().evaluate((e) => window.scrollTo(0, e.getBoundingClientRect().top + window.scrollY - 140));
    await captura('4c-listado-publico');
    if (!movil) {
        await p.getByRole('button', { name: 'Tabla' }).click();
        comprobar('escritorio: la vista de tabla también nombra los lotes', (await p.locator('.listado__tabla .tarjeta__lotes').count()) === 2);
        comprobar('escritorio: la tabla dice que el precio base es el de los N lotes', (await p.locator('.listado__tabla-base-lotes').allInnerTexts()).sort().join() === 'Precio base de los 3 lotes,Precio base de los 5 lotes');
        await p.locator('.listado__tabla').evaluate((e) => window.scrollTo(0, e.getBoundingClientRect().top + window.scrollY - 160));
        await captura('4d-listado-publico-tabla');
        await p.getByRole('button', { name: 'Grilla' }).click();
    }
    await t3.locator('.tarjeta__titulo a').click();
    await p.waitForLoadState('load');
    const filas = p.locator('.detalle-lotes__fila:not(.detalle-lotes__fila--cabeza)');
    comprobar(`${equipo}: la ficha lista los 3 lotes y destaca uno`, (await filas.count()) === 3 && (await p.locator('.detalle-lotes__fila.es-actual').count()) === 1);
    comprobar(`${equipo}: la ficha dice «Lote 1 de 3 de la subasta ${TRES}»`, (await p.locator('.lote-de-subasta').innerText()).trim() === `Lote 1 de 3 de la subasta ${TRES}`);
    comprobar(`${equipo}: ficha sin scroll horizontal`, (await desborde(p)) <= 0);
    comprobar(`${equipo}: el recuadro dice que el precio base es el de los 3 lotes`, (await p.locator('.detalle-remate__cuerpo').innerText()).includes('PRECIO BASE DE LOS 3 LOTES'));
    if (movil) comprobar('celular: el enlace a la subasta mide ≥ 44 px', (await alto(p.locator('.lote-de-subasta a'))) >= 44);
    await captura('3b-ficha-publica-inicio');
    // Ventana alta: así cabe entero sin desplazar la página y la cabecera fija no lo tapa.
    await p.setViewportSize({ width: ancho, height: 2600 });
    await captura('3d-ficha-publica-recuadro', p.locator('.detalle-remate__cuerpo'));
    await p.setViewportSize({ width: ancho, height: altoVentana });
    await p.locator('.lote-de-subasta a').click();
    await p.waitForTimeout(600);
    comprobar(`${equipo}: el enlace lleva a «Lotes de esta subasta»`, await p.locator('#lotes-de-la-subasta').evaluate((e) => { const r = e.getBoundingClientRect(); return document.elementFromPoint(r.left + 10, r.top + 5) === e; }));
    await captura('3-ficha-publica-lotes-de-esta-subasta');
    await captura('3c-ficha-publica-seccion', p.locator('.detalle-lotes'));

    // ── Panel ──
    await p.goto(`${URL}/revision/entrar/admin?a=${encodeURIComponent('/admin/subastas')}`, { waitUntil: 'load' });
    await p.waitForSelector('.admin-tabla--subastas tbody tr');
    for (const [folio, n] of [[CINCO, 5], [TRES, 3]]) {
        const cuerpo = p.locator('.admin-tabla--subastas tbody', { hasText: folio });
        const boton = cuerpo.locator('.admin-lotes__boton');
        comprobar(`${equipo}: ${folio} ofrece «Ver ${n} lotes»`, (await boton.innerText()).startsWith(`Ver ${n} lotes`));
        await boton.click();
        comprobar(`${equipo}: ${folio} despliega sus ${n} lotes con enlace`, (await cuerpo.locator('.admin-lotes__fila a').count()) === n, (await cuerpo.locator('.admin-lotes__fila').first().innerText()).replace(/\s+/g, ' '));
        if (movil) {
            comprobar(`celular: botón y enlaces de ${folio} miden ≥ 44 px`, (await alto(boton)) >= 44 && (await alto(cuerpo.locator('.admin-lotes__fila a').first())) >= 44);
            const caja = await cuerpo.locator('.admin-lotes__caja').boundingBox();
            comprobar(`celular: la lista de ${folio} cabe en la pantalla`, caja.x >= 0 && caja.x + caja.width <= ancho, `${Math.round(caja.x)}–${Math.round(caja.x + caja.width)}`);
        }
        if (folio === CINCO) await boton.click();
    }
    const abierta = p.locator('.admin-tabla--subastas tbody', { hasText: TRES });
    const uno = p.locator('.admin-tabla--subastas tbody').filter({ has: p.locator('.admin-lotes__boton', { hasText: 'Ver 1 lote' }) }).first();
    comprobar(`${equipo}: una subasta de un lote también lo ofrece`, (await uno.count()) === 1);
    comprobar(`${equipo}: panel sin scroll horizontal de la página`, (await desborde(p)) <= 0);
    await abierta.evaluate((e) => window.scrollTo(0, e.getBoundingClientRect().top + window.scrollY - 160));
    await p.waitForTimeout(300);
    await captura('1-panel-subastas-desplegada');
    await abierta.locator('.admin-lotes__fila a').nth(1).click();
    await p.waitForLoadState('load');
    comprobar(`${equipo}: la ficha del lote dice «Subasta ${TRES} · Lote 2 de 3»`, (await p.locator('.admin-lote-indicador').innerText()).trim() === `Subasta ${TRES} · Lote 2 de 3`);
    await captura('2-panel-ficha-del-lote');
    await p.locator('.admin-lote-indicador a').click();
    await p.waitForLoadState('load');
    comprobar(`${equipo}: el indicador abre la ficha de la subasta`, /\/admin\/subastas\/\d+$/.test(p.url()) && (await p.locator('body').innerText()).includes(TRES));
    comprobar(`${equipo}: sin errores de JavaScript`, errores.length === 0, errores.join(' | '));
    await contexto.close();
}
await navegador.close();
console.log(fallas ? `\n${fallas} falla(s)` : '\nTodo en verde');
console.log('Capturas: ' + SALIDA);
process.exit(fallas ? 1 : 0);
