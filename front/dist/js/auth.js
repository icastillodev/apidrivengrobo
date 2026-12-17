import { API } from './api.js?v=20260703';
import { extractInstitutionSlugFromPath } from './utils/instSlugFromPath.js';
import { getPreservableAppReturnHref } from './utils/loginReturnUrl.js';
import { setInstModulesSnapshot } from './modulesAccess.js';
import {
    snapshotGroboPersistentUiPrefs,
    restoreGroboPersistentUiPrefs,
} from './utils/groboPersistentUiPrefs.js';

const SESSION_KEYS = [
    'token', 
    'userLevel', 
    'userId', 
    'userName', 
    'userFull', 
    'userApe', 
    'instId', 
    'NombreInst'
];

const shouldShowFullName = (short, full) => {
    if (!full || full.trim() === "" || full.length < 4) return false;
    return full.toLowerCase().trim() !== short.toLowerCase().trim();
};

/** Alineado con AuthModel::normalizeForLogin (NBSP, colapso de espacios, minúsculas). */
const normalizeLoginUserInput = (raw) => {
    const s = String(raw ?? '').replace(/\u00A0/g, ' ').trim();
    if (!s) return '';
    return s.replace(/\s+/g, ' ').toLowerCase();
};

/** Mensajes de API de /login mapeados a i18n (window.txt.login). Usa `code` si viene en el JSON. */
const translateLoginApiMessage = (message, code) => {
    const t = window.txt?.login || {};
    const c = String(code ?? '').trim().toLowerCase().replace(/\s+/g, '_');
    const m = String(message ?? '').trim().toLowerCase().replace(/\s+/g, '_');
    const isUserMissing = c === 'usuario_no_en_institucion' || m === 'usuario_no_en_institucion'
        || c.includes('usuario_no_en_institucion') || m.includes('usuario_no_en_institucion');
    if (isUserMissing) {
        return t.err_usuario_no_institucion
            || 'No hay una cuenta con ese usuario en esta institución. Revise el enlace de la sede o el nombre de usuario.';
    }
    if (c === 'credenciales_incorrectas' || m === 'credenciales_incorrectas') {
        return t.err_credenciales || 'Credenciales incorrectas';
    }
    return (typeof message === 'string' && message.trim() !== '') ? message : 'Error desconocido';
};

let resetEntry = null;

export const Auth = {
    slug: null,
    tempRemember: false,
    resendTimer: null,
    twoFactorExpiryTimer: null,
    twoFactorRequestPending: false,
    TWO_FA_VALID_MS: 10 * 60 * 1000,

    getVal(key) {
        return sessionStorage.getItem(key) || localStorage.getItem(key);
    },

    getBasePath() {
        return (window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1') 
        ? '/URBE-API-DRIVEN/front/' : '/';
    },

    _parsePositiveInstId(raw) {
        const n = parseInt(String(raw ?? '').trim(), 10);
        return Number.isFinite(n) && n > 0 ? n : 0;
    },

    _instIdFromJwt() {
        try {
            const token = this.getVal('token');
            if (!token || !String(token).includes('.')) return 0;
            const b64 = String(token).split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
            const payload = JSON.parse(atob(b64));
            return this._parsePositiveInstId(payload?.instId);
        } catch (_) {
            return 0;
        }
    },

    /** Alinea sessionStorage/localStorage cuando validate-inst actualizó solo local o quedó residuo de superadmin. */
    syncInstitutionContext() {
        const globalNames = new Set(['sistema_global', 'sistema global', 'master', 'superadmin', 'panel maestro']);
        const isGlobalName = (name) => globalNames.has(String(name ?? '').trim().toLowerCase());

        const fromSession = this._parsePositiveInstId(sessionStorage.getItem('instId'));
        const fromLocal = this._parsePositiveInstId(localStorage.getItem('instId'));
        const fromJwt = this._instIdFromJwt();
        const winner = fromSession || fromLocal || fromJwt;

        if (winner > 0) {
            const sid = String(winner);
            sessionStorage.setItem('instId', sid);
            localStorage.setItem('instId', sid);

            const sessName = sessionStorage.getItem('NombreInst');
            const localName = localStorage.getItem('NombreInst');
            if (isGlobalName(sessName) && localName && !isGlobalName(localName)) {
                sessionStorage.setItem('NombreInst', localName);
            } else if (!sessName && localName) {
                sessionStorage.setItem('NombreInst', localName);
            } else if (sessName && !localName) {
                localStorage.setItem('NombreInst', sessName);
            }
        }
    },

    hydrateSession() {
        if (!sessionStorage.getItem('token') && !localStorage.getItem('token')) {
            const cookieToken = this.getCookie('token');
            if (cookieToken) {
                SESSION_KEYS.forEach(key => {
                    const val = this.getCookie(key);
                    if (val) {
                        sessionStorage.setItem(key, val);
                        if (key === 'instId' || key === 'NombreInst') {
                            localStorage.setItem(key, val);
                        }
                    }
                });
            }
        }
        this.syncInstitutionContext();
    },

async init(privateReset = null) {
        try {
            resetEntry = privateReset;
            this.hydrateSession();

            const path = window.location.pathname;

            // Si el servidor entrega index.html (login) pero la URL es /.../panel/pagina sin /paginas/,
            // Auth.init salía antes sin renderizar y quedaba "Validando...". Forzar HTML real.
            if (path.includes('/panel/') && !path.includes('/paginas/')) {
                const m = path.match(/\/panel\/([^/?]+)/);
                if (m) {
                    const page = String(m[1] || '').replace(/\.html$/i, '');
                    if (page) {
                        window.location.replace(`${this.getBasePath()}paginas/panel/${page}.html`);
                        return;
                    }
                }
            }
            
            // Ignorar validación de login en páginas bajo paginas/ y módulos que no usan este index
            if (path.includes('/paginas/') || path.includes('/admin/') || path.includes('/superadmin/') || path.includes('/formulario/') || path.includes('/construccion') ||path.includes('adm/login')  || path.includes('/qr/')) return;

            // SUPERADMIN
            if (path.includes('admingrobogecko') || path.includes('superadmin_login.html')) {
                this.slug = 'superadmin';
                localStorage.setItem('NombreInst', 'SISTEMA GLOBAL');
                this.autoRedirectIfLogged(1);
                this.updateElements({ 'inst-welcome': 'SISTEMA MAESTRO', 'inst-full-name': 'Panel de Gestión Multi-Sede' });
                this.renderLogin(); 
                return; 
            }

            // EXTRACCIÓN DEL SLUG (?inst=, /front/{slug}, con o sin barra final, etc.)
            let slugContext = extractInstitutionSlugFromPath(path, window.location.search);

            if (!slugContext) slugContext = localStorage.getItem('NombreInst');

            if (!slugContext && window.location.hostname.includes('urbe.')) {
                slugContext = 'urbe';
            }

            const forbiddenPaths = ['dist', 'assets', 'resources', 'paginas', 'front', 'api', 'core-backend-gem', 'panel', 'admin', 'superadmin'];
            const slugLower = String(slugContext || '').toLowerCase();
            if (!slugContext || forbiddenPaths.includes(slugLower)) {
                console.warn("⚠️ Sede no detectada en la URL:", path);
                this.showErrorState();
                return;
            }

            this.slug = slugLower;

            this.captureRedirectFromNextQuery();
            
            const storedToken = resetEntry ? null : this.getVal('token');
            const storedInstNorm = String(this.getVal('NombreInst') || '').trim().toLowerCase();
            const slugNorm = String(this.slug || '').trim().toLowerCase();

            // Si ya hay sesión, priorizar redirección directa a ?next= (enlaces de correo),
            // incluso si la sede actual no coincide (el destino se encargará de validar permisos).
            if (storedToken) {
                const redirectUrl = localStorage.getItem('redirectAfterLogin');
                if (redirectUrl && String(redirectUrl).length > 5 && redirectUrl !== window.location.href) {
                    localStorage.removeItem('redirectAfterLogin');
                    window.location.href = redirectUrl;
                    return;
                }
            }

            // REDIRECCIÓN SI YA ESTÁ LOGUEADO (misma sede; slug e NombreInst pueden diferir en mayúsculas)
            if (storedToken && storedInstNorm && slugNorm && storedInstNorm === slugNorm) {
                const role = parseInt(this.getVal('userLevel'));
                this.autoRedirectIfLogged(role);
                return;
            }

            this.showLoginFormWhileValidatePending();

            const res = await API.request(`/validate-inst/${this.slug}`);
            
            if (res && res.status === 'success') {
                const inst = res.data;
                
                localStorage.setItem('instId', inst.id);
                localStorage.setItem('NombreInst', this.slug);
                localStorage.setItem('instLogo', inst.Logo || '');
                localStorage.setItem('instLogoEnPdf', (inst.LogoEnPdf == 1 || inst.LogoEnPdf === '1') ? '1' : '0');
                localStorage.setItem('instUsuariosVenPrecios', (inst.UsuariosVenPreciosFacturacion == 1 || inst.UsuariosVenPreciosFacturacion === '1') ? '1' : '0');
                // Siempre ambos storages: getSession prioriza sessionStorage y antes solo se actualizaba sin token.
                sessionStorage.setItem('instId', String(inst.id));
                sessionStorage.setItem('NombreInst', this.slug);

                const cleanShortName = inst.nombre.replace(/APP\s+/i, '').toUpperCase();
                const displayName = shouldShowFullName(inst.nombre, inst.nombre_completo) ? inst.nombre_completo : cleanShortName;
                
                this.updateElements({
                    'inst-welcome': cleanShortName,
                    'inst-full-name': shouldShowFullName(inst.nombre, inst.nombre_completo) ? inst.nombre_completo : "",
                    'reg-inst-name': `REGISTRO: ${cleanShortName}`,
                    'reg-inst-description-name': displayName,
                    'logo-url': inst.Logo 
                });

                const regLink = document.getElementById('link-registro-dinamico');
                if (regLink) regLink.href = `paginas/registro.html?inst=${this.slug}`;
                const recLink = document.getElementById('link-recuperar-dinamico');
                if (recLink) recLink.href = `paginas/recuperar.html?inst=${this.slug}`;
                const btnVolver = document.getElementById('btn-volver-login');
                if (btnVolver) btnVolver.href = `${this.getBasePath()}${this.slug}`;
                const webLink = document.getElementById('inst-web-link');
                if (webLink && inst.web && inst.web.length > 5) {
                    const container = document.getElementById('web-link-container');
                    if(container) container.classList.remove('hidden');
                    webLink.href = inst.web;
                    webLink.innerHTML = `&#8617; regresar web ${cleanShortName}`;
                }

                this.renderLogin();
            } else {
                const detalle = res?.message ? String(res.message) : '';
                console.error("❌ Institución no válida o no encontrada en BD.", detalle || '(sin detalle API)');
                this.showErrorState();
            }
        } catch (e) { 
            console.error("Error crítico Auth Init:", e);
            this.showErrorState(); 
        }
    },
    /**
     * ?next= o ?redirect= URL absoluta mismo origen → redirectAfterLogin (post-login o ya logueado).
     */
    showLoginFormWhileValidatePending() {
        try {
            if (this.getVal('token')) return;
            const form = document.getElementById('login-form');
            const w = document.getElementById('inst-welcome');
            const tl = window.txt?.login?.cargando_sede || window.txt?.login?.validando || '…';
            if (w) {
                w.classList.remove('hidden');
                w.textContent = tl;
            }
            if (form) {
                form.classList.remove('hidden');
                const u = document.getElementById('username');
                const p = document.getElementById('password');
                const r = document.getElementById('remember-me');
                if (u) u.disabled = true;
                if (p) p.disabled = true;
                if (r) r.disabled = true;
                const sb = form.querySelector('button[type="submit"]');
                if (sb) sb.disabled = true;
            }
        } catch (e) {
            console.warn('showLoginFormWhileValidatePending', e);
        }
    },

    clearLoginFormDisabledState() {
        const form = document.getElementById('login-form');
        if (!form) return;
        ['username', 'password', 'remember-me'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) el.disabled = false;
        });
        const sb = form.querySelector('button[type="submit"]');
        if (sb) sb.disabled = false;
    },

    captureRedirectFromNextQuery() {
        try {
            const sp = new URLSearchParams(window.location.search || '');
            const next = sp.get('next') || sp.get('redirect');
            if (!next || next.length < 6) return;
            let u;
            try {
                u = new URL(next);
            } catch {
                return;
            }
            if (u.origin !== window.location.origin) return;
            const path = u.pathname.toLowerCase();
            if (path.includes('//') || next.includes('@')) return;
            localStorage.setItem('redirectAfterLogin', u.href);
            const clean = new URL(window.location.href);
            clean.searchParams.delete('next');
            clean.searchParams.delete('redirect');
            const q = clean.searchParams.toString();
            window.history.replaceState({}, '', clean.pathname + (q ? `?${q}` : '') + clean.hash);
        } catch (e) {
            console.warn('captureRedirectFromNextQuery', e);
        }
    },

    updateElements(map) {
        for (const [id, val] of Object.entries(map)) {
            if (id === 'logo-url') {
                const logoContainer = document.getElementById('logo-container');
                const logoImg = document.getElementById('inst-logo');
                const welcomeEl = document.getElementById('inst-welcome');
                if (val && val.length > 4 && logoContainer && logoImg) {
                    const basePath = this.getBasePath(); 
                    const src = val.includes('http') ? val : `${basePath}dist/multimedia/imagenes/logos/${val}`;
                    logoImg.src = src;
                    logoContainer.classList.remove('hidden');
                    if (welcomeEl) { welcomeEl.textContent = ''; welcomeEl.classList.add('hidden'); }
                } else {
                    if (logoContainer) logoContainer.classList.add('hidden');
                    if (welcomeEl) welcomeEl.classList.remove('hidden');
                }
                continue;
            }
            const el = document.getElementById(id);
            if (el) el.innerText = val;
        }
    },

    loginPayload() {
        const username = normalizeLoginUserInput(document.getElementById('username').value);
        const password = document.getElementById('password').value;
        const rawInstId = localStorage.getItem('instId') || sessionStorage.getItem('instId');
        const parsedInstId = rawInstId != null && rawInstId !== '' ? parseInt(String(rawInstId), 10) : 0;
        return {
            user: username,
            pass: password,
            instSlug: this.slug || localStorage.getItem('NombreInst'),
            ...(parsedInstId > 0 ? { instId: parsedInstId } : {}),
        };
    },

    async handleLogin(e) {
        e.preventDefault();
        const box = document.getElementById('msg-alert');
        if (box) box.classList.add('hidden');
        const remember = document.getElementById('remember-me')?.checked || false;

        window.Swal.fire({
            title: 'Iniciando Sesión',
            text: 'Verificando credenciales...',
            allowOutsideClick: false,
            didOpen: () => { window.Swal.showLoading(); }
        });

        try {
            const login = this.loginPayload();
            const res = await API.request('/login', 'POST', login);
            if (res?.status === 'reset_link_required' || res?.status === 'reset_required') {
                window.Swal.close();
                const { changeTemporaryPassword } = await import('./utils/passwordReset.js?v=20261216-reset3');
                const legacy = res.status === 'reset_required';
                const token = !legacy && resetEntry && login.user === normalizeLoginUserInput(resetEntry.username)
                    ? resetEntry.token : null;
                if (await changeTemporaryPassword(API, login, token, legacy)) resetEntry = null;
                return;
            }
            if (res?.code === 'reset_expired') {
                window.Swal.close();
                return window.Swal.fire({ icon: 'info', text: window.txt?.admin_usuarios?.reset_expired || res.message });
            }
            
            if (res?.status === 'success') {
                window.Swal.close();
                await this.completeLoginProcess(res, remember);

            } else if (res?.status === '2fa_required') {
                window.Swal.fire({
                    title: 'Verificación de Seguridad',
                    text: res.emailHint ? 'Código enviado a ' + res.emailHint + '.' : 'Código enviado al correo.',
                    icon: 'warning',
                    confirmButtonText: 'ENTENDIDO',
                    confirmButtonColor: '#1a5d3b'
                }).then(() => {
                    document.getElementById('temp-user-id').value = res.userId;
                    this.tempRemember = remember; 
                    const modal = document.getElementById('modal-2fa');
                    modal.classList.remove('hidden');
                    modal.classList.add('flex');
                    document.getElementById('code-2fa').focus();
                    document.getElementById('form-2fa').onsubmit = (ev) => this.handle2FA(ev);
                    this.start2FAExpiryTimer();
                    
                    const resendLink = document.getElementById('resend-link');
                    if(resendLink) resendLink.onclick = (ev) => { ev.preventDefault(); this.resendCode(res.userId); };
                });
            } else {
                window.Swal.close();
                if (box) {
                    // El contenedor suele llevar clase CSS `uppercase`; no duplicar toUpperCase() en JS.
                    box.innerText = translateLoginApiMessage(res?.message, res?.code);
                    box.classList.remove('hidden');
                }
            }
        } catch (err) { 
            window.Swal.close();
            console.error("Error en login:", err); 
        }
    },

    async resendCode(userId) {
        const pendingUser = document.getElementById('temp-user-id');
        if (this.twoFactorRequestPending || this.resendTimer || !pendingUser || pendingUser.value !== String(userId)) return;

        // Mismo login validado por el servidor. La contraseña no se guarda en sesión ni en localStorage.
        this.twoFactorRequestPending = true;
        const link = document.getElementById('resend-link');
        link?.setAttribute('aria-disabled', 'true');
        try {
            const payload = this.loginPayload();
            if (!payload.user || !payload.pass || !payload.instSlug) {
                this.reset2FAToLogin();
                await window.Swal.fire({ icon: 'info', title: 'Volvé a iniciar sesión para solicitar el código.' });
                return;
            }
            const res = await API.request('/login', 'POST', payload);
            if (pendingUser.value !== String(userId)) return;
            if (res?.status !== '2fa_required' || String(res.userId) !== String(userId)) {
                if (res?.code === '2fa_email_rate_limit') this.startResendTimer(180);
                const message = res?.status === 'success' || res?.status === '2fa_required'
                    ? 'Volvé a iniciar sesión para solicitar el código.'
                    : translateLoginApiMessage(res?.message, res?.code);
                await window.Swal.fire({ icon: 'error', title: 'No se pudo reenviar el código', text: message });
                return;
            }
            const input = document.getElementById('code-2fa');
            if (input) input.value = '';
            this.start2FAExpiryTimer();
            this.startResendTimer(180);
            window.Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: 'Código reenviado',
                text: res.emailHint || undefined,
                showConfirmButton: false,
                timer: 3000,
            });
            input?.focus();
        } catch (err) {
            if (pendingUser.value !== String(userId)) return;
            await window.Swal.fire({ icon: 'error', title: 'No se pudo reenviar el código', text: 'Intentá nuevamente en unos minutos.' });
        } finally {
            this.twoFactorRequestPending = false;
            link?.removeAttribute('aria-disabled');
        }
    },

    start2FAExpiryTimer() {
        if (this.twoFactorExpiryTimer) clearTimeout(this.twoFactorExpiryTimer);
        this.twoFactorExpiryTimer = setTimeout(() => {
            this.reset2FAToLogin({ expired: true });
        }, this.TWO_FA_VALID_MS);
    },

    reset2FAToLogin({ expired = false, invalid = false } = {}) {
        if (this.resendTimer) clearInterval(this.resendTimer);
        if (this.twoFactorExpiryTimer) clearTimeout(this.twoFactorExpiryTimer);
        this.resendTimer = null;
        this.twoFactorExpiryTimer = null;
        document.getElementById('resend-link')?.classList.remove('hidden');
        document.getElementById('resend-timer')?.classList.add('hidden');

        const modal = document.getElementById('modal-2fa');
        if (modal) {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }
        const loginForm = document.getElementById('login-form');
        if (loginForm) loginForm.classList.remove('hidden');
        const codeInput = document.getElementById('code-2fa');
        if (codeInput) codeInput.value = '';
        const tempUser = document.getElementById('temp-user-id');
        if (tempUser) tempUser.value = '';
        this.tempRemember = false;

        const t = window.txt?.login?.twofa || {};
        let title;
        let text;
        let icon = 'warning';

        if (expired) {
            title = t.codigo_expirado || 'El código venció';
            text = t.codigo_expirado_detalle
                || 'Pasaron más de 10 minutos. Volvé a iniciar sesión para recibir un código nuevo e ingresalo antes de que expire.';
            icon = 'info';
        } else if (invalid) {
            title = t.codigo_incorrecto || 'Código incorrecto';
            text = t.codigo_incorrecto_detalle
                || 'Revisá el código del correo e intentá de nuevo. Recordá que vence a los 10 minutos.';
            icon = 'error';
        } else {
            return;
        }

        window.Swal.fire({
            icon,
            title,
            text,
            confirmButtonText: t.entendido || 'Entendido',
            confirmButtonColor: '#1a5d3b',
        });
    },

    startResendTimer(seconds) {
        const link = document.getElementById('resend-link');
        const timerSpan = document.getElementById('resend-timer');
        let remaining = seconds;
        if (!link || !timerSpan) return;

        link.classList.add('hidden');
        timerSpan.classList.remove('hidden');
        if (this.resendTimer) clearInterval(this.resendTimer);

        timerSpan.innerText = 'Espera ' + Math.floor(remaining / 60) + ':' + String(remaining % 60).padStart(2, '0');
        this.resendTimer = setInterval(() => {
            remaining--;
            const m = Math.floor(remaining / 60);
            const s = remaining % 60;
            timerSpan.innerText = `Espera ${m}:${s < 10 ? '0' : ''}${s}`;
            if (remaining <= 0) {
                clearInterval(this.resendTimer);
                this.resendTimer = null;
                timerSpan.classList.add('hidden');
                link.classList.remove('hidden');
            }
        }, 1000);
    },

    async handle2FA(e) {
        e.preventDefault();
        if (this.twoFactorRequestPending) return;
        const userId = document.getElementById('temp-user-id').value;
        const code = document.getElementById('code-2fa').value;
        const instId = localStorage.getItem('instId') || sessionStorage.getItem('instId'); 

        this.twoFactorRequestPending = true;
        try {
            const res = await API.request('/verify-2fa', 'POST', { userId, code, instId });
            if (res?.status === 'success') {
                if (this.resendTimer) clearInterval(this.resendTimer);
                if (this.twoFactorExpiryTimer) clearTimeout(this.twoFactorExpiryTimer);
                await this.completeLoginProcess(res, this.tempRemember);
            } else {
                const apiCode = String(res?.code || '').toLowerCase();
                const expired = apiCode === '2fa_expired';
                if (expired) {
                    this.reset2FAToLogin({ expired: true });
                } else {
                    const codeInput = document.getElementById('code-2fa');
                    if (codeInput) {
                        codeInput.value = '';
                        codeInput.focus();
                    }
                    const t = window.txt?.login?.twofa || {};
                    window.Swal.fire({
                        toast: true,
                        position: 'top-end',
                        icon: 'error',
                        title: t.codigo_incorrecto || 'Código incorrecto',
                        text: t.codigo_incorrecto_corto || 'Revisá el código e intentá de nuevo.',
                        showConfirmButton: false,
                        timer: 4500,
                    });
                }
            }
        } catch (err) {
            console.error('Error verificando 2FA:', err);
            this.reset2FAToLogin({ expired: true });
        } finally {
            this.twoFactorRequestPending = false;
        }
    },

    completeLoginProcess: async function(res, remember) {
        const role = parseInt(res.role);

        const savedLang = localStorage.getItem('lang') || localStorage.getItem('idioma') || 'es';
        const savedLogo = localStorage.getItem('instLogo') || '';
        const uiPrefsSnap = snapshotGroboPersistentUiPrefs();
        const pendingRedirect = localStorage.getItem('redirectAfterLogin');

        localStorage.clear();
        sessionStorage.clear();
        this.clearAllCookies();
        if (savedLogo) localStorage.setItem('instLogo', savedLogo);
        restoreGroboPersistentUiPrefs(uiPrefsSnap);

        const sessionData = {
            token: res.token,
            userLevel: role,
            userId: res.userId,
            userName: res.userName,
            userFull: res.userFull || res.userName,
            userApe: res.userApe || '',
            instId: res.instId,
            NombreInst: this.slug || localStorage.getItem('NombreInst')
        };
        if (res.instLogo) localStorage.setItem('instLogo', res.instLogo);

        if (remember) {
            SESSION_KEYS.forEach(key => {
                if (sessionData[key] !== undefined) {
                    localStorage.setItem(key, sessionData[key]);
                }
            });
        } else {
            SESSION_KEYS.forEach(key => {
                if (sessionData[key] !== undefined) {
                    this.setCookie(key, sessionData[key], null);
                    sessionStorage.setItem(key, sessionData[key]);
                }
            });
            localStorage.setItem('instId', sessionData.instId);
            localStorage.setItem('NombreInst', sessionData.NombreInst);
        }

        if (res.modulos) {
            setInstModulesSnapshot(res.modulos);
        }

        localStorage.setItem('lang', savedLang);
        localStorage.setItem('idioma', savedLang);
        if (pendingRedirect && String(pendingRedirect).length > 5) {
            localStorage.setItem('redirectAfterLogin', pendingRedirect);
        }
        try {
            await API.request('/user/config/update', 'POST', { lang: savedLang });
        } catch (e) {
            console.warn("No se pudo guardar idioma en BD:", e);
        }

        this.autoRedirectIfLogged(role);
    },

autoRedirectIfLogged(role) {
        if (!this.getVal('token')) return;

        // 🚀 VOLVER AL QR (o cualquier URL guardada antes del login)
        const redirectUrl = localStorage.getItem('redirectAfterLogin');
        if (redirectUrl && redirectUrl.length > 5) {
            localStorage.removeItem('redirectAfterLogin');
            window.location.href = redirectUrl;
            return;
        }
        
        let basePath = '/';
        const isLocalhost = (window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1');
        
        if (isLocalhost) {
            basePath = `/URBE-API-DRIVEN/front/`;
            // Misma regla que getCorrectPath: HTML bajo paginas/ para no depender del rewrite nginx.
            if (role === 1) {
                if (this.slug === 'superadmin' || this.slug === 'master' || this.getVal('NombreInst') === 'SISTEMA GLOBAL') {
                    window.location.href = `${basePath}paginas/superadmin/dashboard.html`;
                } else {
                    window.location.href = `${basePath}paginas/admin/dashboard.html`;
                }
                return;
            }
            const goAdmin = (role === 2 || role === 4);
            window.location.href = goAdmin
                ? `${basePath}paginas/admin/dashboard.html`
                : `${basePath}paginas/panel/dashboard.html`;
            return;
        }

        if (role === 1) {
            if (this.slug === 'superadmin' || this.slug === 'master' || this.getVal('NombreInst') === 'SISTEMA GLOBAL') {
                window.location.href = `${basePath}superadmin/dashboard`;
            } else {
                window.location.href = `${basePath}admin/dashboard`;
            }
        } else {
            const goAdmin = (role === 2 || role === 4);
            const folder = goAdmin ? 'admin' : 'panel';
            window.location.href = `${basePath}${folder}/dashboard`;
        }
    },
    renderLogin() {
        this.clearLoginFormDisabledState();
        const form = document.getElementById('login-form');
        if (form) {
            form.classList.remove('hidden');
            form.onsubmit = (e) => this.handleLogin(e);
            if (resetEntry) {
                document.getElementById('username').value = resetEntry.username;
                document.getElementById('password').focus();
            }
        }
    },

    checkAccess(allowed, options = {}) {
        const { skipInstCheck = false } = options; // Para panel/perfil: no expulsar por sede nula
        this.hydrateSession();

        const token = this.getVal('token');
        const userLevel = parseInt(this.getVal('userLevel'), 10);
        
        // Forzamos a String para evitar que un null real se evalúe raro
        const inst = String(this.getVal('NombreInst') || '').trim().toLowerCase();
        const instId = String(this.getVal('instId') || '').trim().toLowerCase();
        const path = window.location.pathname.toLowerCase();
        
        // 1. BLOQUEO DE URL CORRUPTA (Si alguien escribe /null/ a mano en la barra)
        if (path.includes('/null/') || path.includes('/undefined/') || path.includes('/0/')) {
            console.error("Acceso bloqueado: URL corrupta detectada.");
            this.logout(true);
            return false;
        }

        if (!token || Number.isNaN(userLevel)) {
            console.warn("Acceso denegado: No hay sesión activa.");
            // Evitar slug vacío para no acabar en raíz; en perfil preferir reenviar a institución conocida
            const slugForRedirect = (skipInstCheck && inst) ? inst : (inst || 'urbe');
            this.redirectToLogin(slugForRedirect, undefined);
            return false;
        }

        // El SuperAdmin puede saltar la restricción de sede
        if (userLevel === 1) return true; 

        if (!allowed.includes(userLevel)) {
            console.error("Nivel insuficiente.");
            this.autoRedirectIfLogged(userLevel); 
            return false;
        }

        // 2. BLOQUEO DE VARIABLES FANTASMA (opcional: en perfil no expulsar por sede nula)
        if (!skipInstCheck) {
            const invalidValues = ['null', 'undefined', '0', '', 'superadmin', 'sistema global'];
            if (invalidValues.includes(inst) || invalidValues.includes(instId)) {
                console.error("Contexto inválido: Sede no asignada o nula.");
                this.logout(true);
                return false;
            }
        }

        return true; 
    },

    /**
     * @param {boolean} forceRoot
     * @param {string} [returnHrefTrasLogin] URL completa same-origin para ?next= (p. ej. enlace de correo con ?hilo=).
     */
    logout(forceRoot = false, returnHrefTrasLogin = undefined) {
        let slug = '';
        if (!forceRoot) {
            slug = this.getVal('NombreInst') || '';
            // Fallback: intentar obtener slug de la URL actual (ej. /urbe/admin/...)
            if (!slug || slug === 'null' || slug === 'undefined') {
                slug = extractInstitutionSlugFromPath(window.location.pathname, window.location.search);
            }
            if (!slug || slug === 'null' || slug === 'undefined') slug = 'urbe';
        }

        const nextExplicit = forceRoot ? '' : (
            typeof returnHrefTrasLogin === 'string' && returnHrefTrasLogin.trim() !== ''
                ? returnHrefTrasLogin.trim()
                : getPreservableAppReturnHref()
        );

        const uiPrefsSnap = snapshotGroboPersistentUiPrefs();
        localStorage.clear();
        sessionStorage.clear();
        this.clearAllCookies();
        restoreGroboPersistentUiPrefs(uiPrefsSnap);

        this.redirectToLogin(slug, forceRoot ? '' : nextExplicit);
    },

    /**
     * @param {string} slug
     * @param {string} [nextExplicit] URL absoluta mismo origen; cadena vacía = sin ?next=; undefined = usar pantalla actual si aplica.
     */
    redirectToLogin(slug, nextExplicit = undefined) {
        const basePath = this.getBasePath();
        const safeSlug = String(slug || '').toLowerCase().trim();

        // 1. CASO SUPERADMIN: Lo devolvemos a la ruta secreta de Nginx
        if (safeSlug === 'superadmin' || safeSlug === 'sistema global') {
            window.location.href = `${basePath}geckoadm/login`;
            return;
        }

        // 2. CASO BASURA/NULO: No mandar a la raíz (front) — usar slug por defecto para que no quede en blanco
        const invalidSlugs = ['null', 'undefined', '0', ''];
        const targetSlug = invalidSlugs.includes(safeSlug) ? 'urbe' : safeSlug;

        let cand = '';
        if (nextExplicit !== undefined) {
            cand = String(nextExplicit || '').trim();
        } else {
            cand = getPreservableAppReturnHref();
        }
        let nextQs = '';
        if (cand.length > 6) {
            try {
                const u = new URL(cand);
                if (u.origin === window.location.origin) {
                    nextQs = `?next=${encodeURIComponent(cand)}`;
                }
            } catch (_) {
                /* ignore */
            }
        }

        window.location.href = `${basePath}${targetSlug}/${nextQs}`;
    },

    showErrorState() {
        this.clearAllCookies(); 
        localStorage.removeItem('NombreInst');
        
        const err = document.getElementById('error-state');
        const cont = document.getElementById('auth-content');
        if (err) err.classList.remove('hidden');
        if (cont) cont.classList.add('hidden');
    },

    setCookie(name, value, days) {
        let expires = "";
        if (days) {
            const date = new Date();
            date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
            expires = "; expires=" + date.toUTCString();
        }
        const valEncoded = encodeURIComponent(value || "");
        document.cookie = name + "=" + valEncoded + expires + "; path=/; SameSite=Lax";
    },

    getCookie(name) {
        const nameEQ = name + "=";
        const ca = document.cookie.split(';');
        for(let i=0;i < ca.length;i++) {
            let c = ca[i];
            while (c.charAt(0)==' ') c = c.substring(1,c.length);
            if (c.indexOf(nameEQ) == 0) {
                return decodeURIComponent(c.substring(nameEQ.length,c.length));
            }
        }
        return null;
    },

    deleteCookie(name) {
        document.cookie = name + '=; Path=/; Expires=Thu, 01 Jan 1970 00:00:01 GMT;';
    },

    clearAllCookies() {
        SESSION_KEYS.forEach(k => this.deleteCookie(k));
    }
};
