import { resetUserPassword } from '../../utils/passwordReset.js?v=20261216-reset3';
import { API } from '../../api.js';
import { showLoader, hideLoader } from '../../components/LoaderComponent.js';
import { setTbodyLoadingSpinner, setTbodyMessageRow } from '../../utils/tableInlineLoading.js';

/** Filas de la página actual (servidor). */
let pageUsers = [];
let totalUsers = 0;
/** Término enviado al API en la última carga (coincide con el cuadro de búsqueda al pulsar Buscar). */
let currentSearch = '';
/** True si la última petición `/superadmin/usuarios` falló (mostrar fila error). */
let usuariosLoadError = false;
let currentPage = 1;
const rowsPerPage = 15;
let modalUser;
let modalDeleteFull;
let deletePreviewUserId = null;
let deletePreviewData = null;
/** UsrA al abrir el modal en edición (cuentas legadas con espacios). */
let modalOriginalUsrA = '';

function escHtmlUsr(s) {
    if (s == null) return '';
    return String(s)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function getRolesMap() {
    const t = window.txt?.superadmin_usuarios_global;
    if (t) return { 2: t.rol_superadmin, 3: t.rol_investigador, 4: t.rol_administrador, 5: t.rol_tecnico, 6: t.rol_laboratorio };
    return { 2: 'Superadmin', 3: 'Investigador', 4: 'Admin', 5: 'Técnico', 6: 'Laboratorio' };
}

export async function initSuperUsuarios() {
    modalUser = new bootstrap.Modal(document.getElementById('modal-user'));
    modalDeleteFull = new bootstrap.Modal(document.getElementById('modal-delete-full'));
    showLoader();
    try {
        await cargarSedes();
        await cargarUsuarios({ inline: false });
    } finally {
        hideLoader();
    }
    poblarSelectRoles();

    const runSearch = async () => {
        currentSearch = (document.getElementById('search-input')?.value || '').trim();
        currentPage = 1;
        await cargarUsuarios({ inline: true });
    };
    document.getElementById('btn-search').onclick = () => runSearch();
    const searchInput = document.getElementById('search-input');
    if (searchInput) {
        searchInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                runSearch();
            }
        });
    }
    document.getElementById('btn-excel').onclick = exportToExcel;

    document.getElementById('btn-eliminacion-total').onclick = abrirModalEliminacionTotal;
    document.getElementById('btn-confirm-delete-full').onclick = confirmarEliminacionTotal;
}

// --- CARGA DE DATOS ---

async function cargarSedes() {
    const res = await API.request('/superadmin/instituciones');
    if (res.status === 'success') {
        const select = document.getElementById('IdInstitucion');
        select.innerHTML = res.data.map(i => `<option value="${i.IdInstitucion}">${i.NombreInst}</option>`).join('');
    }
}

async function cargarUsuarios({ inline = false } = {}) {
    const tbody = document.getElementById('table-body');
    const t = window.txt?.superadmin_usuarios_global || {};
    if (inline && tbody) {
        usuariosLoadError = false;
        setTbodyLoadingSpinner(tbody, {
            colspan: 5,
            spinnerTone: 'primary',
            message: t.tabla_cargando || window.txt?.generales?.msg_cargando || '…',
        });
    }
    try {
        const limit = rowsPerPage;
        const offset = (currentPage - 1) * rowsPerPage;
        const q = encodeURIComponent(currentSearch);
        const res = await API.request(`/superadmin/usuarios?limit=${limit}&offset=${offset}&q=${q}`);
        usuariosLoadError = false;
        if (res.status === 'success') {
            pageUsers = Array.isArray(res.data) ? res.data : [];
            totalUsers = typeof res.total === 'number' ? res.total : pageUsers.length;
            const totalPages = Math.max(1, Math.ceil(totalUsers / rowsPerPage));
            if (totalUsers > 0 && currentPage > totalPages) {
                currentPage = totalPages;
                await cargarUsuarios({ inline });
                return;
            }
            renderTable();
        } else {
            usuariosLoadError = true;
            pageUsers = [];
            totalUsers = 0;
            renderTable();
        }
    } catch (e) {
        console.error(e);
        usuariosLoadError = true;
        pageUsers = [];
        totalUsers = 0;
        renderTable();
    }
}

function poblarSelectRoles() {
    const rolesMap = getRolesMap();
    const select = document.getElementById('IdTipoUsrA');
    const soloRoles = { 2: rolesMap[2], 4: rolesMap[4] };
    select.innerHTML = Object.entries(soloRoles).map(([id, nombre]) => `<option value="${id}">${nombre}</option>`).join('');
}

// --- RENDERIZADO Y BÚSQUEDA ---

function renderTable() {
    const tbody = document.getElementById('table-body');
    const t = window.txt?.superadmin_usuarios_global || {};
    if (!tbody) return;

    if (usuariosLoadError) {
        setTbodyMessageRow(tbody, {
            colspan: 5,
            variant: 'danger',
            message: t.error_cargar_lista || window.txt?.generales?.error || 'Error',
        });
        document.getElementById('pagination').innerHTML = '';
        return;
    }

    const rolesMap = getRolesMap();
    const pageData = pageUsers;

    if (pageData.length === 0) {
        const msg =
            totalUsers === 0 ? t.tabla_sin_filas || '' : t.sin_resultados_filtro || '';
        setTbodyMessageRow(tbody, { colspan: 5, variant: 'muted', message: msg || '—' });
        renderPagination(totalUsers);
        return;
    }

    tbody.innerHTML = pageData.map(u => `
        <tr onclick="abrirModalEditar(${u.IdUsrA})" class="cursor-pointer border-b hover:bg-gray-50">
            <td class="px-3 py-2">#${u.IdUsrA}</td>
            <td class="px-3 py-2 fw-bold text-success">${u.NombreInst || '---'}</td>
            <td class="px-3 py-2">${u.ApellidoA || ''}, ${u.NombreA || ''}</td>
            <td class="px-3 py-2">
                <div class="fw-bold" style="font-size: 11px;">${u.UsrA || '---'}</div>
                <div class="text-muted" style="font-size: 10px;">${u.EmailA || '---'}</div>
            </td>
            <td class="text-center">
                <span class="badge bg-light text-dark border" style="font-size: 10px;">
                    ${rolesMap[u.IdTipoUsrA] || 'S/R'}
                </span>
            </td>
        </tr>
    `).join('');

    renderPagination(totalUsers);
}

function renderPagination(totalRows) {
    const pagination = document.getElementById('pagination');
    const tPag = window.txt?.superadmin_usuarios_global || {};
    const totalPages = Math.ceil(totalRows / rowsPerPage);
    pagination.innerHTML = '';
    if (totalPages <= 1) return;

    const createBtn = (label, targetPage, isDisabled, isActive = false) => {
        const li = document.createElement('li');
        li.className = `page-item ${isDisabled ? 'disabled' : ''} ${isActive ? 'active' : ''}`;
        const a = document.createElement('a');
        a.className = 'page-link shadow-none';
        a.href = '#';
        a.textContent = label;
        a.addEventListener('click', (e) => {
            e.preventDefault();
            if (!isDisabled) {
                currentPage = targetPage;
                cargarUsuarios({ inline: true });
            }
        });
        li.appendChild(a);
        return li;
    };

    const addEllipsis = () => {
        const li = document.createElement('li');
        li.className = 'page-item disabled';
        li.innerHTML = '<span class="page-link border-0">...</span>';
        pagination.appendChild(li);
    };

    pagination.appendChild(createBtn(tPag.pag_anterior || 'Anterior', currentPage - 1, currentPage === 1));
    pagination.appendChild(createBtn(1, 1, false, currentPage === 1));

    let start = Math.max(2, currentPage - 2);
    let end = Math.min(totalPages - 1, currentPage + 2);

    if (start > 2) addEllipsis();
    for (let i = start; i <= end; i++) pagination.appendChild(createBtn(i, i, false, i === currentPage));
    if (end < totalPages - 1) addEllipsis();

    pagination.appendChild(createBtn(totalPages, totalPages, false, currentPage === totalPages));
    pagination.appendChild(createBtn(tPag.pag_siguiente || 'Siguiente', currentPage + 1, currentPage === totalPages));
}

// --- ACCIONES MODAL ---

window.abrirModalCrear = () => {
    modalOriginalUsrA = '';
    document.getElementById('form-user').reset();
    document.getElementById('IdUsrA').value = "";
    document.getElementById('hint-pass').classList.remove('d-none');
    document.getElementById('btn-reset').style.display = "none";
    document.getElementById('btn-eliminacion-total').style.display = 'none';
    modalUser.show();
};

window.abrirModalEditar = (id) => {
    const u = pageUsers.find(user => user.IdUsrA == id);
    if (!u) return;

    modalOriginalUsrA = u.UsrA || '';
    // Asignamos el nombre de usuario al campo del modal
    document.getElementById('UsrA').value = u.UsrA || "";
    
    document.getElementById('IdUsrA').value = u.IdUsrA;
    document.getElementById('NombreA').value = u.NombreA || "";
    document.getElementById('ApellidoA').value = u.ApellidoA || "";
    document.getElementById('EmailA').value = u.EmailA || "";
    document.getElementById('IdInstitucion').value = u.IdInstitucion;
    document.getElementById('IdTipoUsrA').value = parseInt(u.IdTipoUsrA);
    document.getElementById('confirmado').value = u.confirmado;
    document.getElementById('hint-pass').classList.add('d-none');
    document.getElementById('btn-reset').style.display = Number(u.IdTipoUsrA) === 1 ? 'none' : 'block';
    const btnDel = document.getElementById('btn-eliminacion-total');
    btnDel.style.display = id ? 'inline-block' : 'none';
    modalUser.show();
};

window.guardarUsuario = async () => {
    const t = window.txt?.superadmin_usuarios_global || {};
    const userInput = document.getElementById('UsrA');

    if (userInput.classList.contains('is-invalid')) {
        return (window.mostrarNotificacion || alert)(t.save_error_username || 'Corrija el nombre de usuario antes de guardar.');
    }

    const id = document.getElementById('IdUsrA').value;
    const raw = (userInput.value || '').trim();
    if (/\s/.test(raw)) {
        if (!id) {
            return (window.mostrarNotificacion || alert)(t.usuario_sin_espacios || 'No se permiten espacios en el nombre de usuario.');
        }
        if (raw.toLowerCase() !== (modalOriginalUsrA || '').trim().toLowerCase()) {
            return (window.mostrarNotificacion || alert)(t.usuario_sin_espacios || 'No se permiten espacios en el nombre de usuario.');
        }
    }
    const usrNorm = raw.toLowerCase();
    userInput.value = usrNorm;
    const data = {
        UsrA: usrNorm,
        NombreA: document.getElementById('NombreA').value,
        ApellidoA: document.getElementById('ApellidoA').value,
        EmailA: document.getElementById('EmailA').value,
        IdInstitucion: document.getElementById('IdInstitucion').value,
        IdTipoUsrA: document.getElementById('IdTipoUsrA').value,
        confirmado: document.getElementById('confirmado').value,
        Clave: null // El backend genera una clave aleatoria; el titular define la suya por correo.
    };

    const endpoint = id ? `/superadmin/usuarios/update?id=${id}` : '/superadmin/usuarios/create';
    const res = await API.request(endpoint, 'POST', data);
    if (res.status === 'success') {
        modalUser.hide();
        await cargarUsuarios({ inline: true });
        (window.mostrarNotificacion || alert)(id ? "Datos actualizados" : (res.message || "Cuenta creada. Se enviará un enlace para elegir la contraseña."));
    } else {
        let msg = res.message || 'Error';
        if (msg === 'username_duplicate_institution') {
            msg = t.user_taken_same_inst || msg;
        } else if (msg === 'username_invalid') {
            msg = t.username_invalid || msg;
        } else if (msg === 'usuario_sin_espacios') {
            msg = t.usuario_sin_espacios || msg;
        }
        (window.mostrarNotificacion || alert)(msg);
    }
};

window.resetPassword = async () => {
    const id = Number(document.getElementById('IdUsrA').value);
    const user = pageUsers.find(u => Number(u.IdUsrA) === id);
    return resetUserPassword(API, '/superadmin/usuarios/reset-pass', user && {
        id, username: user.UsrA, email: String(user.EmailA ?? '').trim()
    });
};

async function exportToExcel() {
    const t = window.txt?.superadmin_usuarios_global || {};
    const rolesMap = getRolesMap();
    showLoader();
    try {
        const q = encodeURIComponent(currentSearch);
        const res = await API.request(`/superadmin/usuarios?limit=0&offset=0&q=${q}`);
        if (res.status !== 'success' || !Array.isArray(res.data) || res.data.length === 0) {
            (window.mostrarNotificacion || alert)(t.excel_empty || 'Sin datos.');
            return;
        }
        const ws = XLSX.utils.json_to_sheet(res.data.map(u => ({
            ID: u.IdUsrA,
            Institución: u.NombreInst,
            Apellido: u.ApellidoA,
            Nombre: u.NombreA,
            Email: u.EmailA,
            Rol: rolesMap[u.IdTipoUsrA]
        })));
        const wb = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(wb, ws, 'Usuarios_Global');
        XLSX.writeFile(wb, 'Reporte_Gecko_Personal.xlsx');
    } catch (e) {
        console.error(e);
        (window.mostrarNotificacion || alert)(t.error_cargar_lista || 'Error');
    } finally {
        hideLoader();
    }
}

async function abrirModalEliminacionTotal() {
    const id = document.getElementById('IdUsrA').value;
    if (!id) return;
    const t = window.txt?.superadmin_usuarios_global;
    try {
        const res = await API.request(`/superadmin/usuarios/delete-preview?id=${id}`);
        if (res.status !== 'success' || !res.data) {
            (window.mostrarNotificacion || alert)(res.message || (t?.delete_error ?? 'Error'));
            return;
        }
        deletePreviewUserId = id;
        deletePreviewData = res.data;
        const listEl = document.getElementById('delete-preview-list');
        listEl.innerHTML = '';
        const items = [
            [t?.delete_modal_usuario ?? 'Usuario', res.data.usuario + ' (' + (res.data.nombre || res.data.usuario) + ')'],
            [t?.delete_modal_institucion ?? 'Institución', res.data.institucion],
            [t?.delete_modal_protocolos ?? 'Protocolos', res.data.protocolos],
            [t?.delete_modal_formularios ?? 'Formularios', res.data.formularios],
            [t?.delete_modal_alojamientos ?? 'Alojamientos', res.data.alojamientos]
        ];
        items.forEach(([label, value]) => {
            const li = document.createElement('li');
            li.className = 'list-group-item d-flex justify-content-between small';
            li.innerHTML = '<span class="text-muted">' + label + '</span><span class="fw-bold">' + value + '</span>';
            listEl.appendChild(li);
        });
        const pl = res.data.protocolos_list || [];
        const fl = res.data.formularios_list || [];
        const al = res.data.alojamientos_list || [];
        if (pl.length > 0) {
            const sec = document.createElement('li');
            sec.className = 'list-group-item small fw-bold text-danger bg-light';
            sec.textContent = (t?.delete_modal_list_protocolos ?? 'Protocolos que se eliminarán:');
            listEl.appendChild(sec);
            pl.forEach(function(p) {
                const li = document.createElement('li');
                li.className = 'list-group-item small ps-4';
                li.textContent = (p.nprotA || '') + ' — ' + (p.tituloA || '');
                listEl.appendChild(li);
            });
        }
        if (fl.length > 0) {
            const sec = document.createElement('li');
            sec.className = 'list-group-item small fw-bold text-danger bg-light';
            sec.textContent = (t?.delete_modal_list_formularios ?? 'Formularios que se eliminarán:');
            listEl.appendChild(sec);
            fl.forEach(function(f) {
                const li = document.createElement('li');
                li.className = 'list-group-item small ps-4';
                li.textContent = '#' + (f.idformA || '') + ' ' + (f.tipo_nombre || f.tipoA || '') + (f.categoria ? ' (' + f.categoria + ')' : '') + (f.nprot ? ' — Protocolo ' + f.nprot : '');
                listEl.appendChild(li);
            });
        }
        if (al.length > 0) {
            const sec = document.createElement('li');
            sec.className = 'list-group-item small fw-bold text-danger bg-light';
            sec.textContent = (t?.delete_modal_list_alojamientos ?? 'Alojamientos que se eliminarán:');
            listEl.appendChild(sec);
            al.slice(0, 100).forEach(function(a) {
                const li = document.createElement('li');
                li.className = 'list-group-item small ps-4';
                li.textContent = 'Historia ' + (a.historia || '') + (a.idprotA ? ' (Protocolo ' + a.idprotA + ')' : '');
                listEl.appendChild(li);
            });
            if (al.length > 100) {
                const more = document.createElement('li');
                more.className = 'list-group-item small ps-4 text-muted';
                more.textContent = '... y ' + (al.length - 100) + ' más.';
                listEl.appendChild(more);
            }
        }
        document.getElementById('delete-password').value = '';
        document.getElementById('delete-code').value = '';
        const codeSentEl = document.getElementById('delete-code-sent');
        if (res.data.code_sent) {
            codeSentEl.textContent = t?.delete_code_sent ?? 'Código enviado a tu correo.';
            codeSentEl.classList.remove('d-none');
        } else {
            codeSentEl.classList.add('d-none');
        }
        modalUser.hide();
        modalDeleteFull.show();
    } catch (e) {
        (window.mostrarNotificacion || alert)(t?.delete_error ?? 'Error');
        console.error(e);
    }
}

async function confirmarEliminacionTotal() {
    if (!deletePreviewUserId || !deletePreviewData) return;
    const password = document.getElementById('delete-password').value.trim();
    const code = document.getElementById('delete-code').value.trim();
    const t = window.txt?.superadmin_usuarios_global;
    if (!password || !code) {
        (window.mostrarNotificacion || alert)(t?.delete_modal_password ?? 'Ingresa contraseña y código.');
        return;
    }
    const btn = document.getElementById('btn-confirm-delete-full');
    btn.disabled = true;
    try {
        const res = await API.request('/superadmin/usuarios/delete-full', 'POST', {
            id: parseInt(deletePreviewUserId, 10),
            password,
            code
        });
        if (res.status === 'success') {
            modalDeleteFull.hide();
            deletePreviewUserId = null;
            deletePreviewData = null;
            await cargarUsuarios({ inline: true });
            (window.mostrarNotificacion || alert)(t?.delete_success ?? res.message);
        } else {
            (window.mostrarNotificacion || alert)(res.message || (t?.delete_error ?? 'Error'));
        }
    } catch (e) {
        (window.mostrarNotificacion || alert)(e?.message || (t?.delete_error ?? 'Error'));
        console.error(e);
    } finally {
        btn.disabled = false;
    }
}

let debounceTimer;

document.getElementById('UsrA').addEventListener('input', function() {
    const t = window.txt?.superadmin_usuarios_global || {};
    const lower = (this.value || '').toLowerCase();
    if (this.value !== lower) {
        this.value = lower;
    }
    const username = this.value;
    const feedback = document.getElementById('user-feedback');
    const icon = document.getElementById('user-status-icon');
    const input = this;

    clearTimeout(debounceTimer);
    feedback.innerText = '';
    input.classList.remove('is-invalid', 'is-valid');
    icon.classList.add('d-none');

    if (username.trim().length < 3) return;

    const instId = document.getElementById('IdInstitucion').value;
    if (!instId) {
        feedback.innerText = t.institution_required_validation || 'Seleccione una institución.';
        feedback.className = 'form-text smaller fw-bold mt-1 text-warning';
        return;
    }

    icon.classList.remove('d-none');

    debounceTimer = setTimeout(async () => {
        try {
            const currentId = document.getElementById('IdUsrA').value;
            const res = await API.request(
                `/superadmin/usuarios/check-username?user=${encodeURIComponent(username)}&exclude=${encodeURIComponent(currentId || '')}&instId=${encodeURIComponent(instId)}`
            );

            icon.classList.add('d-none');

            if (res.message === 'username_invalid') {
                input.classList.add('is-invalid');
                feedback.innerText = '❌ ' + (t.username_invalid || 'Formato inválido');
                feedback.className = 'form-text smaller fw-bold mt-1 text-danger';
                return;
            }
            if (res.message === 'usuario_sin_espacios') {
                input.classList.add('is-invalid');
                feedback.innerText = '❌ ' + (t.usuario_sin_espacios || 'No se permiten espacios en el usuario.');
                feedback.className = 'form-text smaller fw-bold mt-1 text-danger';
                return;
            }
            if (res.available) {
                input.classList.add('is-valid');
                feedback.innerText = '✅ ' + (t.user_available || 'Disponible');
                feedback.className = 'form-text smaller fw-bold mt-1 text-success';
            } else {
                input.classList.add('is-invalid');
                feedback.innerText = '❌ ' + (t.user_taken_same_inst || 'Ya está en uso en esa institución');
                feedback.className = 'form-text smaller fw-bold mt-1 text-danger';
            }
        } catch (err) {
            icon.classList.add('d-none');
            console.error('Error en validación en vivo', err);
        }
    }, 400);
});

document.getElementById('IdInstitucion').addEventListener('change', () => {
    const input = document.getElementById('UsrA');
    const feedback = document.getElementById('user-feedback');
    input.classList.remove('is-invalid', 'is-valid');
    if (feedback) feedback.innerText = '';
});