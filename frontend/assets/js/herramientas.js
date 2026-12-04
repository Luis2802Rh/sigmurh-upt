/**
 * Herramientas and Préstamos Module Logic
 */

var esc = (v) => {
    if (v === null || v === undefined) return '';
    return String(v)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
};

// Categorías por defecto de herramientas (fallback local si la API no responde o la tabla está vacía)
window.HERRAMIENTAS_CATEGORIAS_DEFECTO = [
    { id_categoria_herramienta: 1, nombre: 'Neumática' },
    { id_categoria_herramienta: 2, nombre: 'Hidráulica' },
    { id_categoria_herramienta: 3, nombre: 'Eléctrica' },
    { id_categoria_herramienta: 4, nombre: 'Manual' },
    { id_categoria_herramienta: 5, nombre: 'Especializada' },
    { id_categoria_herramienta: 6, nombre: 'Llaves' },
    { id_categoria_herramienta: 7, nombre: 'Dados' },
    { id_categoria_herramienta: 8, nombre: 'Pinzas' },
    { id_categoria_herramienta: 9, nombre: 'Desarmadores' },
    { id_categoria_herramienta: 10, nombre: 'Brocas' },
    { id_categoria_herramienta: 11, nombre: 'Equipo eléctrico' },
    { id_categoria_herramienta: 12, nombre: 'Oficina y Administración' }
];

function obtenerCategoriasHerramientas(datosApi) {
    if (Array.isArray(datosApi) && datosApi.length > 0) return datosApi;
    return window.HERRAMIENTAS_CATEGORIAS_DEFECTO || [];
}

// Helper para actualizar tarjeta de vista previa de foto
function updateToolPhotoUI(prefix, fileOrUrl) {
    const imgEl = document.getElementById(`${prefix}_foto_preview_img`);
    const placeholderEl = document.getElementById(`${prefix}_foto_preview_placeholder`);
    const removeBtn = document.getElementById(`btn_${prefix}_foto_remove`);

    if (fileOrUrl) {
        if (typeof fileOrUrl === 'string') {
            if (imgEl) { imgEl.src = fileOrUrl; imgEl.classList.remove('d-none'); }
            if (placeholderEl) { placeholderEl.classList.add('d-none'); }
            if (removeBtn) { removeBtn.classList.remove('d-none'); }
        } else {
            const reader = new FileReader();
            reader.onload = (e) => {
                if (imgEl) { imgEl.src = e.target.result; imgEl.classList.remove('d-none'); }
                if (placeholderEl) { placeholderEl.classList.add('d-none'); }
                if (removeBtn) { removeBtn.classList.remove('d-none'); }
            };
            reader.readAsDataURL(fileOrUrl);
        }
    } else {
        if (imgEl) { imgEl.src = ''; imgEl.classList.add('d-none'); }
        if (placeholderEl) { placeholderEl.classList.remove('d-none'); }
        if (removeBtn) { removeBtn.classList.remove('d-none'); }
    }
}

document.addEventListener('DOMContentLoaded', () => {
    Auth.checkRoleAccess(['administrador_sistema', 'administrador', 'mecanico']);
    
    // Logout binding
    const btnLogout = document.getElementById('btnLogout');
    if (btnLogout) {
        btnLogout.addEventListener('click', (e) => {
            e.preventDefault();
            Auth.logout();
        });
    }

    // Search input listener for Historial removed

    // Initial load only if we are on the herramientas inventory page
    const isHerramientasPage = document.getElementById('herramientasList') !== null;
    if (isHerramientasPage) {
        loadHerramientas();
        loadPrestamos();
        loadCategoriesDropdown();
        
        // Handle auto-opening Add Modal from Unidades redirect
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.get('action') === 'new_herramienta') {
            setTimeout(() => {
                const unidadId = urlParams.get('unidad_id');
                if (typeof openAddHerramientaModal === 'function') {
                    openAddHerramientaModal('asignar_a_unidad', unidadId, 'Unidad seleccionada');
                }
            }, 500); // Slight delay for UI components to be ready
        }
    }

    // Search input listener for Loans
    const searchInputPrestamos = document.getElementById('searchInputPrestamos');
    if (searchInputPrestamos) {
        searchInputPrestamos.addEventListener('keyup', () => {
            const query = searchInputPrestamos.value.trim().toLowerCase();
            searchPrestamosLocal(query);
        });
    }

    // Search input listener with debounce (Herramientas)
    const searchInput = document.getElementById('searchInput');
    if (searchInput) {
        searchInput.addEventListener('input', UI.debounce(() => {
            loadHerramientas();
        }, 300));
    }

    // Advanced Filters Panel Toggle
    const toggleFiltersBtn = document.getElementById('toggleFiltersBtn');
    const advancedFiltersPanel = document.getElementById('advancedFiltersPanel');
    if (toggleFiltersBtn && advancedFiltersPanel) {
        toggleFiltersBtn.addEventListener('click', () => {
            advancedFiltersPanel.classList.toggle('d-none');
        });
    }

    // Filter Listeners
    window.currentCategoriaFiltro = 'todas';
    window.currentEstadoFiltro = 'todas';

    const filterCategoria = document.getElementById('filterCategoria');
    if (filterCategoria) {
        filterCategoria.addEventListener('change', (e) => {
            window.currentCategoriaFiltro = e.target.value;
            loadHerramientas();
        });
    }

    const filterEstado = document.getElementById('filterEstado');
    if (filterEstado) {
        filterEstado.addEventListener('change', (e) => {
            window.currentEstadoFiltro = e.target.value;
            loadHerramientas();
        });
    }

    // Bind forms safely
    const addForm = document.getElementById('addHerramientaForm');
    if (addForm) addForm.addEventListener('submit', handleAddHerramienta);

    const editForm = document.getElementById('editHerramientaForm');
    if (editForm) editForm.addEventListener('submit', handleEditHerramienta);

    const prestarForm = document.getElementById('prestarForm');
    if (prestarForm) prestarForm.addEventListener('submit', handlePrestar);

    const devolverForm = document.getElementById('devolverForm');
    if (devolverForm) devolverForm.addEventListener('submit', handleDevolver);

    const recuperarForm = document.getElementById('recuperarForm');
    if (recuperarForm) recuperarForm.addEventListener('submit', handleRecuperar);

    const canastaForm = document.getElementById('canastaForm');
    if (canastaForm) canastaForm.addEventListener('submit', handleCanastaSubmit);
    actualizarUIBadgesCanasta();
    actualizarUIBadgesDevolucion();

    // Photo selection bindings (Quick Employee Loan)
    const btnPEmpFotoCamera = document.getElementById('btn_p_emp_foto_camera');
    const btnPEmpFotoGallery = document.getElementById('btn_p_emp_foto_gallery');
    const btnPEmpFotoRemove = document.getElementById('btn_p_emp_foto_remove');

    const handlePEmpPhoto = async (action) => {
        try {
            if (typeof ImageManager === 'undefined') return;
            const croppedFile = action === 'camera' 
                ? await ImageManager.takePhoto() 
                : await ImageManager.selectFromGallery();
            window.selectedPEmpFotoFile = croppedFile;
            updatePEmpPhotoUI(croppedFile);
        } catch (err) {
            console.warn(err);
        }
    };

    if (btnPEmpFotoCamera) btnPEmpFotoCamera.addEventListener('click', () => handlePEmpPhoto('camera'));
    if (btnPEmpFotoGallery) btnPEmpFotoGallery.addEventListener('click', () => handlePEmpPhoto('gallery'));
    if (btnPEmpFotoRemove) {
        btnPEmpFotoRemove.addEventListener('click', () => {
            window.selectedPEmpFotoFile = null;
            updatePEmpPhotoUI(null);
        });
    }

    // Photo selection bindings (Add Tool)
    const btnHFotoCamera = document.getElementById('btn_h_foto_camera');
    const btnHFotoGallery = document.getElementById('btn_h_foto_gallery');
    const btnHFotoRemove = document.getElementById('btn_h_foto_remove');

    const handleAddToolPhoto = async (action) => {
        try {
            const croppedFile = action === 'camera' 
                ? await ImageManager.takePhoto() 
                : await ImageManager.selectFromGallery();
            window.selectedAddFotoFile = croppedFile;
            updateToolPhotoUI('h', croppedFile);
        } catch (err) {
            console.warn(err);
        }
    };

    if (btnHFotoCamera) btnHFotoCamera.addEventListener('click', () => handleAddToolPhoto('camera'));
    if (btnHFotoGallery) btnHFotoGallery.addEventListener('click', () => handleAddToolPhoto('gallery'));

    if (btnHFotoRemove) {
        btnHFotoRemove.addEventListener('click', () => {
            window.selectedAddFotoFile = null;
            updateToolPhotoUI('h', null);
        });
    }

    // Photo selection bindings (Edit Tool)
    const btnEditHFotoCamera = document.getElementById('btn_edit_h_foto_camera');
    const btnEditHFotoGallery = document.getElementById('btn_edit_h_foto_gallery');
    const btnEditHFotoRemove = document.getElementById('btn_edit_h_foto_remove');

    const handleEditToolPhoto = async (action) => {
        try {
            const croppedFile = action === 'camera' 
                ? await ImageManager.takePhoto() 
                : await ImageManager.selectFromGallery();
            window.selectedEditFotoFile = croppedFile;
            window.userRequestedRemoveEditFoto = false;
            updateToolPhotoUI('edit_h', croppedFile);
        } catch (err) {
            console.warn(err);
        }
    };

    if (btnEditHFotoCamera) btnEditHFotoCamera.addEventListener('click', () => handleEditToolPhoto('camera'));
    if (btnEditHFotoGallery) btnEditHFotoGallery.addEventListener('click', () => handleEditToolPhoto('gallery'));

    if (btnEditHFotoRemove) {
        btnEditHFotoRemove.addEventListener('click', () => {
            window.selectedEditFotoFile = null;
            window.userRequestedRemoveEditFoto = true;
            updateToolPhotoUI('edit_h', null);
        });
    }

    const params = new URLSearchParams(window.location.search);
    if (params.get('tab') === 'prestamos') {
        switchTab('prestamos');
    }

    applyNotificationDeepLinkHerramientas();
});

function applyNotificationDeepLinkHerramientas() {
    const urlParams = new URLSearchParams(window.location.search);
    const id = parseInt(urlParams.get('id') || '', 10);
    const action = urlParams.get('action');

    if (!id) return;

    setTimeout(async () => {
        try {
            if (action === 'edit' && typeof openEditHerramientaModal === 'function') {
                await openEditHerramientaModal(id);
            } else if (typeof openToolDetailModal === 'function') {
                await openToolDetailModal(id);
            }
        } catch (e) {
            console.error('Error cargando detalle de herramienta desde enlace de alerta:', e);
        }
    }, 400);
}

async function loadCategoriesDropdown() {
    const select = document.getElementById('filterCategoria');
    if (!select) return;

    try {
        const response = await API.get('/categorias/listar_herramientas.php');
        const categories = obtenerCategoriasHerramientas(response && response.data);
        categories.sort((a, b) => String(a.nombre || '').localeCompare(String(b.nombre || '')));

        select.innerHTML = '<option value="todas">Todas las categorías</option>';

        const localEscape = (s) => {
            if (s == null) return '';
            const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
            return String(s).replace(/[&<>"']/g, (ch) => map[ch]);
        };

        categories.forEach(cat => {
            const id = cat.id_categoria_herramienta || cat.id;
            const option = document.createElement('option');
            option.value = String(id);
            option.textContent = localEscape(cat.nombre);
            select.appendChild(option);
        });
    } catch (e) {
        console.error('Error loading categories dropdown:', e);
    }
}

// --- Tab Logic ---
function switchTab(tabId) {
    // Buttons
    document.querySelectorAll('.nav-pills .nav-link').forEach(btn => btn.classList.remove('active'));
    const activeBtn = document.querySelector(`.nav-pills button[onclick="switchTab('${tabId}')"]`);
    if (activeBtn) activeBtn.classList.add('active');
    
    // Content
    document.querySelectorAll('.tab-content').forEach(content => content.classList.remove('active'));
    document.getElementById(`tab-${tabId}`).classList.add('active');

    // Reload data if needed
    if (tabId === 'inventario') loadHerramientas();
    if (tabId === 'prestamos') loadPrestamos();
}

window.updateUnidadesSelectedCounter = function(containerId) {
    let counterId = 'h_unidades_selected_counter';
    if (containerId === 'edit_h_unidades_checkboxes_container') {
        counterId = 'edit_h_unidades_selected_counter';
    }
    const container = document.getElementById(containerId);
    const counterEl = document.getElementById(counterId);
    if (container && counterEl) {
        const checked = container.querySelectorAll('.unit-assignment-checkbox:checked').length;
        counterEl.textContent = `${checked} unidad${checked === 1 ? '' : 'es'} seleccionada${checked === 1 ? '' : 's'}`;
    }
};

window.updateMecanicosSelectedCounter = function(containerId = 'h_mecanicos_checkboxes_container') {
    let counterId = 'h_mecanicos_selected_counter';
    let chipsId = 'h_mecanicos_selected_chips';
    if (containerId === 'edit_h_mecanicos_checkboxes_container') {
        counterId = 'edit_h_mecanicos_selected_counter';
        chipsId = 'edit_h_mecanicos_selected_chips';
    }
    const container = document.getElementById(containerId);
    const counterEl = document.getElementById(counterId);
    if (container && counterEl) {
        const checked = container.querySelectorAll('.mechanic-assignment-checkbox:checked').length;
        counterEl.textContent = `${checked} seleccionado${checked === 1 ? '' : 's'}`;
    }
    if (typeof window.updateMecanicosSelectedChips === 'function') {
        window.updateMecanicosSelectedChips(containerId, chipsId);
    }
};

window.updateEmpleadosSelectedCounter = function(containerId = 'h_empleados_checkboxes_container') {
    let counterId = 'h_empleados_selected_counter';
    let chipsId = 'h_empleados_selected_chips';
    if (containerId === 'edit_h_empleados_checkboxes_container') {
        counterId = 'edit_h_empleados_selected_counter';
        chipsId = 'edit_h_empleados_selected_chips';
    }
    const container = document.getElementById(containerId);
    const counterEl = document.getElementById(counterId);
    if (container && counterEl) {
        const checked = container.querySelectorAll('.employee-assignment-checkbox:checked').length;
        counterEl.textContent = `${checked} seleccionado${checked === 1 ? '' : 's'}`;
    }
    if (typeof window.updateEmpleadosSelectedChips === 'function') {
        window.updateEmpleadosSelectedChips(containerId, chipsId);
    }
};

window.filterMecanicosCheckboxes = function(query) {
    const q = (query || '').toLowerCase().trim();
    const container = document.getElementById('h_mecanicos_checkboxes_container');
    if (!container) return;
    const labels = container.querySelectorAll('label');
    labels.forEach(label => {
        const text = label.textContent.toLowerCase();
        label.style.display = text.includes(q) ? 'flex' : 'none';
    });
};

window.filterEditMecanicosCheckboxes = function(query) {
    const q = (query || '').toLowerCase().trim();
    const container = document.getElementById('edit_h_mecanicos_checkboxes_container');
    if (!container) return;
    const labels = container.querySelectorAll('label');
    labels.forEach(label => {
        const text = label.textContent.toLowerCase();
        label.style.display = text.includes(q) ? 'flex' : 'none';
    });
};

window.filterEmpleadosCheckboxes = function(query) {
    const q = (query || '').toLowerCase().trim();
    const container = document.getElementById('h_empleados_checkboxes_container');
    if (!container) return;
    const labels = container.querySelectorAll('label');
    labels.forEach(label => {
        const text = label.textContent.toLowerCase();
        label.style.display = text.includes(q) ? 'flex' : 'none';
    });
};

window.filterEditEmpleadosCheckboxes = function(query) {
    const q = (query || '').toLowerCase().trim();
    const container = document.getElementById('edit_h_empleados_checkboxes_container');
    if (!container) return;
    const labels = container.querySelectorAll('label');
    labels.forEach(label => {
        const text = label.textContent.toLowerCase();
        label.style.display = text.includes(q) ? 'flex' : 'none';
    });
};

window.updateMecanicosSelectedChips = function(containerId = 'h_mecanicos_checkboxes_container', chipsContainerId = 'h_mecanicos_selected_chips') {
    const chipsContainer = document.getElementById(chipsContainerId);
    const container = document.getElementById(containerId);
    if (!chipsContainer || !container) return;

    const checkedCbs = container.querySelectorAll('.mechanic-assignment-checkbox:checked');
    chipsContainer.innerHTML = '';
    checkedCbs.forEach(cb => {
        const parentLabel = cb.closest('label');
        const textEl = parentLabel ? parentLabel.querySelector('.small') : null;
        const name = textEl ? textEl.textContent.trim() : `ID ${cb.value}`;
        const val = cb.value;

        const chip = document.createElement('span');
        chip.className = 'badge bg-primary-subtle text-primary border border-primary-subtle rounded-pill px-2 py-1 small d-inline-flex align-items-center gap-1';
        chip.innerHTML = `<span>${esc(name)}</span><button type="button" class="btn-close ms-1" style="font-size:0.5rem" onclick="uncheckAssignmentCb('mechanic-assignment-checkbox', '${val}')"></button>`;
        chipsContainer.appendChild(chip);
    });
};

window.updateEmpleadosSelectedChips = function(containerId = 'h_empleados_checkboxes_container', chipsContainerId = 'h_empleados_selected_chips') {
    const chipsContainer = document.getElementById(chipsContainerId);
    const container = document.getElementById(containerId);
    if (!chipsContainer || !container) return;

    const checkedCbs = container.querySelectorAll('.employee-assignment-checkbox:checked');
    chipsContainer.innerHTML = '';
    checkedCbs.forEach(cb => {
        const parentLabel = cb.closest('label');
        const textEl = parentLabel ? parentLabel.querySelector('.small') : null;
        const name = textEl ? textEl.textContent.trim() : `ID ${cb.value}`;
        const val = cb.value;

        const chip = document.createElement('span');
        chip.className = 'badge bg-info-subtle text-info-emphasis border border-info-subtle rounded-pill px-2 py-1 small d-inline-flex align-items-center gap-1';
        chip.innerHTML = `<span>${esc(name)}</span><button type="button" class="btn-close ms-1" style="font-size:0.5rem" onclick="uncheckAssignmentCb('employee-assignment-checkbox', '${val}')"></button>`;
        chipsContainer.appendChild(chip);
    });
};

window.uncheckAssignmentCb = function(className, val) {
    const cb = document.querySelector(`.${className}[value="${val}"]`);
    if (cb) {
        cb.checked = false;
        cb.dispatchEvent(new Event('change'));
    }
};

async function renderUnidadesCheckboxes(containerId, selectedUnitIds = []) {
    const container = document.getElementById(containerId);
    if (!container) return;
    container.innerHTML = '<div class="text-center py-2 text-muted small"><span class="spinner-border spinner-border-sm me-1"></span>Cargando unidades disponibles...</div>';

    try {
        const res = await API.get('/app_movil/catalogos_locales.php');
        const unidades = (res && res.data && Array.isArray(res.data.unidades)) ? res.data.unidades : [];
        
        if (unidades.length === 0) {
            container.innerHTML = '<div class="alert alert-light text-center mb-0 small">No hay unidades activas en este Centro Operativo.</div>';
            return;
        }

        container.innerHTML = '';
        unidades.forEach(u => {
            const label = document.createElement('label');
            label.className = 'd-flex align-items-center gap-2 mb-2 p-2 border rounded cursor-pointer bg-light hover-shadow';
            const uIdNum = Number(u.id_unidad);
            const isChecked = selectedUnitIds.includes(uIdNum) ? 'checked' : '';
            const eco = u.numero_economico ? ` (Eco #${esc(u.numero_economico)})` : '';
            label.innerHTML = `
                <input type="checkbox" class="form-check-input mt-0 unit-assignment-checkbox" value="${uIdNum}" ${isChecked}>
                <div class="small fw-semibold text-dark mb-0">${esc(u.nombre_unidad)}${eco}</div>
            `;
            container.appendChild(label);
        });

        // Enlazar eventos para actualizar el contador
        const checkboxes = container.querySelectorAll('.unit-assignment-checkbox');
        checkboxes.forEach(cb => {
            cb.addEventListener('change', () => updateUnidadesSelectedCounter(containerId));
        });
        updateUnidadesSelectedCounter(containerId);
    } catch (e) {
        console.error('Error cargando unidades para asignación:', e);
        container.innerHTML = '<div class="alert alert-danger mb-0 small">Error al cargar unidades.</div>';
    }
}

async function renderMecanicosCheckboxes(containerId = 'h_mecanicos_checkboxes_container', selectedMecIds = []) {
    const container = document.getElementById(containerId);
    if (!container) return;
    container.innerHTML = '<div class="text-center py-2 text-muted small"><span class="spinner-border spinner-border-sm me-1"></span>Cargando mecánicos...</div>';

    try {
        const res = await API.get('/usuarios/listar_mecanicos.php');
        const mecanicos = (res && res.success && Array.isArray(res.data)) ? res.data : [];

        if (mecanicos.length === 0) {
            container.innerHTML = '<div class="alert alert-light text-center mb-0 small">No hay mecánicos activos en este Centro Operativo.</div>';
            return;
        }

        container.innerHTML = '';
        mecanicos.forEach(m => {
            const label = document.createElement('label');
            label.className = 'd-flex align-items-center gap-2 mb-2 p-2 border rounded cursor-pointer bg-light hover-shadow';
            const mIdNum = Number(m.id_usuario);
            const isChecked = selectedMecIds.includes(mIdNum) ? 'checked' : '';
            label.innerHTML = `
                <input type="checkbox" class="form-check-input mt-0 mechanic-assignment-checkbox" value="${mIdNum}" ${isChecked}>
                <div class="small fw-semibold text-dark mb-0">${esc(m.nombre)}</div>
            `;
            container.appendChild(label);
        });

        const checkboxes = container.querySelectorAll('.mechanic-assignment-checkbox');
        checkboxes.forEach(cb => {
            cb.addEventListener('change', () => updateMecanicosSelectedCounter(containerId));
        });
        updateMecanicosSelectedCounter(containerId);
    } catch (e) {
        console.error('Error cargando mecánicos para asignación:', e);
        container.innerHTML = '<div class="alert alert-danger mb-0 small">Error al cargar mecánicos.</div>';
    }
}

async function renderEmpleadosCheckboxes(containerId = 'h_empleados_checkboxes_container', selectedEmpIds = []) {
    const container = document.getElementById(containerId);
    if (!container) return;
    container.innerHTML = '<div class="text-center py-2 text-muted small"><span class="spinner-border spinner-border-sm me-1"></span>Cargando empleados disponibles...</div>';

    try {
        const res = await API.get('/app_movil/catalogos_locales.php');
        const empleados = (res && res.data && Array.isArray(res.data.empleados)) ? res.data.empleados : [];
        
        if (empleados.length === 0) {
            container.innerHTML = '<div class="alert alert-light text-center mb-0 small">No hay empleados activos en este Centro Operativo.</div>';
            return;
        }

        container.innerHTML = '';
        empleados.forEach(e => {
            const label = document.createElement('label');
            label.className = 'd-flex align-items-center gap-2 mb-2 p-2 border rounded cursor-pointer bg-light hover-shadow';
            const eIdNum = Number(e.id_empleado);
            const isChecked = selectedEmpIds.includes(eIdNum) ? 'checked' : '';
            const puesto = e.puesto ? ` (${esc(e.puesto)})` : '';
            label.innerHTML = `
                <input type="checkbox" class="form-check-input mt-0 employee-assignment-checkbox" value="${eIdNum}" ${isChecked}>
                <div class="small fw-semibold text-dark mb-0">${esc(e.nombre)}${puesto}</div>
            `;
            container.appendChild(label);
        });

        const checkboxes = container.querySelectorAll('.employee-assignment-checkbox');
        checkboxes.forEach(cb => {
            cb.addEventListener('change', () => updateEmpleadosSelectedCounter(containerId));
        });
        updateEmpleadosSelectedCounter(containerId);
    } catch (e) {
        console.error('Error cargando empleados para asignación:', e);
        container.innerHTML = '<div class="alert alert-danger mb-0 small">Error al cargar empleados.</div>';
    }
}

// --- Modals Logic ---
window.handleAsignacionChange = function() {
    const selectedVal = document.querySelector('input[name="h_asignacion"]:checked')?.value;
    const mecanicoContainer = document.getElementById('container_mecanico');
    const empleadoContainer = document.getElementById('container_empleado');
    const unidadContainer = document.getElementById('container_unidad');

    // Desmarcar selecciones previas al cambiar de modo de asignación
    document.querySelectorAll('.mechanic-assignment-checkbox, .employee-assignment-checkbox, .unit-assignment-checkbox').forEach(cb => cb.checked = false);
    
    // Limpiar campos de búsqueda
    const mSearch = document.getElementById('h_mecanicos_search_input');
    const eSearch = document.getElementById('h_empleados_search_input');
    if (mSearch) { mSearch.value = ''; if (typeof filterMecanicosCheckboxes === 'function') filterMecanicosCheckboxes(''); }
    if (eSearch) { eSearch.value = ''; if (typeof filterEmpleadosCheckboxes === 'function') filterEmpleadosCheckboxes(''); }

    updateMecanicosSelectedCounter();
    updateEmpleadosSelectedCounter();
    updateUnidadesSelectedCounter();

    if (mecanicoContainer) {
        mecanicoContainer.style.display = (selectedVal === 'mecanico') ? 'block' : 'none';
        if (selectedVal === 'mecanico') {
            loadMecanicosAsignacion();
        }
    }
    if (empleadoContainer) {
        empleadoContainer.style.display = (selectedVal === 'empleado') ? 'block' : 'none';
        if (selectedVal === 'empleado') {
            renderEmpleadosCheckboxes('h_empleados_checkboxes_container');
        }
    }
    if (unidadContainer) {
        unidadContainer.style.display = (selectedVal === 'unidad') ? 'block' : 'none';
        if (selectedVal === 'unidad') {
            const preSelect = window.addHerramientaContextUnitId ? [Number(window.addHerramientaContextUnitId)] : [];
            renderUnidadesCheckboxes('h_unidades_checkboxes_container', preSelect);
        }
    }
};

window.openAddHerramientaModal = function(modo = 'registro_normal', unitId = null, unitLabel = '') {
    window.addHerramientaModo = modo;
    window.addHerramientaContextUnitId = unitId;
    window.addHerramientaContextUnitLabel = unitLabel;

    window.selectedAddFotoFile = null;
    updateToolPhotoUI('h', null);

    const form = document.getElementById('addHerramientaForm');
    if (form) form.reset();

    const modal = document.getElementById('addHerramientaModal');
    if (modal) modal.classList.add('active');
    
    // Set today's date
    const dateInput = document.getElementById('h_fecha_registro');
    if (dateInput) {
        const today = new Date().toISOString().split('T')[0];
        dateInput.value = today;
    }
    
    // Load categories and mechanics on-demand
    loadCategoriasHerramientas();
    loadMecanicosAsignacion();
    
    const user = Auth.getUser();
    const adminContainer = document.getElementById('asignacion_admin_container');
    const contextContainer = document.getElementById('add_herramienta_context_container');
    const radiosGroup = document.getElementById('h_asignacion_radios_group');
    
    if (modo === 'asignar_a_unidad') {
        if (contextContainer) contextContainer.style.display = 'none';
        if (radiosGroup) radiosGroup.style.display = 'none';
        if (adminContainer) adminContainer.style.display = 'block';

        // Check the 'unidad' radio button
        const radioUnit = document.querySelector('input[name="h_asignacion"][value="unidad"]');
        if (radioUnit) radioUnit.checked = true;

        // Toggle display of child containers (shows container_unidad)
        handleAsignacionChange();
    } else {
        if (contextContainer) contextContainer.style.display = 'none';
        if (radiosGroup) radiosGroup.style.display = 'block';
        if (user && user.rol === 'mecanico') {
            if (adminContainer) adminContainer.style.display = 'none';
        } else {
            if (adminContainer) adminContainer.style.display = 'block';
            handleAsignacionChange(); // Reset state to whatever is checked
        }
    }
};

window.closeAddHerramientaModal = function() {
    window.selectedAddFotoFile = null;
    updateToolPhotoUI('h', null);
    const modal = document.getElementById('addHerramientaModal');
    if (modal) modal.classList.remove('active');
};

window.handleEditAsignacionChange = function() {
    const selectedVal = document.querySelector('input[name="edit_h_asignacion"]:checked')?.value;
    const mecanicoContainer = document.getElementById('edit_container_mecanico');
    const empleadoContainer = document.getElementById('edit_container_empleado');
    const unidadContainer = document.getElementById('edit_container_unidad');

    if (mecanicoContainer) {
        mecanicoContainer.style.display = (selectedVal === 'mecanico') ? 'block' : 'none';
        if (selectedVal === 'mecanico') {
            const currentMecId = window.editingToolInitialType === 'mecanico' ? window.editingToolInitialHolderId : null;
            if (!mecanicoContainer.dataset.loaded) {
                renderMecanicosCheckboxes('edit_h_mecanicos_checkboxes_container', currentMecId ? [Number(currentMecId)] : []);
                mecanicoContainer.dataset.loaded = 'true';
            }
        }
    }
    if (empleadoContainer) {
        empleadoContainer.style.display = (selectedVal === 'empleado') ? 'block' : 'none';
        if (selectedVal === 'empleado') {
            const currentEmpId = window.editingToolInitialType === 'empleado' ? window.editingToolInitialHolderId : null;
            if (!empleadoContainer.dataset.loaded) {
                renderEmpleadosCheckboxes('edit_h_empleados_checkboxes_container', currentEmpId ? [Number(currentEmpId)] : []);
                empleadoContainer.dataset.loaded = 'true';
            }
        }
    }
    if (unidadContainer) {
        unidadContainer.style.display = (selectedVal === 'unidad') ? 'block' : 'none';
        if (selectedVal === 'unidad') {
            const currentUnitId = window.editingToolInitialType === 'unidad' ? window.editingToolInitialHolderId : null;
            if (!unidadContainer.dataset.loaded) {
                renderUnidadesCheckboxes('edit_h_unidades_checkboxes_container', currentUnitId ? [Number(currentUnitId)] : []);
                unidadContainer.dataset.loaded = 'true';
            }
        }
    }
};

window.openEditHerramientaModal = async function(hInput) {
    let h = null;
    if (typeof hInput === 'number' || (typeof hInput === 'string' && !isNaN(hInput) && hInput.trim() !== '')) {
        const idNum = Number(hInput);
        h = (window.herramientasListRaw || []).find(item => (item.id_herramienta || item.id) == idNum) || { id_herramienta: idNum };
    } else if (typeof hInput === 'string') {
        try { h = JSON.parse(decodeURIComponent(hInput)); } catch(e) { h = null; }
    } else if (typeof hInput === 'object') {
        h = hInput;
    }

    if (!h) {
        UI.showToast('No se encontró la información de la herramienta para editar.', 'error');
        return;
    }

    const targetHId = h.id_herramienta || h.id;
    if (targetHId) {
        try {
            const detRes = await API.get('/herramientas/detalle.php?id=' + targetHId);
            if (detRes && detRes.success && detRes.data && detRes.data.herramienta) {
                h = { ...h, ...detRes.data.herramienta };
                if (detRes.data.herramienta.id_unidad) h.id_unidad = detRes.data.herramienta.id_unidad;
                if (detRes.data.herramienta.current_id_unidad) h.current_id_unidad = detRes.data.herramienta.current_id_unidad;
                if (detRes.data.herramienta.nombre_unidad) h.nombre_unidad = detRes.data.herramienta.nombre_unidad;
                if (detRes.data.herramienta.numero_economico) h.numero_economico = detRes.data.herramienta.numero_economico;
            }
        } catch (e) {
            console.warn('No se pudo refrescar el detalle completo de la herramienta:', e);
        }
    }

    const user = Auth.getUser();
    const isAdmin = user.rol === 'administrador_sistema' || user.rol === 'administrador';

    const adminDeleteToolContainer = document.getElementById('adminDeleteToolContainer');
    if (adminDeleteToolContainer) {
        if (user && user.rol === 'administrador_sistema') {
            adminDeleteToolContainer.classList.remove('d-none');
        } else {
            adminDeleteToolContainer.classList.add('d-none');
        }
    }

    document.getElementById('editHerramientaForm').reset();
    
    // Clear hidden inputs that are not cleared by form.reset()
    document.getElementById('edit_h_id_asignacion').value = '';
    document.getElementById('edit_h_original_id_empleado').value = '';
    
    document.getElementById('edit_h_id').value = h.id_herramienta;
    document.getElementById('edit_h_nombre').value = h.nombre;
    await loadCategoriasHerramientas();
    document.getElementById('edit_h_categoria').value = h.id_categoria_herramienta || '';
    document.getElementById('edit_h_medida').value = h.medida || '';
    document.getElementById('edit_h_marca').value = h.marca || '';
    document.getElementById('edit_h_descripcion').value = h.descripcion || '';
    document.getElementById('edit_h_costo').value = sanitizarCosto(h.costo);
    
    const fecha = h.fecha_registro ? h.fecha_registro.split(' ')[0] : new Date().toISOString().split('T')[0];
    document.getElementById('edit_h_fecha_registro').value = fecha;

    // Load existing photo preview
    window.selectedEditFotoFile = null;
    window.userRequestedRemoveEditFoto = false;
    if (h.foto) {
        updateToolPhotoUI('edit_h', getImageUrl(h.foto));
    } else {
        updateToolPhotoUI('edit_h', null);
    }

    // Renderizado de "Asignación actual"
    const displayAsig = document.getElementById('edit_h_asignacion_actual_display');
    const unitId = h.id_unidad || h.current_id_unidad || null;
    const empId = h.id_empleado_asignado || h.id_empleado || h.current_id_empleado || null;
    const mecUserId = h.id_mecanico || null;

    const isUnitAssigned = !!unitId;
    const isEmpleadoAssigned = !isUnitAssigned && !!empId;
    const isMecanicoUserAssigned = !isUnitAssigned && !isEmpleadoAssigned && !!mecUserId;

    window.editingToolCurrentUnitId = unitId;
    window.editingToolInitialType = isUnitAssigned ? 'unidad' : (isEmpleadoAssigned ? 'empleado' : (isMecanicoUserAssigned ? 'mecanico' : 'oficina'));
    window.editingToolInitialHolderId = isUnitAssigned ? unitId : (isEmpleadoAssigned ? empId : (isMecanicoUserAssigned ? mecUserId : null));
    window.editingToolAssignmentUserTouched = false;

    if (isUnitAssigned) {
        const unitName = h.nombre_unidad ? `${h.nombre_unidad} ${h.numero_economico ? '(Eco #' + h.numero_economico + ')' : ''}` : ('Unidad ID ' + unitId);
        if (displayAsig) {
            displayAsig.innerHTML = `<span class="badge bg-primary text-white fs-6 px-3 py-2"><i class="bi bi-truck me-1"></i>Unidad: ${esc(unitName)}</span>`;
        }
        const radioUnit = document.querySelector('input[name="edit_h_asignacion"][value="unidad"]');
        if (radioUnit) radioUnit.checked = true;
    } else if (isEmpleadoAssigned) {
        const empName = h.empleado_asignado || h.nombre_empleado || h.empleado_nombre || ('Empleado ID ' + empId);
        const isMecPuesto = !!(h.es_mecanico_asignado || (h.puesto_empleado_asignado || '').toLowerCase().includes('mecanico'));
        if (displayAsig) {
            const badgeIcon = isMecPuesto ? 'bi-wrench' : 'bi-person-fill';
            const badgeClass = isMecPuesto ? 'bg-warning text-dark' : 'bg-info text-dark';
            const labelPrefix = isMecPuesto ? 'Mecánico' : 'Empleado';
            displayAsig.innerHTML = `<span class="badge ${badgeClass} fs-6 px-3 py-2"><i class="${badgeIcon} me-1"></i>${labelPrefix}: ${esc(empName)}</span>`;
        }
        const radioEmp = document.querySelector('input[name="edit_h_asignacion"][value="empleado"]');
        if (radioEmp) radioEmp.checked = true;
        document.getElementById('edit_h_id_empleado').value = empId;
        document.getElementById('edit_h_original_id_empleado').value = empId;
        const empDisplayEl = document.getElementById('edit_h_id_empleado_display');
        if (empDisplayEl) empDisplayEl.value = empName;
        if (h.id_asignacion || h.id) {
            document.getElementById('edit_h_id_asignacion').value = h.id_asignacion || h.id;
        }
        if (h.observaciones) {
            document.getElementById('edit_h_asignacion_obs').value = h.observaciones;
        } else {
            document.getElementById('edit_h_asignacion_obs').value = '';
        }
    } else if (isMecanicoUserAssigned) {
        const mecName = h.mecanico_asignado || h.nombre_mecanico || ('Mecánico ID ' + mecUserId);
        if (displayAsig) {
            displayAsig.innerHTML = `<span class="badge bg-warning text-dark fs-6 px-3 py-2"><i class="bi bi-wrench me-1"></i>Mecánico: ${esc(mecName)}</span>`;
        }
        const radioMec = document.querySelector('input[name="edit_h_asignacion"][value="mecanico"]');
        if (radioMec) radioMec.checked = true;
        const mecSelect = document.getElementById('edit_h_id_mecanico');
        if (mecSelect && mecUserId) mecSelect.value = mecUserId;
    } else {
        if (displayAsig) {
            displayAsig.innerHTML = `<span class="badge bg-secondary fs-6 px-3 py-2"><i class="bi bi-building me-1"></i>Oficina</span>`;
        }
        const radioOfi = document.querySelector('input[name="edit_h_asignacion"][value="oficina"]');
        if (radioOfi) radioOfi.checked = true;
    }

    // Escuchar interacción directa del usuario con los radios de asignación
    document.querySelectorAll('input[name="edit_h_asignacion"]').forEach(radio => {
        radio.addEventListener('change', () => {
            window.editingToolAssignmentUserTouched = true;
        }, { once: true });
    });

    if (typeof handleEditAsignacionChange === 'function') {
        handleEditAsignacionChange();
    }
    
    // Asignar ubicación real previa de la herramienta
    document.getElementById('edit_h_ubicacion').value = h.ubicacion || 'Oficina';

    // Role-based visibility of admin fields
    const adminAsignacion = document.getElementById('edit_asignacion_admin_container');
    
    if (isAdmin) {
        if (adminAsignacion) adminAsignacion.style.display = 'block';
    } else {
        if (adminAsignacion) adminAsignacion.style.display = 'none';
    }

    const mCont = document.getElementById('edit_container_mecanico');
    if (mCont) mCont.dataset.loaded = '';
    const eCont = document.getElementById('edit_container_empleado');
    if (eCont) eCont.dataset.loaded = '';
    const uCont = document.getElementById('edit_container_unidad');
    if (uCont) uCont.dataset.loaded = '';

    handleEditAsignacionChange();
    document.getElementById('editHerramientaModal').classList.add('active');
};

window.closeEditHerramientaModal = function() {
    window.selectedEditFotoFile = null;
    updateToolPhotoUI('edit_h', null);
    document.getElementById('editHerramientaModal').classList.remove('active');
};

window.openToolDetailModal = async function(hId) {
    let h = (window.herramientasListRaw || []).find(item => (item.id_herramienta || item.id) == hId);
    
    if (!h && typeof currentEmpleadoAsignadas !== 'undefined' && Array.isArray(currentEmpleadoAsignadas)) {
        h = currentEmpleadoAsignadas.find(item => (item.id_herramienta || item.id) == hId);
    }

    if (!h) {
        try {
            const res = await API.get(`/herramientas/detalle.php?id=${hId}`);
            if (res && res.success && res.data) {
                h = res.data.herramienta || res.data;
            }
        } catch (e) {
            console.error('Error al obtener detalle de herramienta:', e);
        }
    }
    
    if (!h) return;

    const user = Auth.getUser();
    const isAdmin = user.rol === 'administrador_sistema' || user.rol === 'administrador';
    const isOwner = user.rol === 'mecanico' && parseInt(h.id_mecanico) === parseInt(user.id_usuario);
    const canEdit = isAdmin || isOwner;

    // Basic Info
    document.getElementById('detail_h_nombre_title').textContent = h.nombre;
    document.getElementById('detail_h_categoria').textContent = h.categoria || '-';
    const perfilBadgeEl = document.getElementById('detail_h_perfil_badge');
    if (perfilBadgeEl) {
        const p = h.perfil || (h.es_mecanico_asignado ? 'mecanico' : (h.categoria_perfil === 'administrativo' ? 'administrativo' : 'sin_asignacion'));
        const esMia = !!h.es_mia;
        let catBadge = '';
        if (p === 'administrativo') {
            catBadge = `<span class="badge-perfil-admin"><i class="bi bi-building me-1"></i>OFICINA</span>`;
        } else if (p === 'mecanico') {
            catBadge = `<span class="badge-perfil-mecanico"><i class="bi bi-wrench-adjustable me-1"></i>MECÁNICO</span>`;
        } else {
            catBadge = `<span class="badge-perfil-sin-asig"><i class="bi bi-box-seam me-1"></i>SIN ASIGNACIÓN</span>`;
        }
        const miaBadge = esMia ? `<span class="badge-perfil-mia ms-1"><i class="bi bi-star-fill me-1"></i>MI HERRAMIENTA</span>` : '';
        perfilBadgeEl.innerHTML = `${catBadge}${miaBadge}`;
    }
    document.getElementById('detail_h_estado_badge').innerHTML = `<span class="badge badge-${esc(h.estado)}">${esc(formatStatus(h.estado))}</span>`;
    document.getElementById('detail_h_marca').textContent = h.marca || '-';
    document.getElementById('detail_h_medida').textContent = h.medida || '-';
    const costoFormateado = sanitizarCosto(h.costo) > 0 ? `$${sanitizarCosto(h.costo).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} MXN` : '-';
    document.getElementById('detail_h_costo').textContent = costoFormateado;
    document.getElementById('detail_h_ubicacion').textContent = h.ubicacion || '-';
    const asignadoTexto = (h.empleado_asignado || h.mecanico_asignado)
        ? (h.empleado_asignado || h.mecanico_asignado)
        : (h.perfil === 'administrativo' ? 'Oficina' : 'Sin Asignación');
    document.getElementById('detail_h_asignacion').textContent = asignadoTexto;
    document.getElementById('detail_h_fecha').textContent = h.fecha_registro || '-';
    document.getElementById('detail_h_descripcion').textContent = h.descripcion || 'Sin descripción';

    // Image detail display
    const fotoUrl = h.foto ? getImageUrl(h.foto) : null;
    const fotoContainer = document.getElementById('detail_h_foto_container');
    const fotoImg = document.getElementById('detail_h_foto');
    if (fotoUrl) {
        fotoImg.src = fotoUrl;
        fotoContainer.classList.remove('d-none');
    } else {
        fotoContainer.classList.add('d-none');
    }

    // Actions
    const actionsContainer = document.getElementById('detail_actions');
    actionsContainer.innerHTML = '';

    // Action: Prestar
    const canPrestar = h.estado === 'disponible' && (isAdmin || isOwner);
    if (canPrestar) {
        const btn = document.createElement('button');
        btn.className = 'btn btn-primary w-100';
        btn.textContent = 'Prestar Herramienta';
        btn.onclick = () => { closeToolDetailModal(); openPrestarModal(hId); };
        actionsContainer.appendChild(btn);
    }

    // Action: Devolver
    if (h.estado === 'prestada') {
        const p = (window.prestamosListRaw || []).find(item => item.id_herramienta == hId && item.estado === 'prestada');
        if (p) {
            const btn = document.createElement('button');
            btn.className = 'btn btn-success w-100';
            btn.textContent = 'Procesar Devolución';
            btn.onclick = () => { closeToolDetailModal(); openDevolverModal(p); };
            actionsContainer.appendChild(btn);
        }
    }

    // Action: Editar
    if (canEdit) {
        const btn = document.createElement('button');
        btn.className = 'btn btn-outline w-100';
        btn.textContent = 'Editar Herramienta';
        const hJson = encodeURIComponent(JSON.stringify(h));
        btn.onclick = () => { closeToolDetailModal(); openEditHerramientaModal(hJson); };
        actionsContainer.appendChild(btn);

        const btnDup = document.createElement('button');
        btnDup.className = 'btn btn-outline-secondary w-100 mt-2';
        btnDup.innerHTML = '<i class="bi bi-files me-2"></i>Duplicar Herramienta';
        btnDup.onclick = () => { closeToolDetailModal(); openDuplicarHerramientaModal(h); };
        actionsContainer.appendChild(btnDup);
    }

    // Action: Recuperar / Reponer / Reparar (Only for damaged/lost and only admin or owner)
    if ((h.estado === 'danada' || h.estado === 'extraviada') && (isAdmin || isOwner)) {
        const addActionBtn = (label, cls, accion) => {
            const btn = document.createElement('button');
            btn.className = cls;
            btn.textContent = label;
            btn.onclick = () => { closeToolDetailModal(); openRecuperarModal(hId, accion); };
            actionsContainer.appendChild(btn);
        };
        if (h.estado === 'danada') {
            addActionBtn('Marcar como Reparada', 'btn btn-success w-100', 'reparada');
        } else {
            addActionBtn('Recuperar herramienta', 'btn btn-success w-100', 'recuperada');
            addActionBtn('Reponer herramienta', 'btn btn-outline w-100 mt-2', 'repuesta');
        }
    }

    // Reset History Visibility
    document.getElementById('toolHistoryContainer').style.display = 'none';
    document.getElementById('btnToggleHistory').textContent = 'Ver historial de préstamos';

    // Individual History (preload so it's ready when toggled)
    await renderToolIndividualHistory(hId);

    document.getElementById('toolDetailModal').classList.add('active');
};

window.closeToolDetailModal = function() {
    document.getElementById('toolDetailModal').classList.remove('active');
};

window.toggleToolHistory = function() {
    const container = document.getElementById('toolHistoryContainer');
    const btn = document.getElementById('btnToggleHistory');
    if (container.style.display === 'none') {
        container.style.display = 'block';
        btn.textContent = 'Ocultar historial de préstamos';
    } else {
        container.style.display = 'none';
        btn.textContent = 'Ver historial de préstamos';
    }
};

window.openRecuperarModal = function(hId, actionType) {
    document.getElementById('recuperarForm').reset();
    document.getElementById('rec_id_herramienta').value = hId;
    document.getElementById('rec_accion').value = actionType;
    const config = {
        reparada: { title: 'Marcar como Reparada', submit: 'Confirmar Reparación' },
        repuesta: { title: 'Reponer Herramienta', submit: 'Confirmar Reposición' },
        recuperada: { title: 'Recuperar Herramienta', submit: 'Confirmar Recuperación' }
    }[actionType] || { title: 'Recuperar Herramienta', submit: 'Confirmar' };
    const titleEl = document.querySelector('#recuperarModal .modal-title');
    const submitBtn = document.querySelector('#recuperarModal button[type="submit"]');
    if (titleEl) titleEl.textContent = config.title;
    if (submitBtn) submitBtn.textContent = config.submit;
    document.getElementById('recuperarModal').classList.add('active');
};

window.closeRecuperarModal = function() {
    document.getElementById('recuperarModal').classList.remove('active');
};

async function handleRecuperar(e) {
    e.preventDefault();
    const accion = document.getElementById('rec_accion').value;
    const payload = {
        id_herramienta: document.getElementById('rec_id_herramienta').value,
        accion,
        observaciones: document.getElementById('rec_observaciones').value,
        costo: document.getElementById('rec_costo').value,
        fecha: document.getElementById('rec_fecha').value,
        responsable: document.getElementById('rec_responsable').value
    };
    try {
        UI.showLoading();
        const response = await API.post('/herramientas/recuperar.php', payload);
        if (response && response.success) {
            const msg = {
                reparada: 'Herramienta marcada como reparada',
                repuesta: 'Herramienta repuesta',
                recuperada: 'Herramienta recuperada'
            }[accion] || 'Acción registrada';
            UI.showToast(msg + ' correctamente', 'success');
            closeRecuperarModal();
            await loadHerramientas();

            const origin = new URLSearchParams(window.location.search).get('origin');
            if (origin === 'notification') {
                setTimeout(() => {
                    window.location.href = 'notificaciones.html';
                }, 600);
            } else {
                openToolDetailModal(payload.id_herramienta); // Refresh modal view
            }
        }
    } catch (error) {} finally { UI.hideLoading(); }
}

async function renderToolIndividualHistory(hId) {
    const container = document.getElementById('toolIndividualHistory');
    container.innerHTML = '<div class="text-center text-secondary py-3" style="font-size:0.9rem;">Cargando historial...</div>';

    let history = [];
    try {
        const response = await API.get(`/prestamos/historial_herramienta.php?id=${hId}`);
        if (response && response.data) history = response.data;
    } catch (e) {
        container.innerHTML = '<div class="text-center text-secondary py-3">Error al cargar historial.</div>';
        return;
    }

    container.innerHTML = '';

    if (history.length === 0) {
        container.innerHTML = '<div class="text-center text-secondary py-3" style="font-size: 0.9rem;">No hay historial para esta herramienta.</div>';
        return;
    }

    history.forEach(p => {
        const responsable = p.empleado || p.usuario_entrega || 'Sistema';
        const item = document.createElement('div');
        item.className = 'mb-3 pb-3';
        item.style.borderBottom = '1px solid #eee';
        item.innerHTML = `
            <div class="d-flex justify-content-between align-items-start mb-1">
                <div class="font-bold" style="font-size: 0.9rem;">${esc(responsable)}</div>
                <span class="badge badge-${esc(p.estado)}" style="font-size: 0.7rem; padding: 1px 5px;">${esc(formatStatus(p.estado))}</span>
            </div>
            <div class="text-secondary" style="font-size: 0.8rem;">
                <strong>Fecha:</strong> ${esc(p.fecha_prestamo || '-')} <br>
                <strong>Cierre:</strong> ${esc(p.fecha_devolucion || '-')}
            </div>
            ${p.observaciones_prestamo ? `<div style="font-size: 0.8rem; margin-top: 4px;"><strong>Obs.:</strong> ${esc(p.observaciones_prestamo)}</div>` : ''}
            ${p.observaciones_devolucion && p.observaciones_devolucion !== p.observaciones_prestamo ? `<div style="font-size: 0.8rem;"><strong>Devoluci\u00f3n:</strong> ${esc(p.observaciones_devolucion)}</div>` : ''}
        `;
        container.appendChild(item);
    });
}

function updatePEmpPhotoUI(fileOrUrl) {
    const imgEl = document.getElementById('p_emp_foto_preview_img');
    const placeholderEl = document.getElementById('p_emp_foto_preview_placeholder');
    const containerEl = document.getElementById('p_emp_foto_preview_container');

    if (!imgEl || !containerEl || !placeholderEl) return;

    if (fileOrUrl) {
        if (typeof fileOrUrl === 'string') {
            imgEl.src = fileOrUrl;
            containerEl.classList.remove('d-none');
            placeholderEl.classList.add('d-none');
        } else {
            const reader = new FileReader();
            reader.onload = (e) => {
                imgEl.src = e.target.result;
                containerEl.classList.remove('d-none');
                placeholderEl.classList.add('d-none');
            };
            reader.readAsDataURL(fileOrUrl);
        }
    } else {
        imgEl.src = '';
        containerEl.classList.add('d-none');
        placeholderEl.classList.remove('d-none');
    }
}

function openPrestarModal(idHerramienta = '') {
    const user = Auth.getUser();
    const containerId = document.getElementById('container_p_id_herramienta');
    
    document.getElementById('prestarForm').reset();
    
    // Reset inline employee form state
    const containerSelect = document.getElementById('container_select_empleado');
    const containerNew = document.getElementById('container_new_empleado_loan');
    if (containerSelect) containerSelect.style.display = 'block';
    if (containerNew) containerNew.style.display = 'none';
    const select = document.getElementById('p_id_empleado_display');
    if (select) select.setAttribute('required', 'true');
    const inputNombre = document.getElementById('p_new_emp_nombre');
    if (inputNombre) inputNombre.removeAttribute('required');
    window.selectedPEmpFotoFile = null;
    updatePEmpPhotoUI(null);

    if (idHerramienta) {
        document.getElementById('p_id_herramienta').value = idHerramienta;
    }
    
    // Hide ID field if tool is already selected OR if user is mechanic (who must select from list)
    if (idHerramienta || (user && user.rol === 'mecanico')) {
        if (containerId) containerId.style.display = 'none';
    } else {
        if (containerId) containerId.style.display = 'block';
    }
    
    document.getElementById('prestarModal').classList.add('active');
}
function closePrestarModal() {
    document.getElementById('prestarModal').classList.remove('active');
}

window.toggleNewEmployeeInLoan = function() {
    const containerSelect = document.getElementById('container_select_empleado');
    const containerNew = document.getElementById('container_new_empleado_loan');
    const select = document.getElementById('p_id_empleado_display');
    const inputNombre = document.getElementById('p_new_emp_nombre');
    
    if (containerNew.style.display === 'none') {
        containerSelect.style.display = 'none';
        containerNew.style.display = 'block';
        if (select) select.removeAttribute('required');
        if (inputNombre) inputNombre.setAttribute('required', 'true');
    } else {
        containerNew.style.display = 'none';
        containerSelect.style.display = 'block';
        if (select) select.setAttribute('required', 'true');
        if (inputNombre) inputNombre.removeAttribute('required');
    }
};

function openDevolverModal(prestamo) {
    document.getElementById('devolverForm').reset();
    document.getElementById('d_id_prestamo').value = prestamo.id_prestamo || prestamo.id;
    document.getElementById('d_tool_name').textContent = prestamo.herramienta || `Herramienta ID: ${prestamo.id_herramienta}`;
    document.getElementById('d_emp_name').textContent = prestamo.empleado || `Empleado ID: ${prestamo.id_empleado}`;
    checkDevolucionWarning(); // Reset warning state
    document.getElementById('devolverModal').classList.add('active');
}
function closeDevolverModal() {
    document.getElementById('devolverModal').classList.remove('active');
}

function checkDevolucionWarning() {
    const estado = document.getElementById('d_estado').value;
    const warning = document.getElementById('d_warning');
    if (estado === 'danada' || estado === 'extraviada') {
        warning.style.display = 'block';
    } else {
        warning.style.display = 'none';
    }
}

// --- API Calls & Renders for Herramientas ---
window.herramientasListRaw = [];

// Helper: Sanitizar valor de costo defensivamente
function sanitizarCosto(valor) {
    if (valor === null || valor === undefined || valor === '') {
        return 0;
    }
    const numerico = parseFloat(valor);
    return isNaN(numerico) ? 0 : Math.max(0, numerico);
}

async function loadHerramientas() {
    try {
        UI.showLoading();
        const q = document.getElementById('searchInput') ? document.getElementById('searchInput').value.trim() : '';
        const estado = window.currentEstadoFiltro || 'todas';
        const categoria = window.currentCategoriaFiltro || 'todas';
        
        const response = await API.get(`/herramientas/listar.php?estado=${encodeURIComponent(estado)}&id_categoria_herramienta=${encodeURIComponent(categoria)}&q=${encodeURIComponent(q)}`, { requestId: 'herramientas_list' });
        if (response && response.data) {
            const rawData = response.data;
            window.herramientasListRaw = Array.isArray(rawData) ? rawData : (rawData.items || rawData.herramientas || []);
            renderHerramientas(window.herramientasListRaw);
        } else {
            renderHerramientas([]);
        }
    } catch (error) {
        renderHerramientas([]);
    } finally { UI.hideLoading(); }
}

async function searchHerramientas(query) {
    // Deprecated. Now handled natively inside loadHerramientas via GET params
}

function renderHerramientas(herramientas) {
    const container = document.getElementById('herramientasList');
    const counter   = document.getElementById('contadorHerramientas');
    if (!container) return;
    container.innerHTML = '';

    if (counter) counter.textContent = herramientas ? herramientas.length : 0;

    if (!herramientas || herramientas.length === 0) {
        container.innerHTML = '<div class="card" style="grid-column: 1 / -1;"><div class="card-body text-center text-secondary">No se encontraron herramientas.</div></div>';
        return;
    }

    const user      = Auth.getUser();
    const isMecanico = user && user.rol === 'mecanico';

    // ── Determinar perfil de cada herramienta ──────────────────────────────
    const _perfil = (h) => {
        if (h.perfil && h.perfil !== 'sin_asignacion') return h.perfil;
        if (h.es_mecanico_asignado) return 'mecanico';
        return 'administrativo';
    };

    // ── Agrupar ────────────────────────────────────────────────────────────
    const mias       = isMecanico ? herramientas.filter(h => h.es_mia) : [];
    const admin      = herramientas.filter(h => !h.es_mia && _perfil(h) === 'administrativo');
    const mecanicas  = herramientas.filter(h => !h.es_mia && _perfil(h) === 'mecanico');
    const sinAsig    = herramientas.filter(h => !h.es_mia && _perfil(h) === 'sin_asignacion');

    // Ordenamiento por secciones:
    // Para general/admin: OFICINA -> MECÁNICOS -> SIN ASIGNACIÓN
    // Para mecánico: MIS HERRAMIENTAS -> OFICINA -> MECÁNICOS -> SIN ASIGNACIÓN
    const groups = isMecanico
        ? [
            { key: 'mia',       label: 'Mis Herramientas',                   icon: '<i class="bi bi-star-fill text-warning"></i>',       iconCls: 'icon-mia',      items: mias      },
            { key: 'admin',     label: 'Herramientas de Oficina',            icon: '<i class="bi bi-building"></i>',                     iconCls: 'icon-admin',    items: admin     },
            { key: 'mecanica',  label: 'Herramientas Asignadas a Mecánicos', icon: '<i class="bi bi-wrench-adjustable"></i>',          iconCls: 'icon-mecanico', items: mecanicas },
            { key: 'sin_asig',  label: 'Herramientas Sin Asignación',        icon: '<i class="bi bi-box-seam"></i>',                   iconCls: 'icon-admin',    items: sinAsig   },
          ]
        : [
            { key: 'admin',     label: 'Herramientas de Oficina',            icon: '<i class="bi bi-building"></i>',                     iconCls: 'icon-admin',    items: admin     },
            { key: 'mecanica',  label: 'Herramientas Asignadas a Mecánicos', icon: '<i class="bi bi-wrench-adjustable"></i>',          iconCls: 'icon-mecanico', items: mecanicas },
            { key: 'sin_asig',  label: 'Herramientas Sin Asignación',        icon: '<i class="bi bi-box-seam"></i>',                   iconCls: 'icon-admin',    items: sinAsig   },
          ];

    let html = '';

    groups.forEach(group => {
        if (group.items.length === 0) return; // no mostrar sección vacía

        // Encabezado de sección
        html += `
        <div class="herramientas-section-header w-100 mb-4 mt-3">
            <div class="section-icon ${group.iconCls}">${group.icon}</div>
            <h6>${group.label}</h6>
            <div class="herramientas-section-divider"></div>
            <span class="section-count">${group.items.length} herramienta${group.items.length !== 1 ? 's' : ''}</span>
        </div>`;

        group.items.forEach(h => {
            const id_h        = h.id_herramienta || h.id;
            const fotoUrl     = h.foto ? getImageUrl(h.foto) : null;
            const isAvailable = h.estado === 'disponible';
            const inBasket    = isToolInCanasta(id_h);
            const esMia       = !!h.es_mia;
            const perfil      = _perfil(h);

            // Clases CSS del borde de la tarjeta
            const perfilClass = esMia
                ? 'herramienta-mia'
                : perfil === 'administrativo'
                    ? 'herramienta-admin'
                    : perfil === 'mecanico'
                        ? 'herramienta-mecanica'
                        : 'herramienta-sin-asig';

            const cardBorderClass = inBasket
                ? 'border-primary shadow'
                : `border shadow-sm ${perfilClass}`;
            const cardBgStyle = inBasket
                ? 'background-color: rgba(169, 55, 32, 0.04) !important; border-width: 2px !important; border-color: var(--tc-primary) !important;'
                : '';

            // Badge de perfil textual dinámico
            let baseCategoryBadge = '';
            if (perfil === 'administrativo') {
                baseCategoryBadge = `<span class="badge-perfil-admin"><i class="bi bi-building me-1"></i>OFICINA</span>`;
            } else if (perfil === 'mecanico') {
                baseCategoryBadge = `<span class="badge-perfil-mecanico"><i class="bi bi-wrench-adjustable me-1"></i>MECÁNICO</span>`;
            } else {
                baseCategoryBadge = `<span class="badge-perfil-sin-asig"><i class="bi bi-box-seam me-1"></i>SIN ASIGNACIÓN</span>`;
            }

            const miaBadge = esMia
                ? `<span class="badge-perfil-mia ms-1"><i class="bi bi-star-fill me-1"></i>MI HERRAMIENTA</span>`
                : '';

            const perfilBadgeHtml = `<div>${baseCategoryBadge}${miaBadge}</div>`;

            // Determinar texto asignado a
            const asignadoAText = (h.empleado_asignado || h.mecanico_asignado)
                ? (h.empleado_asignado || h.mecanico_asignado)
                : 'Oficina';

            html += `
            <div class="col-md-6 col-lg-4">
                <div class="card module-card h-100 ${cardBorderClass} position-relative" style="${cardBgStyle}; cursor: pointer;" onclick="openToolDetailModal(${Number(id_h)})">
                    <!-- Gallery Checkbox Top-Left -->
                    <div class="position-absolute top-0 start-0 m-3" style="z-index: 10;">
                        ${isAvailable ? `
                            <div class="cursor-pointer" onclick="event.stopPropagation(); toggleToolSelectionFromCard(${Number(id_h)});" title="${inBasket ? 'Deseleccionar' : 'Seleccionar para préstamo'}">
                                <div class="rounded-3 d-flex align-items-center justify-content-center shadow-sm" style="width: 28px; height: 28px; background-color: ${inBasket ? 'var(--tc-primary)' : '#ffffff'}; border: 2px solid ${inBasket ? 'var(--tc-primary)' : '#9ca3af'}; transition: all 0.2s ease;">
                                    ${inBasket ? '<i class="bi bi-check-lg text-white fw-bold fs-6"></i>' : ''}
                                </div>
                            </div>
                        ` : `
                            <div class="rounded-3 d-flex align-items-center justify-content-center" style="width: 28px; height: 28px; background-color: #f3f4f6; border: 2px dashed #cbd5e1; opacity: 0.5;" title="No disponible para préstamo">
                                <i class="bi bi-dash text-muted"></i>
                            </div>
                        `}
                    </div>

                    <!-- Botón de Acciones Único (Esquina Superior Derecha) -->
                    <div class="position-absolute top-0 end-0 m-2" style="z-index: 10;">
                        <div class="dropdown">
                            <button type="button" class="btn btn-sm btn-light rounded-circle shadow-sm border p-0 d-flex align-items-center justify-content-center" style="width: 32px; height: 32px;" data-bs-toggle="dropdown" aria-expanded="false" onclick="event.stopPropagation();" title="Acciones">
                                <i class="bi bi-three-dots-vertical fs-6 text-dark"></i>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                <li>
                                    <a class="dropdown-item py-2" href="#" onclick="event.stopPropagation(); openToolDetailModal(${Number(id_h)}); return false;">
                                        <i class="bi bi-eye me-2 text-primary"></i>Ver detalle
                                    </a>
                                </li>
                                <li>
                                    <a class="dropdown-item py-2" href="#" onclick="event.stopPropagation(); openDuplicarHerramientaModal(${Number(id_h)}); return false;">
                                        <i class="bi bi-files me-2 text-secondary"></i>Duplicar
                                    </a>
                                </li>
                                <li>
                                    <a class="dropdown-item py-2" href="#" onclick="event.stopPropagation(); openEditHerramientaModal(${Number(id_h)}); return false;">
                                        <i class="bi bi-pencil-square me-2 text-success"></i>Editar
                                    </a>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <div class="card-body p-3 d-flex flex-column">
                        ${fotoUrl ? `
                            <div class="rounded-3 mb-3 border overflow-hidden" style="height: 160px;">
                                <img src="${esc(fotoUrl)}" alt="${esc(h.nombre)}" style="width: 100%; height: 100%; object-fit: cover;">
                            </div>
                        ` : `
                            <div class="rounded-3 mb-3 bg-light d-flex align-items-center justify-content-center text-muted border" style="height: 160px;">
                                <i class="${perfil === 'administrativo' ? 'bi bi-briefcase' : 'bi bi-wrench-adjustable'} fs-1 opacity-25"></i>
                            </div>
                        `}

                        <div class="d-flex justify-content-between align-items-start mb-1 pe-4">
                            <h5 class="card-title fw-bold text-dark mb-0 ps-4">${esc(h.nombre)}</h5>
                            <span class="badge badge-${esc(h.estado)} shadow-sm px-2 py-1" style="font-size: 0.65rem; text-transform: uppercase;">${esc(formatStatus(h.estado))}</span>
                        </div>

                        <!-- Badge de perfil textual -->
                        <div class="ps-4 mb-2">
                            ${perfilBadgeHtml}
                        </div>

                        <div class="row g-2 mb-3 mt-auto">
                            <div class="col-6">
                                <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.65rem;">Asignado a</div>
                                <div class="text-dark fw-semibold small text-truncate"><i class="bi bi-person me-1 text-secondary"></i>${esc(asignadoAText)}</div>
                            </div>
                            <div class="col-6">
                                <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.65rem;">Ubicación Física</div>
                                <div class="text-dark fw-semibold small text-truncate"><i class="bi bi-geo-alt me-1 text-primary"></i>${esc(h.ubicacion || 'Sin ubicación')}</div>
                            </div>
                            <div class="col-6">
                                <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.65rem;">Marca / Medida</div>
                                <div class="text-dark fw-semibold small text-truncate">${esc(h.marca || '-')}${h.medida ? ' (' + esc(h.medida) + ')' : ''}</div>
                            </div>
                            <div class="col-6">
                                <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.65rem;">Costo</div>
                                <div class="text-success fw-bold small">${sanitizarCosto(h.costo) > 0 ? `$${sanitizarCosto(h.costo).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} MXN` : '-'}</div>
                            </div>
                        </div>

                        <div class="pt-2 border-top mt-1 d-flex justify-content-between align-items-center">
                            <span class="text-capitalize small fw-medium text-muted"><i class="bi bi-tag me-1"></i>${esc(h.categoria || 'General')}</span>
                        </div>
                    </div>
                </div>
            </div>`;
        });
    });

    container.innerHTML = html;
}



function toggleToolSelectionFromCard(id_h) {
    if (isToolInCanasta(id_h)) {
        eliminarDeCanasta(id_h);
    } else {
        agregarACanastaFromCard(id_h);
    }
}

// --- API Calls for Préstamos ---
window.prestamosListRaw = [];

async function loadPrestamos() {
    try {
        UI.showLoading();
        const response = await API.get('/prestamos/pendientes.php');
        if (response && response.data) {
            window.prestamosListRaw = response.data;
            renderPrestamos(window.prestamosListRaw, false);
        } else {
            window.prestamosListRaw = [];
            renderPrestamos([], false);
        }
    } catch (error) {
        window.prestamosListRaw = [];
        renderPrestamos([], false);
    } finally { UI.hideLoading(); }
}

function searchPrestamosLocal(query) {
    if (!query) {
        renderPrestamos(window.prestamosListRaw, false);
        return;
    }
    const filtered = window.prestamosListRaw.filter(p => {
        const e = (p.empleado || '').toLowerCase();
        const h = (p.herramienta || '').toLowerCase();
        const f = (p.fecha_prestamo || '').toLowerCase();
        const est = (p.estado || '').toLowerCase();
        const obs = (p.observaciones_prestamo || '').toLowerCase();
        return e.includes(query) || h.includes(query) || f.includes(query) || est.includes(query) || obs.includes(query);
    });
    renderPrestamos(filtered, true);
}

function renderPrestamos(prestamos, isSearch) {
    const container = document.getElementById('prestamosList');
    if (!container) return;
    container.innerHTML = '';
    
    if (!prestamos || prestamos.length === 0) {
        const msg = isSearch ? "No se encontraron préstamos con ese criterio." : "No hay préstamos pendientes.";
        container.innerHTML = `<div class="card" style="grid-column: 1 / -1;"><div class="card-body text-center text-secondary">${msg}</div></div>`;
        return;
    }
    
    const selectedDevoluciones = getDevolucionItems();
    const selectedCount = selectedDevoluciones.length;

    // Multi-selection toolbar for loan returns
    const toolbar = document.createElement('div');
    toolbar.className = 'col-12 mb-3';
    toolbar.innerHTML = `
        <div class="bg-white p-3 rounded-4 border shadow-sm d-flex flex-column flex-sm-row justify-content-between align-items-center gap-2">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-check2-square fs-5 text-primary"></i>
                <span class="fw-bold text-dark">Devolución Múltiple:</span>
                <span class="badge bg-primary rounded-pill px-3 py-2 fs-6" id="badgePrestamosDevolucionCount">${selectedCount} seleccionadas</span>
            </div>
            <div class="d-flex gap-2">
                ${selectedCount > 0 ? `
                    <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill" onclick="vaciarDevolucionSeleccion()"><i class="bi bi-x-circle me-1"></i>Deseleccionar todas</button>
                    <button type="button" class="btn btn-danger btn-sm rounded-pill px-3 fw-bold" onclick="openDevolverGrupoModalUI()"><i class="bi bi-box-arrow-in-left me-1"></i>Devolver Seleccionadas (${selectedCount})</button>
                ` : `
                    <button type="button" class="btn btn-outline-primary btn-sm rounded-pill" onclick="seleccionarTodosPrestamosDevolucion()"><i class="bi bi-check-all me-1"></i>Seleccionar todas</button>
                `}
            </div>
        </div>
    `;
    container.appendChild(toolbar);

    prestamos.forEach(p => {
        const pId = p.id_prestamo || p.id;
        const isSelected = isPrestamoSelectedForDevolucion(pId);
        const card = document.createElement('div');
        card.className = 'col-md-6 col-lg-4';
        const obsHtml = p.observaciones_prestamo ? `<p class="small text-muted mt-auto mb-3 text-center" style="display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;"><strong>Obs:</strong> ${esc(p.observaciones_prestamo)}</p>` : '<div class="mt-auto mb-3"></div>';
        const grupoBadge = p.id_grupo_prestamo ? `<span class="badge bg-primary text-white ms-1" style="font-size: 0.65rem;" title="Grupo de préstamo"><i class="bi bi-collection-fill me-1"></i>Lote</span>` : '';
        const grupoBtn = p.id_grupo_prestamo ? `<button class="btn btn-outline-secondary btn-sm rounded-pill mt-2 w-100 fw-semibold" style="font-size: 0.75rem;" onclick='openDevolverGrupoModal(${JSON.stringify(String(p.id_grupo_prestamo))})'><i class="bi bi-box-arrow-in-left me-1"></i>Devolver Todo el Grupo</button>` : '';

        const cardBgStyle = isSelected ? 'background-color: rgba(169, 55, 32, 0.04) !important; border: 2px solid var(--tc-primary) !important;' : '';

        card.innerHTML = `
            <div class="card h-100 module-card border-0 shadow-sm position-relative" style="${cardBgStyle}">
                <!-- Gallery Checkbox Top-Left -->
                <div class="position-absolute top-0 start-0 m-3" style="z-index: 10;">
                    <div class="cursor-pointer" onclick="event.stopPropagation(); togglePrestamoDevolucionSelection(${pId});" title="${isSelected ? 'Deseleccionar' : 'Seleccionar para devolución'}">
                        <div class="rounded-3 d-flex align-items-center justify-content-center shadow-sm" style="width: 28px; height: 28px; background-color: ${isSelected ? 'var(--tc-primary)' : '#ffffff'}; border: 2px solid ${isSelected ? 'var(--tc-primary)' : '#9ca3af'}; transition: all 0.2s ease;">
                            ${isSelected ? '<i class="bi bi-check-lg text-white fw-bold fs-6"></i>' : ''}
                        </div>
                    </div>
                </div>

                <div class="card-body p-4 d-flex flex-column">
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div class="ps-4">
                            <span class="badge bg-warning text-dark shadow-sm px-2 py-1 small fw-bold">PENDIENTE</span>
                            ${grupoBadge}
                        </div>
                        <span class="small text-muted fw-bold"><i class="bi bi-calendar3 me-1"></i>${esc(p.fecha_prestamo || '-')}</span>
                    </div>
                    <div class="bg-light rounded-circle p-3 text-primary mx-auto mb-3" style="width: 64px; height: 64px; display: flex; align-items: center; justify-content: center;">
                        <i class="bi bi-person-badge fs-3"></i>
                    </div>
                    <h3 class="card-title text-center text-dark fw-bold mb-1" style="font-size: 1.1rem;">${esc(p.empleado || `Emp: ${p.id_empleado}`)}</h3>
                    <p class="text-center text-primary small mb-3 fw-semibold">${esc(p.herramienta || `Herr: ${p.id_herramienta}`)}</p>
                    
                    ${obsHtml}
                    
                    <button class="btn btn-primary w-100 fw-semibold rounded-pill py-2" onclick='openDevolverModal(${JSON.stringify(p).replace(/'/g, "&apos;")})'>
                        <i class="bi bi-arrow-return-left me-2"></i>Devolver Individual
                    </button>
                    ${grupoBtn}
                </div>
            </div>
        `;
        container.appendChild(card);
    });
}


window.empleadosListRaw = [];

// --- API Calls for Mecánicos ---
async function loadMecanicosAsignacion() {
    try {
        const response = await API.get('/usuarios/listar_mecanicos.php');
        if (response && response.success && response.data) {
            const mecanicos = response.data;
            
            // Populating checkboxes container for register modal
            const checkboxContainer = document.getElementById('h_mecanicos_checkboxes_container');
            if (checkboxContainer) {
                if (mecanicos.length === 0) {
                    checkboxContainer.innerHTML = '<div class="alert alert-light text-center mb-0 small">No hay mecánicos activos en este Centro Operativo.</div>';
                } else {
                    checkboxContainer.innerHTML = '';
                    mecanicos.forEach(m => {
                        const label = document.createElement('label');
                        label.className = 'd-flex align-items-center gap-2 mb-2 p-2 border rounded cursor-pointer bg-light hover-shadow';
                        const uIdNum = Number(m.id_usuario);
                        label.innerHTML = `
                            <input type="checkbox" class="form-check-input mt-0 mechanic-assignment-checkbox" value="${uIdNum}">
                            <div class="small fw-semibold text-dark mb-0">${esc(m.nombre)}</div>
                        `;
                        checkboxContainer.appendChild(label);
                    });

                    // Enlazar eventos para actualizar el contador
                    const checkboxes = checkboxContainer.querySelectorAll('.mechanic-assignment-checkbox');
                    checkboxes.forEach(cb => {
                        cb.addEventListener('change', () => updateMecanicosSelectedCounter());
                    });
                    updateMecanicosSelectedCounter();
                }
            }

            // Populating select dropdown for edit modal
            const selectEdit = document.getElementById('edit_h_id_mecanico');
            if (selectEdit) {
                selectEdit.innerHTML = '<option value="">Seleccione un mecánico...</option>';
                mecanicos.forEach(m => {
                    const option = document.createElement('option');
                    option.value = m.id_usuario;
                    option.textContent = m.nombre;
                    selectEdit.appendChild(option);
                });
            }
        }
    } catch (error) {
        console.error("Error cargando mecánicos:", error);
    }
}

// --- API Calls for Herramientas Categories ---
async function loadCategoriasHerramientas() {
    try {
        const response = await API.get('/categorias/listar_herramientas.php');
        const categories = obtenerCategoriasHerramientas(response && response.data);
        const selects = [document.getElementById('h_categoria'), document.getElementById('edit_h_categoria')];
        
        selects.forEach(select => {
            if (select) {
                select.innerHTML = '<option value="">Seleccione una categoría...</option>';
                categories.forEach(cat => {
                    const option = document.createElement('option');
                    option.value = cat.id_categoria_herramienta;
                    option.textContent = cat.nombre;
                    select.appendChild(option);
                });
            }
        });
    } catch (error) {
        console.error("Error cargando categorías de herramientas:", error);
        const selects = [document.getElementById('h_categoria'), document.getElementById('edit_h_categoria')];
        selects.forEach(select => {
            if (select) {
                select.innerHTML = '<option value="">Seleccione una categoría...</option>';
                obtenerCategoriasHerramientas(null).forEach(cat => {
                    const option = document.createElement('option');
                    option.value = cat.id_categoria_herramienta;
                    option.textContent = cat.nombre;
                    select.appendChild(option);
                });
            }
        });
    }
}

window.showMassRegistrationConfirmation = function(toolName, toolMarca, selectedUnitsList, targetLabel = 'unidades') {
    return new Promise((resolve) => {
        // Clean up any existing one
        const oldModal = document.getElementById('mass_registration_confirm_modal');
        if (oldModal) oldModal.remove();

        // Create container overlay
        const overlay = document.createElement('div');
        overlay.id = 'mass_registration_confirm_modal';
        overlay.className = 'modal-overlay active';
        overlay.style.zIndex = '2000';

        // Build premium content card
        overlay.innerHTML = `
            <div class="modal shadow-lg border-0 rounded-4" style="max-width: 500px; width: 95%;">
                <div class="modal-header bg-dark text-white p-3 p-sm-4 border-0 d-flex justify-content-between align-items-center" style="border-radius: 12px 12px 0 0;">
                    <h5 class="modal-title text-white mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-exclamation-circle-fill text-warning fs-4"></i>
                        <span class="fw-bold text-white">Confirmar Registro Masivo</span>
                    </h5>
                    <button class="modal-close text-white border-0 bg-transparent fs-4" id="btn_confirm_mass_close_x" style="outline: none;">&times;</button>
                </div>
                <div class="modal-body p-4 bg-white">
                    <p class="text-dark mb-1">Se dará de alta y asignará la siguiente herramienta:</p>
                    <div class="mb-3 p-3 bg-light rounded border border-light-subtle">
                        <h6 class="fw-bold mb-1 text-dark">${esc(toolName)}</h6>
                        <small class="text-secondary d-block">Marca: ${esc(toolMarca || 'S/M')}</small>
                    </div>

                    <p class="text-dark mb-1">A los siguientes <strong>${selectedUnitsList.length} ${esc(targetLabel)}</strong>:</p>
                    <div class="mb-3 p-3 border rounded bg-white shadow-sm overflow-auto" style="max-height: 140px;">
                        <ul class="list-unstyled mb-0 d-flex flex-column gap-2">
                            ${selectedUnitsList.map(u => `
                                <li class="d-flex align-items-center gap-2 small text-dark">
                                    <i class="bi bi-check-circle-fill text-success fs-6"></i>
                                    <span>${esc(u)}</span>
                                </li>
                            `).join('')}
                        </ul>
                    </div>

                    <div class="alert alert-warning border-warning-subtle text-dark py-2 px-3 mb-4 rounded-3 d-flex align-items-center gap-2" style="font-size: 0.85rem;">
                        <i class="bi bi-info-circle-fill text-warning fs-5"></i>
                        <div>
                            Se crearán <strong>${selectedUnitsList.length} herramientas físicas independientes</strong> a nivel de base de datos.
                        </div>
                    </div>

                    <div class="d-flex gap-2 justify-content-end">
                        <button type="button" class="btn btn-light px-4 py-2 fw-semibold" id="btn_confirm_mass_cancel">Cancelar</button>
                        <button type="button" class="btn btn-primary px-4 py-2 fw-semibold" id="btn_confirm_mass_save">Registrar ${selectedUnitsList.length} herramientas</button>
                    </div>
                </div>
            </div>
        `;

        document.body.appendChild(overlay);

        // Bind events
        const cancelBtn = overlay.querySelector('#btn_confirm_mass_cancel');
        const confirmBtn = overlay.querySelector('#btn_confirm_mass_save');
        const closeX = overlay.querySelector('#btn_confirm_mass_close_x');

        const cleanupAndResolve = (result) => {
            overlay.remove();
            resolve(result);
        };

        cancelBtn.addEventListener('click', () => cleanupAndResolve(false));
        closeX.addEventListener('click', () => cleanupAndResolve(false));
        confirmBtn.addEventListener('click', () => cleanupAndResolve(true));
    });
};

let isSubmittingHerramientaCreate = false;
let isSubmittingHerramientaEdit = false;

// --- Forms Submission Handlers ---
async function handleAddHerramienta(e) {
    e.preventDefault();

    if (isSubmittingHerramientaCreate) {
        return;
    }
    
    const user = Auth.getUser();
    let finalUbicacion = document.getElementById('h_ubicacion').value;
    
    const isContextUnidad = window.addHerramientaModo === 'asignar_a_unidad';
    
    const isOficina = document.querySelector('input[name="h_asignacion"][value="oficina"]')?.checked;
    const isMecanico = document.querySelector('input[name="h_asignacion"][value="mecanico"]')?.checked;
    const isEmpleado = document.querySelector('input[name="h_asignacion"][value="empleado"]')?.checked;
    const isUnidad = document.querySelector('input[name="h_asignacion"][value="unidad"]')?.checked;

    let targetIdsMecanicos = [];
    let targetIdsEmpleados = [];
    let targetIdsUnidades = [];

    if (isContextUnidad) {
        const checkedUnitCbs = document.querySelectorAll('#h_unidades_checkboxes_container .unit-assignment-checkbox:checked');
        if (checkedUnitCbs.length === 0) {
            UI.showToast("Seleccione al menos una unidad para la asignación", "warning");
            return;
        }
        checkedUnitCbs.forEach(cb => targetIdsUnidades.push(cb.value));
    } else {
        if (user && user.rol === 'mecanico') {
            targetIdsMecanicos.push(user.id_usuario);
        } else {
            if (isMecanico) {
                const checkedMecCbs = document.querySelectorAll('#h_mecanicos_checkboxes_container .mechanic-assignment-checkbox:checked');
                if (checkedMecCbs.length === 0) {
                    UI.showToast("Seleccione al menos un mecánico para asignar la herramienta", "warning");
                    return;
                }
                checkedMecCbs.forEach(cb => targetIdsMecanicos.push(cb.value));
            }
            if (isEmpleado) {
                const checkedEmpCbs = document.querySelectorAll('#h_empleados_checkboxes_container .employee-assignment-checkbox:checked');
                if (checkedEmpCbs.length === 0) {
                    UI.showToast("Seleccione al menos un empleado para asignar la herramienta", "warning");
                    return;
                }
                checkedEmpCbs.forEach(cb => targetIdsEmpleados.push(cb.value));
            }
            if (isUnidad) {
                const checkedUnitCbs = document.querySelectorAll('#h_unidades_checkboxes_container .unit-assignment-checkbox:checked');
                if (checkedUnitCbs.length === 0) {
                    UI.showToast("Seleccione al menos una unidad para la asignación", "warning");
                    return;
                }
                checkedUnitCbs.forEach(cb => targetIdsUnidades.push(cb.value));
            }
        }
    }

    if (targetIdsUnidades.length > 1) {
        // Collect labels for selected units
        const selectedLabels = [];
        const checkedUnitCbs = document.querySelectorAll('#h_unidades_checkboxes_container .unit-assignment-checkbox:checked');
        checkedUnitCbs.forEach(cb => {
            const parentLabel = cb.closest('label');
            const textEl = parentLabel ? parentLabel.querySelector('.small') : null;
            selectedLabels.push(textEl ? textEl.textContent.trim() : `Unidad ID ${cb.value}`);
        });

        const toolName = document.getElementById('h_nombre').value;
        const toolMarca = document.getElementById('h_marca').value;

        // Show mass confirmation dialog
        const confirmed = await window.showMassRegistrationConfirmation(toolName, toolMarca, selectedLabels, 'unidades');
        if (!confirmed) {
            return;
        }
    } else if (targetIdsMecanicos.length > 1) {
        // Collect labels for selected mechanics
        const selectedLabels = [];
        const checkedMecCbs = document.querySelectorAll('#h_mecanicos_checkboxes_container .mechanic-assignment-checkbox:checked');
        checkedMecCbs.forEach(cb => {
            const parentLabel = cb.closest('label');
            const textEl = parentLabel ? parentLabel.querySelector('.small') : null;
            selectedLabels.push(textEl ? textEl.textContent.trim() : `Mecánico ID ${cb.value}`);
        });

        const toolName = document.getElementById('h_nombre').value;
        const toolMarca = document.getElementById('h_marca').value;

        // Show mass confirmation dialog for mechanics
        const confirmed = await window.showMassRegistrationConfirmation(toolName, toolMarca, selectedLabels, 'mecánicos');
        if (!confirmed) {
            return;
        }
    } else if (targetIdsEmpleados.length > 1) {
        // Collect labels for selected employees
        const selectedLabels = [];
        const checkedEmpCbs = document.querySelectorAll('#h_empleados_checkboxes_container .employee-assignment-checkbox:checked');
        checkedEmpCbs.forEach(cb => {
            const parentLabel = cb.closest('label');
            const textEl = parentLabel ? parentLabel.querySelector('.small') : null;
            selectedLabels.push(textEl ? textEl.textContent.trim() : `Empleado ID ${cb.value}`);
        });

        const toolName = document.getElementById('h_nombre').value;
        const toolMarca = document.getElementById('h_marca').value;

        // Show mass confirmation dialog for employees
        const confirmed = await window.showMassRegistrationConfirmation(toolName, toolMarca, selectedLabels, 'empleados');
        if (!confirmed) {
            return;
        }
    }

    // Validar costo defensivamente (debe ser >= 0)
    const costoInput = document.getElementById('h_costo').value;
    const costoValidado = Math.max(0, parseFloat(costoInput) || 0);

    const formData = new FormData();
    formData.append('id_categoria_herramienta', document.getElementById('h_categoria').value);
    formData.append('nombre', document.getElementById('h_nombre').value);
    formData.append('medida', document.getElementById('h_medida').value);
    formData.append('marca', document.getElementById('h_marca').value);
    formData.append('descripcion', document.getElementById('h_descripcion').value);
    formData.append('ubicacion', finalUbicacion);
    formData.append('estado', 'disponible');
    formData.append('costo', costoValidado);
    formData.append('fecha_registro', document.getElementById('h_fecha_registro').value);

    if (targetIdsUnidades.length > 0) {
        formData.append('nuevo_destino', 'unidad');
        targetIdsUnidades.forEach(id => formData.append('ids_unidades[]', id));
    }
    if (targetIdsMecanicos.length > 0) {
        formData.append('nuevo_destino', 'mecanico');
        targetIdsMecanicos.forEach(id => formData.append('ids_mecanicos[]', id));
    }
    if (targetIdsEmpleados.length > 0) {
        formData.append('nuevo_destino', 'empleado');
        targetIdsEmpleados.forEach(id => formData.append('ids_empleados[]', id));
        formData.append('observaciones_asignacion', document.getElementById('h_asignacion_obs').value || '');
    }

    if (window.selectedAddFotoFile) {
        formData.append('foto', window.selectedAddFotoFile);
    }

    const submitBtn = document.querySelector('#addHerramientaForm button[type="submit"]');
    isSubmittingHerramientaCreate = true;
    if (submitBtn) submitBtn.disabled = true;

    try {
        UI.showLoading();
        const response = await API.post('/herramientas/crear.php', formData);
        if (response && response.success) {
            if (targetIdsUnidades.length > 0) {
                if (targetIdsUnidades.length > 1) {
                    UI.showToast(`Se registraron ${targetIdsUnidades.length} herramientas correctamente. Cada herramienta fue asignada a su unidad correspondiente.`, 'success');
                } else {
                    UI.showToast('Herramienta registrada y asignada a la unidad correctamente', 'success');
                }
            } else if (targetIdsMecanicos.length > 0) {
                UI.showToast('Herramienta(s) registrada(s) y asignada(s) al(los) mecánico(s) correctamente', 'success');
            } else if (targetIdsEmpleados.length > 0) {
                UI.showToast('Herramienta(s) registrada(s) y asignada(s) al(los) empleado(s) correctamente', 'success');
            } else {
                UI.showToast('Herramienta registrada correctamente', 'success');
            }
            
            closeAddHerramientaModal();
            const form = document.getElementById('addHerramientaForm');
            if (form) form.reset();
            window.selectedAddFotoFile = null;
            const addFotoPreview = document.getElementById('h_foto_preview');
            if (addFotoPreview) addFotoPreview.classList.add('d-none');
            
            // Recargar listas dinámicamente según la página actual
            if (typeof cargarHerramientasUnidad === 'function' && window.unidadActualId) {
                cargarHerramientasUnidad(window.unidadActualId);
            }
            if (typeof loadHerramientas === 'function') {
                loadHerramientas();
            }
        }
    } catch (error) {
        console.error("Error creating tool:", error);
    } finally {
        isSubmittingHerramientaCreate = false;
        if (submitBtn) submitBtn.disabled = false;
        UI.hideLoading();
    }
}

async function handleEditHerramienta(e) {
    e.preventDefault();

    if (isSubmittingHerramientaEdit) {
        return;
    }
    
    const nuevoDestinoSelected = document.querySelector('input[name="edit_h_asignacion"]:checked')?.value || 'oficina';
    const initialType = window.editingToolInitialType || 'oficina';
    const isAssignmentTouched = !!window.editingToolAssignmentUserTouched || (nuevoDestinoSelected !== initialType);
    const nuevoDestino = isAssignmentTouched ? nuevoDestinoSelected : initialType;

    const idMecanico = document.getElementById('edit_h_id_mecanico').value;
    const idEmpleado = document.getElementById('edit_h_id_empleado').value;
    const obsReasignacion = document.getElementById('edit_h_asignacion_obs')?.value || '';
    
    if (isAssignmentTouched && nuevoDestino === 'mecanico') {
        const checkedMecCbs = document.querySelectorAll('#edit_h_mecanicos_checkboxes_container .mechanic-assignment-checkbox:checked');
        if (checkedMecCbs.length === 0 && !idMecanico) {
            UI.showToast("Seleccione al menos un mecánico para el nuevo destino", "warning");
            return;
        }
    }
    if (isAssignmentTouched && nuevoDestino === 'empleado') {
        const checkedEmpCbs = document.querySelectorAll('#edit_h_empleados_checkboxes_container .employee-assignment-checkbox:checked');
        if (checkedEmpCbs.length === 0 && !idEmpleado) {
            UI.showToast("Seleccione al menos un empleado para el nuevo destino", "warning");
            return;
        }
    }
    if (isAssignmentTouched && nuevoDestino === 'unidad') {
        const checkedUnitCbs = document.querySelectorAll('#edit_h_unidades_checkboxes_container .unit-assignment-checkbox:checked');
        if (checkedUnitCbs.length === 0) {
            UI.showToast("Seleccione al menos una unidad para el nuevo destino", "warning");
            return;
        }
    }

    const costoEditInput = document.getElementById('edit_h_costo').value;
    const costoEditValidado = Math.max(0, parseFloat(costoEditInput) || 0);

    const formData = new FormData();
    formData.append('id_herramienta', document.getElementById('edit_h_id').value);
    formData.append('nombre', document.getElementById('edit_h_nombre').value);
    formData.append('id_categoria_herramienta', document.getElementById('edit_h_categoria').value);
    formData.append('cambiar_asignacion', isAssignmentTouched ? '1' : '0');
    formData.append('nuevo_destino', nuevoDestino);

    if (nuevoDestino === 'unidad') {
        const checkedUnitCbs = document.querySelectorAll('#edit_h_unidades_checkboxes_container .unit-assignment-checkbox:checked');
        if (checkedUnitCbs.length > 0) {
            checkedUnitCbs.forEach(cb => formData.append('ids_unidades[]', cb.value));
        } else if (window.editingToolInitialHolderId) {
            formData.append('ids_unidades[]', window.editingToolInitialHolderId);
        }
    }
    if (nuevoDestino === 'mecanico') {
        const checkedMecCbs = document.querySelectorAll('#edit_h_mecanicos_checkboxes_container .mechanic-assignment-checkbox:checked');
        if (checkedMecCbs.length > 0) {
            checkedMecCbs.forEach(cb => formData.append('ids_mecanicos[]', cb.value));
        } else if (idMecanico || window.editingToolInitialHolderId) {
            formData.append('id_mecanico', idMecanico || window.editingToolInitialHolderId);
            formData.append('ids_mecanicos[]', idMecanico || window.editingToolInitialHolderId);
        }
    }
    if (nuevoDestino === 'empleado') {
        const checkedEmpCbs = document.querySelectorAll('#edit_h_empleados_checkboxes_container .employee-assignment-checkbox:checked');
        if (checkedEmpCbs.length > 0) {
            checkedEmpCbs.forEach(cb => formData.append('ids_empleados[]', cb.value));
        } else if (idEmpleado || window.editingToolInitialHolderId) {
            formData.append('id_empleado', idEmpleado || window.editingToolInitialHolderId);
            formData.append('ids_empleados[]', idEmpleado || window.editingToolInitialHolderId);
        }
    }
    
    formData.append('observaciones_reasignacion', obsReasignacion);

    formData.append('medida', document.getElementById('edit_h_medida').value);
    formData.append('marca', document.getElementById('edit_h_marca').value);
    formData.append('descripcion', document.getElementById('edit_h_descripcion').value);
    formData.append('ubicacion', document.getElementById('edit_h_ubicacion').value);
    formData.append('costo', costoEditValidado);
    formData.append('fecha_registro', document.getElementById('edit_h_fecha_registro').value);

    if (window.selectedEditFotoFile) {
        formData.append('foto', window.selectedEditFotoFile);
    } else if (window.userRequestedRemoveEditFoto === true) {
        formData.append('eliminar_foto', '1');
    }

    const submitBtn = document.querySelector('#editHerramientaForm button[type="submit"]');
    isSubmittingHerramientaEdit = true;
    if (submitBtn) submitBtn.disabled = true;

    try {
        UI.showLoading();
        const response = await API.post('/herramientas/editar.php', formData);
        if (response && response.success) {
            UI.showToast('Herramienta y asignación actualizadas correctamente', 'success');
            closeEditHerramientaModal();
            window.selectedEditFotoFile = null;
            if (typeof loadHerramientas === 'function') loadHerramientas();
            if (typeof loadHerramientasAsignadas === 'function') loadHerramientasAsignadas();
            if (typeof cargarHerramientasUnidad === 'function' && window.unidadActualId) {
                cargarHerramientasUnidad(window.unidadActualId);
            }

            const origin = new URLSearchParams(window.location.search).get('origin');
            if (origin === 'notification') {
                setTimeout(() => {
                    window.location.href = 'notificaciones.html';
                }, 600);
            }
        }
    } catch (error) {
        console.error("Error al actualizar la herramienta:", error);
    } finally {
        isSubmittingHerramientaEdit = false;
        if (submitBtn) submitBtn.disabled = false;
        UI.hideLoading();
    }
}
async function handlePrestar(e) {
    e.preventDefault();
    
    let idEmpleado = document.getElementById('p_id_empleado')?.value || null;
    const containerNew = document.getElementById('container_new_empleado_loan');
    const isNewEmployee = containerNew && containerNew.style.display !== 'none';
    try {
        // Step 1: Create employee if needed
        if (isNewEmployee) {
            const empNombreInput = document.getElementById('p_new_emp_nombre');
            const empNombre = empNombreInput ? empNombreInput.value.trim() : '';
            const empPuestoInput = document.getElementById('p_new_emp_puesto');
            const empPuesto = empPuestoInput ? empPuestoInput.value.trim() : '';
            const empTelefonoInput = document.getElementById('p_new_emp_telefono');
            const empTelefono = empTelefonoInput ? empTelefonoInput.value.trim() : '';

            if (!empNombre) {
                UI.showToast('Por favor ingrese el nombre completo del empleado a registrar.', 'warning');
                return;
            }

            UI.showLoading();
            const empPayload = {
                nombre: empNombre,
                puesto: empPuesto,
                telefono: empTelefono,
                estado: 'activo'
            };
            empResponse = await API.post('/empleados/crear.php', empPayload);

            if (empResponse && empResponse.success && empResponse.data) {
                idEmpleado = empResponse.data.id_empleado || empResponse.data.id;

                // Subir foto vía subir_foto.php siempre
                if (window.selectedPEmpFotoFile && idEmpleado) {
                    try {
                        const formDataFoto = new FormData();
                        formDataFoto.append('id_empleado', idEmpleado);
                        formDataFoto.append('foto', window.selectedPEmpFotoFile);
                        await API.post('/empleados/subir_foto.php', formDataFoto);
                    } catch (fErr) {
                        console.warn("Error en subida de foto de empleado rápido:", fErr);
                    }
                }

                const hiddenInput = document.getElementById('p_id_empleado');
                const displayInput = document.getElementById('p_id_empleado_display');
                if (hiddenInput) hiddenInput.value = idEmpleado;
                if (displayInput) displayInput.value = empNombre;
                window.selectedPEmpFotoFile = null;
                updatePEmpPhotoUI(null);
            } else {
                return; // Error toast shown by API.js
            }
        } else {
            UI.showLoading();
        }

        if (!idEmpleado) {
            UI.showToast('Selecciona un empleado responsable del préstamo.', 'warning');
            return;
        }

        // Step 2: Create loan
        const payload = {
            id_herramienta: document.getElementById('p_id_herramienta').value,
            id_empleado: idEmpleado,
            observaciones_prestamo: document.getElementById('p_observaciones').value
        };
        
        const response = await API.post('/prestamos/prestar.php', payload);
        if (response && response.success) {
            UI.showToast('Préstamo registrado exitosamente', 'success');
            closePrestarModal();
            loadHerramientas();
            loadPrestamos();
            switchTab('prestamos');
        }
    } catch (error) {
        console.error("Error in handlePrestar:", error);
    } finally { 
        UI.hideLoading(); 
    }
}

async function handleDevolver(e) {
    e.preventDefault();

    const estado = document.getElementById('d_estado').value;
    if (estado === 'danada' || estado === 'extraviada') {
        const confirmMsg = `¿Está seguro que desea marcar la herramienta como ${estado.toUpperCase()}? Esta acción afectará el inventario general.`;
        if (!confirm(confirmMsg)) return;
    }

    const payload = {
        id_prestamo: document.getElementById('d_id_prestamo').value,
        estado: estado,
        observaciones_devolucion: document.getElementById('d_observaciones').value
    };

    try {
        UI.showLoading();
        const response = await API.post('/prestamos/devolver.php', payload);
        if (response && response.success) {
            UI.showToast('Devolución procesada correctamente', 'success');
            closeDevolverModal();
            loadHerramientas();
            loadPrestamos();
        }
    } catch (error) {
        console.error("Error in handleDevolver:", error);
    } finally { UI.hideLoading(); }
}

window.openEmpleadoHistoryModal = async function(id_e, nombre) {
    document.getElementById('history_e_nombre_title').textContent = `Historial de Préstamos: ${nombre}`;
    document.getElementById('empleadoHistoryModal').classList.add('active');
    await renderEmpleadoHistory(id_e);
};

window.closeEmpleadoHistoryModal = function() {
    document.getElementById('empleadoHistoryModal').classList.remove('active');
};

async function renderEmpleadoHistory(id_e) {
    const container = document.getElementById('empleadoHistoryContent');
    container.innerHTML = '<div class="text-center py-4 text-secondary">Cargando historial...</div>';
    
    try {
        const response = await API.get(`/prestamos/historial_empleado.php?id=${id_e}`);
        if (response && response.success) {
            const history = response.data || [];
            container.innerHTML = '';
            
            if (history.length === 0) {
                container.innerHTML = '<div class="text-center py-4 text-secondary">Este empleado no tiene historial de préstamos.</div>';
                return;
            }
            
            history.forEach(p => {
                const card = document.createElement('div');
                card.className = 'card mb-3';
                card.style.border = '1px solid #eee';
                
                card.innerHTML = `
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h4 style="margin: 0; font-size: 1rem; color: var(--primary-color);">${esc(p.herramienta)}</h4>
                            <span class="badge badge-${esc(p.estado)}">${esc(formatStatus(p.estado))}</span>
                        </div>
                        <div class="text-secondary small">
                            <strong>Marca/Medida:</strong> ${esc(p.marca || '-')} / ${esc(p.medida || '-')} <br>
                            <strong>Préstamo:</strong> ${esc(p.fecha_prestamo)} <br>
                            ${p.fecha_devolucion ? `<strong>Devolución:</strong> ${esc(p.fecha_devolucion)} <br>` : ''}
                            ${p.observaciones_prestamo ? `<strong>Obs. Préstamo:</strong> ${esc(p.observaciones_prestamo)} <br>` : ''}
                            ${p.observaciones_devolucion ? `<strong>Obs. Devolución:</strong> ${esc(p.observaciones_devolucion)}` : ''}
                        </div>
                    </div>
                `;
                container.appendChild(card);
            });
        }
    } catch (error) {
        container.innerHTML = '<div class="text-center py-4 text-danger">Error al cargar el historial.</div>';
    }
}

// --- Gestión de Asignaciones (Permanentes) a Empleados ---
let currentEmpleadoAsignadas = [];

window.openEmpleadoAsignadasModal = async function(id_e, nombre) {
    document.getElementById('asignadas_e_nombre_title').textContent = `Herramientas Asignadas: ${nombre}`;
    document.getElementById('empleadoAsignadasModal').classList.add('active');
    await renderEmpleadoAsignadas(id_e);
};

window.closeEmpleadoAsignadasModal = function() {
    document.getElementById('empleadoAsignadasModal').classList.remove('active');
};

async function renderEmpleadoAsignadas(id_e) {
    const tbody = document.getElementById('empleadoAsignadasTableBody');
    tbody.innerHTML = '<tr><td colspan="5" class="text-center py-4 text-secondary">Cargando herramientas...</td></tr>';
    
    try {
        const response = await API.get(`/herramientas_asignadas/listar.php?id_empleado=${id_e}`);
        if (response && response.success) {
            currentEmpleadoAsignadas = response.data || [];
            tbody.innerHTML = '';
            
            if (currentEmpleadoAsignadas.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" class="text-center py-4 text-secondary">Este empleado no tiene herramientas asignadas.</td></tr>';
                return;
            }
            
            currentEmpleadoAsignadas.forEach(item => {
                const tr = document.createElement('tr');
                const date = formatApiDate(item.fecha_asignacion);
                const idAsignacion = item.id;
                
                tr.innerHTML = `
                    <td class="fw-semibold text-dark">${esc(item.herramienta_nombre)} <br><small class="text-muted fw-normal">${esc(item.herramienta_marca || 'S/M')}</small></td>
                    <td><span class="badge bg-light text-dark border">${esc(item.numero_interno || item.id_herramienta)}</span></td>
                    <td>${esc(date)}</td>
                    <td class="text-muted small" style="max-width: 200px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">${esc(item.observaciones || 'Sin observaciones')}</td>
                    <td class="text-end">
                        <button class="btn btn-sm btn-outline-info" onclick="closeEmpleadoAsignadasModal(); openToolDetailModal(${Number(item.id_herramienta)})" title="Consultar más información"><i class="bi bi-info-circle"></i></button>
                        <button class="btn btn-sm btn-outline-secondary mx-1" onclick="closeEmpleadoAsignadasModal(); openEditHerramientaModal(${Number(item.id_herramienta)})" title="Editar Herramienta Completa"><i class="bi bi-pencil"></i></button>
                        <button class="btn btn-sm btn-outline-primary" onclick="openReasignarModal(${Number(idAsignacion)}, ${JSON.stringify(String(item.herramienta_nombre || '')).replace(/"/g, '&quot;')})" title="Reasignar"><i class="bi bi-person-lines-fill"></i></button>
                        <button class="btn btn-sm btn-outline-danger ms-1" onclick="handleEliminarAsignacion(${Number(idAsignacion)})" title="Retirar/Eliminar asignación"><i class="bi bi-trash"></i></button>
                    </td>
                `;
                tbody.appendChild(tr);
            });
        }
    } catch (error) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center py-4 text-danger">Error al cargar las herramientas.</td></tr>';
    }
}

function formatApiDate(value) {
    if (!value) return '-';
    const [datePart] = String(value).split(' ');
    const [year, month, day] = datePart.split('-');
    return year && month && day ? `${day}/${month}/${year}` : String(value);
}

// Reasignar
window.openReasignarModal = function(id_asignacion, nombre_herramienta) {
    document.getElementById('reasignarForm').reset();
    document.getElementById('r_id_asignacion').value = id_asignacion;
    document.getElementById('r_herramienta_nombre').textContent = nombre_herramienta;
    document.getElementById('reasignarModal').classList.add('active');
};
window.closeReasignarModal = function() {
    document.getElementById('reasignarModal').classList.remove('active');
};
const reasignarFormEl = document.getElementById('reasignarForm');
if (reasignarFormEl) reasignarFormEl.addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
        id: document.getElementById('r_id_asignacion').value,
        nuevo_id_empleado: document.getElementById('r_nuevo_empleado').value,
        observaciones: document.getElementById('r_observaciones').value
    };
    try {
        UI.showLoading();
        const res = await API.post('/herramientas_asignadas/reasignar.php', payload);
        if (res && res.success) {
            UI.showToast(res.message, 'success');
            closeReasignarModal();
            // Recargar modal actual y lista principal
            const currentEmpId = currentEmpleadoAsignadas.length > 0 ? currentEmpleadoAsignadas[0].id_empleado : null;
            if (currentEmpId) renderEmpleadoAsignadas(currentEmpId);
            loadHerramientas();
        }
    } catch (error) {} finally { UI.hideLoading(); }
});

// Editar Asignación
window.openEditarAsignacionModal = function(id_asignacion, nombre_herramienta, obs) {
    document.getElementById('editarAsignacionForm').reset();
    document.getElementById('ea_id_asignacion').value = id_asignacion;
    document.getElementById('ea_herramienta_nombre').textContent = nombre_herramienta;
    document.getElementById('ea_observaciones').value = obs;
    document.getElementById('editarAsignacionModal').classList.add('active');
};
window.closeEditarAsignacionModal = function() {
    document.getElementById('editarAsignacionModal').classList.remove('active');
};
const editarAsignacionFormEl = document.getElementById('editarAsignacionForm');
if (editarAsignacionFormEl) editarAsignacionFormEl.addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
        id: document.getElementById('ea_id_asignacion').value,
        observaciones: document.getElementById('ea_observaciones').value
    };
    try {
        UI.showLoading();
        const res = await API.post('/herramientas_asignadas/editar.php', payload);
        if (res && res.success) {
            UI.showToast(res.message, 'success');
            closeEditarAsignacionModal();
            const currentEmpId = currentEmpleadoAsignadas.length > 0 ? currentEmpleadoAsignadas[0].id_empleado : null;
            if (currentEmpId) renderEmpleadoAsignadas(currentEmpId);
        }
    } catch (error) {} finally { UI.hideLoading(); }
});

// Eliminar Asignación
window.handleEliminarAsignacion = async function(id_asignacion) {
    try {
        UI.showLoading();
        const res = await API.post('/herramientas_asignadas/eliminar.php', { id: id_asignacion });
        if (res && res.success) {
            UI.showToast(res.message, 'success');
            const currentEmpId = currentEmpleadoAsignadas.length > 0 ? currentEmpleadoAsignadas[0].id_empleado : null;
            if (currentEmpId) renderEmpleadoAsignadas(currentEmpId);
            loadHerramientas();
        }
    } catch (error) {} finally { UI.hideLoading(); }
};

// Helpers
function formatStatus(status) {
    if (!status) return 'Desconocido';
    const dict = {
        'disponible': 'Disponible',
        'prestada': 'Prestada',
        'danada': 'Dañada',
        'extraviada': 'Extraviada',
        'inactiva': 'Inactiva',
        'mantenimiento': 'Mantenimiento',
        'devuelta': 'Devuelta',
        'recuperada': 'Recuperada',
        'repuesta': 'Repuesta',
        'reparada': 'Reparada',
        'asignada_empleado': 'Asig. Empleado'
    };
    return dict[status] || status.toUpperCase();
}

function promptAdminDeleteTool() {
    const input = document.getElementById('adminDeleteInput');
    const confirmBtn = document.getElementById('adminDeleteConfirmBtn');
    if (input) input.value = '';
    if (confirmBtn) confirmBtn.disabled = true;
    
    if (input) {
        input.oninput = function() {
            confirmBtn.disabled = (input.value.trim() !== 'ELIMINAR');
        };
    }
    
    document.getElementById('adminDeleteModal').classList.add('active');
}

function closeAdminDeleteModal() {
    document.getElementById('adminDeleteModal').classList.remove('active');
}

async function executeAdminDelete() {
    const idHerramienta = document.getElementById('edit_h_id').value;
    if (!idHerramienta) return;
    
    const confirmBtn = document.getElementById('adminDeleteConfirmBtn');
    if (confirmBtn) confirmBtn.disabled = true;
    
    try {
        const res = await API.post('/herramientas/eliminar.php', { id_herramienta: idHerramienta });
        if (res && res.success) {
            UI.showToast('Herramienta eliminada correctamente.', 'success');
            closeAdminDeleteModal();
            closeEditHerramientaModal();
            if (typeof loadHerramientas === 'function') {
                loadHerramientas();
            }
        } else {
            UI.showToast(res.message || 'Error al eliminar la herramienta.', 'danger');
            if (confirmBtn) confirmBtn.disabled = false;
        }
    } catch (err) {
        UI.showToast('Error de red al intentar eliminar la herramienta.', 'danger');
        if (confirmBtn) confirmBtn.disabled = false;
    }
}

// --- CANASTA DE PRÉSTAMO MÚLTIPLE ---
function getCanastaStorageKey() {
    const user = Auth.getUser();
    let centroId = 1;
    if (user) {
        if (user.rol === 'administrador_sistema') {
            centroId = user.id_centro_activo || user.id_centro || 1;
        } else {
            centroId = user.id_centro || 1;
        }
    }
    return `sigmurh_canasta_centro_${centroId}`;
}

function getCanastaItems() {
    try {
        const raw = localStorage.getItem(getCanastaStorageKey());
        return raw ? JSON.parse(raw) : [];
    } catch (e) {
        return [];
    }
}

function saveCanastaItems(items) {
    try {
        localStorage.setItem(getCanastaStorageKey(), JSON.stringify(items));
    } catch (e) {}
    actualizarUIBadgesCanasta();
}

function vaciarCanastaUI() {
    saveCanastaItems([]);
    renderCanastaModalItems();
    if (typeof loadHerramientas === 'function') loadHerramientas();
    UI.showToast('Canasta de préstamo vaciada', 'info');
}

function isToolInCanasta(idHerramienta) {
    const items = getCanastaItems();
    return items.some(item => (item.id_herramienta || item.id) == idHerramienta);
}

function agregarACanastaFromCard(idHerramienta) {
    const tools = window.herramientasListRaw || [];
    const tool = tools.find(item => (item.id_herramienta || item.id) == idHerramienta);
    if (!tool) {
        UI.showToast('La herramienta no fue encontrada.', 'warning');
        return;
    }
    if (tool.estado !== 'disponible') {
        UI.showToast(`La herramienta '${tool.nombre}' no está disponible para préstamo.`, 'warning');
        return;
    }
    if (isToolInCanasta(idHerramienta)) {
        UI.showToast('Esta herramienta ya está en el préstamo.', 'warning');
        return;
    }

    const items = getCanastaItems();
    items.push({
        id_herramienta: tool.id_herramienta || tool.id,
        nombre: tool.nombre,
        marca: tool.marca || 'S/M',
        medida: tool.medida || 'S/M',
        foto: tool.foto || null,
        codigo: tool.codigo || ('ID ' + (tool.id_herramienta || tool.id))
    });
    saveCanastaItems(items);
    UI.showToast('✓ Herramienta agregada al préstamo', 'success');
    renderHerramientas(window.herramientasListRaw);
}

function eliminarDeCanasta(idHerramienta) {
    let items = getCanastaItems();
    items = items.filter(item => (item.id_herramienta || item.id) != idHerramienta);
    saveCanastaItems(items);
    renderCanastaModalItems();
    if (typeof loadHerramientas === 'function' && window.herramientasListRaw) renderHerramientas(window.herramientasListRaw);
    UI.showToast('Herramienta removida de la canasta', 'info');
}

function actualizarUIBadgesCanasta() {
    const items = getCanastaItems();
    const count = items.length;
    const badgeHeader = document.getElementById('canastaBadgeCount');
    const badgeFloating = document.getElementById('floatingCanastaBadgeCount');
    const modalCount = document.getElementById('modalCanastaCount');
    const floatingContainer = document.getElementById('floatingCanastaBtnContainer');

    if (badgeHeader) badgeHeader.textContent = count;
    if (badgeFloating) badgeFloating.textContent = count;
    if (modalCount) modalCount.textContent = count;

    if (floatingContainer) {
        if (count > 0) {
            floatingContainer.classList.remove('d-none');
        } else {
            floatingContainer.classList.add('d-none');
        }
    }

    // Indicador de multiselección móvil (solo visual: refleja la canasta existente).
    const mobileCount = document.getElementById('mobileMultiseleccionCount');
    const mobileBox = document.getElementById('mobileMultiSelectBox');
    if (mobileCount) mobileCount.textContent = count;
    if (mobileBox) {
        if (count > 0) {
            mobileBox.classList.add('is-checked');
        } else {
            mobileBox.classList.remove('is-checked');
        }
    }
}

function openCanastaModal() {
    renderCanastaModalItems();
    const form = document.getElementById('canastaForm');
    if (form) form.reset();
    const idEmp = document.getElementById('c_id_empleado');
    const dispEmp = document.getElementById('c_id_empleado_display');
    if (idEmp) idEmp.value = '';
    if (dispEmp) dispEmp.value = '';
    document.getElementById('canastaModal').classList.add('active');
}

function closeCanastaModal() {
    document.getElementById('canastaModal').classList.remove('active');
}

function renderCanastaModalItems() {
    const items = getCanastaItems();
    const container = document.getElementById('canastaItemsList');
    if (!container) return;
    container.innerHTML = '';

    if (items.length === 0) {
        container.innerHTML = '<div class="alert alert-light text-center py-4 border text-muted"><i class="bi bi-basket fs-2 d-block mb-2"></i>La canasta de préstamo está vacía.<br><small>Navegue por el inventario y presione "+ Agregar al préstamo" en las herramientas disponibles.</small></div>';
        return;
    }

    items.forEach((item, index) => {
        const div = document.createElement('div');
        div.className = 'd-flex justify-content-between align-items-center p-3 mb-2 bg-light rounded-3 border';
        div.innerHTML = `
            <div class="d-flex align-items-center gap-3">
                <span class="badge bg-primary rounded-circle" style="width: 24px; height: 24px; display: flex; align-items: center; justify-content: center;">${index + 1}</span>
                <div>
                    <div class="fw-bold text-dark mb-0">${esc(item.nombre)}</div>
                    <div class="small text-muted">${esc(item.marca)} | ${esc(item.medida)}</div>
                </div>
            </div>
            <button type="button" class="btn btn-sm btn-outline-danger" onclick="eliminarDeCanasta(${Number(item.id_herramienta)})" title="Eliminar de la canasta">
                <i class="bi bi-trash"></i>
            </button>
        `;
        container.appendChild(div);
    });
}

let isSubmittingCanasta = false;

async function handleCanastaSubmit(e) {
    e.preventDefault();
    
    // Si ya existe una solicitud en proceso, ignorar envíos adicionales
    if (isSubmittingCanasta) {
        return;
    }

    const btnSubmit = document.getElementById('btnConfirmarCanasta');
    if (btnSubmit && btnSubmit.disabled) {
        return;
    }

    const items = getCanastaItems();
    if (items.length === 0) {
        UI.showToast('La canasta está vacía. Agregue herramientas antes de confirmar el préstamo.', 'warning');
        return;
    }
    const idEmpleado = document.getElementById('c_id_empleado').value;
    if (!idEmpleado) {
        UI.showToast('Seleccione un empleado responsable del préstamo.', 'warning');
        return;
    }
    const obs = document.getElementById('c_observaciones').value || '';

    // Activar bloqueo de procesamiento doble
    isSubmittingCanasta = true;
    if (btnSubmit) {
        btnSubmit.disabled = true;
    }

    const payload = {
        id_herramientas: items.map(it => it.id_herramienta || it.id),
        id_empleado: idEmpleado,
        observaciones_prestamo: obs
    };

    try {
        UI.showLoading();
        const res = await API.post('/prestamos/prestar_grupo.php', payload);
        if (res && res.success) {
            UI.showToast(`Préstamo múltiple de ${items.length} herramientas registrado exitosamente.`, 'success');
            saveCanastaItems([]);
            closeCanastaModal();
            if (typeof loadHerramientas === 'function') loadHerramientas();
            if (typeof loadPrestamos === 'function') loadPrestamos();
            switchTab('prestamos');
        }
    } catch (err) {
        console.error("Error al registrar préstamo múltiple:", err);
    } finally {
        isSubmittingCanasta = false;
        if (btnSubmit) {
            btnSubmit.disabled = false;
        }
        UI.hideLoading();
    }
}

window.openDevolverGrupoModal = function(idGrupo) {
    if (!confirm(`¿Desea procesar la devolución de TODAS las herramientas del grupo ${idGrupo}?`)) return;
    const obs = prompt("Observaciones para la devolución del grupo:", "Devolución en grupo de herramientas");
    if (obs === null) return;

    API.post('/prestamos/devolver_grupo.php', {
        id_grupo_prestamo: idGrupo,
        estado: 'devuelta',
        observaciones_devolucion: obs
    }).then(res => {
        if (res && res.success) {
            UI.showToast('Devolución del grupo procesada correctamente', 'success');
            if (typeof loadHerramientas === 'function') loadHerramientas();
            if (typeof loadPrestamos === 'function') loadPrestamos();
        }
    }).catch(err => console.error(err));
};

// --- SELECCIÓN MÚLTIPLE PARA DEVOLUCIÓN DE PRÉSTAMOS ---
function getDevolucionStorageKey() {
    const user = Auth.getUser();
    let centroId = 1;
    if (user) {
        if (user.rol === 'administrador_sistema') {
            centroId = user.id_centro_activo || user.id_centro || 1;
        } else {
            centroId = user.id_centro || 1;
        }
    }
    return `sigmurh_devolucion_centro_${centroId}`;
}

function getDevolucionItems() {
    try {
        const raw = localStorage.getItem(getDevolucionStorageKey());
        return raw ? JSON.parse(raw) : [];
    } catch (e) {
        return [];
    }
}

function saveDevolucionItems(items) {
    try {
        localStorage.setItem(getDevolucionStorageKey(), JSON.stringify(items));
    } catch (e) {}
    actualizarUIBadgesDevolucion();
}

function isPrestamoSelectedForDevolucion(idPrestamo) {
    const items = getDevolucionItems();
    return items.some(item => (item.id_prestamo || item.id) == idPrestamo);
}

function togglePrestamoDevolucionSelection(idPrestamo) {
    const loans = window.prestamosListRaw || [];
    const loan = loans.find(item => (item.id_prestamo || item.id) == idPrestamo);
    if (!loan) return;

    let items = getDevolucionItems();
    if (isPrestamoSelectedForDevolucion(idPrestamo)) {
        items = items.filter(item => (item.id_prestamo || item.id) != idPrestamo);
        UI.showToast('Préstamo removido de la selección de devolución', 'info');
    } else {
        items.push({
            id_prestamo: loan.id_prestamo || loan.id,
            herramienta: loan.herramienta || `Herramienta ID ${loan.id_herramienta}`,
            empleado: loan.empleado || `Empleado ID ${loan.id_empleado}`,
            fecha_prestamo: loan.fecha_prestamo || '-',
            observaciones_prestamo: loan.observaciones_prestamo || ''
        });
        UI.showToast('✓ Préstamo agregado para devolución múltiple', 'success');
    }
    saveDevolucionItems(items);
    renderPrestamos(window.prestamosListRaw, false);
}

function seleccionarTodosPrestamosDevolucion() {
    const loans = window.prestamosListRaw || [];
    const items = loans.map(loan => ({
        id_prestamo: loan.id_prestamo || loan.id,
        herramienta: loan.herramienta || `Herramienta ID ${loan.id_herramienta}`,
        empleado: loan.empleado || `Empleado ID ${loan.id_empleado}`,
        fecha_prestamo: loan.fecha_prestamo || '-',
        observaciones_prestamo: loan.observaciones_prestamo || ''
    }));
    saveDevolucionItems(items);
    renderPrestamos(window.prestamosListRaw, false);
    UI.showToast(`Todas las ${items.length} herramientas prestadas seleccionadas`, 'success');
}

function vaciarDevolucionSeleccion() {
    saveDevolucionItems([]);
    renderPrestamos(window.prestamosListRaw, false);
    closeDevolverGrupoModal();
    UI.showToast('Selección de devolución vaciada', 'info');
}

function eliminarDeDevolucion(idPrestamo) {
    let items = getDevolucionItems();
    items = items.filter(item => (item.id_prestamo || item.id) != idPrestamo);
    saveDevolucionItems(items);
    renderDevolucionModalItems();
    renderPrestamos(window.prestamosListRaw, false);
}

function actualizarUIBadgesDevolucion() {
    const items = getDevolucionItems();
    const count = items.length;
    const badgeCount = document.getElementById('badgePrestamosDevolucionCount');
    const modalCount = document.getElementById('modalDevolucionCount');
    const floatingBtn = document.getElementById('floatingDevolucionBtnContainer');
    const floatingBadge = document.getElementById('floatingDevolucionBadgeCount');

    if (badgeCount) badgeCount.textContent = `${count} seleccionadas`;
    if (modalCount) modalCount.textContent = count;
    if (floatingBadge) floatingBadge.textContent = count;

    if (floatingBtn) {
        if (count > 0) {
            floatingBtn.classList.remove('d-none');
        } else {
            floatingBtn.classList.add('d-none');
        }
    }
}

function openDevolverGrupoModalUI() {
    const items = getDevolucionItems();
    if (items.length === 0) {
        UI.showToast('Seleccione al menos una herramienta prestada para devolver.', 'warning');
        return;
    }
    renderDevolucionModalItems();
    const obsGen = document.getElementById('dg_obs_general');
    if (obsGen) obsGen.value = '';
    document.getElementById('devolverGrupoModal').classList.add('active');
}

function closeDevolverGrupoModal() {
    document.getElementById('devolverGrupoModal').classList.remove('active');
}

function renderDevolucionModalItems() {
    const items = getDevolucionItems();
    const container = document.getElementById('devolucionItemsList');
    if (!container) return;
    container.innerHTML = '';

    if (items.length === 0) {
        container.innerHTML = '<div class="alert alert-light text-center py-4 border text-muted">No hay herramientas seleccionadas para devolución.</div>';
        return;
    }

    items.forEach((item, index) => {
        const pId = item.id_prestamo || item.id;
        const div = document.createElement('div');
        div.className = 'card border p-3 mb-3 bg-light rounded-3 shadow-sm';
        div.innerHTML = `
            <div class="d-flex justify-content-between align-items-start mb-2">
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-danger rounded-circle" style="width: 24px; height: 24px; display: flex; align-items: center; justify-content: center;">${index + 1}</span>
                    <div>
                        <h6 class="fw-bold text-dark mb-0">${esc(item.herramienta)}</h6>
                        <small class="text-muted"><i class="bi bi-person me-1"></i>Prestada a: <strong>${esc(item.empleado)}</strong></small>
                    </div>
                </div>
                <button type="button" class="btn btn-sm btn-outline-danger" onclick="eliminarDeDevolucion(${Number(pId)})" title="Remover de la selección">
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>
            <div class="row g-2 align-items-center mt-1">
                <div class="col-md-5">
                    <label class="form-label small fw-semibold text-muted mb-1">Estado al Devolver *</label>
                    <select class="form-select form-select-sm dg-item-estado" data-id="${esc(pId)}">
                        <option value="devuelta">Devuelta en buen estado</option>
                        <option value="danada">Devuelta dañada</option>
                        <option value="extraviada">Extraviada</option>
                    </select>
                </div>
                <div class="col-md-7">
                    <label class="form-label small fw-semibold text-muted mb-1">Observación Individual</label>
                    <input type="text" class="form-control form-control-sm dg-item-obs" data-id="${esc(pId)}" placeholder="Especificar detalles...">
                </div>
            </div>
        `;
        container.appendChild(div);
    });
}

function aplicarObsGeneralDevolucion() {
    const obsGen = (document.getElementById('dg_obs_general')?.value || '').trim();
    if (!obsGen) {
        UI.showToast('Ingrese una observación general primero.', 'warning');
        return;
    }
    document.querySelectorAll('.dg-item-obs').forEach(input => {
        input.value = obsGen;
    });
    UI.showToast('Observación general aplicada a todas las herramientas seleccionadas', 'info');
}

let isSubmittingDevolucionGrupo = false;

async function submitDevolucionGrupo() {
    if (isSubmittingDevolucionGrupo) return;

    const items = getDevolucionItems();
    if (items.length === 0) {
        UI.showToast('No hay herramientas seleccionadas para devolver.', 'warning');
        return;
    }

    const btnSubmit = document.getElementById('btnConfirmarDevolucionGrupo');
    if (btnSubmit && btnSubmit.disabled) return;

    isSubmittingDevolucionGrupo = true;
    if (btnSubmit) btnSubmit.disabled = true;

    const obsGen = (document.getElementById('dg_obs_general')?.value || '').trim();

    const itemsPayload = items.map(p => {
        const pId = p.id_prestamo || p.id;
        const selectEst = document.querySelector(`.dg-item-estado[data-id="${pId}"]`);
        const inputObs = document.querySelector(`.dg-item-obs[data-id="${pId}"]`);
        const est = selectEst ? selectEst.value : 'devuelta';
        const obsIndiv = inputObs ? inputObs.value.trim() : '';
        const obsFinal = obsIndiv !== '' ? obsIndiv : (obsGen !== '' ? obsGen : 'Devolución en grupo');
        return {
            id_prestamo: parseInt(pId),
            estado: est,
            observaciones_devolucion: obsFinal
        };
    });

    const payload = { items: itemsPayload };

    try {
        UI.showLoading();
        const res = await API.post('/prestamos/devolver_grupo.php', payload);
        if (res && res.success) {
            UI.showToast(`✓ Devolución múltiple de ${items.length} herramientas procesada correctamente.`, 'success');
            saveDevolucionItems([]);
            closeDevolverGrupoModal();
            if (typeof loadHerramientas === 'function') loadHerramientas();
            if (typeof loadPrestamos === 'function') loadPrestamos();
        } else {
            UI.showToast(res ? (res.message || 'Error al procesar devolución.') : 'Error en la petición.', 'danger');
        }
    } catch (err) {
        console.error("Error al procesar devolución múltiple:", err);
    } finally {
        isSubmittingDevolucionGrupo = false;
        if (btnSubmit) btnSubmit.disabled = false;
        UI.hideLoading();
    }
}
window.openDuplicarHerramientaModal = function(h) {
    if (typeof h === 'number' || typeof h === 'string') {
        const idNum = Number(h);
        h = (window.herramientasListRaw || []).find(item => (item.id_herramienta || item.id) == idNum) || null;
    }
    if (!h || !(h.id_herramienta || h.id)) {
        UI.showToast('Error al identificar la herramienta para duplicar.', 'error');
        return;
    }
    const id = h.id_herramienta || h.id;
    window.duplicarHerramientaTarget = h;

    document.getElementById('duplicar_h_id_herramienta').value = id;
    document.getElementById('duplicar_h_nombre_preview').textContent = h.nombre || 'Herramienta';
    document.getElementById('duplicar_h_detalles_preview').textContent = `Marca/Modelo: ${h.marca || '-'} ${h.medida ? '(' + h.medida + ')' : ''} | Categoría: ${h.categoria || 'Sin Categoría'}`;
    document.getElementById('duplicar_h_cantidad').value = 1;

    document.getElementById('duplicarHerramientaModal').classList.add('active');
};

window.closeDuplicarHerramientaModal = function() {
    const modal = document.getElementById('duplicarHerramientaModal');
    if (modal) modal.classList.remove('active');
};

window.handleDuplicarHerramientaSubmit = async function() {
    const id_herramienta = parseInt(document.getElementById('duplicar_h_id_herramienta').value, 10);
    const cantidad = parseInt(document.getElementById('duplicar_h_cantidad').value, 10);

    if (!id_herramienta || id_herramienta <= 0) {
        UI.showToast('Herramienta original no válida.', 'error');
        return;
    }

    if (!cantidad || cantidad <= 0 || cantidad > 20) {
        UI.showToast('La cantidad debe ser un número entre 1 y 20.', 'error');
        return;
    }

    const btnConfirmar = document.getElementById('btnConfirmarDuplicarHerramienta');
    if (btnConfirmar) btnConfirmar.disabled = true;

    try {
        UI.showLoading();
        const response = await API.post('/herramientas/duplicar.php', {
            id_herramienta: id_herramienta,
            cantidad: cantidad
        });

        if (response && response.success) {
            UI.showToast(response.message || `Se crearon ${cantidad} herramienta(s) correctamente con estado Disponible.`, 'success');
            closeDuplicarHerramientaModal();
            closeToolDetailModal();
            loadHerramientas();
        }
    } catch (error) {
        UI.showToast(error?.message || 'Error al duplicar la herramienta. Intente de nuevo.', 'error');
    } finally {
        if (btnConfirmar) btnConfirmar.disabled = false;
        UI.hideLoading();
    }
};
