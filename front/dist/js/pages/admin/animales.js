// 1. IMPORTACIONES
import { API } from '../../api.js';
import { eachPagedExportBatch, safeCsvCell, downloadCsvRows } from '../../utils/pagedCsvExport.js?v=20261112a';
import { refreshMenuNotifications } from '../../components/MenuComponent.js';
import { getTipoFormBadgeStyle } from '../../utils/badgeTipoForm.js';
import {
    renderDerivacionTarifariosToolbar,
    renderDerivacionRouteBadge,
    renderDerivacionProtocoloDeptoBadge,
    getDerivacionProtocoloDepto,
} from '../../utils/derivacionTarifariosUI.js';
import { openMensajeriaCompose } from '../../utils/mensajeriaCompose.js';
import { puedeEliminarFormularioAdminSede, runAdminFormularioDelete } from '../../utils/adminFormularioDelete.js';
import { translatePage } from '../../utils/i18n.js';
import { showLoader, hideLoader } from '../../components/LoaderComponent.js';
import { createAdminListPageCache } from '../../utils/adminListPageCache.js?v=20261112e';
import { getDepartmentsCached } from '../../utils/referenceDataCache.js?v=20261112e';
import { setTbodyLoadingSpinner, setTbodyMessageRow } from '../../utils/tableInlineLoading.js';
import { formatAdminProtocolOptionLabel, withCurrentProtocolOption } from '../../utils/formProtocolLabels.js?v=20261006c';
import { mapAnimalFormCepaApiError } from '../../utils/animalFormCepaErrors.js';
import {
    ensureJsPdfAutoTable,
    pdfDash,
    pdfSelText,
    pdfNamed,
    pdfElText,
    pdfPick,
    pdfFmtDate,
    startPedidoFichaPdf,
    pdfKvTable,
    pdfNoteBlock,
} from '../../utils/groboPedidoFichaPdf.js?v=20261006';

function ensureAdminAnimalesPdfLibs() {
    return ensureJsPdfAutoTable();
}

let allAnimals = [];
/** Total de filas que cumplen filtros (servidor). */
let totalAnimalesList = 0;
let currentPage = 1;
const rowsPerPage = 15;
let sortConfig = { key: 'idformA', direction: 'none' };
let formDataCache = null;
let openedAnimalFromUrl = false;
/** Mientras es true, el listado no usa spinner en tabla (solo loader global en la primera carga). */
let animalesListBootLocked = false;

function formatAnimalFechaPrecioRef(iso) {
    if (!iso || String(iso).trim() === '') return '—';
    const d = String(iso).trim().slice(0, 10);
    if (/^\d{4}-\d{2}-\d{2}$/.test(d)) {
        const [y, m, day] = d.split('-');
        return `${day}/${m}/${y}`;
    }
    return iso;
}

/** Hay opciones de cepa reales en el modal (más fiable que el flag global ante carreras async). */
function animalModalHasCepaChoices() {
    const sel = document.getElementById('select-cepa-modal');
    if (!sel || sel.disabled) return false;
    return Array.from(sel.options || []).some((o) => o.value && String(o.value) !== '0');
}

function buildAnimalesListQuery(extra = {}) {
    const instId = localStorage.getItem('instId');
    const limit = extra.limit != null ? extra.limit : rowsPerPage;
    const offset = extra.offset != null ? extra.offset : (currentPage - 1) * rowsPerPage;
    const p = new URLSearchParams();
    p.set('inst', instId);
    if (!extra.fullLoad) {
        p.set('limit', String(limit));
        p.set('offset', String(offset));
    }
    Object.keys(extra).forEach((k) => {
        if (k === 'limit' || k === 'offset' || k === 'fullLoad') return;
        if (extra[k] != null && extra[k] !== '') p.set(k, String(extra[k]));
    });
    const status = document.getElementById('filter-status-animal')?.value || 'all';
    const deriv = document.getElementById('filter-deriv-animal')?.value || 'all';
    const retiro = document.getElementById('filter-retiro-animal')?.value || '';
    const q = document.getElementById('search-input-animal')?.value?.trim() || '';
    const filterCol = document.getElementById('filter-column-animal')?.value || 'all';
    p.set('status', status);
    p.set('deriv', deriv);
    if (retiro) p.set('retiro', retiro);
    if (q) p.set('q', q);
    p.set('filter_col', filterCol);
    if (String(filterCol).startsWith('origin::')) {
        p.set('origin', filterCol);
    }
    const { sort_key, sort_dir } = getSortApiParams();
    p.set('sort_key', sort_key);
    p.set('sort_dir', sort_dir);
    return p;
}

function getSortApiParams() {
    let key = sortConfig.key || 'idformA';
    let dir = 'DESC';
    if (sortConfig.direction === 'asc') dir = 'ASC';
    if (sortConfig.direction === 'desc') dir = 'DESC';
    if (sortConfig.direction === 'none') {
        key = 'idformA';
        dir = 'DESC';
    }
    return { sort_key: key, sort_dir: dir };
}

const animalesPageCacheApi = createAdminListPageCache(rowsPerPage, buildAnimalesListQuery, '/animals/all');

async function fetchAnimalRowById(idformA) {
    const instId = localStorage.getItem('instId');
    const res = await API.request(`/animals/all?inst=${instId}&idformA=${encodeURIComponent(idformA)}&limit=1&offset=0`);
    if (res?.status === 'success' && Array.isArray(res.data) && res.data[0]) return res.data[0];
    return null;
}

async function fetchAnimalesList(opts = {}) {
    let loading = typeof opts === 'object' && opts !== null ? (opts.loading ?? 'inline') : 'inline';
    if (animalesListBootLocked) loading = 'none';

    const prefetchGen = animalesPageCacheApi.syncFiltersKey();

    if (animalesPageCacheApi.pageCache.has(currentPage) && !opts.forceServer) {
        allAnimals = animalesPageCacheApi.pageCache.get(currentPage);
        renderTableBody(allAnimals);
        animalesPageCacheApi.schedulePrefetchAround(totalAnimalesList, currentPage, prefetchGen);
        return;
    }

    const tbody = document.getElementById('table-body-animals');
    if (loading === 'inline' && tbody) {
        setTbodyLoadingSpinner(tbody, {
            colspan: 13,
            layout: 'inventory',
            spinnerTone: 'success',
            message: window.txt?.admin_animales?.cargando_pagina || 'Cargando esta página…',
        });
    }
    try {
        const res = await animalesPageCacheApi.fetchPage(currentPage);
        if (res?.status === 'success') {
            if (typeof res.total === 'number') {
                allAnimals = Array.isArray(res.data) ? res.data : [];
                totalAnimalesList = res.total;
            } else {
                allAnimals = Array.isArray(res.data) ? res.data : [];
                totalAnimalesList = allAnimals.length;
            }
            animalesPageCacheApi.pageCache.set(currentPage, [...allAnimals]);
            renderTableBody(allAnimals);
            animalesPageCacheApi.schedulePrefetchAround(totalAnimalesList, currentPage, prefetchGen);
        }
    } catch (e) {
        console.error('❌ Error cargando animales:', e);
        if (tbody) {
            setTbodyMessageRow(tbody, {
                colspan: 13,
                variant: 'danger',
                layout: 'inventory',
                message: window.txt?.generales?.error_carga || 'Error al cargar datos.',
            });
        }
    }
}

function getI18nValue(path) {
    if (!path) return '';
    const parts = String(path).split('.');
    let cur = window.txt;
    for (const p of parts) {
        if (!cur || typeof cur !== 'object') return '';
        cur = cur[p];
    }
    return (typeof cur === 'string') ? cur : '';
}

/**
 * INICIALIZACIÓN DE LA PÁGINA
 */
export async function initAnimalesPage() {
    animalesListBootLocked = true;
    try {
        showLoader({ upgradeOnly: true, staticPhrase: '' });
        // Los filtros auxiliares se completan sin bloquear el primer listado.
        void setupOriginInstitutionFilterAnimal().catch(error => {
            console.warn('GROBO filtro de origen no disponible', error?.name);
        });
        await fetchAnimalesList({ loading: 'none' });
        setupSortHeaders();
        await openAnimalFromUrlIfNeeded();
        await new Promise((resolve) => {
            requestAnimationFrame(() => requestAnimationFrame(resolve));
        });
    } catch (error) {
        console.error('❌ Error:', error);
    } finally {
        hideLoader();
    }

    document.getElementById('btn-excel-animal').onclick = () => {
        new bootstrap.Modal(document.getElementById('modal-excel-animal')).show();
    };

    const reopenId = sessionStorage.getItem('reopenAnimalId');
    if (reopenId) {
        sessionStorage.removeItem('reopenAnimalId');
        setTimeout(async () => {
            let animalData = allAnimals.find((a) => String(a.idformA) === String(reopenId));
            if (!animalData) animalData = await fetchAnimalRowById(reopenId);
            if (animalData) window.openAnimalModal(animalData);
        }, 600);
    }

    document.addEventListener('focusin', (e) => {
        if (e.target.closest('.swal2-container')) {
            e.stopImmediatePropagation();
        }
    }, true);

    document.getElementById('btn-search-animal').onclick = () => { currentPage = 1; fetchAnimalesList(); };
    document.getElementById('filter-status-animal').onchange = () => { currentPage = 1; fetchAnimalesList(); };
    const filterDeriv = document.getElementById('filter-deriv-animal');
    if (filterDeriv) filterDeriv.onchange = () => { currentPage = 1; fetchAnimalesList(); };
    const filterRetiroAnimal = document.getElementById('filter-retiro-animal');
    if (filterRetiroAnimal) filterRetiroAnimal.onchange = () => { currentPage = 1; fetchAnimalesList(); };
    const filterColAnimal = document.getElementById('filter-column-animal');
    if (filterColAnimal) filterColAnimal.onchange = () => { currentPage = 1; fetchAnimalesList(); };
    document.getElementById('search-input-animal').onkeyup = (e) => {
        if (e.key === 'Enter') { currentPage = 1; fetchAnimalesList(); }
    };

    animalesListBootLocked = false;
}

async function setupOriginInstitutionFilterAnimal() {
    const columnSelect = document.getElementById('filter-column-animal');
    if (!columnSelect) return;
    const instId = localStorage.getItem('instId');
    let values = [];
    try {
        const res = await API.request(`/animals/filtros-meta?inst=${encodeURIComponent(instId)}`);
        if (res?.status === 'success' && res.data?.origenes && Array.isArray(res.data.origenes)) {
            values = res.data.origenes;
        }
    } catch (_) { /* dropdown sin origen */ }

    Array.from(columnSelect.options)
        .filter((opt) => String(opt.value || '').startsWith('origin::'))
        .forEach((opt) => opt.remove());

    values.forEach((v) => {
        const o = document.createElement('option');
        o.value = `origin::${v}`;
        o.textContent = v;
        columnSelect.appendChild(o);
    });
}

async function openAnimalFromUrlIfNeeded() {
    if (openedAnimalFromUrl) return;
    const params = new URLSearchParams(window.location.search);
    const id = params.get('id');
    const action = (params.get('action') || '').toLowerCase();
    if (!id || (action && action !== 'view' && action !== 'edit')) return;

    let animal = allAnimals.find((a) => String(a.idformA) === String(id));
    if (!animal) animal = await fetchAnimalRowById(id);
    if (!animal) return;
    openedAnimalFromUrl = true;
    setTimeout(() => window.openAnimalModal(animal), 200);
}

/**
 * RECARGA DE DATOS Y SINCRONIZACIÓN TOTAL (TIEMPO REAL)
 */
async function syncAllData() {
    await setupOriginInstitutionFilterAnimal();
    animalesPageCacheApi.bustPages();
    await fetchAnimalesList();
    refreshMenuNotifications();
}

window.adminDeleteFormularioAnimal = async (idformA) => {
    await runAdminFormularioDelete({
        idformA,
        categoria: 'animal',
        onSuccess: async () => {
            const el = document.getElementById('modal-animal');
            const m = el && bootstrap.Modal.getInstance(el);
            if (m) m.hide();
            await syncAllData();
        }
    });
};

/**
 * GESTIÓN DE TABLA Y ORDENAMIENTO
 */
function setupSortHeaders() {
    document.querySelectorAll('th[data-sortable="true"]').forEach(th => {
        th.style.cursor = 'pointer';
        let label = th.innerText.trim();
        if (!label) {
            label = getI18nValue(th.getAttribute('data-i18n')) || th.getAttribute('data-key') || '';
        }
        th.setAttribute('data-label', label);
        th.onclick = () => {
            const key = th.getAttribute('data-key');
            if (sortConfig.key === key) {
                sortConfig.direction = sortConfig.direction === 'asc' ? 'desc' : (sortConfig.direction === 'desc' ? 'none' : 'asc');
            } else { sortConfig.key = key; sortConfig.direction = 'asc'; }
            currentPage = 1;
            fetchAnimalesList();
        };
    });
}

/** Aviso: derivación con formulario copia (modelo antiguo); debe cancelarse y re-derivarse con el flujo actual. */
function legacyDerivacionAnimalFlags(a) {
    const isCopy = Number(a.EsDerivacionCopiaLegacy ?? a.esderivacioncopialegacy ?? 0) === 1;
    const tieneCopia = Number(a.TieneCopiaLegacyActiva ?? a.tienecopialegacyactiva ?? 0) === 1;
    const idOrig = a.IdformALegacyOrigen ?? a.idformalegacyorigen ?? '';
    const idCopia = a.IdformALegacyCopiaActiva ?? a.idformalegacycopiaactiva ?? '';
    return { isCopy, tieneCopia, idOrig, idCopia };
}

function renderLegacyDerivacionBannerAnimal(a, compact = false) {
    const { isCopy, tieneCopia, idOrig, idCopia } = legacyDerivacionAnimalFlags(a);
    if (!isCopy && !tieneCopia) return '';
    const t = window.txt?.admin_animales || {};
    const titulo = t.derivacion_legacy_titulo || 'Derivación antigua (copia de formulario)';
    let cuerpo = '';
    if (isCopy) {
        cuerpo = t.derivacion_legacy_banner_copia
            || 'Este pedido fue generado como formulario nuevo (flujo antiguo). Debe devolver o cancelar el trámite en la red, volver al formulario original y derivar de nuevo con el proceso actual (sin crear un formulario duplicado).';
        if (idOrig) {
            cuerpo += ' ' + (t.derivacion_legacy_form_original || 'Formulario original') + `: #${idOrig}.`;
        }
    } else {
        cuerpo = t.derivacion_legacy_banner_origen
            || 'Existe una copia de este pedido en la red (flujo antiguo). Coordine cerrar esa derivación y vuelva a derivar desde este formulario con el proceso actual.';
        if (idCopia) {
            cuerpo += ' ' + (t.derivacion_legacy_id_copia || 'ID del formulario copia') + `: #${idCopia}.`;
        }
    }
    const cls = compact ? 'alert-warning py-1 px-2 mb-1' : 'alert-warning py-2 px-3 mb-2';
    return `<div class="alert ${cls} small border border-warning mb-0"><i class="bi bi-exclamation-triangle-fill me-2"></i><strong>${titulo}</strong><div class="mt-1 mb-0">${cuerpo}</div></div>`;
}

function updateHeaderIcons() {
    document.querySelectorAll('th[data-sortable="true"]').forEach(th => {
        const key = th.getAttribute('data-key');
        const icon = sortConfig.key === key ? (sortConfig.direction === 'asc' ? ' ▲' : (sortConfig.direction === 'desc' ? ' ▼' : ' -')) : ' -';
        let iconSpan = th.querySelector('.sort-icon');
        if (!iconSpan) {
            iconSpan = document.createElement('span');
            iconSpan.className = 'sort-icon ms-1';
            th.appendChild(iconSpan);
        }
        iconSpan.textContent = icon;
    });
}

function renderTableBody(pageDataOverride = null) {
    const tbody = document.getElementById('table-body-animals');
    if (!tbody) return;

    tbody.innerHTML = '';
    
    let pageData = [];
    if (pageDataOverride) {
        pageData = pageDataOverride;
    } else if (animalesPageCacheApi.pageCache.has(currentPage)) {
        pageData = animalesPageCacheApi.pageCache.get(currentPage);
    } else {
        pageData = allAnimals;
    }

    if (!pageData.length) {
        setTbodyMessageRow(tbody, {
            colspan: 13,
            variant: 'mutedEmpty',
            message:
                window.txt?.admin_animales?.sin_resultados ||
                'No hay registros para los filtros seleccionados.',
        });
        updateHeaderIcons();
        renderPagination(totalAnimalesList, 'pagination-animal', () => fetchAnimalesList());
        return;
    }

    pageData.forEach((a) => {
        const tr = document.createElement('tr');
        tr.className = "clickable-row";
        tr.onclick = () => window.openAnimalModal(a);

        const tipoBadgeStyle = getTipoFormBadgeStyle(a.colorTipo);
        const tipoBadgeHtml = `<span class="${tipoBadgeStyle.className}" style="${tipoBadgeStyle.style} font-size: 9px; padding: 3px 6px;">${(a.TipoNombre || 'Animal').replace(/</g, '&lt;')}</span>`;
        const cepaNueva = (a.CepaNombre || '').toString().trim();
        const cepaLegacy = (a.raza || '').toString().trim();
        const isValidCepaText = (v) => !!v && v !== '0' && v !== '-' && v.toLowerCase() !== 'null';
        const cepaDisplay = isValidCepaText(cepaNueva)
            ? cepaNueva
            : (isValidCepaText(cepaLegacy) ? `${cepaLegacy} (Cepa/Stock/Raza anterior)` : '-');

        tr.innerHTML = `
            <td class="py-2 px-2 text-muted small">${a.idformA}</td>
            <td class="py-2 px-2">${tipoBadgeHtml}</td>
            <td class="py-2 px-2 small">${a.Investigador}</td>
            <td class="py-2 px-2 small fw-bold text-success">${a.NProtocolo || '---'}</td>
            <td class="py-2 px-2 small">${a.CatEspecie}</td>
            <td class="py-2 px-2 small text-muted">${cepaDisplay}</td>
            <td class="py-2 px-2 small text-muted">${a.Edad || '---'}</td>
            <td class="py-2 px-2 small text-muted">${a.Peso || '---'}</td>
            <td class="py-2 px-2 text-center fw-bold">${a.CantAnimal}</td>
            <td class="py-2 px-2 text-center">
                ${(() => {
                    const extFlag = Number(a.DeptoExternoFlag || 1);
                    const isExt = extFlag === 2;
                    const labelInt = window.txt?.config_departamentos?.badge_interno || 'INTERNO';
                    const labelExt = window.txt?.config_departamentos?.badge_externo || 'EXTERNO';
                    if (isExt) {
                        return `<span class="badge bg-danger text-white" style="font-size:8px;">${labelExt}</span>`;
                    }
                    return `<span class="badge bg-success text-white" style="font-size:8px;">${labelInt}</span>`;
                })()}
            </td>
            <td class="py-2 px-2 small text-muted">${a.Inicio || '---'}</td>
            <td class="py-2 px-2 small text-muted">${a.Retiro || '---'}</td>
            <td class="py-2 px-2 text-center">${getStatusWithWorkflow(a)}</td>
        `;
        tbody.appendChild(tr);
        const { isCopy, tieneCopia } = legacyDerivacionAnimalFlags(a);
        if (isCopy || tieneCopia) {
            const trW = document.createElement('tr');
            trW.className = 'table-warning';
            trW.innerHTML = `<td colspan="13" class="py-1 px-2 small border-top-0">${renderLegacyDerivacionBannerAnimal(a, true)}</td>`;
            tbody.appendChild(trW);
        }
    });

    updateHeaderIcons();
    renderPagination(totalAnimalesList, 'pagination-animal', () => fetchAnimalesList());
}

/**
 * 2. MODAL DE DETALLE (CORREGIDO)
 */
window.openAnimalModal = async (a) => {
    window._animalModalCatalogInstId = '';
    window._animalModalSavedTaxonomy = null;
    window._animalModalSpeciesLoadGen = (window._animalModalSpeciesLoadGen || 0) + 1;
    window._animalModalCepasLoadGen = (window._animalModalCepasLoadGen || 0) + 1;
    window._animalModalFrozenSubesp = (a.idsubespA != null && a.idsubespA !== '') ? String(a.idsubespA) : null;
    window._animalModalFrozenPrecioUnit = (a.PrecioUnit != null && a.PrecioUnit !== '') ? String(a.PrecioUnit) : null;
    window._animalModalFrozenFechaPrecio = (a.FechaPrecioReferencia != null && String(a.FechaPrecioReferencia).trim() !== '')
        ? String(a.FechaPrecioReferencia).trim().slice(0, 10) : '';

    const instId = localStorage.getItem('instId') || sessionStorage.getItem('instId') || '';
    const container = document.getElementById('modal-content-animal');
    const btnPdfFoot = document.getElementById('btn-modal-animal-pdf');
    if (btnPdfFoot) btnPdfFoot.disabled = true;
    container.innerHTML = `<div class="text-center py-5"><div class="spinner-border text-success"></div></div>`;

    const currentInst = Number(instId || sessionStorage.getItem('instId') || 0);
    const isOriginInst = Number(a.IdInstitucionOrigen || 0) === currentInst && currentInst > 0;
    const isDerivedDest = Number(a.DerivadoActivo || 0) === 1 && !isOriginInst;

    const [resMaster, resSex, resNotify, resDeptos, resConfig] = await Promise.all([
        formDataCache ? Promise.resolve({status:'success', data:formDataCache}) : API.request(`/animals/form-data?inst=${instId}`),
        API.request(`/animals/get-sex-data?id=${a.idformA}`),
        API.request(`/animals/last-notification?id=${a.idformA}`),
        getDepartmentsCached(instId),
        isDerivedDest ? API.request(`/forms/derivation/config?idformA=${a.idformA}&categoria=Animal`) : Promise.resolve(null)
    ]);
    formDataCache = resMaster.data;
    if (resDeptos && resDeptos.status === 'success' && resDeptos.data) formDataCache.deptos = resDeptos.data;
    const sex = resSex.data || { machoA: 0, hembraA: 0, indistintoA: 0, totalA: 0 };
    const lastNotify = resNotify.data;
    const derivConfig = (resConfig && resConfig.status === 'success' && resConfig.data) ? resConfig.data : null;

    if (isDerivedDest) {
        try { await API.request('/forms/derivation/mark-viewed', 'POST', { idformA: a.idformA }); } catch (_) {}
    }

    // --- CORRECCIÓN IDENTIDAD ---
    const userFull = localStorage.getItem('userFull') || localStorage.getItem('userName') || 'Usuario';
    const userId = localStorage.getItem('userId') || '—';
    const identity = `${String(userFull).trim() || 'Usuario'} (ID: ${userId})`;

    // ENSAMBLADO MODULAR
    let html = renderModalHeader(a, derivConfig);
    if (derivConfig?.enviadoPor && (derivConfig.enviadoPor.nombre || derivConfig.enviadoPor.institucion)) {
        html += renderEnviadoPor(derivConfig.enviadoPor);
    }
    html += renderDerivacionInstSummary(a, derivConfig);
    html += renderDerivacionTarifariosToolbar(a);
    html += renderResearcherContact(a);
    html += `<input type="hidden" id="current-idformA" value="${a.idformA}">`;
    const configIncompleta = derivConfig && !derivConfig.completa;
    html += (configIncompleta ? renderConfigFaltaBanner(derivConfig.faltantes) : '');
    html += renderAdminSection(a, identity, configIncompleta);
    html += renderNotificationSection(lastNotify, a.idformA);
    html += renderOrderModificationSection(a, sex, formDataCache);

    container.innerHTML = html;
    if (typeof translatePage === 'function') translatePage();
    if (btnPdfFoot) btnPdfFoot.disabled = false;

    const selAn = document.getElementById('modal-anestesicos-select');
    if (selAn && !selAn.disabled) {
        selAn.addEventListener('change', () => window.saveAnestesicosAnimalAdmin());
    }

    // Actualizar org/ámbito al cambiar departamento
    const selDepto = document.getElementById('modal-depto-animal');
    if (selDepto) selDepto.onchange = function() { window.updateDeptoOrgAmbito(this, 'modal-org-animal', 'modal-ambito-animal'); };

    // Habilitar el cambio de estado cuando el usuario completa lo que falta en UI
    // (la validación final la hace el backend al intentar actualizar el estado).
    const statusSel = document.getElementById('modal-status');
    const updateDerivedEstadoEnablement = () => {
        if (!statusSel) return;
        const deptoOk = (document.getElementById('modal-depto-animal')?.value || '').trim() !== '';
        const espOk = (document.getElementById('select-especie-modal')?.value || '').trim() !== '';
        const catOk = (document.getElementById('select-categoria-modal')?.value || '').trim() !== '';
        const selCepa = document.getElementById('select-cepa-modal');
        const cepaRequired = animalModalHasCepaChoices();
        const cepaOk = !cepaRequired || (selCepa && String(selCepa.value || '0') !== '0');

        statusSel.disabled = !(deptoOk && espOk && catOk && cepaOk);
        if (statusSel.disabled) {
            statusSel.setAttribute(
                'title',
                window.txt?.misformularios?.derivacion_actualizar_primero || 'Actualice el formulario antes de cambiar el estado'
            );
        } else {
            statusSel.removeAttribute('title');
        }
    };
    if (statusSel && isDerivedDest && configIncompleta) {
        const bind = (id) => {
            const el = document.getElementById(id);
            if (!el) return;
            el.addEventListener('change', updateDerivedEstadoEnablement);
        };
        bind('modal-depto-animal');
        bind('select-especie-modal');
        bind('select-categoria-modal');
        bind('select-cepa-modal');
    }

    window._animalModalOnCepasLoaded = () => {
        if (statusSel && isDerivedDest && configIncompleta) updateDerivedEstadoEnablement();
    };

    // Inicialización de eventos
    document.getElementById('form-animal-full').onsubmit = (e) => window.saveFullAnimalForm(e);
    const isDerivedActive = Number(a.DerivadoActivo || 0) === 1 && Number(a.IdFormularioDerivacionActiva || 0) > 0;
    const useAllLocalSpecies = isDerivedActive && !isOriginInst;
    // Catálogo taxonómico (especie/categoría/cepa) en destino derivado debe usar la institución dueña del formulario
    // (IdInstitucionActual), no solo localStorage — si difieren, /animals/cepas con inst equivocado devuelve [].
    if (useAllLocalSpecies) {
        const ci = Number(a.IdInstitucionActual || 0) > 0 ? Number(a.IdInstitucionActual) : Number(instId || 0);
        if (ci > 0) window._animalModalCatalogInstId = String(ci);
    }
    if (!isDerivedActive && Number(a.idespA) > 0 && Number(a.idsubespA) > 0) {
        window._animalModalSavedTaxonomy = {
            protocolId: String(a.idprotA || ''),
            idespA: Number(a.idespA),
            idsubespA: Number(a.idsubespA),
            idcepaA: Number(a.idcepaA || 0),
            EspeNombreA: a.EspeNombreA,
            SubEspeNombreA: a.SubEspeNombreA,
            CepaNombre: a.CepaNombre,
            Psubanimal: Number(a.PrecioUnit || 0)
        };
    }
    await window.loadSpeciesForProtocol(a.idprotA, a.idsubespA, {
        allLocal: useAllLocalSpecies,
        currentIdCepa: a.idcepaA
    });
    window.calculateAnimalTotals?.();
    window.updateResumenNuevoFormulario?.();
    if (statusSel && isDerivedDest && configIncompleta) updateDerivedEstadoEnablement();
    new bootstrap.Modal(document.getElementById('modal-animal')).show();
};

/* --- FUNCIONES DE RENDERIZADO (MODULOS) --- */

function renderEnviadoPor(ep) {
    const t = window.txt?.misformularios || {};
    const lbl = t.derivacion_enviado_por || 'Enviado por';
    const parts = [ep.nombre, ep.institucion].filter(Boolean);
    if (parts.length === 0) return '';
    let html = `<div class="alert alert-secondary py-2 px-3 small mb-2"><strong>${lbl}:</strong> ${parts.join(', ')}`;
    if (ep.correo || ep.telefono) html += ` | ${ep.correo || ''} ${ep.telefono ? (ep.correo ? '· ' : '') + ep.telefono : ''}`;
    html += '</div>';
    return html;
}

function isAnimalDerivacionActiva(a) {
    return Number(a?.DerivadoActivo || 0) === 1 && Number(a?.IdFormularioDerivacionActiva || 0) > 0;
}

function escapeHtmlAttr(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

function getAnimalDerivacionMeta(a, derivConfig) {
    if (!isAnimalDerivacionActiva(a)) return null;
    const tx = window.txt?.misformularios || {};
    const originName = (a.InstitucionOrigenNombre || '').trim() || '—';
    const currentName = (a.InstitucionActualNombre || '').trim() || '—';
    const routeText = [originName, currentName].filter((n) => n && n !== '—').join(' → ') || '—';
    const deptoProt = getDerivacionProtocoloDepto(a);
    const wfRaw = (a.EstadoWorkflow || '').trim();
    let wfLabel = wfRaw || '—';
    const wfUp = wfRaw.toUpperCase();
    if (wfUp.includes('PENDIENT')) wfLabel = tx.estado_derivacion_pendiente || wfRaw;
    else if (wfUp.includes('ACEPT')) wfLabel = tx.estado_derivacion_aceptada || wfRaw;
    else if (wfUp.includes('DEVUEL')) wfLabel = tx.estado_derivacion_devuelta || wfRaw;
    else if (wfUp.includes('RECHAZ')) wfLabel = tx.estado_derivacion_rechazada || wfRaw;
    else if (wfUp.includes('CANCEL')) wfLabel = tx.estado_derivacion_cancelada || wfRaw;
    let enviadoPor = '';
    if (derivConfig?.enviadoPor) {
        enviadoPor = [derivConfig.enviadoPor.nombre, derivConfig.enviadoPor.institucion].filter(Boolean).join(', ');
    }
    return { originName, currentName, routeText, deptoProt, wfLabel, enviadoPor };
}

function renderDerivacionInstSummary(a, derivConfig) {
    const meta = getAnimalDerivacionMeta(a, derivConfig);
    if (!meta) return '';
    const ta = window.txt?.admin_animales || {};
    const tx = window.txt?.misformularios || {};
    const lblTitulo = ta.derivacion_resumen_inst || 'Derivación en red';
    const lblOrigen = ta.derivacion_inst_origen || 'Derivado de la institución';
    const lblActual = ta.derivacion_inst_actual || 'En gestión en';
    const lblRuta = ta.derivacion_inst_ruta || 'Ruta institucional';
    const lblWf = ta.derivacion_estado_workflow || 'Estado de derivación';
    const lblDepto = tx.derivacion_depto_protocolo || 'Depto. protocolo';
    const lblEnviado = tx.derivacion_enviado_por || 'Enviado por';
    let rows = `
        <div class="col-md-6"><strong data-i18n="admin_animales.derivacion_inst_origen">${lblOrigen}:</strong> ${meta.originName}</div>
        <div class="col-md-6"><strong data-i18n="admin_animales.derivacion_inst_actual">${lblActual}:</strong> ${meta.currentName}</div>
        <div class="col-12"><strong data-i18n="admin_animales.derivacion_inst_ruta">${lblRuta}:</strong> ${meta.routeText}</div>`;
    if (meta.deptoProt) {
        rows += `<div class="col-md-6"><strong data-i18n="misformularios.derivacion_depto_protocolo">${lblDepto}:</strong> ${meta.deptoProt}</div>`;
    }
    if (meta.wfLabel && meta.wfLabel !== '—') {
        rows += `<div class="col-md-6"><strong data-i18n="admin_animales.derivacion_estado_workflow">${lblWf}:</strong> ${meta.wfLabel}</div>`;
    }
    if (meta.enviadoPor) {
        rows += `<div class="col-12"><strong data-i18n="misformularios.derivacion_enviado_por">${lblEnviado}:</strong> ${meta.enviadoPor}</div>`;
    }
    return `
    <div id="modal-derivacion-inst-resumen" class="alert alert-primary border-primary mb-3 py-3">
        <h6 class="fw-bold mb-2"><i class="bi bi-arrow-left-right me-2"></i><span data-i18n="admin_animales.derivacion_resumen_inst">${lblTitulo}</span></h6>
        <div class="row g-2 small">${rows}</div>
    </div>
    <input type="hidden" id="animal-pdf-deriv-origen" value="${escapeHtmlAttr(meta.originName)}">
    <input type="hidden" id="animal-pdf-deriv-actual" value="${escapeHtmlAttr(meta.currentName)}">
    <input type="hidden" id="animal-pdf-deriv-ruta" value="${escapeHtmlAttr(meta.routeText)}">
    <input type="hidden" id="animal-pdf-deriv-depto" value="${escapeHtmlAttr(meta.deptoProt || '')}">
    <input type="hidden" id="animal-pdf-deriv-workflow" value="${escapeHtmlAttr(meta.wfLabel)}">
    <input type="hidden" id="animal-pdf-deriv-enviado" value="${escapeHtmlAttr(meta.enviadoPor)}">`;
}

function renderDerivacionInstFormLine(a) {
    if (!isAnimalDerivacionActiva(a)) return '';
    const ta = window.txt?.admin_animales || {};
    const originName = (a.InstitucionOrigenNombre || '').trim() || '—';
    const lbl = ta.derivacion_form_de || 'Derivado de la institución';
    return `
    <div class="alert alert-light border-primary mb-3 py-2 px-3 small" id="form-derivacion-inst-line">
        <i class="bi bi-building me-1"></i>
        <strong data-i18n="admin_animales.derivacion_form_de">${lbl}:</strong> ${originName}
    </div>`;
}

function readAnimalDerivacionForPdf() {
    const origenEl = document.getElementById('animal-pdf-deriv-origen');
    const origen = origenEl?.value?.trim();
    if (!origen || origen === '—') return null;
    return {
        origen,
        actual: document.getElementById('animal-pdf-deriv-actual')?.value?.trim() || '',
        ruta: document.getElementById('animal-pdf-deriv-ruta')?.value?.trim() || '',
        depto: document.getElementById('animal-pdf-deriv-depto')?.value?.trim() || '',
        workflow: document.getElementById('animal-pdf-deriv-workflow')?.value?.trim() || '',
        enviadoPor: document.getElementById('animal-pdf-deriv-enviado')?.value?.trim() || '',
    };
}

function renderConfigFaltaBanner(faltantes) {
    const t = window.txt?.misformularios || {};
    const msg = t.derivacion_actualizar_formulario || 'Actualizar formulario para la aplicación';
    const desc = t.derivacion_faltan_datos || 'Complete los datos antes de cambiar el estado.';
    const faltantesTxt = Array.isArray(faltantes) ? faltantes.join(', ') : '';
    return `<div class="alert alert-warning py-2 px-3 mb-2 small">
        <strong><i class="bi bi-exclamation-triangle me-1"></i>${msg}</strong>
        <div class="mt-1">${desc} ${faltantesTxt ? `(${faltantesTxt})` : ''}</div>
    </div>`;
}

function renderModalHeader(a, derivConfig) {
    const tx = window.txt?.misformularios || {};
    const currentInst = Number(localStorage.getItem('instId') || sessionStorage.getItem('instId') || 0);
    const isDerivedActive = Number(a.DerivadoActivo || 0) === 1 && Number(a.IdFormularioDerivacionActiva || 0) > 0;
    const isOriginInst = Number(a.IdInstitucionOrigen || 0) === currentInst && currentInst > 0;
    const wf = (a.EstadoWorkflow || '').toString().toUpperCase();
    const isPendingAtDestination = isDerivedActive && !isOriginInst && wf.includes('PENDIENTE');
    const originName = (a.InstitucionOrigenNombre || '').trim();
    const currentName = (a.InstitucionActualNombre || '').trim();
    const routeText = [originName, currentName].filter(Boolean).join(' → ');
    const lblDerivado = tx.workflow_derivado || 'Derivado';
    const lblAceptar = tx.estado_derivacion_aceptada || 'Aceptar';
    const lblDevolver = tx.estado_derivacion_devuelta || 'Devolver';
    const lblRechazar = tx.estado_derivacion_rechazada || 'Rechazar';
    const lblRetirar = tx.retirar_derivacion_btn || 'Retirar derivación';
    const lblHistorial = tx.historial_derivacion_titulo || 'Historial';
    const lblDerivar = tx.derivar_btn || 'Derivar';
    const lblWaitAccept = tx.derivacion_espera_aceptacion || 'Debe aceptar la derivación para comenzar a trabajar.';
    const lblProtocolLocked = tx.derivacion_protocolo_bloqueado || 'Protocolo fijo: no se puede cambiar en formulario derivado.';
    const derivBox = isDerivedActive
        ? `
        <div class="mt-2 d-flex flex-wrap gap-2 align-items-center">
            ${renderDerivacionRouteBadge(a)}
            ${renderDerivacionProtocoloDeptoBadge(a)}
            ${isOriginInst
                ? `<button type="button" class="btn btn-sm btn-outline-danger" onclick="window.resolveDerivacionAnimal('cancel', ${a.IdFormularioDerivacionActiva}, ${a.idformA})">${lblRetirar}</button>`
                : isPendingAtDestination
                    ? `
            <button type="button" class="btn btn-sm btn-outline-success" onclick="window.resolveDerivacionAnimal('accept', ${a.IdFormularioDerivacionActiva}, ${a.idformA})">${lblAceptar}</button>
            <button type="button" class="btn btn-sm btn-outline-warning" onclick="window.resolveDerivacionAnimal('return', ${a.IdFormularioDerivacionActiva}, ${a.idformA})">${lblDevolver}</button>
            <button type="button" class="btn btn-sm btn-outline-danger" onclick="window.resolveDerivacionAnimal('reject', ${a.IdFormularioDerivacionActiva}, ${a.idformA})">${lblRechazar}</button>`
                    : ''
            }
            <button type="button" class="btn btn-sm btn-outline-dark" onclick="window.showDerivHistoryAnimal(${a.idformA})">${lblHistorial}</button>
        </div>`
        : `
        <div class="mt-2 d-flex flex-wrap gap-2 align-items-center">
            <button type="button" class="btn btn-sm btn-outline-primary" onclick="window.deriveFromAdminAnimal(${a.idformA})">${lblDerivar}</button>
            <button type="button" class="btn btn-sm btn-outline-dark" onclick="window.showDerivHistoryAnimal(${a.idformA})">${lblHistorial}</button>
        </div>`;
    const derivInfoPanel = isDerivedActive
        ? `<div class="alert alert-info mt-2 py-2 px-3 small mb-0">
            <div><strong>${lblProtocolLocked}</strong></div>
            ${isPendingAtDestination ? `<div>${lblWaitAccept}</div>` : ''}
        </div>`
        : '';

    const legacyBanner = renderLegacyDerivacionBannerAnimal(a, false);
    const tDel = window.txt?.admin_formularios || {};
    const btnEliminar = puedeEliminarFormularioAdminSede()
        ? `<button type="button" class="btn btn-sm btn-outline-danger align-self-start me-1" title="${String(tDel.delete_btn_title || '').split('"').join('&quot;')}" onclick="window.adminDeleteFormularioAnimal(${a.idformA})"><i class="bi bi-trash"></i> ${tDel.delete_btn || 'Eliminar'}</button>`
        : '';
    return `
    <div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2">
        <div class="flex-grow-1 pe-2">
            <h5 class="fw-bold mb-0">Detalle Animal</h5>
            <span class="small text-muted">ID: <strong>${a.idformA}</strong> | Investigador: ${a.Investigador}</span>
            ${legacyBanner}
            ${derivBox}
            ${derivInfoPanel}
        </div>
        <div class="d-flex align-items-center flex-shrink-0">
            ${btnEliminar}
            <button class="btn-close" data-bs-dismiss="modal"></button>
        </div>
    </div>`;
}

function renderResearcherContact(a) {
    const ta = window.txt?.admin_animales || {};
    const lblBtn = ta.btn_msg_investigador || '';
    return `
    <div class="row g-2 mb-3 small border-bottom pb-3 text-center" data-id-investigador="${a.IdInvestigador}" data-idform-a="${a.idformA}">
        <div class="col-md-3"><strong>ID Inv:</strong> ${a.IdInvestigador}</div>
        <div class="col-md-3 text-truncate"><strong>Email:</strong> ${a.EmailInvestigador}</div>
        <div class="col-md-3"><strong>Cel:</strong> ${a.CelularInvestigador}</div>
        <div class="col-md-3 text-truncate"><strong>Depto:</strong> ${a.DeptoProtocolo}</div>
        <div class="col-12 mt-2">
            <button type="button" class="btn btn-sm btn-outline-primary fw-bold shadow-sm" onclick="window.composeMsgToInvestigador(${a.IdInvestigador}, ${a.idformA})">
                <i class="bi bi-chat-dots me-1"></i>${lblBtn}
            </button>
        </div>
    </div>`;
}

function renderAnestesicosAdminBlock(a) {
    if (!Object.prototype.hasOwnProperty.call(a, 'TieneAnestesicos')) return '';
    const t = window.txt?.admin_animales?.modal || {};
    const permite = Number(a.PermiteAnestesicos || 0) === 1;
    const tiene = Number(a.TieneAnestesicos || 0) === 1;
    const optNo = t.anestesicos_opcion_no || 'No';
    const optSi = t.anestesicos_opcion_si || 'Sí';
    const opts = [
        `<option value="0" ${!tiene ? 'selected' : ''}>${optNo}</option>`,
        `<option value="1" ${tiene ? 'selected' : ''}>${optSi}</option>`
    ].join('');
    const disabled = permite ? '' : ' disabled';
    const hint = permite
        ? `<small class="text-muted d-block mt-1">${t.anestesicos_help || ''}</small>`
        : `<div class="alert alert-warning py-1 px-2 small mb-0 mt-1">${t.anestesicos_sin_permiso_protocolo || ''}</div>`;
    return `
            <div class="col-12">
                <label class="form-label small fw-bold text-muted uppercase">${t.anestesicos_label || 'Anestésicos (pedido)'}</label>
                <select id="modal-anestesicos-select" class="form-select form-select-sm"${disabled} data-idform="${a.idformA}">
                    ${opts}
                </select>
                ${hint}
            </div>`;
}

window.saveAnestesicosAnimalAdmin = async function () {
    const sel = document.getElementById('modal-anestesicos-select');
    const id = sel?.getAttribute('data-idform') || document.getElementById('current-idformA')?.value;
    if (!sel || !id) return;
    try {
        const res = await API.request('/animals/update-anestesicos', 'POST', {
            idformA: parseInt(id, 10),
            tieneAnestesicos: parseInt(sel.value, 10) ? 1 : 0
        });
        if (res.status !== 'success') {
            if (window.Swal) await Swal.fire(window.txt?.generales?.error || 'Error', res.message || '', 'error');
            return;
        }
        const ok = window.txt?.admin_animales?.modal?.anestesicos_guardado_ok || 'Actualizado';
        if (window.Swal) {
            Swal.fire({ icon: 'success', title: ok, toast: true, position: 'top-end', timer: 1500, showConfirmButton: false });
        }
    } catch (e) {
        console.error(e);
        if (window.Swal) await Swal.fire(window.txt?.generales?.error || 'Error', String(e?.message || e), 'error');
    }
};

// --- CORRECCIÓN VISUALIZACIÓN "REVISADO POR" ---
function renderAdminSection(a, identity, disableEstado = false) {
    // Mostrar nombre + ID como en Reactivos; si no hay visor → "Falta revisar"
    const visorTexto = (a.QuienVio && String(a.QuienVio).trim() && a.QuienVio.toLowerCase() !== 'null') ? a.QuienVio : 'Falta revisar';
    const t = window.txt?.admin_animales?.modal || {};
    const lblRevisado = t.reviewed_by || "Revisado por";
    const disAttr = disableEstado ? ' disabled title="' + (window.txt?.misformularios?.derivacion_actualizar_primero || 'Actualice el formulario antes de cambiar el estado') + '"' : '';

    return `
    <div class="bg-light p-3 rounded border shadow-sm mb-3">
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label small fw-bold text-muted uppercase">Estado Pedido</label>
                <div class="d-flex align-items-center gap-2">
                    <select id="modal-status" class="form-select form-select-sm fw-bold" onchange="window.updateAnimalStatusQuick()"${disAttr}>
                        <option value="Sin estado" ${a.estado === 'Sin estado' ? 'selected' : ''}>Sin estado</option>
                        <option value="Proceso" ${a.estado === 'Proceso' ? 'selected' : ''}>Proceso</option>
                        <option value="Listo para entrega" ${a.estado === 'Listo para entrega' ? 'selected' : ''}>Listo para entrega</option>
                        <option value="Entregado" ${a.estado === 'Entregado' ? 'selected' : ''}>Entregado</option>
                        <option value="Suspendido" ${a.estado === 'Suspendido' ? 'selected' : ''}>Suspendido</option>
                        <option value="Reservado" ${a.estado === 'Reservado' ? 'selected' : ''}>Reservado</option>
                    </select>
                    <div id="modal-status-badge-container">${getStatusBadge(a.estado, (Number(a.DerivadoActivo || 0) === 1 && (a.InstitucionActualNombre || '').trim()) ? a.InstitucionActualNombre.trim() : undefined)}</div>
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label small fw-bold text-muted uppercase">${lblRevisado}</label>
                <input type="text" id="modal-quienvisto" class="form-control form-control-sm bg-light fw-bold text-primary" value="${visorTexto}" readonly>
            </div>
            <div class="col-12">
                <label class="form-label small fw-bold text-muted uppercase">Aclaración Admin (Auto-guardado)</label>
                <textarea id="modal-aclaracionadm" class="form-control form-control-sm" rows="2" onblur="window.updateAnimalStatusQuick()">${a.AclaracionAdm || ''}</textarea>
            </div>
            ${renderAnestesicosAdminBlock(a)}
        </div>
    </div>`;
}

function renderNotificationSection(lastNotify, idformA) {
    return `
    <div class="alert alert-success border-success mb-3 p-3 d-flex justify-content-between align-items-center shadow-sm">
        <div style="max-width: 70%;">
            <p class="mb-1 fw-bold small uppercase"><i class="bi bi-envelope-check me-1"></i> Notificación por Correo:</p>
            <p id="notify-text" class="mb-0 small" style="font-size: 11px;">
                ${lastNotify ? `<strong>${lastNotify.fecha}:</strong> ${lastNotify.NotaNotificacion}` : 'No se han enviado correos.'}
            </p>
        </div>
        <button class="btn btn-sm btn-success fw-bold px-3 shadow-sm" onclick="window.openNotifyPopup(${idformA})">NOTIFICAR</button>
    </div>
    <hr class="my-4 border-2 border-success opacity-25">`;
}

function renderOrderModificationSection(a, sex, cache) {
    const tx = window.txt?.misformularios || {};
    const deptos = Array.isArray(cache.deptos) ? cache.deptos : [];
    const currentInst = Number(localStorage.getItem('instId') || sessionStorage.getItem('instId') || 0);
    const isDerivedActive = Number(a.DerivadoActivo || 0) === 1 && Number(a.IdFormularioDerivacionActiva || 0) > 0;
    const isOriginInst = Number(a.IdInstitucionOrigen || 0) === currentInst && currentInst > 0;
    const wf = (a.EstadoWorkflow || '').toString().toUpperCase();
    const lockProtocol = isDerivedActive;
    const lockImmutable = isDerivedActive && !isOriginInst;
    // El destino con derivación ACEPTADA puede editar las cantidades de animales
    // (se sobrescriben; el original queda en formulario_datos_originales).
    const lockCantidades = lockImmutable && wf.includes('PENDIENTE');
    // En derivación destino queremos que el usuario pueda ajustar el tipo/formulario,
    // aunque otros elementos del formulario puedan quedar bloqueados.
    const lockTipo = false;
    // En destino RED debemos mostrar y reutilizar lo ya configurado localmente (no limpiar depto/cepa/tipo)
    const emptyEditable = false;
    const labelInt = window.txt?.config_departamentos?.badge_interno || 'INTERNO';
    const labelExt = window.txt?.config_departamentos?.badge_externo || 'EXTERNO';
    const sinOrg = window.txt?.generales?.sin_organizacion || '– (sin organización)';
    const idDepto = emptyEditable ? '' : (a.idDepto != null ? a.idDepto : '');
    const orgActual = (a.Organizacion && String(a.Organizacion).trim()) ? a.Organizacion : sinOrg;
    const extFlag = Number(a.DeptoExternoFlag || 1);
    const isExt = extFlag === 2;
    const ambitoBadge = isExt ? `<span class="badge bg-danger text-white" style="font-size:9px;">${labelExt}</span>` : `<span class="badge bg-success text-white" style="font-size:9px;">${labelInt}</span>`;
    const optionsDepto = deptos.map(d => {
        const ext = (d.externodepto == 2) || (d.externodepto == null && d.externoorganismo == 2) ? 2 : 1;
        const org = (d.NombreOrganismoSimple && String(d.NombreOrganismoSimple).trim()) ? d.NombreOrganismoSimple : sinOrg;
        const sel = (d.iddeptoA == idDepto) ? ' selected' : '';
        return `<option value="${d.iddeptoA}" data-org="${(org || '').replace(/"/g, '&quot;')}" data-externo="${ext}"${sel}>${d.NombreDeptoA || ''}</option>`;
    }).join('');
    const protLabel = (a.NProtocolo || '') + (a.TituloProtocolo ? ` - ${a.TituloProtocolo}` : '') || '—';
    const protocolosPedido = withCurrentProtocolOption(cache.protocols, a.idprotA, a);
    const panelOrigen = lockImmutable ? `
    <div class="alert alert-info border-info mb-3 py-3">
        <h6 class="fw-bold text-dark mb-2"><i class="bi bi-file-earmark-text me-2"></i>1. ${tx.derivacion_datos_origen || 'Datos del formulario original (derivado)'}</h6>
        <p class="small text-muted mb-2">${tx.derivacion_datos_origen_desc || 'Estos son los datos que vinieron con la derivación.'}</p>
        <div class="row g-2 small">
            <div class="col-6"><strong>Tipo:</strong> ${a.TipoNombre || '—'}</div>
            <div class="col-6"><strong>Protocolo:</strong> ${protLabel}</div>
            <div class="col-6"><strong>Departamento:</strong> ${a.DeptoProtocolo || '—'}</div>
            <div class="col-6"><strong>${window.txt?.form_animales?.especie || 'Especie'}:</strong> ${a.EspeNombreA || '—'}</div>
            <div class="col-6"><strong>${window.txt?.form_animales?.label_categoria || 'Categoría'}:</strong> ${a.SubEspeNombreA || '—'}</div>
            <div class="col-6"><strong>Cepa:</strong> ${a.CepaNombre || '—'}</div>
            <div class="col-6"><strong>Cantidades:</strong> M:${sex.machoA} H:${sex.hembraA} I:${sex.indistintoA} Total:${sex.totalA}</div>
            <div class="col-6"><strong>Edad/Peso:</strong> ${a.Edad || '—'} / ${a.Peso || '—'}</div>
            <div class="col-6"><strong>Inicio/Retiro:</strong> ${a.Inicio || '—'} / ${a.Retiro || '—'}</div>
        </div>
    </div>` : '';

    const tituloModificar = lockImmutable ? (tx.derivacion_modificar_con_mi_inst || '2. Modificar con opciones de mi institución') : (tx.derivacion_modificar_con_mi_inst || 'Modificar formulario');
    const panelResumen = lockImmutable ? `
    <div class="alert alert-success border-success mb-3 py-3" id="resumen-nuevo-formulario-animal">
        <h6 class="fw-bold text-dark mb-2"><i class="bi bi-check2-square me-2"></i>3. ${tx.derivacion_resumen_nuevo || 'Resumen del nuevo formulario (lo que modifiqué)'}</h6>
        <p class="small text-muted mb-2">${tx.derivacion_resumen_desc || 'Vista previa de cómo quedará el pedido al guardar.'}</p>
        <div id="resumen-nuevo-formulario-content" class="row g-2 small text-dark">— ${tx.derivacion_resumen_placeholder || 'Seleccione especie y categoría arriba.'} —</div>
    </div>` : '';

    return `
    <h6 class="fw-bold text-success uppercase mb-3" style="font-size: 13px;">${lockImmutable ? '2. ' : ''}${tituloModificar}</h6>
    ${panelOrigen}
    <form id="form-animal-full" class="bg-white p-3 border rounded shadow-sm">
        <input type="hidden" name="idformA" value="${a.idformA}">
        ${renderDerivacionInstFormLine(a)}
        <div class="row g-3">
            
            <div class="col-md-12">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Tipo de Pedido</label>
                <select name="tipoA" id="select-type-modal" class="form-select form-select-sm" onchange="window.calculateAnimalTotals()" ${lockTipo ? 'disabled' : ''}>
                    ${cache.types.map(t => {
                        const tipoIdOk = isOriginInst
                            ? (a.TipoNombre === t.nombreTipo)
                            : ((a.tipoAId != null && String(a.tipoAId) !== '') ? (Number(a.tipoAId) === Number(t.IdTipoFormulario)) : (a.TipoNombre === t.nombreTipo));
                        return `<option value="${t.IdTipoFormulario}" data-exento="${t.exento}" data-desc="${t.descuento}" ${tipoIdOk ? 'selected' : ''}>${t.nombreTipo}</option>`;
                    }).join('')}
                </select>
                ${lockTipo ? `<input type="hidden" name="tipoA" value="${a.tipoAId || ''}">` : ''}
            </div>
            <div class="col-md-12">
                <label class="form-label small fw-bold uppercase text-muted mb-1">N° Protocolo</label>
                ${lockProtocol
                    ? `<div class="form-control form-control-sm bg-light">${protLabel}</div><input type="hidden" name="idprotA" value="${a.idprotA || ''}">`
                    : `<input type="text" class="form-control form-control-sm mb-1 bg-light border-0" placeholder="Filtrar protocolo..." onkeyup="window.filterProtocolList(this)">
                <select id="select-protocol-modal" name="idprotA" class="form-select form-select-sm" onchange="window.handleProtocolChange(this)">
                    ${!a.idprotA ? '<option value="">— Sin protocolo —</option>' : ''}
                    ${protocolosPedido.map(p => `<option value="${p.idprotA}" data-externo="${p.protocoloexpe}" ${String(a.idprotA) === String(p.idprotA) ? 'selected' : ''}>${formatAdminProtocolOptionLabel(p)}</option>`).join('')}
                </select>`}
            </div>
            <div class="col-md-12">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Departamento</label>
                <select name="depto" id="modal-depto-animal" class="form-select form-select-sm fw-bold" onchange="window.updateResumenNuevoFormulario?.()">
                    <option value="">— Sin departamento —</option>
                    ${optionsDepto}
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Organización</label>
                <div id="modal-org-animal" class="form-control-plaintext form-control-sm bg-light border rounded px-2 py-1 small">${orgActual}</div>
            </div>
            <div class="col-md-6">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Ámbito</label>
                <div id="modal-ambito-animal" class="pt-1">${ambitoBadge}</div>
            </div>

            <div class="col-12 mt-4">
                <h6 class="fw-bold text-success border-bottom border-success border-opacity-25 pb-2 mb-1" style="font-size: 11px;">1. CARACTERÍSTICAS DEL ANIMAL</h6>
            </div>
            
            <div class="col-md-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1">${window.txt?.form_animales?.especie || 'Especie'}</label>
                <select id="select-especie-modal" class="form-select form-select-sm" onchange="window.onEspecieModalChange(this); window.updateResumenNuevoFormulario?.();"></select>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1">${window.txt?.form_animales?.label_categoria || 'Categoría'}</label>
                <select id="select-categoria-modal" name="idsubespA" class="form-select form-select-sm" onchange="window.updateSpeciesPrice(this)"></select>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Cepa/Stock/Raza</label>
                <select id="select-cepa-modal" name="idcepaA" class="form-select form-select-sm fw-bold" onchange="window.updateResumenNuevoFormulario?.()"></select>
                <div id="cepa-modal-help" class="small text-muted mt-1" style="font-size: 10px;"></div>
            </div>
            ${a.raza ? `
            <div class="col-md-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Cepa/Stock/Raza / Línea (legacy)</label>
                <input type="text" name="razaA" class="form-control form-control-sm" value="${a.raza || ''}" ${lockImmutable ? 'readonly' : ''}>
            </div>` : `<input type="hidden" name="razaA" value="">`}
            <div class="col-md-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Edad</label>
                <input type="text" name="edadA" class="form-control form-control-sm" value="${a.Edad || ''}" ${lockImmutable ? 'readonly' : ''}>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Peso</label>
                <input type="text" name="pesoA" class="form-control form-control-sm" value="${a.Peso || ''}" ${lockImmutable ? 'readonly' : ''}>
            </div>

            <div class="col-12 mt-4">
                <h6 class="fw-bold text-success border-bottom border-success border-opacity-25 pb-2 mb-1" style="font-size: 11px;">2. CANTIDADES Y COSTOS</h6>
            </div>

            <div class="col-md-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Machos</label>
                <input type="number" name="machoA" class="form-control form-control-sm" value="${sex.machoA}" oninput="window.calculateAnimalTotals()" ${lockCantidades ? 'readonly' : ''}>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Hembras</label>
                <input type="number" name="hembraA" class="form-control form-control-sm" value="${sex.hembraA}" oninput="window.calculateAnimalTotals()" ${lockCantidades ? 'readonly' : ''}>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Indistintos</label>
                <input type="number" name="indistintoA" class="form-control form-control-sm" value="${sex.indistintoA}" oninput="window.calculateAnimalTotals()" ${lockCantidades ? 'readonly' : ''}>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Total</label>
                <input type="number" id="total-animals-modal" name="totalA" class="form-control form-control-sm bg-light fw-bold text-center" value="${sex.totalA}" readonly>
            </div>

            <div class="col-md-6 mt-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1" data-i18n="form_animales.precio_unitario_referencia">Precio unitario (referencia)</label>
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-light fw-bold">$</span>
                    <input type="text" id="price-unit-modal" class="form-control bg-light text-end" value="${emptyEditable ? 0 : (a.PrecioUnit || 0)}" readonly>
                </div>
                <div id="animal-precio-ref-fecha-wrap" class="small text-muted mt-1 ${(!a.FechaPrecioReferencia || String(a.FechaPrecioReferencia).trim() === '') ? 'd-none' : ''}">
                    <span data-i18n="form_animales.fecha_precio_referencia">Fecha de referencia del precio</span>:
                    <span id="animal-precio-ref-fecha-val">${a.FechaPrecioReferencia ? formatAnimalFechaPrecioRef(a.FechaPrecioReferencia) : '—'}</span>
                </div>
            </div>
            <div class="col-md-6 mt-3">
                <label class="form-label small fw-bold uppercase text-muted mb-1" data-i18n="form_animales.precio_final">Precio final</label>
                <div id="discount-alert" class="small text-danger fw-bold mb-1" style="display:none;"></div>
                <div class="input-group input-group-sm">
                    <span class="input-group-text alert-success border-success fw-bold">$</span>
                    <input type="text" id="price-total-modal" class="form-control alert-success border-success fw-bold text-end" value="0.00" readonly>
                </div>
            </div>

            <div class="col-12 mt-4">
                <h6 class="fw-bold text-success border-bottom border-success border-opacity-25 pb-2 mb-1" style="font-size: 11px;">3. FECHAS Y OBSERVACIONES</h6>
            </div>

            <div class="col-md-6">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Fecha de Inicio</label>
                <input type="date" name="fechainicioA" class="form-control form-control-sm" value="${a.Inicio || ''}" ${lockImmutable ? 'readonly' : ''}>
            </div>
            <div class="col-md-6">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Fecha de Retiro</label>
                <input type="date" name="fecRetiroA" class="form-control form-control-sm" value="${a.Retiro || ''}" ${lockImmutable ? 'readonly' : ''}>
            </div>

            <div class="col-12">
                <label class="form-label small fw-bold uppercase text-muted mb-1">Aclaración Usuario (Lectura)</label>
                <div class="p-2 border rounded bg-light small" style="min-height: 40px;">${a.Aclaracion || '<span class="text-muted fst-italic">Sin aclaración adicional enviada por el usuario.</span>'}</div>
            </div>

            ${panelResumen}

            <div class="mt-4 d-flex justify-content-end gap-2 border-top pt-3 w-100">
                <button type="submit" class="btn btn-success btn-sm px-5 fw-bold shadow-sm" style="background-color: #1a5d3b;" ${(isDerivedActive && (isOriginInst || (wf || '').includes('PENDIENTE'))) ? 'disabled title="' + (tx.derivacion_guardar_bloqueado || 'No se puede guardar: el formulario está en derivación.') + '"' : ''}>GUARDAR CAMBIOS</button>
            </div>
        </div>
    </form>`;
}
// --- ACTUALIZACIÓN DINÁMICA ---
window.updateAnimalStatusQuick = async () => {
    const id = document.getElementById('current-idformA').value;
    let row = allAnimals.find(x => Number(x.idformA) === Number(id));
    if (!row) row = await fetchAnimalRowById(id);
    const currentInst = Number(localStorage.getItem('instId') || sessionStorage.getItem('instId') || 0);
    const isOriginInst = Number(row?.IdInstitucionOrigen || 0) === currentInst && currentInst > 0;
    const isDerivedActive = Number(row?.DerivadoActivo || 0) === 1 && Number(row?.IdFormularioDerivacionActiva || 0) > 0;
    const wf = (row?.EstadoWorkflow || '').toString().toUpperCase();
    const lockByPending = isDerivedActive && !isOriginInst && wf.includes('PENDIENTE');
    if (lockByPending) {
        const tx = window.txt?.misformularios || {};
        window.Swal.fire('Derivación pendiente', tx.derivacion_espera_aceptacion || 'Debe aceptar la derivación para comenzar a trabajar.', 'warning');
        return;
    }

    // En derivación destino: al cambiar estado, primero persistimos depto/cepa/tipo/categoría
    // para que el backend valide contra BD y no contra el estado actual del UI.
    const isDerivedDest = isDerivedActive && !isOriginInst;
    if (isDerivedDest) {
        const formEl = document.getElementById('form-animal-full');
        if (formEl) {
            const tx = window.txt?.misformularios || {};
            const instParam = currentInst || sessionStorage.getItem('instId') || '';
            const fdFull = new FormData(formEl);
            try {
                const resFull = await API.request(`/animals/update-full?inst=${instParam}`, 'POST', fdFull);
                if (resFull?.status !== 'success') {
                    const title = tx.derivacion_actualizar_formulario || 'Actualizar formulario para la aplicación';
                    window.Swal.fire(title, resFull?.message || tx.derivacion_no_pudo_guardar_datos, 'warning');
                    return;
                }
            } catch (err) {
                const title = tx.derivacion_actualizar_formulario || 'Actualizar formulario para la aplicación';
                window.Swal.fire(title, err?.message || tx.derivacion_no_pudo_guardar_datos, 'error');
                return;
            }
        }
    }

    const statusSelect = document.getElementById('modal-status');
    const aclara = document.getElementById('modal-aclaracionadm').value;
    const isSinEstado = statusSelect.value.trim().toLowerCase() === 'sin estado';

    const fd = new FormData();
    fd.append('idformA', id);
    fd.append('estado', statusSelect.value);
    fd.append('aclaracionadm', aclara);
    fd.append('userName', '');

    try {
        const res = await API.request(`/animals/update-status`, 'POST', fd);
        if (res.status === 'success') {
            const inputVisor = document.getElementById('modal-quienvisto');
            if (inputVisor) {
                inputVisor.value = (res.quienvisto != null && res.quienvisto !== '') ? res.quienvisto : (isSinEstado ? 'Falta revisar' : '');
            }
            const porInst = (row && Number(row.DerivadoActivo || 0) === 1 && (row.InstitucionActualNombre || '').trim()) ? row.InstitucionActualNombre.trim() : undefined;
            document.getElementById('modal-status-badge-container').innerHTML = getStatusBadge(statusSelect.value, porInst);
            await syncAllData();
        } else {
            const title = window.txt?.misformularios?.derivacion_actualizar_formulario || 'Actualizar formulario para la aplicación';
            window.Swal.fire(title, res.message || 'No se pudo cambiar el estado.', 'warning');
        }
    } catch (e) {
        console.error(e);
        const title = window.txt?.misformularios?.derivacion_actualizar_formulario || 'Actualizar formulario para la aplicación';
        window.Swal.fire(title, e?.message || 'No se pudo cambiar el estado.', 'error');
    }
};

/**
 * CÁLCULO DE PRECIOS CON EXENTO Y DESCUENTO
 */
window.calculateAnimalTotals = () => {
    const m = parseInt(document.querySelector('input[name="machoA"]').value) || 0;
    const h = parseInt(document.querySelector('input[name="hembraA"]').value) || 0;
    const i = parseInt(document.querySelector('input[name="indistintoA"]').value) || 0;
    const total = m + h + i;
    document.getElementById('total-animals-modal').value = total;

    const typeSelect = document.getElementById('select-type-modal');
    const selectedType = typeSelect.options[typeSelect.selectedIndex];
    
    // Lógica de Modificadores (Exento y Descuento)
    const isExento = selectedType.dataset.exento == "1";
    const discountPercent = parseFloat(selectedType.dataset.desc) || 0;
    const unitPrice = parseFloat(document.getElementById('price-unit-modal').value) || 0;

    let finalPrice = total * unitPrice;

    const alertBox = document.getElementById('discount-alert');
    if (isExento) {
        finalPrice = 0;
        alertBox.style.display = 'block';
        alertBox.innerText = "⚠️ EXENTO DE PAGO (100%)";
    } else if (discountPercent > 0) {
        finalPrice = finalPrice * (1 - (discountPercent / 100));
        alertBox.style.display = 'block';
        alertBox.innerText = `🎁 DESCUENTO POR ${selectedType.text}: ${discountPercent}%`;
    } else {
        alertBox.style.display = 'none';
    }

    document.getElementById('price-total-modal').value = finalPrice.toFixed(2);
    window.updateResumenNuevoFormulario?.();
};

window.updateResumenNuevoFormulario = () => {
    const content = document.getElementById('resumen-nuevo-formulario-content');
    if (!content) return;
    const selEsp = document.getElementById('select-especie-modal');
    const selCat = document.getElementById('select-categoria-modal');
    const selCepa = document.getElementById('select-cepa-modal');
    const priceUnit = document.getElementById('price-unit-modal');
    const priceTotal = document.getElementById('price-total-modal');
    const depto = document.getElementById('modal-depto-animal');
    const lblEsp = window.txt?.form_animales?.especie || 'Especie';
    const lblCat = window.txt?.form_animales?.label_categoria || 'Categoría';
    const espText = selEsp?.options[selEsp?.selectedIndex]?.text || '—';
    const catText = selCat?.options[selCat?.selectedIndex]?.text || '—';
    const cepaText = selCepa?.options[selCepa?.selectedIndex]?.text || '—';
    const deptoText = depto?.options[depto?.selectedIndex]?.text || '—';
    const unit = (priceUnit?.value || 0);
    const total = (priceTotal?.value || '0');
    const totalA = document.querySelector('input[name="totalA"]')?.value || '0';
    const ph = window.txt?.misformularios?.derivacion_resumen_placeholder || 'Seleccione especie y categoría arriba.';
    const hasEsp = (selEsp?.value || '').trim();
    const hasCat = (selCat?.value || '').trim();
    if (!hasEsp && !hasCat) {
        content.innerHTML = `<div class="col-12 text-muted fst-italic">— ${ph} —</div>`;
        return;
    }
    content.innerHTML = `
        <div class="col-6"><strong>${lblEsp}:</strong> ${espText}</div>
        <div class="col-6"><strong>${lblCat}:</strong> ${catText}</div>
        <div class="col-6"><strong>Cepa:</strong> ${cepaText}</div>
        <div class="col-6"><strong>Departamento:</strong> ${deptoText}</div>
        <div class="col-6"><strong>Cantidad:</strong> ${totalA}</div>
        <div class="col-6"><strong>Precio unit.:</strong> $${unit}</div>
        <div class="col-6"><strong>Total:</strong> $${total}</div>
    `;
};

window._speciesModalCache = null;

window.loadSpeciesForProtocol = async (protId, selectedSubId = null, opts = {}) => {
    const selEsp = document.getElementById('select-especie-modal');
    const selCat = document.getElementById('select-categoria-modal');
    if (!selEsp || !selCat) return;

    const form = document.getElementById('form-animal-full');
    const gen = (window._animalModalSpeciesLoadGen || 0) + 1;
    window._animalModalSpeciesLoadGen = gen;
    const allLocal = !!opts.allLocal;
    const saved = window._animalModalSavedTaxonomy;
    const keep = !allLocal && saved && saved.protocolId === String(protId || '') ? saved : null;
    const instId = (allLocal && window._animalModalCatalogInstId) ||
        localStorage.getItem('instId') || sessionStorage.getItem('instId') || '';
    if (form) form.dataset.speciesLoading = '1';
    window._speciesModalCache = [];
    selEsp.innerHTML = '<option value="">Cargando especies…</option>';
    selEsp.disabled = true;
    selCat.innerHTML = '<option value="">—</option>';
    selCat.disabled = true;
    await window.loadCepasForEspecieModal(null);

    let rows = [];
    let unavailable = false;
    try {
        if (allLocal || Number(protId) > 0) {
            const url = allLocal
                ? `/animals/protocol-species?all=1&inst=${encodeURIComponent(instId)}`
                : `/animals/protocol-species?id=${encodeURIComponent(protId)}&inst=${encodeURIComponent(instId)}`;
            const res = await API.request(url);
            if (res?.status === 'success' && Array.isArray(res.data)) {
                rows = res.data.filter(s => Number(s.idespA) > 0 && Number(s.idsubespA) > 0 && Number(s.existe) !== 2);
            } else {
                unavailable = true;
            }
        }
    } catch (e) {
        unavailable = true;
        console.error(e);
    }
    if (gen !== window._animalModalSpeciesLoadGen || !selEsp.isConnected) return;

    if (keep && !rows.some(s => Number(s.idsubespA) === keep.idsubespA)) {
        rows.push({
            ...keep,
            EspeNombreA: keep.EspeNombreA || 'Especie guardada',
            SubEspeNombreA: (keep.SubEspeNombreA || 'Categoría') + ' (guardada en el pedido)'
        });
    }
    window._speciesModalCache = rows;
    if (!rows.length) {
        selEsp.innerHTML = unavailable
            ? '<option value="">No se pudieron cargar las especies</option>'
            : '<option value="">Sin especies aprobadas</option>';
        if (form) delete form.dataset.speciesLoading;
        return;
    }

    const especies = [...new Map(rows.map(s => [Number(s.idespA), s.EspeNombreA])).entries()];
    const initial = rows.find(s => Number(s.idsubespA) === Number(keep?.idsubespA || selectedSubId));
    const pick = initial || (!allLocal || selectedSubId != null ? rows[0] : null);
    selEsp.replaceChildren(...(pick ? [] : [new Option('— Seleccione especie —', '')]),
        ...especies.map(([key, nombre]) => new Option(nombre, String(key))));
    selEsp.disabled = false;
    if (pick) {
        selEsp.value = String(pick.idespA);
        const cepa = keep ? keep.idcepaA : (initial ? opts.currentIdCepa : null);
        await window.onEspecieModalChange(selEsp, pick.idsubespA, cepa);
    }
    if (gen === window._animalModalSpeciesLoadGen && form) delete form.dataset.speciesLoading;
};

window.onEspecieModalChange = (selEsp, selectedSubId = null, currentIdCepa = null) => {
    const idespA = selEsp && selEsp.value ? selEsp.value : null;
    const selCat = document.getElementById('select-categoria-modal');
    if (!selCat) return;
    selCat.innerHTML = '<option value="">—</option>';
    selCat.disabled = true;
    if (!idespA) return window.updateSpeciesPrice(selCat, currentIdCepa);
    const cache = window._speciesModalCache || [];
    const categorias = cache.filter(s => s.idespA == idespA);
    if (categorias.length > 0) {
        selCat.disabled = false;
        selCat.replaceChildren(...categorias.map(s => {
            const opt = new Option(s.SubEspeNombreA, String(s.idsubespA));
            opt.dataset.price = String(s.Psubanimal || 0);
            return opt;
        }));
        if (selectedSubId) selCat.value = String(selectedSubId);
    }
    return window.updateSpeciesPrice(selCat, currentIdCepa);
};

window.updateSpeciesPrice = (select, currentIdCepa = null) => {
    const sel = select || document.getElementById('select-categoria-modal');
    const selected = sel && sel.options[sel.selectedIndex];
    const priceUnit = document.getElementById('price-unit-modal');
    const catId = selected?.value || '';
    const catalogPrice = (selected && selected.value && (selected.dataset.price || 0)) || 0;
    const frozenSub = window._animalModalFrozenSubesp;
    const frozenUnit = window._animalModalFrozenPrecioUnit;
    const matchFrozenCat = frozenSub != null && catId && String(catId) === String(frozenSub);
    if (priceUnit) {
        if (matchFrozenCat && frozenUnit != null && frozenUnit !== '') {
            priceUnit.value = frozenUnit;
        } else {
            priceUnit.value = catalogPrice;
        }
    }
    const wrap = document.getElementById('animal-precio-ref-fecha-wrap');
    const fechaVal = document.getElementById('animal-precio-ref-fecha-val');
    const tx = window.txt?.form_animales || {};
    if (wrap && fechaVal) {
        if (matchFrozenCat && (window._animalModalFrozenFechaPrecio || '').trim() !== '') {
            wrap.classList.remove('d-none');
            fechaVal.textContent = formatAnimalFechaPrecioRef(window._animalModalFrozenFechaPrecio);
        } else if (matchFrozenCat) {
            wrap.classList.add('d-none');
        } else {
            wrap.classList.remove('d-none');
            fechaVal.textContent = tx.precio_ref_guardar_categoria || 'La fecha de referencia se actualizará al guardar si cambió la categoría.';
        }
    }
    window.calculateAnimalTotals();
    const idespA = document.getElementById('select-especie-modal');
    const idespVal = idespA && idespA.value ? idespA.value : null;
    const cepas = window.loadCepasForEspecieModal(idespVal, currentIdCepa);
    window.updateResumenNuevoFormulario?.();
    return cepas;
};

window.loadCepasForEspecieModal = async (idespA, currentIdCepa = null) => {
    window._animalModalCepasLoadGen = (window._animalModalCepasLoadGen || 0) + 1;
    const gen = window._animalModalCepasLoadGen;
    const stale = () => gen !== window._animalModalCepasLoadGen;

    const t = window.txt?.form_animales || {};
    const instId = window._animalModalCatalogInstId
        || localStorage.getItem('instId')
        || sessionStorage.getItem('instId')
        || '';
    const sel = document.getElementById('select-cepa-modal');
    const help = document.getElementById('cepa-modal-help');
    if (!sel) return;
    const form = document.getElementById('form-animal-full');
    const selectedProtocol = form?.elements.namedItem('idprotA')?.value || '';
    const saved = window._animalModalSavedTaxonomy;
    const keep = saved && saved.protocolId === selectedProtocol
        && String(saved.idsubespA) === document.getElementById('select-categoria-modal')?.value ? saved : null;

    sel.dataset.cepaLoading = '1';
    try {
        window._animalModalCepasRequired = false;
        sel.innerHTML = `<option value="0">-</option>`;
        sel.disabled = true;
        if (help) help.textContent = t.cargando_cepas || 'Cargando...';
        if (!idespA) {
            if (stale()) return;
            if (help) help.textContent = t.seleccione_especie_cepa || 'Seleccione especie.';
            return;
        }
        const subId = String(document.getElementById('select-categoria-modal')?.value || '').trim();
        const cepasUrl = subId
            ? `/animals/cepas?inst=${encodeURIComponent(instId)}&idsubespA=${encodeURIComponent(subId)}`
            : `/animals/cepas?inst=${encodeURIComponent(instId)}&idespA=${encodeURIComponent(idespA)}`;
        const res = await API.request(cepasUrl);
        if (stale()) return;
        const list = (res && res.status === 'success' && Array.isArray(res.data)) ? [...res.data] : [];
        sel.innerHTML = '';
        if (keep && keep.idcepaA > 0 && !list.some(c => Number(c.idcepaA) === keep.idcepaA)) {
            list.push({ idcepaA: keep.idcepaA, CepaNombreA: (keep.CepaNombre || 'Cepa') + ' (guardada en el pedido)' });
        }
        if (list.length > 0) {
            window._animalModalCepasRequired = true;
            sel.disabled = false;
            sel.innerHTML = `<option value="0">${t.seleccione || 'Seleccione...'}</option>`;
            list.forEach(c => {
                const opt = document.createElement('option');
                opt.value = c.idcepaA;
                opt.text = c.CepaNombreA;
                sel.appendChild(opt);
            });
            const selectedCepa = currentIdCepa ?? keep?.idcepaA;
            if (selectedCepa && Array.from(sel.options).some(o => o.value === String(selectedCepa))) {
                sel.value = String(selectedCepa);
            } else if (keep?.idcepaA === 0) {
                sel.options[0].text = 'Sin cepa (guardado en el pedido)';
            }
            if (help) help.textContent = t.cepa_help || 'Si existen Cepa/Stock/Raza configuradas para esta categoría, debe seleccionar una.';
        } else {
            window._animalModalCepasRequired = false;
            sel.disabled = true;
            sel.innerHTML = `<option value="0">-</option>`;
            if (help) help.textContent = t.no_cepa_disponible || 'No hay Cepa/Stock/Raza a seleccionar.';
        }
    } catch (e) {
        console.error(e);
        if (stale()) return;
        window._animalModalCepasRequired = false;
        sel.disabled = true;
        sel.innerHTML = `<option value="0">-</option>`;
        if (keep?.idcepaA > 0) {
            sel.replaceChildren(new Option(keep.CepaNombre || 'Cepa guardada', String(keep.idcepaA)));
            if (help) help.textContent = 'Se conserva la cepa guardada en el pedido.';
        } else if (help) {
            help.textContent = t.no_cepa_disponible || 'No hay Cepa/Stock/Raza a seleccionar.';
        }
    } finally {
        if (!stale()) delete sel.dataset.cepaLoading;
    }
    if (stale()) return;
    try { window._animalModalOnCepasLoaded?.(); } catch (_) {}
};

window.handleProtocolChange = async (select) => {
    const selCepa = document.getElementById('select-cepa-modal');
    if (selCepa) {
        selCepa.value = '0';
        selCepa.disabled = true;
    }
    window._animalModalCepasRequired = false;
    await window.loadSpeciesForProtocol(select.value);
};

window.updateDeptoOrgAmbito = (selectEl, idOrg, idAmbito) => {
    const opt = selectEl && selectEl.options[selectEl.selectedIndex];
    const labelInt = window.txt?.config_departamentos?.badge_interno || 'INTERNO';
    const labelExt = window.txt?.config_departamentos?.badge_externo || 'EXTERNO';
    const sinOrg = window.txt?.generales?.sin_organizacion || '– (sin organización)';
    const orgEl = idOrg ? document.getElementById(idOrg) : null;
    const ambitoEl = idAmbito ? document.getElementById(idAmbito) : null;
    if (opt && opt.value) {
        const org = opt.dataset.org || sinOrg;
        const ext = parseInt(opt.dataset.externo, 10) === 2;
        if (orgEl) orgEl.textContent = org;
        if (ambitoEl) ambitoEl.innerHTML = ext ? `<span class="badge bg-danger text-white" style="font-size:9px;">${labelExt}</span>` : `<span class="badge bg-success text-white" style="font-size:9px;">${labelInt}</span>`;
    } else {
        if (orgEl) orgEl.textContent = sinOrg;
        if (ambitoEl) ambitoEl.innerHTML = '';
    }
};

window.filterProtocolList = (input) => {
    const term = input.value.toLowerCase();
    const select = document.getElementById('select-protocol-modal');
    Array.from(select.options).forEach(opt => opt.style.display = opt.text.toLowerCase().includes(term) ? '' : 'none');
};

window.saveFullAnimalForm = async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const instId = localStorage.getItem('instId') || sessionStorage.getItem('instId') || '';
    const id = fd.get('idformA');
    let row = allAnimals.find(x => Number(x.idformA) === Number(id));
    if (!row) row = await fetchAnimalRowById(id);
    const currentInst = Number(instId || sessionStorage.getItem('instId') || 0);
    const isOriginInst = Number(row?.IdInstitucionOrigen || 0) === currentInst && currentInst > 0;
    const isDerivedActive = Number(row?.DerivadoActivo || 0) === 1 && Number(row?.IdFormularioDerivacionActiva || 0) > 0;
    const wf = (row?.EstadoWorkflow || '').toString().toUpperCase();
    const lockByPending = isDerivedActive && !isOriginInst && wf.includes('PENDIENTE');
    const lockSaveByDerivacion = isDerivedActive && (isOriginInst || lockByPending);
    if (lockSaveByDerivacion) {
        const tx = window.txt?.misformularios || {};
        window.Swal.fire('No se puede guardar', lockByPending ? (tx.derivacion_espera_aceptacion || 'Debe aceptar la derivación para comenzar a trabajar.') : (tx.derivacion_guardar_bloqueado || 'El formulario está en derivación.'), 'warning');
        return;
    }

    try {
        const fa = window.txt?.form_animales || {};
        const espModalEl = document.getElementById('select-especie-modal');
        const catSel = document.getElementById('select-categoria-modal');
        const cepaSel = document.getElementById('select-cepa-modal');
        if (e.target.dataset.speciesLoading === '1') {
            window.Swal.fire('Cargando especies', 'Esperá a que se complete la carga antes de guardar.', 'info');
            return;
        }
        if (espModalEl && !(String(espModalEl.value || '').trim())) {
            window.Swal.fire(
                fa.debe_seleccionar_cepa_titulo || 'Falta información',
                fa.seleccione_especie_cepa || 'Seleccione especie.',
                'warning'
            );
            return;
        }
        if (catSel && !(String(catSel.value || '').trim())) {
            window.Swal.fire(
                fa.debe_seleccionar_cepa_titulo || 'Falta información',
                fa.debe_seleccionar_categoria_texto || 'Debe seleccionar la categoría de especie (subespecie).',
                'warning'
            );
            return;
        }
        if (cepaSel && cepaSel.dataset.cepaLoading === '1') {
            window.Swal.fire(
                fa.cargando_cepas || 'Cargando Cepa/Stock/Raza...',
                fa.cepa_espere_guardar || 'Las opciones están cargando. Espere un momento e intente de nuevo.',
                'info'
            );
            return;
        }
        const hasCepas = animalModalHasCepaChoices();
        const saved = window._animalModalSavedTaxonomy;
        const conservesSavedWithoutCepa = saved?.idcepaA === 0
            && saved.protocolId === String(fd.get('idprotA') || '')
            && String(saved.idsubespA) === catSel?.value;
        if (hasCepas && cepaSel && String(cepaSel.value || '0') === '0' && !conservesSavedWithoutCepa) {
            window.Swal.fire(
                fa.debe_seleccionar_cepa_titulo || 'Falta información',
                fa.debe_seleccionar_cepa_texto || 'Debe seleccionar una Cepa/Stock/Raza.',
                'warning'
            );
            return;
        }
        const instParam = instId || sessionStorage.getItem('instId') || '';
        if (catSel && String(catSel.value || '').trim()) {
            fd.set('idsubespA', String(catSel.value).trim());
        }
        if (cepaSel) {
            const cepaVal = String(cepaSel.value || '').trim();
            if (cepaVal && cepaVal !== '0') {
                fd.set('idcepaA', cepaVal);
            } else {
                fd.delete('idcepaA');
            }
        }
        const res = await API.request(`/animals/update-full?inst=${instParam}`, 'POST', fd);
        if (res.status === 'success') {
            sessionStorage.setItem('reopenAnimalId', String(id));
            window.Swal.fire({ 
                title: '¡Guardado!', 
                text: 'Los datos del pedido se han actualizado.', 
                icon: 'success', 
                confirmButtonText: 'Aceptar',
                confirmButtonColor: '#1a5d3b'
            }).then(() => { location.reload(); });
        } else {
            const errTxt = mapAnimalFormCepaApiError(res.message) || fa.error_guardar_texto || 'No se pudieron guardar los cambios.';
            window.Swal.fire(fa.error_guardar_titulo || 'Error al guardar', errTxt, 'error');
        }
    } catch (err) {
        console.error(err);
        const fa = window.txt?.form_animales || {};
        const errTxt = mapAnimalFormCepaApiError(err?.message) || fa.error_guardar_texto || 'Error al guardar. Revise la consola.';
        window.Swal.fire(fa.error_guardar_titulo || 'Error', errTxt, 'error');
    }
};

window.resolveDerivacionAnimal = async (action, idDerivacion, idformA) => {
    const tx = window.txt?.misformularios || {};
    const actionMap = {
        accept: '/forms/derivation/accept',
        return: '/forms/derivation/return',
        reject: '/forms/derivation/reject',
        cancel: '/forms/derivation/cancel'
    };
    const endpoint = actionMap[action];
    if (!endpoint) return;

    let mensaje = '';
    if (action !== 'accept') {
        const resMsg = await window.Swal.fire({
            title: tx.derivar_label_mensaje || 'Mensaje',
            input: 'textarea',
            inputPlaceholder: 'Motivo / observación',
            showCancelButton: true,
            confirmButtonText: 'Continuar',
            confirmButtonColor: '#1a5d3b'
        });
        if (!resMsg.isConfirmed) return;
        mensaje = (resMsg.value || '').trim();
    } else {
        const c = await window.Swal.fire({ title: 'Confirmar', text: tx.estado_derivacion_aceptada ? `¿${tx.estado_derivacion_aceptada}?` : '¿Aceptar derivación?', icon: 'question', showCancelButton: true, confirmButtonColor: '#1a5d3b' });
        if (!c.isConfirmed) return;
    }

    try {
        window.Swal.fire({ title: tx.derivar_procesando || 'Procesando...', didOpen: () => window.Swal.showLoading(), allowOutsideClick: false });
        const instActiva = localStorage.getItem('instId') || sessionStorage.getItem('instId') || '';
        const payload = { idDerivacion, mensaje, instId: Number(instActiva || 0) };
        const res = await API.request(endpoint, 'POST', payload);
        if (res.status === 'success') {
            window.Swal.fire('OK', tx.derivar_ok || 'Acción aplicada.', 'success');
            await syncAllData();
            let a = allAnimals.find(x => Number(x.idformA) === Number(idformA));
            if (!a) a = await fetchAnimalRowById(idformA);
            if (a) window.openAnimalModal(a);
        } else {
            window.Swal.fire('Error', res.message || 'No se pudo procesar.', 'error');
        }
    } catch (e) {
        window.Swal.fire('Error', 'No se pudo procesar la derivación.', 'error');
    }
};

window.deriveFromAdminAnimal = async (idformA) => {
    const tx = window.txt?.misformularios || {};
    try {
        const instActiva = localStorage.getItem('instId') || sessionStorage.getItem('instId') || '';
        const resTargets = await API.request(`/forms/derivation/targets?inst=${encodeURIComponent(instActiva)}&instId=${encodeURIComponent(instActiva)}`);
        const targets = Array.isArray(resTargets?.data) ? resTargets.data : [];
        if (!targets.length) {
            window.Swal.fire(tx.derivar_titulo || 'Derivar formulario', tx.derivar_sin_destinos || 'No hay instituciones destino disponibles en la red.', 'info');
            return;
        }
        const options = {};
        targets.forEach(t => { options[String(t.IdInstitucion)] = t.NombreInst; });
        const pick = await window.Swal.fire({
            title: tx.derivar_titulo || 'Derivar formulario',
            input: 'select',
            inputOptions: options,
            inputPlaceholder: tx.derivar_label_destino || 'Seleccione institución destino',
            showCancelButton: true,
            confirmButtonText: tx.derivar_btn_confirmar || 'Derivar',
            confirmButtonColor: '#1a5d3b',
            inputValidator: (v) => (!v ? (tx.derivar_error_destino || 'Debe seleccionar una institución destino.') : null),
            didOpen: () => {
                const sel = window.Swal.getInput();
                if (!sel) return;
                sel.style.border = '2px solid #0d6efd';
                sel.style.backgroundColor = '#ffffff';
                sel.style.fontWeight = '700';
                sel.style.color = '#0d3b66';
                sel.style.minHeight = '42px';
            }
        });
        if (!pick.isConfirmed) return;
        const msg = await window.Swal.fire({
            title: tx.derivar_label_mensaje || 'Mensaje',
            input: 'textarea',
            inputPlaceholder: 'Motivo / observación',
            showCancelButton: true,
            confirmButtonText: tx.derivar_btn_confirmar || 'Derivar',
            confirmButtonColor: '#1a5d3b'
        });
        if (!msg.isConfirmed) return;
        const targetName = (targets.find(t => Number(t.IdInstitucion) === Number(pick.value)) || {}).NombreInst || '';
        const confirmDerive = await window.Swal.fire({
            title: tx.derivar_confirm_titulo || 'Confirmar derivación',
            text: `${tx.derivar_confirm_text || 'Al derivar, el formulario quedará bloqueado en la institución actual hasta que se resuelva en destino.'}${targetName ? ' ' + targetName : ''}`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: tx.derivar_btn_confirmar || 'Derivar',
            confirmButtonColor: '#1a5d3b'
        });
        if (!confirmDerive.isConfirmed) return;
        window.Swal.fire({ title: tx.derivar_procesando || 'Procesando...', didOpen: () => window.Swal.showLoading(), allowOutsideClick: false });
        const res = await API.request('/forms/derivation/derive', 'POST', {
            idformA,
            instDestino: Number(pick.value),
            mensaje: (msg.value || '').trim(),
            instId: Number(instActiva || 0)
        });
        if (res.status === 'success') {
            window.Swal.fire('OK', tx.derivar_ok || 'Formulario derivado correctamente.', 'success');
            await syncAllData();
            let a = allAnimals.find(x => Number(x.idformA) === Number(idformA));
            if (!a) a = await fetchAnimalRowById(idformA);
            if (a) window.openAnimalModal(a);
        } else {
            window.Swal.fire('Error', res.message || 'No se pudo derivar.', 'error');
        }
    } catch (e) {
        window.Swal.fire('Error', tx.historial_derivacion_error || 'No se pudo procesar la derivación.', 'error');
    }
};

window.showDerivHistoryAnimal = async (idformA) => {
    const tx = window.txt?.misformularios || {};
    try {
        window.Swal.fire({ title: tx.historial_derivacion_titulo || 'Historial de derivación', didOpen: () => window.Swal.showLoading(), allowOutsideClick: false });
        const instActiva = localStorage.getItem('instId') || sessionStorage.getItem('instId') || '';
        const res = await API.request(`/forms/derivation/history?idformA=${idformA}&inst=${encodeURIComponent(instActiva)}`);
        if (res.status !== 'success' || !Array.isArray(res.data) || !res.data.length) {
            window.Swal.fire(tx.historial_derivacion_titulo || 'Historial', tx.historial_derivacion_vacio || 'Sin movimientos de derivación.', 'info');
            return;
        }
        const html = res.data.map(d => {
            const e = Number(d.estado_derivacion || 0);
            const est = e === 1 ? (tx.estado_derivacion_pendiente || 'Pendiente')
                : e === 2 ? (tx.estado_derivacion_aceptada || 'Aceptada')
                : e === 3 ? (tx.estado_derivacion_devuelta || 'Devuelta')
                : e === 4 ? (tx.estado_derivacion_rechazada || 'Rechazada')
                : (tx.estado_derivacion_cancelada || 'Cancelada');
            return `<div style="text-align:left;border:1px solid #ddd;border-radius:6px;padding:8px;margin-bottom:8px;">
                <div><strong>#${d.IdFormularioDerivacion}</strong> - ${est}</div>
                <div style="font-size:12px;color:#666;">${d.InstitucionOrigenNombre || '-'} → ${d.InstitucionDestinoNombre || '-'}</div>
                <div style="font-size:12px;">${d.mensaje_origen || d.mensaje_destino || d.motivo_rechazo || ''}</div>
            </div>`;
        }).join('');
        window.Swal.fire({
            title: tx.historial_derivacion_titulo || 'Historial de derivación',
            html: `<div style="max-height:380px;overflow:auto;">${html}</div>`,
            width: 760
        });
    } catch (e) {
        window.Swal.fire('Error', tx.historial_derivacion_error || 'Error al cargar historial.', 'error');
    }
};

/**
 * NOTIFICACIÓN POR CORREO - GROBO (CON LOADER DE CARGA)
 */
window.openNotifyPopup = async (idformA) => {
    // 1. GESTIÓN DE FOCO (Para evitar conflictos con Bootstrap)
    const animalModalEl = document.getElementById('modal-animal');
    const modalInstance = bootstrap.Modal.getInstance(animalModalEl);
    const originalFocus = modalInstance._config.focus;
    modalInstance._config.focus = false;

    // 2. INPUT DE MENSAJE
    const { value: nota } = await window.Swal.fire({
        title: 'Enviar Notificación',
        input: 'textarea',
        inputLabel: 'Mensaje para el investigador',
        inputPlaceholder: 'Escriba aquí la observación...',
        showCancelButton: true,
        confirmButtonText: 'Enviar Correo',
        confirmButtonColor: '#1a5d3b',
        didOpen: () => {
            const input = window.Swal.getInput();
            if (input) {
                input.focus();
                input.addEventListener('keydown', (e) => e.stopPropagation());
            }
        },
        willClose: () => {
            modalInstance._config.focus = originalFocus;
        }
    });

    // 3. PROCESO DE ENVÍO CON FEEDBACK VISUAL
    if (nota) {
        const instId = localStorage.getItem('instId');
        const adminId = localStorage.getItem('userId');

        // --- AQUÍ ESTÁ LA MAGIA: MOSTRAR "ENVIANDO..." ---
        window.Swal.fire({
            title: 'Enviando...',
            text: 'Conectando con el servidor de correo, por favor espere.',
            allowOutsideClick: false, // Bloquea clics fuera
            allowEscapeKey: false,    // Bloquea tecla ESC
            didOpen: () => {
                window.Swal.showLoading(); // Muestra el spinner girando
            }
        });

        try {
            const res = await API.request('/animals/send-notification', 'POST', { 
                idformA, nota, instId, adminId 
            });
            
            if (res.status === 'success') {
                sessionStorage.setItem('reopenAnimalId', idformA);
                const tc = window.txt?.comunicacion || {};
                const wrap = document.querySelector('#modal-animal [data-id-investigador]');
                const idInv = wrap ? parseInt(wrap.getAttribute('data-id-investigador'), 10) : 0;
                window.Swal.close();
                if (idInv > 0) {
                    const ask = await window.Swal.fire({
                        title: tc.notify_post_ask_title || '',
                        text: tc.notify_post_ask_text || '',
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonText: tc.notify_post_ask_confirm || '',
                        cancelButtonText: tc.notify_post_ask_dismiss || ''
                    });
                    if (ask.isConfirmed) {
                        const pref = tc.msg_default_subject_prefix || '';
                        const asunto = `${tc.msg_asunto || 'Asunto'} · ${pref} #${idformA}`;
                        await openMensajeriaCompose({
                            destinatarioId: idInv,
                            origenTipo: 'notificacion',
                            origenId: idformA,
                            origenEtiqueta: `Formulario #${idformA}`,
                            cuerpo: nota,
                            asunto,
                            lockCategory: true
                        });
                    }
                }
                await window.Swal.fire({
                    title: '¡Enviado!',
                    text: 'Los correos han sido enviados correctamente.',
                    icon: 'success',
                    timer: 2000,
                    showConfirmButton: false
                });
                location.reload();
            } else {
                window.Swal.fire('Error', res.message || 'Fallo en el servidor', 'error');
            }
        } catch (e) { 
            window.Swal.fire('Error', 'Fallo de conexión', 'error');
        }
    }
};
/* --- AUXILIARES --- */

function getStatusBadge(estado, porInstitucion) {
    const tx = window.txt?.misformularios || {};
    const e = (estado || "Sin estado").toString().toLowerCase().trim();
    const states = {
        'entregado':          { label: 'Entregado',          class: 'bg-success text-white' },
        'proceso':            { label: 'Proceso',            class: 'bg-primary text-white' },
        'listo para entrega': { label: 'Listo para entrega', class: 'bg-warning text-dark' },
        'suspendido':         { label: 'Suspendido',         class: 'bg-danger text-white' },
        'reservado':          { label: 'Reservado',          class: 'bg-info text-dark' },
        'sin estado':         { label: 'Sin estado',         class: 'bg-secondary text-white' }
    };
    const s = states[e] || states['sin estado'];
    const lbl = porInstitucion ? `${s.label} ${tx.estado_por || 'por'} ${porInstitucion}` : s.label;
    return `<span class="badge ${s.class} shadow-sm mt-1" style="font-size: 9px; font-weight: 700; padding: 5px 10px; min-width: 90px; display: inline-block;">${lbl}</span>`;
}

function getWorkflowBadgeRow(item) {
    const tx = window.txt?.misformularios || {};
    const wf = (item.EstadoWorkflow || '').toString().toUpperCase();
    const isDerived = Number(item.DerivadoActivo || 0) === 1;
    if (isDerived) {
        return renderDerivacionRouteBadge(item);
    }
    if (!wf) return '';
    if (wf.includes('ACEPT')) return `<span class="badge bg-success mt-1">${tx.estado_derivacion_aceptada || 'Aceptada'}</span>`;
    if (wf.includes('DEVUEL')) return `<span class="badge bg-warning text-dark mt-1">${tx.estado_derivacion_devuelta || 'Devuelta'}</span>`;
    if (wf.includes('RECHAZ')) return `<span class="badge bg-danger mt-1">${tx.estado_derivacion_rechazada || 'Rechazada'}</span>`;
    if (wf.includes('CANCEL')) return `<span class="badge bg-secondary mt-1">${tx.estado_derivacion_cancelada || 'Cancelada'}</span>`;
    return `<span class="badge bg-info text-dark mt-1">${wf}</span>`;
}

function getStatusWithWorkflow(item) {
    const isDerived = Number(item.DerivadoActivo || 0) === 1;
    const derivBadge = getWorkflowBadgeRow(item);
    const hasDualEstados = isDerived && (item.estado_origen != null || item.estado_destino != null);
    let estadoBadge;
    if (hasDualEstados) {
        const st = (item.estado_destino != null && String(item.estado_destino).trim() !== '')
            ? item.estado_destino
            : (item.estado_origen != null && String(item.estado_origen).trim() !== '')
                ? item.estado_origen
                : (item.estado != null && String(item.estado).trim() !== '' ? item.estado : null);
        const b = st ? getStatusBadge(st) : getStatusBadge('Sin estado');
        estadoBadge = `<div class="d-flex flex-column gap-1 small">${b}</div>`;
    } else {
        const porInst = isDerived ? (item.InstitucionActualNombre || '').trim() : '';
        estadoBadge = getStatusBadge(item.estado, porInst || undefined);
    }
    if (isDerived) {
        return `<div class="d-inline-flex flex-column align-items-center">${derivBadge}${renderDerivacionProtocoloDeptoBadge(item)}${estadoBadge}</div>`;
    }
    return `<div class="d-inline-flex flex-column align-items-center">${estadoBadge}${derivBadge}</div>`;
}

function renderPagination(t, c, r) {
    const pag = document.getElementById(c); const total = Math.ceil(t / rowsPerPage);
    pag.innerHTML = ''; if (total <= 1) return;
    const btn = (l, p, d, a = false) => {
        const li = document.createElement('li'); li.className = `page-item ${d ? 'disabled' : ''} ${a ? 'active' : ''}`;
        li.innerHTML = `<a class="page-link" href="#">${l}</a>`;
        if (!d) li.onclick = (e) => { e.preventDefault(); currentPage = p; r(); }; return li;
    };
    pag.appendChild(btn('Anterior', currentPage - 1, currentPage === 1));
    pag.appendChild(btn(1, 1, false, currentPage === 1));
    for (let i = Math.max(2, currentPage - 2); i <= Math.min(total - 1, currentPage + 2); i++) pag.appendChild(btn(i, i, false, i === currentPage));
    if (total > 1) pag.appendChild(btn(total, total, false, currentPage === total));
    pag.appendChild(btn('Siguiente', currentPage + 1, currentPage === total));
}

/** PDF ficha desde el pie del modal (usa el idformA cargado en el formulario). */
window.downloadAnimalPDFFromModal = () => {
    const hid = document.getElementById('current-idformA');
    const id = hid ? parseInt(hid.value, 10) : 0;
    if (!id) {
        const g = window.txt?.generales || {};
        window.Swal?.fire?.(g.error || 'Error', g.err_pdf_generar || 'No se pudo generar el PDF.', 'error');
        return;
    }
    window.downloadAnimalPDF(id);
};

/**
 * Ficha PDF del pedido de animales: fila de listado + valores actuales del modal.
 */
window.downloadAnimalPDF = async (id) => {
    if (!(await ensureJsPdfAutoTable())) return;

    const g = window.txt?.generales || {};
    const ta = window.txt?.admin_animales || {};
    const tx = window.txt?.misformularios || {};
    const fa = window.txt?.form_animales || {};
    const ti = window.txt?.admin_insumos || {};
    const errPdf = g.err_pdf_generar || 'No se pudo generar el PDF.';
    const row = (allAnimals || []).find((x) => Number(x.idformA) === Number(id)) || {};
    const form = document.getElementById('form-animal-full') || document.getElementById('modal-content-animal') || document;
    const modal = document.getElementById('modal-content-animal') || document;
    const labelInt = window.txt?.config_departamentos?.badge_interno || 'INTERNO';
    const labelExt = window.txt?.config_departamentos?.badge_externo || 'EXTERNO';

    const investigador = pdfPick(row.Investigador);
    const email = pdfPick(row.EmailInvestigador);
    const celular = pdfPick(row.CelularInvestigador);
    const estado = pdfPick(pdfSelText(modal, '#modal-status'), row.estado);
    const tipoPedido = pdfPick(pdfSelText(form, '#select-type-modal'), pdfNamed(form, 'tipoA'), row.TipoNombre);
    const protocolo = pdfPick(
        pdfSelText(form, '#select-protocol-modal'),
        (row.NProtocolo && row.TituloProtocolo) ? `${row.NProtocolo} - ${row.TituloProtocolo}` : '',
        row.NProtocolo
    );
    const depto = pdfPick(pdfSelText(form, '#modal-depto-animal'), pdfNamed(form, 'depto'), row.DeptoProtocolo, row.Departamento);
    const org = pdfPick(pdfElText(form, '#modal-org-animal'), row.Organizacion, g.sin_organizacion);
    const ambito = pdfPick(pdfElText(form, '#modal-ambito-animal'), Number(row.DeptoExternoFlag) === 2 ? labelExt : labelInt);
    const especie = pdfPick(pdfSelText(form, '#select-especie-modal'), row.EspeNombreA, row.CatEspecie);
    const categoria = pdfPick(pdfSelText(form, '#select-categoria-modal'), row.SubEspeNombreA);
    const cepa = pdfPick(pdfSelText(form, '#select-cepa-modal'), row.CepaNombre, row.raza);
    const edad = pdfPick(pdfNamed(form, 'edadA'), row.Edad);
    const peso = pdfPick(pdfNamed(form, 'pesoA'), row.Peso);
    const razaLegacy = pdfPick(pdfNamed(form, 'razaA'), row.raza);
    const machos = pdfPick(pdfNamed(form, 'machoA'), '0');
    const hembras = pdfPick(pdfNamed(form, 'hembraA'), '0');
    const indistintos = pdfPick(pdfNamed(form, 'indistintoA'), '0');
    const total = pdfPick(document.getElementById('total-animals-modal')?.value, pdfNamed(form, 'totalA'), row.CantAnimal, '0');
    const precioUnit = pdfPick(document.getElementById('price-unit-modal')?.value, row.PrecioUnit, '0');
    const precioTotal = pdfPick(document.getElementById('price-total-modal')?.value, '0');
    const fInicio = pdfFmtDate(pdfPick(pdfNamed(form, 'fechainicioA'), row.Inicio));
    const fRetiro = pdfFmtDate(pdfPick(pdfNamed(form, 'fecRetiroA'), row.Retiro));
    const revisado = pdfPick(document.getElementById('modal-quienvisto')?.value, row.quienvisto);
    const aclUser = pdfPick(row.Aclaracion, row.aclaraA);
    const aclAdmin = pdfPick(document.getElementById('modal-aclaracionadm')?.value, row.AclaracionAdm, row.aclaracionadm);
    const lastNotify = pdfPick(pdfElText(modal, '#notify-text'), ta.pdf_ultima_notif_vacia);
    const anestSel = document.getElementById('modal-anestesicos-select');
    let anest = '';
    if (anestSel) {
        anest = pdfSelText(modal, '#modal-anestesicos-select');
    } else if (Object.prototype.hasOwnProperty.call(row, 'TieneAnestesicos')) {
        anest = Number(row.TieneAnestesicos) === 1 ? (ta.modal?.anestesicos_opcion_si || 'Sí') : (ta.modal?.anestesicos_opcion_no || 'No');
    }

    try {
        const ctx = startPedidoFichaPdf(ta.ficha_pdf_titulo || 'FICHA DE PEDIDO: ANIMAL', id);
        const { doc, M } = ctx;

        const derivPdf = readAnimalDerivacionForPdf();
        if (derivPdf) {
            doc.setFont('helvetica', 'bold');
            doc.setFontSize(10);
            doc.setTextColor(13, 110, 253);
            doc.text(ta.derivacion_resumen_inst || 'Derivación en red', M, ctx.y);
            ctx.y += 6;
            const derivBody = [
                [ta.derivacion_inst_origen || 'Derivado de la institución', derivPdf.origen],
                [ta.derivacion_inst_actual || 'En gestión en', derivPdf.actual || '—'],
                [ta.derivacion_inst_ruta || 'Ruta institucional', derivPdf.ruta || '—'],
            ];
            if (derivPdf.depto) derivBody.push([tx.derivacion_depto_protocolo || 'Depto. protocolo', derivPdf.depto]);
            if (derivPdf.workflow && derivPdf.workflow !== '—') {
                derivBody.push([ta.derivacion_estado_workflow || 'Estado de derivación', derivPdf.workflow]);
            }
            if (derivPdf.enviadoPor) derivBody.push([tx.derivacion_enviado_por || 'Enviado por', derivPdf.enviadoPor]);
            pdfKvTable(ctx, derivBody, 52);
        }

        doc.setFont('helvetica', 'bold');
        doc.setFontSize(10);
        doc.setTextColor(0);
        doc.text(`${ta.col_investigador || 'Investigador'}: ${investigador}`, M, ctx.y);
        ctx.y += 5;
        doc.setFont('helvetica', 'normal');
        doc.setFontSize(9);
        doc.setTextColor(80);
        doc.text(`${ta.pdf_email || 'Email'}: ${email}   |   ${ta.pdf_cel || 'Cel'}: ${celular}   |   ID: ${pdfDash(row.IdInvestigador)}`, M, ctx.y);
        ctx.y += 6;
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(10);
        doc.setTextColor(0);
        doc.text(`${ta.col_estado || 'Estado'}: ${estado}`, M, ctx.y);
        ctx.y += 8;

        const cepaPesoRow = [ta.col_cepa || 'Cepa/Stock/Raza', cepa, ta.col_edad || 'Edad', edad];
        const extraRows = [
            [ta.pdf_tipo_pedido || 'Tipo de pedido', tipoPedido, ta.col_n_protocolo || 'N° Protocolo', protocolo],
            [ti.col_departamento || 'Departamento', depto, ti.col_organizacion || 'Organización', org],
            [ta.col_ambito || 'Ámbito', ambito, ta.pdf_revisado || 'Revisado por', revisado],
            [fa.especie || ta.col_especie || 'Especie', especie, fa.label_categoria || 'Categoría', categoria],
            cepaPesoRow,
            [ta.col_peso || 'Peso', peso, '', ''],
        ];
        if (razaLegacy && razaLegacy !== '---' && razaLegacy !== cepa) {
            extraRows[5] = [ta.col_peso || 'Peso', peso, ta.pdf_raza_legacy || 'Raza (legacy)', razaLegacy];
        }
        pdfKvTable(ctx, extraRows);

        doc.autoTable({
            startY: ctx.y,
            margin: { left: M, right: M },
            head: [[
                ta.pdf_machos || 'Machos',
                ta.pdf_hembras || 'Hembras',
                ta.pdf_indistintos || 'Indistintos',
                ta.pdf_total || 'TOTAL',
            ]],
            body: [[machos, hembras, indistintos, total]],
            headStyles: { fillColor: [26, 93, 59], textColor: [255, 255, 255], halign: 'center' },
            styles: { halign: 'center', fontSize: 10, fontStyle: 'bold' },
            theme: 'grid',
        });
        ctx.y = doc.lastAutoTable.finalY + 6;

        const precioRows = [
            [fa.precio_unitario_referencia || 'Precio unitario', `$${precioUnit}`, fa.precio_final || 'Precio final', `$${precioTotal}`],
            [ta.col_inicio || 'Fecha inicio', fInicio, ta.col_retiro || 'Fecha retiro', fRetiro],
        ];
        if (anest) {
            precioRows.push([ta.modal?.anestesicos_label || 'Anestésicos', anest, '', '']);
        }
        pdfKvTable(ctx, precioRows, 42);

        pdfNoteBlock(ctx, ta.pdf_acl_user || 'Aclaración del usuario', aclUser);
        pdfNoteBlock(ctx, ta.pdf_acl_admin || 'Aclaración administración', aclAdmin);
        pdfNoteBlock(ctx, ta.pdf_ultima_notif || 'Última notificación', lastNotify);

        doc.save(`GROBO_Pedido_Animal_${id}.pdf`);
    } catch (error) {
        console.error('Error al generar PDF:', error);
        window.Swal?.fire?.(g.error || 'Error', errPdf, 'error');
    }
};

/**
 * PROCESAR EXPORTACIÓN A EXCEL - GROBO
 */
window.processExcelExport = async () => {
    const start = document.getElementById('excel-start-date').value;
    const end = document.getElementById('excel-end-date').value;
    const nombreInst = (localStorage.getItem('NombreInst') || 'URBE').toUpperCase();

    if (!start || !end) {
        window.Swal.fire('Atención', 'Debe seleccionar un rango de fechas.', 'warning');
        return;
    }

    let data = [];
    try {
        if (window.Swal) {
            window.Swal.fire({ title: window.txt?.admin_animales?.exportando || 'Exportando…', didOpen: () => window.Swal.showLoading(), allowOutsideClick: false });
        }
        // Filtros e institución quedan fijos durante la descarga.
        const baseParams = buildAnimalesListQuery({ inicio_desde: start, inicio_hasta: end });
        baseParams.set('sort_key', 'idformA');
        baseParams.set('sort_dir', 'ASC');
        await eachPagedExportBatch({
            requestPage: ({ limit, offset }) => {
                const p = new URLSearchParams(baseParams);
                p.set('limit', String(limit));
                p.set('offset', String(offset));
                return API.request(`/animals/all?${p.toString()}`);
            },
            onBatch: batch => data.push(...batch),
        });
        if (window.Swal) window.Swal.close();
    } catch (e) {
        if (window.Swal) window.Swal.close();
        console.error(e);
        window.Swal.fire('Error', e?.message || 'No se pudo obtener datos para exportar.', 'error');
        return;
    }

    if (data.length === 0) {
        window.Swal.fire('Sin resultados', 'No hay registros en ese rango.', 'info');
        return;
    }

    // Encabezados con punto y coma
    const headers = ["ID", "Tipo", "Investigador", "Protocolo", "Especie", "Cepa/Stock/Raza", "Edad", "Peso", "Total", "Inicio", "Retiro", "Estado"];
    const csvRows = [headers.join(";")];

    data.forEach(a => {
        const cepaNueva = (a.CepaNombre || '').toString().trim();
        const cepaLegacy = (a.raza || '').toString().trim();
        const isValidCepaText = (v) => !!v && v !== '0' && v !== '-' && v.toLowerCase() !== 'null';
        const cepaDisplay = isValidCepaText(cepaNueva)
            ? cepaNueva
            : (isValidCepaText(cepaLegacy) ? `${cepaLegacy} (Cepa/Stock/Raza anterior)` : '-');
        const row = [
            a.idformA,
            a.TipoNombre,
            a.Investigador,
            a.NProtocolo || '---',
            a.CatEspecie || '---',
            cepaDisplay,
            a.Edad || '---',  // NUEVO
            a.Peso || '---',  // NUEVO
            a.CantAnimal,
            a.Inicio || '---',
            a.Retiro || '---',
            a.estado
        ];
        // Limpiar el texto para que no rompa las columnas
        csvRows.push(row.map(safeCsvCell).join(";"));
    });

    // Generación del archivo con nombre detallado
    downloadCsvRows(csvRows, `GROBO_${nombreInst}_Animales_${start}_al_${end}.csv`);
    
    const modalInstance = bootstrap.Modal.getInstance(document.getElementById('modal-excel-animal'));
    if (modalInstance) modalInstance.hide();
};

window.composeMsgToInvestigador = async (idInv, idformA) => {
    const id = parseInt(idInv, 10);
    const fid = parseInt(idformA, 10);
    if (!id || !fid) return;
    const tc = window.txt?.comunicacion || {};
    const pref = tc.msg_default_subject_prefix || '';
    const asunto = `${tc.msg_asunto || 'Asunto'} · ${pref} #${fid}`;
    await openMensajeriaCompose({
        destinatarioId: id,
        origenTipo: 'formulario',
        origenId: fid,
        origenEtiqueta: `Formulario #${fid}`,
        asunto,
        lockCategory: true
    });
};