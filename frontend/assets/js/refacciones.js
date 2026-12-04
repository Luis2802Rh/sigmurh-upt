/**
 * Refacciones Module Logic
 */

let typingTimer;
const doneTypingInterval = 500;

const refaccionesById = {};

let categoriasCache = [];
let unidadesCache = [];
let unidadSearchTimer = null;

// Helper para actualizar tarjeta de vista previa de foto
function updateRefaccionPhotoUI(prefix, fileOrUrl) {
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

    document.getElementById('btnLogout').addEventListener('click', (e) => {
        e.preventDefault();
        Auth.logout();
    });

    loadRefacciones();

    const searchInput = document.getElementById('searchInput');
    if (searchInput) {
        searchInput.addEventListener('input', UI.debounce(() => {
            loadRefacciones();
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
    window.currentStockFiltro = 'todas';

    const filterCategoria = document.getElementById('filterCategoria');
    if (filterCategoria) {
        filterCategoria.addEventListener('change', (e) => {
            window.currentCategoriaFiltro = e.target.value;
            loadRefacciones();
        });
    }

    const filterStock = document.getElementById('filterStock');
    if (filterStock) {
        filterStock.addEventListener('change', (e) => {
            window.currentStockFiltro = e.target.value;
            loadRefacciones();
        });
    }

    loadCategoriesDropdown();

    document.getElementById('addRefaccionForm').addEventListener('submit', handleAddRefaccion);
    const editForm = document.getElementById('editRefaccionForm');
    if (editForm) editForm.addEventListener('submit', handleEditRefaccion);
    document.getElementById('movimientoForm').addEventListener('submit', handleMovimiento);
    document.getElementById('compatibilidadForm').addEventListener('submit', handleCompatibilidad);

    setupCategoriaCombo();
    setupEditCategoriaCombo();
    setupSearchUnidadTabCombo();
    setupCompatibilidadRefaccionCombo();
    document.addEventListener('click', onDocClickCloseCombos);

    // Photo selection bindings (Add Spare Part)
    const btnRFotoCamera = document.getElementById('btn_r_foto_camera');
    const btnRFotoGallery = document.getElementById('btn_r_foto_gallery');
    const btnRFotoRemove = document.getElementById('btn_r_foto_remove');

    const handleAddRefaccionPhoto = async (action) => {
        try {
            const croppedFile = action === 'camera' 
                ? await ImageManager.takePhoto() 
                : await ImageManager.selectFromGallery();
            window.selectedAddFotoFile = croppedFile;
            updateRefaccionPhotoUI('r', croppedFile);
        } catch (err) {
            console.warn(err);
        }
    };

    if (btnRFotoCamera) btnRFotoCamera.addEventListener('click', () => handleAddRefaccionPhoto('camera'));
    if (btnRFotoGallery) btnRFotoGallery.addEventListener('click', () => handleAddRefaccionPhoto('gallery'));

    if (btnRFotoRemove) {
        btnRFotoRemove.addEventListener('click', () => {
            window.selectedAddFotoFile = null;
            updateRefaccionPhotoUI('r', null);
        });
    }

    // Photo selection bindings (Edit Spare Part)
    const btnEditRFotoCamera = document.getElementById('btn_edit_r_foto_camera');
    const btnEditRFotoGallery = document.getElementById('btn_edit_r_foto_gallery');
    const btnEditRFotoRemove = document.getElementById('btn_edit_r_foto_remove');

    const handleEditRefaccionPhoto = async (action) => {
        try {
            const croppedFile = action === 'camera' 
                ? await ImageManager.takePhoto() 
                : await ImageManager.selectFromGallery();
            window.selectedEditFotoFile = croppedFile;
            updateRefaccionPhotoUI('edit_r', croppedFile);
        } catch (err) {
            console.warn(err);
        }
    };

    if (btnEditRFotoCamera) btnEditRFotoCamera.addEventListener('click', () => handleEditRefaccionPhoto('camera'));
    if (btnEditRFotoGallery) btnEditRFotoGallery.addEventListener('click', () => handleEditRefaccionPhoto('gallery'));

    if (btnEditRFotoRemove) {
        btnEditRFotoRemove.addEventListener('click', () => {
            window.selectedEditFotoFile = null;
            updateRefaccionPhotoUI('edit_r', null);
        });
    }

    applyNotificationDeepLink();
});

function applyNotificationDeepLink() {
    const urlParams = new URLSearchParams(window.location.search);
    const id = parseInt(urlParams.get('id') || '', 10);
    const action = urlParams.get('action');
    if (!id) return;

    setTimeout(async () => {
        if (action === 'edit') {
            if (!refaccionesById[id]) {
                try {
                    const res = await API.get(`/refacciones/detalle.php?id=${id}`);
                    if (res && res.data) {
                        const r = res.data.refaccion || res.data;
                        refaccionesById[id] = r;
                    }
                } catch (e) {
                    console.warn('Refacción no encontrada para edición directa:', id);
                    if (typeof UI !== 'undefined') {
                        UI.showToast('La refacción indicada no fue encontrada o ya no está disponible.', 'warning');
                    }
                    window.history.replaceState({}, document.title, window.location.pathname);
                    return;
                }
            }
            if (typeof openEditRefaccionModal === 'function' && refaccionesById[id]) {
                openEditRefaccionModal(id);
            }
        } else {
            if (typeof openDetailModal === 'function') openDetailModal(id);
        }
    }, 800);
}

async function loadCategoriesDropdown() {
    const select = document.getElementById('filterCategoria');
    if (!select) return;

    try {
        await ensureCategoriasLoaded();
        
        // Preserve first option (Todas las categorías)
        select.innerHTML = '<option value="todas">Todas las categorías</option>';

        categoriasCache.forEach(cat => {
            const id = cat.id_categoria_refaccion || cat.id;
            const option = document.createElement('option');
            option.value = String(id);
            option.textContent = escapeHtml(cat.nombre);
            select.appendChild(option);
        });
    } catch (e) {
        console.error('Error loading categories dropdown:', e);
    }
}

function onDocClickCloseCombos(ev) {
    const catWrap = document.getElementById('comboCategoriaWrap');
    const editCatWrap = document.getElementById('editComboCategoriaWrap');
    const searchUniWrap = document.getElementById('searchUnidadTexto')?.parentElement;
    const compRefWrap = document.getElementById('c_refaccion_buscar')?.parentElement;
    
    if (catWrap && !catWrap.contains(ev.target)) hideEl(document.getElementById('r_categoria_dropdown'));
    if (editCatWrap && !editCatWrap.contains(ev.target)) hideEl(document.getElementById('edit_r_categoria_dropdown'));
    if (searchUniWrap && searchUniWrap.offsetParent !== null && !searchUniWrap.contains(ev.target)) hideEl(document.getElementById('search_unidad_dropdown'));
    if (compRefWrap && compRefWrap.offsetParent !== null && !compRefWrap.contains(ev.target)) hideEl(document.getElementById('c_refaccion_dropdown'));
}

function hideEl(el) {
    if (el) el.hidden = true;
}

function showEl(el) {
    if (el) el.hidden = false;
}

// --- Tab Logic ---
function switchTab(tabId, el) {
    document.querySelectorAll('.tab-btn').forEach((btn) => btn.classList.remove('active'));
    if (el) el.classList.add('active');

    document.querySelectorAll('.tab-content').forEach((content) => content.classList.remove('active'));
    document.getElementById(`tab-${tabId}`).classList.add('active');

    if (tabId === 'inventario') loadRefacciones();
    if (tabId === 'unidad') loadUnidadesTab();
}

async function loadUnidadesTab() {
    const container = document.getElementById('unitMatchesContainer');
    const header = document.getElementById('compatibleRefaccionesHeader');
    const list = document.getElementById('refaccionesUnidadList');
    if (!container) return;
    try {
        await ensureUnidadesLoaded();
        if (unidadesCache.length > 0) {
            renderSearchUnidadTabOptions(unidadesCache);
            container.style.display = 'flex';
        } else {
            container.style.display = 'none';
        }
        header.style.display = 'none';
        if (list) {
            list.innerHTML = '<div class="col-12"><div class="card border-0 bg-light rounded-4 p-5 text-center text-secondary w-100"><i class="bi bi-search display-1 opacity-25 mb-3"></i><h4 class="fw-bold">Busca una unidad</h4><p class="mb-0">Escriba en el buscador de arriba para encontrar refacciones compatibles.</p></div></div>';
        }
    } catch (e) {
        container.style.display = 'none';
    }
}

// --- Categorías (mini buscador) ---
async function ensureCategoriasLoaded() {
    if (categoriasCache.length > 0) return;
    const response = await API.get('/categorias/listar_refacciones.php');
    categoriasCache = Array.isArray(response.data) ? response.data : [];
    categoriasCache.sort((a, b) => String(a.nombre || '').localeCompare(String(b.nombre || '')));
}

function setupCategoriaCombo() {
    const input = document.getElementById('r_categoria_buscar');
    const dd = document.getElementById('r_categoria_dropdown');
    if (!input || !dd) return;

    input.addEventListener('focus', async () => {
        await ensureCategoriasLoaded();
        renderCategoriaOptions(filterCategorias(input.value));
        showEl(dd);
    });

    input.addEventListener('input', async () => {
        await ensureCategoriasLoaded();
        document.getElementById('r_id_categoria_refaccion').value = '';
        renderCategoriaOptions(filterCategorias(input.value));
        showEl(dd);
    });
}

function filterCategorias(q) {
    const t = String(q || '').trim().toLowerCase();
    if (!t) return categoriasCache;
    return categoriasCache.filter((c) => String(c.nombre || '').toLowerCase().includes(t));
}

function renderCategoriaOptions(list) {
    const dd = document.getElementById('r_categoria_dropdown');
    dd.innerHTML = '';
    if (!list.length) {
        const empty = document.createElement('div');
        empty.className = 'combo-empty';
        empty.textContent = 'No hay categorías que coincidan.';
        dd.appendChild(empty);
        return;
    }
    list.forEach((c) => {
        const id = c.id_categoria_refaccion ?? c.id;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'combo-option';
        btn.textContent = c.nombre || '(Sin nombre)';
        btn.addEventListener('click', () => {
            document.getElementById('r_id_categoria_refaccion').value = String(id);
            document.getElementById('r_categoria_buscar').value = c.nombre || '';
            hideEl(dd);
        });
        dd.appendChild(btn);
    });
}

function resetCategoriaCombo() {
    document.getElementById('r_id_categoria_refaccion').value = '';
    document.getElementById('r_categoria_buscar').value = '';
    hideEl(document.getElementById('r_categoria_dropdown'));
}

function setupEditCategoriaCombo() {
    const input = document.getElementById('edit_r_categoria_buscar');
    const dd = document.getElementById('edit_r_categoria_dropdown');
    if (!input || !dd) return;

    input.addEventListener('focus', async () => {
        await ensureCategoriasLoaded();
        renderEditCategoriaOptions(filterCategorias(input.value));
        showEl(dd);
    });

    input.addEventListener('input', async () => {
        await ensureCategoriasLoaded();
        document.getElementById('edit_r_id_categoria_refaccion').value = '';
        renderEditCategoriaOptions(filterCategorias(input.value));
        showEl(dd);
    });
}

function renderEditCategoriaOptions(list) {
    const dd = document.getElementById('edit_r_categoria_dropdown');
    dd.innerHTML = '';
    if (!list.length) {
        const empty = document.createElement('div');
        empty.className = 'combo-empty';
        empty.textContent = 'No hay categorías que coincidan.';
        dd.appendChild(empty);
        return;
    }
    list.forEach((c) => {
        const id = c.id_categoria_refaccion ?? c.id;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'combo-option';
        btn.textContent = c.nombre || '(Sin nombre)';
        btn.addEventListener('click', () => {
            document.getElementById('edit_r_id_categoria_refaccion').value = String(id);
            document.getElementById('edit_r_categoria_buscar').value = c.nombre || '';
            hideEl(dd);
        });
        dd.appendChild(btn);
    });
}

// --- Unidades (mini buscador) ---
function formatUnidadLabel(u) {
    const nombre = u.nombre_unidad || u.nombre || 'Sin nombre';
    const eco = u.numero_economico != null && String(u.numero_economico).trim() !== '' ? String(u.numero_economico).trim() : '—';
    const placas = u.placas != null && String(u.placas).trim() !== '' ? String(u.placas).trim() : '—';
    return `${nombre} - ${eco} - ${placas}`;
}

async function ensureUnidadesLoaded() {
    if (unidadesCache.length > 0) return;
    const response = await API.get('/unidades/listar.php');
    unidadesCache = Array.isArray(response.data) ? response.data : [];
}



// --- Search Unidad Tab Combo ---
function setupSearchUnidadTabCombo() {
    const input = document.getElementById('searchUnidadTexto');
    const container = document.getElementById('unitMatchesContainer');
    if (!input || !container) return;

    input.addEventListener('input', () => {
        document.getElementById('searchUnidadId').value = '';
        document.getElementById('compatibleRefaccionesHeader').style.display = 'none';
        document.getElementById('refaccionesUnidadList').innerHTML = '<div class="col-12"><div class="card border-0 bg-light rounded-4 p-5 text-center text-secondary w-100"><i class="bi bi-search display-1 opacity-25 mb-3"></i><h4 class="fw-bold">Busca una unidad</h4><p class="mb-0">Escriba en el buscador de arriba para encontrar refacciones compatibles.</p></div></div>';
        
        clearTimeout(typingTimer);
        const q = input.value.trim();
        if (q === '') {
            loadUnidadesTab();
            return;
        }
        typingTimer = setTimeout(async () => {
            try {
                const response = await API.get(`/unidades/buscar.php?q=${encodeURIComponent(q)}`);
                renderSearchUnidadTabOptions(Array.isArray(response.data) ? response.data : []);
                container.style.display = 'flex';
            } catch {
                renderSearchUnidadTabOptions([]);
            }
        }, 1000);
    });
}

function selectUnit(cardElement, u) {
    document.getElementById('searchUnidadId').value = String(u.id_unidad);
    document.getElementById('searchUnidadTexto').value = formatUnidadLabel(u);
    document.getElementById('selectedUnitName').textContent = u.nombre_unidad || u.nombre;
    
    // Hide other columns
    const container = document.getElementById('unitMatchesContainer');
    const columns = Array.from(container.children);
    columns.forEach(col => {
        if (col !== cardElement) {
            col.classList.add('d-none');
        } else {
            col.classList.add('mx-auto');
            const btn = col.querySelector('button');
            if (btn) {
                btn.textContent = 'Cambiar Unidad';
                btn.className = 'btn btn-secondary btn-sm w-100 rounded-pill fw-semibold';
            }
            const inner = col.querySelector('.card');
            if (inner) {
                inner.style.borderColor = 'var(--tc-primary)';
                inner.style.backgroundColor = 'rgba(169, 55, 32, 0.05)';
            }
        }
    });
    
    document.getElementById('compatibleRefaccionesHeader').style.display = 'block';
    searchPorUnidad();
}

function resetSelectedUnit() {
    document.getElementById('searchUnidadId').value = '';
    document.getElementById('searchUnidadTexto').value = '';
    document.getElementById('compatibleRefaccionesHeader').style.display = 'none';
    document.getElementById('refaccionesUnidadList').innerHTML = '<div class="col-12"><div class="card border-0 bg-light rounded-4 p-5 text-center text-secondary w-100"><i class="bi bi-search display-1 opacity-25 mb-3"></i><h4 class="fw-bold">Busca una unidad</h4><p class="mb-0">Escriba en el buscador de arriba para encontrar refacciones compatibles.</p></div></div>';
    
    // Show all columns and restore styling
    const container = document.getElementById('unitMatchesContainer');
    const columns = Array.from(container.children);
    columns.forEach(col => {
        col.classList.remove('d-none', 'mx-auto');
        const btn = col.querySelector('button');
        if (btn) {
            btn.textContent = 'Seleccionar Unidad';
            btn.className = 'btn btn-outline-primary btn-sm w-100 rounded-pill fw-semibold';
        }
        const inner = col.querySelector('.card');
        if (inner) {
            inner.style.borderColor = 'var(--tc-border)';
            inner.style.backgroundColor = 'white';
        }
    });
}

function renderSearchUnidadTabOptions(list) {
    const container = document.getElementById('unitMatchesContainer');
    container.innerHTML = '';
    
    if (!list.length) {
        container.style.display = 'none';
        return;
    }

    list.forEach((u) => {
        const card = document.createElement('div');
        card.className = 'col-md-6 col-lg-4';
        
        card.innerHTML = `
            <div class="card module-card h-100 shadow-sm" style="border: 1px solid var(--tc-border); position: relative;">
                <div class="card-body p-3">
                    ${u.foto ? `
                        <div class="rounded-3 mb-3 border overflow-hidden" style="height: 140px;">
                            <img src="${typeof getImageUrl === 'function' ? getImageUrl(u.foto) : `../${u.foto}`}" class="w-100 h-100 object-fit-cover" alt="${escapeHtml(u.nombre_unidad || u.nombre)}">
                        </div>
                    ` : `
                        <div class="rounded-3 mb-3 bg-light d-flex align-items-center justify-content-center text-muted border" style="height: 140px;">
                            <i class="bi bi-truck fs-1 opacity-25"></i>
                        </div>
                    `}
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <h3 class="card-title m-0 fs-6 fw-bold text-dark">${escapeHtml(u.nombre_unidad || u.nombre)}</h3>
                        <span class="badge badge-${escapeHtml(u.estado)} px-2 py-1 shadow-sm" style="font-size: 0.65rem; text-transform: uppercase;">${escapeHtml(formatStatus(u.estado))}</span>
                    </div>
                    <div class="text-secondary small mb-1"><strong>No. Eco:</strong> ${escapeHtml(u.numero_economico || '-')}</div>
                    <div class="text-secondary small mb-1"><strong>Placas:</strong> ${escapeHtml(u.placas || '-')}</div>
                    <div class="text-secondary small mb-1"><strong>Marca:</strong> ${escapeHtml(u.marca || '-')} ${escapeHtml(u.modelo || '')}</div>
                    <div class="text-secondary small mb-3 text-capitalize"><strong>Tipo:</strong> ${escapeHtml(u.tipo_unidad || '-')}</div>
                    <button class="btn btn-outline-primary btn-sm w-100 rounded-pill fw-semibold">Seleccionar Unidad</button>
                </div>
            </div>
        `;

        const innerCard = card.querySelector('.card');
        const selectBtn = card.querySelector('button');

        const handleSelection = (e) => {
            if (e) {
                e.preventDefault();
                e.stopPropagation();
            }
            const selectedId = document.getElementById('searchUnidadId').value;
            if (selectedId === String(u.id_unidad)) {
                resetSelectedUnit();
            } else {
                selectUnit(card, u);
            }
        };

        innerCard.addEventListener('click', handleSelection);
        if (selectBtn) {
            selectBtn.addEventListener('click', handleSelection);
        }
        container.appendChild(card);
    });
}

function formatStatus(status) {
    if (!status) return 'Desconocido';
    const dict = {
        'activa': 'Activa',
        'inactiva': 'Inactiva',
        'en_mantenimiento': 'En Mantenimiento',
        'fuera_servicio': 'Fuera de Mantenimiento'
    };
    return dict[status] || status.toUpperCase();
}

// --- Compatibilidad Refaccion Combo ---
let refaccionSearchTimer = null;
function setupCompatibilidadRefaccionCombo() {
    const input = document.getElementById('c_refaccion_buscar');
    const dd = document.getElementById('c_refaccion_dropdown');
    if (!input || !dd) return;

    input.addEventListener('input', () => {
        document.getElementById('c_id_refaccion').value = '';
        clearTimeout(refaccionSearchTimer);
        const q = input.value.trim();
        if (q === '') {
            hideEl(dd);
            return;
        }
        refaccionSearchTimer = setTimeout(async () => {
            try {
                const response = await API.get(`/refacciones/buscar.php?q=${encodeURIComponent(q)}`);
                renderCompatibilidadRefaccionOptions(Array.isArray(response.data) ? response.data : []);
                showEl(dd);
            } catch {
                renderCompatibilidadRefaccionOptions([]);
                showEl(dd);
            }
        }, 1000); // 1s debounce
    });
}

function renderCompatibilidadRefaccionOptions(list) {
    const dd = document.getElementById('c_refaccion_dropdown');
    dd.innerHTML = '';
    if (!list.length) {
        const empty = document.createElement('div');
        empty.className = 'combo-empty';
        empty.textContent = 'No se encontraron refacciones.';
        dd.appendChild(empty);
        return;
    }
    list.forEach((r) => {
        const id = r.id_refaccion || r.id;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'combo-option';
        btn.innerHTML = `<strong>${escapeHtml(r.numero_parte)}</strong> - ${escapeHtml(r.nombre)}`;
        btn.addEventListener('click', () => {
            document.getElementById('c_id_refaccion').value = String(id);
            document.getElementById('c_refaccion_buscar').value = `${r.numero_parte} - ${r.nombre}`;
            hideEl(dd);
        });
        dd.appendChild(btn);
    });
}

// --- Modals ---
function openAddRefaccionModal() {
    window.selectedAddFotoFile = null;
    updateRefaccionPhotoUI('r', null);

    document.getElementById('addRefaccionForm').reset();
    resetCategoriaCombo();
    categoriasCache = [];
    document.getElementById('addRefaccionModal').classList.add('active');
    ensureCategoriasLoaded().catch(() => {});
}

function closeAddRefaccionModal() {
    window.selectedAddFotoFile = null;
    updateRefaccionPhotoUI('r', null);
    document.getElementById('addRefaccionModal').classList.remove('active');
}

function openEditRefaccionModal(id_refaccion) {
    const r = refaccionesById[id_refaccion];
    if (!r) return;

    const user = Auth.getUser();
    const adminDeleteRefaccionContainer = document.getElementById('adminDeleteRefaccionContainer');
    if (adminDeleteRefaccionContainer) {
        if (user && user.rol === 'administrador_sistema') {
            adminDeleteRefaccionContainer.classList.remove('d-none');
        } else {
            adminDeleteRefaccionContainer.classList.add('d-none');
        }
    }
    
    document.getElementById('editRefaccionForm').reset();
    document.getElementById('edit_r_id_refaccion').value = id_refaccion;
    document.getElementById('edit_r_id_categoria_refaccion').value = r.id_categoria_refaccion || '';
    document.getElementById('edit_r_categoria_buscar').value = r.categoria || '';
    document.getElementById('edit_r_numero_parte').value = r.numero_parte || '';
    document.getElementById('edit_r_nombre').value = r.nombre || '';
    document.getElementById('edit_r_marca').value = r.marca || '';
    document.getElementById('edit_r_numero_interno').value = r.numero_interno || '';
    document.getElementById('edit_r_ubicacion').value = r.ubicacion || '';
    document.getElementById('edit_r_unidad_medida').value = r.unidad_medida || 'pz';
    document.getElementById('edit_r_stock_actual').value = r.stock_actual || 0;
    document.getElementById('edit_r_stock_minimo').value = r.stock_minimo || 1;
    document.getElementById('edit_r_costo_unitario').value = r.costo_unitario || 0;
    document.getElementById('edit_r_descripcion').value = r.descripcion || '';

    // Load existing photo preview safely
    window.selectedEditFotoFile = null;
    if (r.foto) {
        const fotoUrl = typeof getImageUrl === 'function' ? getImageUrl(r.foto) : r.foto;
        updateRefaccionPhotoUI('edit_r', fotoUrl);
    } else {
        updateRefaccionPhotoUI('edit_r', null);
    }
    
    const currentUser = typeof Auth !== 'undefined' && Auth.getUser ? Auth.getUser() : null;
    const isAdmin = currentUser && (currentUser.rol === 'administrador' || currentUser.rol === 'administrador_sistema');
    const deleteWrap = document.getElementById('adminDeleteRefaccionWrap');
    if (deleteWrap) {
        deleteWrap.style.display = isAdmin ? 'block' : 'none';
    }

    document.getElementById('editRefaccionModal').classList.add('active');
    ensureCategoriasLoaded().catch(() => {});
}

function closeEditRefaccionModal() {
    window.selectedEditFotoFile = null;
    updateRefaccionPhotoUI('edit_r', null);
    document.getElementById('editRefaccionModal').classList.remove('active');
}

async function handleEditRefaccion(e) {
    e.preventDefault();
    try {
        UI.showLoading();
        const idCat = document.getElementById('edit_r_id_categoria_refaccion').value;
        const formData = new FormData();
        formData.append('id_refaccion', document.getElementById('edit_r_id_refaccion').value);
        formData.append('id_categoria_refaccion', idCat);
        formData.append('numero_parte', document.getElementById('edit_r_numero_parte').value);
        formData.append('nombre', document.getElementById('edit_r_nombre').value);
        formData.append('marca', document.getElementById('edit_r_marca').value);
        formData.append('numero_interno', document.getElementById('edit_r_numero_interno').value);
        formData.append('ubicacion', document.getElementById('edit_r_ubicacion').value);
        formData.append('stock_actual', parseFloat(document.getElementById('edit_r_stock_actual').value) || 0);
        formData.append('stock_minimo', parseFloat(document.getElementById('edit_r_stock_minimo').value) || 1);
        formData.append('costo_unitario', parseFloat(document.getElementById('edit_r_costo_unitario').value) || 0);
        formData.append('descripcion', document.getElementById('edit_r_descripcion').value);
        formData.append('unidad_medida', document.getElementById('edit_r_unidad_medida').value);

        const editFotoInput = document.getElementById('edit_r_foto');
        if (window.selectedEditFotoFile) {
            formData.append('foto', window.selectedEditFotoFile);
        } else if (editFotoInput && editFotoInput.files && editFotoInput.files[0]) {
            formData.append('foto', editFotoInput.files[0]);
        } else if (window.userRequestedRemoveEditFotoRefaccion === true) {
            formData.append('eliminar_foto', '1');
        }

        const response = await API.post('/refacciones/editar.php', formData);
        if (response && response.success) {
            UI.showToast('Refacción actualizada correctamente', 'success');
            closeEditRefaccionModal();
            window.selectedEditFotoFile = null;
            loadRefacciones();
            if (document.getElementById('tab-unidad').classList.contains('active') && document.getElementById('searchUnidadId').value) {
                searchPorUnidad();
            }

            const fromNotif = new URLSearchParams(window.location.search).get('from_notif');
            if (fromNotif === '1') {
                setTimeout(() => {
                    window.location.href = 'notificaciones.html';
                }, 600);
            }
        }
    } catch (error) {
        // Toast ya mostrado por API
    } finally {
        UI.hideLoading();
    }
}

function openCompatibilidadModal() {
    document.getElementById('compatibilidadForm').reset();
    document.getElementById('c_id_refaccion').value = '';
    document.getElementById('c_id_unidad').value = '';
    
    // Check if we have a unit selected in the tab
    const selectedUnitId = document.getElementById('searchUnidadId').value;
    const selectedUnitText = document.getElementById('searchUnidadTexto').value;
    
    if (selectedUnitId) {
        document.getElementById('c_id_unidad').value = selectedUnitId;
        document.getElementById('c_unidad_readonly').value = selectedUnitText;
    } else {
        UI.showToast('Primero busque y seleccione una unidad en la pestaña.', 'warning');
        return;
    }
    
    document.getElementById('compatibilidadModal').classList.add('active');
}

function closeCompatibilidadModal() {
    document.getElementById('compatibilidadModal').classList.remove('active');
}

function openMovimientoModalFromId(idRefaccion, tipo) {
    const refaccion = refaccionesById[idRefaccion];
    if (!refaccion) {
        UI.showToast('No se encontró la refacción.', 'error');
        return;
    }
    openMovimientoModal(refaccion, tipo);
}

function openMovimientoModal(refaccion, tipo) {
    document.getElementById('movimientoForm').reset();

    document.getElementById('m_id_refaccion').value = refaccion.id_refaccion || refaccion.id;
    document.getElementById('m_tipo').value = tipo;

    document.getElementById('m_ref_label_nombre').textContent = refaccion.nombre || '—';
    document.getElementById('m_ref_parte').textContent = refaccion.numero_parte || '—';

    const title = tipo === 'entrada' ? 'Registrar Entrada' : 'Registrar Salida';
    const btnText = tipo === 'entrada' ? 'Confirmar Entrada' : 'Confirmar Salida';

    document.getElementById('m_title').textContent = title;
    const submitBtn = document.getElementById('m_submit_btn');
    submitBtn.textContent = btnText;
    submitBtn.className = tipo === 'entrada' ? 'btn btn-success w-100' : 'btn btn-danger w-100';

    const groupMotivo = document.getElementById('group_m_motivo');
    const motivoSelect = document.getElementById('m_motivo');
    const cantidadInput = document.getElementById('m_cantidad');
    const stockHint = document.getElementById('m_stock_hint');

    const baseUnit = refaccion.unidad_medida || 'pz';
    const stockBase = Number(refaccion.stock_actual) || 0;
    const unidadSelect = document.getElementById('m_unidad_medida');
    const groupUnidad = document.getElementById('group_m_unidad');
    const unidadHint = document.getElementById('m_unidad_hint');

    if (unidadSelect) {
        unidadSelect.value = baseUnit;
        groupUnidad.style.display = 'block';
        const actualizarUnidadHint = () => {
            const sel = unidadSelect.value;
            if (unidadesCompatiblesWeb(sel, baseUnit)) {
                const factor = unidadFactorWeb(baseUnit, sel);
                const equiv = factor != null ? stockBase * factor : stockBase;
                const txtStock = `Stock disponible: <strong>${formatCantidad(equiv)} ${escapeHtml(sel)}</strong>`;
                if (factor != null && factor !== 1) {
                    unidadHint.innerHTML = `1 ${escapeHtml(baseUnit)} = ${formatCantidad(factor)} ${escapeHtml(sel)} · ${txtStock}`;
                } else {
                    unidadHint.innerHTML = `Unidad base de la refacción: <strong>${escapeHtml(baseUnit)}</strong> · ${txtStock}`;
                }
                if (tipo === 'salida' && Number.isFinite(equiv) && equiv >= 0) {
                    cantidadInput.max = equiv;
                }
            } else {
                unidadHint.innerHTML = `La unidad <strong>${escapeHtml(sel)}</strong> no es compatible con ${escapeHtml(baseUnit)} (solo L ↔ ml y kg ↔ g).`;
                if (tipo === 'salida') cantidadInput.max = 0;
            }
        };
        actualizarUnidadHint();
        unidadSelect.onchange = actualizarUnidadHint;
    }

    if (tipo === 'salida') {
        groupMotivo.style.display = 'block';
        motivoSelect.required = true;
        if (!unidadSelect) cantidadInput.max = stockBase;
        stockHint.innerHTML = `Stock disponible: <strong>${formatCantidad(stockBase)} ${escapeHtml(baseUnit)}</strong>`;
        stockHint.style.display = 'block';
    } else {
        groupMotivo.style.display = 'none';
        motivoSelect.required = false;
        cantidadInput.removeAttribute('max');
        stockHint.style.display = 'none';
    }

    document.getElementById('movimientoModal').classList.add('active');
}

function closeMovimientoModal() {
    document.getElementById('movimientoModal').classList.remove('active');
}

async function openDetailModal(id_refaccion) {
    try {
        UI.showLoading();
        const response = await API.get(`/refacciones/detalle.php?id=${id_refaccion}`);
        if (response && response.data) {
            const bundle = response.data;
            const r = bundle.refaccion || bundle;
            const movs = bundle.ultimos_movimientos || [];
            const stockInfo = getStockInfo(r.stock_actual, r.stock_minimo);

            const selectedUnitId = document.getElementById('searchUnidadId')?.value;
            const isUnidadTab = document.getElementById('tab-unidad')?.classList.contains('active');
            let desvincularBtnHtml = '';
            if (isUnidadTab && selectedUnitId) {
                desvincularBtnHtml = `
                    <div class="mt-2 mb-3">
                        <button type="button" class="btn btn-danger w-100 fw-semibold" onclick="desvincularUnidad(${Number(r.id_refaccion)}, ${Number(selectedUnitId)})">
                            <i class="bi bi-trash me-2"></i>Desvincular de esta Unidad
                        </button>
                    </div>
                `;
            }

            const fotoUrl = r.foto ? getImageUrl(r.foto) : null;
            const fotoHtml = fotoUrl 
                ? `<div class="text-center mb-4"><img src="${escapeHtml(fotoUrl)}" alt="${escapeHtml(r.nombre)}" class="rounded-3 border object-fit-cover shadow-sm" style="height:150px; width:150px;"></div>`
                : '';

            const currentUser = typeof Auth !== 'undefined' && Auth.getUser ? Auth.getUser() : null;
            const isAdmin = currentUser && (currentUser.rol === 'administrador' || currentUser.rol === 'administrador_sistema');
            let adminDeleteDetailHtml = '';
            if (isAdmin) {
                adminDeleteDetailHtml = `
                    <div class="mb-3">
                        <button type="button" class="btn btn-outline-danger w-100 fw-semibold" onclick="closeDetailModal(); document.getElementById('edit_r_id_refaccion').value=${JSON.stringify(String(r.id_refaccion)).replace(/"/g, '&quot;')}; promptAdminDeleteRefaccion();">
                            <i class="bi bi-trash me-2"></i>Eliminar Refacción del Catálogo
                        </button>
                    </div>
                `;
            }

            const content = document.getElementById('detailContent');
            content.innerHTML = `
                ${fotoHtml}
                <div class="mb-3 d-flex justify-content-between align-items-start">
                    <div>
                        <h3 style="margin:0; color: var(--color-primary);">${escapeHtml(r.numero_parte)}</h3>
                        <p style="margin:0;" class="text-secondary">${escapeHtml(r.nombre)}</p>
                        <p style="margin:0.35rem 0 0; font-size:0.9rem;" class="text-secondary">Categoría: <strong>${escapeHtml(r.categoria || '—')}</strong></p>
                    </div>
                    <span class="badge ${stockInfo.badgeClass}">${stockInfo.badgeText}</span>
                </div>
                
                <div class="d-flex gap-2 mb-3">
                    <button type="button" class="btn btn-outline" style="flex: 1; border-color: var(--success-color); color: var(--success-color);" onclick="closeDetailModal(); openMovimientoModalFromId(${Number(r.id_refaccion)}, 'entrada')">
                        <span style="font-size: 1.2rem; margin-right: 0.3rem;">+</span> Entrada
                    </button>
                    <button type="button" class="btn btn-outline" style="flex: 1; border-color: var(--danger-color); color: var(--danger-color);" onclick="closeDetailModal(); openMovimientoModalFromId(${Number(r.id_refaccion)}, 'salida')">
                        <span style="font-size: 1.2rem; margin-right: 0.3rem;">-</span> Salida
                    </button>
                </div>
                <div class="d-flex gap-2 mb-3">
                    <button type="button" class="btn btn-outline-secondary w-50 fw-semibold" onclick="closeDetailModal(); openDuplicarRefaccionModal(${JSON.stringify(r).replace(/"/g, '&quot;')})">
                        <i class="bi bi-files me-1"></i>Duplicar
                    </button>
                    <button type="button" class="btn btn-primary w-50 fw-semibold" onclick="closeDetailModal(); openEditRefaccionModal(${Number(r.id_refaccion)})">
                        <i class="bi bi-pencil-square me-1"></i>Editar
                    </button>
                </div>
                ${adminDeleteDetailHtml}
                ${desvincularBtnHtml}

                <div class="row g-3 mb-4">
                    <div class="col-6">
                        <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.7rem;">Stock Actual</div>
                        <div class="text-dark fs-5 fw-bold">${escapeHtml(String(r.stock_actual))} <span class="fs-6 fw-normal text-muted">${escapeHtml(r.unidad_medida || 'pz')}</span></div>
                    </div>
                    <div class="col-6">
                        <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.7rem;">Stock Mínimo</div>
                        <div class="text-dark fs-5">${escapeHtml(String(r.stock_minimo))} <span class="fs-6 text-muted">${escapeHtml(r.unidad_medida || 'pz')}</span></div>
                    </div>
                    <div class="col-6">
                        <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.7rem;">Costo Unitario</div>
                        <div class="text-primary fs-5 fw-bold">${formatMoneyEs(r.costo_unitario)}</div>
                    </div>
                    <div class="col-6">
                        <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.7rem;">Marca</div>
                        <div class="text-dark">${escapeHtml(r.marca || '-')}</div>
                    </div>
                    <div class="col-6">
                        <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.7rem;">Número Interno</div>
                        <div class="text-dark">${escapeHtml(r.numero_interno || '-')}</div>
                    </div>
                    <div class="col-6">
                        <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.7rem;">Ubicación</div>
                        <div class="text-dark">${escapeHtml(r.ubicacion || '-')}</div>
                    </div>
                    <div class="col-6">
                        <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.7rem;">Estado</div>
                        <div class="text-dark text-capitalize">${escapeHtml(r.estado || '-')}</div>
                    </div>
                </div>
                <hr style="border: 0; border-top: 1px solid var(--tc-border); margin: 1rem 0;">
                <div class="mb-4">
                    <div class="small text-muted text-uppercase fw-bold mb-1" style="font-size: 0.7rem;">Descripción</div>
                    <div class="text-dark">${escapeHtml(r.descripcion || '-')}</div>
                </div>
                
                <div class="mt-4">
                    <button type="button" class="btn btn-outline w-100" onclick="toggleHistory()" style="font-weight: 600; background: var(--surface-color);">📜 Ver Historial de Movimientos</button>
                </div>
                
                <div id="historyContainer" style="display: none; margin-top: 1rem; overflow-x: auto;">
                    <table class="table" style="width: 100%; min-width: 600px; font-size: 0.85rem;">
                        <thead>
                            <tr>
                                <th>Fecha</th>
                                <th>Tipo</th>
                                <th>Cant.</th>
                                <th>Usuario</th>
                                <th>Destino / Razón</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${renderHistoryTableRows(movs, r.unidad_medida)}
                        </tbody>
                    </table>
                </div>
            `;
            document.getElementById('detailModal').classList.add('active');
        }
    } catch (error) {
        /* API muestra toast */
    } finally {
        UI.hideLoading();
    }
}

function renderHistoryTableRows(movs, baseUnit) {
    if (!movs || movs.length === 0) {
        return '<tr><td colspan="5" class="text-center text-secondary">No hay movimientos registrados.</td></tr>';
    }
    return movs.map(m => {
        const fecha = formatApiDateTime(m.fecha_movimiento);
        const tipoBadge = m.tipo_movimiento === 'entrada' 
            ? '<span class="badge badge-stock-normal">Entrada</span>'
            : (m.tipo_movimiento === 'salida' 
                ? '<span class="badge badge-stock-agotado">Salida</span>'
                : '<span class="badge badge-stock-bajo">Ajuste</span>');
        
        const destinoReason = m.tipo_movimiento === 'salida' 
            ? `Razón: <strong>${escapeHtml(m.motivo || 'No especificada')}</strong>${m.nombre_unidad ? `<br><small class="text-secondary">Unidad: ${escapeHtml(m.nombre_unidad)}</small>` : ''}${m.observaciones ? `<br><span class="text-secondary" style="font-size:0.8rem;">Obs: ${escapeHtml(m.observaciones)}</span>` : ''}`
            : escapeHtml(m.observaciones || m.motivo || '-');

        const cantOriginal = m.cantidad_original != null ? parseFloat(m.cantidad_original) : null;
        const movUnit = m.unidad_original || baseUnit || 'pz';
        let cantidadHtml = `${formatCantidad(cantOriginal != null ? cantOriginal : m.cantidad)} ${escapeHtml(movUnit)}`;
        if (cantOriginal != null && movUnit && String(movUnit).toLowerCase() !== String(baseUnit || 'pz').toLowerCase()) {
            const amountBase = m.cantidad != null ? parseFloat(m.cantidad) : null;
            if (amountBase != null && Math.abs(amountBase - cantOriginal) > 0.000001) {
                cantidadHtml += ` <small class="text-muted">(${formatCantidad(amountBase)} ${escapeHtml(baseUnit || 'pz')})</small>`;
            }
        }

        return `
            <tr>
                <td style="white-space: nowrap;">${fecha}</td>
                <td>${tipoBadge}</td>
                <td style="font-weight: bold;">${cantidadHtml}</td>
                <td>${escapeHtml(m.usuario_nombre || 'Desconocido')}</td>
                <td>${destinoReason}</td>
            </tr>
        `;
    }).join('');
}

function formatApiDateTime(value) {
    if (!value) return '-';
    const [datePart, timePart = ''] = String(value).split(' ');
    const [year, month, day] = datePart.split('-');
    if (!year || !month || !day) return String(value);
    const shortTime = timePart ? ` ${timePart.slice(0, 5)}` : '';
    return `${day}/${month}/${year}${shortTime}`;
}

function toggleHistory() {
    const el = document.getElementById('historyContainer');
    if (el) {
        el.style.display = el.style.display === 'none' ? 'block' : 'none';
    }
}

function closeDetailModal() {
    document.getElementById('detailModal').classList.remove('active');
}

function formatMoneyEs(val) {
    const n = parseFloat(val);
    return Number.isFinite(n) ? `$${n.toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}` : '$0.00';
}

function escapeHtml(s) {
    if (s == null) return '';
    const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
    return String(s).replace(/[&<>"']/g, (ch) => map[ch]);
}

// --- API Calls & Renders ---
async function loadRefacciones() {
    try {
        UI.showLoading();
        const q = document.getElementById('searchInput') ? document.getElementById('searchInput').value.trim() : '';
        const stock = window.currentStockFiltro || 'todas';
        const categoria = window.currentCategoriaFiltro || 'todas';
        
        const response = await API.get(`/refacciones/listar.php?stock=${encodeURIComponent(stock)}&id_categoria_refaccion=${encodeURIComponent(categoria)}&q=${encodeURIComponent(q)}`, { requestId: 'refacciones_list' });
        if (response && response.data) {
            const rawData = response.data;
            const items = Array.isArray(rawData) ? rawData : (rawData.items || rawData.refacciones || []);
            renderRefacciones(items, 'refaccionesList');
        } else {
            renderRefacciones([], 'refaccionesList');
        }
    } catch (error) {
        renderRefacciones([], 'refaccionesList');
    } finally {
        UI.hideLoading();
    }
}

async function searchRefacciones(query) {
    // Deprecated. Handled natively inside loadRefacciones via GET params
}

async function searchPorUnidad() {
    const id_unidad = document.getElementById('searchUnidadId').value;
    if (!id_unidad) return;
    
    try {
        UI.showLoading();
        const response = await API.get(`/refacciones/por_unidad.php?id_unidad=${encodeURIComponent(id_unidad)}`);
        if (response && response.data) {
            renderRefacciones(response.data, 'refaccionesUnidadList');
            document.getElementById('compatibleRefaccionesHeader').style.display = 'block';
            if (response.data.length === 0) {
                document.getElementById('refaccionesUnidadList').innerHTML = '<div class="col-12"><div class="card border-0 bg-light rounded-4 p-5 text-center text-secondary w-100"><i class="bi bi-box-seam display-1 opacity-25 mb-3"></i><h4 class="fw-bold">No se encontraron refacciones</h4><p class="mb-0">Esta unidad no tiene refacciones compatibles registradas.</p></div></div>';
            }
        }
    } catch (error) {
        /* */
    } finally {
        UI.hideLoading();
    }
}

function getStockInfo(actual, minimo) {
    const act = parseFloat(actual);
    const min = parseFloat(minimo);
    const a = Number.isFinite(act) ? act : 0;
    const m = Number.isFinite(min) ? min : 0;

    if (a <= 0) {
        return {
            badgeClass: 'badge-stock-agotado',
            pillClass: 'stock-pill--out',
            badgeText: 'Sin stock',
        };
    }
    if (a <= m) {
        return {
            badgeClass: 'badge-stock-bajo',
            pillClass: 'stock-pill--low',
            badgeText: 'Stock bajo',
        };
    }
    return {
        badgeClass: 'badge-stock-normal',
        pillClass: 'stock-pill--ok',
        badgeText: 'Stock normal',
    };
}

// Unidades de medida canónicas del módulo Refacciones (espejo del backend).
function formatCantidad(n) {
    const v = Number(n);
    if (!Number.isFinite(v)) return '0';
    const r = Math.round(v * 100) / 100;
    return String(r).replace(/(\.\d*?[1-9])0+$/, '$1').replace(/\.0+$/, '');
}

function unidadesCompatiblesWeb(a, b) {
    if (!a || !b) return true;
    if (a === b) return true;
    const vol = ['ml', 'L'];
    const peso = ['g', 'kg'];
    if (vol.indexOf(a) !== -1 && vol.indexOf(b) !== -1) return true;
    if (peso.indexOf(a) !== -1 && peso.indexOf(b) !== -1) return true;
    return false;
}

// Factor de conversión base -> destino (mismo criterio que getUnitConversionFactor del backend).
function unidadFactorWeb(fromBase, toDest) {
    if (fromBase === toDest) return 1;
    if (fromBase === 'L' && toDest === 'ml') return 1000;
    if (fromBase === 'ml' && toDest === 'L') return 0.001;
    if (fromBase === 'kg' && toDest === 'g') return 1000;
    if (fromBase === 'g' && toDest === 'kg') return 0.001;
    return null;
}

function renderRefacciones(refacciones, containerId) {
    const container = document.getElementById(containerId);
    container.innerHTML = '';
    
    // Update counter if we are rendering the main list
    if (containerId === 'refaccionesList') {
        const counter = document.getElementById('contadorRefacciones');
        if (counter) counter.textContent = refacciones ? refacciones.length : 0;
    }

    if (!refacciones || refacciones.length === 0) {
        container.innerHTML =
            '<div class="col-12"><div class="card border-0 bg-light rounded-4 p-5 text-center text-secondary w-100"><i class="bi bi-box-seam display-1 opacity-25 mb-3"></i><h4 class="fw-bold">No se encontraron refacciones</h4><p class="mb-0">Intenta con otro criterio.</p></div></div>';
        return;
    }

    let html = '';
    refacciones.forEach((r) => {
        const id_r = r.id_refaccion || r.id;
        if (id_r) refaccionesById[id_r] = r;

        const stockInfo = getStockInfo(r.stock_actual, r.stock_minimo);
        const cat = r.categoria != null && String(r.categoria).trim() !== '' ? escapeHtml(r.categoria) : '—';

        const fotoUrl = r.foto ? getImageUrl(r.foto) : null;
        const imgHtml = fotoUrl 
            ? `<div class="rounded-3 mb-3 border overflow-hidden" style="height: 160px;"><img src="${escapeHtml(fotoUrl)}" alt="${escapeHtml(r.nombre)}" style="width: 100%; height: 100%; object-fit: cover;"></div>`
            : `<div class="rounded-3 mb-3 bg-light d-flex align-items-center justify-content-center text-muted border" style="height: 160px;"><i class="bi bi-box-seam fs-1 opacity-25"></i></div>`;

        html += `
        <div class="col-md-6 col-lg-4">
            <div class="card module-card h-100 border shadow-sm position-relative" style="cursor: pointer;" onclick="openDetailModal(${Number(id_r)})">
                <!-- Botón de Acciones Único (Esquina Superior Derecha) -->
                <div class="position-absolute top-0 end-0 m-2" style="z-index: 10;">
                    <div class="dropdown">
                        <button type="button" class="btn btn-sm btn-light rounded-circle shadow-sm border p-0 d-flex align-items-center justify-content-center" style="width: 32px; height: 32px;" data-bs-toggle="dropdown" aria-expanded="false" onclick="event.stopPropagation();" title="Acciones">
                            <i class="bi bi-three-dots-vertical fs-6 text-dark"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                            <li>
                                <a class="dropdown-item py-2" href="#" onclick="event.stopPropagation(); openDetailModal(${Number(id_r)}); return false;">
                                    <i class="bi bi-eye me-2 text-primary"></i>Ver detalle
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item py-2" href="#" onclick='event.stopPropagation(); openDuplicarRefaccionModal(${JSON.stringify(r).replace(/"/g, "&quot;")}); return false;'>
                                    <i class="bi bi-files me-2 text-secondary"></i>Duplicar
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item py-2" href="#" onclick="event.stopPropagation(); openEditRefaccionModal(${Number(id_r)}); return false;">
                                    <i class="bi bi-pencil-square me-2 text-success"></i>Editar
                                </a>
                            </li>
                        </ul>
                    </div>
                </div>

                <div class="card-body p-3 d-flex flex-column">
                    ${imgHtml}
                    
                    <div class="d-flex justify-content-between align-items-start mb-3 pe-4">
                        <div style="flex: 1; min-width: 0; padding-right: 10px;">
                            <h3 class="card-title m-0 fs-5 fw-bold text-dark text-truncate" title="${escapeHtml(r.numero_parte)}">${escapeHtml(r.numero_parte)}</h3>
                            <p class="text-secondary small m-0 text-truncate" title="${escapeHtml(r.nombre)}">${escapeHtml(r.nombre)}</p>
                        </div>
                        <span class="badge ${stockInfo.badgeClass} shadow-sm px-2 py-1" style="font-size: 0.65rem; text-transform: uppercase;">${stockInfo.badgeText}</span>
                    </div>

                    <div class="row g-2 mb-3 flex-grow-1">
                        <div class="col-12">
                            <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.65rem;">Categoría</div>
                            <div class="text-dark fw-semibold text-truncate" title="${cat}">${cat}</div>
                        </div>
                        <div class="col-6">
                            <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.65rem;">Stock</div>
                            <div class="text-dark fw-semibold">${escapeHtml(String(r.stock_actual))} <span class="text-muted fw-normal small">${escapeHtml(r.unidad_medida || 'pz')} / min: ${escapeHtml(String(r.stock_minimo))}</span></div>
                        </div>
                        <div class="col-6">
                            <div class="small text-muted text-uppercase fw-bold mb-0" style="font-size: 0.65rem;">Costo</div>
                            <div class="text-primary fw-bold">${formatMoneyEs(r.costo_unitario)}</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>`;
    });
    container.innerHTML = html;
}

function reloadInventarioActual() {
    if (document.getElementById('tab-inventario').classList.contains('active')) {
        const search = document.getElementById('searchInput').value.trim();
        if (search) searchRefacciones(search);
        else loadRefacciones();
    } else {
        const idUnidad = document.getElementById('searchUnidadId').value;
        if (idUnidad) searchPorUnidad();
    }
}

// --- Forms ---
async function handleAddRefaccion(e) {
    e.preventDefault();

    const numeroParte = document.getElementById('r_numero_parte').value.trim();
    const nombre = document.getElementById('r_nombre').value.trim();
    const idCat = document.getElementById('r_id_categoria_refaccion').value.trim();
    const stockActual = parseFloat(document.getElementById('r_stock_actual').value);
    const stockMinimo = parseFloat(document.getElementById('r_stock_minimo').value);

    if (!numeroParte) {
        UI.showToast('El número de parte es obligatorio.', 'warning');
        return;
    }
    if (!nombre) {
        UI.showToast('El nombre es obligatorio.', 'warning');
        return;
    }
    if (!idCat) {
        UI.showToast('Selecciona una categoría.', 'warning');
        return;
    }
    if (!Number.isFinite(stockActual) || stockActual < 0) {
        UI.showToast('El stock actual es obligatorio y no puede ser negativo.', 'warning');
        return;
    }
    if (!Number.isFinite(stockMinimo) || stockMinimo < 0) {
        UI.showToast('El stock mínimo es obligatorio y no puede ser negativo.', 'warning');
        return;
    }

    const formData = new FormData();
    formData.append('id_categoria_refaccion', idCat);
    formData.append('nombre', nombre);
    formData.append('numero_parte', numeroParte);
    formData.append('marca', document.getElementById('r_marca').value.trim());
    formData.append('numero_interno', document.getElementById('r_numero_interno').value.trim());
    formData.append('descripcion', document.getElementById('r_descripcion').value.trim());
    formData.append('ubicacion', document.getElementById('r_ubicacion').value.trim());
    formData.append('stock_actual', stockActual);
    formData.append('stock_minimo', stockMinimo);
    formData.append('costo_unitario', parseFloat(document.getElementById('r_costo_unitario').value) || 0);
    formData.append('estado', 'activa');
    formData.append('unidad_medida', document.getElementById('r_unidad_medida').value);

    const addFotoInput = document.getElementById('r_foto');
    if (window.selectedAddFotoFile) {
        formData.append('foto', window.selectedAddFotoFile);
    } else if (addFotoInput && addFotoInput.files && addFotoInput.files[0]) {
        formData.append('foto', addFotoInput.files[0]);
    }

    try {
        UI.showLoading();
        const response = await API.post('/refacciones/crear.php', formData);
        if (response && response.success) {
            UI.showToast('Refacción registrada con éxito.', 'success');
            closeAddRefaccionModal();
            document.getElementById('addRefaccionForm').reset();
            resetCategoriaCombo();
            window.selectedAddFotoFile = null;
            const addFotoPreview = document.getElementById('r_foto_preview');
            if (addFotoPreview) addFotoPreview.classList.add('d-none');
            loadRefacciones();
        }
    } catch (error) {
        /* */
    } finally {
        UI.hideLoading();
    }
}

async function handleMovimiento(e) {
    e.preventDefault();
    const tipo = document.getElementById('m_tipo').value;
    const cantidad = parseFloat(document.getElementById('m_cantidad').value);

    if (!Number.isFinite(cantidad) || cantidad <= 0) {
        UI.showToast('Indica una cantidad válida (mínimo 1).', 'warning');
        return;
    }

    const payload = {
        id_refaccion: document.getElementById('m_id_refaccion').value,
        tipo_movimiento: tipo,
        cantidad,
        unidad_medida: document.getElementById('m_unidad_medida').value || 'pz',
        observaciones: document.getElementById('m_observaciones').value.trim() || null,
    };

    if (tipo === 'salida') {
        const motivo = document.getElementById('m_motivo').value;
        if (!motivo) {
            UI.showToast('Seleccione la razón de salida.', 'warning');
            return;
        }
        payload.motivo = motivo;
    }

    try {
        UI.showLoading();
        const response = await API.post('/refacciones/movimiento.php', payload);
        if (response && response.success) {
            UI.showToast(
                tipo === 'entrada' ? 'Entrada registrada correctamente.' : 'Salida registrada correctamente.',
                'success'
            );
            closeMovimientoModal();
            document.getElementById('movimientoForm').reset();
            reloadInventarioActual();
        }
    } catch (error) {
        /* */
    } finally {
        UI.hideLoading();
    }
}

async function handleCompatibilidad(e) {
    e.preventDefault();
    const payload = {
        id_unidad: document.getElementById('c_id_unidad').value,
        id_refaccion: document.getElementById('c_id_refaccion').value,
        observaciones: document.getElementById('c_observaciones').value,
    };
    try {
        UI.showLoading();
        const response = await API.post('/refacciones/compatibilidad.php', payload);
        if (response && response.success) {
            UI.showToast('Compatibilidad registrada exitosamente', 'success');
            closeCompatibilidadModal();

            if (document.getElementById('searchUnidadId').value === payload.id_unidad) {
                searchPorUnidad();
            }
        }
    } catch (error) {
        /* */
    } finally {
        UI.hideLoading();
    }
}

async function desvincularUnidad(idRefaccion, idUnidad) {
    try {
        UI.showLoading();
        const response = await API.post('/refacciones/desvincular.php', {
            id_unidad: parseInt(idUnidad, 10),
            id_refaccion: parseInt(idRefaccion, 10)
        });
        if (response && response.success) {
            UI.showToast('Unidad desvinculada exitosamente.', 'success');
            closeDetailModal();
            searchPorUnidad();
        }
    } catch (error) {
        /* */
    } finally {
        UI.hideLoading();
    }
}

function promptAdminDeleteRefaccion() {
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
    const idRefaccion = document.getElementById('edit_r_id_refaccion').value;
    if (!idRefaccion) return;
    
    const confirmBtn = document.getElementById('adminDeleteConfirmBtn');
    if (confirmBtn) confirmBtn.disabled = true;
    
    try {
        const res = await API.post('/refacciones/eliminar.php', { id_refaccion: idRefaccion });
        if (res && res.success) {
            UI.showToast('Refacción eliminada correctamente.', 'success');
            closeAdminDeleteModal();
            closeEditRefaccionModal();
            if (typeof loadRefacciones === 'function') {
                loadRefacciones();
            }
        } else {
            UI.showToast(res.message || 'Error al eliminar la refacción.', 'danger');
            if (confirmBtn) confirmBtn.disabled = false;
        }
    } catch (err) {
        UI.showToast('Error de red al intentar eliminar la refacción.', 'danger');
        if (confirmBtn) confirmBtn.disabled = false;
    }
}

function openDuplicarRefaccionModal(refaccion) {
    if (!refaccion || !(refaccion.id_refaccion || refaccion.id)) {
        UI.showToast('Error al identificar la refacción para duplicar.', 'error');
        return;
    }
    const id = refaccion.id_refaccion || refaccion.id;
    window.duplicarRefaccionTarget = refaccion;

    document.getElementById('duplicar_r_id_refaccion').value = id;
    document.getElementById('duplicar_r_nombre_preview').textContent = refaccion.nombre || 'Refacción';
    document.getElementById('duplicar_r_detalles_preview').textContent = `No. Parte: ${refaccion.numero_parte || 'S/N'} | Marca: ${refaccion.marca || '-'} | Categoría: ${refaccion.categoria || 'Sin Categoría'}`;
    document.getElementById('duplicar_r_cantidad').value = 1;

    document.getElementById('duplicarRefaccionModal').classList.add('active');
}

function closeDuplicarRefaccionModal() {
    const modal = document.getElementById('duplicarRefaccionModal');
    if (modal) modal.classList.remove('active');
}

async function handleDuplicarRefaccionSubmit() {
    const id_refaccion = parseInt(document.getElementById('duplicar_r_id_refaccion').value, 10);
    const cantidad = parseInt(document.getElementById('duplicar_r_cantidad').value, 10);

    if (!id_refaccion || id_refaccion <= 0) {
        UI.showToast('Refacción original no válida.', 'error');
        return;
    }

    if (!cantidad || cantidad <= 0 || cantidad > 20) {
        UI.showToast('La cantidad debe ser un número entre 1 y 20.', 'error');
        return;
    }

    const btnConfirmar = document.getElementById('btnConfirmarDuplicarRefaccion');
    if (btnConfirmar) btnConfirmar.disabled = true;

    try {
        UI.showLoading();
        const response = await API.post('/refacciones/duplicar.php', {
            id_refaccion: id_refaccion,
            cantidad: cantidad
        });

        if (response && response.success) {
            UI.showToast(response.message || `Se crearon ${cantidad} refacción(es) correctamente con stock inicial de 1.`, 'success');
            closeDuplicarRefaccionModal();
            closeDetailModal();
            loadRefacciones();
        }
    } catch (error) {
        UI.showToast(error?.message || 'Error al duplicar la refacción. Intente de nuevo.', 'error');
    } finally {
        if (btnConfirmar) btnConfirmar.disabled = false;
        UI.hideLoading();
    }
}
