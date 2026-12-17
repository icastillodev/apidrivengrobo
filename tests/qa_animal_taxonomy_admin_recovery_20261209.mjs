import { readFileSync } from 'node:fs';
import { strict as assert } from 'node:assert';
import vm from 'node:vm';

const animals = readFileSync(new URL('../front/dist/js/pages/admin/animales.js', import.meta.url), 'utf8');
const users = readFileSync(new URL('../front/dist/js/pages/admin/usuarios.js', import.meta.url), 'utf8');
function section(s, a, b) {
    const from = s.indexOf(a);
    const to = s.indexOf(b, from + a.length);
    assert(from >= 0 && to > from, a);
    return s.slice(from, to);
}
class Option {
    constructor(text, value) { Object.assign(this, { text, value, dataset: {} }); }
    set value(value) { this._value = String(value); }
    get value() { return this._value; }
}
class Select {
    options = [];
    dataset = {};
    isConnected = true;
    _value = '';
    disabled = false;
    set innerHTML(markup) {
        const match = markup.match(/<option value="([^"]*)">([^<]*)/);
        this.replaceChildren(...(match ? [new Option(match[2], match[1])] : []));
    }
    replaceChildren(...options) { this.options = options; this._value = options[0]?.value ?? ''; }
    appendChild(option) { this.options.push(option); if (this.options.length === 1) this._value = option.value; }
    set value(value) { this._value = this.options.some(o => o.value === value) ? value : ''; }
    get value() { return this._value; }
    get selectedIndex() { return this.options.findIndex(o => o.value === this.value); }
}
let currentProtocol = '12';
let catalog = [];
let strains = [];
let calls = [];
const form = { dataset: {}, elements: { namedItem: () => ({ value: currentProtocol }) } };
const els = Object.fromEntries(['especie', 'categoria', 'cepa'].map(s => ['select-' + s + '-modal', new Select()]));
els['form-animal-full'] = form;
const saved = {
    protocolId: '12', idespA: 5, idsubespA: 9, idcepaA: 16,
    EspeNombreA: 'Especie histórica', SubEspeNombreA: 'Categoría histórica', CepaNombre: 'Cepa histórica'
};
const window = { _animalModalSavedTaxonomy: { ...saved }, calculateAnimalTotals() {} };
const ctx = vm.createContext({
    window, Option, document: { getElementById: id => els[id] ?? null, createElement: () => new Option('', '') },
    localStorage: { getItem: () => '7' }, sessionStorage: { getItem: () => null },
    API: { request: async url => {
        calls.push(url);
        const result = url.includes('protocol-species') ? catalog : strains;
        if (result === null) throw new Error('catálogo inaccesible');
        return { status: 'success', data: result };
    } }, console: { error() {} }
});
vm.runInContext(section(animals, 'window._speciesModalCache = null;', 'window.handleProtocolChange ='), ctx);
const species = els['select-especie-modal'];
const category = els['select-categoria-modal'];
const strain = els['select-cepa-modal'];

await window.loadSpeciesForProtocol('12', 9);
assert.deepEqual([species.value, category.value, strain.value], ['5','9','16']);
assert.equal(calls.filter(url => url.includes('/animals/cepas?')).length, 1);
assert.equal(form.dataset.speciesLoading, undefined);
catalog = null;
strains = null;
await window.loadSpeciesForProtocol('12', 9);
assert.deepEqual([species.value, category.value, strain.value], ['5','9','16']);

catalog = [{ idespA: 6, idsubespA: 10, EspeNombreA: 'Actual', SubEspeNombreA: 'Actual', existe: 1 }];
strains = [{ idcepaA: 17, CepaNombreA: 'Actual' }];
await window.loadSpeciesForProtocol('12', 9);
assert.deepEqual([species.value, category.value, strain.value], ['5','9','16']);
currentProtocol = '99';
await window.loadSpeciesForProtocol('99');
assert.deepEqual([species.value, category.value, strain.value], ['6','10','0']);
assert.equal(strain.options.some(o => o.value === '16'), false);
currentProtocol = '12';
window._animalModalSavedTaxonomy.idcepaA = 0;
await window.loadSpeciesForProtocol('12', 9);
assert.equal(strain.value, '0');
assert.match(strain.options[0].text, /guardado/);
console.log('PASS taxonomía guardada, catálogo vacío o error, sin cepa, y cambio de protocolo');

let role = 4;
const permissionWindow = {};
const resetCalls = [];
const permissionCtx = vm.createContext({
    window: permissionWindow,
    sessionStorage: { getItem: () => role },
    localStorage: { getItem: () => null },
    API: {},
    resetUserPassword: (_, endpoint, account) => resetCalls.push({endpoint, account})
});
vm.runInContext(section(users, 'function getAdminSessionRole()', 'function escapeHtmlAttr') +
    section(users, 'window.resetPassword = async (id)', 'window.openMensajeriaComposeAUsuario ='), permissionCtx);
for (const actor of [1,2,3,4,5,6]) {
    role = actor;
    for (const target of [1,2,3,4,5,6]) {
        permissionCtx.target = target;
        vm.runInContext('recoveryAccount = { id: 9, role: target }', permissionCtx);
        await permissionWindow.resetPassword(9);
        const call = resetCalls.pop();
        assert.equal(call.endpoint, '/users/reset-pass');
        assert.equal(!!call.account, actor === 1 ? target !== 1 : actor === 2 && target > 2);
    }
}
console.log('PASS roles de origen y destino del reseteo');
