import { API } from '../../../api.js';
import { billingLanguage, normalizeBillingText as normalize, mountBillingPending } from './billingQuickFilters.js?v=20261203-acciones';

const copy = {
    es: { title: 'Buscar en Facturación', categories: 'Buscar en', all: 'Todas las secciones', query: 'Nombre, número de protocolo o ID', hint: 'Elegí un resultado para abrir su reporte.', loading: 'Cargando el buscador…', missed: 'No se pudieron cargar algunas secciones. Podés reintentar.', retry: 'Reintentar', empty: 'No hay coincidencias con esta búsqueda.', close: 'Cerrar', more: 'Mostrar más', open: 'Abrir reporte', section: 'Entrar por sección', center: 'Centro de Facturación', intro: 'Encontrá una cuenta o entrá a la sección que necesitás.' },
    en: { title: 'Search Billing', categories: 'Search in', all: 'All sections', query: 'Name, protocol number or ID', hint: 'Choose a result to open its report.', loading: 'Loading the search directory…', missed: 'Some sections could not load. You can try again.', retry: 'Try again', empty: 'No matches for this search.', close: 'Close', more: 'Show more', open: 'Open report', section: 'Browse by section', center: 'Billing Center', intro: 'Find an account or go straight to a section.' },
    pt: { title: 'Buscar no Faturamento', categories: 'Buscar em', all: 'Todas as seções', query: 'Nome, número do protocolo ou ID', hint: 'Selecione um resultado para abrir o relatório.', loading: 'Carregando a busca…', missed: 'Algumas seções não puderam ser carregadas. Tente novamente.', retry: 'Tentar novamente', empty: 'Nenhum resultado para esta busca.', close: 'Fechar', more: 'Mostrar mais', open: 'Abrir relatório', section: 'Navegar por seção', center: 'Central de Faturamento', intro: 'Encontre uma conta ou acesse a seção desejada.' },
};
export const billingSearchLabels = () => copy[billingLanguage()] || copy.es;
const ids = {
    investigador: ['idUsr', '/users/list-investigators', u => [u.IdUsrA, [u.NombreA, u.ApellidoA].filter(Boolean).join(' ')]],
    depto: ['depto', '/deptos/list', d => [d.iddeptoA, d.NombreDeptoA, d.NombreOrganismoSimple]],
    org: ['org', '/deptos/list', d => [d.idOrganismo, d.NombreOrganismoSimple]],
    protocolo: ['idProt', '/billing/list-active-protocols', p => [p.idprotA, [p.nprotA, p.tituloA].filter(Boolean).join(' · '), p.nombreDepartamento]],
    institucion: ['idInst', '/billing/instituciones-derivadas', i => [i.id, i.nombre]],
};
const pageSize = 8;

function element(tag, cls, text) {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text) node.textContent = text;
    return node;
}

export function mountBillingSearch(container, categories, href) {
    if (!container || document.getElementById('billing-global-search')) return;
    const l = billingSearchLabels();
    const keywords = new Map();
    const trigger = element('button', 'btn btn-primary billing-search-trigger', l.title);
    trigger.id = 'billing-open-search';
    trigger.type = 'button';
    trigger.setAttribute('aria-haspopup', 'dialog');
    trigger.insertAdjacentHTML('afterbegin', '<i class="bi bi-search" aria-hidden="true"></i>');
    container.append(trigger);
    const dialog = element('dialog', 'billing-search-dialog');
    dialog.id = 'billing-global-search';
    dialog.setAttribute('aria-labelledby', 'billing-search-title');
    const head = element('header', 'billing-search-head');
    const heading = element('h2', 'h5 mb-0 fw-bold', l.title);
    heading.id = 'billing-search-title';
    const close = element('button', 'btn btn-outline-secondary btn-sm', l.close);
    close.type = 'button';
    close.addEventListener('click', () => dialog.close());
    head.append(heading, close);
    const body = element('div', 'billing-search-body');
    const fields = element('div', 'billing-search-inputs');
    const label = element('label', 'small fw-bold');
    const input = element('input', 'form-control');
    input.id = 'billing-search-input';
    input.type = 'search';
    input.placeholder = l.query;
    input.autocomplete = 'off';
    label.append(l.query, input);
    const typeLabel = element('label', 'small fw-bold');
    const select = element('select', 'form-select');
    select.setAttribute('aria-label', l.categories);
    select.append(new Option(l.all, 'all'), ...categories.map(({ key, label }) => new Option(label, key)));
    typeLabel.append(l.categories, select);
    fields.append(label, typeLabel);
    const hint = element('p', 'small text-muted mb-2', l.hint);
    const general = element('div', 'billing-search-default');
    mountBillingPending(general);
    const status = element('p', 'small text-muted mb-2');
    status.setAttribute('role', 'status');
    const retry = element('button', 'btn btn-outline-secondary btn-sm mb-2', l.retry);
    retry.type = 'button';
    retry.hidden = true;
    const results = element('div', 'billing-search-results');
    body.append(fields, hint, general, status, retry, results);
    dialog.append(head, body);
    document.body.append(dialog);
    let loaded = false;
    let loading = false;
    let failed = false;

    function render() {
        results.replaceChildren();
        body.scrollTop = 0;
        retry.hidden = !failed || loading;
        if (loading) {
            status.textContent = l.loading;
            return;
        }
        const tokens = normalize(input.value).replace(/[#.,]/g, ' ').split(/\s+/).filter(Boolean);
        let found = 0;
        for (const category of categories) {
            if (select.value !== 'all' && select.value !== category.key) continue;
            const match = (keywords.get(category.key) || []).filter(row => tokens.every(token => row.search.includes(token)));
            if (!match.length) continue;
            found += match.length;
            const group = element('section', 'billing-search-group');
            group.append(element('h3', 'billing-search-group-title', `${category.label} · ${match.length}`));
            const list = element('ul', 'billing-search-list');
            group.append(list);
            results.append(group);
            let offset = 0;
            const more = element('button', 'btn btn-link btn-sm', l.more);
            more.type = 'button';
            more.setAttribute('aria-label', `${l.more} · ${category.label}`);
            function appendPage() {
                const newLinks = match.slice(offset, offset + pageSize).map(row => {
                    const li = element('li');
                    const link = element('a', 'billing-search-result');
                    link.href = href(category.key, { [ids[category.key][0]]: row.id });
                    const info = element('span');
                    info.append(element('strong', '', row.label), element('small', 'text-muted', row.note ? `#${row.id} · ${row.note}` : `#${row.id}`));
                    link.append(info, element('span', 'billing-search-open', `${l.open} →`));
                    li.append(link);
                    list.append(li);
                    return link;
                });
                offset += pageSize;
                more.hidden = offset >= match.length;
                return newLinks[0];
            }
            more.addEventListener('click', () => appendPage()?.focus());
            appendPage();
            group.append(more);
        }
        status.textContent = failed ? l.missed : (!found ? l.empty : '');
    }
    async function load() {
        if (loading) return;
        loading = true;
        failed = false;
        render();
        const requests = new Map();
        await Promise.all(categories.filter(({ key }) => !keywords.has(key)).map(async ({ key }) => {
            const [, endpoint, map] = ids[key];
            if (!requests.has(endpoint)) requests.set(endpoint, API.request(endpoint));
            try {
                const response = await requests.get(endpoint);
                if (response?.status !== 'success' || !Array.isArray(response.data)) throw new Error('directory');
                const rows = new Map();
                for (const raw of response.data) {
                    const [id, label, note] = map(raw);
                    const numericId = Number(id);
                    if (!Number.isSafeInteger(numericId) || numericId <= 0 || !String(label || '').trim()) continue;
                    rows.set(numericId, { id: numericId, label, note, search: normalize(`${id} ${label} ${note || ''}`).replace(/[#.,]/g, ' ') });
                }
                keywords.set(key, [...rows.values()].sort((a, b) => a.label.localeCompare(b.label, billingLanguage())));
            } catch { failed = true; }
        }));
        loaded = true;
        loading = false;
        render();
    }
    trigger.addEventListener('click', () => {
        dialog.showModal();
        input.focus();
        if (!loaded) void load();
    });
    dialog.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        event.preventDefault();
        dialog.close();
    });
    dialog.addEventListener('close', () => trigger.focus());
    input.addEventListener('input', render);
    select.addEventListener('change', render);
    retry.addEventListener('click', () => void load());
}
