/**
 * Unidades Module Logic
 */

// Helper para actualizar tarjeta de vista previa de foto
function updatePhotoUI(prefix, fileOrUrl) {
    const imgEl = document.getElementById(`${prefix}_preview_img`);
    const placeholderEl = document.getElementById(`${prefix}_preview_placeholder`);
    const removeBtn = document.getElementById(`btn_${prefix}_remove`);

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
        if (removeBtn) { removeBtn.classList.add('d-none'); }
    }
}

document.addEventListener('DOMContentLoaded', () => {
    Auth.checkRoleAccess(['administrador_sistema', 'administrador', 'mecanico']);
    
    // Logout binding
    document.getElementById('btnLogout').addEventListener('click', (e) => {
        e.preventDefault();
        Auth.logout();
    });

    // Initial load
    loadUnidades();
    loadEmpleados();
    applyNotificationDeepLinkUnidades();

    // Search input listener with debounce
    const searchInput = document.getElementById('searchInput');
    if (searchInput) {
        searchInput.addEventListener('input', UI.debounce(() => {
            loadUnidades();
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
    

    const filterCategoria = document.getElementById('filterCategoria');
    if (filterCategoria) {
        filterCategoria.addEventListener('change', (e) => {
            
            loadUnidades();
        });
    }

function applyNotificationDeepLinkUnidades() {
    const urlParams = new URLSearchParams(window.location.search);
    const id = parseInt(urlParams.get('id') || '', 10);
    const action = urlParams.get('action');
    const origin = urlParams.get('origin');

    if (!id) return;

    setTimeout(async () => {
        try {
            if (action === 'edit' && typeof openAddModal === 'function') {
                const res = await API.get(`/unidades/detalle.php?id=${id}`);
                if (res && res.success && res.data) {
                    openAddModal(res.data.unidad || res.data);
                }
            } else if (action === 'historial') {
                const res = await API.get(`/unidades/detalle.php?id=${id}`);
                if (res && res.success && res.data) {
                    const unidad = res.data.unidad || res.data;
                    if (unidad && typeof openDetailModal === 'function') {
                        openDetailModal(unidad);
                        const btnServ = document.querySelector('button[data-bs-target="#tabServicios"]') || document.getElementById('tabServiciosBtn');
                        if (btnServ) btnServ.click();
                    }
                }
            }
        } catch (e) {
            console.error('Error cargando historial de unidad desde notificación:', e);
        }
    }, 600);
}

    const filterEstado = document.getElementById('filterEstado');
    if (filterEstado) {
        filterEstado.addEventListener('change', (e) => {
            
            loadUnidades();
        });
    }

    const btnClearFilters = document.getElementById('btnClearFilters');
    if (btnClearFilters) {
        btnClearFilters.addEventListener('click', () => {
            if (filterCategoria) filterCategoria.value = 'todas';
            if (filterEstado) filterEstado.value = 'todas';
            const searchInput = document.getElementById('searchInput');
            if (searchInput) searchInput.value = '';
            
            
            loadUnidades();
        });
    }

    // Form submission
    const addForm = document.getElementById('addForm');
    if (addForm) {
        addForm.addEventListener('submit', handleAddSubmit);
    }

    const editForm = document.getElementById('editForm');
    if (editForm) {
        editForm.addEventListener('submit', handleEditSubmit);
    }

    const tipoControl = document.getElementById('tipo_control');
    if (tipoControl) {
        tipoControl.addEventListener('change', () => toggleIntervalFields('add'));
        toggleIntervalFields('add');
    }
    const editTipoControl = document.getElementById('edit_tipo_control');
    if (editTipoControl) {
        editTipoControl.addEventListener('change', () => toggleIntervalFields('edit'));
    }

    // Photo selection bindings (Add Unit)
    const btnFotoCamera = document.getElementById('btn_foto_camera');
    const btnFotoGallery = document.getElementById('btn_foto_gallery');
    const btnFotoRemove = document.getElementById('btn_foto_remove');

    const handleAddPhotoChoice = async (action) => {
        try {
            const croppedFile = action === 'camera' 
                ? await ImageManager.takePhoto() 
                : await ImageManager.selectFromGallery();
            window.selectedAddFotoFile = croppedFile;
            updatePhotoUI('foto', croppedFile);
        } catch (err) {
            console.warn(err);
        }
    };

    if (btnFotoCamera) btnFotoCamera.addEventListener('click', () => handleAddPhotoChoice('camera'));
    if (btnFotoGallery) btnFotoGallery.addEventListener('click', () => handleAddPhotoChoice('gallery'));

    if (btnFotoRemove) {
        btnFotoRemove.addEventListener('click', () => {
            window.selectedAddFotoFile = null;
            updatePhotoUI('foto', null);
        });
    }

    // Photo selection bindings (Edit Unit)
    const btnEditFotoCamera = document.getElementById('btn_edit_foto_camera');
    const btnEditFotoGallery = document.getElementById('btn_edit_foto_gallery');
    const btnEditFotoRemove = document.getElementById('btn_edit_foto_remove');

    const handleEditPhotoChoice = async (action) => {
        try {
            const croppedFile = action === 'camera' 
                ? await ImageManager.takePhoto() 
                : await ImageManager.selectFromGallery();
            window.selectedEditFotoFile = croppedFile;
            updatePhotoUI('edit_foto', croppedFile);
        } catch (err) {
            console.warn(err);
        }
    };

    if (btnEditFotoCamera) btnEditFotoCamera.addEventListener('click', () => handleEditPhotoChoice('camera'));
    if (btnEditFotoGallery) btnEditFotoGallery.addEventListener('click', () => handleEditPhotoChoice('gallery'));

    if (btnEditFotoRemove) {
        btnEditFotoRemove.addEventListener('click', () => {
            window.selectedEditFotoFile = null;
            updatePhotoUI('edit_foto', null);
        });
    }

    applyNotificationDeepLink();
});

async function applyNotificationDeepLink() {
    const id = parseInt(new URLSearchParams(window.location.search).get('id') || '', 10);
    if (!id) return;
    try {
        const res = await API.get(`/consulta_publica/detalle_unidad.php?id_unidad=${id}`);
        if (res && res.success && res.data) {
            setTimeout(() => openDetailModal(res.data.unidad || res.data), 500);
        }
    } catch (e) {
        console.warn('Deep link unidad:', e);
    }
}

function toggleIntervalFields(mode) {
    const prefix = mode === 'edit' ? 'edit_' : '';
    const tipo = (document.getElementById(prefix + 'tipo_control')?.value || 'tiempo').toLowerCase();
    const showHoras = tipo === 'horas' || tipo === 'mixto';
    const showKm = tipo === 'kilometraje' || tipo === 'mixto';
    const showDias = tipo === 'tiempo' || tipo === 'mixto';

    const scope = mode === 'edit' ? document.getElementById('editForm') : document.getElementById('addForm');
    if (!scope) return;

    const horasSel = mode === 'edit' ? '.edit-intervalo-horas' : '.intervalo-horas';
    const kmSel = mode === 'edit' ? '.edit-intervalo-km' : '.intervalo-km';
    const diasSel = mode === 'edit' ? '.edit-intervalo-dias' : '.intervalo-dias';
    scope.querySelectorAll(horasSel).forEach((el) => { el.style.display = showHoras ? '' : 'none'; });
    scope.querySelectorAll(kmSel).forEach((el) => { el.style.display = showKm ? '' : 'none'; });
    scope.querySelectorAll(diasSel).forEach((el) => { el.style.display = showDias ? '' : 'none'; });
}

function parseIntervalInput(id) {
    const el = document.getElementById(id);
    if (!el || el.value === '') return null;
    const n = parseInt(el.value, 10);
    return Number.isFinite(n) && n > 0 ? n : null;
}

function validateIntervalosForm(mode) {
    // A petición del usuario, los intervalos son opcionales
    return true;
}

// Modals logic
function openAddModal() {
    window.selectedAddFotoFile = null;
    updatePhotoUI('foto', null);

    document.getElementById('addForm').reset();
    toggleIntervalFields('add');
    
    // Reset empleados vinculados
    window.empleados_vinculados_add = [];
    document.getElementById('add_empleados_vinculados_container').innerHTML = '';
    document.getElementById('add_fecha_vinculacion').value = new Date().toISOString().split('T')[0];
    
    document.getElementById('addModal').classList.add('active');
}

function closeAddModal() {
    window.selectedAddFotoFile = null;
    updatePhotoUI('foto', null);
    document.getElementById('addModal').classList.remove('active');
}

window.switchDetailTab = function(tabId) {
    // Buttons
    document.querySelectorAll('.tab-btn').forEach(btn => btn.classList.remove('active'));
    const activeBtn = document.querySelector(`button[onclick="switchDetailTab('${tabId}')"]`);
    if (activeBtn) activeBtn.classList.add('active');
    
    // Content
    ['info', 'edit', 'servicios', 'refacciones', 'herramientas'].forEach(t => {
        const el = document.getElementById(`tab-${t}`);
        if (el) el.classList.remove('active');
    });
    const target = document.getElementById(`tab-${tabId}`);
    if (target) target.classList.add('active');
};

async function openDetailModal(unidad) {
    const currentUserObj = typeof Auth !== 'undefined' ? Auth.getUser() : null;
    const adminDeleteContainer = document.getElementById('adminDeleteContainer');
    if (adminDeleteContainer) {
        if (currentUserObj && currentUserObj.rol === 'administrador_sistema') {
            adminDeleteContainer.classList.remove('d-none');
        } else {
            adminDeleteContainer.classList.add('d-none');
        }
    }

    document.getElementById('detailTitle').textContent = unidad.nombre_unidad || 'Detalle de Unidad';
    const infoContainer = document.getElementById('tab-info');
    const serviciosContainer = document.getElementById('tab-servicios');
    const refaccionesContainer = document.getElementById('tab-refacciones');
    
    // Populate Edit Form
    const setVal = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.value = val;
    };
    setVal('edit_id_unidad', unidad.id_unidad || unidad.id);
    setVal('edit_nombre_unidad', unidad.nombre_unidad || '');
    setVal('edit_numero_economico', unidad.numero_economico || '');
    setVal('edit_placas', unidad.placas || '');
    setVal('edit_marca', unidad.marca || '');
    setVal('edit_modelo', unidad.modelo || '');
    setVal('edit_tipo_unidad', unidad.tipo_unidad || 'otro');
    setVal('edit_tipo_control', unidad.tipo_control || 'tiempo');
    setVal('edit_intervalo_horas', unidad.intervalo_horas ?? '');
    setVal('edit_intervalo_km', unidad.intervalo_km ?? '');
    setVal('edit_intervalo_dias', unidad.intervalo_dias ?? '');
    toggleIntervalFields('edit');
    setVal('edit_motor', unidad.motor || '');
    setVal('edit_numero_motor', unidad.numero_motor || '');
    setVal('edit_descripcion', unidad.descripcion || '');
    setVal('edit_estado', unidad.estado || 'activa');

    // Reset edit photo preview and selection
    window.selectedEditFotoFile = null;
    if (unidad.foto) {
        const fotoUrl = typeof getImageUrl === 'function' ? getImageUrl(unidad.foto) : `../${unidad.foto}`;
        updatePhotoUI('edit_foto', fotoUrl);
    } else {
        updatePhotoUI('edit_foto', null);
    }

    // Reset empleados nuevos pendientes
    window.empleados_vinculados_edit = [];
    const nuevosContainer = document.getElementById('edit_empleados_nuevos_container');
    if (nuevosContainer) nuevosContainer.innerHTML = '';
    const editFecha = document.getElementById('edit_fecha_vinculacion');
    if (editFecha) editFecha.value = new Date().toISOString().split('T')[0];

    // Show loading
    infoContainer.innerHTML = '<div class="text-center text-secondary py-3">Cargando información...</div>';
    serviciosContainer.innerHTML = '<div class="text-center text-secondary py-3">Cargando servicios...</div>';
    refaccionesContainer.innerHTML = '<div class="text-center text-secondary py-3">Cargando refacciones...</div>';
    
    // Switch to info tab
    switchDetailTab('info');
    document.getElementById('detailModal').classList.add('active');

    // 1. Info General (GET /consulta_publica/detalle_unidad.php?id_unidad=ID)
    try {
        const infoRes = await API.get(`/consulta_publica/detalle_unidad.php?id_unidad=${unidad.id_unidad || unidad.id}`);
        if (infoRes && infoRes.data && infoRes.data.unidad) {
            const u = infoRes.data.unidad;
            const fotoUrl = typeof getImageUrl === 'function' ? getImageUrl(u.foto) : `../${u.foto}`;
            const fotoHtml = u.foto ? `<div style="width: 100%; height: 200px; background-image: url(${_esc(fotoUrl)}); background-size: cover; background-position: center; border-radius: 8px; margin-bottom: 1.5rem;"></div>` : '';
            
            const options = [
                { val: 'activa', label: 'Activa' },
                { val: 'inactiva', label: 'Inactiva' },
                { val: 'en_mantenimiento', label: 'En Mantenimiento' },
                { val: 'fuera_servicio', label: 'Fuera de Servicio' }
            ];

            const optionsHtml = options.map(opt => 
                `<option value="${opt.val}" ${u.estado === opt.val ? 'selected' : ''}>${opt.label}</option>`
            ).join('');

            let empsHtml = '';
            if (infoRes.data.empleados_asignados && infoRes.data.empleados_asignados.length > 0) {
                empsHtml = '<div class="mt-3"><label class="small text-muted text-uppercase fw-bold mb-2">Empleados Asignados</label><div class="list-group list-group-flush border rounded-3">';
                infoRes.data.empleados_asignados.forEach(emp => {
                    empsHtml += `<div class="list-group-item d-flex justify-content-between align-items-center">
                        <div><i class="bi bi-person-circle me-2 text-primary"></i><strong>${_esc(emp.nombre)}</strong><br><small class="text-muted">${_esc(emp.puesto || '')} ${emp.telefono ? '- ' + _esc(emp.telefono) : ''} <br><strong>Vinculado el:</strong> ${_esc(emp.fecha_vinculacion_unidad || '-')}</small></div>
                    </div>`;
                });
                empsHtml += '</div></div>';
            } else {
                empsHtml = '<div class="mt-3"><label class="small text-muted text-uppercase fw-bold mb-2">Empleados Asignados</label><div class="alert alert-light border small py-2 mb-0">No hay empleados asignados a esta unidad.</div></div>';
            }

            // Populate edit tab container
            const editEmpsContainer = document.getElementById('edit_empleados_asignados_container');
            if (editEmpsContainer) {
                if (infoRes.data.empleados_asignados && infoRes.data.empleados_asignados.length > 0) {
                    let editEmpsHtml = '<label class="form-label fw-semibold small text-muted text-uppercase">Empleados Asignados</label><div class="list-group">';
                    infoRes.data.empleados_asignados.forEach(emp => {
                        editEmpsHtml += `<div class="list-group-item d-flex justify-content-between align-items-center bg-light">
                            <div><strong>${_esc(emp.nombre)}</strong> <span class="small text-muted">(${_esc(emp.puesto || '')}) - Vinculado: ${_esc(emp.fecha_vinculacion_unidad || '-')}</span></div>
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="desvincularEmpleadoDesdeUnidad(${Number(emp.id_empleado)}, ${Number(unidad.id_unidad || unidad.id)})">Desvincular</button>
                        </div>`;
                    });
                    editEmpsHtml += '</div>';
                    editEmpsContainer.innerHTML = editEmpsHtml;
                } else {
                    editEmpsContainer.innerHTML = '<label class="form-label fw-semibold small text-muted text-uppercase">Empleados Asignados</label><div class="alert alert-light border small py-2 mb-0">No hay empleados asignados a esta unidad.</div>';
                }
            }

            infoContainer.innerHTML = `
                <div class="row g-4">
                    ${u.foto ? `
                        <div class="col-md-5">
                            <div class="rounded-4 overflow-hidden shadow-sm border" style="height: 250px;">
                                <img src="${_esc(typeof getImageUrl === 'function' ? getImageUrl(u.foto) : `../${u.foto}`)}" class="w-100 h-100 object-fit-cover">
                            </div>
                        </div>
                    ` : ''}
                    <div class="${u.foto ? 'col-md-7' : 'col-md-12'}">
                        <div class="d-flex justify-content-between align-items-center mb-4">
                            <span class="badge badge-${_esc(u.estado)} px-3 py-2 rounded-pill fs-6">${_esc(formatStatus(u.estado))}</span>
                            <div class="d-flex align-items-center gap-2">
                                <span class="small fw-bold text-muted text-uppercase">Estado:</span>
                                <select class="form-select form-select-sm shadow-sm" style="width: auto;" onchange="toggleStatus(${Number(u.id_unidad)}, this.value)">
                                    ${optionsHtml}
                                </select>
                            </div>
                        </div>
                        
                        <div class="row g-3">
                            <div class="col-6">
                                <div class="bg-light p-3 rounded-3 border">
                                    <div class="small text-muted text-uppercase fw-bold mb-1" style="font-size: 0.65rem;">No. Económico</div>
                                    <div class="fw-bold text-dark fs-5">${_esc(u.numero_economico || '-')}</div>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="bg-light p-3 rounded-3 border">
                                    <div class="small text-muted text-uppercase fw-bold mb-1" style="font-size: 0.65rem;">Placas</div>
                                    <div class="fw-bold text-dark fs-5">${_esc(u.placas || '-')}</div>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="bg-light p-2 px-3 rounded-3 border">
                                    <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.6rem;">Marca/Modelo</div>
                                    <div class="text-dark fw-semibold">${_esc(u.marca || '-')} ${_esc(u.modelo || '')}</div>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="bg-light p-2 px-3 rounded-3 border">
                                    <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.6rem;">Control / Intervalo</div>
                                    <div class="text-dark fw-semibold" style="text-transform: capitalize;">${_esc(u.tipo_control || '-')} (${_esc(formatIntervalo(u))})</div>
                                </div>
                                <button type="button" class="btn btn-sm btn-outline-primary fw-semibold rounded-pill px-3 shadow-sm mt-2 w-100" onclick='openDuplicarModal(${JSON.stringify(u).replace(/'/g, "&#39;").replace(/"/g, "&quot;")})'>
                                    <i class="bi bi-files me-1"></i>Duplicar
                                </button>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-12">
                        <div class="p-3 bg-white border rounded-3 mt-2 shadow-sm">
                            <div class="row g-3">
                                <div class="col-md-6 border-end">
                                    <label class="small text-muted text-uppercase fw-bold mb-1 d-block" style="font-size: 0.65rem;">Información del Motor</label>
                                    <div class="text-dark fw-medium">${_esc(u.motor || '-')} ${u.numero_motor ? '(Serie: ' + _esc(u.numero_motor) + ')' : ''}</div>
                                </div>
                                <div class="col-md-6">
                                    <label class="small text-muted text-uppercase fw-bold mb-1 d-block" style="font-size: 0.65rem;">Descripción</label>
                                    <div class="text-dark small">${_esc(u.descripcion || 'Sin descripción.')}</div>
                                </div>
                            </div>
                        </div>
                        ${empsHtml}
                        <div class="mt-3 text-end">
                            <small class="text-muted">Unidad registrada el: <strong>${_esc(u.fecha_registro || '-')}</strong></small>
                        </div>
                    </div>
                </div>
            `;
        } else {
            infoContainer.innerHTML = '<div class="text-center text-secondary py-3">No se pudo cargar esta información.</div>';
        }
    } catch (e) {
        infoContainer.innerHTML = '<div class="text-center text-secondary py-3">No se pudo cargar esta información.</div>';
    }

    // 2. Últimos Servicios (GET /servicios_mecanicos/listar_por_unidad.php?id_unidad=ID)
    try {
        const servRes = await API.get(`/servicios_mecanicos/listar_por_unidad.php?id_unidad=${unidad.id_unidad || unidad.id}`);
        if (servRes && servRes.data) {
            const servicios = servRes.data;
            if (servicios.length === 0) {
                serviciosContainer.innerHTML = '<div class="text-center text-secondary py-3">Esta unidad aún no tiene servicios registrados.</div>';
            } else {
                let html = '<div class="row g-3">';
                servicios.forEach(s => {
                    const empsList = Array.isArray(s.empleados_asignados) ? s.empleados_asignados : [];
                    const refsList = Array.isArray(s.refacciones_usadas) ? s.refacciones_usadas : [];
                    html += `
                        <div class="col-12">
                            <div class="card border-0 shadow-sm bg-white p-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <h6 class="fw-bold text-dark mb-0"><i class="bi bi-wrench-adjustable me-2 text-muted"></i>${_esc(s.concepto || 'Servicio General')}</h6>
                                    <span class="badge bg-light text-muted border px-2 py-1 small">${_esc(s.fecha_servicio || '-')}</span>
                                </div>
                                <div class="row g-2">
                                    <div class="col-sm-6">
                                        <div class="small text-muted"><span class="fw-bold">Tipo:</span> <span class="text-capitalize">${_esc((s.tipo_mantenimiento || '-').replace('_', ' '))}</span></div>
                                    </div>
                                    <div class="col-sm-6 text-sm-end">
                                        <div class="small text-muted"><span class="fw-bold">Uso:</span> ${_esc(s.horas_trabajo ? s.horas_trabajo + ' hrs' : (s.kilometraje ? s.kilometraje + ' km' : '-'))}</div>
                                    </div>
                                </div>
                                ${empsList.length > 0 ? `
                                    <div class="mt-2 pt-2 border-top small">
                                        <span class="fw-bold text-muted me-1"><i class="bi bi-people me-1 text-primary"></i>Personal:</span>
                                        ${empsList.map(e => `<span class="badge bg-light text-dark border me-1">${_esc(e.nombre)}</span>`).join('')}
                                    </div>
                                ` : ''}
                                ${refsList.length > 0 ? `
                                    <div class="mt-1 small">
                                        <span class="fw-bold text-muted me-1"><i class="bi bi-tools me-1 text-primary"></i>Refacciones:</span>
                                        ${refsList.map(r => `<span class="badge bg-light text-dark border me-1">${_esc(r.nombre)} (${_esc(r.cantidad_usada)})</span>`).join('')}
                                    </div>
                                ` : ''}
                                ${s.observaciones ? `<div class="mt-2 pt-2 border-top small text-secondary fst-italic">"${_esc(s.observaciones)}"</div>` : ''}
                            </div>
                        </div>
                    `;
                });
                html += '</div>';
                serviciosContainer.innerHTML = html;
            }
        } else {
            serviciosContainer.innerHTML = '<div class="text-center text-secondary py-3">No se pudo cargar esta información.</div>';
        }
    } catch (e) {
        serviciosContainer.innerHTML = '<div class="text-center text-secondary py-3">No se pudo cargar esta información.</div>';
    }

    // 3. Refacciones Compatibles y Herramientas Asignadas
    window.unidadActualId = unidad.id_unidad || unidad.id;
    cargarRefaccionesCompatiblesUnidad(window.unidadActualId);
    cargarHerramientasUnidad(window.unidadActualId);
}

function closeDetailModal() {
    window.selectedEditFotoFile = null;
    updatePhotoUI('edit_foto', null);
    document.getElementById('detailModal').classList.remove('active');
}

// API Calls
async function loadUnidades() {
    try {
        UI.showLoading();
        const q = document.getElementById('searchInput') ? document.getElementById('searchInput').value.trim() : '';
        const filterEstadoEl = document.getElementById('filterEstado');
        const filterCategoriaEl = document.getElementById('filterCategoria');
        const estado = filterEstadoEl ? filterEstadoEl.value : 'todas';
        const tipo = filterCategoriaEl ? filterCategoriaEl.value : 'todas';
        
        console.log(`[Filtros] Aplicando: Estado=${estado}, Categoria=${tipo}, Q=${q}`);
        
        const ts = new Date().getTime();
        const response = await API.get(`/unidades/listar.php?estado=${encodeURIComponent(estado)}&tipo_unidad=${encodeURIComponent(tipo)}&q=${encodeURIComponent(q)}&_t=${ts}`, { requestId: 'unidades_list' });
        
        if (response && response.data) {
            const rawData = response.data;
            const items = Array.isArray(rawData) ? rawData : (rawData.items || rawData.unidades || []);
            console.log(`[Filtros] Unidades cargadas: ${items.length}`);
            renderUnidades(items);
        } else {
            console.warn('[Filtros] No se recibieron datos validos.');
            renderUnidades([]);
        }
    } catch (error) {
        console.error('[Filtros] Error cargando unidades:', error);
        renderUnidades([]);
    } finally {
        UI.hideLoading();
    }
}

async function searchUnidades(query) {
    // Deprecated. Handled by loadUnidades
}

async function handleAddSubmit(e) {
    e.preventDefault();
    if (!validateIntervalosForm('add')) return;

    const formData = new FormData();
    formData.append('nombre_unidad', document.getElementById('nombre_unidad').value);
    formData.append('numero_economico', document.getElementById('numero_economico').value);
    formData.append('placas', document.getElementById('placas').value);
    formData.append('modelo', document.getElementById('modelo').value);
    formData.append('marca', document.getElementById('marca').value);
    formData.append('tipo_unidad', document.getElementById('tipo_unidad').value);
    formData.append('tipo_control', document.getElementById('tipo_control').value);
    const ih = parseIntervalInput('intervalo_horas');
    const ik = parseIntervalInput('intervalo_km');
    const id = parseIntervalInput('intervalo_dias');
    if (ih !== null) formData.append('intervalo_horas', ih);
    if (ik !== null) formData.append('intervalo_km', ik);
    if (id !== null) formData.append('intervalo_dias', id);
    formData.append('motor', document.getElementById('motor').value);
    formData.append('numero_motor', document.getElementById('numero_motor').value);
    formData.append('descripcion', document.getElementById('descripcion').value);
    formData.append('estado', document.getElementById('estado').value);
    
    if (window.selectedAddFotoFile) {
        formData.append('foto', window.selectedAddFotoFile);
    }
    
    if (window.empleados_vinculados_add && window.empleados_vinculados_add.length > 0) {
        window.empleados_vinculados_add.forEach((emp, index) => {
            formData.append(`empleados_vinculados[${index}][id_empleado]`, emp.id_empleado);
            formData.append(`empleados_vinculados[${index}][fecha_vinculacion]`, emp.fecha_vinculacion);
        });
    }

    try {
        UI.showLoading();
        const response = await API.fetch('/unidades/crear.php', { method: 'POST', body: formData }, true);
        if (response && response.success) {
            UI.showToast(response.message || 'Unidad registrada correctamente', 'success');
            closeAddModal();
            document.getElementById('addForm').reset();
            loadUnidades();
        }
    } catch (error) {
        UI.showToast(error?.message || 'Error al registrar la unidad. Intente de nuevo.', 'error');
    } finally {
        UI.hideLoading();
    }
}

async function handleEditSubmit(e) {
    e.preventDefault();
    if (!validateIntervalosForm('edit')) return;

    const formData = new FormData();
    formData.append('id_unidad', document.getElementById('edit_id_unidad').value);
    formData.append('nombre_unidad', document.getElementById('edit_nombre_unidad').value);
    formData.append('numero_economico', document.getElementById('edit_numero_economico').value);
    formData.append('placas', document.getElementById('edit_placas').value);
    formData.append('marca', document.getElementById('edit_marca').value);
    formData.append('modelo', document.getElementById('edit_modelo').value);
    formData.append('tipo_unidad', document.getElementById('edit_tipo_unidad').value);
    formData.append('tipo_control', document.getElementById('edit_tipo_control').value);
    const ih = parseIntervalInput('edit_intervalo_horas');
    const ik = parseIntervalInput('edit_intervalo_km');
    const id = parseIntervalInput('edit_intervalo_dias');
    if (ih !== null) formData.append('intervalo_horas', ih);
    if (ik !== null) formData.append('intervalo_km', ik);
    if (id !== null) formData.append('intervalo_dias', id);
    formData.append('motor', document.getElementById('edit_motor').value);
    formData.append('numero_motor', document.getElementById('edit_numero_motor').value);
    formData.append('descripcion', document.getElementById('edit_descripcion').value);
    formData.append('estado', document.getElementById('edit_estado').value);

    if (window.selectedEditFotoFile) {
        formData.append('foto', window.selectedEditFotoFile);
    } else if (window.userRequestedRemoveEditFotoUnidad === true) {
        formData.append('eliminar_foto', '1');
    }

    try {
        UI.showLoading();
        const response = await API.fetch('/unidades/actualizar.php', { method: 'POST', body: formData }, true);
        if (response && response.success) {
            UI.showToast(response.message || 'Unidad actualizada correctamente', 'success');
            closeDetailModal();
            loadUnidades();
        }
    } catch (error) {
        UI.showToast(error?.message || 'Error al actualizar la unidad. Intente de nuevo.', 'error');
    } finally {
        UI.hideLoading();
    }
}

async function toggleStatus(id, newStatus) {
    if (newStatus === 'inactiva' || newStatus === 'fuera_servicio') {
        if (!confirm(`¿Está seguro de cambiar el estado de la unidad a ${formatStatus(newStatus).toUpperCase()}?`)) {
            loadUnidades();
            return;
        }
    }
    try {
        UI.showLoading();
        const response = await API.post('/unidades/actualizar.php', { id_unidad: id, estado: newStatus });
        if (response && response.success) {
            UI.showToast(`Unidad marcada como ${formatStatus(newStatus)}`, 'success');
            closeDetailModal();
            loadUnidades(); // Reload list
        }
    } catch (error) {
        /* */
    } finally {
        UI.hideLoading();
    }
}

// UI Rendering
function renderUnidades(unidades) {
    const container = document.getElementById('unidadesList');
    const counter = document.getElementById('contadorUnidades');
    container.innerHTML = '';
    
    if (counter) counter.textContent = unidades ? unidades.length : 0;

    if (!unidades || unidades.length === 0) {
        container.innerHTML = '<div class="col-12"><div class="card border-0 shadow-sm"><div class="card-body text-center text-secondary py-5">No se encontraron unidades.</div></div></div>';
        return;
    }

    let html = '';
    unidades.forEach(u => {
        html += `
        <div class="col-md-6 col-lg-4">
            <div class="card h-100 module-card border shadow-sm position-relative" style="cursor: pointer;" onclick='openDetailModal(${JSON.stringify(u).replace(/'/g, "&#39;").replace(/"/g, "&quot;")})'>
                <!-- Botón de Acciones Único (Esquina Superior Derecha) -->
                <div class="position-absolute top-0 end-0 m-2" style="z-index: 10;">
                    <div class="dropdown">
                        <button type="button" class="btn btn-sm btn-light rounded-circle shadow-sm border p-0 d-flex align-items-center justify-content-center" style="width: 32px; height: 32px;" data-bs-toggle="dropdown" aria-expanded="false" onclick="event.stopPropagation();" title="Acciones">
                            <i class="bi bi-three-dots-vertical fs-6 text-dark"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                            <li>
                                <a class="dropdown-item py-2" href="#" onclick='event.stopPropagation(); openDetailModal(${JSON.stringify(u).replace(/'/g, "&#39;").replace(/"/g, "&quot;")}); return false;'>
                                    <i class="bi bi-eye me-2 text-primary"></i>Ver detalle
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item py-2" href="#" onclick='event.stopPropagation(); openDuplicarModal(${JSON.stringify(u).replace(/'/g, "&#39;").replace(/"/g, "&quot;")}); return false;'>
                                    <i class="bi bi-files me-2 text-secondary"></i>Duplicar
                                </a>
                            </li>
                        </ul>
                    </div>
                </div>

                <div class="card-body p-3">
                    ${u.foto ? `
                        <div class="rounded-3 mb-3 border overflow-hidden" style="height: 160px;">
                            <img src="${_esc(typeof getImageUrl === 'function' ? getImageUrl(u.foto) : `../${u.foto}`)}" class="w-100 h-100 object-fit-cover" alt="${_esc(u.nombre_unidad)}">
                        </div>
                    ` : `
                        <div class="rounded-3 mb-3 bg-light d-flex align-items-center justify-content-center text-muted border" style="height: 160px;">
                            <i class="bi bi-truck fs-1 opacity-25"></i>
                        </div>
                    `}
                    
                    <div class="d-flex justify-content-between align-items-start mb-3 pe-4">
                        <h5 class="card-title fw-bold text-dark mb-0">${_esc(u.nombre_unidad)}</h5>
                        <span class="badge badge-${_esc(u.estado)} shadow-sm px-2 py-1" style="font-size: 0.65rem; text-transform: uppercase;">${_esc(formatStatus(u.estado))}</span>
                    </div>
                    
                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.65rem;">No. Eco</div>
                            <div class="text-dark fw-semibold">${_esc(u.numero_economico || '-')}</div>
                        </div>
                        <div class="col-6">
                            <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.65rem;">Placas</div>
                            <div class="text-dark fw-semibold">${_esc(u.placas || '-')}</div>
                        </div>
                        <div class="col-6">
                            <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.65rem;">Marca</div>
                            <div class="text-dark fw-semibold">${_esc(u.marca || '-')}</div>
                        </div>
                        <div class="col-6">
                            <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.65rem;">Control</div>
                            <div class="text-dark fw-semibold" style="text-transform: capitalize;">${_esc(u.tipo_control || '-')}</div>
                        </div>
                    </div>
                    
                    <div class="pt-3 border-top d-flex justify-content-between align-items-center">
                        <span class="text-capitalize small fw-medium text-muted"><i class="bi bi-tag me-1"></i>${_esc(u.tipo_unidad || '-')}</span>
                    </div>
                </div>
            </div>
        </div>`;
    });
    container.innerHTML = html;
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

// --- Lógica de Pestañas ---
function switchTab(tabId) {
    document.querySelectorAll('.nav-pills .nav-link').forEach(btn => btn.classList.remove('active'));
    const activeBtn = document.querySelector(`.nav-pills button[onclick="switchTab('${tabId}')"]`);
    if (activeBtn) activeBtn.classList.add('active');
    
    const tabUnidades = document.getElementById('tab-unidades');
    if (tabUnidades) tabUnidades.classList.remove('active');
    const tabEmpleados = document.getElementById('tab-empleados');
    if (tabEmpleados) tabEmpleados.classList.remove('active');
    
    const target = document.getElementById(`tab-${tabId}`);
    if (target) target.classList.add('active');

    if (tabId === 'unidades') loadUnidades();
    if (tabId === 'empleados') loadEmpleados();
}

// --- Modales Empleados ---
function openAddEmpleadoModal() {
    document.getElementById('addEmpleadoForm').reset();
    document.getElementById('addEmpleadoModal').classList.add('active');
}
function closeAddEmpleadoModal() {
    document.getElementById('addEmpleadoModal').classList.remove('active');
}

// --- API Calls & Renders for Empleados ---
window.empleadosListRaw = [];

async function loadEmpleados() {
    try {
        const response = await API.get('/empleados/listar.php');
        if (response && response.success) {
            window.empleadosListRaw = response.data || [];
        }
    } catch (error) {
        console.error("Error cargando empleados:", error);
    }
}

async function renderEmpleadoHistory(id_e) {
    const container = document.getElementById('empleadoHistoryContent');
    container.innerHTML = '<div class="text-center py-4 text-secondary">Cargando historial...</div>';
    
    try {
        const response = await API.get('/prestamos/historial_empleado.php?id=' + id_e);
        if (response && response.success) {
            const history = response.data || [];
            container.innerHTML = '';
            
            if (history.length === 0) {
                container.innerHTML = '<div class="text-center py-4 text-secondary">Este empleado no tiene historial de préstamos.</div>';
                return;
            }
            
            history.forEach(p => {
                const card = document.createElement('div');
                card.className = 'card mb-3 shadow-sm border-0';
                
                const esc = (typeof UI !== 'undefined' && UI.escapeHtml) ? UI.escapeHtml : (s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m])));
                card.innerHTML = `
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h5 style="margin: 0; font-size: 1rem; color: var(--tc-primary); font-weight: bold;">${esc(p.herramienta)}</h5>
                            <span class="badge badge-${esc(p.estado)}">${esc(formatStatus(p.estado))}</span>
                        </div>
                        <div class="text-secondary small">
                            <strong>Marca/Medida:</strong> ${esc(p.marca || '-')} / ${esc(p.medida || '-')} <br>
                            <strong>Préstamo:</strong> ${esc(p.fecha_prestamo)} <br>
                            ${p.fecha_devolucion ? '<strong>Devolución:</strong> ' + esc(p.fecha_devolucion) + '<br>' : ''}
                            ${p.observaciones_prestamo ? '<strong>Obs. Préstamo:</strong> ' + esc(p.observaciones_prestamo) + '<br>' : ''}
                            ${p.observaciones_devolucion ? '<strong>Obs. Devolución:</strong> ' + esc(p.observaciones_devolucion) : ''}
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

window.openLinkUnidadModal = function(id_e) {
    document.getElementById('linkUnidadForm').reset();
    document.getElementById('link_id_empleado').value = id_e;
    document.getElementById('link_unidad_suggestions').style.display = 'none';
    if (window.clearAllUnidadesVinculo) window.clearAllUnidadesVinculo();
    document.getElementById('btnGuardarVinculo').disabled = true;
    document.getElementById('link_fecha_vinculacion').value = new Date().toISOString().split('T')[0];
    document.getElementById('linkUnidadModal').classList.add('active');
};

window.closeLinkUnidadModal = function() {
    document.getElementById('linkUnidadModal').classList.remove('active');
};

document.getElementById('link_search_unidad')?.addEventListener('input', UI.debounce(async (e) => {
    const q = e.target.value.trim();
    const suggestionsBox = document.getElementById('link_unidad_suggestions');
    if (!q) { suggestionsBox.style.display = 'none'; return; }
    try {
        const response = await API.get('/unidades/listar.php?estado=activa&q=' + encodeURIComponent(q));
        if (response && response.data && response.data.length > 0) {
            suggestionsBox.innerHTML = '';
            response.data.forEach(u => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'list-group-item list-group-item-action d-flex align-items-center gap-3 p-2';
                
                const imgHtml = u.foto ? 
                    `<img src="${_esc(typeof getImageUrl === 'function' ? getImageUrl(u.foto) : `../${u.foto}`)}" class="rounded object-fit-cover shadow-sm" style="width: 60px; height: 60px; flex-shrink: 0;">` : 
                    `<div class="rounded bg-light text-muted d-flex align-items-center justify-content-center border shadow-sm" style="width: 60px; height: 60px; flex-shrink: 0;"><i class="bi bi-truck fs-4"></i></div>`;
                
                btn.innerHTML = `
                    ${imgHtml}
                    <div class="flex-grow-1 text-start overflow-hidden">
                        <div class="fw-bold text-truncate" style="color: var(--tc-primary);">${_esc(u.nombre_unidad)}</div>
                        <div class="small text-muted text-truncate mb-1" style="font-size:0.75rem;">
                            <span class="fw-semibold text-dark">Eco:</span> ${_esc(u.numero_economico || 'N/A')} &bull; 
                            <span class="fw-semibold text-dark">Placas:</span> ${_esc(u.placas || 'N/A')}
                        </div>
                        <div class="d-flex align-items-center gap-1">
                            <span class="badge bg-success" style="font-size:0.6rem;">${_esc((u.estado || '').toUpperCase())}</span>
                            ${u.marca ? `<span class="badge bg-light text-dark border" style="font-size:0.6rem;">${_esc(u.marca)} ${_esc(u.modelo || '')}</span>` : ''}
                        </div>
                    </div>
                `;
                btn.onclick = () => window.seleccionarUnidadVinculo(u);
                suggestionsBox.appendChild(btn);
            });
            suggestionsBox.style.display = 'block';
        } else {
            suggestionsBox.innerHTML = '<div class="list-group-item text-muted small">No se encontraron unidades</div>';
            suggestionsBox.style.display = 'block';
        }
    } catch (err) { console.error(err); }
}, 300));

window.seleccionarUnidadVinculo = function(u) {
    if (!window.unidades_a_vincular) window.unidades_a_vincular = [];
    
    // Prevent duplicates
    if (window.unidades_a_vincular.find(x => (x.id_unidad || x.id) == (u.id_unidad || u.id))) {
        UI.showToast('Esta unidad ya está en la lista para vincular.', 'warning');
        document.getElementById('link_search_unidad').value = '';
        document.getElementById('link_unidad_suggestions').style.display = 'none';
        return;
    }

    window.unidades_a_vincular.push(u);
    document.getElementById('link_search_unidad').value = '';
    document.getElementById('link_unidad_suggestions').style.display = 'none';
    
    renderUnidadesAVincular();
};

window.renderUnidadesAVincular = function() {
    const container = document.getElementById('link_selected_unidades_container');
    const emptyState = document.getElementById('link_selected_unidad_empty');
    const btnSubmit = document.getElementById('btnGuardarVinculo');
    
    if (!container) return;
    container.innerHTML = '';
    
    if (!window.unidades_a_vincular || window.unidades_a_vincular.length === 0) {
        if (emptyState) emptyState.classList.remove('d-none');
        if (btnSubmit) btnSubmit.disabled = true;
        return;
    }
    
    if (emptyState) emptyState.classList.add('d-none');
    if (btnSubmit) btnSubmit.disabled = false;
    
window.unidades_a_vincular.forEach((u, index) => {
        const imgHtml = u.foto ? 
            `<img src="${_esc(typeof getImageUrl === 'function' ? getImageUrl(u.foto) : `../${u.foto}`)}" class="rounded object-fit-cover shadow-sm" style="width: 60px; height: 60px; flex-shrink: 0;">` : 
            `<div class="rounded bg-light text-muted d-flex align-items-center justify-content-center border shadow-sm" style="width: 60px; height: 60px; flex-shrink: 0;"><i class="bi bi-truck fs-4"></i></div>`;
        
        container.innerHTML += `
        <div class="border rounded-3 p-2 d-flex align-items-center gap-3 shadow-sm bg-white border-primary" style="border-width: 2px !important;">
            ${imgHtml}
            <div class="flex-grow-1 text-start overflow-hidden">
                <div class="fw-bold text-truncate" style="color: var(--tc-primary);">${_esc(u.nombre_unidad)}</div>
                <div class="small text-muted text-truncate mb-1" style="font-size:0.75rem;">
                    <span class="fw-semibold text-dark">Eco:</span> ${_esc(u.numero_economico || 'N/A')} &bull; 
                    <span class="fw-semibold text-dark">Placas:</span> ${_esc(u.placas || 'N/A')}
                </div>
                <div class="d-flex align-items-center gap-1">
                    <span class="badge bg-success" style="font-size:0.6rem;">${_esc((u.estado || '').toUpperCase())}</span>
                    ${u.marca ? `<span class="badge bg-light text-dark border" style="font-size:0.6rem;">${_esc(u.marca)} ${_esc(u.modelo || '')}</span>` : ''}
                </div>
            </div>
            <button type="button" class="btn btn-sm text-danger ms-2" onclick="window.removeUnidadAVincular(${Number(index)})"><i class="bi bi-x-circle-fill fs-5"></i></button>
        </div>
        `;
    });
};

window.removeUnidadAVincular = function(index) {
    if (window.unidades_a_vincular) {
        window.unidades_a_vincular.splice(index, 1);
        renderUnidadesAVincular();
    }
};

window.clearAllUnidadesVinculo = function() {
    window.unidades_a_vincular = [];
    renderUnidadesAVincular();
};

window.submitLinkUnidad = async function() {
    const id_empleado = document.getElementById('link_id_empleado').value;
    const fecha_vinculacion = document.getElementById('link_fecha_vinculacion').value;
    
    if (!id_empleado) return;
    if (!window.unidades_a_vincular || window.unidades_a_vincular.length === 0) return;
    if (!fecha_vinculacion) { UI.showToast('Indica la fecha de vinculación.', 'warning'); return; }
    
    try {
        UI.showLoading();
        let successCount = 0;
        
        for (const u of window.unidades_a_vincular) {
            const id_unidad = u.id_unidad || u.id;
            const response = await API.post('/empleados/vincular_unidad.php', { id_empleado, id_unidad, fecha_vinculacion });
            if (response && response.success) {
                successCount++;
            }
        }
        
        UI.showToast(`${successCount} unidad(es) vinculada(s) correctamente.`, 'success');
        window.closeLinkUnidadModal();
        loadEmpleados();
        
    } catch (e) {
        UI.showToast(e.message || 'Error al vincular unidades.', 'error');
    } finally {
        UI.hideLoading();
    }
};

window.desvincularUnidadDesdeEmpleado = async function(id_empleado, id_unidad) {
    if (!id_empleado || !id_unidad) return;
    try {
        UI.showLoading();
        const response = await API.post('/empleados/desvincular_unidad.php', { id_empleado, id_unidad });
        if (response && response.success) {
            UI.showToast('Unidad desvinculada correctamente.', 'success');
            closeEditEmpleadoModal();
            loadEmpleados();
        }
    } catch (e) {
        UI.showToast(e.message || 'Error al desvincular unidad.', 'error');
    } finally {
        UI.hideLoading();
    }
};

window.desvincularEmpleadoDesdeUnidad = async function(id_empleado, id_unidad) {
    if (!id_empleado || !id_unidad) return;
    const title = `¿Deseas desvincular este empleado de la unidad?`;
    const note = `La unidad no será eliminada. Solo se quitará la asignación actual.`;
    if (!confirm(`${title}\n\n${note}`)) {
        return;
    }
    try {
        UI.showLoading();
        const response = await API.post('/empleados/desvincular_unidad.php', { id_empleado, id_unidad });
        if (response && response.success) {
            UI.showToast('Empleado desvinculado correctamente.', 'success');
            // Re-fetch unit detail and update modal
            const detailRes = await API.get(`/consulta_publica/detalle_unidad.php?id_unidad=${id_unidad}`);
            if (detailRes && detailRes.data && detailRes.data.unidad) {
                openDetailModal(detailRes.data.unidad);
            }
            loadUnidades();
        }
    } catch (e) {
        UI.showToast(e.message || 'Error al desvincular empleado.', 'error');
    } finally {
        UI.hideLoading();
    }
};

function seleccionarEmpleadoVinculo(emp, fechaId, containerId, listVar) {
    const fecha = document.getElementById(fechaId).value || new Date().toISOString().split('T')[0];

    if (!window[listVar]) window[listVar] = [];
    if (window[listVar].find(e => e.id_empleado == emp.id_empleado)) {
        UI.showToast('Este empleado ya fue agregado.', 'warning');
        return;
    }
    window[listVar].push({ id_empleado: emp.id_empleado, nombre: emp.nombre, puesto: emp.puesto || '', fecha_vinculacion: fecha });
    renderEmpleadosVinculados(containerId, listVar);
}

function renderEmpleadosVinculados(containerId, listVar) {
    const container = document.getElementById(containerId);
    if (!container) return;
    const lista = window[listVar] || [];
    if (lista.length === 0) { container.innerHTML = ''; return; }
    container.innerHTML = lista.map((emp, i) => `
        <div class="list-group-item d-flex justify-content-between align-items-center bg-light rounded mb-1">
            <div>
                <strong>${_esc(emp.nombre)}</strong>
                <span class="small text-muted ms-2">${_esc(emp.puesto)}</span>
                <span class="badge bg-primary ms-2">${_esc(emp.fecha_vinculacion)}</span>
            </div>
            <button type="button" class="btn btn-sm btn-outline-danger" onclick="quitarEmpleadoVinculado(${Number(i)}, ${JSON.stringify(String(containerId)).replace(/"/g, '&quot;')}, ${JSON.stringify(String(listVar)).replace(/"/g, '&quot;')})">
                <i class="bi bi-x"></i>
            </button>
        </div>`).join('');
}

window.quitarEmpleadoVinculado = function(index, containerId, listVar) {
    if (window[listVar]) {
        window[listVar].splice(index, 1);
        renderEmpleadosVinculados(containerId, listVar);
    }
};

window.openAddEmpleadoSelector = function() {
    if(typeof UI.SelectorEmpleados !== 'undefined') {
        UI.SelectorEmpleados.open((emp) => {
            seleccionarEmpleadoVinculo(emp, 'add_fecha_vinculacion', 'add_empleados_vinculados_container', 'empleados_vinculados_add');
        });
    } else {
        UI.showToast('Error: Selector de empleados no cargado.', 'error');
    }
};

window.openEditEmpleadoSelector = function() {
    if(typeof UI.SelectorEmpleados !== 'undefined') {
        UI.SelectorEmpleados.open((emp) => {
            seleccionarEmpleadoVinculo(emp, 'edit_fecha_vinculacion', 'edit_empleados_nuevos_container', 'empleados_vinculados_edit');
        });
    } else {
        UI.showToast('Error: Selector de empleados no cargado.', 'error');
    }
};

// Vincular empleados desde editar unidad (buscador)
window.vincularEmpleadoDesdeEditar = async function(id_unidad) {
    const lista = window.empleados_vinculados_edit || [];
    if (!lista.length) { UI.showToast('Agrega al menos un empleado para vincular.', 'warning'); return; }
    try {
        UI.showLoading();
        for (const emp of lista) {
            await API.post('/empleados/vincular_unidad.php', {
                id_empleado: emp.id_empleado,
                id_unidad: id_unidad,
                fecha_vinculacion: emp.fecha_vinculacion
            });
        }
        window.empleados_vinculados_edit = [];
        UI.showToast('Empleados vinculados correctamente.', 'success');
        openDetailModal({ id_unidad: id_unidad });
        loadEmpleados();
    } catch(e) {
        UI.showToast(e.message || 'Error al vincular.', 'error');
    } finally {
        UI.hideLoading();
    }
};

function formatIntervalo(u) {
    if (!u.tipo_control) return '-';
    const parts = [];
    if (u.tipo_control === 'horas') {
        if (u.intervalo_horas) parts.push(`${u.intervalo_horas} hs`);
    } else if (u.tipo_control === 'kilometraje') {
        if (u.intervalo_km) parts.push(`${u.intervalo_km} km`);
    } else if (u.tipo_control === 'tiempo') {
        if (u.intervalo_dias) parts.push(`${u.intervalo_dias} días`);
    } else if (u.tipo_control === 'mixto') {
        if (u.intervalo_horas) parts.push(`${u.intervalo_horas} hs`);
        if (u.intervalo_km) parts.push(`${u.intervalo_km} km`);
        if (u.intervalo_dias) parts.push(`${u.intervalo_dias} días`);
    }
    return parts.length > 0 ? parts.join(' / ') : '-';
}

function promptAdminDeleteUnidad() {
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
    const idUnidad = document.getElementById('edit_id_unidad').value;
    if (!idUnidad) return;
    
    const confirmBtn = document.getElementById('adminDeleteConfirmBtn');
    if (confirmBtn) confirmBtn.disabled = true;
    
    try {
        const res = await API.post('/unidades/eliminar.php', { id_unidad: idUnidad });
        if (res && res.success) {
            UI.showToast('Unidad eliminada correctamente.', 'success');
            closeAdminDeleteModal();
            closeDetailModal();
            if (typeof loadUnidades === 'function') {
                loadUnidades();
            }
        } else {
            UI.showToast(res.message || 'Error al eliminar la unidad.', 'danger');
            if (confirmBtn) confirmBtn.disabled = false;
        }
    } catch (err) {
        UI.showToast('Error de red al intentar eliminar la unidad.', 'danger');
        if (confirmBtn) confirmBtn.disabled = false;
    }
}

// ── Sprint 19.1: Gestión de Refacciones Compatibles desde Unidades ───────────────
window.unidadActualId = null;
window.unidadActualRefacciones = [];
let _debounceBuscarRefaccionesTimer = null;

async function cargarRefaccionesCompatiblesUnidad(idUnidad) {
    window.unidadActualId = idUnidad || window.unidadActualId;
    const container = document.getElementById('tab-refacciones');
    if (!container || !window.unidadActualId) return;

    container.innerHTML = `
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 p-3 bg-light rounded-3 border gap-2">
            <div>
                <h6 class="fw-bold mb-1 text-dark"><i class="bi bi-tools text-primary me-2"></i>Refacciones Compatibles</h6>
                <div class="small text-muted">Refacciones y repuestos autorizados para esta unidad</div>
            </div>
            <button type="button" class="btn btn-primary btn-sm fw-bold px-3 shadow-sm" onclick="abrirModalAgregarRefaccionCompatible()">
                <i class="bi bi-plus-lg me-1"></i>Agregar Refacción Compatible
            </button>
        </div>
        <div id="refaccionesListContainer">
            <div class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary"></div> <span class="ms-2 small text-muted">Cargando refacciones compatibles...</span></div>
        </div>
    `;

    try {
        const res = await API.get(`/refacciones/por_unidad.php?id_unidad=${window.unidadActualId}`);
        const listContainer = document.getElementById('refaccionesListContainer');
        if (!listContainer) return;

        if (res && res.success && Array.isArray(res.data)) {
            window.unidadActualRefacciones = res.data;
            const refacciones = res.data;

            if (refacciones.length === 0) {
                listContainer.innerHTML = `
                    <div class="text-center text-secondary py-5 bg-white rounded-3 border border-dashed">
                        <i class="bi bi-box-seam fs-1 opacity-50 d-block mb-2 text-primary"></i>
                        <div class="fw-semibold text-dark">Esta unidad aún no tiene refacciones compatibles registradas.</div>
                        <div class="small text-muted mt-1">Haz clic en <strong>"Agregar Refacción Compatible"</strong> para vincular la primera refacción.</div>
                    </div>
                `;
            } else {
                let html = '<div class="row g-3">';
                refacciones.forEach(r => {
                    const fotoUrl = r.foto ? getImageUrl(r.foto) : null;
                    const fotoHtml = fotoUrl
                        ? `<img src="${_esc(fotoUrl)}" class="rounded-3 border object-fit-cover flex-shrink-0" style="width:52px;height:52px;" alt="${_esc(r.nombre)}">`
                        : `<div class="rounded-3 bg-light d-flex align-items-center justify-content-center border flex-shrink-0" style="width:52px;height:52px;"><i class="bi bi-tools text-secondary fs-4"></i></div>`;

                    const stockVal = r.stock_actual !== undefined ? r.stock_actual : (r.stock !== undefined ? r.stock : 0);
                    const stockBadge = stockVal > (r.stock_minimo || 0)
                        ? `<span class="badge bg-success-subtle text-success border border-success">Stock: ${stockVal}</span>`
                        : `<span class="badge bg-danger-subtle text-danger border border-danger">Stock bajo: ${stockVal}</span>`;

                    const estadoStr = (r.estado || 'activa').toLowerCase();
                    const estadoBadge = estadoStr === 'activa' || estadoStr === 'activo'
                        ? `<span class="badge bg-light text-success border" style="font-size:0.65rem;">ACTIVA</span>`
                        : `<span class="badge bg-light text-muted border" style="font-size:0.65rem;">INACTIVA</span>`;

                    const obsText = r.observaciones_compatibilidad || r.observaciones || '';
                    const obsHtml = obsText
                        ? `<div class="mt-2 p-2 bg-light rounded-2 border border-dashed text-muted small" style="font-size:0.75rem;"><i class="bi bi-info-circle me-1 text-primary"></i><strong>Nota:</strong> ${_esc(obsText)}</div>`
                        : '';

                    html += `
                        <div class="col-md-6">
                            <div class="card h-100 border shadow-sm p-3 bg-white d-flex flex-column justify-content-between">
                                <div>
                                    <div class="d-flex align-items-start gap-3 mb-2">
                                        ${fotoHtml}
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="d-flex align-items-center justify-content-between gap-1 mb-1">
                                                <h6 class="fw-bold mb-0 text-dark text-truncate small" title="${_esc(r.nombre)}">${_esc(r.nombre)}</h6>
                                                ${estadoBadge}
                                            </div>
                                            <div class="text-muted small" style="font-size:0.75rem;"><span class="fw-semibold">N° Parte:</span> ${_esc(r.numero_parte || 'S/N')}</div>
                                            <div class="text-muted small" style="font-size:0.75rem;">${r.marca ? `<span class="fw-semibold">Marca:</span> ${_esc(r.marca)}` : ''} ${r.categoria ? `· ${_esc(r.categoria)}` : ''}</div>
                                        </div>
                                    </div>
                                    <div class="d-flex align-items-center justify-content-between mt-2 pt-2 border-top">
                                        ${stockBadge}
                                        <div class="d-flex gap-1">
                                            <button type="button" class="btn btn-outline-secondary btn-sm p-1 px-2" style="font-size:0.72rem;" onclick="abrirModalEditarObservacionesCompat(${r.id_refaccion}, '${_escJs(obsText)}')" title="Editar compatibilidad">
                                                <i class="bi bi-pencil me-1"></i>Editar
                                            </button>
                                            <button type="button" class="btn btn-outline-danger btn-sm p-1 px-2" style="font-size:0.72rem;" onclick="eliminarCompatibilidadRefaccion(${r.id_refaccion}, '${_escJs(r.nombre)}')" title="Eliminar compatibilidad">
                                                <i class="bi bi-trash me-1"></i>Eliminar
                                            </button>
                                        </div>
                                    </div>
                                    ${obsHtml}
                                </div>
                            </div>
                        </div>
                    `;
                });
                html += '</div>';
                listContainer.innerHTML = html;
            }
        } else {
            listContainer.innerHTML = '<div class="text-center text-secondary py-3">No se pudo cargar esta información.</div>';
        }
    } catch (e) {
        console.error('Error cargando refacciones compatibles:', e);
        const listContainer = document.getElementById('refaccionesListContainer');
        if (listContainer) listContainer.innerHTML = '<div class="text-center text-secondary py-3">Error de conexión al cargar refacciones compatibles.</div>';
    }
}

function abrirModalAgregarRefaccionCompatible() {
    const modal = document.getElementById('modalAgregarRefaccionCompatible');
    const input = document.getElementById('inputBuscarRefaccionCompat');
    if (!modal) return;

    if (input) input.value = '';
    buscarRefaccionesCompatibles('');
    modal.classList.add('active');
    setTimeout(() => { if (input) input.focus(); }, 150);
}

function cerrarModalAgregarRefaccionCompatible() {
    const modal = document.getElementById('modalAgregarRefaccionCompatible');
    if (modal) modal.classList.remove('active');
}

function debounceBuscarRefaccionesCompatibles(val) {
    if (_debounceBuscarRefaccionesTimer) clearTimeout(_debounceBuscarRefaccionesTimer);
    _debounceBuscarRefaccionesTimer = setTimeout(() => {
        buscarRefaccionesCompatibles(val);
    }, 250);
}

async function buscarRefaccionesCompatibles(q) {
    const container = document.getElementById('contenedorResultadosRefaccionCompat');
    if (!container) return;

    q = (q || '').trim();
    if (q.length < 2) {
        container.innerHTML = `
            <div class="text-center text-muted py-4">
                <i class="bi bi-search fs-2 opacity-50 d-block mb-2"></i>
                <span class="small">Escribe al menos 2 caracteres para buscar refacciones por número de parte, nombre, código o descripción.</span>
            </div>
        `;
        return;
    }

    container.innerHTML = `<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary"></div> <span class="ms-2 small text-muted">Buscando refacciones...</span></div>`;

    try {
        const res = await API.get(`/refacciones/buscar.php?q=${encodeURIComponent(q)}`);
        if (!container) return;

        if (res && res.success && Array.isArray(res.data)) {
            const resultados = res.data;
            if (resultados.length === 0) {
                container.innerHTML = `
                    <div class="text-center text-muted py-4 bg-light rounded-3 border">
                        <i class="bi bi-exclamation-circle fs-3 opacity-50 d-block mb-2"></i>
                        <span class="small fw-semibold">No se encontraron refacciones para "${_esc(q)}".</span>
                    </div>
                `;
                return;
            }

            const yaCompatiblesIds = (window.unidadActualRefacciones || []).map(r => parseInt(r.id_refaccion));

            let html = '';
            resultados.forEach(r => {
                const isLinked = yaCompatiblesIds.includes(parseInt(r.id_refaccion));
                const fotoUrl = r.foto ? getImageUrl(r.foto) : null;
                const fotoHtml = fotoUrl
                    ? `<img src="${_esc(fotoUrl)}" class="rounded-3 border object-fit-cover flex-shrink-0" style="width:44px;height:44px;" alt="${_esc(r.nombre)}">`
                    : `<div class="rounded-3 bg-light d-flex align-items-center justify-content-center border flex-shrink-0" style="width:44px;height:44px;"><i class="bi bi-tools text-secondary fs-5"></i></div>`;

                const stockVal = r.stock_actual !== undefined ? r.stock_actual : 0;
                const estadoStr = (r.estado || 'activa').toLowerCase();

                const actionBtn = isLinked
                    ? `<button type="button" disabled class="btn btn-sm btn-light border text-success fw-bold px-3"><i class="bi bi-check-lg me-1"></i>Ya compatible</button>`
                    : `<button type="button" class="btn btn-sm btn-primary fw-bold px-3" onclick="vincularRefaccionCompatible(${Number(r.id_refaccion)}, this)"><i class="bi bi-plus-lg me-1"></i>Agregar</button>`;

                html += `
                    <div class="p-3 border rounded-3 bg-white d-flex align-items-center justify-content-between gap-3 shadow-sm">
                        <div class="d-flex align-items-center gap-3 min-w-0 flex-grow-1">
                            ${fotoHtml}
                            <div class="min-w-0 text-start">
                                <div class="fw-bold text-dark text-truncate small" title="${_esc(r.nombre)}">${_esc(r.nombre)}</div>
                                <div class="text-muted small" style="font-size:0.75rem;">
                                    <span class="fw-semibold">N° Parte:</span> ${_esc(r.numero_parte || 'S/N')}
                                    ${r.numero_interno ? ` · <span class="fw-semibold">Código:</span> ${_esc(r.numero_interno)}` : ''}
                                </div>
                                <div class="text-muted small d-flex align-items-center gap-2 mt-1" style="font-size:0.7rem;">
                                    <span>Stock: <strong>${stockVal}</strong></span>
                                    <span>· Estado: <span class="text-uppercase fw-semibold ${estadoStr === 'activa' ? 'text-success' : 'text-muted'}">${_esc(r.estado || 'activa')}</span></span>
                                </div>
                            </div>
                        </div>
                        <div class="flex-shrink-0">
                            ${actionBtn}
                        </div>
                    </div>
                `;
            });
            container.innerHTML = html;
        } else {
            container.innerHTML = '<div class="text-center text-muted py-3">No se pudo realizar la búsqueda.</div>';
        }
    } catch (e) {
        console.error('Error buscando refacciones:', e);
        if (container) container.innerHTML = '<div class="text-center text-muted py-3">Error de red al buscar.</div>';
    }
}

async function vincularRefaccionCompatible(idRefaccion, btnEl) {
    if (!window.unidadActualId || !idRefaccion) return;

    if (btnEl) {
        btnEl.disabled = true;
        btnEl.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Agregando...';
    }

    try {
        const payload = { id_unidad: parseInt(window.unidadActualId), id_refaccion: parseInt(idRefaccion) };
        const res = await API.post('/refacciones/compatibilidad.php', payload);

        if (res && res.success) {
            UI.showToast(res.message || 'Compatibilidad registrada correctamente.', 'success');
            if (btnEl) {
                btnEl.outerHTML = `<button type="button" disabled class="btn btn-sm btn-light border text-success fw-bold px-3"><i class="bi bi-check-lg me-1"></i>Ya compatible</button>`;
            }
            await cargarRefaccionesCompatiblesUnidad(window.unidadActualId);
        } else {
            UI.showToast(res.message || 'Error al registrar compatibilidad.', 'danger');
            if (btnEl) {
                btnEl.disabled = false;
                btnEl.innerHTML = '<i class="bi bi-plus-lg me-1"></i>Agregar';
            }
        }
    } catch (err) {
        UI.showToast('Error de red al registrar compatibilidad.', 'danger');
        if (btnEl) {
            btnEl.disabled = false;
            btnEl.innerHTML = '<i class="bi bi-plus-lg me-1"></i>Agregar';
        }
    }
}

function abrirModalEditarObservacionesCompat(idRefaccion, obsActual) {
    document.getElementById('edit_compat_id_refaccion').value = idRefaccion;
    document.getElementById('edit_compat_observaciones').value = obsActual || '';
    document.getElementById('modalEditarObservacionesCompat').classList.add('active');
}

function cerrarModalEditarObservacionesCompat() {
    document.getElementById('modalEditarObservacionesCompat').classList.remove('active');
}

async function guardarObservacionesCompatibilidad() {
    const idRefaccion = document.getElementById('edit_compat_id_refaccion').value;
    const obs = document.getElementById('edit_compat_observaciones').value.trim();
    if (!window.unidadActualId || !idRefaccion) return;

    const btn = document.getElementById('btnGuardarObservacionesCompat');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Guardando...';
    }

    try {
        const payload = {
            id_unidad: parseInt(window.unidadActualId),
            id_refaccion: parseInt(idRefaccion),
            observaciones: obs
        };
        const res = await API.post('/refacciones/compatibilidad.php', payload);

        if (res && res.success) {
            UI.showToast('Observaciones de compatibilidad actualizadas.', 'success');
            cerrarModalEditarObservacionesCompat();
            await cargarRefaccionesCompatiblesUnidad(window.unidadActualId);
        } else {
            UI.showToast(res.message || 'Error al actualizar observaciones.', 'danger');
        }
    } catch (err) {
        UI.showToast('Error de red al actualizar observaciones.', 'danger');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Guardar Cambios';
        }
    }
}

async function eliminarCompatibilidadRefaccion(idRefaccion, nombreRefaccion) {
    if (!window.unidadActualId || !idRefaccion) return;

    if (!confirm(`¿Estás seguro de que deseas eliminar la compatibilidad de "${nombreRefaccion}" con esta unidad?`)) {
        return;
    }

    try {
        const payload = { id_unidad: parseInt(window.unidadActualId), id_refaccion: parseInt(idRefaccion) };
        const res = await API.post('/refacciones/desvincular.php', payload);

        if (res && res.success) {
            UI.showToast(res.message || 'Compatibilidad eliminada correctamente.', 'success');
            await cargarRefaccionesCompatiblesUnidad(window.unidadActualId);

            // Si la modal de agregar está activa, refrescar su búsqueda para habilitar el botón Agregar
            const inputCompat = document.getElementById('inputBuscarRefaccionCompat');
            if (inputCompat && inputCompat.value.trim().length >= 2) {
                buscarRefaccionesCompatibles(inputCompat.value.trim());
            }
        } else {
            UI.showToast(res.message || 'Error al eliminar compatibilidad.', 'danger');
        }
    } catch (err) {
        UI.showToast('Error de red al eliminar compatibilidad.', 'danger');
    }
}

function _esc(str) {
    if (str == null) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function _escJs(str) {
    if (str == null) return '';
    return String(str).replace(/'/g, "\\'").replace(/"/g, '&quot;');
}

function openDuplicarModal(unidad) {
    if (!unidad || !(unidad.id_unidad || unidad.id)) {
        UI.showToast('Error al identificar la unidad para duplicar.', 'error');
        return;
    }
    const id = unidad.id_unidad || unidad.id;
    
    document.getElementById('duplicar_id_unidad').value = id;
    document.getElementById('duplicar_nombre_unidad_preview').textContent = unidad.nombre_unidad || 'Unidad';
    document.getElementById('duplicar_detalles_preview').textContent = `No. Eco: ${unidad.numero_economico || 'N/A'} | Marca/Modelo: ${unidad.marca || '-'} ${unidad.modelo || ''}`;
    document.getElementById('duplicar_cantidad').value = 1;

    document.getElementById('duplicarUnidadModal').classList.add('active');
}

function closeDuplicarUnidadModal() {
    const modal = document.getElementById('duplicarUnidadModal');
    if (modal) modal.classList.remove('active');
}

async function handleDuplicarSubmit() {
    const id_unidad = parseInt(document.getElementById('duplicar_id_unidad').value, 10);
    const cantidad = parseInt(document.getElementById('duplicar_cantidad').value, 10);

    if (!id_unidad || id_unidad <= 0) {
        UI.showToast('Unidad original no válida.', 'error');
        return;
    }

    if (!cantidad || cantidad <= 0 || cantidad > 20) {
        UI.showToast('La cantidad debe ser un número entre 1 y 20.', 'error');
        return;
    }

    const btnConfirmar = document.getElementById('btnConfirmarDuplicar');
    if (btnConfirmar) btnConfirmar.disabled = true;

    try {
        UI.showLoading();
        const response = await API.post('/unidades/duplicar.php', {
            id_unidad: id_unidad,
            cantidad: cantidad
        });

        if (response && response.success) {
            UI.showToast(response.message || `Se crearon ${cantidad} unidad(es) correctamente.`, 'success');
            closeDuplicarUnidadModal();
            closeDetailModal();
            loadUnidades();
        }
    } catch (error) {
        UI.showToast(error?.message || 'Error al duplicar la unidad. Intente de nuevo.', 'error');
    } finally {
        if (btnConfirmar) btnConfirmar.disabled = false;
        UI.hideLoading();
    }
}

// --- HERRAMIENTAS DE UNIDAD ---
async function cargarHerramientasUnidad(id_unidad) {
    window.unidadActualId = id_unidad || window.unidadActualId;
    const container = document.getElementById('tab-herramientas');
    if (!container || !window.unidadActualId) return;

    container.innerHTML = `
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 p-3 bg-light rounded-3 border gap-2">
            <div>
                <h6 class="fw-bold mb-1 text-dark"><i class="bi bi-wrench text-primary me-2"></i>Herramientas Asignadas</h6>
                <div class="small text-muted">Herramientas y equipos vinculados a esta unidad</div>
            </div>
            <button type="button" class="btn btn-primary btn-sm fw-bold px-3 shadow-sm" onclick="openRegToolFromUnit()">
                <i class="bi bi-plus-lg me-1"></i>Asignar Herramienta
            </button>
        </div>
        <div id="herramientasListContainer">
            <div class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary"></div> <span class="ms-2 small text-muted">Cargando herramientas asignadas...</span></div>
        </div>
    `;

    try {
        const response = await API.get(`/herramientas_asignadas_unidades/listar.php?id_unidad=${window.unidadActualId}`);
        const tools = (response && response.success && Array.isArray(response.data)) ? response.data : [];
        window.unidadToolsRaw = tools;
        const listContainer = document.getElementById('herramientasListContainer');
        if (!listContainer) return;

        if (tools.length === 0) {
            listContainer.innerHTML = `
                <div class="text-center text-secondary py-5 bg-white rounded-3 border border-dashed">
                    <i class="bi bi-wrench fs-1 opacity-50 d-block mb-2 text-primary"></i>
                    <div class="fw-semibold text-dark">Esta unidad aún no tiene herramientas asignadas.</div>
                    <div class="small text-muted mt-1">Haz clic en <strong>"Asignar Herramientas"</strong> para vincular la primera herramienta.</div>
                </div>
            `;
            return;
        }

        let html = '<div class="row g-3">';
        tools.forEach(h => {
            const idAsig = Number(h.id_asignacion_unidad);
            const fotoUrl = h.foto ? (typeof getImageUrl === 'function' ? getImageUrl(h.foto) : `../${h.foto}`) : null;
            const fotoHtml = fotoUrl
                ? `<img src="${_esc(fotoUrl)}" class="rounded-3 border object-fit-cover flex-shrink-0" style="width:52px;height:52px;" alt="${_esc(h.herramienta_nombre)}">`
                : `<div class="rounded-3 bg-light d-flex align-items-center justify-content-center border flex-shrink-0" style="width:52px;height:52px;"><i class="bi bi-wrench text-secondary fs-4"></i></div>`;

            const estadoMap = {
                'disponible': 'bg-success-subtle text-success border-success-subtle',
                'prestada':   'bg-warning-subtle text-warning border-warning-subtle',
                'danada':     'bg-danger-subtle text-danger border-danger-subtle',
                'extraviada': 'bg-secondary-subtle text-secondary border-secondary-subtle'
            };
            const estadoBadgeCls = estadoMap[h.herramienta_estado] || 'bg-light text-muted';

            html += `
                <div class="col-12 col-md-6">
                    <div class="card border shadow-sm rounded-3 h-100 bg-white p-3 d-flex flex-column justify-content-between">
                        <div class="d-flex align-items-start gap-3">
                            ${fotoHtml}
                            <div class="flex-grow-1 min-w-0">
                                <h6 class="fw-bold text-dark mb-1 text-truncate">${_esc(h.herramienta_nombre)}</h6>
                                <div class="small text-muted mb-1">${_esc(h.herramienta_marca || 'S/M')} ${h.medida ? '· ' + _esc(h.medida) : ''}</div>
                                <div class="d-flex flex-wrap gap-1 align-items-center">
                                    <span class="badge bg-light text-dark border small">${_esc(h.categoria || 'Sin Cat.')}</span>
                                    <span class="badge border ${estadoBadgeCls} small">${_esc(h.herramienta_estado || 'disponible')}</span>
                                </div>
                            </div>
                        </div>
                        <div class="border-top pt-2 mt-3 d-flex justify-content-between align-items-center">
                            <small class="text-muted" style="font-size:0.72rem;"><i class="bi bi-calendar-event me-1"></i>Asignada: ${_esc(h.fecha_asignacion ? h.fecha_asignacion.split(' ')[0] : '-')}</small>
                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-sm btn-outline-primary py-1 px-2" onclick="abrirDetalleHerramienta(event, ${h.id_herramienta}, ${idAsig})" title="Ver más">
                                    <i class="bi bi-eye me-1"></i>Ver más
                                </button>
                            </div>
                        </div>
                    </div>
                </div>`;
        });
        html += '</div>';
        listContainer.innerHTML = html;
    } catch (e) {
        console.error("Error al cargar herramientas de la unidad:", e);
        const listContainer = document.getElementById('herramientasListContainer');
        if (listContainer) listContainer.innerHTML = '<div class="alert alert-danger text-center small py-3 mb-0">Error al consultar herramientas asignadas.</div>';
    }
}

async function desasignarHerramientaDeUnidad(idAsignacion, nombreHerramienta) {
    if (!confirm(`¿Está seguro de desasignar "${nombreHerramienta}" de esta unidad?\n\nLa herramienta será desvinculada de la unidad y retornará a Oficina como disponible.`)) {
        return;
    }
    try {
        UI.showLoading();
        const res = await API.post('/herramientas_asignadas_unidades/desasignar.php', { id_asignacion_unidad: idAsignacion });
        if (res && res.success) {
            UI.showToast(res.message || 'Herramienta desasignada de la unidad exitosamente.', 'success');
            if (window.unidadActualId) {
                cargarHerramientasUnidad(window.unidadActualId);
            }
        }
    } catch (err) {
        UI.showToast(err?.message || 'Error al desasignar la herramienta.', 'error');
    } finally {
        UI.hideLoading();
    }
}

let availableToolsForUnitRaw = [];

async function openAsignarHerramientaAUnidadModal() {
    const modal = document.getElementById('modalAsignarHerramientaAUnidad');
    if (!modal) return;
    document.getElementById('searchToolForUnitInput').value = '';
    document.getElementById('obsAsignarHerramientaUnidad').value = '';
    modal.classList.add('active');
    
    const container = document.getElementById('availableToolsForUnitContainer');
    container.innerHTML = '<div class="text-center py-3 text-muted"><span class="spinner-border spinner-border-sm me-1"></span>Cargando herramientas disponibles de Oficina...</div>';

    try {
        const response = await API.get('/herramientas/listar.php?estado=todas');
        const tools = (response && response.success && Array.isArray(response.data)) ? response.data : [];
        availableToolsForUnitRaw = tools;
        renderAvailableToolsForUnitList(tools);
    } catch (err) {
        console.error("Error cargando herramientas disponibles:", err);
        container.innerHTML = '<div class="alert alert-danger small mb-0">Error al consultar herramientas de Oficina.</div>';
    }
}

function closeAsignarHerramientaAUnidadModal() {
    const modal = document.getElementById('modalAsignarHerramientaAUnidad');
    if (modal) modal.classList.remove('active');
}

function filterToolsForUnitSelection() {
    const q = (document.getElementById('searchToolForUnitInput')?.value || '').toLowerCase().trim();
    if (!q) {
        renderAvailableToolsForUnitList(availableToolsForUnitRaw);
        return;
    }
    const filtered = availableToolsForUnitRaw.filter(t => 
        (t.nombre || '').toLowerCase().includes(q) ||
        (t.marca || '').toLowerCase().includes(q) ||
        (t.categoria || '').toLowerCase().includes(q)
    );
    renderAvailableToolsForUnitList(filtered);
}

function renderAvailableToolsForUnitList(tools) {
    const container = document.getElementById('availableToolsForUnitContainer');
    if (!container) return;
    container.innerHTML = '';

    if (tools.length === 0) {
        container.innerHTML = '<div class="text-center py-3 text-muted small">No hay herramientas disponibles en Oficina para asignar.</div>';
        return;
    }

    tools.forEach(t => {
        const idH = Number(t.id_herramienta || t.id);
        const label = document.createElement('label');
        label.className = 'd-flex align-items-center gap-3 p-2 mb-2 bg-white border rounded cursor-pointer hover-shadow';
        label.innerHTML = `
            <input type="checkbox" class="form-check-input mt-0 assign-tool-unit-cb" value="${idH}">
            <div class="flex-grow-1 min-w-0">
                <div class="fw-bold text-dark mb-0 text-truncate">${_esc(t.nombre)}</div>
                <div class="small text-muted">${_esc(t.marca || 'S/M')} ${_esc(t.medida ? '(' + t.medida + ')' : '')} | Categoría: ${_esc(t.categoria || 'General')}</div>
            </div>
        `;
        container.appendChild(label);
    });
}

async function submitAsignarHerramientasAUnidad() {
    if (!window.unidadActualId) {
        UI.showToast('Error al identificar la unidad activa.', 'error');
        return;
    }
    const checkboxes = document.querySelectorAll('.assign-tool-unit-cb:checked');
    if (checkboxes.length === 0) {
        UI.showToast('Seleccione al menos una herramienta para asignar.', 'warning');
        return;
    }

    const obs = document.getElementById('obsAsignarHerramientaUnidad')?.value || '';

    try {
        UI.showLoading();
        let countSuccess = 0;
        for (const cb of checkboxes) {
            const toolId = Number(cb.value);
            const payload = {
                id_herramienta: toolId,
                id_unidad: window.unidadActualId,
                observaciones: obs
            };
            const res = await API.post('/herramientas_asignadas_unidades/asignar.php', payload);
            if (res && res.success) countSuccess++;
        }

        UI.showToast(`Se asignaron ${countSuccess} herramienta(s) a la unidad exitosamente.`, 'success');
        closeAsignarHerramientaAUnidadModal();
        cargarHerramientasUnidad(window.unidadActualId);
    } catch (e) {
        UI.showToast(e?.message || 'Error al procesar la asignación de herramientas.', 'error');
    } finally {
        UI.hideLoading();
    }
}

window.openRegToolFromUnit = function() {
    window.location.href = `herramientas.html?action=new_herramienta${window.unidadActualId ? '&unidad_id=' + window.unidadActualId : ''}`;
};

window.openEditToolFromUnit = function(h) {
    const toolObj = {
        id_herramienta: h.id_herramienta,
        id_categoria_herramienta: h.id_categoria_herramienta,
        nombre: h.herramienta_nombre,
        medida: h.medida,
        marca: h.herramienta_marca,
        descripcion: h.descripcion,
        ubicacion: h.ubicacion,
        estado: h.herramienta_estado,
        costo: h.precio,
        fecha_registro: h.fecha_registro,
        foto: h.foto,
        id_unidad: h.id_unidad,
        current_id_unidad: h.id_unidad,
        nombre_unidad: h.nombre_unidad,
        numero_economico: h.numero_economico
    };
    
    if (typeof openEditHerramientaModal === 'function') {
        openEditHerramientaModal(toolObj);
    } else {
        console.error("openEditHerramientaModal is not defined. Make sure herramientas.js is loaded.");
    }
};

window.openEditUnitTool = function(idHerramienta) {
    const h = (window.unidadToolsRaw || []).find(t => Number(t.id_herramienta) === Number(idHerramienta));
    if (h && typeof openEditToolFromUnit === 'function') {
        openEditToolFromUnit(h);
    } else {
        console.error("No se encontró la herramienta (#" + idHerramienta + ") para editar.");
    }
};

window.editarHerramientaDesdeFicha = function() {
    const id = window.fichaActualHerramientaId;
    if (!id) return;
    let h = (window.unidadToolsRaw || []).find(t => Number(t.id_herramienta) === Number(id));
    if (!h && window.fichaActualHerramienta) {
        const f = window.fichaActualHerramienta;
        const nombreU = document.getElementById('edit_nombre_unidad')?.value || window.unidadActualNombre || 'Unidad';
        const ecoU = document.getElementById('edit_numero_economico')?.value || window.unidadActualEco || '';
        h = {
            id_herramienta: f.id_herramienta,
            herramienta_nombre: f.nombre,
            herramienta_marca: f.marca,
            herramienta_estado: f.estado,
            medida: f.medida,
            descripcion: f.descripcion,
            ubicacion: f.ubicacion,
            foto: f.foto,
            id_categoria_herramienta: f.id_categoria_herramienta,
            costo: f.costo,
            fecha_registro: f.fecha_registro,
            id_unidad: window.unidadActualId,
            current_id_unidad: window.unidadActualId,
            nombre_unidad: nombreU,
            numero_economico: ecoU
        };
    }
    if (h && typeof openEditToolFromUnit === 'function') {
        openEditToolFromUnit(h);
    } else {
        console.error("No se encontró la herramienta (#" + id + ") para editar.");
    }
};


window.abrirDetalleHerramienta = async function(event, idHerramienta, idAsignacion) {
    if (event) event.stopPropagation();
    if (!idHerramienta) return;
    window.fichaActualHerramientaId = idHerramienta;

    const modal     = document.getElementById('fichaHerramientaModal');
    const loadingEl = document.getElementById('fichaHerramientaLoading');
    const contentEl = document.getElementById('fichaHerramientaContent');
    const errorEl   = document.getElementById('fichaHerramientaError');
    if (!modal) return;

    modal.classList.add('active');
    if (loadingEl) loadingEl.style.display = 'block';
    if (contentEl) contentEl.style.display = 'none';
    if (errorEl)   errorEl.style.display   = 'none';

    try {
        const res = await API.get(`/herramientas/detalle.php?id=${idHerramienta}`);
        const data = res?.data || res;
        let h = data.herramienta || data;
        
        window.fichaActualHerramientaRaw = (window.unidadToolsRaw || []).find(t => Number(t.id_herramienta) === Number(idHerramienta)) || null;
        if (window.fichaActualHerramientaRaw) {
            h = { ...window.fichaActualHerramientaRaw, ...h };
            if (!h.fecha_asignacion && window.fichaActualHerramientaRaw.fecha_asignacion) {
                h.fecha_asignacion = window.fichaActualHerramientaRaw.fecha_asignacion;
            }
        }
        
        if (!h || (!h.nombre && !h.herramienta_nombre)) throw new Error('Sin datos');
        window.fichaActualHerramienta = h;

        // Foto
        const fotoImg = document.getElementById('fh_foto');
        const fotoPl  = document.getElementById('fh_foto_placeholder');
        if (fotoImg && fotoPl) {
            if (h.foto && h.foto.trim() !== '') {
                fotoImg.src = typeof getImageUrl === 'function' ? getImageUrl(h.foto) : `../${h.foto}`;
                fotoImg.classList.remove('d-none');
                fotoPl.classList.add('d-none');
            } else {
                fotoImg.classList.add('d-none');
                fotoPl.classList.remove('d-none');
            }
        }

        // Estado badge
        const estadoBadge = document.getElementById('fh_estado_badge');
        if (estadoBadge) {
            const estadoStr   = (h.estado || '').toLowerCase();
            estadoBadge.textContent = h.estado || 'N/D';
            estadoBadge.className   = `ficha-estado-badge ficha-estado-${estadoStr}`;
        }

        // Campos
        const elNombre = document.getElementById('fh_nombre');
        if (elNombre) elNombre.textContent = h.nombre || h.herramienta_nombre || 'N/D';

        const elCodigo = document.getElementById('fh_codigo');
        if (elCodigo) elCodigo.textContent = h.codigo_unico || h.codigo || 'S/C';

        const elCentro = document.getElementById('fh_centro');
        if (elCentro) elCentro.textContent = h.nombre_centro || 'Centro General';

        const elCategoria = document.getElementById('fh_categoria');
        if (elCategoria) elCategoria.textContent = h.categoria_nombre || h.categoria || 'Sin Categoría';

        const elMarcaMedida = document.getElementById('fh_marca_medida');
        if (elMarcaMedida) elMarcaMedida.textContent = `${h.marca || 'S/M'} / ${h.medida || 'S/M'}`;

        const elFechaAsignacion = document.getElementById('fh_fecha_asignacion');
        if (elFechaAsignacion) elFechaAsignacion.textContent = h.fecha_asignacion ? h.fecha_asignacion.split(' ')[0] : 'N/D';

        const elPrecio = document.getElementById('fh_precio');
        if (elPrecio) {
            const precioVal = parseFloat(h.precio || h.costo);
            elPrecio.textContent = !isNaN(precioVal) ? `$${precioVal.toFixed(2)}` : 'N/D';
        }

        const elUbicacion = document.getElementById('fh_ubicacion');
        if (elUbicacion) elUbicacion.textContent = h.ubicacion || 'Bodega/Almacén';

        const descWrapper = document.getElementById('fh_desc_wrapper');
        if (descWrapper) descWrapper.style.display = h.descripcion ? 'block' : 'none';

        const elDescripcion = document.getElementById('fh_descripcion');
        if (elDescripcion) elDescripcion.textContent = h.descripcion || 'Sin descripción.';

        // Configurar Botones de Acción
        const btnVer = document.getElementById('fh_action_ver');
        const btnDes = document.getElementById('fh_action_desasignar');

        if (btnVer) btnVer.href = `herramientas.html?id=${idHerramienta}`;

        if (btnDes) {
            btnDes.style.display = 'inline-block';
            btnDes.onclick = () => {
                desasignarHerramientaDeUnidad(idAsignacion, h.nombre);
                cerrarFichaHerramienta();
            };
        }

        if (contentEl) contentEl.style.display = 'block';
    } catch (err) {
        console.error('Error cargando ficha de herramienta:', err);
        const msgEl = document.getElementById('fh_error_msg');
        if (msgEl) msgEl.textContent = err.message || 'No se pudo cargar la información de la herramienta.';
        if (errorEl) errorEl.style.display = 'block';
    } finally {
        if (loadingEl) loadingEl.style.display = 'none';
    }
};

window.cerrarFichaHerramienta = function() {
    const modal = document.getElementById('fichaHerramientaModal');
    if (modal) modal.classList.remove('active');
};
