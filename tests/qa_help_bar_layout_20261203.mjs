/** Real CSS and help-bar component. No accounts or preferences saved outside the fixture. */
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
const pagePath = '/admin/facturacion/index';
const app = `<!doctype html><html data-bs-theme="dark"><head><link rel="stylesheet" href="/dist/style/css/tailwind.css">
    <meta name="viewport" content="width=device-width, initial-scale=1"></head><body class="gecko-loaded">
    <main style="margin-bottom:48px;background:#121212;min-height:120vh">Contenido de prueba</main>
    <script type="module">
        import { initCapacitacionHelpFab, setCapacitacionFabHidden } from '/dist/js/components/CapacitacionHelpFab.js';
        import { injectMenuStyles } from '/dist/js/components/menujs/MenuStyles.js';
        injectMenuStyles();
        window.startHelp = initCapacitacionHelpFab;
        window.setHelpHidden = setCapacitacionFabHidden;
        sessionStorage.setItem('userLevel','4');
        sessionStorage.setItem('instId','12');
        initCapacitacionHelpFab();
    </script></body></html>`;
const shell = {
    '/dist/js/auth.js': 'export const Auth = {getBasePath:()=>"/"};',
    '/dist/js/api.js': 'export const API = {request:async () => ({status:"success",data:[]})};',
    '/dist/js/utils/userCapUiPrefsBackend.js': 'export const syncCapUiPrefsToBackend = () => {};',
    '/dist/js/modulesAccess.js': 'export const filterMenuIdsByModulos = x => x; export const ensureInstModulesLoaded = () => window.moduleWait;',
    '/dist/js/utils/capacitacionMenuPaths.js': `export const collectMenuPathsFromIds = () => new Set(['admin/facturacion/index']);
        export function expandComunicacionSubpathsIfAllowed(){} export function expandConfigSubpathsIfAllowed(){}
        export function expandFacturacionPathsIfAllowed(){}`,
    '/dist/js/components/CapacitacionInteractiveTour.js': 'export function startCapacitacionInteractiveTour(){}',
};
const server = http.createServer((req, res) => {
    const { pathname } = new URL(req.url, 'http://127.0.0.1');
    if (pathname === pagePath) {
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        return res.end(app);
    }
    if (shell[pathname]) {
        res.writeHead(200, { 'Content-Type': 'text/javascript' });
        return res.end(shell[pathname]);
    }
    const file = path.resolve(front, '.' + pathname);
    if (!file.startsWith(path.resolve(front) + path.sep) || !fs.existsSync(file) || !fs.statSync(file).isFile()) {
        res.writeHead(404); return res.end();
    }
    res.writeHead(200, { 'Content-Type': file.endsWith('.css') ? 'text/css' : 'text/javascript' });
    fs.createReadStream(file).pipe(res);
});
await new Promise(done => server.listen(0, '127.0.0.1', done));
let browser;
try {
    browser = await chromium.launch({ headless: true, executablePath: process.env.GROBO_TEST_CHROMIUM || (process.platform === 'win32'
        ? 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe' : '/usr/bin/chromium') });
    const page = await browser.newPage({ viewport: { width: 1280, height: 750 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const base = 'http://127.0.0.1:' + server.address().port;
    const fab = page.locator('#gecko-capacitacion-fab');
    await page.goto(base + pagePath);
    await fab.waitFor();
    const padMatchesBar = () => {
        const bar = document.getElementById('gecko-capacitacion-fab');
        const actual = parseFloat(getComputedStyle(document.body).paddingBottom);
        return Math.ceil(bar.getBoundingClientRect().height) === actual && actual > 0;
    };
    await page.waitForFunction(padMatchesBar);
    await page.setViewportSize({ width: 390, height: 820 });
    await page.waitForFunction(padMatchesBar);
    await page.getByRole('button', { name: 'No mostrar más esta barra' }).click();
    await fab.waitFor({ state: 'detached' });
    const state = () => page.evaluate(() => ({
        padding: getComputedStyle(document.body).paddingBottom,
        root: getComputedStyle(document.documentElement).backgroundColor,
        height: document.body.style.getPropertyValue('--gecko-help-bar-height'),
    }));
    assert.deepEqual(await state(), { padding: '0px', root: 'rgb(18, 18, 18)', height: '' });
    await page.reload();
    await page.waitForFunction(() => typeof window.startHelp === 'function');
    assert.equal(await fab.count(), 0);
    await page.evaluate(async () => {
        window.setHelpHidden(false);
        await window.startHelp();
    });
    await fab.waitFor();
    await page.waitForFunction(padMatchesBar);
    await page.evaluate(async () => {
        let release;
        window.moduleWait = new Promise(resolve => { release = resolve; });
        const pending = window.startHelp();
        window.setHelpHidden(true);
        release();
        await pending;
    });
    assert.equal(await fab.count(), 0, 'a late response must not resurrect a hidden bar');
    assert.deepEqual(await state(), { padding: '0px', root: 'rgb(18, 18, 18)', height: '' });
    await page.evaluate(() => document.documentElement.setAttribute('data-bs-theme', 'light'));
    assert.equal((await state()).root, 'rgb(244, 247, 246)');
    assert.deepEqual(errors, []);
    console.log('OK: hiding the help bar removes the reserved space, keeps the dark background, and survives reload.');
} finally {
    if (browser) await browser.close();
    await new Promise(done => server.close(done));
}
