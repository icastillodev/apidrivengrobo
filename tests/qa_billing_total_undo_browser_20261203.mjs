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
const types = {
    ALOJ: ['alojamiento', 'update-alojamiento-precio', 'historia', 'aloj'],
    ANIMAL: ['animal', 'update-animal', 'id', 'ani'],
    REACTIVO: ['reactive', 'update-reactive', 'id', 'rea'],
    INSUMO: ['insumo', 'update-insumo', 'id', 'ins'],
};
const records = Object.fromEntries(Object.keys(types).map(k => [k, { total: 120, change: null }]));
let revision = 10;
let readOnly = false;
const sent = [];
const payments = [];
const housing = { balance: 0, paid: 0 };
const app = `<!doctype html><html lang="es"><body>
    <div id="modal-container"></div>
    <script>
        window.txt = { facturacion: { billing_modal: {} }, generales: {} };
        window.notices = [];
        window.Swal = { fire: async (...args) => { window.notices.push(args); return { isConfirmed: window.confirmPayment && args[0]?.showCancelButton === true }; } };
        document.addEventListener('DOMContentLoaded', () => {
            const style = document.createElement('style');
            style.textContent = '.d-none{display:none!important}';
            document.head.append(style);
        });
        window.bootstrap = { Modal: class {
            constructor(el){ this.el = el; el.fixtureModal = this; }
            show(){ this.el.classList.add('show'); this.el.removeAttribute('aria-hidden'); this.el.setAttribute('aria-modal', 'true'); }
            hide(){ this.el.classList.remove('show'); }
            dispose(){ this.el.classList.remove('show'); }
            static getInstance(el){ return el.fixtureModal; }
        }};
    </script>
    <script type="module" src="/dist/js/pages/admin/facturacion/modals/manager.js"></script>
    <script type="module" src="/dist/js/pages/admin/facturacion/billingPayments.js"></script>
</body></html>`;
const shell = {
    '/dist/js/api.js': `export const API = { async request(endpoint, method = 'GET', data) {
        return (await fetch(endpoint, {method, ...(data ? {body:JSON.stringify(data)} : {})})).json();
    }};`,
    '/dist/js/components/LoaderComponent.js': 'export function showLoader(){} export function hideLoader(){}',
};
function json(res, data, status = 200) {
    res.writeHead(status, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(data));
}
const server = http.createServer(async (req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1');
    if (url.pathname === '/') {
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        return res.end(app);
    }
    if (url.pathname.startsWith('/billing/')) {
        if (req.method === 'POST' && url.pathname === '/billing/ajustar-pago-aloj') {
            let body = '';
            for await (const chunk of req) body += chunk;
            const item = JSON.parse(body);
            payments.push(item);
            if (item.id !== 20 || item.accion !== 'PAGAR' || item.monto > housing.balance) {
                return json(res, { status: 'error', message: 'Abono ficticio inválido' });
            }
            housing.paid += item.monto;
            housing.balance -= item.monto;
            return json(res, { status: 'success', data: { pagado: housing.paid, debe: records.ALOJ.total - housing.paid } });
        }
        for (const [kind, [detail, change, idKey]] of Object.entries(types)) {
            const row = records[kind];
            if (url.pathname === '/billing/detail-' + detail + '/20') {
                return json(res, { status: 'success', data: {
                    id: 20, idformA: 20, total: row.total, total_calculado: row.total, total_item: row.total,
                    debe: row.total - (kind === 'ALOJ' ? housing.paid : 0), id_pagador: 30, dias: 6,
                    saldo: kind === 'ALOJ' ? housing.balance : 0, decimales: 0,
                    totalpago: kind === 'ALOJ' ? housing.paid : 0, pagado: 0, solo_lectura: readOnly,
                    total_undo: row.change, puede_editar_precios_linea: true, lineas: [],
                    estadia: { PrecioCajaMomento: 20 }, tramos: [],
                } });
            }
            if (req.method === 'POST' && url.pathname === '/billing/' + change) {
                let body = '';
                for await (const chunk of req) body += chunk;
                const item = JSON.parse(body);
                sent.push({ kind, ...item });
                if (item[idKey] !== 20 || readOnly) return json(res, { status: 'error' }, 403);
                if ('undo_change_id' in item) {
                    if (row.stale || row.change?.change_id !== item.undo_change_id) {
                        row.change = null;
                        return json(res, { status: 'error', error_code: 'billing_undo_unavailable' }, 409);
                    }
                    row.total = row.previous;
                    row.change = null;
                } else {
                    row.previous = row.total;
                    row.change = {
                        change_id: ++revision,
                        before: { mode: kind === 'ALOJ' ? 'automatic' : 'fixed', total: row.previous },
                        after: { mode: 'fixed', total: item.total },
                    };
                    row.total = item.total;
                }
                return json(res, { status: 'success' });
            }
        }
        return json(res, { status: 'error' }, 404);
    }
    const file = path.resolve(front, '.' + url.pathname);
    if (shell[url.pathname]) {
        res.writeHead(200, { 'Content-Type': 'text/javascript' });
        return res.end(shell[url.pathname]);
    }
    if (!file.startsWith(path.resolve(front) + path.sep) || !file.endsWith('.js') || !fs.existsSync(file)) {
        res.writeHead(404);
        return res.end();
    }
    res.writeHead(200, { 'Content-Type': 'text/javascript; charset=utf-8' });
    fs.createReadStream(file).pipe(res);
});
await new Promise(done => server.listen(0, '127.0.0.1', done));
const base = 'http://127.0.0.1:' + server.address().port;
const executablePath = process.env.GROBO_TEST_CHROMIUM || (process.platform === 'win32'
    ? 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe' : '/usr/bin/chromium');
let browser;
try {
    browser = await chromium.launch({ executablePath, headless: true });
    const page = await browser.newPage();
    page.setDefaultTimeout(10000);
    const errors = [];
    const conflicts = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('response', r => { if (r.status() === 409) conflicts.push(new URL(r.url()).pathname); });
    page.on('console', m => {
        if (m.type() === 'error' && !m.text().includes('status of 409 (Conflict)')) errors.push(m.text());
    });
    await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    await page.goto(base, { waitUntil: 'domcontentloaded' });
    const open = async kind => {
        await page.waitForFunction(() => typeof window.abrirEdicionFina === 'function');
        await page.evaluate(k => window.abrirEdicionFina(k, 20), kind);
        const input = page.locator('#mdl-' + types[kind][3] + '-total');
        await input.waitFor();
        return input;
    };
    const button = page.getByRole('button', { name: 'Deshacer', exact: true });
    const save = page.getByRole('button', { name: 'Guardar total', exact: true });
    for (const kind of Object.keys(types)) {
        const total = await open(kind);
        assert.equal(await button.count(), 0);
        assert.equal(await save.isDisabled(), true);
        const beforeRequests = sent.length;
        await total.fill('21');
        await total.blur();
        await open(kind);
        assert.equal(Number(await total.inputValue()), 120, 'unconfirmed value discarded on reopen');
        assert.equal(sent.length, beforeRequests);
        await total.fill('40');
        await total.press('Tab');
        await total.focus();
        await total.press('Enter');
        await page.getByText(/Importe sin guardar/).waitFor();
        assert.equal(sent.length, beforeRequests, 'typing, blur and Enter must not save');
        assert.equal(await button.count(), 0);
        await save.click();
        await page.waitForFunction(() => window.notices.some(([notice]) => notice?.title === 'Total guardado'));
        assert.equal(sent.length, beforeRequests + 1);
        try {
            await button.waitFor();
        } catch (err) {
            throw new Error(`${kind} undo did not appear. Requests ${JSON.stringify(sent)}. Errors ${JSON.stringify(errors)}.
                Field ${await total.inputValue()} · ${await page.locator('[data-billing-total-undo]').count()} undo areas`, { cause: err });
        }
        assert.match(await page.locator('[data-billing-total-undo]').innerText(), kind === 'ALOJ' ? /Cálculo automático/ : /120,00/);
        // The server supplies undo after reloading and reopening the same record.
        await page.reload({ waitUntil: 'domcontentloaded' });
        await open(kind);
        await button.click();
        await button.waitFor({ state: 'detached' });
        await page.waitForFunction(id => Number(document.querySelector(id)?.value) === 120, '#mdl-' + types[kind][3] + '-total');
        assert.equal(sent.at(-1).kind, kind);
        assert.equal('total' in sent.at(-1), false);
    }
    assert.equal(sent.length, 8);
    const entry = await open('ANIMAL');
    await entry.fill('50');
    await save.click();
    await button.waitFor();
    readOnly = true;
    await open('ANIMAL');
    assert.equal(await button.count(), 0);
    assert.equal(await entry.isDisabled(), true);
    assert.equal(await save.count(), 0);
    readOnly = false;
    records.ANIMAL.stale = true;
    await open('ANIMAL');
    await button.click();
    await button.waitFor({ state: 'detached' });
    assert.equal(records.ANIMAL.total, 50);

    records.ALOJ.total = 7215;
    housing.balance = 764;
    await page.evaluate(() => {
        window.currentReportData = { protocolos: [{ idProt: 50, saldoInv: 764, idUsr: 30 }] };
        window.refreshBillingReportAfterMutation = async () => { window.reportRefreshes = (window.reportRefreshes || 0) + 1; };
        document.body.insertAdjacentHTML('afterbegin', `<input type="checkbox" class="check-item-aloj"
            data-prot="50" data-id="20" data-monto="7215" checked>`);
    });
    await page.evaluate(() => window.procesarPagoProtocolo(50));
    const amount = page.locator('#mdl-aloj-monto-accion');
    await amount.waitFor();
    assert.equal(await amount.inputValue(), '764', 'single selected stay is payable in part, with the wallet amount prefilled');
    assert.equal(payments.length, 0, 'selection does not debit the wallet');
    await amount.fill('100');
    await page.getByRole('button', { name: /Usar saldo disponible/ }).click();
    assert.equal(await amount.inputValue(), '764');
    await page.getByRole('button', { name: 'Abonar', exact: true }).click();
    await page.waitForFunction(() => window.notices.some(([msg]) => msg?.text?.includes('Saldo después del pago: $ 0,00')));
    assert.equal(payments.length, 0, 'rejecting confirmation does not debit');
    await page.evaluate(() => { window.confirmPayment = true; });
    await page.getByRole('button', { name: 'Abonar', exact: true }).click();
    await page.waitForFunction(() => window.reportRefreshes > 0 && window.notices.some(([msg]) => msg?.title === 'Pago registrado'));
    assert.deepEqual(payments, [{ id: 20, monto: 764, accion: 'PAGAR' }]);
    assert.equal(await page.locator('#mdl-aloj-saldo-val').inputValue(), '0');
    assert.equal(await page.locator('#mdl-aloj-debe-val').inputValue(), '6451');
    assert.equal(await page.getByRole('button', { name: 'Abonar', exact: true }).isDisabled(), true);

    assert.deepEqual(conflicts, ['/billing/update-animal']);
    assert.deepEqual(errors, []);
    console.log('OK: explicit total save and undo, plus a confirmed housing part payment from selection and refreshed balance.');
} finally {
    if (browser) await browser.close();
    await new Promise(done => server.close(done));
}
