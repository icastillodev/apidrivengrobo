/** Billing navigation, global account search, and individual CSV export. */
import { API } from '../../../api.js';
import { billingTipoExento, billingInsumoDebeCobrable } from './billingLocale.js';
import { billingSearchLabels, mountBillingSearch } from './billingSearch.js?v=20261203-tarjetas';
import { installBillingResultFilters, mountBillingPending } from './billingQuickFilters.js?v=20261203-tarjetas';

const txF = () => window.txt?.facturacion || {};
const txH = () => txF().hub || {};

function esc(s) {
    return String(s ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

const CATEGORIES = new Set(['index', 'depto', 'org', 'investigador', 'protocolo', 'institucion']);
const appRoot = new URL('../../../../../', import.meta.url);
const prettyAdmin = new URL('admin/', appRoot);

/** /admin apunta a rutas sin extensión. Los archivos .html viven bajo /paginas. */
export function billingPageHref(category, query) {
    const page = CATEGORIES.has(category) ? category : 'index';
    const pretty = window.location.pathname.startsWith(prettyAdmin.pathname);
    const path = pretty ? `admin/facturacion/${page}` : `paginas/admin/facturacion/${page}.html`;
    const url = new URL(path, appRoot);
    if (query) url.search = new URLSearchParams(query).toString();
    return url.pathname + url.search;
}

function categories() {
    const f = txF();
    return [
        { key: 'depto', label: f.por_depto || 'Por departamento', detail: f.desc_depto || 'Consultar los cargos de un departamento.', icon: 'bi-building-gear' },
        { key: 'org', label: f.por_organizacion || 'Por organización', detail: f.desc_organizacion || 'Comparar los departamentos de una organización.', icon: 'bi-diagram-3' },
        { key: 'investigador', label: f.por_investigador || 'Por persona', detail: f.desc_investigador || 'Ver el estado de cuenta de un investigador.', icon: 'bi-person-vcard' },
        { key: 'protocolo', label: f.por_protocolo || 'Por protocolo', detail: f.desc_protocolo || 'Ver pedidos y alojamientos de un protocolo.', icon: 'bi-file-earmark-medical' },
        { key: 'institucion', label: f.por_institucion || 'Por institución', detail: f.desc_institucion || 'Revisar la facturación entre instituciones.', icon: 'bi-buildings-fill' },
    ];
}

export function mountBillingCategoryTabs(container, activeKey, items = categories()) {
    if (!container) return;
    const tabs = [
        { key: 'index', label: txH().tab_centro || 'Centro', icon: 'bi-grid' }, ...items,
    ];
    container.innerHTML = `<ul class="nav nav-pills flex-wrap gap-1 mb-0">
        ${tabs.map(t => `<li class="nav-item"><a class="nav-link fw-bold small${t.key === activeKey ? ' active' : ''}"
            href="${esc(billingPageHref(t.key))}"${t.key === activeKey ? ' aria-current="page"' : ''}>
            <i class="bi ${t.icon} me-1" aria-hidden="true"></i>${esc(t.label)}</a></li>`).join('')}
    </ul>`;
}

export async function initBillingPageHub(activeCategory) {
    const items = categories();
    const nav = document.getElementById('billing-category-tabs');
    const controls = document.getElementById('billing-page-toolbar');
    document.querySelectorAll('a[data-billing-page]').forEach(link => {
        link.href = billingPageHref(link.dataset.billingPage);
    });
    if (activeCategory === 'index') {
        const text = billingSearchLabels();
        for (const [id, value] of [['billing-center-title', text.center], ['billing-center-intro', text.intro], ['billing-center-sections', text.section]]) {
            const place = document.getElementById(id);
            if (place) place.textContent = value;
        }
        const grid = document.getElementById('billing-hub-grid');
        if (grid) grid.innerHTML = items.map(t => `<a class="card-billing-option" href="${esc(billingPageHref(t.key))}" data-billing-category="${t.key}">
            <span class="billing-card-icon" aria-hidden="true"><i class="bi ${t.icon}"></i></span>
            <span class="billing-card-copy"><strong>${esc(t.label)}</strong><small>${esc(t.detail)}</small></span>
            <span class="billing-card-arrow" aria-hidden="true"><i class="bi bi-arrow-right"></i></span></a>`).join('');
    } else {
        mountBillingCategoryTabs(nav, activeCategory, items);
        installBillingResultFilters(activeCategory);
    }
    if (controls) {
        mountBillingSearch(controls, items, billingPageHref);
        if (activeCategory === 'index') mountBillingPending(controls);
    }
}

export function downloadBillingPersonCsv(data, id) {
    if (!data || !id) return;
    const safe = value => {
        let s = String(value ?? '');
        if (typeof value !== 'number' && /^[=+@\-\t\r]/.test(s)) s = "'" + s;
        return '"' + s.replace(/"/g, '""') + '"';
    };
    const rows = [['Tipo', 'Referencia', 'Detalle', 'Total', 'Pagado', 'Debe'],
        ...flattenReportToLines(data).map(ln => [ln.tipo, ln.ref, ln.desc, ln.total, ln.pagado, ln.debe])];
    const csv = '\ufeff' + rows.map(row => row.map(safe).join(';')).join('\r\n');
    const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8;' }));
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = `estado-cuenta-${id}.csv`;
    anchor.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

async function fetchInvestigadorReport(idUsr, desde, hasta, facturacionDerivacion) {
    const res = await API.request('/billing/investigador-report', 'POST', {
        idUsr,
        desde: desde || null,
        hasta: hasta || null,
        chkAni: true,
        chkIns: true,
        facturacionDerivacion,
    });
    if (res.status !== 'success') {
        throw new Error(res.message || window.txt?.generales?.error || 'Error');
    }
    return res.data || {};
}

function flattenReportToLines(data) {
    const lines = [];
    const pushLine = (tipo, ref, desc, total, pagado, debe) => {
        const t = parseFloat(total) || 0;
        const p = parseFloat(pagado) || 0;
        const d = parseFloat(debe) || 0;
        if (t <= 0 && p <= 0 && d <= 0) return;
        lines.push({ tipo, ref, desc, total: t, pagado: p, debe: d });
    };

    (data.insumosGenerales || []).forEach((ins) => {
        if (billingTipoExento(ins)) return;
        const debe = billingInsumoDebeCobrable(ins);
        const pagado = parseFloat(ins.pagado || 0);
        const total = parseFloat(ins.total_item || 0) || debe + pagado;
        pushLine('insumo', `#${ins.id}`, ins.detalle_completo || ins.solicitante || '', total, pagado, debe);
    });

    (data.protocolos || []).forEach((prot) => {
        const protLbl = `${prot.nprotA || ''} ${prot.tituloA || ''}`.trim();
        (prot.formularios || []).forEach((f) => {
            if (billingTipoExento(f)) return;
            const total = parseFloat(f.total || 0);
            const pagado = parseFloat(f.pagado || 0);
            const debe = parseFloat(f.debe || 0);
            pushLine('form', `#${f.id}`, protLbl, total, pagado, debe);
        });
        (prot.alojamientos || []).forEach((a) => {
            const total = parseFloat(a.total || 0);
            const pagado = parseFloat(a.pagado || 0);
            const debe = parseFloat(a.debe || 0);
            pushLine('aloj', `#${a.historia || a.last_id || ''}`, protLbl, total, pagado, debe);
        });
        (prot.insumos || []).forEach((ins) => {
            if (billingTipoExento(ins)) return;
            const debe = billingInsumoDebeCobrable(ins);
            const pagado = parseFloat(ins.pagado || 0);
            const total = parseFloat(ins.total_item || 0) || debe + pagado;
            pushLine('insumo', `#${ins.id}`, protLbl, total, pagado, debe);
        });
    });

    return lines;
}

export async function fetchBillingPersonSummary(idUsr, desde, hasta) {
    const data = await fetchInvestigadorReport(idUsr, desde, hasta, 'todos');
    const t = data.totales || {};
    return {
        debe: parseFloat(t.globalDeuda || 0),
        pagado: parseFloat(t.totalPagado || 0),
        nombre: data.perfil?.NombreCompleto || '',
    };
}
