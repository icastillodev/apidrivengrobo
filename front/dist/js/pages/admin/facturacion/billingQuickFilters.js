/** Shared visual filters and default. They do not change amounts or report totals. */
const copy = {
    es: { pending: 'Solo pendientes de pago', general: 'Preferencia general para los reportes', local: 'Solo en esta sección', inherited: 'Preferencia general', reset: 'Usar preferencia general', search: 'Buscar en los resultados…', count: 'filas visibles', noRows: 'No hay filas visibles con estos filtros.', hint: 'Se aplica a los resultados cargados. Los totales no cambian.', results: 'Filtros de resultados' },
    en: { pending: 'Unpaid only', general: 'Default for reports', local: 'This section only', inherited: 'General preference', reset: 'Use general preference', search: 'Search results…', count: 'visible rows', noRows: 'No rows match these filters.', hint: 'Applies to loaded results. Totals do not change.', results: 'Result filters' },
    pt: { pending: 'Somente pendentes de pagamento', general: 'Preferência geral dos relatórios', local: 'Somente nesta seção', inherited: 'Preferência geral', reset: 'Usar preferência geral', search: 'Buscar nos resultados…', count: 'linhas visíveis', noRows: 'Nenhuma linha corresponde aos filtros.', hint: 'Aplica-se aos resultados carregados. Os totais não mudam.', results: 'Filtros de resultados' },
};
export const billingLanguage = () => (document.documentElement.lang || 'es').toLowerCase().slice(0, 2);
const labels = () => copy[billingLanguage()] || copy.es;
const states = { es: ['No', 'Sí'], en: ['No', 'Yes'], pt: ['Não', 'Sim'] };
export function normalizeBillingText(value) {
    return String(value ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
}

const fallback = new Map();
function preferenceKey(scope) {
    const context = ['instId', 'userId'].map(key => {
        try { return sessionStorage.getItem(key) || localStorage.getItem(key) || '0'; } catch { return '0'; }
    }).join('.');
    return `grobo.billing.pending.${context}.${scope}`;
}
function read(scope) {
    const key = preferenceKey(scope);
    try { return localStorage.getItem(key); } catch { return fallback.get(key) ?? null; }
}
function save(scope, value) {
    const key = preferenceKey(scope);
    try {
        if (value == null) localStorage.removeItem(key);
        else localStorage.setItem(key, value);
    } catch { fallback.set(key, value); }
    window.dispatchEvent(new Event('billing-pending-preference'));
}
export const billingPending = (scope = 'general') => (read(scope) ?? read('general')) === '1';

export function mountBillingPending(container, scope = 'general', { compact = false, controls } = {}) {
    const l = labels();
    const box = document.createElement('div');
    box.className = compact ? 'billing-pending billing-pending-compact' : 'billing-pending';
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn btn-sm billing-pending-button';
    btn.textContent = l.pending;
    if (controls) btn.setAttribute('aria-controls', controls);
    const state = document.createElement('span');
    state.className = 'billing-pending-state';
    state.setAttribute('aria-hidden', 'true');
    if (compact) btn.append(state);
    const reset = document.createElement('button');
    reset.type = 'button';
    reset.className = 'billing-pending-reset';
    reset.textContent = l.reset;
    const note = document.createElement('small');
    note.className = 'billing-pending-note';
    const meta = document.createElement('div');
    meta.className = 'billing-pending-meta';
    meta.append(note, reset);
    if (scope !== 'general') btn.id = compact ? 'billing-pending-action' : 'billing-quick-pending';
    box.append(btn);
    if (compact) container.prepend(box);
    else { box.append(meta); container.append(box); }
    const render = () => {
        const on = billingPending(scope);
        const local = scope !== 'general' && read(scope) !== null;
        note.textContent = scope === 'general' ? l.general : (local ? l.local : l.inherited);
        reset.hidden = !local;
        btn.setAttribute('aria-pressed', String(on));
        state.textContent = (states[billingLanguage()] || states.es)[Number(on)];
    };
    btn.addEventListener('click', () => save(scope, billingPending(scope) ? '0' : '1'));
    reset.addEventListener('click', () => { save(scope, null); btn.focus(); });
    window.addEventListener('billing-pending-preference', render);
    window.addEventListener('storage', e => { if (e.key?.startsWith('grobo.billing.pending.')) render(); });
    render();
}

export function rowHasPendingAmount(row) {
    const state = String(row.dataset.estadoCobro || row.dataset.paymentStatus || '').toLowerCase();
    if (['4', 'anulado', 'cancelled', '3', 'pagado', 'paid'].includes(state)) return false;
    if (row.hasAttribute('data-billing-due')) {
        const amount = Number(row.dataset.billingDue);
        return Number.isFinite(amount) ? amount > 0.009 : null;
    }
    const amounts = [...row.querySelectorAll('input[type="checkbox"][data-monto]')]
        .map(input => Number.parseFloat(String(input.dataset.monto || '0').replace(',', '.')))
        .filter(Number.isFinite);
    if (amounts.length) return amounts.some(value => value > 0.009);
    if (['1','2','pendiente','parcial','unpaid','partial'].includes(state)) return true;
    return null;
}

export function installBillingResultFilters(scope) {
    const results = document.querySelector('#billing-results, #billing-results-org, #billing-results-inst');
    if (!results || document.getElementById('billing-quick-filters')) return;
    const l = labels();
    const section = document.createElement('section');
    section.id = 'billing-quick-filters';
    section.className = 'billing-result-filters';
    section.setAttribute('aria-label', l.results);
    section.hidden = true;
    const search = document.createElement('input');
    search.id = 'billing-quick-search';
    search.type = 'search';
    search.className = 'form-control form-control-sm';
    search.placeholder = l.search;
    search.setAttribute('aria-label', l.search);
    const counter = document.createElement('output');
    counter.className = 'small text-muted';
    counter.setAttribute('aria-live', 'polite');
    const resultTools = document.createElement('div');
    resultTools.className = 'billing-result-search';
    resultTools.append(search, counter);
    section.append(resultTools);
    mountBillingPending(section, scope, { controls: results.id });
    results.before(section);
    const actions = document.getElementById('billing-report-actions');
    if (actions) mountBillingPending(actions, scope, { compact: true, controls: results.id });
    const disabledByFilter = new WeakSet();
    let scheduled = false;

    function schedule() {
        if (scheduled) return;
        scheduled = true;
        queueMicrotask(applyFilters);
    }
    function applyFilters() {
        scheduled = false;
        const rows = [...results.querySelectorAll('tbody > tr')].filter(row =>
            !row.classList.contains('d-none')
            && (row.hasAttribute('data-billing-due') || row.querySelector('input[type="checkbox"][data-monto]')));
        section.hidden = rows.length === 0;
        const term = normalizeBillingText(search.value);
        const pendingOnly = billingPending(scope);
        let count = 0;
        for (const row of rows) {
            const matches = !term || normalizeBillingText(row.textContent).includes(term);
            const show = matches && (!pendingOnly || rowHasPendingAmount(row) !== false);
            row.toggleAttribute('data-billing-filter-hidden', !show);
            for (const input of row.querySelectorAll('input[type="checkbox"][data-monto]')) {
                if (!show) {
                    if (!input.disabled) {
                        input.disabled = true;
                        disabledByFilter.add(input);
                    }
                    if (input.checked) {
                        input.checked = false;
                        input.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                } else if (disabledByFilter.has(input)) {
                    input.disabled = false;
                    disabledByFilter.delete(input);
                }
            }
            if (show) count++;
        }
        // Keep headings for visible groups; hide purely decorative separators inside a table when filtered.
        for (const row of results.querySelectorAll('tbody > tr')) {
            if (row.cells.length !== 1 || row.cells[0].colSpan <= 1 || !row.nextElementSibling) continue;
            let next = row.nextElementSibling;
            let hasVisible = false;
            while (next && (next.cells.length > 1 || next.cells[0]?.colSpan === 1)) {
                if (!next.hasAttribute('data-billing-filter-hidden')) { hasVisible = true; break; }
                next = next.nextElementSibling;
            }
            row.toggleAttribute('data-billing-filter-hidden', Boolean(term || pendingOnly) && !hasVisible);
        }
        for (const group of results.querySelectorAll('.card-org, .card-protocolo, .card-inst, .card-insumos-generales')) {
            const groupRows = group.querySelectorAll('tbody > tr');
            const hasReportRows = group.querySelector('tbody > tr[data-billing-due], tbody > tr input[data-monto]');
            group.toggleAttribute('data-billing-filter-hidden', Boolean((term || pendingOnly) && hasReportRows
                && [...groupRows].every(row => row.hasAttribute('data-billing-filter-hidden') || row.classList.contains('d-none')
                    || (row.cells.length === 1 && row.cells[0].colSpan > 1))));
        }
        counter.textContent = count ? `${count} ${l.count} · ${l.hint}` : l.noRows;
    }
    search.addEventListener('input', schedule);
    window.addEventListener('billing-pending-preference', schedule);
    window.addEventListener('storage', e => { if (e.key?.startsWith('grobo.billing.pending.')) schedule(); });
    results.addEventListener('change', schedule, true);
    new MutationObserver(schedule).observe(results, { childList: true, subtree: true });
    schedule();
}
