/**
 * Servicios Mecánicos Module Logic
 * Rediseño Inline SIGMURH Standard
 */

let unidadesCache = [];
let searchTimer = null;
let svcCompatRefacciones = [];
let svcModalSelectedUnit = null;
let svcRefRowSeq = 0;
let svcEmpRowSeq = 0;
let svcEmpleadosCache = [];

let usersListCache = [];
let currentServiceDetailBundle = null;

document.addEventListener('DOMContentLoaded', () => {
    Auth.checkRoleAccess(['administrador_sistema', 'administrador', 'mecanico']);

    // UI Bindings
    document.getElementById('btnLogout').addEventListener('click', (e) => {
        e.preventDefault();
        Auth.logout();
    });

    document.getElementById('addServicioForm').addEventListener('submit', handleAddServicio);

    const quickRefForm = document.getElementById('quickCreateRefaccionForm');
    if (quickRefForm) {
        quickRefForm.addEventListener('submit', handleQuickCreateRefaccionSubmit);
    }

    const fechaInput = document.getElementById('s_fecha_servicio');
    if (fechaInput) fechaInput.valueAsDate = new Date();

    const manoInput = document.getElementById('s_costo_mano_obra');
    if (manoInput) manoInput.addEventListener('input', () => updateSvcCostTotals());

    // Setup Unit Search
    setupUnitSearch();

    // Global click to close dropdowns
    document.addEventListener('click', (ev) => {
        document.querySelectorAll('.svc-ref-dd').forEach((dd) => {
            const wrap = dd.closest('.svc-ref-line');
            if (wrap && !wrap.contains(ev.target)) dd.hidden = true;
        });
    });

    // Load and populate users dropdown & initialize draft recovery
    loadUsersList().then(() => {
        populateUsersDropdown();
        setupAutoDraftListeners();
        checkAndPromptDraftRecovery();
    });

    document.querySelectorAll('.modal-overlay').forEach(overlay => {
        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) {
                overlay.classList.remove('active');
            }
        });
    });
});

/**
 * Helpers
 */
function escapeHtml(s) {
    if (s == null) return '';
    const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
    return String(s).replace(/[&<>"']/g, (ch) => map[ch]);
}

function formatMoneyEs(value) {
    const n = parseFloat(value);
    if (!Number.isFinite(n)) return '$0.00';
    return new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(n);
}

function normalizeTipoControl(u) {
    const raw = (u?.tipo_control ?? '').toString().trim().toLowerCase();
    if (raw === 'kilometros' || raw === 'kilómetros') return 'kilometraje';
    return raw || 'tiempo';
}

function tipoControlEtiqueta(tipo) {
    switch (tipo) {
        case 'horas': return 'Horas';
        case 'kilometraje': return 'Kilometraje';
        case 'tiempo': return 'Tiempo / periodo';
        case 'mixto': return 'Mixto';
        default: return tipo || 'Control';
    }
}

function formatStatus(status) {
    if (!status) return 'Desconocido';
    const dict = {
        'activa': 'Activa',
        'inactiva': 'Inactiva',
        'en_mantenimiento': 'En Mantenimiento',
        'fuera_servicio': 'Fuera de Servicio'
    };
    return dict[status] || status.toUpperCase();
}

/**
 * CORE: Render Unidad Card (Industrial Style - Unidades Module)
 */
function renderUnidadCard(u, onSelect) {
    const card = document.createElement('div');
    card.className = 'col-md-6 col-lg-4';
    card.innerHTML = `
        <div class="card h-100 module-card border-0 shadow-sm" onclick="(${onSelect.name})(${JSON.stringify(u).replace(/"/g, '&quot;')})">
            <div class="card-body p-4">
                ${u.foto ? `
                    <div class="rounded-4 mb-3 border overflow-hidden shadow-sm" style="height: 180px;">
                        <img src="${escapeHtml(typeof getImageUrl === 'function' ? getImageUrl(u.foto) : `../${u.foto}`)}" class="w-100 h-100 object-fit-cover" alt="${escapeHtml(u.nombre_unidad)}">
                    </div>
                ` : `
                    <div class="rounded-4 mb-3 bg-light d-flex align-items-center justify-content-center text-muted border border-white" style="height: 180px;">
                        <i class="bi bi-truck fs-1 opacity-25"></i>
                    </div>
                `}
                
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <h5 class="card-title fw-bold text-dark mb-0">${escapeHtml(u.nombre_unidad)}</h5>
                    <span class="badge-tc badge-${escapeHtml(u.estado)}">${escapeHtml(formatStatus(u.estado))}</span>
                </div>
                
                <div class="row g-3 mb-4">
                    <div class="col-6">
                        <div class="small text-muted text-uppercase fw-bold mb-1" style="font-size: 0.6rem; letter-spacing: 0.5px;">No. Eco</div>
                        <div class="text-dark fw-bold">${escapeHtml(u.numero_economico || '-')}</div>
                    </div>
                    <div class="col-6">
                        <div class="small text-muted text-uppercase fw-bold mb-1" style="font-size: 0.6rem; letter-spacing: 0.5px;">Placas</div>
                        <div class="text-dark fw-bold">${escapeHtml(u.placas || '-')}</div>
                    </div>
                    <div class="col-6">
                        <div class="small text-muted text-uppercase fw-bold mb-1" style="font-size: 0.6rem; letter-spacing: 0.5px;">Marca</div>
                        <div class="text-dark fw-semibold small text-truncate">${escapeHtml(u.marca || '-')}</div>
                    </div>
                    <div class="col-6">
                        <div class="small text-muted text-uppercase fw-bold mb-1" style="font-size: 0.6rem; letter-spacing: 0.5px;">Control / Intervalo</div>
                        <div class="text-dark fw-semibold small" style="text-transform: capitalize;">${escapeHtml(u.tipo_control || '-')} (${escapeHtml(formatIntervaloServicios(u))})</div>
                    </div>
                </div>
                
                <div class="pt-3 border-top d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span class="text-capitalize small fw-bold text-muted text-truncate" style="max-width: 150px;">
                        <i class="bi bi-tag-fill me-1 text-primary"></i>${escapeHtml(u.tipo_unidad || '-')}
                    </span>
                    <button class="btn btn-sm btn-primary px-3 py-1 fw-semibold shadow-sm flex-shrink-0 d-none d-md-inline-block" style="font-size: 0.8rem;">
                        <i class="bi bi-check2-circle me-1"></i>Gestionar
                    </button>
                </div>
            </div>
        </div>
    `;
    return card;
}

/**
 * CORE: Render Selected Unidad Card (Horizontal Summary)
 */
function statusDotColorClass(estado) {
    const est = String(estado || '').toLowerCase();
    switch (est) {
        case 'activa': case 'activo': return 'text-success';
        case 'en_mantenimiento': case 'mantenimiento': return 'text-warning';
        case 'fuera_servicio': case 'fuera de servicio': return 'text-danger';
        case 'inactiva': case 'inactivo': return 'text-secondary';
        default: return 'text-primary';
    }
}

function renderSelectedUnidadCard(u, onClear) {
    const container = document.getElementById('s_unidad_seleccionada_container');
    if (!container) return;

    const puedeCambiarEstado = typeof Auth !== 'undefined' && ['mecanico', 'administrador', 'administrador_sistema'].includes(Auth.getUser()?.rol);

    container.innerHTML = `
        <div class="card border-0 shadow-sm rounded-4 bg-white border-start border-5 border-primary mb-4">
            <div class="card-body p-4">
                <!-- Fila Superior: Info Unidad (Izquierda) + Selector de Estado (Arriba Derecha) -->
                <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-start gap-3 mb-3 pb-3 border-bottom">
                    <div class="d-flex align-items-center gap-3">
                        <div class="rounded-4 overflow-hidden shadow-sm border border-light flex-shrink-0" style="width: 76px; height: 76px;">
                            ${u.foto ? `<img src="${escapeHtml(typeof getImageUrl === 'function' ? getImageUrl(u.foto) : `../${u.foto}`)}" class="w-100 h-100 object-fit-cover">` : `<div class="w-100 h-100 bg-light d-flex align-items-center justify-content-center text-muted"><i class="bi bi-truck fs-1 opacity-25"></i></div>`}
                        </div>
                        <div>
                            <h3 class="fw-bold mb-1 text-dark" style="letter-spacing: -0.5px;">${escapeHtml(u.nombre_unidad)}</h3>
                            <div class="d-flex flex-wrap gap-3 align-items-center">
                                <div class="small"><span class="text-muted text-uppercase fw-bold" style="font-size: 0.65rem;">Eco:</span> <span class="fw-bold text-dark">${escapeHtml(u.numero_economico || '-')}</span></div>
                                <div class="small"><span class="text-muted text-uppercase fw-bold" style="font-size: 0.65rem;">Placas:</span> <span class="fw-bold text-dark">${escapeHtml(u.placas || '-')}</span></div>
                                <div class="small"><span class="text-muted text-uppercase fw-bold" style="font-size: 0.65rem;">Categoría:</span> <span class="fw-bold text-primary text-uppercase" style="font-size: 0.75rem;">${escapeHtml(u.tipo_unidad || '-')}</span></div>
                            </div>
                        </div>
                    </div>
                    
                    ${puedeCambiarEstado ? `
                    <div class="d-inline-flex align-items-center bg-white border rounded-pill px-3 py-2 shadow-sm flex-shrink-0 align-self-sm-start" style="min-width: 215px;">
                        <i class="bi bi-circle-fill ${statusDotColorClass(u.estado)} me-2" style="font-size: 0.75rem;"></i>
                        <span class="small text-muted fw-bold text-uppercase me-1" style="font-size: 0.68rem; letter-spacing: 0.5px;">Estado:</span>
                        <select class="form-select form-select-sm border-0 bg-transparent fw-bold text-dark p-0 pe-3 shadow-none flex-grow-1" style="cursor: pointer; font-size: 0.85rem; min-width: 145px;" onchange="cambiarEstadoUnidadDesdeHeader(${Number(u.id_unidad || u.id)}, this.value, this)" title="Cambiar estado operacional">
                            <option value="activa" ${u.estado === 'activa' ? 'selected' : ''}>Activa</option>
                            <option value="en_mantenimiento" ${u.estado === 'en_mantenimiento' ? 'selected' : ''}>En Mantenimiento</option>
                            <option value="inactiva" ${u.estado === 'inactiva' ? 'selected' : ''}>Inactiva</option>
                            <option value="fuera_servicio" ${u.estado === 'fuera_servicio' ? 'selected' : ''}>Fuera de Servicio</option>
                        </select>
                    </div>
                    ` : `<span class="badge-tc badge-${escapeHtml(u.estado)} fs-6 px-3 py-2" id="header_unit_status_badge">${escapeHtml(formatStatus(u.estado))}</span>`}
                </div>
                
                <!-- Fila Inferior: Sistema de Control (Izquierda) + Cambiar Unidad (Derecha) -->
                <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3">
                    <div>
                        <div class="small text-muted text-uppercase fw-bold" style="font-size: 0.65rem; letter-spacing: 1px;">Sistema de Control / Intervalo</div>
                        <div class="fw-bold text-dark h5 mb-0">${escapeHtml(tipoControlEtiqueta(normalizeTipoControl(u)))} (${escapeHtml(formatIntervaloServicios(u))})</div>
                    </div>
                    
                    <button type="button" class="btn btn-light border rounded-pill px-4 py-2 fw-bold shadow-sm flex-shrink-0" onclick="clearSelection()">
                        <i class="bi bi-arrow-left me-1"></i>Cambiar Unidad
                    </button>
                </div>
            </div>
        </div>
    `;
    container.style.display = 'block';
}

/**
 * Search Logic
 */
function setupUnitSearch() {
    const input = document.getElementById('s_unidad_buscar');
    if (!input) return;

    const triggerUnitSearch = async () => {
        const q = input.value.trim();
        const tipo = window.currentCategoriaFiltro || 'todas';
        try {
            const response = await API.get(`/unidades/listar.php?estado=todas&tipo_unidad=${encodeURIComponent(tipo)}&q=${encodeURIComponent(q)}`);
            renderUnidadSearchResults(Array.isArray(response.data) ? response.data : []);
        } catch {
            renderUnidadSearchResults([]);
        }
    };

    window.triggerUnitSearchGlobal = triggerUnitSearch;

    input.addEventListener('input', UI.debounce(() => {
        triggerUnitSearch();
    }, 300));

    input.addEventListener('focus', () => {
        triggerUnitSearch();
    });

    // Advanced Filters Panel Toggle
    const toggleFiltersBtn = document.getElementById('toggleFiltersBtn');
    const advancedFiltersPanel = document.getElementById('advancedFiltersPanel');
    if (toggleFiltersBtn && advancedFiltersPanel) {
        toggleFiltersBtn.addEventListener('click', () => {
            advancedFiltersPanel.classList.toggle('d-none');
        });
    }

    window.currentCategoriaFiltro = 'todas';
    const filterTipoUnidad = document.getElementById('filterTipoUnidad');
    if (filterTipoUnidad) {
        filterTipoUnidad.addEventListener('change', (e) => {
            window.currentCategoriaFiltro = e.target.value;
            triggerUnitSearch();
        });
    }

    // Trigger initial search to show results immediately when empty
    triggerUnitSearch();
}

async function ensureUnidadesLoaded() {
    if (unidadesCache.length > 0) return;
    try {
        const response = await API.get('/unidades/listar.php');
        unidadesCache = Array.isArray(response.data) ? response.data : [];
    } catch {
        unidadesCache = [];
    }
}

function renderUnidadSearchResults(list) {
    const container = document.getElementById('s_unidad_resultados');
    if (!container) return;

    const contador = document.getElementById('contadorServicios');
    if (contador) {
        contador.textContent = Array.isArray(list) ? list.length : 0;
    }

    container.innerHTML = '';
    if (!list || !list.length) {
        container.innerHTML = '<div class="card p-4 text-center text-secondary w-100">No se encontraron unidades con ese criterio.</div>';
        container.style.display = 'block';
        return;
    }

    list.forEach(u => {
        const card = renderUnidadCard(u, selectUnit);
        container.appendChild(card);
    });

    container.style.display = 'flex';
}

/**
 * Selection Flow
 */
function updateMobileFabState(mode) {
    const fabBtn = document.getElementById('mobileFabServicioBtn');
    if (!fabBtn) return;
    if (mode === 'unit_selected') {
        fabBtn.onclick = () => showServiceForm();
        fabBtn.setAttribute('title', 'Nuevo registro');
        fabBtn.setAttribute('aria-label', 'Nuevo registro');
    } else {
        fabBtn.onclick = () => openAddServicioGlobal();
        fabBtn.setAttribute('title', 'Nuevo Mantenimiento');
        fabBtn.setAttribute('aria-label', 'Nuevo Mantenimiento');
    }
}

async function selectUnit(u) {
    svcModalSelectedUnit = u;
    document.getElementById('s_id_unidad').value = String(u.id_unidad || u.id || '');

    // UI Transitions: Show ONLY history and selected unit summary
    document.getElementById('unit_selection_section').style.display = 'none';
    document.getElementById('s_unidad_resultados').style.display = 'none'; // Corregir visibilidad
    renderSelectedUnidadCard(u, clearSelection);
    
    document.getElementById('historial_section').style.display = 'block';
    document.getElementById('service_form_section').style.display = 'none'; // Ensure hidden
    updateMobileFabState('unit_selected');

    // Adaptive Fields Setup (prep for when form is shown)
    const tipo = normalizeTipoControl(u);
    document.getElementById('svc_control_hint').textContent = 
        `Control por ${tipoControlEtiqueta(tipo)}. Ingresa la lectura actual.`;

    ['svc_control_horas', 'svc_control_km', 'svc_control_tiempo', 'svc_control_mixto'].forEach(id => {
        document.getElementById(id).style.display = 'none';
    });

    if (tipo === 'horas') document.getElementById('svc_control_horas').style.display = 'block';
    else if (tipo === 'kilometraje') document.getElementById('svc_control_km').style.display = 'block';
    else if (tipo === 'mixto') document.getElementById('svc_control_mixto').style.display = 'block';
    else document.getElementById('svc_control_tiempo').style.display = 'block';

    // Reset fields & editing state
    window.editingServiceId = null;
    const formTitle = document.getElementById('svc_form_title');
    if (formTitle) formTitle.textContent = 'Registro de Mantenimiento';
    const submitBtn = document.getElementById('svc_submit_btn');
    if (submitBtn) submitBtn.innerHTML = '<i class="bi bi-check2-circle me-2 fs-5 align-middle"></i>Finalizar y Guardar';

    document.getElementById('addServicioForm').reset();
    const fechaInput = document.getElementById('s_fecha_servicio');
    if (fechaInput) fechaInput.valueAsDate = new Date();
    
    document.getElementById('svc_refacciones_lines').innerHTML = '';
    document.getElementById('no_ref_hint').style.display = 'block';

    // Load compat refacciones (for the form)
    await loadCompatRefacciones(u.id_unidad || u.id);
    
    // Load history
    searchServiciosPorUnidad(u.id_unidad || u.id);
    
    updateSvcCostTotals();
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function showServiceForm() {
    const el = document.getElementById('service_form_section');
    el.style.display = 'block';
    el.scrollIntoView({ behavior: 'smooth' });
}
window.showServiceForm = showServiceForm;

function hideServiceForm() {
    document.getElementById('service_form_section').style.display = 'none';
    window.scrollTo({ top: 0, behavior: 'smooth' });
}
window.hideServiceForm = hideServiceForm;

function clearSelection() {
    clearDraft();
    svcModalSelectedUnit = null;
    svcCompatRefacciones = [];
    document.getElementById('s_id_unidad').value = '';
    
    document.getElementById('service_form_section').style.display = 'none';
    document.getElementById('s_unidad_seleccionada_container').style.display = 'none';
    document.getElementById('historial_section').style.display = 'none';
    document.getElementById('unit_selection_section').style.display = 'block';
    document.getElementById('s_unidad_resultados').style.display = 'flex'; // Volver a mostrar resultados si existen
    updateMobileFabState('global');
    
    document.getElementById('s_unidad_buscar').value = '';
    document.getElementById('s_unidad_buscar').focus();
    renderUnidadSearchResults(unidadesCache.slice(0, 8));
}
window.clearSelection = clearSelection;

function startNewService() {
    clearSelection();
    window.scrollTo({ top: 0, behavior: 'smooth' });
}
window.startNewService = startNewService;

/**
 * Refacciones Logic
 */
async function loadCompatRefacciones(idUnidad) {
    svcCompatRefacciones = [];
    if (!idUnidad) return;
    try {
        const response = await API.get(`/refacciones/por_unidad.php?id_unidad=${encodeURIComponent(idUnidad)}`);
        svcCompatRefacciones = Array.isArray(response.data) ? response.data : [];
    } catch {
        svcCompatRefacciones = [];
    }
}

function addServicioRefaccionRow() {
    if (!svcModalSelectedUnit) {
        UI.showToast('Primero selecciona la unidad.', 'warning');
        return;
    }
    if (svcCompatRefacciones.length === 0) {
        UI.showToast('No hay refacciones compatibles para esta unidad.', 'warning');
        return;
    }

    document.getElementById('no_ref_hint').style.display = 'none';
    svcRefRowSeq++;
    const seq = svcRefRowSeq;
    const wrap = document.getElementById('svc_refacciones_lines');

    const line = document.createElement('div');
    line.className = 'svc-ref-line mb-3 border rounded-3 p-3 bg-white shadow-sm position-relative';
    line.dataset.rowSeq = seq;
    line.innerHTML = `
        <div class="row g-3 align-items-end">
            <div class="col-12 col-md-5">
                <label class="form-label small fw-bold text-muted text-uppercase" style="font-size: 0.65rem;">Refacción *</label>
                <div class="position-relative">
                    <input type="hidden" id="svc_ref_id_${seq}">
                    <div class="input-group input-group-sm">
                        <input type="text" id="svc_ref_buscar_${seq}" class="form-control" placeholder="Escribe para buscar..." autocomplete="off">
                        <button type="button" class="btn btn-outline-primary fw-bold" onclick="openQuickCreateRefaccionModal(${seq})" title="Crear nueva refacción en catálogo (+)">
                            <i class="bi bi-plus-lg"></i>
                        </button>
                    </div>
                    <div id="svc_ref_dd_${seq}" class="combo-dropdown svc-ref-dd shadow" hidden></div>
                </div>
                <div id="svc_ref_stock_info_${seq}" class="small mt-1" style="display: none;">
                    Stock: <strong class="stock-val">0</strong>
                </div>
            </div>
            <div class="col-4 col-md-2">
                <label class="form-label small fw-bold text-muted text-uppercase" style="font-size: 0.65rem;">Cant. *</label>
                <div class="input-group input-group-sm">
                    <input type="number" id="svc_ref_qty_${seq}" class="form-control form-control-sm" min="0.01" step="0.01" value="1">
                    <select id="svc_ref_unit_${seq}" class="form-select border-start-0" style="max-width: 75px; padding: 2px 4px; font-size: 0.75rem;"></select>
                </div>
            </div>
            <div class="col-4 col-md-2">
                <label class="form-label small fw-bold text-muted text-uppercase" style="font-size: 0.65rem;">Costo Unit. ($)</label>
                <input type="number" id="svc_ref_cost_${seq}" class="form-control form-control-sm" min="0" step="0.01" value="0">
            </div>
            <div class="col-4 col-md-2 text-end">
                <label class="form-label small fw-bold text-muted text-uppercase d-block" style="font-size: 0.65rem;">Subtotal</label>
                <div id="svc_ref_sub_${seq}" class="fw-bold text-dark pt-1" style="font-size: 0.9rem;">$0.00</div>
            </div>
            <div class="col-12 col-md-1 text-end mt-3 mt-md-0 d-flex justify-content-end align-items-center">
                <button type="button" class="btn btn-sm btn-outline-danger mt-md-4" onclick="this.closest('.svc-ref-line').remove(); updateSvcCostTotals(); checkRefHint();" title="Eliminar">
                    <i class="bi bi-trash"></i>
                </button>
            </div>
        </div>
        <div id="stock_warning_${seq}" class="small text-danger mt-2 fw-bold" style="display: none;">
            <i class="bi bi-exclamation-triangle-fill me-1"></i>Supera stock disponible.
        </div>
    `;

    wrap.appendChild(line);

    // Bindings
    const input = line.querySelector(`#svc_ref_buscar_${seq}`);
    const dd = line.querySelector(`#svc_ref_dd_${seq}`);
    const qtyInput = line.querySelector(`#svc_ref_qty_${seq}`);
    const costInput = line.querySelector(`#svc_ref_cost_${seq}`);
    const unitSelect = line.querySelector(`#svc_ref_unit_${seq}`);

    input.addEventListener('input', () => {
        document.getElementById(`svc_ref_id_${seq}`).value = '';
        renderRefDropdown(seq, input.value);
    });

    input.addEventListener('focus', () => renderRefDropdown(seq, input.value));

    qtyInput.addEventListener('input', () => updateRowSubtotal(seq));
    costInput.addEventListener('input', () => updateRowSubtotal(seq));
    unitSelect.addEventListener('change', () => updateRowSubtotal(seq));
}
window.addServicioRefaccionRow = addServicioRefaccionRow;

function checkRefHint() {
    const wrap = document.getElementById('svc_refacciones_lines');
    if (wrap) {
        const hint = document.getElementById('no_ref_hint');
        if (hint) hint.style.display = wrap.children.length === 0 ? 'block' : 'none';
    }
}
window.checkRefHint = checkRefHint;

/**
 * Empleados Asignados Logic
 */
async function loadEmpleadosList() {
    if (svcEmpleadosCache.length > 0) return svcEmpleadosCache;
    try {
        const res = await API.get('/empleados/listar.php');
        svcEmpleadosCache = Array.isArray(res.data) ? res.data : [];
    } catch (err) {
        svcEmpleadosCache = [];
    }
    return svcEmpleadosCache;
}

async function addServicioEmpleadoRow(empData = null) {
    const list = await loadEmpleadosList();
    svcEmpRowSeq++;
    const seq = svcEmpRowSeq;
    const wrap = document.getElementById('svc_empleados_lines');
    if (!wrap) return;
    const hint = document.getElementById('no_emp_hint');
    if (hint) hint.style.display = 'none';

    const line = document.createElement('div');
    line.className = 'svc-emp-line border rounded-3 p-3 mb-2 bg-white shadow-sm position-relative';
    line.dataset.rowSeq = seq;

    const selectedEmpId = empData ? (empData.id_empleado || empData.id) : '';
    const selectedObs = empData ? (empData.observaciones || '') : '';

    let optionsHtml = '<option value="">-- Seleccionar Empleado --</option>';
    list.forEach(e => {
        const idVal = e.id_empleado || e.id;
        const isSel = String(idVal) === String(selectedEmpId) ? 'selected' : '';
        optionsHtml += `<option value="${idVal}" ${isSel}>${escapeHtml(e.nombre)} (${escapeHtml(e.puesto || 'Empleado')})</option>`;
    });

    line.innerHTML = `
        <div class="row g-2 align-items-center">
            <div class="col-md-5">
                <label class="form-label small text-muted text-uppercase fw-bold mb-1">Empleado / Técnico *</label>
                <select id="svc_emp_id_${seq}" class="form-select form-select-sm fw-semibold" onchange="checkEmpHint()">
                    ${optionsHtml}
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label small text-muted text-uppercase fw-bold mb-1">Observaciones / Rol</label>
                <input type="text" id="svc_emp_obs_${seq}" class="form-control form-control-sm" placeholder="Ej: Diagnóstico, mecánico principal..." value="${escapeHtml(selectedObs)}">
            </div>
            <div class="col-md-1 text-end pt-3">
                <button type="button" class="btn btn-outline-danger btn-sm border-0 rounded-circle" onclick="this.closest('.svc-emp-line').remove(); checkEmpHint();" title="Quitar">
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>
        </div>
    `;
    wrap.appendChild(line);
    checkEmpHint();
}
window.addServicioEmpleadoRow = addServicioEmpleadoRow;

function checkEmpHint() {
    const wrap = document.getElementById('svc_empleados_lines');
    if (!wrap) return;
    const hint = document.getElementById('no_emp_hint');
    if (hint) hint.style.display = wrap.children.length === 0 ? 'block' : 'none';
}
window.checkEmpHint = checkEmpHint;

function renderRefDropdown(seq, query) {
    const dd = document.getElementById(`svc_ref_dd_${seq}`);
    const q = query.trim().toLowerCase();
    
    let list = svcCompatRefacciones;
    if (q) {
        list = list.filter(r => 
            (r.nombre || '').toLowerCase().includes(q) || 
            (r.numero_parte || '').toLowerCase().includes(q)
        );
    }

    dd.innerHTML = '';
    if (list.length === 0) {
        dd.innerHTML = '<div class="p-2 text-secondary text-center" style="font-size: 0.8rem;">Sin coincidencias</div>';
    } else {
        list.slice(0, 20).forEach(r => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'combo-option w-100 text-start p-2 border-0 bg-white';
            btn.style.cursor = 'pointer';
            const stock = parseInt(r.stock_actual || r.stock || 0);
            const stockColor = stock > 0 ? 'var(--color-accent)' : 'var(--danger-color)';
            
            btn.innerHTML = `
                <div class="d-flex justify-content-between align-items-center">
                    <div style="font-weight: 600; color: var(--text-primary);">${escapeHtml(r.nombre)}</div>
                    <div style="font-size: 0.7rem; font-weight: 700; color: ${stockColor}; background: #f0f0f0; padding: 2px 6px; border-radius: 4px;">
                        Stock: ${stock}
                    </div>
                </div>
                <div style="font-size: 0.75rem; color: var(--text-secondary); margin-top: 2px;">
                    ${escapeHtml(r.numero_parte || 'S/N')} · ${formatMoneyEs(r.costo_unitario)}
                </div>
            `;
            btn.onclick = () => {
                document.getElementById(`svc_ref_id_${seq}`).value = r.id_refaccion || r.id;
                document.getElementById(`svc_ref_buscar_${seq}`).value = r.nombre;
                document.getElementById(`svc_ref_cost_${seq}`).value = r.costo_unitario || 0;
                
                const baseUnit = r.unidad_medida || 'pz';
                populateUnitDropdown(seq, baseUnit, baseUnit);

                const stockEl = document.getElementById(`svc_ref_stock_info_${seq}`);
                if (stockEl) {
                    const stockVal = parseFloat(r.stock_actual || r.stock || 0);
                    stockEl.querySelector('.stock-val').textContent = `${stockVal} ${baseUnit}`;
                    stockEl.style.color = stockVal > 0 ? '#28a745' : '#dc3545';
                    stockEl.style.display = 'block';
                }
                
                dd.hidden = true;
                updateRowSubtotal(seq);
            };
            dd.appendChild(btn);
        });
    }
    dd.hidden = false;
}

function updateRowSubtotal(seq) {
    const id = document.getElementById(`svc_ref_id_${seq}`).value;
    const qty = parseFloat(document.getElementById(`svc_ref_qty_${seq}`).value) || 0;
    const cost = parseFloat(document.getElementById(`svc_ref_cost_${seq}`).value) || 0;
    const subEl = document.getElementById(`svc_ref_sub_${seq}`);
    const unitSelect = document.getElementById(`svc_ref_unit_${seq}`);
    const unit = unitSelect ? unitSelect.value : 'pz';
    
    let qtyBase = qty;

    // Validar Stock visualmente
    if (id) {
        const r = svcCompatRefacciones.find(x => String(x.id_refaccion || x.id) === id);
        if (r) {
            qtyBase = convertUnitQtyJs(qty, unit, r.unidad_medida);
            const line = document.querySelector(`.svc-ref-line[data-row-seq="${seq}"]`);
            const oldQtyBase = line ? (parseFloat(line.dataset.oldQty) || 0) : 0;
            const stock = parseFloat(r.stock_actual || r.stock || 0);
            const availableStock = stock + oldQtyBase;
            const warning = document.getElementById(`stock_warning_${seq}`);
            if (qtyBase > availableStock) {
                warning.style.display = 'block';
                document.getElementById(`svc_ref_qty_${seq}`).style.borderColor = '#dc3545';
            } else {
                warning.style.display = 'none';
                document.getElementById(`svc_ref_qty_${seq}`).style.borderColor = '';
            }
        }
    }

    if (id && Number.isFinite(qty)) {
        subEl.textContent = formatMoneyEs(cost * qtyBase);
    } else {
        subEl.textContent = '$0.00';
    }
    updateSvcCostTotals();
}

function updateSvcCostTotals() {
    const manoVal = parseFloat(document.getElementById('s_costo_mano_obra').value) || 0;
    let sumRef = 0;

    document.querySelectorAll('.svc-ref-line').forEach(line => {
        const seq = line.dataset.rowSeq;
        const id = document.getElementById(`svc_ref_id_${seq}`).value;
        const qty = parseFloat(document.getElementById(`svc_ref_qty_${seq}`).value) || 0;
        const unitSelect = document.getElementById(`svc_ref_unit_${seq}`);
        const unit = unitSelect ? unitSelect.value : 'pz';
        const r = svcCompatRefacciones.find(x => String(x.id_refaccion || x.id) === id);
        if (r) {
            const qtyBase = convertUnitQtyJs(qty, unit, r.unidad_medida);
            sumRef += (parseFloat(r.costo_unitario) || 0) * qtyBase;
        }
    });

    document.getElementById('svc_sum_refacciones').textContent = formatMoneyEs(sumRef);
    document.getElementById('svc_sum_mano').textContent = formatMoneyEs(manoVal);
    document.getElementById('svc_sum_total').textContent = formatMoneyEs(sumRef + manoVal);
    
    saveDraft();
}

/**
 * History
 */
async function searchServiciosPorUnidad(idUnidad) {
    const container = document.getElementById('serviciosList');
    container.innerHTML = '<div class="text-center p-5 text-secondary">Cargando historial...</div>';
    try {
        const response = await API.get(`/servicios_mecanicos/listar_por_unidad.php?id_unidad=${encodeURIComponent(idUnidad)}`);
        renderServicios(Array.isArray(response.data) ? response.data : []);
    } catch {
        container.innerHTML = '<div class="text-center p-5 text-secondary">Error al cargar historial.</div>';
    }
}

function renderServicios(list) {
    const container = document.getElementById('serviciosList');
    container.innerHTML = '';
    
    if (list.length === 0) {
        container.innerHTML = `
            <div class="col-12">
                <div class="card border-0 shadow-sm rounded-4 p-5 text-center bg-white">
                    <div class="text-muted opacity-25 mb-3"><i class="bi bi-clock-history fs-1"></i></div>
                    <h5 class="text-dark fw-bold">Sin Historial</h5>
                    <p class="text-muted mb-0">No se han registrado mantenimientos previos para esta unidad.</p>
                </div>
            </div>
        `;
        return;
    }

    let html = '';
    const puedeCambiarEstado = ['mecanico', 'administrador', 'administrador_sistema'].includes(Auth.getUser()?.rol);
    const estadosUnidad = [
        { val: 'activa', label: 'Activa' },
        { val: 'en_mantenimiento', label: 'En Mantenimiento' },
        { val: 'inactiva', label: 'Inactiva' }
    ];
    list.forEach(s => {
        const id_s = s.id_servicio || s.id;
        const tipo = (s.tipo_mantenimiento || 'servicio').toUpperCase();
        const total = parseFloat(s.costo_total || s.costo || 0);

        const estadoUnidad = s.estado_unidad || 'activa';
        let estadoOptions = '';
        if (!['activa', 'en_mantenimiento', 'inactiva'].includes(estadoUnidad)) {
            estadoOptions += `<option value="${escapeHtml(estadoUnidad)}" selected disabled>${escapeHtml(formatStatus(estadoUnidad))}</option>`;
        }
        estadosUnidad.forEach(e => {
            estadoOptions += `<option value="${e.val}" ${estadoUnidad === e.val ? 'selected' : ''}>${e.label}</option>`;
        });

        html += `
        <div class="col-md-6 col-lg-4">
            <div class="service-entry-card h-100 d-flex flex-column" onclick="openDetailModal(${Number(id_s)})">
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <span class="badge-tc bg-light text-primary border px-2 py-1">${escapeHtml(tipo)}</span>
                    <span class="small text-muted fw-semibold"><i class="bi bi-calendar3 me-1"></i>${escapeHtml(s.fecha_servicio || s.fecha || '')}</span>
                </div>
                
                <div class="mb-3">
                    <div class="small text-muted text-uppercase fw-bold mb-1" style="font-size: 0.6rem; letter-spacing: 1px;">Costo Total</div>
                    <div class="h4 fw-bold text-dark mb-0">${formatMoneyEs(total)}</div>
                </div>
                
                <p class="text-muted small mb-4 flex-grow-1" style="display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; line-height: 1.6;">
                    ${escapeHtml(s.concepto || s.descripcion || 'Sin descripción detallada.')}
                </p>
                
                <div class="pt-3 border-top d-flex justify-content-between align-items-center">
                    <span class="small text-muted"><i class="bi bi-person-fill me-1"></i>Registrado</span>
                    <button class="btn btn-link btn-sm text-decoration-none fw-bold p-0" style="color: var(--tc-primary);">
                        DETALLES <i class="bi bi-arrow-right ms-1"></i>
                    </button>
                </div>
            </div>
        </div>`;
    });
    container.innerHTML = html;
}

async function cambiarEstadoUnidadDesdeHeader(idUnidad, nuevoEstado, selectEl) {
    if (!idUnidad || !nuevoEstado) return;
    const prev = window.selectedUnidad ? window.selectedUnidad.estado : null;
    if (prev === nuevoEstado) return;

    if (nuevoEstado === 'inactiva' || nuevoEstado === 'fuera_servicio') {
        if (!confirm(`¿Estás seguro de que deseas cambiar el estado de la unidad a "${formatStatus(nuevoEstado).toUpperCase()}"?`)) {
            if (selectEl && prev) selectEl.value = prev;
            return;
        }
    }

    try {
        UI.showLoading();
        const response = await API.post('/unidades/cambiar_estado.php', { id_unidad: idUnidad, estado: nuevoEstado });
        if (response && response.success) {
            UI.showToast(`Estado de unidad actualizado a: ${formatStatus(nuevoEstado)}`, 'success');
            if (window.selectedUnidad) {
                window.selectedUnidad.estado = nuevoEstado;
                renderSelectedUnidadCard(window.selectedUnidad, clearSelection);
            }
        } else {
            if (selectEl && prev) selectEl.value = prev;
            UI.showToast(response?.message || 'No se pudo cambiar el estado de la unidad.', 'danger');
        }
    } catch (err) {
        if (selectEl && prev) selectEl.value = prev;
        UI.showToast(err?.message || 'Error al cambiar el estado.', 'danger');
    } finally {
        UI.hideLoading();
    }
}

/**
 * Submit Logic
 *
 * Validación anti-duplicado: agrupa las filas por id_refaccion y valida
 * el stock considerando la cantidad TOTAL entre todas las filas de la misma
 * refacción, evitando el bypass de stock por filas repetidas.
 */
async function handleAddServicio(e) {
    e.preventDefault();
    if (!svcModalSelectedUnit) {
        UI.showToast('Selecciona una unidad.', 'warning');
        return;
    }

    const concepto   = document.getElementById('s_concepto').value.trim();
    const costoMano  = parseFloat(document.getElementById('s_costo_mano_obra').value) || 0;

    // ── Paso 1: Leer todas las filas y AGRUPAR por id_refaccion en la unidad base ──────────────
    const refMap = new Map(); // id_refaccion → { r, totalQtyBase, cost }

    document.querySelectorAll('.svc-ref-line').forEach(line => {
        const seq  = line.dataset.rowSeq;
        const id   = document.getElementById(`svc_ref_id_${seq}`).value;
        const qty  = parseFloat(document.getElementById(`svc_ref_qty_${seq}`).value) || 0;
        const unit = document.getElementById(`svc_ref_unit_${seq}`)?.value || 'pz';
        const cost = parseFloat(document.getElementById(`svc_ref_cost_${seq}`).value) || 0;

        if (!id || qty <= 0) return;
        const r = svcCompatRefacciones.find(x => String(x.id_refaccion || x.id) === id);
        if (!r) return;

        const qtyBase = convertUnitQtyJs(qty, unit, r.unidad_medida);

        if (refMap.has(id)) {
            refMap.get(id).totalQtyBase += qtyBase;
        } else {
            refMap.set(id, { r, totalQtyBase: qtyBase, cost });
        }
    });

    // ── Paso 2: Validar stock usando la cantidad TOTAL por refacción y restando oldQty ──
    let stockError = false;
    const duplicatesFound = [];

    // Calcular las cantidades antiguas para cada refacción
    const oldQtyMap = new Map();
    document.querySelectorAll('.svc-ref-line').forEach(line => {
        const seq = line.dataset.rowSeq;
        const id = document.getElementById(`svc_ref_id_${seq}`).value;
        const oldQty = parseFloat(line.dataset.oldQty) || 0;
        if (id && oldQty > 0) {
            oldQtyMap.set(id, (oldQtyMap.get(id) || 0) + oldQty);
        }
    });

    for (const [id, entry] of refMap) {
        const stockActual = parseFloat(entry.r.stock_actual || entry.r.stock || 0);
        const oldQty = oldQtyMap.get(id) || 0;
        const netRequired = entry.totalQtyBase - oldQty;

        // Detectar si esta refacción apareció en más de una fila
        const rowCount = [...document.querySelectorAll('.svc-ref-line')].filter(l => {
            return document.getElementById(`svc_ref_id_${l.dataset.rowSeq}`).value === id;
        }).length;
        if (rowCount > 1) duplicatesFound.push(entry.r.nombre);

        if (netRequired > stockActual) {
            stockError = true;
            UI.showToast(
                `Stock insuficiente para "${entry.r.nombre}". ` +
                `Total solicitado: ${entry.totalQtyBase} ${entry.r.unidad_medida} (En servicio anterior: ${oldQty} ${entry.r.unidad_medida}) · Stock disponible: ${stockActual} ${entry.r.unidad_medida}`,
                'error'
            );
        }
    }

    if (stockError) return;

    // Avisar si hubo filas duplicadas (ya consolidadas automáticamente)
    if (duplicatesFound.length > 0) {
        UI.showToast(
            `Filas duplicadas consolidadas: ${duplicatesFound.join(', ')}.`,
            'info'
        );
    }

    // ── Paso 3: Construir array final con los datos originales de cada fila ────────
    let sumRef = 0;
    const refacciones = [];
    document.querySelectorAll('.svc-ref-line').forEach(line => {
        const seq = line.dataset.rowSeq;
        const id = document.getElementById(`svc_ref_id_${seq}`).value;
        const qty = parseFloat(document.getElementById(`svc_ref_qty_${seq}`).value) || 0;
        const unit = document.getElementById(`svc_ref_unit_${seq}`)?.value || 'pz';
        const cost = parseFloat(document.getElementById(`svc_ref_cost_${seq}`).value) || 0;

        if (!id || qty <= 0) return;
        const r = svcCompatRefacciones.find(x => String(x.id_refaccion || x.id) === id);
        if (!r) return;

        refacciones.push({
            id_refaccion: id,
            cantidad_usada: qty,
            unidad_medida: unit,
            precio_unitario: cost
        });

        const qtyBase = convertUnitQtyJs(qty, unit, r.unidad_medida);
        sumRef += cost * qtyBase;
    });

    const payload = {
        id_unidad:          document.getElementById('s_id_unidad').value,
        fecha_servicio:     document.getElementById('s_fecha_servicio').value,
        tipo_mantenimiento: document.getElementById('s_tipo_mantenimiento').value,
        concepto,
        costo_mano_obra:    costoMano,
        costo_refacciones:  sumRef,
        costo_total:        costoMano + sumRef,
        id_usuario:         document.getElementById('s_id_usuario').value
    };

    if (!payload.concepto) {
        UI.showToast('La descripción es obligatoria.', 'warning');
        return;
    }

    // Lectura de control
    const tipo = normalizeTipoControl(svcModalSelectedUnit);
    if (tipo === 'horas') {
        payload.horas_trabajo = parseFloat(document.getElementById('s_horas_trabajo').value) || 0;
    } else if (tipo === 'kilometraje') {
        payload.kilometraje = parseFloat(document.getElementById('s_kilometraje').value) || 0;
    } else {
        payload.lectura_control = document.getElementById(
            tipo === 'mixto' ? 's_lectura_mixto' : 's_lectura_tiempo'
        ).value;
    }

    // ── Paso 3.1: Recolectar empleados asignados ──────────────
    const empleados = [];
    document.querySelectorAll('.svc-emp-line').forEach(line => {
        const seq = line.dataset.rowSeq;
        const idEmp = document.getElementById(`svc_emp_id_${seq}`)?.value;
        const obs = document.getElementById(`svc_emp_obs_${seq}`)?.value || '';
        if (idEmp && parseInt(idEmp) > 0) {
            empleados.push({ id_empleado: parseInt(idEmp), observaciones: obs });
        }
    });

    payload.refacciones = refacciones;
    payload.empleados = empleados;

    const submitBtn = document.getElementById('svc_submit_btn');

    try {
        UI.showLoading();
        if (submitBtn) submitBtn.disabled = true;

        if (window.editingServiceId) {
            // MODO EDICIÓN: Enviar JSON a editar.php
            payload.id_mantenimiento = window.editingServiceId;
            const response = await API.post('/servicios_mecanicos/editar.php', payload);
            if (response && response.success) {
                UI.showToast('Mantenimiento actualizado correctamente.', 'success');
                clearSelection();
            }
        } else {
            // MODO REGISTRO: Enviar JSON a crear.php
            const response = await API.post('/servicios_mecanicos/crear.php', payload);
            if (response && response.success) {
                UI.showToast('Tu registro de mantenimiento ha sido guardado.', 'success');
                clearSelection();
            }
        }
    } catch (err) {
        console.error(err);
    } finally {
        if (submitBtn) submitBtn.disabled = false;
        UI.hideLoading();
    }
}

/**
 * Detail Modal (Existing Logic)
 */
async function openDetailModal(id_servicio) {
    try {
        UI.showLoading();
        const response = await API.get(`/servicios_mecanicos/detalle.php?id=${id_servicio}`);
        if (response && response.data) {
            const bundle = response.data;
            const s = bundle.servicio || bundle;
            currentServiceDetailBundle = bundle;
            const refs = bundle.refacciones_usadas || [];
            const emps = bundle.empleados_asignados || [];
            
            const content = document.getElementById('detailContent');
            content.innerHTML = `
                <div class="mb-4">
                    <h3 class="fw-bold text-primary mb-1">${escapeHtml(String(s.tipo_mantenimiento || 'SERVICIO').toUpperCase())}</h3>
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-truck text-muted"></i>
                        <span class="fw-semibold text-dark">${escapeHtml(s.nombre_unidad || 'Unidad')}</span>
                    </div>
                </div>
                
                <div class="row g-3 mb-4">
                    <div class="col-6">
                        <div class="bg-light p-2 rounded border">
                            <small class="text-muted text-uppercase fw-bold d-block" style="font-size: 0.6rem;">Fecha</small>
                            <span class="fw-bold text-dark">${escapeHtml(s.fecha_servicio || '')}</span>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="bg-light p-2 rounded border">
                            <small class="text-muted text-uppercase fw-bold d-block" style="font-size: 0.6rem;">Responsable</small>
                            <span class="fw-bold text-dark">${escapeHtml(s.responsable || 'No registrado')}</span>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="bg-light p-2 rounded border">
                            <small class="text-muted text-uppercase fw-bold d-block" style="font-size: 0.6rem;">Lectura de Control</small>
                            <span class="fw-bold text-dark">${escapeHtml(s.horas_trabajo ? s.horas_trabajo + ' hrs' : (s.kilometraje ? s.kilometraje + ' km' : (s.lectura_control || '—')))}</span>
                        </div>
                    </div>
                </div>
                
                <div class="mb-4">
                    <label class="small text-muted text-uppercase fw-bold mb-1">Descripción</label>
                    <div class="p-3 border rounded bg-white shadow-sm" style="white-space: pre-wrap; font-size: 0.9rem;">${escapeHtml(s.concepto || 'Sin descripción.')}</div>
                </div>
                
                <div class="card bg-dark text-white p-3 mb-4 border-0 rounded-3 shadow">
                    <div class="d-flex justify-content-between mb-1 opacity-75 small"><span>Mano de obra</span><span>${formatMoneyEs(s.costo_mano_obra || 0)}</span></div>
                    <div class="d-flex justify-content-between mb-2 opacity-75 small"><span>Refacciones</span><span>${formatMoneyEs(s.costo_refacciones || 0)}</span></div>
                    <div class="d-flex justify-content-between pt-2 border-top border-secondary h5 mb-0 fw-bold"><span>TOTAL</span><span class="text-primary-light" style="color: #FFB3A1;">${formatMoneyEs(s.costo_total || 0)}</span></div>
                </div>
                
                ${emps.length > 0 ? `
                    <h6 class="fw-bold mb-3 border-bottom pb-2 text-uppercase small text-muted"><i class="bi bi-people me-2 text-primary"></i>Empleados Asignados</h6>
                    <div class="list-group list-group-flush rounded border shadow-sm mb-4">
                        ${emps.map(e => `
                            <div class="list-group-item py-2 d-flex justify-content-between align-items-center">
                                <div class="d-flex align-items-center gap-2">
                                    <div class="rounded-circle bg-light border d-flex align-items-center justify-content-center text-primary fw-bold" style="width: 32px; height: 32px;">
                                        <i class="bi bi-person"></i>
                                    </div>
                                    <div>
                                        <div class="fw-bold text-dark" style="font-size: 0.85rem;">${escapeHtml(e.nombre)}</div>
                                        <div class="small text-muted" style="font-size: 0.75rem;">${escapeHtml(e.puesto || 'Técnico / Mecánico')}</div>
                                    </div>
                                </div>
                                ${e.observaciones ? `<span class="badge bg-light text-secondary border small">${escapeHtml(e.observaciones)}</span>` : ''}
                            </div>
                        `).join('')}
                    </div>
                ` : ''}

                ${refs.length > 0 ? `
                    <h6 class="fw-bold mb-3 border-bottom pb-2 text-uppercase small text-muted"><i class="bi bi-tools me-2 text-primary"></i>Refacciones Utilizadas</h6>
                    <div class="list-group list-group-flush rounded border shadow-sm mb-4">
                        ${refs.map(r => `
                            <div class="list-group-item py-3">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div class="fw-bold text-dark">${escapeHtml(r.nombre)}</div>
                                    <div class="badge bg-light text-dark border fw-bold">${escapeHtml(formatRefQty(r))}</div>
                                </div>
                                <div class="small text-muted mt-1">Costo Unitario: ${formatMoneyEs(r.precio_unitario || r.costo_unitario)}</div>
                            </div>
                        `).join('')}
                    </div>
                ` : ''}

                <!-- Acciones de Edición/Eliminación -->
                ${['mecanico', 'administrador', 'administrador_sistema'].includes(Auth.getUser()?.rol) ? `
                    ${Auth.getUser()?.rol === 'administrador_sistema' ? `
                        <div class="mt-4 pt-3 border-top d-flex gap-2">
                            <button class="btn btn-primary flex-grow-1 py-3 fw-bold rounded-3 shadow" onclick="editServicioMecanico(${Number(s.id_servicio)})">
                                <i class="bi bi-pencil-square me-2 fs-5"></i>Editar Mantenimiento
                            </button>
                            <button class="btn btn-danger px-4 py-3 fw-bold rounded-3 shadow-sm" onclick="confirmDeleteService(${Number(s.id_servicio)})" title="Eliminar Mantenimiento Administrativamente">
                                <i class="bi bi-trash-fill fs-5"></i>
                            </button>
                        </div>
                    ` : `
                        <div class="mt-4 pt-3 border-top">
                            <button class="btn btn-primary w-100 py-3 fw-bold rounded-3 shadow" onclick="editServicioMecanico(${Number(s.id_servicio)})">
                                <i class="bi bi-pencil-square me-2 fs-5"></i>Editar Mantenimiento
                            </button>
                        </div>
                    `}
                ` : ''}
            `;
            document.getElementById('detailModal').classList.add('active');
        }
    } catch (err) {
        console.error("Error in openDetailModal:", err);
        UI.showToast('No se pudo cargar el detalle.', 'error');
    } finally {
        UI.hideLoading();
    }
}

function closeDetailModal() {
    const modal = document.getElementById('detailModal');
    if (modal) modal.classList.remove('active');
}
window.openDetailModal = openDetailModal;
window.closeDetailModal = closeDetailModal;

/**
 * GLOBAL MODAL LOGIC
 */
let modalSelectedUnit = null;
let modalCompatRef = [];
let modalRefRowSeq = 0;

function openAddServicioGlobal() {
    if (!svcModalSelectedUnit) {
        UI.showToast('Selecciona una unidad primero.', 'warning');
        const searchInput = document.getElementById('s_unidad_buscar');
        if (searchInput) {
            searchInput.focus();
        }
        return;
    }
    showServiceForm();
}
window.openAddServicioGlobal = openAddServicioGlobal;

function closeAddServicioModal() {
    document.getElementById('addServicioModal').classList.remove('active');
}
window.closeAddServicioModal = closeAddServicioModal;

// Search in Modal
document.getElementById('modal_unit_search')?.addEventListener('input', UI.debounce(async (e) => {
    const q = e.target.value.trim();
    const resDiv = document.getElementById('modal_unit_results');
    if (q.length < 2) {
        resDiv.style.display = 'none';
        return;
    }
    
    try {
        const response = await API.get(`/unidades/buscar.php?q=${encodeURIComponent(q)}`);
        const list = response.data || [];
        resDiv.innerHTML = '';
        if (list.length > 0) {
            resDiv.style.display = 'grid';
            list.forEach(u => {
                const card = document.createElement('div');
                card.className = 'col-6';
                card.innerHTML = `
                    <div class="card h-100 border shadow-sm p-2 module-card" style="cursor: pointer;" onclick="selectModalUnit(${JSON.stringify(u).replace(/"/g, '&quot;')})">
                        <div class="d-flex align-items-center gap-2">
                            <div class="rounded border" style="width: 40px; height: 40px; flex-shrink: 0;">
                                ${u.foto ? `<img src="${escapeHtml(typeof getImageUrl === 'function' ? getImageUrl(u.foto) : `../${u.foto}`)}" class="w-100 h-100 object-fit-cover">` : `<div class="w-100 h-100 bg-light d-flex align-items-center justify-content-center"><i class="bi bi-truck opacity-25"></i></div>`}
                            </div>
                            <div class="overflow-hidden">
                                <div class="fw-bold text-dark small text-truncate" title="${escapeHtml(u.nombre_unidad)}">${escapeHtml(u.nombre_unidad)}</div>
                                <div class="text-muted" style="font-size: 0.7rem;">Eco: ${escapeHtml(u.numero_economico || '—')}</div>
                            </div>
                        </div>
                    </div>
                `;
                resDiv.appendChild(card);
            });
        } else {
            resDiv.style.display = 'none';
        }
    } catch (err) { console.error(err); }
}, 300));

async function selectModalUnit(u) {
    modalSelectedUnit = u;
    document.getElementById('modal_step_unit').style.display = 'none';
    document.getElementById('modal_step_form').style.display = 'block';
    
    // Summary
    const summaryDiv = document.getElementById('modal_selected_unit_summary');
    summaryDiv.innerHTML = `
        <div class="bg-light p-4 rounded-4 border-0 shadow-sm d-flex justify-content-between align-items-center mb-4">
            <div class="d-flex align-items-center gap-3">
                <div class="rounded-circle overflow-hidden bg-white shadow-sm border border-2 border-white" style="width: 56px; height: 56px;">
                    ${u.foto ? `<img src="${escapeHtml(typeof getImageUrl === 'function' ? getImageUrl(u.foto) : `../${u.foto}`)}" class="w-100 h-100 object-fit-cover">` : `<div class="w-100 h-100 d-flex align-items-center justify-content-center text-muted bg-light"><i class="bi bi-truck fs-4"></i></div>`}
                </div>
                <div>
                    <h5 class="fw-bold mb-0 text-dark">${escapeHtml(u.nombre_unidad)}</h5>
                    <div class="small text-muted fw-semibold text-uppercase" style="font-size: 0.65rem; letter-spacing: 0.5px;">Eco: ${escapeHtml(u.numero_economico || '-')} · Placas: ${escapeHtml(u.placas || '-')}</div>
                </div>
            </div>
            <button type="button" class="btn btn-white btn-sm border rounded-pill px-3 shadow-sm fw-bold" onclick="resetModalSelection()">
                <i class="bi bi-arrow-left-right me-1"></i>Cambiar
            </button>
        </div>
    `;
    
    // Control Fields
    const tipo = normalizeTipoControl(u);
    const wrap = document.getElementById('m_control_wrap');
    wrap.innerHTML = '';
    
    if (tipo === 'horas') {
        wrap.innerHTML = `<div class="input-group shadow-sm"><input type="number" id="m_horas_trabajo" class="form-control" min="0" step="any" placeholder="Lectura actual" required><span class="input-group-text bg-white">Horas</span></div>`;
    } else if (tipo === 'kilometraje') {
        wrap.innerHTML = `<div class="input-group shadow-sm"><input type="number" id="m_kilometraje" class="form-control" placeholder="Lectura actual" required><span class="input-group-text bg-white">KM</span></div>`;
    } else if (tipo === 'mixto') {
        wrap.innerHTML = `<textarea id="m_lectura_mixto" class="form-control shadow-sm" rows="2" placeholder="Ej: 350 hrs / 12000 km" required></textarea>`;
    } else {
        wrap.innerHTML = `<input type="text" id="m_lectura_tiempo" class="form-control shadow-sm" placeholder="Lectura de Tiempo" required>`;
    }
    
    // Load refacciones
    try {
        const r = await API.get(`/refacciones/por_unidad.php?id_unidad=${u.id_unidad || u.id}`);
        modalCompatRef = r.data || [];
    } catch (e) { modalCompatRef = []; }
}


function resetModalSelection() {
    modalSelectedUnit = null;
    document.getElementById('modal_step_unit').style.display = 'block';
    document.getElementById('modal_step_form').style.display = 'none';
    document.getElementById('modal_unit_search').value = '';
    document.getElementById('modal_unit_search').focus();
}
window.resetModalSelection = resetModalSelection;

function addModalRefRow() {
    modalRefRowSeq++;
    const seq = modalRefRowSeq;
    const wrap = document.getElementById('m_refacciones_lines');
    
    const div = document.createElement('div');
    div.className = 'modal-ref-line mb-3 p-3 bg-light rounded-4 border border-white shadow-sm position-relative';
    div.dataset.rowSeq = seq;
    div.innerHTML = `
        <button type="button" class="btn btn-link text-danger p-1 position-absolute top-0 end-0 mt-2 me-2" onclick="this.closest('.modal-ref-line').remove(); updateModalTotals();" title="Quitar refacción">
            <i class="bi bi-trash3-fill fs-5"></i>
        </button>
        <div class="row g-3">
            <div class="col-12 col-md-6" style="position: relative;">
                <label class="form-label-tc">Refacción / Repuesto *</label>
                <input type="hidden" id="m_ref_id_${seq}" value="">
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-white border-end-0"><i class="bi bi-search"></i></span>
                    <input type="text" id="m_ref_search_${seq}" class="form-control form-control-sm border-start-0 ps-0" placeholder="Escribe para buscar..." autocomplete="off">
                </div>
                <div id="m_ref_dd_${seq}" class="combo-dropdown" hidden></div>
                <div id="m_ref_stock_info_${seq}" class="small mt-1" style="display: none;">
                    <span class="opacity-75">Stock disponible:</span> <strong class="stock-val">0</strong>
                </div>
            </div>
            <div class="col-4 col-md-2">
                <label class="form-label-tc">Cantidad</label>
                <div class="input-group input-group-sm">
                    <input type="number" id="m_ref_qty_${seq}" class="form-control form-control-sm text-center fw-bold" value="1" min="0.01" step="0.01">
                    <select id="m_ref_unit_${seq}" class="form-select border-start-0" style="max-width: 75px; padding: 2px 4px; font-size: 0.75rem;"></select>
                </div>
            </div>
            <div class="col-8 col-md-4">
                <label class="form-label-tc">Costo Unitario ($)</label>
                <div class="input-group input-group-sm">
                    <span class="input-group-text">$</span>
                    <input type="number" id="m_ref_cost_${seq}" class="form-control form-control-sm text-end fw-bold" value="0" min="0" step="0.01">
                </div>
            </div>
        </div>
        <div id="m_stock_warning_${seq}" class="badge bg-danger-subtle text-danger mt-2 w-100 text-start border-0 py-2" style="display: none;">
            <i class="bi bi-exclamation-triangle-fill me-2"></i>Stock insuficiente en almacén.
        </div>
    `;
    wrap.appendChild(div);
    
    const input = div.querySelector(`#m_ref_search_${seq}`);
    const dd = div.querySelector(`#m_ref_dd_${seq}`);
    const qtyInput = div.querySelector(`#m_ref_qty_${seq}`);
    const costInput = div.querySelector(`#m_ref_cost_${seq}`);
    const unitSelect = div.querySelector(`#m_ref_unit_${seq}`);
    
    input.addEventListener('input', () => {
        const q = input.value.trim().toLowerCase();
        if (q.length < 1) { dd.hidden = true; return; }
        
        const matches = modalCompatRef.filter(r => 
            r.nombre.toLowerCase().includes(q) || 
            (r.numero_parte && r.numero_parte.toLowerCase().includes(q))
        );
        
        dd.innerHTML = '';
        if (matches.length > 0) {
            dd.hidden = false;
            matches.forEach(m => {
                const item = document.createElement('div');
                item.className = 'combo-item';
                const stockVal = parseFloat(m.stock_actual) || 0;
                const stockColor = stockVal > 0 ? '#28a745' : '#dc3545';
                
                item.innerHTML = `
                    <div class="d-flex justify-content-between">
                        <span>${escapeHtml(m.nombre)}</span>
                        <span style="color:${stockColor}; font-weight:700;">Stock: ${stockVal}</span>
                    </div>
                    <small class="text-secondary">${escapeHtml(m.numero_parte || '')}</small>
                `;
                item.onclick = () => {
                    input.value = m.nombre;
                    document.getElementById(`m_ref_id_${seq}`).value = m.id_refaccion || m.id;
                    costInput.value = m.costo_unitario || 0;
                    
                    const baseUnit = m.unidad_medida || 'pz';
                    populateModalUnitDropdown(seq, baseUnit, baseUnit);

                    const stockEl = document.getElementById(`m_ref_stock_info_${seq}`);
                    if (stockEl) {
                        const sVal = parseFloat(m.stock_actual || 0);
                        stockEl.querySelector('.stock-val').textContent = `${sVal} ${baseUnit}`;
                        stockEl.style.color = sVal > 0 ? '#28a745' : '#dc3545';
                        stockEl.style.display = 'block';
                    }
                    
                    dd.hidden = true;
                    updateModalTotals();
                };
                dd.appendChild(item);
            });
        } else {
            dd.hidden = true;
        }
    });
    
    qtyInput.addEventListener('input', updateModalTotals);
    costInput.addEventListener('input', updateModalTotals);
    unitSelect.addEventListener('change', updateModalTotals);
}
window.addModalRefRow = addModalRefRow;

function updateModalTotals() {
    const mano = parseFloat(document.getElementById('m_costo_mano_obra').value) || 0;
    let sumRef = 0;
    
    document.querySelectorAll('.modal-ref-line').forEach(line => {
        const id = line.querySelector('input[type="hidden"]').value;
        const qtyInput = line.querySelector('input[type="number"][id^="m_ref_qty_"]');
        const costInput = line.querySelector('input[type="number"][id^="m_ref_cost_"]');
        const unitSelect = line.querySelector('select[id^="m_ref_unit_"]');
        
        const qty = parseFloat(qtyInput.value) || 0;
        const cost = parseFloat(costInput.value) || 0;
        const unit = unitSelect ? unitSelect.value : 'pz';
        
        // Validar Stock visualmente en Modal
        if (id) {
            const r = modalCompatRef.find(x => String(x.id_refaccion || x.id) === id);
            if (r) {
                const qtyBase = convertUnitQtyJs(qty, unit, r.unidad_medida);
                const stock = parseFloat(r.stock_actual || r.stock || 0);
                const warning = line.querySelector('div[id^="m_stock_warning_"]');
                if (qtyBase > stock) {
                    warning.style.display = 'block';
                    qtyInput.style.borderColor = '#dc3545';
                } else {
                    warning.style.display = 'none';
                    qtyInput.style.borderColor = '';
                }
                sumRef += cost * qtyBase;
            }
        }
    });
    
    document.getElementById('m_sum_total').textContent = formatMoneyEs(mano + sumRef);
}
document.getElementById('m_costo_mano_obra')?.addEventListener('input', updateModalTotals);

document.getElementById('modalAddServicioForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!modalSelectedUnit) return;
    
    // Manual Validation
    const fecha = document.getElementById('m_fecha_servicio').value;
    const concepto = document.getElementById('m_concepto').value.trim();
    const tipo = normalizeTipoControl(modalSelectedUnit);
    
    if (!fecha) { UI.showToast('La fecha es obligatoria.', 'warning'); return; }
    if (!concepto) { UI.showToast('La descripción es obligatoria.', 'warning'); return; }
    
    let lecturaVal = null;
    if (tipo === 'horas') {
        lecturaVal = document.getElementById('m_horas_trabajo').value;
    } else if (tipo === 'kilometraje') {
        lecturaVal = document.getElementById('m_kilometraje').value;
    } else if (tipo === 'mixto') {
        lecturaVal = document.getElementById('m_lectura_mixto').value;
    } else {
        lecturaVal = document.getElementById('m_lectura_tiempo').value;
    }
    
    if (!lecturaVal && lecturaVal !== 0) {
        UI.showToast('La lectura de control es obligatoria.', 'warning');
        return;
    }

    const mano = parseFloat(document.getElementById('m_costo_mano_obra').value) || 0;
    let sumRef = 0;
    const refacciones = [];
    
    let stockError = false;
    document.querySelectorAll('.modal-ref-line').forEach(line => {
        const id = line.querySelector('input[type="hidden"]').value;
        const qtyInput = line.querySelector('input[type="number"][id^="m_ref_qty_"]');
        const costInput = line.querySelector('input[type="number"][id^="m_ref_cost_"]');
        const unitSelect = line.querySelector('select[id^="m_ref_unit_"]');
        
        const qty = parseFloat(qtyInput.value) || 0;
        const cost = parseFloat(costInput.value) || 0;
        const unit = unitSelect ? unitSelect.value : 'pz';
        
        if (id && qty > 0) {
            const r = modalCompatRef.find(x => String(x.id_refaccion || x.id) === id);
            const qtyBase = r ? convertUnitQtyJs(qty, unit, r.unidad_medida) : qty;
            const stockActual = r ? parseFloat(r.stock_actual || r.stock || 0) : 0;
            
            if (qtyBase > stockActual) {
                stockError = true;
                UI.showToast(`Stock insuficiente para: ${r ? r.nombre : 'una refacción'}. Disponible: ${stockActual} ${r ? r.unidad_medida : ''}`, 'error');
            }

            refacciones.push({
                id_refaccion: id,
                cantidad_usada: qty,
                unidad_medida: unit,
                costo_unitario: cost,
                precio_unitario: cost
            });
            sumRef += cost * qtyBase;
        }
    });
    
    if (stockError) return;
    
    const payload = {
        id_unidad: modalSelectedUnit.id_unidad || modalSelectedUnit.id,
        fecha_servicio: fecha,
        tipo_mantenimiento: document.getElementById('m_tipo_mantenimiento').value,
        concepto,
        costo_mano_obra: mano,
        costo_refacciones: sumRef,
        costo_total: mano + sumRef,
        refacciones
    };
    
    // Assign Readings to payload
    if (tipo === 'horas') payload.horas_trabajo = parseFloat(lecturaVal) || 0;
    else if (tipo === 'kilometraje') payload.kilometraje = parseFloat(lecturaVal) || 0;
    else payload.lectura_control = lecturaVal;
    
    try {
        UI.showLoading();
        const response = await API.post('/servicios_mecanicos/crear.php', payload);
        if (response && response.success) {
            UI.showToast('Tu registro de mantenimiento ha sido guardado.', 'success');
            closeAddServicioModal();
            // If we were viewing the history of this same unit, refresh it
            if (svcModalSelectedUnit && String(svcModalSelectedUnit.id_unidad || svcModalSelectedUnit.id) === String(payload.id_unidad)) {
                searchServiciosPorUnidad(payload.id_unidad);
            }
        }
    } catch (err) { } finally { UI.hideLoading(); }
});

function formatIntervaloServicios(u) {
    if (!u.tipo_control) return '-';
    const parts = [];
    const ctrl = u.tipo_control.toLowerCase().trim();
    if (ctrl === 'horas') {
        if (u.intervalo_horas) parts.push(`${u.intervalo_horas} hs`);
    } else if (ctrl === 'kilometraje' || ctrl === 'kilometros' || ctrl === 'km') {
        if (u.intervalo_km) parts.push(`${u.intervalo_km} km`);
    } else if (ctrl === 'tiempo') {
        if (u.intervalo_dias) parts.push(`${u.intervalo_dias} días`);
    } else if (ctrl === 'mixto') {
        if (u.intervalo_horas) parts.push(`${u.intervalo_horas} hs`);
        if (u.intervalo_km) parts.push(`${u.intervalo_km} km`);
        if (u.intervalo_dias) parts.push(`${u.intervalo_dias} días`);
    }
    return parts.length > 0 ? parts.join(' / ') : '-';
}

/**
 * HELPER FUNCTIONS FOR MAINTENANCE EDITING
 */
async function loadUsersList() {
    if (usersListCache.length > 0) return;
    try {
        const response = await API.get('/usuarios/listar_por_rol.php');
        usersListCache = response.data || [];
    } catch (err) {
        console.error('Error al cargar lista de usuarios:', err);
    }
}

function populateUsersDropdown() {
    const select = document.getElementById('s_id_usuario');
    if (!select) return;
    
    select.innerHTML = usersListCache.map(u => 
        `<option value="${escapeHtml(u.id_usuario)}">${escapeHtml(u.nombre)} (${escapeHtml(u.rol)})</option>`
    ).join('');
    
    // Default to currently logged-in user
    const user = Auth.getUser();
    if (user && user.id_usuario) {
        select.value = user.id_usuario;
    }
}

async function editServicioMecanico(idServicio) {
    closeDetailModal();
    try {
        UI.showLoading();
        
        // 1. Obtener detalles del servicio mecánico
        const response = await API.get(`/servicios_mecanicos/detalle.php?id=${idServicio}`);
        if (!response || !response.success || !response.data) {
            UI.showToast('No se pudo cargar la información del servicio.', 'error');
            return;
        }
        
        const bundle = response.data;
        const s = bundle.servicio;
        const refs = bundle.refacciones_usadas || [];
        const evs = bundle.evidencias || [];
        
        // 2. Obtener detalles completos de la unidad
        const unitRes = await API.get(`/unidades/detalle.php?id=${s.id_unidad}`);
        if (!unitRes || !unitRes.success || !unitRes.data) {
            UI.showToast('No se pudo cargar la información de la unidad.', 'error');
            return;
        }
        
        const u = unitRes.data.unidad || unitRes.data;
        
        // 3. Inicializar unidad en el formulario (carga refacciones compatibles, etc.)
        await selectUnit(u);
        
        // 4. Configurar estado de edición
        window.editingServiceId = idServicio;
        document.getElementById('svc_form_title').textContent = 'Editar Mantenimiento';
        document.getElementById('svc_submit_btn').innerHTML = '<i class="bi bi-save me-2 fs-5 align-middle"></i>Guardar Cambios';
        
        // 5. Poblar campos
        document.getElementById('s_fecha_servicio').value = s.fecha_servicio;
        document.getElementById('s_tipo_mantenimiento').value = s.tipo_mantenimiento;
        document.getElementById('s_concepto').value = s.concepto;
        document.getElementById('s_costo_mano_obra').value = s.costo_mano_obra;
        
        const selectResp = document.getElementById('s_id_usuario');
        if (selectResp) {
            selectResp.value = s.id_usuario;
            // B-02: Si el usuario original está inactivo, no estará en la lista y selectResp.value no coincidirá.
            // En ese caso, inyectamos una opción temporal para mantener la coherencia y no alterar el dato al guardar.
            if (s.id_usuario && selectResp.value != s.id_usuario) {
                const opt = document.createElement('option');
                opt.value = s.id_usuario;
                opt.textContent = `${s.responsable || 'Usuario original'} (Inactivo)`;
                selectResp.appendChild(opt);
                selectResp.value = s.id_usuario;
            }
        }
        
        const tipoControl = normalizeTipoControl(u);
        if (tipoControl === 'horas') {
            document.getElementById('s_horas_trabajo').value = s.horas_trabajo || '';
        } else if (tipoControl === 'kilometraje') {
            document.getElementById('s_kilometraje').value = s.kilometraje || '';
        } else if (tipoControl === 'mixto') {
            document.getElementById('s_lectura_mixto').value = s.lectura_control || '';
        } else {
            document.getElementById('s_lectura_tiempo').value = s.lectura_control || '';
        }
        
        // 5.1 Poblar empleados asignados
        const emps = bundle.empleados_asignados || [];
        const wrapEmp = document.getElementById('svc_empleados_lines');
        if (wrapEmp) {
            wrapEmp.innerHTML = '';
            for (const empItem of emps) {
                await addServicioEmpleadoRow(empItem);
            }
            checkEmpHint();
        }
        
        // 6. Poblar refacciones usadas
        const wrapRef = document.getElementById('svc_refacciones_lines');
        wrapRef.innerHTML = '';
        document.getElementById('no_ref_hint').style.display = refs.length === 0 ? 'block' : 'none';
        
        for (const r of refs) {
            svcRefRowSeq++;
            const seq = svcRefRowSeq;
            const line = document.createElement('div');
            line.className = 'svc-ref-line mb-3 border rounded-3 p-3 bg-white shadow-sm position-relative';
            line.dataset.rowSeq = seq;
            line.dataset.oldQty = r.cantidad_usada; // Cantidad original en unidad BASE (para validación de stock)

            const baseUnit = normalizeUnit(r.unidad_medida || 'pz');
            const selectedUnit = r.unidad_original ? normalizeUnit(r.unidad_original) : baseUnit;
            // La cantidad del input debe estar en la MISMA unidad del desplegable: si el consumo
            // original fue en otra unidad (p. ej. 500 ml sobre base L), mostramos 500 ml y no 0.5 L,
            // para que al guardar el backend convierta correctamente y no aplique un factor erróneo.
            const displayQty = selectedUnit !== baseUnit && r.cantidad_original != null
                ? r.cantidad_original
                : r.cantidad_usada;
            const enServicio = formatRefQty(r);

            line.innerHTML = `
                <div class="row g-3 align-items-end">
                    <div class="col-12 col-md-5">
                        <label class="form-label small fw-bold text-muted text-uppercase" style="font-size: 0.65rem;">Refacción *</label>
                        <div class="position-relative">
                            <input type="hidden" id="svc_ref_id_${seq}" value="${escapeHtml(r.id_refaccion)}">
                            <input type="text" id="svc_ref_buscar_${seq}" class="form-control form-control-sm" placeholder="Escribe para buscar..." value="${escapeHtml(r.nombre)}" autocomplete="off">
                            <div id="svc_ref_dd_${seq}" class="combo-dropdown svc-ref-dd shadow" hidden></div>
                        </div>
                        <div id="svc_ref_stock_info_${seq}" class="small mt-1" style="color: #28a745; display: block;">
                            Stock: <strong class="stock-val">${escapeHtml(r.stock_actual ?? 0)}</strong> ${escapeHtml(baseUnit)} (En servicio: ${escapeHtml(enServicio)})
                        </div>
                    </div>
                    <div class="col-4 col-md-2">
                        <label class="form-label small fw-bold text-muted text-uppercase" style="font-size: 0.65rem;">Cant. *</label>
                        <div class="input-group input-group-sm">
                            <input type="number" id="svc_ref_qty_${seq}" class="form-control form-control-sm" min="0.01" step="0.01" value="${escapeHtml(displayQty)}">
                            <select id="svc_ref_unit_${seq}" class="form-select border-start-0" style="max-width: 75px; padding: 2px 4px; font-size: 0.75rem;"></select>
                        </div>
                    </div>
                    <div class="col-4 col-md-2">
                        <label class="form-label small fw-bold text-muted text-uppercase" style="font-size: 0.65rem;">Costo Unit. ($)</label>
                        <input type="number" id="svc_ref_cost_${seq}" class="form-control form-control-sm" min="0" step="0.01" value="${escapeHtml(r.precio_unitario)}">
                    </div>
                    <div class="col-4 col-md-2 text-end">
                        <label class="form-label small fw-bold text-muted text-uppercase d-block" style="font-size: 0.65rem;">Subtotal</label>
                        <div id="svc_ref_sub_${seq}" class="fw-bold text-dark pt-1" style="font-size: 0.9rem;">${formatMoneyEs(r.subtotal)}</div>
                    </div>
                    <div class="col-12 col-md-1 text-end mt-3 mt-md-0 d-flex justify-content-end align-items-center">
                        <button type="button" class="btn btn-sm btn-outline-danger mt-md-4" onclick="this.closest('.svc-ref-line').remove(); updateSvcCostTotals(); checkRefHint();" title="Eliminar">
                            <i class="bi bi-trash"></i>
                        </button>
                    </div>
                </div>
                <div id="stock_warning_${seq}" class="small text-danger mt-2 fw-bold" style="display: none;">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i>Supera stock disponible.
                </div>
            `;
            
            wrapRef.appendChild(line);
            
            // Bindings de la fila
            const input = line.querySelector(`#svc_ref_buscar_${seq}`);
            const qtyInput = line.querySelector(`#svc_ref_qty_${seq}`);
            const costInput = line.querySelector(`#svc_ref_cost_${seq}`);
            const unitSelect = line.querySelector(`#svc_ref_unit_${seq}`);
            
            populateUnitDropdown(seq, baseUnit, selectedUnit);
            
            input.addEventListener('input', () => {
                document.getElementById(`svc_ref_id_${seq}`).value = '';
                line.dataset.oldQty = 0;
                renderRefDropdown(seq, input.value);
            });
            input.addEventListener('focus', () => renderRefDropdown(seq, input.value));
            qtyInput.addEventListener('input', () => updateRowSubtotal(seq));
            costInput.addEventListener('input', () => updateRowSubtotal(seq));
            unitSelect.addEventListener('change', () => updateRowSubtotal(seq));
        }
        
        // 8. Actualizar totales y abrir
        updateSvcCostTotals();
        showServiceForm();
        
    } catch (err) {
        console.error(err);
        UI.showToast('Error al cargar datos para edición.', 'error');
    } finally {
        UI.hideLoading();
    }
}
window.editServicioMecanico = editServicioMecanico;

/**
 * Administrative Deletion Confirm Flow
 */
function closeConfirmDeleteModal() {
    document.getElementById('confirmDeleteModal').classList.remove('active');
}
window.closeConfirmDeleteModal = closeConfirmDeleteModal;

async function confirmDeleteService(id_servicio) {
    if (!currentServiceDetailBundle) return;
    
    const bundle = currentServiceDetailBundle;
    const s = bundle.servicio || bundle;
    const refs = bundle.refacciones_usadas || [];
    const countRefs = refs.length;
    const container = document.getElementById('confirmDeleteContent');
    container.innerHTML = `
        <div class="alert alert-warning border-warning d-flex align-items-start gap-2 mb-4" style="background-color: #fff3cd;">
            <i class="bi bi-exclamation-circle-fill text-warning fs-5"></i>
            <div>
                <strong>Atención:</strong> Esta acción es irreversible y eliminará de forma definitiva el mantenimiento y sus registros asociados del almacén.
            </div>
        </div>
        
        <h6 class="fw-bold mb-3 text-uppercase small text-muted">Resumen del Mantenimiento</h6>
        <div class="bg-light p-3 rounded border mb-4" style="font-size: 0.9rem;">
            <div class="row g-3">
                <div class="col-6"><span class="small text-muted d-block text-uppercase" style="font-size: 0.7rem;">Unidad</span><strong class="text-dark">${escapeHtml(s.nombre_unidad || 'Unidad')}</strong></div>
                <div class="col-6"><span class="small text-muted d-block text-uppercase" style="font-size: 0.7rem;">Fecha</span><strong class="text-dark">${escapeHtml(s.fecha_servicio || '')}</strong></div>
                <div class="col-6"><span class="small text-muted d-block text-uppercase" style="font-size: 0.7rem;">Tipo</span><span class="badge bg-secondary">${escapeHtml(String(s.tipo_mantenimiento || 'Servicio').toUpperCase())}</span></div>
                <div class="col-6"><span class="small text-muted d-block text-uppercase" style="font-size: 0.7rem;">Responsable Original</span><strong class="text-dark">${escapeHtml(s.responsable || 'No registrado')}</strong></div>
                <div class="col-12"><span class="small text-muted d-block text-uppercase" style="font-size: 0.7rem;">Refacciones Usadas</span><span class="badge bg-light text-dark border fw-bold">${countRefs} pza(s)</span></div>
            </div>
        </div>
        
        <div class="mb-4">
            <p class="small text-muted mb-2">Para confirmar la eliminación administrativa, escribe exactamente la palabra <strong class="text-danger">ELIMINAR</strong> a continuación:</p>
            <input type="text" id="confirmDeleteInput" class="form-control form-control-lg text-center fw-bold border-danger" placeholder="Escribe ELIMINAR..." autocomplete="off">
        </div>
        
        <div class="d-flex gap-2">
            <button class="btn btn-light border flex-grow-1 py-3 fw-bold rounded-3" onclick="closeConfirmDeleteModal()">
                Cancelar
            </button>
            <button id="btnConfirmDeleteSubmit" class="btn btn-danger flex-grow-1 py-3 fw-bold rounded-3 shadow" disabled>
                Eliminar Mantenimiento
            </button>
        </div>
    `;
    
    const input = document.getElementById('confirmDeleteInput');
    const btn = document.getElementById('btnConfirmDeleteSubmit');
    
    input.addEventListener('input', () => {
        btn.disabled = input.value !== 'ELIMINAR';
    });
    
    btn.onclick = async () => {
        btn.disabled = true;
        input.disabled = true;
        btn.innerHTML = `<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Eliminando...`;
        
        try {
            const res = await API.post('/servicios_mecanicos/eliminar.php', { id_servicio: id_servicio });
            if (res && res.success) {
                UI.showToast('Mantenimiento eliminado correctamente de forma administrativa.', 'success');
                closeConfirmDeleteModal();
                closeDetailModal();
                
                // Recargar listado si existe unidad activa seleccionada
                if (typeof currentSelectedUnidad !== 'undefined' && currentSelectedUnidad) {
                    await searchServiciosPorUnidad(currentSelectedUnidad.id_unidad);
                } else {
                    location.reload();
                }
            } else {
                UI.showToast(res?.message || 'Error al eliminar el mantenimiento.', 'danger');
                btn.disabled = false;
                input.disabled = false;
                btn.innerHTML = 'Eliminar Mantenimiento';
            }
        } catch (err) {
            UI.showToast(err?.message || 'Error de red o de servidor.', 'danger');
            btn.disabled = false;
            input.disabled = false;
            btn.innerHTML = 'Eliminar Mantenimiento';
        }
    };
    
    document.getElementById('confirmDeleteModal').classList.add('active');
}
window.confirmDeleteService = confirmDeleteService;

// ──────────────────────────────────────────────────────────
// CREACIÓN RÁPIDA DE REFACCIÓN IN-LINE DESDE MANTENIMIENTO
// ──────────────────────────────────────────────────────────
function openQuickCreateRefaccionModal(seq) {
    document.getElementById('qref_target_seq').value = seq || '';
    document.getElementById('qref_nombre').value = '';
    document.getElementById('qref_numero_parte').value = '';
    document.getElementById('qref_stock_actual').value = 1;
    document.getElementById('qref_costo_unitario').value = '0.00';
    document.getElementById('modalQuickCreateRefaccion').classList.add('active');
    setTimeout(() => {
        const input = document.getElementById('qref_nombre');
        if (input) input.focus();
    }, 150);
}
window.openQuickCreateRefaccionModal = openQuickCreateRefaccionModal;

function closeQuickCreateRefaccionModal() {
    document.getElementById('modalQuickCreateRefaccion').classList.remove('active');
}
window.closeQuickCreateRefaccionModal = closeQuickCreateRefaccionModal;

async function handleQuickCreateRefaccionSubmit(e) {
    e.preventDefault();
    const seq = document.getElementById('qref_target_seq').value;
    const nombre = document.getElementById('qref_nombre').value.trim();
    const numeroParte = document.getElementById('qref_numero_parte').value.trim();
    const stockActual = parseInt(document.getElementById('qref_stock_actual').value) || 1;
    const unidadMedida = document.getElementById('qref_unidad_medida').value;
    const costoUnitario = parseFloat(document.getElementById('qref_costo_unitario').value) || 0;

    if (!nombre) {
        UI.showToast('Ingresa el nombre de la refacción.', 'warning');
        return;
    }

    const payload = {
        nombre: nombre,
        numero_parte: numeroParte,
        stock_actual: stockActual,
        unidad_medida: unidadMedida,
        costo_unitario: costoUnitario,
        stock_minimo: 1
    };

    try {
        const btn = document.getElementById('qref_submit_btn');
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Guardando...';
        }

        const res = await API.post('/refacciones/crear.php', payload);
        if (res && res.success) {
            const newRefId = res.data?.id_refaccion || res.data?.id || res.id_refaccion;
            const newRefObj = {
                id_refaccion: newRefId,
                id: newRefId,
                nombre: nombre,
                numero_parte: numeroParte,
                stock_actual: stockActual,
                stock: stockActual,
                unidad_medida: unidadMedida,
                costo_unitario: costoUnitario
            };

            // 1. Inyectar en catálogo local en memoria
            if (typeof svcCompatRefacciones !== 'undefined') {
                svcCompatRefacciones.unshift(newRefObj);
            }

            // 2. Auto-seleccionar en la fila del mantenimiento
            if (seq) {
                const idInput = document.getElementById(`svc_ref_id_${seq}`);
                const searchInput = document.getElementById(`svc_ref_buscar_${seq}`);
                const costInput = document.getElementById(`svc_ref_cost_${seq}`);
                const qtyInput = document.getElementById(`svc_ref_qty_${seq}`);

                if (idInput) idInput.value = newRefId;
                if (searchInput) searchInput.value = nombre;
                if (costInput) costInput.value = costoUnitario;
                if (qtyInput) qtyInput.value = 1;

                const stockEl = document.getElementById(`svc_ref_stock_info_${seq}`);
                if (stockEl) {
                    stockEl.querySelector('.stock-val').textContent = stockActual;
                    stockEl.style.color = '#28a745';
                    stockEl.style.display = 'block';
                }
                updateRowSubtotal(seq);
            }

            closeQuickCreateRefaccionModal();
            UI.showToast(`Refacción "${nombre}" creada y seleccionada automáticamente.`, 'success');
        } else {
            UI.showToast(res?.message || 'Error al crear la refacción.', 'danger');
        }
    } catch (err) {
        console.error(err);
        UI.showToast(err?.message || 'Error de conexión al crear refacción.', 'danger');
    } finally {
        const btn = document.getElementById('qref_submit_btn');
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check2-circle me-1"></i>Guardar y Seleccionar';
        }
    }
}

// ──────────────────────────────────────────────────────────
// SISTEMA DE GUARDADO AUTOMÁTICO DE BORRADORES (AUTO DRAFT & RECOVERY)
// ──────────────────────────────────────────────────────────
const DRAFT_STORAGE_KEY = 'sigmurh_draft_mantenimiento';
let autoDraftTimer = null;

function saveDraft() {
    try {
        const formSec = document.getElementById('service_form_section');
        const concepto = document.getElementById('s_concepto')?.value || '';
        const manoVal = document.getElementById('s_costo_mano_obra')?.value || '0';
        
        // Refacciones
        const refacciones = [];
        document.querySelectorAll('.svc-ref-line').forEach(line => {
            const seq = line.dataset.rowSeq;
            const id = document.getElementById(`svc_ref_id_${seq}`)?.value || '';
            const buscar = document.getElementById(`svc_ref_buscar_${seq}`)?.value || '';
            const qty = document.getElementById(`svc_ref_qty_${seq}`)?.value || '1';
            const cost = document.getElementById(`svc_ref_cost_${seq}`)?.value || '0';
            const oldQty = line.dataset.oldQty || '0';
            if (id || buscar) {
                refacciones.push({ seq, id, buscar, qty, cost, oldQty });
            }
        });

        // Solo guardar si hay unidad seleccionada, concepto escrito o refacciones añadidas
        const hasContent = svcModalSelectedUnit || concepto.trim().length > 0 || refacciones.length > 0;
        if (!hasContent) {
            return;
        }

        const draftData = {
            timestamp: new Date().toISOString(),
            formattedTime: new Date().toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' }),
            unit: svcModalSelectedUnit,
            editingServiceId: window.editingServiceId || null,
            fecha_servicio: document.getElementById('s_fecha_servicio')?.value || '',
            id_usuario: document.getElementById('s_id_usuario')?.value || '',
            horas_trabajo: document.getElementById('s_horas_trabajo')?.value || '',
            kilometraje: document.getElementById('s_kilometraje')?.value || '',
            lectura_tiempo: document.getElementById('s_lectura_tiempo')?.value || '',
            lectura_mixto: document.getElementById('s_lectura_mixto')?.value || '',
            tipo_mantenimiento: document.getElementById('s_tipo_mantenimiento')?.value || 'preventivo',
            concepto: concepto,
            costo_mano_obra: manoVal,
            formVisible: formSec ? formSec.style.display === 'block' : false,
            refacciones: refacciones
        };

        localStorage.setItem(DRAFT_STORAGE_KEY, JSON.stringify(draftData));
    } catch (e) {
        console.warn('Unable to save draft to localStorage:', e);
    }
}
window.saveDraft = saveDraft;

function clearDraft() {
    try {
        localStorage.removeItem(DRAFT_STORAGE_KEY);
    } catch (e) {
        console.warn('Unable to clear draft:', e);
    }
}
window.clearDraft = clearDraft;

function checkAndPromptDraftRecovery() {
    try {
        const raw = localStorage.getItem(DRAFT_STORAGE_KEY);
        if (!raw) return;

        const draft = JSON.parse(raw);
        if (!draft) return;

        const hasUnit = draft.unit && (draft.unit.id_unidad || draft.unit.id);
        const hasConcepto = draft.concepto && draft.concepto.trim().length > 0;
        const hasRef = draft.refacciones && draft.refacciones.length > 0;

        if (!hasUnit && !hasConcepto && !hasRef) {
            clearDraft();
            return;
        }

        const unitName = hasUnit ? (draft.unit.nombre_unidad || 'Unidad #' + (draft.unit.id_unidad || draft.unit.id)) : 'Sin unidad';
        const timeStr = draft.formattedTime || 'fecha previa';

        const msgEl = document.getElementById('draftRecoveryMessage');
        if (msgEl) {
            msgEl.innerHTML = `Se encontró un borrador sin terminar para <strong>${escapeHtml(unitName)}</strong> guardado el <strong>${escapeHtml(timeStr)}</strong>.<br>¿Deseas continuar donde lo dejaste?`;
        }

        const modal = document.getElementById('modalDraftRecovery');
        if (modal) modal.classList.add('active');
    } catch (e) {
        console.warn('Error checking draft recovery:', e);
    }
}

async function restoreDraftFromModal() {
    try {
        const raw = localStorage.getItem(DRAFT_STORAGE_KEY);
        const modal = document.getElementById('modalDraftRecovery');
        if (modal) modal.classList.remove('active');

        if (!raw) return;
        const draft = JSON.parse(raw);

        // 1. Restaurar Unidad
        if (draft.unit) {
            await selectUnit(draft.unit);
        }

        // 2. Restaurar ID edición si aplica
        window.editingServiceId = draft.editingServiceId || null;
        if (window.editingServiceId) {
            const titleEl = document.getElementById('svc_form_title');
            if (titleEl) titleEl.textContent = 'Edición de Mantenimiento';
        }

        // 3. Restaurar campos del formulario
        if (draft.fecha_servicio && document.getElementById('s_fecha_servicio')) {
            document.getElementById('s_fecha_servicio').value = draft.fecha_servicio;
        }
        if (draft.id_usuario && document.getElementById('s_id_usuario')) {
            document.getElementById('s_id_usuario').value = draft.id_usuario;
        }
        if (draft.horas_trabajo && document.getElementById('s_horas_trabajo')) {
            document.getElementById('s_horas_trabajo').value = draft.horas_trabajo;
        }
        if (draft.kilometraje && document.getElementById('s_kilometraje')) {
            document.getElementById('s_kilometraje').value = draft.kilometraje;
        }
        if (draft.lectura_tiempo && document.getElementById('s_lectura_tiempo')) {
            document.getElementById('s_lectura_tiempo').value = draft.lectura_tiempo;
        }
        if (draft.lectura_mixto && document.getElementById('s_lectura_mixto')) {
            document.getElementById('s_lectura_mixto').value = draft.lectura_mixto;
        }
        if (draft.tipo_mantenimiento && document.getElementById('s_tipo_mantenimiento')) {
            document.getElementById('s_tipo_mantenimiento').value = draft.tipo_mantenimiento;
        }
        if (draft.concepto && document.getElementById('s_concepto')) {
            document.getElementById('s_concepto').value = draft.concepto;
        }
        if (draft.costo_mano_obra && document.getElementById('s_costo_mano_obra')) {
            document.getElementById('s_costo_mano_obra').value = draft.costo_mano_obra;
        }

        // 4. Restaurar refacciones agregadas
        if (Array.isArray(draft.refacciones) && draft.refacciones.length > 0) {
            const wrap = document.getElementById('svc_refacciones_lines');
            if (wrap) wrap.innerHTML = '';
            document.getElementById('no_ref_hint').style.display = 'none';

            for (const item of draft.refacciones) {
                addServicioRefaccionRow();
                const currentSeq = svcRefRowSeq;
                const line = document.querySelector(`.svc-ref-line[data-row-seq="${currentSeq}"]`);
                if (line) {
                    line.dataset.oldQty = item.oldQty || '0';
                    const idInput = document.getElementById(`svc_ref_id_${currentSeq}`);
                    const buscarInput = document.getElementById(`svc_ref_buscar_${currentSeq}`);
                    const qtyInput = document.getElementById(`svc_ref_qty_${currentSeq}`);
                    const costInput = document.getElementById(`svc_ref_cost_${currentSeq}`);

                    if (idInput) idInput.value = item.id || '';
                    if (buscarInput) buscarInput.value = item.buscar || '';
                    if (qtyInput) qtyInput.value = item.qty || '1';
                    if (costInput) costInput.value = item.cost || '0';

                    if (item.id && Array.isArray(svcCompatRefacciones)) {
                        const r = svcCompatRefacciones.find(x => String(x.id_refaccion || x.id) === String(item.id));
                        if (r) {
                            const stockEl = document.getElementById(`svc_ref_stock_info_${currentSeq}`);
                            if (stockEl) {
                                const stockVal = parseFloat(r.stock_actual || r.stock || 0);
                                const baseUnit = r.unidad_medida || 'pz';
                                populateUnitDropdown(currentSeq, baseUnit, baseUnit);
                                stockEl.querySelector('.stock-val').textContent = `${stockVal} ${baseUnit}`;
                                stockEl.style.color = stockVal > 0 ? '#28a745' : '#dc3545';
                                stockEl.style.display = 'block';
                            }
                        }
                    }
                    updateRowSubtotal(currentSeq);
                }
            }
        }

        // 5. Mostrar formulario de mantenimiento
        showServiceForm();
        updateSvcCostTotals();
        UI.showToast('Borrador de mantenimiento restaurado con éxito.', 'info');
    } catch (e) {
        console.error('Error restoring draft:', e);
        UI.showToast('No se pudo restaurar el borrador.', 'danger');
    }
}
window.restoreDraftFromModal = restoreDraftFromModal;

function discardDraftFromModal() {
    clearDraft();
    const modal = document.getElementById('modalDraftRecovery');
    if (modal) modal.classList.remove('active');
    UI.showToast('Borrador descartado.', 'info');
}
window.discardDraftFromModal = discardDraftFromModal;

function setupAutoDraftListeners() {
    const form = document.getElementById('addServicioForm');
    if (form) {
        form.addEventListener('input', UI.debounce(() => saveDraft(), 500));
        form.addEventListener('change', () => saveDraft());
    }

    // Intervalo recurrente cada 10 segundos
    if (autoDraftTimer) clearInterval(autoDraftTimer);
    autoDraftTimer = setInterval(() => {
        saveDraft();
    }, 10000);

    // Guardar al cerrar o actualizar pestaña
    window.addEventListener('beforeunload', () => {
        saveDraft();
    });
}

function getCompatibleUnits(baseUnit) {
    baseUnit = normalizeUnit(baseUnit);
    if (baseUnit === 'ml' || baseUnit === 'L') {
        return [
            { value: 'ml', label: 'ml' },
            { value: 'L', label: 'L' }
        ];
    }
    if (baseUnit === 'g' || baseUnit === 'kg') {
        return [
            { value: 'g', label: 'g' },
            { value: 'kg', label: 'kg' }
        ];
    }
    return [
        { value: 'pz', label: 'pz' }
    ];
}

function normalizeUnit(unit) {
    if (!unit) return 'pz';
    unit = unit.trim().toLowerCase();
    if (['pieza', 'pieza(s)', 'piezas', 'pza', 'pzas', 'pz'].includes(unit)) return 'pz';
    if (['mililitro', 'mililitro(s)', 'mililitros', 'ml', 'ml.'].includes(unit)) return 'ml';
    if (['litro', 'litro(s)', 'litros', 'l', 'lts', 'l.'].includes(unit)) return 'L';
    if (['gramo', 'gramo(s)', 'gramos', 'g', 'gr', 'g.'].includes(unit)) return 'g';
    if (['kilogramo', 'kilogramo(s)', 'kilogramos', 'kg', 'kgs', 'kg.'].includes(unit)) return 'kg';
    return unit;
}

function convertUnitQtyJs(qty, fromUnit, toUnit) {
    const u1 = normalizeUnit(fromUnit);
    const u2 = normalizeUnit(toUnit);
    if (u1 === u2) return qty;
    if (u1 === 'L' && u2 === 'ml') return qty * 1000;
    if (u1 === 'ml' && u2 === 'L') return qty * 0.001;
    if (u1 === 'kg' && u2 === 'g') return qty * 1000;
    if (u1 === 'g' && u2 === 'kg') return qty * 0.001;
    return qty;
}

// Devuelve la cantidad + unidad en la que se consumió originalmente la refacción.
// `servicio_refacciones.cantidad_usada` está en la unidad base de la refacción,
// mientras que `unidad_original`/`cantidad_original` conservan la unidad en la que
// se registró el consumo (p. ej. ml sobre base L). Esto evita mostrar una cantidad
// en unidad base junto a un desplegable de unidad original (error de factor 1000×).
function formatRefQty(r) {
    const base = normalizeUnit(r.unidad_medida || 'pz');
    const unit = r.unidad_original ? normalizeUnit(r.unidad_original) : base;
    let qty = r.cantidad_usada;
    if (unit !== base && r.cantidad_original != null) {
        qty = r.cantidad_original;
    }
    return qty + ' ' + unit;
}

function populateUnitDropdown(seq, baseUnit, selectedUnit) {
    const select = document.getElementById(`svc_ref_unit_${seq}`);
    if (!select) return;
    select.innerHTML = '';
    const options = getCompatibleUnits(baseUnit);
    options.forEach(opt => {
        const option = document.createElement('option');
        option.value = opt.value;
        option.textContent = opt.label;
        if (normalizeUnit(opt.value) === normalizeUnit(selectedUnit || baseUnit)) {
            option.selected = true;
        }
        select.appendChild(option);
    });
    select.onchange = () => {
        updateRowSubtotal(seq);
    };
}

function populateModalUnitDropdown(seq, baseUnit, selectedUnit) {
    const select = document.getElementById(`m_ref_unit_${seq}`);
    if (!select) return;
    select.innerHTML = '';
    const options = getCompatibleUnits(baseUnit);
    options.forEach(opt => {
        const option = document.createElement('option');
        option.value = opt.value;
        option.textContent = opt.label;
        if (normalizeUnit(opt.value) === normalizeUnit(selectedUnit || baseUnit)) {
            option.selected = true;
        }
        select.appendChild(option);
    });
    select.onchange = () => {
        updateModalTotals();
    };
}


