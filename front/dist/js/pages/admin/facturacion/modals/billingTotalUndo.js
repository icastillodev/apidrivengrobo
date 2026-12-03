import { formatBillingMoney, getBillingLocale } from '../billingLocale.js';

const COPY = {
    es: {
        undo: 'Deshacer', before: 'Antes', after: 'Ahora', automatic: 'Cálculo automático',
        unset: 'Sin total guardado', unavailable: 'Ya no se puede deshacer este cambio. Volvé a revisar el total.',
        large: 'No se guardó el cambio porque no se pudo conservar el total anterior.',
        error: 'No se pudo guardar el total.', restored: 'Se recuperó el total anterior.',
        save: 'Guardar total', saved: 'Total guardado', draft: 'Importe sin guardar. Apretá Guardar total para aplicar el cambio.',
    },
    en: {
        undo: 'Undo', before: 'Before', after: 'Now', automatic: 'Automatic calculation',
        unset: 'No saved total', unavailable: 'This change can no longer be undone. Check the current total.',
        large: 'The change was not saved because the previous total could not be recorded.',
        error: 'Could not save the total.', restored: 'The previous total was restored.',
        save: 'Save total', saved: 'Total saved', draft: 'Unsaved amount. Select Save total to apply the change.',
    },
    pt: {
        undo: 'Desfazer', before: 'Antes', after: 'Agora', automatic: 'Cálculo automático',
        unset: 'Sem total salvo', unavailable: 'Não é mais possível desfazer esta alteração. Confira o total atual.',
        large: 'A alteração não foi salva porque não foi possível registrar o total anterior.',
        error: 'Não foi possível salvar o total.', restored: 'O total anterior foi restaurado.',
        save: 'Salvar total', saved: 'Total salvo', draft: 'Valor não salvo. Selecione Salvar total para aplicar a alteração.',
    },
};

const TARGETS = {
    ALOJ: ['update-alojamiento-precio', 'historia'],
    ANIMAL: ['update-animal', 'id'],
    REACTIVO: ['update-reactive', 'id'],
    INSUMO: ['update-insumo', 'id'],
};

export const totalUndoCopy = () => COPY[getBillingLocale().slice(0, 2)] || COPY.es;

export function billingTotalTarget(kind, id) {
    if (!Object.hasOwn(TARGETS, kind) || !Number.isSafeInteger(Number(id)) || Number(id) < 1) return null;
    const [route, key] = TARGETS[kind];
    return { endpoint: '/billing/' + route, record: { [key]: Number(id) } };
}

function priceLabel(data, copy) {
    if (data?.mode === 'fixed' && Number.isFinite(Number(data.total))) {
        return '$ ' + formatBillingMoney(data.total);
    }
    return data?.mode === 'automatic' ? copy.automatic : copy.unset;
}

export function renderBillingTotalUndo(change, kind, id) {
    const ref = Number(change?.change_id);
    if (!Number.isSafeInteger(ref) || ref < 1 || !billingTotalTarget(kind, id)) return '';
    const copy = totalUndoCopy();
    return `
        <div data-billing-total-undo class="mt-2 small d-flex align-items-center flex-wrap gap-2">
            <span class="text-muted">${copy.before} ${priceLabel(change.before, copy)} · ${copy.after} ${priceLabel(change.after, copy)}</span>
            <button type="button" class="btn btn-outline-secondary btn-sm"
                    data-total-undo-kind="${kind}" data-total-undo-id="${Number(id)}" data-total-undo-change="${ref}">
                <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${copy.undo}
            </button>
        </div>`;
}
/** Only the explicit save button may submit a pending edit. */
export function billingTotalInputAttrs(total, mode = '') {
    return `data-billing-total-orig="${Number(total).toFixed(2)}" step="0.01" min="0" inputmode="decimal"${mode ? ' ' + mode : ''}`;
}

export function renderBillingTotalSave(kind, id, inputId) {
    if (!billingTotalTarget(kind, id)) return '';
    const { save } = totalUndoCopy();
    return `<button class="btn btn-primary" type="button" disabled
            data-total-save-kind="${kind}" data-total-save-id="${Number(id)}" data-total-save-input="${inputId}">
        <i class="bi bi-check-lg me-1" aria-hidden="true"></i>${save}
    </button>`;
}

export function renderBillingTotalDraftHint(inputId) {
    return `<p class="small text-muted mt-2 mb-0 d-none" aria-live="polite"
        id="${inputId}-draft">${totalUndoCopy().draft}</p>`;
}
