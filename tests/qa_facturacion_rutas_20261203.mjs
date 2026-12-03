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
    { source: 'P', movement_id: 901, affected_id: 77, reference_id: 611, reference_type: 'alojamiento',
      kind: 'PAGO', operation: 'PAGO_ALOJ', amount: 60, event_date: '2026-12-03 14:58:00',
      actor: 'Admin de prueba', affected: 'Ángela Pérez', note: '<img src=x onerror=alert(1)>', transfer: 'TX-44' },
    { source: 'M', movement_id: 900, reference_id: 610, reference_type: 'alojamiento',
      kind: 'AJUSTE', operation: 'CAMBIO_PRECIO', concept: 'Total del alojamiento', previous_amount: '80', new_amount: '120',
      actor_id: 81, actor_role: 4, event_date: '2026-12-03 14:42:00', detail: '[{"field":"Diferencia de tramo","before":60,"after":100}]' },
];
const shell = {
    '/dist/js/auth.js': `export const Auth = {checkAccess: roles=>roles.includes(2),
        getVal: key=>({instId:'12', NombreInst:'Sede ficticia', userLevel:'2'})[key]};`,
    '/dist/js/api.js': `export const API = {urlBase:'/fixture-api',
        async request(endpoint, method='GET', payload=null, options={}) {
            const url = new URL(this.urlBase+endpoint,location.origin);
            if (location.search.includes('fixtureUserError=1')) url.searchParams.set('fixtureUserError','1');
            if (location.search.includes('fixtureHistoryMany=1')) url.searchParams.set('many','1');
            const response = await fetch(url,{method,...options,...(payload?{body:JSON.stringify(payload)}:{})});
            return response.json();
        }};`,
    '/dist/js/components/MenuComponent.js': `export async function initMenu(){
        if(location.search.includes('fixtureMenuError=1')) throw Error('menú ficticio no disponible');
    }
    export async function refreshMenuNotifications(){}`,
    // Solo la variante con estas mayúsculas existe en el servidor Linux.
    '/dist/js/components/menujs/MenuConfig.js': "export function getRoleName(){return 'Administración';}",
    '/dist/js/components/LoaderComponent.js': 'export function showLoader(){} export function hideLoader(){ document.getElementById("gecko-boot-overlay")?.remove(); document.body.classList.add("gecko-loaded"); }',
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
        const call = { route, method: req.method, params: u.searchParams };
        calls.push(call);
        if (req.method === 'POST') {
            let body = '';
            req.on('data', chunk => { body += chunk; });
            req.on('end', () => { call.body = JSON.parse(body || '{}'); });
        }
        let data = [];
        if (route === '/users/list-investigators') {
            if (u.searchParams.has('fixtureUserError')) return json(res, { status: 'error' });
            data = [{ IdUsrA: 77, ApellidoA: 'Pérez', NombreA: 'Ángela', SaldoDinero: 50 }];
        } else if (route === '/deptos/list') {
            data = [{ iddeptoA: 71, NombreDeptoA: 'Departamento Celular', idOrganismo: 25, NombreOrganismoSimple: 'Organización Biomédica' }];
        } else if (route === '/billing/list-active-protocols') {
            data = [{ idprotA: 42, nprotA: 'P-2026', tituloA: 'Células', nombreDepartamento: 'Departamento Celular' }];
        } else if (route === '/billing/instituciones-derivadas') {
            data = [{ id: 83, nombre: 'Institución Norte' }];
        } else if (route === '/billing/org-report') {
            data = { organizaciones: [{ idOrganismo: 25, nombre: 'Organización Biomédica', departamentos: [
                { iddeptoA: 71, NombreDeptoA: 'Departamento Celular', totales: { globalDeuda: 80 } },
                { iddeptoA: 72, NombreDeptoA: 'Departamento liquidado', totales: { globalDeuda: 0, totalPagado: 45 } },
            ] }] };
        } else if (route === '/billing/deptos-derivacion-origenes') {
            data = {};
        } else if (route === '/billing/protocol-report') {
            data = { info: { idprotA: 42, nprotA: 'P-2026', tituloA: 'Células', IdUsrA: 77 },
                formularios: [], alojamientos: [], insumos: [], totales: {} };
        } else if (route === '/forms/derivation/targets') {
            data = [{ id: 83 }];
        } else if (route === '/billing/investigador-report') {
            data = { perfil: { IdUsrA: 77, NombreCompleto: 'Ángela Pérez', SaldoDinero: 50 },
                protocolos: [], insumosGenerales: [{ id: 611, total_item: 100, pagado: 60, debe: 40 }],
                totales: { globalDeuda: 40, totalPagado: 60 } };
        } else if (route === '/billing/audit-history-csv') {
            res.writeHead(200, { 'Content-Type': 'text/csv; charset=utf-8' });
            return res.end('Movimiento;Fecha;Tipo\nP-901;2026-12-03;Pago\n');
        } else if (route === '/billing/audit-history') {
            assert.equal(u.searchParams.get('movements'), '1');
            const term = u.searchParams.get('search');
            const type = u.searchParams.get('type');
            const history = u.searchParams.has('many')
                ? [...movements, ...Array.from({ length: 15 }, (_, i) => ({ ...movements[0], movement_id: 899 - i }))]
                : movements;
            const rows = history.filter(row => (!type || row.kind === type)
                && (!term || '#' + row.movement_id === term || row.source + '-' + row.movement_id === term));
            const page = Number(u.searchParams.get('page') || 1);
            return json(res, { status: 'success', data: rows.slice((page - 1) * 15, page * 15),
                pagination: { page, pages: Math.ceil(rows.length / 15), total: rows.length } });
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
    const mime = file.endsWith('.html') ? 'text/html; charset=utf-8'
        : file.endsWith('.css') ? 'text/css; charset=utf-8' : 'text/javascript; charset=utf-8';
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
    const gridCategories = page.locator('#billing-hub-grid');
    await gridCategories.locator('a').first().waitFor();
    assert.deepEqual(await gridCategories.locator('a').evaluateAll(cards => cards.map(card => card.dataset.billingCategory)), routes.slice(1));
    const cardStyles = () => gridCategories.locator('a').evaluateAll(cards => cards.map(card => {
        const icon = getComputedStyle(card.querySelector('.billing-card-icon'));
        return { border: getComputedStyle(card).borderTopColor, iconBackground: icon.backgroundColor,
            iconRadius: icon.borderRadius, iconSize: parseFloat(icon.width), width: card.offsetWidth, left: card.offsetLeft };
    }));
    await page.setViewportSize({ width: 1440, height: 900 });
    const lightCards = await cardStyles();
    assert.equal(new Set(lightCards.map(card => card.border)).size, 5);
    assert.equal(new Set(lightCards.map(card => card.left)).size, 5);
    assert.ok(lightCards.every(card => card.iconRadius === '50%' && card.iconSize >= 60));
    await page.evaluate(() => document.documentElement.dataset.bsTheme = 'dark');
    const darkCards = await cardStyles();
    assert.equal(new Set(darkCards.map(card => card.iconBackground)).size, 5);
    assert.notEqual(darkCards[0].iconBackground, lightCards[0].iconBackground);
    await page.setViewportSize({ width: 390, height: 820 });
    const mobileCards = await cardStyles();
    assert.equal(new Set(mobileCards.map(card => card.left)).size, 1);
    assert.ok(mobileCards.every(card => card.width <= 390 && card.iconRadius === '50%'));
    await page.setViewportSize({ width: 1024, height: 800 });
    assert.equal(await page.locator('#billing-person-hub-mount').count(), 0);
    assert.equal(await page.locator('#billing-quick-filters').count(), 0);
    assert.equal(calls.filter(x => x.route === '/users/list-investigators').length, 0, 'lazy search directory');

    for (const key of routes.filter(key => key !== 'index')) {
        const link = gridCategories.locator('a[href="' + pretty(key) + '"]');
        const [response] = await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), link.click()]);
        assert.equal(response.status(), 200, key);
        await nav.locator('a[aria-current="page"][href="' + pretty(key) + '"]').waitFor();
        const actions = page.locator('#billing-report-actions');
        const quickToggle = actions.getByRole('button', { name: 'Solo pendientes de pago', exact: true });
        await quickToggle.waitFor();
        assert.equal(await quickToggle.locator('.billing-pending-state').textContent(), 'No');
        if (key !== 'org') {
            assert.equal(await actions.locator('.billing-pending-compact + button .bi-file-earmark-pdf').count(), 1);
        }
        if (key === 'depto') {
            await page.setViewportSize({ width: 390, height: 820 });
            const bounds = await actions.boundingBox();
            assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= 391, 'report actions fit on mobile');
            await page.setViewportSize({ width: 1024, height: 800 });
        }
        const panel = page.locator('#billing-quick-filters');
        const pending = panel.getByRole('button', { name: 'Solo pendientes de pago' });
        assert.equal(await panel.isVisible(), false, 'hide the empty result toolbar');
        const resultId = await quickToggle.getAttribute('aria-controls');
        assert.ok(await page.evaluate(id => document.getElementById('billing-quick-filters').compareDocumentPosition(document.getElementById(id)) & Node.DOCUMENT_POSITION_FOLLOWING, resultId));
        await page.evaluate(id => {
            const results = document.getElementById(id);
            results.closest('#dashboard-area')?.classList.remove('d-none');
            results.insertAdjacentHTML('beforeend', `<table id="fixture-pending-rows"><tbody>
                <tr data-billing-due="50"><td>Con deuda</td></tr><tr data-billing-due="0"><td>Liquidado</td></tr></tbody></table>`);
        }, resultId);
        const paid = page.locator('#fixture-pending-rows').getByText('Liquidado');
        await panel.getByRole('searchbox').waitFor();
        await quickToggle.click();
        assert.equal(await quickToggle.locator('.billing-pending-state').textContent(), 'Sí');
        assert.equal(await pending.getAttribute('aria-pressed'), 'true');
        await paid.waitFor({ state: 'hidden' });
        await page.locator('#fixture-pending-rows').getByText('Con deuda').waitFor();
        await pending.click();
        assert.equal(await quickToggle.locator('.billing-pending-state').textContent(), 'No');
        await paid.waitFor();
        await panel.getByRole('button', { name: 'Usar preferencia general' }).click();
        const back = page.locator('a[data-billing-page="index"]');
        assert.equal(await back.getAttribute('href'), pretty('index'));
        await Promise.all([page.waitForURL(base + pretty('index'), { waitUntil: 'domcontentloaded' }), back.click()]);
    }

    const globalPending = page.locator('#billing-page-toolbar').getByRole('button', { name: 'Solo pendientes de pago' });
    await globalPending.click();
    assert.equal(await globalPending.getAttribute('aria-pressed'), 'true');
    await page.getByRole('button', { name: 'Buscar en Facturación' }).click();
    const search = page.locator('#billing-global-search');
    assert.equal(await search.getByRole('button', { name: 'Solo pendientes de pago' }).getAttribute('aria-pressed'), 'true');
    const searchBox = search.getByRole('searchbox');
    await searchBox.fill('angela perez');
    const person = search.getByRole('link', { name: /Ángela Pérez/ });
    await person.waitFor();
    assert.equal(await person.getAttribute('href'), pretty('investigador') + '?idUsr=77');
    await searchBox.fill('biomedica');
    const org = search.getByRole('link', { name: /^Organización Biomédica/ });
    await org.waitFor();
    await search.getByLabel('Buscar en').selectOption('org');
    assert.equal(await search.locator('.billing-search-result').count(), 1);
    assert.equal(await org.getAttribute('href'), pretty('org') + '?org=25');
    await search.getByLabel('Buscar en').selectOption('all');
    await searchBox.fill('P-2026');
    assert.equal(await search.getByRole('link', { name: /Células/ }).getAttribute('href'), pretty('protocolo') + '?idProt=42');
    await searchBox.fill('institucion norte');
    assert.equal(await search.getByRole('link', { name: /Institución Norte/ }).getAttribute('href'), pretty('institucion') + '?idInst=83');
    await searchBox.fill('departamento celular');
    await search.getByLabel('Buscar en').selectOption('depto');
    assert.equal(await search.getByRole('link', { name: /^Departamento Celular/ }).first().getAttribute('href'), pretty('depto') + '?depto=71');
    await search.getByLabel('Buscar en').selectOption('all');
    await searchBox.fill('biomedica');
    await Promise.all([page.waitForURL(base + pretty('org') + '?org=25'), org.click()]);
    await page.locator('#billing-results-org').getByText('Departamento Celular').waitFor();
    assert.equal(calls.findLast(x => x.route === '/billing/org-report')?.body.idOrganismo, 25);
    const scopedPending = page.locator('#billing-quick-pending');
    await page.locator('#billing-results-org').getByText('Departamento liquidado').waitFor({ state: 'hidden' });
    assert.equal(await scopedPending.getAttribute('aria-pressed'), 'true');
    await scopedPending.click();
    await page.locator('#billing-results-org').getByText('Departamento liquidado').waitFor();
    await page.getByRole('button', { name: 'Usar preferencia general' }).click();
    await page.locator('#billing-results-org').getByText('Departamento liquidado').waitFor({ state: 'hidden' });

    await open(pretty('protocolo') + '?idProt=42');
    await page.locator('#protocolo-info-header').getByText('Células').waitFor();
    const protocolPdf = page.locator('#billing-protocolo-pdf');
    assert.equal(await protocolPdf.isEnabled(), true);
    await page.evaluate(() => { window.downloadProtocoloPDF = () => { document.body.dataset.pdfClicked = 'yes'; }; });
    await protocolPdf.click();
    assert.equal(await page.locator('body').getAttribute('data-pdf-clicked'), 'yes');

    await open(pretty('index') + '?fixtureUserError=1');
    await page.getByRole('button', { name: 'Buscar en Facturación' }).click();
    await search.getByText('No se pudieron cargar algunas secciones. Podés reintentar.').waitFor();
    await searchBox.fill('celulas');
    await search.getByRole('link', { name: /Células/ }).waitFor();
    await page.keyboard.press('Escape');
    await search.waitFor({ state: 'hidden' });
    await page.getByRole('button', { name: 'Buscar en Facturación' }).focus();
    await page.setViewportSize({ width: 390, height: 820 });
    await page.getByRole('button', { name: 'Buscar en Facturación' }).click();
    assert.ok(await page.evaluate(() => document.querySelector('dialog[open]').getBoundingClientRect().width < innerWidth));
    await page.keyboard.press('Escape');

    const physical = key => project + '/paginas/admin/facturacion/' + key + '.html';
    await open(physical('index'));
    const localLink = gridCategories.locator('a[href="' + physical('depto') + '"]');
    const [localResp] = await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), localLink.click()]);
    assert.equal(localResp.status(), 200);
    await nav.locator('a[aria-current="page"][href="' + physical('depto') + '"]').waitFor();

    const listsBeforeHistory = calls.filter(x => x.route === '/users/list-investigators').length;
    await open('/admin/historialcontable?fixtureMenuError=1&idUsr=77');
    const grid = page.locator('#table-body-historial');
    await grid.getByText('P-901 · Alojamiento #611').waitFor();
    assert.equal(await grid.locator('tr').count(), 2);
    assert.equal(await page.locator('#lista-invest-historial, #hist-person-summary').count(), 0);
    assert.equal(calls.filter(x => x.route === '/users/list-investigators').length, listsBeforeHistory);
    assert.equal(calls.filter(x => x.route === '/billing/audit-history').at(-1).params.get('user_id'), null);
    assert.equal(await grid.getByText('Ángela Pérez').count(), 0);
    await grid.getByRole('button', { name: 'Ver detalle P-901' }).click();
    const detail = page.getByRole('dialog');
    await detail.getByText('Ángela Pérez').waitFor();
    await detail.getByText('TX-44').waitFor();
    await detail.getByText('<img src=x onerror=alert(1)>', { exact: true }).waitFor();
    assert.equal(await detail.locator('img').count(), 0);
    await detail.getByRole('button', { name: 'Cerrar' }).click();
    await page.locator('#filter-type').selectOption('AJUSTE');
    await page.waitForFunction(() => document.querySelectorAll('#table-body-historial tr').length === 1);
    await grid.getByRole('button', { name: 'Ver detalle M-900' }).click();
    for (const label of ['Importe anterior', 'Importe nuevo', 'Usuario #81', 'Perfil al momento del cambio', 'Admin', 'Diferencia de tramo']) {
        await detail.getByText(label, { exact: true }).waitFor();
    }
    await detail.getByRole('button', { name: 'Cerrar' }).click();
    await page.locator('#btn-clear-search').click();
    await page.locator('#search-input').fill('#901');
    await page.locator('#btn-search').click();
    await grid.getByText('P-901 · Alojamiento #611').waitFor();
    assert.equal(calls.filter(x => x.route === '/billing/audit-history').at(-1).params.get('search'), '#901');
    const downloadPromise = page.waitForEvent('download');
    await page.locator('#btn-excel').click();
    const download = await downloadPromise;
    assert.equal(download.suggestedFilename(), 'GROBO_Historial_Contable.csv');
    const csv = calls.findLast(x => x.route === '/billing/audit-history-csv');
    assert.equal(csv.params.get('movements'), '1');
    assert.equal(csv.params.get('search'), '#901');
    assert.equal(csv.params.get('page'), null);
    await page.setViewportSize({ width: 390, height: 840 });
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
    await open('/admin/historialcontable?fixtureHistoryMany=1');
    await grid.getByText('P-901 · Alojamiento #611').waitFor();
    assert.equal(await grid.locator('tr').count(), 15);
    await page.locator('#movement-next').click();
    await grid.getByText('P-885 · Alojamiento #611').waitFor();
    assert.equal(await grid.locator('tr').count(), 2);
    assert.equal(calls.filter(x => x.route === '/billing/audit-history').at(-1).params.get('page'), '2');
    assert.deepEqual(errors, []);
    assert.ok(calls.every(x => x.method === 'GET' || ['/billing/investigador-report', '/billing/org-report', '/billing/protocol-report'].includes(x.route)));
    console.log('OK: tarjetas, filtro pendiente junto a PDF y sincronizado con búsqueda, cinco reportes, móvil, buscador e historial.');
} finally {
    await browser.close();
    await new Promise(done => server.close(done));
}
