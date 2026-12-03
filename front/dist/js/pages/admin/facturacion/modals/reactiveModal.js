/**
 * MODAL: Edición Fina de Reactivos
 * Ubicación: js/pages/admin/facturacion/Modals/reactivos/reactiveModal.js
 */
import { API } from '../../../../api.js';
import { hideLoader, showLoader } from '../../../../components/LoaderComponent.js';
import { formatBillingMoney, billingPdfFormularioIdDisplay, billingPdfMarcaExentoLarga } from '../billingLocale.js';
import { renderBillingTotalUndo } from './billingTotalUndo.js?v=20261203-undo';

export const openReactiveModal = async (idformA) => {
    try {
        showLoader();
        // 1. Pedimos el detalle del reactivo
        const res = await API.request(`/billing/detail-reactive/${idformA}`);
        
        const t = window.txt?.facturacion?.billing_modal || {};
        const g = window.txt?.generales || {};
        if (res.status !== 'success') {
            hideLoader();
            return Swal.fire(g.error || 'Error', t.err_reactivo || 'No se pudo cargar el detalle del reactivo', 'error');
        }

        const d = res.data;
        hideLoader();

        const tituloIdRea = billingPdfFormularioIdDisplay({ ...d, id: d.idformA ?? idformA }, { style: 'plain', marcaExento: billingPdfMarcaExentoLarga() });

        // Saldo / totales: el API ya fusiona facturación derivada (misma institución) en totalpago, total_calculado y saldoInv.
        const total = parseFloat(d.total_calculado || 0);
        const pagado = parseFloat(d.totalpago || 0);
        const saldo = parseFloat(d.saldoInv || 0);
        const debe = Math.max(0, total - pagado);

        const derRea = d.es_facturacion_derivada === true || d.es_facturacion_derivada == 1 || d.es_facturacion_derivada === '1';
        const blockTotalRea = !!d.solo_lectura || (d.is_exento == 1) || derRea;
        const hintAutoSaveRea = String(t.hint_total_auto_save || '').replace(/"/g, '&quot;');
        const hintGuardarBtnRea = String(t.hint_guardar_total_btn || '').replace(/"/g, '&quot;');
        const totalInputAttrsRea = blockTotalRea
            ? 'readonly disabled step="0.01" min="0" inputmode="decimal"'
            : `data-billing-total-orig="${total.toFixed(2)}" step="0.01" min="0" inputmode="decimal" onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}" onblur="window.billingPersistTotalBlur('REACTIVO',${idformA},'mdl-rea-total')" title="${hintAutoSaveRea}"`;

        // --- LÓGICA DE BADGES ---
        let badgeEstado = d.is_exento == 1 ? `<span class="badge bg-info text-dark shadow-sm">${t.badge_exento || 'EXENTO'}</span>` :
                          (debe <= 0 ? `<span class="badge bg-success shadow-sm">${t.badge_pago_completo || 'PAGO COMPLETO'}</span>` :
                          (pagado > 0 ? `<span class="badge bg-warning text-dark shadow-sm">${t.badge_pago_parcial || 'PAGO PARCIAL'}</span>` :
                          `<span class="badge bg-danger shadow-sm">${t.badge_sin_pagar || 'SIN PAGAR'}</span>`));

        const pcRaw = d.protocolo_con_cirugia;
        const pc = (pcRaw === null || pcRaw === undefined || pcRaw === '') ? null : Number(pcRaw);
        let anestBadge = '';
        if (pc === null || Number.isNaN(pc)) {
            anestBadge = `<span class="badge bg-secondary">${t.rea_proceso_anest_nd || 'Sin dato'}</span>`;
        } else if (pc === 1) {
            anestBadge = `<span class="badge bg-success">${t.rea_proceso_anest_si || 'Sí'}</span>`;
        } else {
            anestBadge = `<span class="badge bg-light text-muted border">${t.rea_proceso_anest_no || 'No'}</span>`;
        }
        const anestBlock = `
                                    <div class="col-12 mt-1">
                                        <label class="small fw-bold text-muted uppercase">${t.lbl_proceso_anestesico || 'Proceso anestésico (protocolo)'}</label>
                                        <div class="d-flex flex-wrap align-items-center gap-2">
                                            ${anestBadge}
                                        </div>
                                        <p class="small text-muted mb-0 mt-1">${t.rea_proceso_anest_help || ''}</p>
                                    </div>`;

        const html = `
        <div class="modal fade" id="modalReactivo" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-centered">
                <div class="modal-content border-0 shadow-lg" style="border-radius: 12px;">
                    
                    <div class="modal-header bg-dark text-white py-3">
                        <div class="d-flex align-items-center w-100 justify-content-between pe-4">
                            <h5 class="modal-title fw-bold"><i class="bi bi-vial me-2 text-info"></i>${(t.titulo_reactivo_tpl || 'REACTIVO {id}').replace(/\{id\}/g, tituloIdRea)}</h5>
                            <div class="text-end">
                                <small class="text-white-50 d-block fw-bold uppercase" style="font-size: 10px;">${t.lbl_saldo_disp_titular || 'Saldo Disponible Titular:'}</small>
                                <span class="badge bg-success fs-5" id="mdl-rea-saldo-txt">$ ${formatBillingMoney(saldo)}</span>
                                <input type="hidden" id="mdl-rea-saldo-val" value="${saldo}">
                            </div>
                        </div>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="${g.aria_cerrar_dialogo || 'Close'}"></button>
                    </div>

                    <div class="modal-body p-4 bg-light">
                        <div class="row">
                            <div class="col-lg-7 border-end pe-4">
                                <div class="mb-3">${badgeEstado}</div>
                                
                                <h6 class="text-info fw-bold border-bottom pb-2 mb-3 uppercase" style="font-size: 11px;">${t.sec_prot_inv || 'Información del Protocolo e Investigador'}</h6>
                                <div class="row g-3 mb-4">
                                    <div class="col-12">
                                        <label class="small fw-bold text-muted uppercase">${t.lbl_inv_titular_pagador || 'Investigador Titular (Pagador)'}</label>
                                        <div class="form-control-plaintext border-bottom fw-bold text-primary">${d.titular_nombre || t.na || 'N/A'}</div>
                                    </div>
                                    <div class="col-12">
                                        <label class="small fw-bold text-muted uppercase">${t.lbl_protocolo_aprobado || 'Protocolo Aprobado'}</label>
                                        <div class="form-control-plaintext border-bottom small">${d.protocolo_info || t.na || 'N/A'}</div>
                                    </div>
                                    ${anestBlock}
                                </div>

                                <h6 class="text-success fw-bold border-bottom pb-2 mb-3 uppercase" style="font-size: 11px;">${t.sec_det_bio || 'Detalles del Insumo Biológico'}</h6>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="small fw-bold text-muted uppercase">${t.lbl_reactivo || 'Reactivo'}</label>
                                        <div class="form-control-plaintext border-bottom fw-bold">${d.nombre_reactivo || t.na || 'N/A'}</div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="small fw-bold text-muted uppercase">${(t.lbl_cant_present_tpl || 'Cant. ({pres} {um})').replace(/\{pres\}/g, String(d.presentacion_reactivo || 0)).replace(/\{um\}/g, String(d.unidad_medida || 0))}</label>
                                        <div class="form-control-plaintext border-bottom">${d.cantidad_organos || 0}</div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="small fw-bold text-muted uppercase">${t.lbl_animales || 'Animales'}</label>
                                        <div class="form-control-plaintext border-bottom">${d.animales_usados || 0}</div>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="small fw-bold text-muted uppercase">${t.lbl_retiro || 'Retiro'}</label>
                                        <div class="form-control-plaintext border-bottom text-danger fw-bold">${d.fecha_fin || '-'}</div>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="small fw-bold text-muted uppercase">${t.lbl_inicio || 'Inicio'}</label>
                                        <div class="form-control-plaintext border-bottom text-danger fw-bold">${d.fecha_inicio || '-'}</div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-lg-5 ps-lg-4">
                                <h6 class="text-primary fw-bold border-bottom pb-2 mb-3 uppercase" style="font-size: 11px;">${t.sec_control_fin || 'Control Financiero'}</h6>
                                
                                <div class="p-3 bg-white border rounded shadow-sm mb-4">
                                    <label class="fw-bold small text-warning-emphasis uppercase" style="font-size: 10px;">${t.lbl_nota_admin || 'Nota Administrativa'}</label>
                                    <p class="mb-0 mt-1 small text-muted">${d.nota_admin}</p>
                                </div>

                                <div class="p-3 bg-white border rounded shadow-sm mb-4">
                                    <label class="form-label fw-bold text-primary small uppercase">${t.lbl_costo_total || 'Costo Total'}</label>
                                    <div class="input-group">
                                        <span class="input-group-text">$</span>
                                        <input type="number" id="mdl-rea-total" class="form-control fw-bold text-primary fs-4" value="${total.toFixed(2)}" ${totalInputAttrsRea}>
                                        <button class="btn btn-primary" type="button" ${blockTotalRea ? 'disabled' : ''} onclick="window.toggleEditTotalRea(${idformA})" title="${hintGuardarBtnRea}"><i class="bi bi-pencil-fill"></i></button>
                                    </div>
                                    ${blockTotalRea ? '' : renderBillingTotalUndo(d.total_undo, 'REACTIVO', idformA)}
                                </div>

                                <div class="p-3 border rounded bg-white shadow-sm">
                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <span class="fw-bold text-muted small uppercase">${t.lbl_pagado_uc || 'PAGADO:'}</span>
                                        <span class="fs-3 fw-bold text-success" id="mdl-rea-pagado-txt">$ ${formatBillingMoney(pagado)}</span>
                                        <input type="hidden" id="mdl-rea-pagado-val" value="${pagado}">
                                        <input type="hidden" id="mdl-rea-exento" value="${(d.is_exento === true || d.is_exento == 1) ? '1' : '0'}">
                                    </div>
                                    <div class="input-group">
                                        <input type="number" id="mdl-rea-monto-accion" class="form-control" placeholder="${t.ph_monto || 'Monto...'}">
                                        <button class="btn btn-success fw-bold px-3" onclick="window.ajustarPagoRea('PAGAR', ${idformA})">${t.btn_pagar || 'PAGAR'}</button>
                                        <button class="btn btn-danger fw-bold px-3" onclick="window.ajustarPagoRea('QUITAR', ${idformA})">${t.btn_quitar || 'QUITAR'}</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="modal-footer bg-white border-top-0 d-flex justify-content-between p-4">
                        <button class="btn btn-outline-danger btn-sm px-4 fw-bold" onclick="window.descargarFichaReaPDF(${idformA})">
                            <i class="bi bi-file-pdf me-2"></i>PDF
                        </button>
                        <button class="btn btn-secondary btn-sm px-4 fw-bold" data-bs-dismiss="modal">${t.btn_cerrar || 'CERRAR'}</button>
                    </div>
                </div>
            </div>
        </div>`;

        window.renderAndShowModal(html, 'modalReactivo');

    } catch (e) { 
        console.error("Error en ReactiveModal:", e); 
        hideLoader(); 
    }
};