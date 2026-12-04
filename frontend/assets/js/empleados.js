/**
 * empleados.js — Módulo de Empleados SIGMURH
 * Sprint 13 — Frontend Web Only
 *
 * Endpoints consumidos (existentes, sin modificar):
 *   GET  /empleados/listar.php
 *   POST /empleados/crear.php
 *   POST /empleados/editar.php
 *   POST /empleados/eliminar.php
 *   GET  /herramientas_asignadas/listar.php?id_empleado=X
 *   GET  /prestamos/historial_empleado.php?id_empleado=X
 */

const EmpModule = (() => {
    // ── Estado interno ─────────────────────────────────────────────────
    let _allEmpleados   = [];   // datos crudos de la API (fuente de verdad)
    let _filtrados      = [];   // resultado tras aplicar búsqueda + filtros
    let _paginaActual   = 1;
    const _porPagina    = 12;
    let _vista          = 'cards';   // 'cards' | 'tabla'
    let _empleadoActual = null;      // empleado abierto en el panel perfil
    let _idEliminar     = null;      // id en espera de confirmación
    let _selectedFotoFile = null;    // Archivo de foto seleccionado/recortado
    let _removeFotoSelected = false;// Flag para eliminar foto en edición
    let _selectedUnidades = [];      // Unidades seleccionadas en modal
    let _selectedHerramientas = [];  // Herramientas seleccionadas en modal

    function _canManageEmployees() {
        if (typeof Auth === 'undefined' || !Auth.getUser) return true;
        const user = Auth.getUser();
        if (!user || !user.rol) return true;
        return ['administrador', 'administrador_sistema', 'mecanico'].includes(user.rol);
    }

    function _canDeleteEmployees() {
        if (typeof Auth === 'undefined' || !Auth.getUser) return false;
        const user = Auth.getUser();
        if (!user || !user.rol) return false;
        return user.rol === 'administrador_sistema';
    }

    function _canUnassignTools() {
        if (typeof Auth === 'undefined' || !Auth.getUser) return false;
        const user = Auth.getUser();
        if (!user || !user.rol) return false;
        return ['administrador', 'administrador_sistema'].includes(user.rol);
    }

    // ── Inicialización ─────────────────────────────────────────────────
    function init() {
        _bindEvents();
        if (!_canManageEmployees()) {
            const btnNuevo = document.querySelector('button[onclick*="abrirModalCrear"]');
            if (btnNuevo) btnNuevo.classList.add('d-none');
        }
        cargarEmpleados();
    }

    function updateFotoUI(fileOrUrl) {
        const imgEl = document.getElementById('fe_foto_preview_img');
        const containerEl = document.getElementById('fe_foto_preview_container');
        const placeholderEl = document.getElementById('fe_foto_preview_placeholder');

        if (!imgEl || !containerEl || !placeholderEl) return;

        if (fileOrUrl) {
            if (typeof fileOrUrl === 'string') {
                const photoUrl = typeof getImageUrl === 'function' ? getImageUrl(fileOrUrl) : fileOrUrl;
                imgEl.src = photoUrl;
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

    function _bindEvents() {
        // Búsqueda en tiempo real (debounce 300ms)
        const searchInput = document.getElementById('searchInput');
        let debounceTimer;
        searchInput.addEventListener('input', () => {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(() => {
                _paginaActual = 1;
                _aplicarFiltros();
            }, 300);
        });

        // Filtro de estado
        document.getElementById('filtroEstado').addEventListener('change', () => {
            _paginaActual = 1;
            _aplicarFiltros();
        });

        // Toggle panel filtros
        document.getElementById('toggleFiltersBtn').addEventListener('click', () => {
            const panel = document.getElementById('filtrosPanel');
            panel.classList.toggle('d-none');
        });

        // Formulario de crear/editar
        document.getElementById('formEmpleado').addEventListener('submit', async (e) => {
            e.preventDefault();
            await _guardarEmpleado();
        });

        // Confirmación de eliminación — activar botón solo con "ELIMINAR"
        document.getElementById('inputConfirmEliminar').addEventListener('input', function () {
            document.getElementById('btnConfirmEliminar').disabled = (this.value.trim() !== 'ELIMINAR');
        });

        // Selección de foto (Cámara / Galería / Quitar)
        const btnCamera = document.getElementById('btn_fe_foto_camera');
        const btnGallery = document.getElementById('btn_fe_foto_gallery');
        const btnRemove = document.getElementById('btn_fe_foto_remove');

        const handlePhotoChoice = async (action) => {
            try {
                if (typeof ImageManager === 'undefined') {
                    if (typeof UI !== 'undefined') UI.showToast('El módulo ImageManager no está disponible.', 'error');
                    return;
                }
                const croppedFile = action === 'camera' 
                    ? await ImageManager.takePhoto() 
                    : await ImageManager.selectFromGallery();
                _selectedFotoFile = croppedFile;
                _removeFotoSelected = false;
                updateFotoUI(croppedFile);
            } catch (err) {
                console.warn(err);
            }
        };

        if (btnCamera) btnCamera.addEventListener('click', () => handlePhotoChoice('camera'));
        if (btnGallery) btnGallery.addEventListener('click', () => handlePhotoChoice('gallery'));
        if (btnRemove) btnRemove.addEventListener('click', () => {
            _selectedFotoFile = null;
            _removeFotoSelected = true;
            updateFotoUI(null);
        });

        // Buscador de Unidades en modal
        const inputBuscUnidad = document.getElementById('fe_buscar_unidad');
        const resUnidadesContainer = document.getElementById('fe_unidades_results');
        let timerBuscUnidad;

        if (inputBuscUnidad && resUnidadesContainer) {
            inputBuscUnidad.addEventListener('input', () => {
                clearTimeout(timerBuscUnidad);
                const q = inputBuscUnidad.value.trim();
                if (!q) {
                    resUnidadesContainer.classList.add('d-none');
                    resUnidadesContainer.innerHTML = '';
                    return;
                }
                timerBuscUnidad = setTimeout(async () => {
                    try {
                        const res = await API.get(`/unidades/listar.php?limit=20&q=${encodeURIComponent(q)}`);
                        const items = res && res.data ? res.data : [];
                        if (!items.length) {
                            resUnidadesContainer.innerHTML = `<div class="list-group-item small text-muted">No se encontraron unidades</div>`;
                        } else {
                            resUnidadesContainer.innerHTML = items.map(u => `
                                <button type="button" class="list-group-item list-group-item-action d-flex align-items-center justify-content-between py-2"
                                        onclick="EmpModule.agregarUnidadSeleccionada(${JSON.stringify(u).replace(/"/g, '&quot;')})">
                                    <div>
                                        <div class="fw-bold small">${_esc(u.nombre_unidad)}</div>
                                        <div class="text-muted" style="font-size:0.7rem;">Eco: ${_esc(u.numero_economico || 'N/A')} | Placas: ${_esc(u.placas || 'N/A')}</div>
                                    </div>
                                    <i class="bi bi-plus-lg text-primary"></i>
                                </button>
                            `).join('');
                        }
                        resUnidadesContainer.classList.remove('d-none');
                    } catch (e) {
                        resUnidadesContainer.classList.add('d-none');
                    }
                }, 250);
            });

            document.addEventListener('click', (e) => {
                if (!inputBuscUnidad.contains(e.target) && !resUnidadesContainer.contains(e.target)) {
                    resUnidadesContainer.classList.add('d-none');
                }
            });
        }

        // Buscador de Herramientas en modal
        const inputBuscHerr = document.getElementById('fe_buscar_herramienta');
        const resHerrContainer = document.getElementById('fe_herramientas_results');
        let timerBuscHerr;

        if (inputBuscHerr && resHerrContainer) {
            inputBuscHerr.addEventListener('input', () => {
                clearTimeout(timerBuscHerr);
                const q = inputBuscHerr.value.trim();
                if (!q) {
                    resHerrContainer.classList.add('d-none');
                    resHerrContainer.innerHTML = '';
                    return;
                }
                timerBuscHerr = setTimeout(async () => {
                    try {
                        const res = await API.get(`/herramientas/buscar.php?q=${encodeURIComponent(q)}`);
                        const items = res && res.data ? res.data : [];
                        if (!items.length) {
                            resHerrContainer.innerHTML = `<div class="list-group-item small text-muted">No se encontraron herramientas</div>`;
                        } else {
                            resHerrContainer.innerHTML = items.map(h => `
                                <button type="button" class="list-group-item list-group-item-action d-flex align-items-center justify-content-between py-2"
                                        onclick="EmpModule.agregarHerramientaSeleccionada(${JSON.stringify(h).replace(/"/g, '&quot;')})">
                                    <div>
                                        <div class="fw-bold small">${_esc(h.nombre)}</div>
                                        <div class="text-muted" style="font-size:0.7rem;">Marca: ${_esc(h.marca || 'N/A')} | Medida: ${_esc(h.medida || 'N/A')}</div>
                                    </div>
                                    <i class="bi bi-plus-lg text-primary"></i>
                                </button>
                            `).join('');
                        }
                        resHerrContainer.classList.remove('d-none');
                    } catch (e) {
                        resHerrContainer.classList.add('d-none');
                    }
                }, 250);
            });

            document.addEventListener('click', (e) => {
                if (!inputBuscHerr.contains(e.target) && !resHerrContainer.contains(e.target)) {
                    resHerrContainer.classList.add('d-none');
                }
            });
        }
    }

    // ── API ────────────────────────────────────────────────────────────
    async function cargarEmpleados() {
        try {
            const res = await API.get('/empleados/listar.php?limit=500');
            if (res && res.success) {
                _allEmpleados = Array.isArray(res.data) ? res.data : (res.data?.items || res.data?.empleados || res.empleados || []);
                _aplicarFiltros();
                _actualizarStats();
            }
        } catch (err) {
            _quitarSkeletons();
            document.getElementById('emptyState').classList.remove('d-none');
            document.getElementById('emptyState').querySelector('h5').textContent = 'Error al cargar empleados';
        }
    }

    // ── Filtrado + Renderizado ─────────────────────────────────────────
    function _aplicarFiltros() {
        const q       = document.getElementById('searchInput').value.toLowerCase().trim();
        const estado  = document.getElementById('filtroEstado').value;

        _filtrados = _allEmpleados.filter(emp => {
            const matchQ = !q ||
                (emp.nombre || '').toLowerCase().includes(q) ||
                (emp.puesto || '').toLowerCase().includes(q) ||
                (emp.telefono || '').toLowerCase().includes(q);

            const matchEstado = estado === 'todos' || (emp.estado || '').toLowerCase() === estado;

            return matchQ && matchEstado;
        });

        _quitarSkeletons();
        _renderVista();
        _renderPaginacion();
        document.getElementById('contadorResultados').textContent = _filtrados.length;
    }

    function _quitarSkeletons() {
        document.querySelectorAll('.skeleton-item').forEach(el => el.remove());
    }

    function _renderVista() {
        if (_vista === 'cards') _renderCards();
        else _renderTabla();
    }

    // ── Vista Tarjetas ─────────────────────────────────────────────────
    function _renderCards() {
        const list = document.getElementById('empleadosList');
        const emptyState = document.getElementById('emptyState');
        list.innerHTML = '';

        const inicio = (_paginaActual - 1) * _porPagina;
        const pagina  = _filtrados.slice(inicio, inicio + _porPagina);

        if (pagina.length === 0) {
            emptyState.classList.remove('d-none');
            return;
        }
        emptyState.classList.add('d-none');

        pagina.forEach(emp => {
            const col = document.createElement('div');
            col.className = 'col-md-6 col-lg-4';
            col.innerHTML = _buildCard(emp);
            list.appendChild(col);
        });
    }

    function _buildCard(emp) {
        const initials = _getInitials(emp.nombre);
        const badgeClass = emp.estado === 'activo' ? 'status-activo' : 'status-inactivo';
        const unidadesHtml = _buildUnidadesInline(emp.unidades || []);
        const tel = emp.telefono ? `<span class="text-muted small"><i class="bi bi-telephone me-1"></i>${_esc(emp.telefono)}</span>` : '';
        const avatarHtml = emp.foto 
            ? `<img src="${_esc(getImageUrl(emp.foto))}" class="emp-avatar rounded-circle border shadow-sm object-fit-cover" style="width:52px;height:52px;aspect-ratio:1/1;" alt="${_esc(emp.nombre)}">`
            : `<div class="emp-avatar">${initials}</div>`;

        const canManage = _canManageEmployees();
        const canDelete = _canDeleteEmployees();

        const editBtnHtml = canManage ? `
            <button class="btn-action-card" onclick="event.stopPropagation(); EmpModule.abrirEditar(${Number(emp.id_empleado)})"
                    title="Editar" aria-label="Editar ${_esc(emp.nombre)}">
                <i class="bi bi-pencil"></i>
            </button>
        ` : '';

        const deleteBtnHtml = canDelete ? `
            <button class="btn-action-card text-danger" onclick="event.stopPropagation(); EmpModule.confirmarEliminar(${Number(emp.id_empleado)})"
                    title="Eliminar" aria-label="Eliminar ${_esc(emp.nombre)}">
                <i class="bi bi-trash"></i>
            </button>
        ` : '';

        return `
        <div class="empleado-card h-100 d-flex flex-column" style="cursor: pointer;" onclick="EmpModule.abrirPerfil(${Number(emp.id_empleado)})">
            <!-- Top strip con estado y acciones -->
            <div class="d-flex justify-content-between align-items-center p-3 pb-2">
                <span class="status-badge ${badgeClass}">${_esc(emp.estado || '—')}</span>
                <div class="d-flex gap-1">
                    ${editBtnHtml}
                    ${deleteBtnHtml}
                </div>
            </div>
            <!-- Cuerpo -->
            <div class="p-3 pt-1 flex-grow-1">
                <div class="d-flex align-items-center gap-3 mb-3">
                    ${avatarHtml}
                    <div class="min-w-0">
                        <div class="fw-bold text-dark text-truncate" style="max-width: 180px;" title="${_esc(emp.nombre)}">
                            ${_esc(emp.nombre)}
                        </div>
                        <div class="text-muted small text-truncate">${_esc(emp.puesto || 'Sin puesto')}</div>
                    </div>
                </div>
                <div class="d-flex flex-column gap-1 mb-3">
                    ${tel}
                </div>
                ${unidadesHtml}
            </div>
        </div>`;
    }

    function _buildUnidadesInline(unidades) {
        if (!unidades || unidades.length === 0) {
            return `<div class="small text-muted"><i class="bi bi-truck me-1 opacity-50"></i>Sin unidades asignadas</div>`;
        }
        const chips = unidades.slice(0, 2).map(u =>
            `<span class="badge bg-light text-dark border" style="font-size:0.7rem;" title="${_esc(u.nombre_unidad || '')}">
                <i class="bi bi-truck me-1 opacity-50"></i>${_esc(u.nombre_unidad || u.nombre || `Unidad ${u.id_unidad}`)}
            </span>`
        ).join(' ');
        const extra = unidades.length > 2 ? `<span class="badge bg-light text-muted border">+${unidades.length - 2}</span>` : '';
        return `<div class="d-flex flex-wrap gap-1">${chips}${extra}</div>`;
    }

    // ── Vista Tabla ────────────────────────────────────────────────────
    function _renderTabla() {
        const tbody = document.getElementById('empleadosTableBody');
        const emptyState = document.getElementById('emptyState');
        tbody.innerHTML = '';

        const inicio = (_paginaActual - 1) * _porPagina;
        const pagina  = _filtrados.slice(inicio, inicio + _porPagina);

        if (pagina.length === 0) {
            emptyState.classList.remove('d-none');
            tbody.innerHTML = `<tr><td colspan="6" class="text-center py-5 text-muted">No hay empleados</td></tr>`;
            return;
        }
        emptyState.classList.add('d-none');

        const canManage = _canManageEmployees();
        const canDelete = _canDeleteEmployees();

        pagina.forEach(emp => {
            const tr = document.createElement('tr');
            tr.style.cursor = 'pointer';
            tr.onclick = (e) => {
                if (!e.target.closest('button')) {
                    EmpModule.abrirPerfil(emp.id_empleado);
                }
            };
            const initials = _getInitials(emp.nombre);
            const badgeClass = emp.estado === 'activo' ? 'status-activo' : 'status-inactivo';
            const unidades = (emp.unidades || []).map(u => _esc(u.nombre_unidad || `Unidad ${u.id_unidad}`)).join(', ') || '—';
            const tableAvatarHtml = emp.foto
                ? `<img src="${_esc(getImageUrl(emp.foto))}" class="rounded-circle border shadow-sm object-fit-cover" style="width:36px;height:36px;aspect-ratio:1/1;" alt="${_esc(emp.nombre)}">`
                : `<div class="emp-avatar" style="width:36px;height:36px;font-size:0.9rem;">${initials}</div>`;

            const editBtn = canManage ? `
                <button class="btn-action-card" onclick="event.stopPropagation(); EmpModule.abrirEditar(${Number(emp.id_empleado)})" title="Editar" aria-label="Editar">
                    <i class="bi bi-pencil"></i>
                </button>
            ` : '';

            const deleteBtn = canDelete ? `
                <button class="btn-action-card text-danger" onclick="event.stopPropagation(); EmpModule.confirmarEliminar(${Number(emp.id_empleado)})" title="Eliminar" aria-label="Eliminar">
                    <i class="bi bi-trash"></i>
                </button>
            ` : '';

            tr.innerHTML = `
                <td class="ps-3">
                    <div class="d-flex align-items-center gap-2">
                        ${tableAvatarHtml}
                        <span class="fw-semibold text-dark">${_esc(emp.nombre)}</span>
                    </div>
                </td>
                <td class="text-muted small">${_esc(emp.puesto || '—')}</td>
                <td class="d-none d-md-table-cell text-muted small">${_esc(emp.telefono || '—')}</td>
                <td><span class="status-badge ${badgeClass}">${_esc(emp.estado || '—')}</span></td>
                <td class="d-none d-lg-table-cell text-muted small" style="max-width:200px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="${unidades}">${unidades}</td>
                <td class="pe-3 text-end">
                    <div class="d-flex align-items-center justify-content-end gap-1">
                        ${editBtn}
                        ${deleteBtn}
                    </div>
                </td>`;
            tbody.appendChild(tr);
        });
    }

    // ── Paginación ─────────────────────────────────────────────────────
    function _renderPaginacion() {
        const totalPags = Math.ceil(_filtrados.length / _porPagina);
        const ul = document.getElementById('paginationList');
        ul.innerHTML = '';

        if (totalPags <= 1) {
            document.getElementById('paginationInfo').textContent = '';
            return;
        }

        const inicio = (_paginaActual - 1) * _porPagina + 1;
        const fin    = Math.min(_paginaActual * _porPagina, _filtrados.length);
        document.getElementById('paginationInfo').textContent = `Mostrando ${inicio}–${fin} de ${_filtrados.length}`;

        // Prev
        ul.appendChild(_buildPaginaItem('&laquo;', _paginaActual <= 1, () => _irPagina(_paginaActual - 1)));

        // Páginas
        const maxVisible = 5;
        let start = Math.max(1, _paginaActual - 2);
        let end   = Math.min(totalPags, start + maxVisible - 1);
        if (end - start < maxVisible - 1) start = Math.max(1, end - maxVisible + 1);

        if (start > 1) {
            ul.appendChild(_buildPaginaItem('1', false, () => _irPagina(1)));
            if (start > 2) ul.appendChild(_buildPaginaItem('…', true, null));
        }
        for (let i = start; i <= end; i++) {
            ul.appendChild(_buildPaginaItem(String(i), false, () => _irPagina(i), i === _paginaActual));
        }
        if (end < totalPags) {
            if (end < totalPags - 1) ul.appendChild(_buildPaginaItem('…', true, null));
            ul.appendChild(_buildPaginaItem(String(totalPags), false, () => _irPagina(totalPags)));
        }

        // Next
        ul.appendChild(_buildPaginaItem('&raquo;', _paginaActual >= totalPags, () => _irPagina(_paginaActual + 1)));
    }

    function _buildPaginaItem(label, disabled, onClick, active = false) {
        const li = document.createElement('li');
        li.className = `page-item${disabled ? ' disabled' : ''}${active ? ' active' : ''}`;
        const a = document.createElement(onClick ? 'a' : 'span');
        a.className = 'page-link';
        a.innerHTML = label;
        if (onClick && !disabled) a.addEventListener('click', (e) => { e.preventDefault(); onClick(); });
        li.appendChild(a);
        return li;
    }

    function _irPagina(n) {
        const totalPags = Math.ceil(_filtrados.length / _porPagina);
        if (n < 1 || n > totalPags) return;
        _paginaActual = n;
        _renderVista();
        _renderPaginacion();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    // ── Stats ──────────────────────────────────────────────────────────
    function _actualizarStats() {
        const total     = _allEmpleados.length;
        const activos   = _allEmpleados.filter(e => e.estado === 'activo').length;
        const inactivos = total - activos;
        const elTotal = document.getElementById('statTotal');
        const elActivos = document.getElementById('statActivos');
        const elInactivos = document.getElementById('statInactivos');
        if (elTotal) elTotal.textContent = total;
        if (elActivos) elActivos.textContent = activos;
        if (elInactivos) elInactivos.textContent = inactivos;
    }

    // ── Cambiar vista ──────────────────────────────────────────────────
    function setVista(tipo) {
        _vista = tipo;
        const isCards = tipo === 'cards';

        document.getElementById('vistaCards').classList.toggle('d-none', !isCards);
        document.getElementById('vistaTabla').classList.toggle('d-none', isCards);

        document.getElementById('btnVistaCards').classList.toggle('active', isCards);
        document.getElementById('btnVistaTabla').classList.toggle('active', !isCards);

        _renderVista();
        _renderPaginacion();
    }

    function _renderSelectedUnidadesChips() {
        const container = document.getElementById('fe_unidades_chips');
        const countEl = document.getElementById('fe_unidades_count');
        if (!container) return;
        if (countEl) countEl.textContent = _selectedUnidades.length;

        if (_selectedUnidades.length === 0) {
            container.innerHTML = `<span class="text-muted small fst-italic" style="font-size:0.75rem;">Sin unidades asignadas</span>`;
            return;
        }

        container.innerHTML = _selectedUnidades.map((u, index) => `
            <div class="badge bg-light text-dark border p-2 d-inline-flex align-items-center gap-2 rounded-3 shadow-sm">
                <i class="bi bi-truck text-primary"></i>
                <div class="text-start">
                    <div class="fw-bold" style="font-size:0.75rem;">${_esc(u.nombre_unidad || u.nombre || `Unidad ${u.id_unidad}`)}</div>
                    ${u.numero_economico || u.placas ? `<div class="text-muted" style="font-size:0.65rem;">Eco: ${_esc(u.numero_economico || 'S/N')} ${u.placas ? `| ${_esc(u.placas)}` : ''}</div>` : ''}
                </div>
                <button type="button" class="btn-close ms-1" style="font-size:0.65rem;"
                        onclick="EmpModule.removerUnidadSeleccionada(${index})" aria-label="Remover"></button>
            </div>
        `).join('');
    }

    function _renderSelectedHerramientasChips() {
        const container = document.getElementById('fe_herramientas_chips');
        const countEl = document.getElementById('fe_herramientas_count');
        if (!container) return;
        if (countEl) countEl.textContent = _selectedHerramientas.length;

        if (_selectedHerramientas.length === 0) {
            container.innerHTML = `<span class="text-muted small fst-italic" style="font-size:0.75rem;">Sin herramientas asignadas</span>`;
            return;
        }

        container.innerHTML = _selectedHerramientas.map((h, index) => `
            <div class="badge bg-light text-dark border p-2 d-inline-flex align-items-center gap-2 rounded-3 shadow-sm">
                <i class="bi bi-tools text-primary"></i>
                <div class="text-start">
                    <div class="fw-bold" style="font-size:0.75rem;">${_esc(h.nombre_herramienta || h.nombre || `Herramienta ${h.id_herramienta}`)}</div>
                    ${h.marca || h.medida ? `<div class="text-muted" style="font-size:0.65rem;">${_esc(h.marca || '')} ${_esc(h.medida || '')}</div>` : ''}
                </div>
                <button type="button" class="btn-close ms-1" style="font-size:0.65rem;"
                        onclick="EmpModule.removerHerramientaSeleccionada(${index})" aria-label="Remover"></button>
            </div>
        `).join('');
    }

    function agregarUnidadSeleccionada(unitObj) {
        if (!_selectedUnidades.some(u => u.id_unidad == unitObj.id_unidad)) {
            _selectedUnidades.push(unitObj);
            _renderSelectedUnidadesChips();
        }
        const input = document.getElementById('fe_buscar_unidad');
        const results = document.getElementById('fe_unidades_results');
        if (input) input.value = '';
        if (results) results.classList.add('d-none');
    }

    function removerUnidadSeleccionada(index) {
        _selectedUnidades.splice(index, 1);
        _renderSelectedUnidadesChips();
    }

    function agregarHerramientaSeleccionada(toolObj) {
        if (!_selectedHerramientas.some(h => h.id_herramienta == toolObj.id_herramienta)) {
            _selectedHerramientas.push(toolObj);
            _renderSelectedHerramientasChips();
        }
        const input = document.getElementById('fe_buscar_herramienta');
        const results = document.getElementById('fe_herramientas_results');
        if (input) input.value = '';
        if (results) results.classList.add('d-none');
    }

    function removerHerramientaSeleccionada(index) {
        _selectedHerramientas.splice(index, 1);
        _renderSelectedHerramientasChips();
    }

    // ── Limpiar filtros ────────────────────────────────────────────────
    function limpiarFiltros() {
        document.getElementById('searchInput').value = '';
        document.getElementById('filtroEstado').value = 'todos';
        _paginaActual = 1;
        _aplicarFiltros();
    }

    // ── CRUD: Crear ────────────────────────────────────────────────────
    function abrirModalCrear() {
        document.getElementById('modalEmpleadoTitulo').textContent = 'Nuevo Empleado';
        document.getElementById('formEmpleado').reset();
        document.getElementById('fe_id_empleado').value = '';
        _selectedFotoFile = null;
        _removeFotoSelected = false;
        updateFotoUI(null);

        _selectedUnidades = [];
        _selectedHerramientas = [];
        _renderSelectedUnidadesChips();
        _renderSelectedHerramientasChips();

        document.getElementById('btnGuardarEmpleado').innerHTML = '<i class="bi bi-check-lg me-1"></i>Guardar';
        document.getElementById('modalEmpleado').classList.add('active');
        setTimeout(() => document.getElementById('fe_nombre').focus(), 100);
    }

    // ── CRUD: Editar ───────────────────────────────────────────────────
    async function abrirEditar(idEmpleado) {
        let emp = _allEmpleados.find(e => e.id_empleado == idEmpleado);
        if (!emp) { if (typeof UI !== 'undefined') UI.showToast('Empleado no encontrado', 'error'); return; }

        try {
            const detailRes = await API.get(`/empleados/detalle.php?id_empleado=${idEmpleado}`);
            if (detailRes && detailRes.data && detailRes.data.empleado) {
                emp = detailRes.data.empleado;
            }
        } catch (_) {}

        document.getElementById('modalEmpleadoTitulo').textContent = 'Editar Empleado';
        document.getElementById('fe_id_empleado').value  = emp.id_empleado;
        document.getElementById('fe_nombre').value        = emp.nombre || '';
        document.getElementById('fe_puesto').value        = emp.puesto || '';
        document.getElementById('fe_telefono').value      = emp.telefono || '';
        document.getElementById('fe_estado').value        = emp.estado || 'activo';
        
        _selectedFotoFile = null;
        _removeFotoSelected = false;
        updateFotoUI(emp.foto || null);

        _selectedUnidades = Array.isArray(emp.unidades) ? [...emp.unidades] : [];
        _selectedHerramientas = Array.isArray(emp.herramientas) ? [...emp.herramientas] : [];
        _renderSelectedUnidadesChips();
        _renderSelectedHerramientasChips();

        document.getElementById('btnGuardarEmpleado').innerHTML = '<i class="bi bi-check-lg me-1"></i>Actualizar';
        document.getElementById('modalEmpleado').classList.add('active');
        setTimeout(() => document.getElementById('fe_nombre').focus(), 100);
    }

    function editarDesdePerfilActual() {
        if (!_empleadoActual || !_empleadoActual.id_empleado) return;
        const targetId = _empleadoActual.id_empleado;
        cerrarPerfilBtn();
        abrirEditar(targetId);
    }

    function cerrarModalEmpleado() {
        document.getElementById('modalEmpleado').classList.remove('active');
        document.getElementById('formEmpleado').reset();
        _selectedFotoFile = null;
        _removeFotoSelected = false;
        _selectedUnidades = [];
        _selectedHerramientas = [];
        updateFotoUI(null);
    }

    async function _guardarEmpleado() {
        const id     = document.getElementById('fe_id_empleado').value;
        const nombre = document.getElementById('fe_nombre').value.trim();

        if (!nombre) {
            document.getElementById('fe_nombre').classList.add('is-invalid');
            return;
        }
        document.getElementById('fe_nombre').classList.remove('is-invalid');

        const payload = {
            nombre:       nombre,
            puesto:       document.getElementById('fe_puesto').value.trim(),
            telefono:     document.getElementById('fe_telefono').value.trim(),
            estado:       document.getElementById('fe_estado').value,
            unidades:     _selectedUnidades.map(u => parseInt(u.id_unidad)),
            herramientas: _selectedHerramientas.map(h => parseInt(h.id_herramienta))
        };

        if (_removeFotoSelected && id) {
            payload.foto = null;
        }

        const endpoint = id ? '/empleados/editar.php' : '/empleados/crear.php';
        if (id) payload.id_empleado = parseInt(id);

        const btn = document.getElementById('btnGuardarEmpleado');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Guardando...';

        try {
            const res = await API.post(endpoint, payload);
            if (res && res.success) {
                const targetId = id ? parseInt(id) : (res.data ? res.data.id_empleado : null);

                // Si hay un nuevo archivo de foto seleccionado, subirlo vía subir_foto.php
                if (_selectedFotoFile && targetId) {
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Subiendo foto...';
                    const formData = new FormData();
                    formData.append('id_empleado', targetId);
                    formData.append('foto', _selectedFotoFile);
                    await API.post('/empleados/subir_foto.php', formData);
                }

                if (typeof UI !== 'undefined') UI.showToast(res.message || 'Empleado guardado correctamente.', 'success');
                cerrarModalEmpleado();
                await cargarEmpleados();
            }
        } catch (err) {
            // El módulo API ya muestra el toast de error
        } finally {
            btn.disabled = false;
            btn.innerHTML = id
                ? '<i class="bi bi-check-lg me-1"></i>Actualizar'
                : '<i class="bi bi-check-lg me-1"></i>Guardar';
        }
    }

    // ── CRUD: Eliminar ─────────────────────────────────────────────────
    function confirmarEliminar(idEmpleado) {
        _idEliminar = idEmpleado;
        document.getElementById('inputConfirmEliminar').value = '';
        document.getElementById('btnConfirmEliminar').disabled = true;
        document.getElementById('modalEliminar').classList.add('active');
        setTimeout(() => document.getElementById('inputConfirmEliminar').focus(), 100);
    }

    function eliminarDesdePerfilActual() {
        if (!_empleadoActual || !_empleadoActual.id_empleado) return;
        const targetId = _empleadoActual.id_empleado;
        cerrarPerfilBtn();
        confirmarEliminar(targetId);
    }

    function cerrarModalEliminar() {
        document.getElementById('modalEliminar').classList.remove('active');
        _idEliminar = null;
    }

    async function ejecutarEliminar() {
        if (!_idEliminar) return;

        const btnConfirm = document.getElementById('btnConfirmEliminar');
        btnConfirm.disabled = true;
        btnConfirm.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Eliminando...';

        try {
            const res = await API.post('/empleados/eliminar.php', { id_empleado: _idEliminar });
            if (res && res.success) {
                if (typeof UI !== 'undefined') UI.showToast(res.message || 'Empleado eliminado.', 'success');
                cerrarModalEliminar();
                await cargarEmpleados();
            }
        } catch (err) {
            // toast manejado por API
        } finally {
            btnConfirm.disabled = false;
            btnConfirm.innerHTML = '<i class="bi bi-trash me-1"></i>Confirmar';
        }
    }

    // ── Panel Perfil ───────────────────────────────────────────────────
    async function abrirPerfil(idEmpleado) {
        const emp = _allEmpleados.find(e => e.id_empleado == idEmpleado);
        if (!emp) return;
        _empleadoActual = emp;

        // Rellenar cabecera del perfil
        const initials = _getInitials(emp.nombre);
        const avatarContainer = document.getElementById('perfilAvatar');
        if (emp.foto) {
            const photoUrl = typeof getImageUrl === 'function' ? getImageUrl(emp.foto) : emp.foto;
            avatarContainer.innerHTML = `<img src="${_esc(photoUrl)}" class="rounded-circle border shadow-sm object-fit-cover" style="width:72px;height:72px;aspect-ratio:1/1;" alt="${_esc(emp.nombre)}">`;
        } else {
            avatarContainer.className = 'emp-avatar emp-avatar-lg';
            avatarContainer.textContent = initials;
        }

        document.getElementById('perfilNombre').textContent         = emp.nombre || '—';
        document.getElementById('perfilPuesto').textContent         = emp.puesto || 'Sin puesto';
        document.getElementById('perfilInfoNombre').textContent     = emp.nombre || '—';
        document.getElementById('perfilInfoPuesto').textContent     = emp.puesto || '—';
        document.getElementById('perfilInfoTelefono').textContent   = emp.telefono || '—';

        // Badge estado
        const badgeClass = emp.estado === 'activo' ? 'status-activo' : 'status-inactivo';
        document.getElementById('perfilEstadoBadge').innerHTML = `<span class="status-badge ${badgeClass} ms-1" style="font-size:0.65rem;">${_esc(emp.estado)}</span>`;
        document.getElementById('perfilInfoEstado').innerHTML  = `<span class="status-badge ${badgeClass}">${_esc(emp.estado)}</span>`;

        // Acciones del perfil según rol
        const btnEditPerf = document.getElementById('btnPerfilEditar');
        const btnDelPerf  = document.getElementById('btnPerfilEliminar');
        if (btnEditPerf) btnEditPerf.style.display = _canManageEmployees() ? '' : 'none';
        if (btnDelPerf)  btnDelPerf.style.display  = _canDeleteEmployees() ? '' : 'none';

        // Unidades
        _renderUnidadesPerfil(emp.unidades || []);

        // Resetear spinners de herramientas y préstamos
        document.getElementById('perfilHerramientas').innerHTML = _spinnerHtml();
        document.getElementById('perfilPrestamos').innerHTML    = _spinnerHtml();
        document.getElementById('badgeHerramientas').textContent = '…';
        document.getElementById('badgePrestamos').textContent   = '…';

        // Abrir panel
        document.getElementById('perfilOverlay').classList.add('active');
        document.body.style.overflow = 'hidden';

        // Cargar datos en paralelo
        await Promise.allSettled([
            _cargarHerramientas(idEmpleado),
            _cargarPrestamos(idEmpleado),
        ]);
    }

    function _renderUnidadesPerfil(unidades) {
        const container = document.getElementById('perfilUnidades');
        if (!container) return;
        document.getElementById('badgeUnidades').textContent = unidades.length;

        if (!unidades.length) {
            container.innerHTML = `<div class="text-muted small p-2"><i class="bi bi-truck me-1 opacity-50"></i>Sin unidades asignadas.</div>`;
            return;
        }

        const canManage = _canManageEmployees();

        container.innerHTML = unidades.map(u => {
            const photoPath = u.foto || u.foto_unidad;
            const photoHtml = photoPath
                ? `<img src="${_esc(getImageUrl(photoPath))}" class="rounded-3 border object-fit-cover flex-shrink-0" style="width:48px;height:48px;aspect-ratio:1/1;" alt="${_esc(u.nombre_unidad)}">`
                : `<div class="rounded-3 bg-light d-flex align-items-center justify-content-center border flex-shrink-0" style="width:48px;height:48px;"><i class="bi bi-truck text-secondary fs-4"></i></div>`;

            const estadoStr = (u.estado || 'activa').toLowerCase();
            const badgeClass = estadoStr === 'activa' || estadoStr === 'activo' ? 'status-activo' : 'status-inactivo';

            const empId = _empleadoActual ? Number(_empleadoActual.id_empleado) : 0;
            const unitId = Number(u.id_unidad || u.id);
            const unitNombre = _esc(u.nombre_unidad || `Unidad ${unitId}`);

            const desvincularBtn = canManage && empId > 0 ? `
                <button type="button"
                    class="btn btn-outline-danger btn-sm p-1 px-2 ms-1 flex-shrink-0"
                    style="font-size:0.72rem;"
                    onclick="event.stopPropagation(); EmpModule.desvincularUnidad(${empId}, ${unitId}, '${unitNombre}')"
                    title="Desvincular unidad de este empleado">
                    <i class="bi bi-x-circle me-1"></i>Desvincular
                </button>
            ` : '';

            return `
            <div class="card border shadow-sm mb-2 emp-item-card" onclick="EmpModule.abrirDetalleUnidad(event, ${unitId})">
                <div class="card-body p-2.5 p-3 d-flex align-items-center gap-3">
                    ${photoHtml}
                    <div class="flex-grow-1 min-w-0 text-start">
                        <div class="fw-bold text-dark text-truncate small">${unitNombre} <i class="bi bi-box-arrow-up-right ms-1 text-muted opacity-50" style="font-size:0.7rem;"></i></div>
                        <div class="text-muted small text-truncate" style="font-size:0.75rem;">
                            ${u.numero_economico ? `<span class="fw-semibold">Eco:</span> ${_esc(u.numero_economico)}` : ''}
                            ${u.placas ? ` · <span class="fw-semibold">Placas:</span> ${_esc(u.placas)}` : ''}
                            ${u.marca ? ` · ${_esc(u.marca)}` : ''}
                        </div>
                    </div>
                    <div class="d-flex flex-column align-items-end gap-1 flex-shrink-0 ms-auto">
                        <span class="status-badge ${badgeClass} text-uppercase" style="font-size:0.65rem;">${_esc(u.estado || 'activa')}</span>
                        ${desvincularBtn}
                    </div>
                </div>
            </div>`;
        }).join('');
    }


    async function _cargarHerramientas(idEmpleado) {
        try {
            const detailRes = await API.get(`/empleados/detalle.php?id_empleado=${idEmpleado}`);
            const items = detailRes && detailRes.data && detailRes.data.empleado ? detailRes.data.empleado.herramientas : [];
            const activas = Array.isArray(items) ? items : [];

            document.getElementById('badgeHerramientas').textContent = activas.length;

            if (!activas.length) {
                document.getElementById('perfilHerramientas').innerHTML =
                    `<div class="text-muted small p-2"><i class="bi bi-tools me-1 opacity-50"></i>Sin herramientas asignadas actualmente.</div>`;
                return;
            }

            const canUnassign = _canUnassignTools();

            document.getElementById('perfilHerramientas').innerHTML = activas.map(h => {
                const photoHtml = h.foto
                    ? `<img src="${_esc(getImageUrl(h.foto))}" class="rounded-3 border object-fit-cover flex-shrink-0" style="width:54px;height:54px;aspect-ratio:1/1;" alt="${_esc(h.nombre_herramienta || h.nombre)}">`
                    : `<div class="rounded-3 bg-light d-flex align-items-center justify-content-center border flex-shrink-0" style="width:54px;height:54px;"><i class="bi bi-wrench text-secondary fs-3"></i></div>`;

                const estado = (h.estado || 'asignada').toLowerCase().replace(/\s/g, '_');
                const badgeClass = estado === 'disponible' ? 'status-activo' : (estado.includes('dan') ? 'status-inactivo' : 'status-activo');

                const unassignBtn = canUnassign ? `
                    <button type="button" class="btn btn-outline-danger btn-sm p-1 px-2 text-decoration-none fw-semibold"
                            style="font-size:0.72rem;"
                            onclick="event.stopPropagation(); EmpModule.desasignarHerramienta(${Number(h.id_asignacion || 0)}, ${Number(h.id_herramienta)}, ${Number(idEmpleado)}, ${JSON.stringify(String(_esc(h.nombre_herramienta || h.nombre))).replace(/"/g, '&quot;')})"
                            title="Desasignar herramienta y devolver al inventario">
                        <i class="bi bi-trash me-1"></i>Desasignar
                    </button>
                ` : '';

                return `
                <div class="card border shadow-sm mb-2 emp-item-card" onclick="EmpModule.abrirDetalleHerramienta(event, ${Number(h.id_herramienta)})">
                    <div class="card-body p-3 d-flex align-items-center gap-3">
                        ${photoHtml}
                        <div class="flex-grow-1 min-w-0 text-start">
                            <div class="d-flex align-items-center gap-2 mb-1">
                                <span class="fw-bold text-dark text-truncate small">${_esc(h.nombre_herramienta || h.nombre || '—')}</span>
                                ${h.categoria ? `<span class="badge bg-light text-muted border" style="font-size:0.65rem;">${_esc(h.categoria)}</span>` : ''}
                                <i class="bi bi-box-arrow-up-right text-muted opacity-50" style="font-size:0.7rem;"></i>
                            </div>
                            <div class="text-muted small text-truncate" style="font-size:0.75rem;">
                                ${h.marca ? `<span class="fw-semibold">Marca:</span> ${_esc(h.marca)}` : ''}
                                ${h.medida ? ` · <span class="fw-semibold">Medida:</span> ${_esc(h.medida)}` : ''}
                                ${h.ubicacion ? ` · <span class="fw-semibold">Ubic:</span> ${_esc(h.ubicacion)}` : ''}
                            </div>
                            ${h.descripcion ? `<div class="text-muted text-truncate" style="font-size:0.7rem; font-style:italic;">${_esc(h.descripcion)}</div>` : ''}
                        </div>
                        <div class="d-flex flex-column align-items-end gap-2 flex-shrink-0 ms-auto">
                            <span class="status-badge ${badgeClass} text-uppercase" style="font-size:0.65rem;">${_esc(h.estado || 'asignada')}</span>
                            ${unassignBtn}
                        </div>
                    </div>
                </div>`;
            }).join('');
        } catch (err) {
            document.getElementById('perfilHerramientas').innerHTML =
                `<div class="text-muted small p-2 text-danger"><i class="bi bi-exclamation-circle me-1"></i>No se pudo cargar las herramientas.</div>`;
            document.getElementById('badgeHerramientas').textContent = '!';
        }
    }

    async function desasignarHerramienta(idAsignacion, idHerramienta, idEmpleado, nombreHerramienta) {
        if (!confirm(`¿Estás seguro de que deseas desasignar la herramienta "${nombreHerramienta}" del empleado? Volverá a estar disponible en el inventario.`)) {
            return;
        }
        try {
            const payload = { id: idAsignacion, id_herramienta: idHerramienta, id_empleado: idEmpleado };
            const res = await API.post('/herramientas_asignadas/eliminar.php', payload);
            if (res && res.success) {
                if (typeof UI !== 'undefined') UI.showToast(res.message || 'Herramienta desasignada correctamente.', 'success');
                await _cargarHerramientas(idEmpleado);
                await cargarEmpleados();
            }
        } catch (err) {
            // Toast manejado por API
        }
    }

    async function _cargarPrestamos(idEmpleado) {
        try {
            const res = await API.get(`/prestamos/historial_empleado.php?id_empleado=${idEmpleado}`);
            const items = res && (res.prestamos || res.data || res.historial || []);
            const lista = Array.isArray(items) ? items : [];

            document.getElementById('badgePrestamos').textContent = lista.length;

            if (!lista.length) {
                document.getElementById('perfilPrestamos').innerHTML =
                    `<div class="text-muted small p-2"><i class="bi bi-clock-history me-1 opacity-50"></i>Sin historial de préstamos.</div>`;
                return;
            }

            document.getElementById('perfilPrestamos').innerHTML = lista.map(p => {
                const photoHtml = p.foto
                    ? `<img src="${_esc(getImageUrl(p.foto))}" class="rounded-3 border object-fit-cover flex-shrink-0" style="width:48px;height:48px;aspect-ratio:1/1;" alt="${_esc(p.herramienta || p.nombre_herramienta)}">`
                    : `<div class="rounded-3 bg-light d-flex align-items-center justify-content-center border flex-shrink-0" style="width:48px;height:48px;"><i class="bi bi-wrench text-secondary fs-4"></i></div>`;

                const estadoStr = (p.estado || 'pendiente').toLowerCase();
                let estadoBadge = `<span class="badge bg-warning text-dark border"><i class="bi bi-clock me-1"></i>En préstamo</span>`;
                if (estadoStr === 'devuelta' || estadoStr === 'devuelto') {
                    estadoBadge = `<span class="badge bg-success text-white"><i class="bi bi-check-circle me-1"></i>Devuelta</span>`;
                } else if (estadoStr === 'danada' || estadoStr === 'dañada') {
                    estadoBadge = `<span class="badge bg-danger text-white"><i class="bi bi-exclamation-triangle me-1"></i>Dañada</span>`;
                } else if (estadoStr === 'extraviada') {
                    estadoBadge = `<span class="badge bg-dark text-white"><i class="bi bi-question-circle me-1"></i>Extraviada</span>`;
                }

                const obsText = p.observaciones || p.observaciones_devolucion || p.observaciones_prestamo;

                return `
                <div class="card border shadow-sm mb-3">
                    <div class="card-body p-3">
                        <div class="d-flex align-items-start gap-3">
                            ${photoHtml}
                            <div class="flex-grow-1 min-w-0 text-start">
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-1">
                                    <div class="min-w-0">
                                        <span class="fw-bold text-dark text-truncate me-2 small">${_esc(p.herramienta || p.nombre_herramienta || '—')}</span>
                                        ${p.categoria ? `<span class="badge bg-light text-muted border" style="font-size:0.65rem;">${_esc(p.categoria)}</span>` : ''}
                                    </div>
                                    <div>${estadoBadge}</div>
                                </div>
                                <div class="text-muted small mb-2" style="font-size:0.75rem;">
                                    ${p.marca ? `<span class="fw-semibold">Marca:</span> ${_esc(p.marca)}` : ''}
                                    ${p.medida ? ` · <span class="fw-semibold">Medida:</span> ${_esc(p.medida)}` : ''}
                                </div>
                                <div class="row g-2 text-muted small bg-light p-2 rounded-3 border" style="font-size:0.75rem;">
                                    <div class="col-12 col-sm-6">
                                        <div><i class="bi bi-calendar-event me-1 text-primary"></i><strong>Préstamo:</strong> ${_esc(_formatFecha(p.fecha_prestamo))}</div>
                                        ${p.usuario_entrega ? `<div class="mt-1"><i class="bi bi-person-check me-1 text-muted"></i>Entregó: ${_esc(p.usuario_entrega)}</div>` : ''}
                                    </div>
                                    <div class="col-12 col-sm-6">
                                        <div><i class="bi bi-calendar-check me-1 text-success"></i><strong>Devolución:</strong> ${p.fecha_devolucion ? _esc(_formatFecha(p.fecha_devolucion)) : '<span class="text-warning fw-semibold">Pendiente</span>'}</div>
                                        ${p.usuario_recibe ? `<div class="mt-1"><i class="bi bi-person-down me-1 text-muted"></i>Recibió: ${_esc(p.usuario_recibe)}</div>` : ''}
                                    </div>
                                </div>
                                ${obsText ? `<div class="mt-2 text-muted small fst-italic" style="font-size:0.75rem;"><i class="bi bi-chat-left-text me-1 opacity-75"></i>${_esc(obsText)}</div>` : ''}
                            </div>
                        </div>
                    </div>
                </div>`;
            }).join('');
        } catch (err) {
            document.getElementById('perfilPrestamos').innerHTML =
                `<div class="text-muted small p-2 text-danger"><i class="bi bi-exclamation-circle me-1"></i>No se pudo cargar el historial.</div>`;
            document.getElementById('badgePrestamos').textContent = '!';
        }
    }

    async function desvincularUnidad(idEmpleado, idUnidad, nombreUnidad) {
        const title = `¿Deseas desvincular la unidad "${nombreUnidad}" de este empleado?`;
        const note = `La unidad no será eliminada. Solo se quitará la asignación actual.`;
        if (!confirm(`${title}\n\n${note}`)) {
            return;
        }
        try {
            if (typeof UI !== 'undefined' && UI.showLoading) UI.showLoading();
            const payload = { id_empleado: idEmpleado, id_unidad: idUnidad };
            const res = await API.post('/empleados/desvincular_unidad.php', payload);
            if (res && res.success) {
                if (typeof UI !== 'undefined') UI.showToast(res.message || 'Unidad desvinculada correctamente.', 'success');
                if (_empleadoActual && _empleadoActual.id_empleado == idEmpleado) {
                    const detailRes = await API.get(`/empleados/detalle.php?id_empleado=${idEmpleado}`);
                    if (detailRes && detailRes.data && detailRes.data.empleado) {
                        _renderUnidadesPerfil(detailRes.data.empleado.unidades || []);
                    }
                }
                await cargarEmpleados();
            }
        } catch (err) {
            // Toast manejado por API
        } finally {
            if (typeof UI !== 'undefined' && UI.hideLoading) UI.hideLoading();
        }
    }

    async function abrirDetalleUnidad(event, idUnidad) {
        if (event) event.stopPropagation();
        if (!idUnidad) return;

        const modal = document.getElementById('fichaUnidadModal');
        const loadingEl = document.getElementById('fichaUnidadLoading');
        const contentEl = document.getElementById('fichaUnidadContent');
        const errorEl   = document.getElementById('fichaUnidadError');
        if (!modal) return;

        modal.classList.add('active');
        loadingEl.style.display = 'block';
        contentEl.style.display = 'none';
        errorEl.style.display   = 'none';

        try {
            const res = await API.get(`/unidades/ficha.php?id=${idUnidad}`);
            const u   = res?.data || res;
            if (!u || !u.nombre_unidad) throw new Error('Sin datos');

            // Foto
            const fotoImg = document.getElementById('fu_foto');
            const fotoPh  = document.getElementById('fu_foto_placeholder');
            if (u.foto) {
                fotoImg.src = getImageUrl(u.foto);
                fotoImg.classList.remove('d-none');
                fotoPh.style.display  = 'none';
            } else {
                fotoImg.classList.add('d-none');
                fotoPh.style.display  = 'flex';
            }

            // Estado badge
            const estadoBadge = document.getElementById('fu_estado_badge');
            const estadoStr   = (u.estado || '').toLowerCase();
            estadoBadge.textContent  = u.estado || '—';
            estadoBadge.className    = `ficha-estado-badge ficha-estado-${estadoStr}`;

            // Campos de texto
            document.getElementById('fu_nombre').textContent           = u.nombre_unidad   || '—';
            document.getElementById('fu_numero_economico').textContent = u.numero_economico ? `N° Eco. ${u.numero_economico}` : '';
            document.getElementById('fu_centro').textContent           = u.nombre_centro   || 'Centro General';
            document.getElementById('fu_marca_modelo').textContent     = `${u.marca || '—'} / ${u.modelo || '—'}`;
            document.getElementById('fu_tipo_unidad').textContent      = u.tipo_unidad      || '—';
            document.getElementById('fu_placas').textContent           = u.placas           || '—';
            
            const lectura = u.horas_actuales ? `${u.horas_actuales} Horas` : (u.kilometraje ? `${u.kilometraje} Km` : '—');
            document.getElementById('fu_horas').textContent            = lectura;
            document.getElementById('fu_responsable').textContent      = u.nombre_empleado || (_empleadoActual ? _empleadoActual.nombre : 'Sin asignar');
            document.getElementById('fu_fecha_asignacion').textContent = u.fecha_asignacion ? _formatFecha(u.fecha_asignacion) : '—';
            
            const descEl = document.getElementById('fu_descripcion');
            descEl.textContent = u.descripcion || 'Sin descripción.';
            document.getElementById('fu_desc_wrapper').style.display = 'block';

            // Configurar Botones de Acción
            const btnVer = document.getElementById('fu_action_ver');
            const btnEdit = document.getElementById('fu_action_editar');
            const btnDes = document.getElementById('fu_action_desasignar');
            
            if (btnVer) btnVer.href = `unidades.html?id=${idUnidad}`;
            if (btnEdit) {
                if (_canManageEmployees()) {
                    btnEdit.style.display = 'inline-block';
                    btnEdit.href = `unidades.html?id=${idUnidad}&action=edit`;
                } else {
                    btnEdit.style.display = 'none';
                }
            }
            if (btnDes) {
                const targetEmpId = u.id_empleado || (_empleadoActual ? _empleadoActual.id_empleado : 0);
                if (targetEmpId > 0 && _canManageEmployees()) {
                    btnDes.style.display = 'inline-block';
                    btnDes.onclick = () => {
                        desvincularUnidad(targetEmpId, u.id_unidad, u.nombre_unidad);
                        cerrarFichaUnidad();
                    };
                } else {
                    btnDes.style.display = 'none';
                }
            }

            contentEl.style.display = 'block';
        } catch (err) {
            console.error('Error cargando ficha de unidad:', err);
            const msgEl = document.getElementById('fu_error_msg');
            if (msgEl) msgEl.textContent = err.message || 'No se pudo cargar la información de la unidad.';
            errorEl.style.display = 'block';
        } finally {
            loadingEl.style.display = 'none';
        }
    }

    function cerrarFichaUnidad() {
        const modal = document.getElementById('fichaUnidadModal');
        if (modal) modal.classList.remove('active');
    }

    async function abrirDetalleHerramienta(event, idHerramienta) {
        if (event) event.stopPropagation();
        if (!idHerramienta) return;

        const modal     = document.getElementById('fichaHerramientaModal');
        const loadingEl = document.getElementById('fichaHerramientaLoading');
        const contentEl = document.getElementById('fichaHerramientaContent');
        const errorEl   = document.getElementById('fichaHerramientaError');
        if (!modal) return;

        modal.classList.add('active');
        loadingEl.style.display = 'block';
        contentEl.style.display = 'none';
        errorEl.style.display   = 'none';

        try {
            const res = await API.get(`/herramientas/ficha.php?id=${idHerramienta}`);
            const h   = res?.data || res;
            if (!h || !h.nombre) throw new Error('Sin datos');

            // Foto
            const fotoImg = document.getElementById('fh_foto');
            const fotoPh  = document.getElementById('fh_foto_placeholder');
            if (h.foto) {
                fotoImg.src = getImageUrl(h.foto);
                fotoImg.classList.remove('d-none');
                fotoPh.style.display  = 'none';
            } else {
                fotoImg.classList.add('d-none');
                fotoPh.style.display  = 'flex';
            }

            // Estado badge
            const estadoBadge = document.getElementById('fh_estado_badge');
            const estadoStr   = (h.estado || '').toLowerCase();
            estadoBadge.textContent = h.estado || '—';
            estadoBadge.className   = `ficha-estado-badge ficha-estado-${estadoStr}`;

            // Campos
            document.getElementById('fh_nombre').textContent           = h.nombre     || '—';
            document.getElementById('fh_codigo').textContent           = h.codigo_unico || h.codigo || 'S/C';
            document.getElementById('fh_centro').textContent           = h.nombre_centro   || 'Centro General';
            document.getElementById('fh_categoria').textContent        = h.categoria  || '—';
            document.getElementById('fh_marca_medida').textContent     = `${h.marca || '—'} ${h.medida ? `/ ${h.medida}` : ''}`;
            document.getElementById('fh_responsable').textContent      = h.nombre_empleado || (_empleadoActual ? _empleadoActual.nombre : 'Sin asignar');
            document.getElementById('fh_fecha_asignacion').textContent = h.fecha_asignacion ? _formatFecha(h.fecha_asignacion) : '—';
            document.getElementById('fh_ubicacion').textContent        = h.ubicacion  || '—';
            document.getElementById('fh_descripcion').textContent      = h.descripcion || 'Sin descripción.';

            // Configurar Botones de Acción
            const btnVer = document.getElementById('fh_action_ver');
            const btnEdit = document.getElementById('fh_action_editar');
            const btnDes = document.getElementById('fh_action_desasignar');
            
            if (btnVer) btnVer.href = `herramientas.html?id=${idHerramienta}`;
            if (btnEdit) {
                if (_canUnassignTools()) {
                    btnEdit.style.display = 'inline-block';
                    btnEdit.href = `herramientas.html?id=${idHerramienta}&action=edit`;
                } else {
                    btnEdit.style.display = 'none';
                }
            }
            if (btnDes) {
                const targetAsigId = h.id_asignacion || 0;
                const targetEmpId = h.id_empleado || (_empleadoActual ? _empleadoActual.id_empleado : 0);
                if ((targetAsigId > 0 || targetEmpId > 0) && _canUnassignTools()) {
                    btnDes.style.display = 'inline-block';
                    btnDes.onclick = () => {
                        desasignarHerramienta(targetAsigId, h.id_herramienta, targetEmpId, h.nombre);
                        cerrarFichaHerramienta();
                    };
                } else {
                    btnDes.style.display = 'none';
                }
            }

            contentEl.style.display = 'block';
        } catch (err) {
            console.error('Error cargando ficha de herramienta:', err);
            const msgEl = document.getElementById('fh_error_msg');
            if (msgEl) msgEl.textContent = err.message || 'No se pudo cargar la información de la herramienta.';
            errorEl.style.display = 'block';
        } finally {
            loadingEl.style.display = 'none';
        }
    }

    function cerrarFichaHerramienta() {
        const modal = document.getElementById('fichaHerramientaModal');
        if (modal) modal.classList.remove('active');
    }


    function cerrarPerfil(event) {
        // Solo cerrar si click en el overlay (fondo oscuro), no en el panel
        if (event && event.target !== document.getElementById('perfilOverlay')) return;
        cerrarPerfilBtn();
    }

    function cerrarPerfilBtn() {
        document.getElementById('perfilOverlay').classList.remove('active');
        document.body.style.overflow = '';
        _empleadoActual = null;
    }

    // ── Helpers ────────────────────────────────────────────────────────
    function _getInitials(nombre) {
        if (!nombre) return '?';
        const partes = nombre.trim().split(/\s+/);
        if (partes.length >= 2) return (partes[0][0] + partes[1][0]).toUpperCase();
        return partes[0].substring(0, 2).toUpperCase();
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

    function _formatFecha(fechaStr) {
        if (!fechaStr || fechaStr === '—' || fechaStr === 'null') return '—';
        try {
            let cleanStr = String(fechaStr).trim();
            if (!cleanStr) return '—';
            if (cleanStr.includes(' ')) {
                cleanStr = cleanStr.replace(' ', 'T');
            } else if (!cleanStr.includes('T')) {
                cleanStr = cleanStr + 'T12:00:00';
            }
            const d = new Date(cleanStr);
            if (isNaN(d.getTime())) return fechaStr;
            return d.toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).replace(',', '');
        } catch (_) { return fechaStr; }
    }

    function _spinnerHtml() {
        return `<div class="d-flex justify-content-center py-3">
            <div class="spinner-border spinner-border-sm text-secondary" role="status">
                <span class="visually-hidden">Cargando...</span>
            </div>
        </div>`;
    }

    // ── API pública del módulo ─────────────────────────────────────────
    return {
        init,
        cargarEmpleados,
        abrirPerfil,
        abrirModalCrear,
        cerrarModalEmpleado,
        abrirEditar,
        confirmarEliminar,
        cerrarModalEliminar,
        ejecutarEliminar,
        cerrarPerfil,
        cerrarPerfilBtn,
        setVista,
        limpiarFiltros,
        editarDesdePerfilActual,
        eliminarDesdePerfilActual,
        agregarUnidadSeleccionada,
        removerUnidadSeleccionada,
        agregarHerramientaSeleccionada,
        removerHerramientaSeleccionada,
        desasignarHerramienta,
        desvincularUnidad,
        abrirDetalleUnidad,
        abrirDetalleHerramienta,
        cerrarFichaUnidad,
        cerrarFichaHerramienta,
    };
})();

// ── Funciones globales para atributos onclick del HTML ─────────────────
window.abrirModalCrear          = function() { EmpModule.abrirModalCrear(); };
window.cerrarModalEmpleado      = function() { EmpModule.cerrarModalEmpleado(); };
window.confirmarEliminar        = function(id) { EmpModule.confirmarEliminar(id); };
window.cerrarModalEliminar      = function() { EmpModule.cerrarModalEliminar(); };
window.ejecutarEliminar         = function() { EmpModule.ejecutarEliminar(); };
window.cerrarPerfilBtn          = function() { EmpModule.cerrarPerfilBtn(); };
window.cerrarPerfil             = function(e) { EmpModule.cerrarPerfil(e); };
window.setVista                 = function(tipo) { EmpModule.setVista(tipo); };
window.limpiarFiltros           = function() { EmpModule.limpiarFiltros(); };
window.editarDesdePerfilActual  = function() { EmpModule.editarDesdePerfilActual(); };
window.eliminarDesdePerfilActual= function() { EmpModule.eliminarDesdePerfilActual(); };
window.agregarUnidadSeleccionada= function(u) { EmpModule.agregarUnidadSeleccionada(u); };
window.removerUnidadSeleccionada= function(i) { EmpModule.removerUnidadSeleccionada(i); };
window.agregarHerramientaSeleccionada = function(h) { EmpModule.agregarHerramientaSeleccionada(h); };
window.removerHerramientaSeleccionada = function(i) { EmpModule.removerHerramientaSeleccionada(i); };
window.desasignarHerramienta     = function(idAsig, idHerr, idEmp, nom) { EmpModule.desasignarHerramienta(idAsig, idHerr, idEmp, nom); };
window.desvincularUnidad        = function(idEmp, idUnid, nom) { EmpModule.desvincularUnidad(idEmp, idUnid, nom); };
window.abrirDetalleUnidad       = function(e, id) { EmpModule.abrirDetalleUnidad(e, id); };
window.abrirDetalleHerramienta  = function(e, id) { EmpModule.abrirDetalleHerramienta(e, id); };

