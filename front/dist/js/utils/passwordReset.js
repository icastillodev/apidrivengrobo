// El correo guardado y la cuenta confirmada deben coincidir con lo que muestra la ficha.
let busy = false;

async function labels() {
    if (window.txt?.admin_usuarios?.reset_copy) return window.txt.admin_usuarios;
    const { es } = await import('./i18n/es.js?v=20261216-reset3');
    return es.admin_usuarios;
}

function line(parent, tag, text, classes = '') {
    const el = document.createElement(tag);
    el.className = classes;
    el.textContent = text;
    parent.append(el);
    return el;
}

export async function resetUserPassword(api, endpoint, account) {
    if (busy) return;
    busy = true;
    try {
        const t = await labels();
        const swal = window.Swal.mixin({
            target: document.querySelector('#modal-user.show') || document.body,
            confirmButtonColor: '#176344', confirmButtonText: t.reset_close,
            cancelButtonText: t.reset_cancel, heightAuto: false,
            allowOutsideClick: false, keydownListenerCapture: true
        });
        if (!account) return await swal.fire({ icon: 'error', titleText: t.reset_denied, text: t.reset_no_change });
        const { id, username, email } = account;
        const description = document.createElement('div');
        line(description, 'strong', username + ' · #' + id, 'd-block text-break mb-2');
        line(description, 'p', t.reset_explain, 'small mb-3');
        const contact = line(description, 'label', '', 'd-flex gap-2 text-start rounded p-3 bg-light align-items-center');
        const notify = document.createElement('input');
        notify.type = 'checkbox';
        notify.className = 'form-check-input flex-shrink-0 mt-0';
        notify.disabled = !email;
        contact.append(notify);
        const caption = line(contact, 'span', email ? t.reset_send : t.reset_missing, 'small');
        if (email) line(caption, 'strong', email, 'd-block text-break');
        const choice = await swal.fire({
            titleText: t.reset_confirm, html: description, showCancelButton: true,
            confirmButtonText: t.btn_resetear_clave, focusCancel: true,
            preConfirm: () => ({ sendEmail: notify.checked })
        });
        if (!choice.isConfirmed) return;
        swal.fire({ titleText: t.reset_working, allowEscapeKey: false, showConfirmButton: false,
            didOpen: () => window.Swal.showLoading() });
        let res;
        try {
            res = await api.request(endpoint + '?id=' + encodeURIComponent(id), 'POST', {
                action: 'private_link', username, email, sendEmail: choice.value.sendEmail
            });
        } catch { res = null; }
        if (res?.reset === false) {
            const why = res.code === 'forbidden' ? t.reset_denied : t.reset_reload;
            return await swal.fire({ icon: 'error', titleText: t.reset_no_change, text: why });
        }
        if (res?.status !== 'success' || res.reset !== true || Number(res.userId) !== Number(id)
            || !res.temporaryPassword || (!res.emailSent && !res.resetUrl)) {
            return await swal.fire({ icon: 'warning', titleText: t.reset_unknown, text: t.reset_check });
        }
        const result = document.createElement('div');
        line(result, 'strong', username + ' · #' + id, 'd-block text-break mb-3');
        const box = line(result, 'div', '', 'rounded border bg-light py-3 mb-3');
        line(box, 'div', t.reset_temp, 'small');
        line(box, 'strong', res.temporaryPassword, 'd-block fs-3 font-monospace user-select-all');
        if (!res.emailSent) {
            const copy = line(box, 'button', t.reset_copy, 'btn btn-outline-success mt-3');
            copy.type = 'button';
            copy.addEventListener('click', async () => {
                try {
                    await navigator.clipboard.writeText(res.resetUrl);
                    copy.textContent = t.reset_copied;
                } catch {
                    // Navegadores sin acceso al portapapeles o con permiso denegado.
                    const field = line(box, 'textarea', '', 'form-control mt-2');
                    field.readOnly = true;
                    field.setAttribute('aria-label', t.reset_copy);
                    field.value = res.resetUrl;
                    copy.hidden = true;
                    field.focus();
                    field.select();
                }
            });
        }
        const trouble = !res.emailSent && res.delivery !== 'skipped';
        const sent = { skipped: t.reset_skipped, failed: t.reset_failed, invalid: t.reset_missing, limited: t.reset_limited };
        line(result, 'p', res.emailSent ? t.reset_sent + ' ' + email : sent[res.delivery] || t.reset_failed,
            'fw-bold text-break mb-2 ' + (trouble ? 'text-danger' : 'text-success'));
        line(result, 'p', res.emailSent ? t.reset_share_pass : t.reset_share_both, 'small mb-2');
        line(result, 'small', t.reset_until + ' ' + new Date(res.expiresAt * 1000).toLocaleTimeString([], {
            hour: '2-digit', minute: '2-digit'
        }), 'text-muted');
        await swal.fire({ icon: trouble ? 'warning' : 'success', titleText: t.reset_ok, html: result, allowEscapeKey: false });
    } finally {
        busy = false;
    }
}

// Solo las solicitudes emitidas antes de este cambio usan el campo de código.
export async function changeTemporaryPassword(api, login, token, legacy = false) {
    const t = await labels();
    if (!legacy && !token) {
        await window.Swal.fire({ icon: 'info', titleText: t.reset_open, text: t.reset_need_link });
        return false;
    }
    const fields = document.createElement('div');
    line(fields, 'p', t.reset_instructions);
    function input(label, type, autocomplete) {
        const wrap = line(fields, 'label', label);
        wrap.style.display = 'block';
        wrap.style.textAlign = 'left';
        const control = line(wrap, 'input', '', 'grobo-reset-input');
        control.type = type;
        control.autocomplete = autocomplete;
        control.style.cssText = 'display:block;width:100%;margin:4px 0 14px;box-sizing:border-box;border:1px solid #adb5bd;border-radius:6px;padding:10px;background:#fff;color:#172d24;font-size:16px';
        return control;
    }
    const code = legacy ? input(t.reset_code, 'text', 'one-time-code') : null;
    const password = input(t.reset_new, 'password', 'new-password');
    const repeat = input(t.reset_repeat, 'password', 'new-password');
    const swal = window.Swal;
    const choice = await swal.fire({
        titleText: t.reset_choose, html: fields, confirmButtonText: t.reset_save,
        showCancelButton: true, cancelButtonText: t.reset_cancel, showLoaderOnConfirm: true,
        allowOutsideClick: false, allowEscapeKey: () => !swal.isLoading(), confirmButtonColor: '#176344',
        didOpen: () => (code || password).focus(),
        preConfirm: async () => {
            const pin = code?.value.trim().toUpperCase();
            const value = password.value;
            if (legacy && !/^[A-F0-9]{12}$/.test(pin)) return swal.showValidationMessage(t.reset_invalid);
            if (value !== repeat.value) return swal.showValidationMessage(t.reset_mismatch);
            if (value.trim().length < 8 || new TextEncoder().encode(value).length > 72
                || value.trim() === login.pass || value.trim().toUpperCase() === pin) {
                return swal.showValidationMessage(t.reset_weak);
            }
            const res = await api.request('/login', 'POST', {
                ...login, temporaryChange: legacy ? { code: pin, newPassword: value } : { token, newPassword: value }
            });
            if (res?.status === 'reset_complete') return true;
            const errors = { reset_expired: t.reset_expired, reset_weak: t.reset_weak, reset_invalid: legacy ? t.reset_invalid : t.reset_bad_link };
            return swal.showValidationMessage(res?.http_status === 429 ? t.reset_limit : errors[res?.code] || t.reset_check);
        }
    });
    if (code) code.value = '';
    password.value = repeat.value = '';
    const field = document.getElementById('password');
    if (field) field.value = '';
    if (choice.isConfirmed) await swal.fire({ icon: 'success', titleText: t.reset_updated, text: t.reset_login });
    field?.focus();
    return choice.isConfirmed;
}
