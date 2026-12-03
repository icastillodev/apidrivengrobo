/** Prueba de navegación y lectura de facturación. No usa cuentas, datos ni pagos reales. */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const bundled = process.env.CODEX_PRIMARY_RUNTIME_NODE_MODULES;
const { chromium } = require(bundled ? path.join(bundled, 'playwright-core') : 'playwright-core');
const front = fileURLToPath(new URL('../front/', import.meta.url));
const project = '/URBE-API-DRIVEN/front';
const calls = [];
const routes = ['index', 'depto', 'org', 'investigador', 'protocolo', 'institucion'];
const movements = [
    { IdHistoPago: 901, IdUsrA: 77, IdFormA: 611, TipoHistorial: 'PAGO_ALOJ', Monto: 60,
      fecha: '2026-12-03 14:58:00', AdminCompleto: 'Admin de prueba', UsrCompleto: 'Ángela Pérez', Comentario: 'Movimiento ficticio' },
    { IdHistoPago: 900, IdUsrA: 88, IdFormA: 610, TipoHistorial: 'LIQUIDACION', Monto: 20,
      fecha: '2026-12-03 14:31:00', AdminCompleto: 'Admin de prueba', UsrCompleto: 'Otra persona' },
];
const shell = {
    '/dist/js/auth.js': `export const Auth = {checkAccess: roles=>roles.includes(2),
        getVal: key=>({instId:'12', NombreInst:'Sede ficticia', userLevel:'2'})[key]};`,
    '/dist/js/api.js': `export const API = {urlBase:'/fixture-api',
        async request(endpoint, method='GET', payload=null, options={}) {
            const url = new URL(this.urlBase+endpoint,location.origin);
            if (location.search.includes('fixtureUserError=1')) url.searchParams.set('fixtureUserError','1');
            const response = await fetch(url,{method,...options,...(payload?{body:JSON.stringify(payload)}:{})});
            return response.json();
        }};`,
    '/dist/js/components/MenuComponent.js': `export async function initMenu(){
        if(location.search.includes('fixtureMenuError=1')) throw Error('menú ficticio no disponible');
    }
    export async function refreshMenuNotifications(){}`,
    // Solo la variante con estas mayúsculas existe en el servidor Linux.
    '/dist/js/components/menujs/MenuConfig.js': "export function getRoleName(){return 'Administración';}",
    '/dist/js/components/LoaderComponent.js': 'export function showLoader(){} export function hideLoader(){ document.getElementById("gecko-boot-overlay")?.remove(); }',
    '/dist/js/utils/i18n.js': `export async function loadLanguage(){}
        export function translatePage(){
            document.querySelectorAll('[data-i18n="facturacion.volver_seleccion"]').forEach(e=>e.textContent='Volver al centro');
        }`,
    '/dist/js/components/UrlRouter.js': 'export function checkUrlParamsAndOpen(){}',
    '/dist/js/NotificationManager.js': 'export const NotificationManager = { init(){} };',
};
function json(res, value) {
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(value));
}
const server = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://127.0.0.1');
    if (u.pathname.startsWith('/fixture-api/')) {
        const route = u.pathname.slice('/fixture-api'.length);
        calls.push({ route, method: req.method, params: u.searchParams });
        let data = [];
        if (route === '/users/list-investigators') {
            if (u.searchParams.has('fixtureUserError')) return json(res, { status: 'error' });
            data = [{ IdUsrA: 77, ApellidoA: 'Pérez', NombreA: 'Ángela', SaldoDinero: 50 }];
        } else if (route === '/forms/derivation/targets') {
            data = [{ id: 83 }];
        } else if (route === '/billing/investigador-report') {
            data = { perfil: { IdUsrA: 77, NombreCompleto: 'Ángela Pérez', SaldoDinero: 50 },
                protocolos: [], insumosGenerales: [{ id: 611, total_item: 100, pagado: 60, debe: 40 }],
                totales: { globalDeuda: 40, totalPagado: 60 } };
        } else if (route === '/billing/audit-history') {
            const user = Number(u.searchParams.get('user_id'));
            const term = u.searchParams.get('search');
            const rows = movements.filter(row => (!user || row.IdUsrA === user)
                && (!term || String(row.IdHistoPago) === term));
            return json(res, { status: 'success', data: rows, pagination: { page: 1, total: rows.length } });
        }
        return json(res, { status: 'success', data });
    }
    let dest = u.pathname;
    if (dest.startsWith(project + '/')) dest = dest.slice(project.length);
    if (shell[dest]) {
        res.writeHead(200, { 'Content-Type': 'text/javascript' });
        return res.end(shell[dest]);
    }
    if (dest.toLowerCase() === '/dist/js/components/menujs/menuconfig.js') {
        res.writeHead(404);
        return res.end('El nombre del archivo distingue mayúsculas de minúsculas.');
    }
    // Las rutas /admin son amigables y el proxy agrega .html de forma incondicional.
    if (dest.startsWith('/admin/')) dest = '/paginas' + dest.replace(/\/$/, '') + '.html';
    const file = path.resolve(front, '.' + dest);
    if (!file.startsWith(path.resolve(front) + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile()) {
        if (dest.endsWith('.css')) {
            res.writeHead(200, { 'Content-Type': 'text/css' });
            return res.end('');
        }
        res.writeHead(404);
        return res.end('Página no encontrada');
    }
    const mime = file.endsWith('.html') ? 'text/html; charset=utf-8' : 'text/javascript; charset=utf-8';
    res.writeHead(200, { 'Content-Type': mime });
    return fs.createReadStream(file).pipe(res);
});
await new Promise(done => server.listen(0, '127.0.0.1', done));
const base = 'http://127.0.0.1:' + server.address().port;
const executablePath = process.env.GROBO_TEST_CHROMIUM || (process.platform === 'win32'
    ? 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe' : '/usr/bin/chromium');
const browser = await chromium.launch({ executablePath, headless: true });
try {
    const context = await browser.newContext({ serviceWorkers: 'block', viewport: { width: 1024, height: 800 } });
    await context.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    await context.addInitScript(() => {
        sessionStorage.setItem('instId', '12');
        sessionStorage.setItem('userLevel', '2');
        window.txt = { facturacion: { hub: {} }, generales: {}, admin_historialcontable: {} };
        window.Swal = { fire: async () => ({ isConfirmed: true }) };
        document.addEventListener('DOMContentLoaded', () => {
            const style = document.createElement('style');
            style.textContent = '.d-none{display:none!important}.btn{display:inline-block;padding:.25rem .5rem}';
            document.head.append(style);
        });
    });
    const page = await context.newPage();
    page.setDefaultTimeout(10000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const open = async url => {
        const response = await page.goto(base + url, { waitUntil: 'domcontentloaded' });
        assert.equal(response.status(), 200, url);
    };
    const nav = page.locator('#billing-category-tabs');
    const pretty = category => '/admin/facturacion/' + category;
    await open(pretty('index'));
    await nav.locator('a[aria-current="page"]').waitFor();
    for (const key of routes) {
        const link = nav.locator('a[href="' + pretty(key) + '"]');
        await link.waitFor();
        if (key === 'index') continue;
        const [response] = await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), link.click()]);
        assert.equal(response.status(), 200, key);
        await nav.locator('a[aria-current="page"][href="' + pretty(key) + '"]').waitFor();
        const back = page.locator('a[data-billing-page="index"]');
        assert.equal(await back.getAttribute('href'), pretty('index'));
        await Promise.all([page.waitForURL(base + pretty('index'), { waitUntil: 'domcontentloaded' }), back.click()]);
    }

    const selector = page.locator('#billing-hub-inv-select');
    await selector.locator('option[value="77"]').waitFor({ state: 'attached' });
    await selector.selectOption('77');
    await page.locator('#billing-hub-inv-filter').fill('angela perez');
    assert.equal(await selector.inputValue(), '77');
    await page.locator('#billing-hub-btn-search').click();
    await page.locator('#billing-hub-results tbody tr').first().waitFor();
    assert.equal(await page.locator('#billing-hub-link-full').getAttribute('href'), pretty('investigador') + '?idUsr=77&all=1');

    await open(pretty('index') + '?fixtureUserError=1');
    await page.locator('#billing-hub-person-status.text-danger').waitFor();
    assert.equal(await page.locator('#billing-hub-btn-search').isDisabled(), true);

    const physical = key => project + '/paginas/admin/facturacion/' + key + '.html';
    await open(physical('index'));
    const localLink = nav.locator('a[href="' + physical('depto') + '"]');
    const [localResp] = await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), localLink.click()]);
    assert.equal(localResp.status(), 200);
    await nav.locator('a[aria-current="page"][href="' + physical('depto') + '"]').waitFor();

    await open('/admin/historialcontable?fixtureMenuError=1');
    const grid = page.locator('#table-body-historial');
    await grid.getByText('#901').waitFor();
    assert.equal(await page.locator('#lista-invest-historial a').getAttribute('href'), pretty('investigador') + '?idUsr=77');
    await page.locator('#search-input').fill('#901');
    await page.locator('#btn-search').click();
    await page.waitForFunction(() => document.querySelectorAll('#table-body-historial tr').length === 1);
    assert.equal(calls.filter(x => x.route === '/billing/audit-history').at(-1).params.get('search'), '901');
    assert.deepEqual(errors, []);
    assert.ok(calls.every(x => x.method === 'GET' || x.route === '/billing/investigador-report'));
    console.log('OK: seis pestañas, regreso al centro, buscador, prefijo local e historial con filtro por movimiento.');
} finally {
    await browser.close();
    await new Promise(done => server.close(done));
}
