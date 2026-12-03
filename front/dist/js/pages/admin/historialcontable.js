import { API } from '../../api.js';
import { formatBillingMoney, getBillingLocale } from './facturacion/billingLocale.js';

const copy = {
    es: {
        title: 'Historial contable', subtitle: 'Movimientos de la institución, del más reciente al más antiguo.',
        export: 'Exportar CSV', type: 'Tipo de movimiento', all: 'Todos', searchLabel: 'Buscar movimientos',
        searchPlaceholder: 'N.º de movimiento, referencia o detalle', search: 'Buscar', clear: 'Limpiar',
        date: 'Fecha y hora', movement: 'Movimiento', amount: 'Importe', actor: 'Realizado por', actorRole: 'Perfil al momento del cambio', detail: 'Detalle',
        back: 'Anterior', next: 'Siguiente', close: 'Cerrar', see: 'Ver detalle',
        loading: 'Cargando movimientos…', empty: 'No hay movimientos para esta búsqueda.',
        loadError: 'No se pudo cargar el historial contable. Probá de nuevo.',
        exportError: 'No se pudo exportar el historial contable.',
        INGRESO: 'Ingreso de saldo', RETIRO: 'Retiro de saldo', PAGO: 'Pago', DEVOLUCION: 'Devolución',
        AJUSTE: 'Ajuste de importe', TARIFA: 'Cambio de tarifario', OTRO: 'Otro movimiento',
        reference: 'Referencia', affected: 'Cuenta afectada', transfer: 'Transferencia', note: 'Comentario',
        receipt: 'Comprobante', previous: 'Importe anterior', current: 'Importe nuevo',
        unknown: 'No registrado', historical: 'Este registro antiguo solo guardó el importe nuevo. No confirma qué había antes.',
        pedido: 'Pedido', alojamiento: 'Alojamiento', tramo: 'Tramo', derivado: 'Pedido derivado',
        tarifario: 'Tarifario', institucion: 'Institución', user: 'Usuario', change: 'Cambio',
        operation: 'Operación registrada', PAGO_ALOJ: 'Abono de alojamiento', LIQUIDACION_ALOJ: 'Liquidación de alojamiento',
        LIQUIDACION: 'Liquidación de pedido', LIQUIDACION_INST_DERIV: 'Liquidación entre instituciones',
    },
    en: {
        title: 'Accounting history', subtitle: 'Institution transactions, newest first.',
        export: 'Export CSV', type: 'Transaction type', all: 'All', searchLabel: 'Search transactions',
        searchPlaceholder: 'Transaction number, reference or detail', search: 'Search', clear: 'Clear',
        date: 'Date and time', movement: 'Transaction', amount: 'Amount', actor: 'Performed by', actorRole: 'Role at time of change', detail: 'Details',
        back: 'Previous', next: 'Next', close: 'Close', see: 'View details',
        loading: 'Loading transactions…', empty: 'No transactions match your search.',
        loadError: 'Could not load accounting history. Try again.', exportError: 'Could not export accounting history.',
        INGRESO: 'Balance deposit', RETIRO: 'Balance withdrawal', PAGO: 'Payment', DEVOLUCION: 'Refund',
        AJUSTE: 'Amount adjustment', TARIFA: 'Rate change', OTRO: 'Other transaction',
        reference: 'Reference', affected: 'Affected account', transfer: 'Transfer', note: 'Note', receipt: 'Receipt',
        previous: 'Previous amount', current: 'New amount', unknown: 'Not recorded',
        historical: 'Earlier record. The previous amount was not saved.',
        pedido: 'Order', alojamiento: 'Housing', tramo: 'Housing segment', derivado: 'Referred order',
        tarifario: 'Rate schedule', institucion: 'Institution', user: 'User', change: 'Change',
        operation: 'Recorded operation', PAGO_ALOJ: 'Housing payment', LIQUIDACION_ALOJ: 'Housing settlement',
        LIQUIDACION: 'Order settlement', LIQUIDACION_INST_DERIV: 'Inter-institution settlement',
    },
    pt: {
        title: 'Histórico contábil', subtitle: 'Movimentações da instituição, das mais recentes às mais antigas.',
        export: 'Exportar CSV', type: 'Tipo de movimentação', all: 'Todas', searchLabel: 'Buscar movimentações',
        searchPlaceholder: 'Número da movimentação, referência ou detalhe', search: 'Buscar', clear: 'Limpar',
        date: 'Data e hora', movement: 'Movimentação', amount: 'Valor', actor: 'Realizado por', actorRole: 'Perfil no momento da alteração', detail: 'Detalhes',
        back: 'Anterior', next: 'Próxima', close: 'Fechar', see: 'Ver detalhes',
        loading: 'Carregando movimentações…', empty: 'Nenhuma movimentação corresponde à busca.',
        loadError: 'Não foi possível carregar o histórico contábil. Tente novamente.',
        exportError: 'Não foi possível exportar o histórico contábil.',
        INGRESO: 'Crédito de saldo', RETIRO: 'Retirada de saldo', PAGO: 'Pagamento', DEVOLUCION: 'Devolução',
        AJUSTE: 'Ajuste de valor', TARIFA: 'Mudança de tarifa', OTRO: 'Outra movimentação',
        reference: 'Referência', affected: 'Conta afetada', transfer: 'Transferência', note: 'Observação', receipt: 'Comprovante',
        previous: 'Valor anterior', current: 'Novo valor', unknown: 'Não registrado',
        historical: 'Registro anterior. O valor anterior não foi salvo.',
        pedido: 'Pedido', alojamiento: 'Alojamento', tramo: 'Trecho de alojamento', derivado: 'Pedido encaminhado',
        tarifario: 'Tabela de preços', institucion: 'Instituição', user: 'Usuário', change: 'Alteração',
        operation: 'Operação registrada', PAGO_ALOJ: 'Pagamento de alojamento', LIQUIDACION_ALOJ: 'Liquidação de alojamento',
        LIQUIDACION: 'Liquidação de pedido', LIQUIDACION_INST_DERIV: 'Liquidação entre instituições',
    },
};

const el = id => document.getElementById(id);
const language = () => copy[document.documentElement.lang.slice(0, 2)] || copy.es;
const text = key => language()[key] || copy.es[key] || key;
const present = value => value != null && value !== '';
const actorName = row => row.actor || (Number(row.actor_id) > 0 ? `${text('user')} #${row.actor_id}` : text('unknown'));
const reference = row => row.reference_id ? `${text(row.reference_type)} #${row.reference_id}` : '';
const identifier = row => `${row.source}-${row.movement_id}`;
const valueDisplay = value => present(value) && Number.isFinite(Number(value))
    ? formatBillingMoney(value, 2, 4)
    : (present(value) ? String(value) : '—');
const dateDisplay = value => {
    // SQL timestamps represent the wall clock stored by GROBO. Avoid adding a browser offset.
    const [date, clock] = String(value ?? '').split(/[ T]/);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return date || '—';
    const d = new Date(date + 'T00:00:00Z');
    const label = d.toLocaleDateString(getBillingLocale(), { timeZone: 'UTC' });
    return clock && /^\d{2}:\d{2}/.test(clock) ? `${label} · ${clock.slice(0, 8)}` : label;
};

let page = 1;
let pages = 1;
let pending;
let filters = { search: '', type: 'all' };

function query(paging) {
    const params = new URLSearchParams({ movements: '1' });
    if (paging) {
        params.set('page', String(page));
        params.set('per_page', '15');
    }
    if (filters.type !== 'all') params.set('type', filters.type);
    if (filters.search) params.set('search', filters.search);
    return params;
}

function node(tag, content, className = '') {
    const item = document.createElement(tag);
    if (present(content)) item.textContent = String(content);
    if (className) item.className = className;
    return item;
}

function paymentDescription(row) {
    if (row.concept) return row.concept;
    const label = language()[row.operation];
    if (label) return label;
    return reference(row) || text(row.kind);
}

function showDetail(row) {
    const list = el('movement-detail-content');
    list.replaceChildren();
    const add = (label, value) => {
        if (present(value)) list.append(node('dt', label, 'text-muted'), node('dd', value, 'mb-3'));
    };
    el('movement-detail-title').textContent = `${paymentDescription(row)} · ${identifier(row)}`;
    add(text('date'), dateDisplay(row.event_date));
    add(text('type'), text(row.kind));
    add(text('reference'), reference(row));
    if (present(row.amount)) add(text('amount'), valueDisplay(row.amount));
    if (present(row.previous_amount) || present(row.new_amount)) {
        add(text('previous'), present(row.previous_amount) ? valueDisplay(row.previous_amount) : text('unknown'));
        add(text('current'), present(row.new_amount) ? valueDisplay(row.new_amount) : text('unknown'));
    }
    add(text('actor'), actorName(row));
    const role = Number(row.actor_role);
    const roles = { 1: 'GeckoDev', 2: 'Superadmin', 4: 'Admin', 5: 'Asistente', 6: 'Laboratorio' };
    if (roles[role]) add(text('actorRole'), window.txt?.roles?.[role] || roles[role]);
    add(text('affected'), row.affected || (Number(row.affected_id) > 0 ? `${text('user')} #${row.affected_id}` : ''));
    add(text('transfer'), row.transfer);
    add(text('note'), row.note);
    add(text('receipt'), row.receipt);
    if (row.source === 'H') add(text('detail'), text('historical'));
    if (row.kind === 'OTRO') add(text('operation'), row.operation);
    let detail;
    try {
        detail = typeof row.detail === 'string' ? JSON.parse(row.detail) : row.detail;
    } catch {
        detail = null;
    }
    const detailValue = v => present(v) && !Number.isNaN(Number(v)) ? valueDisplay(v) : (v ?? '—');
    for (const field of Array.isArray(detail) ? detail : []) {
        if (field?.field) add(field.field, `${detailValue(field.before)} → ${detailValue(field.after)}`);
    }
    el('movement-detail').showModal();
}

function renderRows(rows) {
    const body = el('table-body-historial');
    body.replaceChildren();
    for (const row of rows) {
        const tr = node('tr');
        const date = node('td', dateDisplay(row.event_date), 'small text-nowrap');
        const move = node('td');
        move.append(node('span', text(row.kind), 'badge rounded-pill text-bg-light border mb-1'));
        const description = paymentDescription(row);
        const referenceLabel = reference(row);
        if (description !== text(row.kind) && description !== referenceLabel) {
            move.append(node('div', description, 'fw-bold'));
        }
        move.append(node('div', [identifier(row), referenceLabel].filter(Boolean).join(' · '), 'small text-muted'));
        const amount = node('td', '', 'text-end amount');
        if (present(row.previous_amount)) {
            amount.append(node('span', valueDisplay(row.previous_amount) + ' → ', 'text-muted small'));
        }
        const income = row.kind === 'INGRESO' && Number(row.amount) > 0;
        amount.append(node('span', (income ? '+' : '') + valueDisplay(row.amount ?? row.new_amount),
            'fw-bold' + (income ? ' text-success' : '')));
        const actor = node('td', actorName(row), 'small');
        const action = node('td', '', 'text-end');
        const button = node('button', text('see'), 'btn btn-outline-secondary btn-sm text-nowrap');
        button.type = 'button';
        button.setAttribute('aria-label', `${text('see')} ${identifier(row)}`);
        button.addEventListener('click', () => showDetail(row));
        action.append(button);
        tr.append(date, move, amount, actor, action);
        body.append(tr);
    }
}

function pagination(loading = false) {
    el('movement-prev').disabled = loading || page <= 1;
    el('movement-next').disabled = loading || page >= pages;
    el('movement-page').textContent = `${page} / ${pages}`;
    el('movement-pagination').classList.toggle('d-none', pages <= 1);
}

async function load() {
    pending?.abort();
    const request = new AbortController();
    pending = request;
    const info = el('table-info');
    const error = el('historial-carga-error');
    error.classList.add('d-none');
    info.textContent = text('loading');
    el('movement-table').setAttribute('aria-busy', 'true');
    pagination(true);
    try {
        const data = await API.request('/billing/audit-history?' + query(true), 'GET', null, {
            signal: request.signal, cache: 'no-store',
        });
        if (pending !== request) return;
        if (data.status !== 'success' || !Array.isArray(data.data) || !data.pagination) throw new Error('history');
        const total = Number(data.pagination.total) || 0;
        pages = Math.max(1, Number(data.pagination.pages) || 1);
        page = Math.max(1, Number(data.pagination.page) || 1);
        renderRows(data.data);
        info.textContent = total
            ? `${(page - 1) * 15 + 1}–${(page - 1) * 15 + data.data.length} / ${total.toLocaleString(getBillingLocale())}`
            : text('empty');
    } catch (err) {
        if (pending !== request || err.name === 'AbortError') return;
        renderRows([]);
        pages = page = 1;
        info.textContent = '';
        error.textContent = text('loadError');
        error.classList.remove('d-none');
    } finally {
        if (pending === request) {
            el('movement-table').setAttribute('aria-busy', 'false');
            pagination();
        }
    }
}

async function exportCsv() {
    const button = el('btn-excel');
    button.disabled = true;
    try {
        const token = sessionStorage.getItem('token') || localStorage.getItem('token') || '';
        const response = await fetch(API.urlBase + '/billing/audit-history-csv?' + query(false), {
            headers: { Authorization: 'Bearer ' + token }, cache: 'no-store',
        });
        if (!response.ok || !response.headers.get('content-type')?.includes('text/csv')) throw new Error('csv');
        const href = URL.createObjectURL(await response.blob());
        const link = document.createElement('a');
        link.href = href;
        link.download = 'GROBO_Historial_Contable.csv';
        link.click();
        setTimeout(() => URL.revokeObjectURL(href), 5000);
    } catch {
        const error = el('historial-carga-error');
        error.textContent = text('exportError');
        error.classList.remove('d-none');
    } finally {
        button.disabled = false;
    }
}

export async function initHistorialContable() {
    for (const item of document.querySelectorAll('[data-movement-copy]')) item.textContent = text(item.dataset.movementCopy);
    for (const item of document.querySelectorAll('[data-movement-placeholder]')) item.placeholder = text(item.dataset.movementPlaceholder);
    el('movement-filters').addEventListener('submit', event => {
        event.preventDefault();
        filters = { type: el('filter-type').value, search: el('search-input').value.trim() };
        page = 1;
        void load();
    });
    el('filter-type').addEventListener('change', () => el('movement-filters').requestSubmit());
    el('movement-filters').addEventListener('reset', () => {
        filters = { type: 'all', search: '' };
        page = 1;
        void load();
    });
    el('movement-prev').addEventListener('click', () => { if (page > 1) { page--; void load(); } });
    el('movement-next').addEventListener('click', () => { if (page < pages) { page++; void load(); } });
    el('btn-excel').addEventListener('click', exportCsv);
    await load();
}
