let currentPage = 1;
const limit = 50; // 50 registros por página
let currentUser = null;
let userRole = '';
let activeView = 'table'; // 'table' o 'timeline'
let currentMovements = [];
let activeQuickFilter = '';
let currentCategory = 'refacciones';

function _esc(str) {
    if (str == null) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function formatCurrency(val) {
    const num = parseFloat(val);
    if (isNaN(num)) return '$0.00';
    return new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(num);
}


document.addEventListener('DOMContentLoaded', async () => {
    // Validate auth & role
    Auth.checkRoleAccess(['administrador_sistema', 'administrador', 'mecanico']);
    currentUser = Auth.getUser();
    if (!currentUser) return;
    
    userRole = currentUser.rol;
    
    // Show Run Audit button only to administrador_sistema
    if (userRole === 'administrador_sistema') {
        const btnAudit = document.getElementById('btnRunAudit');
        if (btnAudit) btnAudit.classList.remove('d-none');
    }

    // Show Auditoria tab to admins
    if (userRole === 'administrador_sistema' || userRole === 'administrador') {
        const tabAudit = document.getElementById('tabContainerAuditoria');
        if (tabAudit) tabAudit.classList.remove('d-none');
    }

    // Populate filter dropdowns
    await loadFilterDropdowns();

    // Init Category and load movements
    setCategory('refacciones');

    // Load statistics panel
    await fetchStats();

    // Toggle Export Dropdown manually to avoid bootstrap conflicts
    const exportBtn = document.getElementById('exportDropdown');
    if (exportBtn) {
        exportBtn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            const menu = exportBtn.nextElementSibling;
            if (menu) menu.classList.toggle('show');
        });
        document.addEventListener('click', (e) => {
            if (!exportBtn.contains(e.target)) {
                const menu = exportBtn.nextElementSibling;
                if (menu) menu.classList.remove('show');
            }
        });
    }
});

async function loadFilterDropdowns() {
    // 1. Load Refacciones
    try {
        const res = await API.get('/refacciones/listar.php');
        const selectRef = document.getElementById('filterRefaccion');
        if (res.success && res.data && res.data.refacciones) {
            res.data.refacciones.forEach(r => {
                const opt = document.createElement('option');
                opt.value = r.id_refaccion;
                opt.textContent = `${r.nombre} (${r.numero_parte || 'Sin Parte'})`;
                selectRef.appendChild(opt);
            });
        }
    } catch (e) {
        console.warn("Failed to load refacciones list for filter:", e);
    }

    // 2. Load Unidades
    try {
        const res = await API.get('/unidades/listar.php');
        const selectUnit = document.getElementById('filterUnidad');
        if (res.success && res.data && res.data.unidades) {
            res.data.unidades.forEach(u => {
                const opt = document.createElement('option');
                opt.value = u.id_unidad;
                opt.textContent = `${u.nombre_unidad} [Placas: ${u.placas || 'S/P'}]`;
                selectUnit.appendChild(opt);
            });
        }
    } catch (e) {
        console.warn("Failed to load units list for filter:", e);
    }

    // 3. Load Users
    const selectUser = document.getElementById('filterUsuario');
    if (userRole === 'administrador_sistema' || userRole === 'administrador') {
        try {
            const res = await API.get('/usuarios/listar.php');
            if (res.success && res.data) {
                res.data.forEach(u => {
                    const opt = document.createElement('option');
                    opt.value = u.id_usuario;
                    opt.textContent = `${u.nombre} (${u.rol})`;
                    selectUser.appendChild(opt);
                });
            }
        } catch (e) {
            console.warn("Failed to load users list for filter:", e);
        }
    } else {
        if (selectUser && currentUser) {
            const opt = document.createElement('option');
            opt.value = currentUser.id_usuario;
            opt.textContent = `${currentUser.nombre} (Tú)`;
            selectUser.appendChild(opt);
        }
    }
}

// ──────────────────────────────────────────────────────────
// STATISTICS LOGIC (KPIs)
// ──────────────────────────────────────────────────────────
async function fetchStats() {
    try {
        const res = await API.get(`/refacciones/listar_movimientos.php?limit=1000`);
        if (res.success && res.data && res.data.movimientos) {
            const movs = res.data.movimientos;
            let entries = 0;
            let exits = 0;
            let devoluciones = 0;
            let ajustes = 0;
            let ultimoMov = '--';
            
            if (movs.length > 0) {
                ultimoMov = `${movs[0].fecha} ${(movs[0].hora || '').substring(0, 5)}`;
            }

            movs.forEach(m => {
                const tt = m.tipo_trazabilidad;
                if (['ENTRADA', 'ALTA_INICIAL'].includes(tt)) {
                    entries++;
                } else if (['SALIDA', 'MANTENIMIENTO', 'EDICION_MANTENIMIENTO'].includes(tt)) {
                    exits++;
                } else if (['AJUSTE_POSITIVO', 'AJUSTE_NEGATIVO', 'CORRECCION_ADMINISTRATIVA'].includes(tt)) {
                    ajustes++;
                } else if (['DEVOLUCION', 'ELIMINACION_MANTENIMIENTO'].includes(tt)) {
                    devoluciones++;
                }
            });
            
            document.getElementById('statTotal').textContent = res.data.total;
            document.getElementById('statEntradas').textContent = entries;
            document.getElementById('statSalidas').textContent = exits;
            document.getElementById('statAjustes').textContent = ajustes;
            document.getElementById('statDevoluciones').textContent = devoluciones;
            document.getElementById('statUltimoMov').textContent = ultimoMov;
        }
    } catch (e) {
        console.warn("Failed to fetch stats:", e);
    }
}

// ──────────────────────────────────────────────────────────
// DATA QUERY & VIEW GESTION
// ──────────────────────────────────────────────────────────
async function fetchMovements(page = 1) {
    currentPage = page;
    const offset = (page - 1) * limit;

    const q = document.getElementById('searchQuery').value;
    const idRef = document.getElementById('filterRefaccion').value;
    const idUser = document.getElementById('filterUsuario').value;
    const tipo = document.getElementById('filterTipo').value;
    const idUnit = document.getElementById('filterUnidad').value;
    const fInicio = document.getElementById('fechaInicio').value;
    const fFin = document.getElementById('fechaFin').value;
    const orderBy = document.getElementById('orderBy').value;

    const params = new URLSearchParams({
        limit: limit,
        offset: offset,
        order_by: orderBy
    });

    if (q) params.append('q', q);
    if (idRef) params.append('id_refaccion', idRef);
    if (idUser) params.append('id_usuario', idUser);
    if (tipo) params.append('tipo_trazabilidad', tipo);
    if (idUnit) params.append('id_unidad', idUnit);
    if (fInicio) params.append('fecha_inicio', fInicio);
    if (fFin) params.append('fecha_fin', fFin);

    try {
        UI.showLoading();
        const res = await API.get('/refacciones/listar_movimientos.php?' + params.toString());
        if (res.success && res.data) {
            currentMovements = res.data.movimientos || [];
            
            // Render selected view
            if (activeView === 'table') {
                renderTable(currentMovements);
            } else {
                renderTimeline(currentMovements);
            }

            renderPagination(res.data.total);
            
            // Update total records counts
            document.getElementById('totalRecords').textContent = `${res.data.total} movimientos`;
            
            const startIdx = res.data.total === 0 ? 0 : offset + 1;
            const endIdx = Math.min(offset + limit, res.data.total);
            document.getElementById('pagStart').textContent = startIdx;
            document.getElementById('pagEnd').textContent = endIdx;
            document.getElementById('pagTotal').textContent = res.data.total;
        } else {
            console.error(res.message);
        }
    } catch (err) {
        console.error("Error fetching trace list:", err);
    } finally {
        UI.hideLoading();
    }
}

// ──────────────────────────────────────────────────────────
// UI HELPERS (AVATARS, BADGES, COLORS)
// ──────────────────────────────────────────────────────────
function getUserInitials(name) {
    if (!name) return 'S';
    const parts = name.trim().split(/\s+/);
    if (parts.length >= 2) {
        return (parts[0][0] + parts[1][0]).toUpperCase();
    }
    return name.substring(0, 2).toUpperCase();
}

function getAvatarColor(name) {
    if (!name) return '#6b7280'; // gray
    let hash = 0;
    for (let i = 0; i < name.length; i++) {
        hash = name.charCodeAt(i) + ((hash << 5) - hash);
    }
    const colors = ['#1e3a8a', '#1e40af', '#03543f', '#7e2f19', '#5b21b6', '#3b0764', '#0f766e', '#854d0e', '#9a3412'];
    const idx = Math.abs(hash) % colors.length;
    return colors[idx];
}

function renderUserBadge(nombre, rol) {
    const initials = getUserInitials(nombre);
    const avColor = getAvatarColor(nombre);
    const cleanRol = rol || 'sistema';
    
    let roleLabel = 'Sistema';
    let roleClass = 'badge-role-sistema';
    
    if (cleanRol === 'administrador_sistema') {
        roleLabel = 'Admin Sistema';
        roleClass = 'badge-role-admin-sistema';
    } else if (cleanRol === 'administrador') {
        roleLabel = 'Admin';
        roleClass = 'badge-role-admin';
    } else if (cleanRol === 'mecanico') {
        roleLabel = 'Mecánico';
        roleClass = 'badge-role-mecanico';
    }
    
    return `
        <div class="d-flex align-items-center gap-2">
            <div class="avatar-circle flex-shrink-0" style="background-color: ${avColor};">${_esc(initials)}</div>
            <div>
                <div class="fw-bold text-dark text-truncate" style="max-width: 140px;" title="${_esc(nombre || 'Sistema')}">${_esc(nombre || 'Sistema')}</div>
                <span class="badge-role ${roleClass}">${roleLabel}</span>
            </div>
        </div>
    `;
}

function getBadgeTrazabilidad(tipo) {
    const traceTypeClean = (tipo || 'ENTRADA').toLowerCase();
    
    const traceLabels = {
        'ALTA_INICIAL': 'Alta Inicial',
        'ALTA_HERRAMIENTA': 'Alta de Herramienta',
        'EDICION_HERRAMIENTA': 'Edición de Herramienta',
        'ASIGNACION': 'Asignación',
        'DESASIGNACION': 'Desasignación',
        'REASIGNACION': 'Reasignación',
        'PRESTAMO': 'Préstamo',
        'DEVOLUCION': 'Devolución',
        'PRESTAMO_HERRAMIENTA': 'Préstamo de Herramienta',
        'DEVOLUCION_HERRAMIENTA': 'Devolución de Herramienta',
        'HERRAMIENTA_DANADA': 'Herramienta Dañada',
        'HERRAMIENTA_EXTRAVIADA': 'Herramienta Extraviada',
        'REPARACION_HERRAMIENTA': 'Reparación de Herramienta',
        'RECUPERACION_HERRAMIENTA': 'Recuperación de Herramienta',
        'REPOSICION_HERRAMIENTA': 'Reposición de Herramienta',
        'REPARACION': 'Reparación',
        'REEMPLAZO': 'Reemplazo',
        'RECONCILIACION': 'Ajuste de Inventario',
        'BAJA': 'Baja de Herramienta',
        'ENTRADA': 'Entrada de Inventario',
        'SALIDA': 'Salida de Inventario',
        'ALTA_REFACCION': 'Alta de Refacción',
        'EDICION_REFACCION': 'Edición de Refacción',
        'ENTRADA_STOCK': 'Entrada de Stock',
        'SALIDA_STOCK': 'Salida de Stock',
        'AJUSTE_POSITIVO': 'Ajuste Positivo (+)',
        'AJUSTE_NEGATIVO': 'Ajuste Negativo (-)',
        'CORRECCION_ADMINISTRATIVA': 'Corrección Administrativa',
        'ALTA_UNIDAD': 'Alta de Unidad',
        'EDICION_UNIDAD': 'Edición de Unidad',
        'CAMBIO_ESTADO': 'Cambio de Estado',
        'MANTENIMIENTO': 'Mantenimiento',
        'EDICION_MANTENIMIENTO': 'Edición de Mantenimiento',
        'ELIMINACION_MANTENIMIENTO': 'Eliminación de Mantenimiento'
    };

    const traceLabel = traceLabels[tipo] || (tipo || 'ENTRADA').replace(/_/g, ' ');

    let icon = 'bi-tag-fill';
    if (['ALTA_INICIAL', 'ALTA_HERRAMIENTA', 'ALTA_REFACCION', 'ALTA_UNIDAD'].includes(tipo)) icon = 'bi-plus-circle';
    else if (['ENTRADA', 'ENTRADA_STOCK', 'AJUSTE_POSITIVO'].includes(tipo)) icon = 'bi-arrow-down-left';
    else if (['SALIDA', 'SALIDA_STOCK', 'AJUSTE_NEGATIVO', 'BAJA'].includes(tipo)) icon = 'bi-arrow-up-right';
    else if (['PRESTAMO', 'PRESTAMO_HERRAMIENTA', 'ASIGNACION', 'REASIGNACION'].includes(tipo)) icon = 'bi-box-arrow-up-right';
    else if (['DEVOLUCION', 'DEVOLUCION_HERRAMIENTA', 'DESASIGNACION'].includes(tipo)) icon = 'bi-arrow-counterclockwise';
    else if (['MANTENIMIENTO', 'REPARACION', 'REPARACION_HERRAMIENTA'].includes(tipo)) icon = 'bi-wrench-adjustable';
    else if (['EDICION_HERRAMIENTA', 'EDICION_REFACCION', 'EDICION_UNIDAD', 'EDICION_MANTENIMIENTO'].includes(tipo)) icon = 'bi-pencil-square';
    else if (['ELIMINACION_MANTENIMIENTO'].includes(tipo)) icon = 'bi-trash3';
    else if (['CORRECCION_ADMINISTRATIVA', 'RECONCILIACION', 'CAMBIO_ESTADO', 'HERRAMIENTA_EXTRAVIADA'].includes(tipo)) icon = 'bi-shield-exclamation';
    else if (['RECUPERACION_HERRAMIENTA'].includes(tipo)) icon = 'bi-check-circle-fill';
    else if (['REPOSICION_HERRAMIENTA'].includes(tipo)) icon = 'bi-cart-plus';

    return `
        <span class="badge-trace badge-trace-${_esc(traceTypeClean)}">
            <i class="bi ${icon}"></i>${_esc(traceLabel)}
        </span>
    `;
}

function getStockChangeIndicator(m) {
    const antes = parseInt(m.stock_antes) || 0;
    const despues = parseInt(m.stock_despues) || 0;
    const diff = despues - antes;
    
    if (diff > 0) {
        return `
            <div class="d-flex align-items-center gap-1">
                <span class="text-success fw-bold" style="font-size: 0.85rem;"><i class="bi bi-caret-up-fill me-1"></i>+${diff}</span>
                <span class="text-secondary small">(${antes} &rarr; <strong>${despues}</strong>)</span>
            </div>
        `;
    } else if (diff < 0) {
        return `
            <div class="d-flex align-items-center gap-1">
                <span class="text-danger fw-bold" style="font-size: 0.85rem;"><i class="bi bi-caret-down-fill me-1"></i>${diff}</span>
                <span class="text-secondary small">(${antes} &rarr; <strong>${despues}</strong>)</span>
            </div>
        `;
    } else {
        return `
            <div class="d-flex align-items-center gap-1">
                <span class="text-muted fw-semibold" style="font-size: 0.85rem;"><i class="bi bi-dash me-1"></i>0</span>
                <span class="text-secondary small">(${antes} &rarr; <strong>${despues}</strong>)</span>
            </div>
        `;
    }
}

// ──────────────────────────────────────────────────────────
// TABLE RENDERING
// ──────────────────────────────────────────────────────────
function renderTable(movimientos) {
    const tbody = document.getElementById('traceListBody');
    tbody.innerHTML = '';

    if (!movimientos || movimientos.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="8" class="text-center py-5 text-secondary">
                    <i class="bi bi-info-circle display-4 opacity-50 mb-3 d-block"></i>
                    No se encontraron movimientos registrados en la bitácora con los filtros aplicados.
                </td>
            </tr>
        `;
        return;
    }

    movimientos.forEach(m => {
        const tr = document.createElement('tr');
        tr.onclick = () => openDetailModal(m);

        let qtyFormatted = '';
        if (m.tipo_movimiento === 'entrada') {
            qtyFormatted = `<span class="text-success fw-bold">+${_esc(m.cantidad)}</span>`;
        } else if (m.tipo_movimiento === 'salida') {
            qtyFormatted = `<span class="text-danger fw-bold">-${_esc(m.cantidad)}</span>`;
        } else {
            qtyFormatted = `<span class="text-muted fw-bold">${_esc(m.cantidad)}</span>`;
        }

        tr.innerHTML = `
            <td class="ps-3 fw-semibold text-secondary">#${_esc(m.id_movimiento)}</td>
            <td>
                <div class="fw-semibold text-dark">${_esc(m.fecha)}</div>
                <div class="text-secondary small">${_esc(m.hora)}</div>
            </td>
            <td>
                <div class="fw-bold text-dark text-truncate" style="max-width: 220px;" title="${_esc(m.nombre_refaccion || 'Refacción Eliminada')}">${_esc(m.nombre_refaccion || 'Refacción Eliminada')}</div>
                <div class="text-secondary small">Parte: ${_esc(m.numero_parte || 'S/N')}</div>
            </td>
            <td>${getBadgeTrazabilidad(m.tipo_trazabilidad)}</td>
            <td style="text-align: right;">${qtyFormatted}</td>
            <td>${getStockChangeIndicator(m)}</td>
            <td>${renderUserBadge(m.nombre_usuario, m.rol_usuario)}</td>
            <td class="text-center">
                <button class="btn btn-sm btn-link p-0 text-primary fs-5" aria-label="Ver detalle">
                    <i class="bi bi-eye-fill"></i>
                </button>
            </td>
        `;
        tbody.appendChild(tr);
    });
}

// ──────────────────────────────────────────────────────────
// TIMELINE RENDERING
// ──────────────────────────────────────────────────────────
function renderTimeline(movimientos) {
    const container = document.getElementById('timelineContainerBody');
    container.innerHTML = '';

    if (!movimientos || movimientos.length === 0) {
        container.innerHTML = `
            <div class="text-center py-5 text-secondary">
                <i class="bi bi-info-circle display-4 opacity-50 mb-3 d-block"></i>
                No se encontraron movimientos registrados en la bitácora con los filtros aplicados.
            </div>
        `;
        return;
    }

    movimientos.forEach(m => {
        const item = document.createElement('div');
        item.className = 'timeline-item';
        
        let borderClass = 'border-primary';
        let iconHtml = '🔵';
        
        const tt = m.tipo_trazabilidad;
        if (['ENTRADA', 'AJUSTE_POSITIVO', 'ALTA_INICIAL'].includes(tt)) {
            borderClass = 'border-success';
            iconHtml = '<span class="text-success" style="font-size: 0.6rem;">&bull;</span>';
        } else if (['SALIDA', 'AJUSTE_NEGATIVO', 'MANTENIMIENTO', 'EDICION_MANTENIMIENTO'].includes(tt)) {
            borderClass = 'border-danger';
            iconHtml = '<span class="text-danger" style="font-size: 0.6rem;">&bull;</span>';
        } else if (tt === 'CORRECCION_ADMINISTRATIVA') {
            borderClass = 'border-dark';
            iconHtml = '<span class="text-dark" style="font-size: 0.6rem;">&bull;</span>';
        } else if (['DEVOLUCION', 'ELIMINACION_MANTENIMIENTO'].includes(tt)) {
            borderClass = 'border-info';
            iconHtml = '<span class="text-info" style="font-size: 0.6rem;">&bull;</span>';
        }

        item.innerHTML = `
            <div class="timeline-circle ${borderClass}">${iconHtml}</div>
            <div class="timeline-card" style="cursor: pointer;">
                <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-2 mb-2">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <strong class="text-dark">#${_esc(m.id_movimiento)}</strong>
                        ${getBadgeTrazabilidad(m.tipo_trazabilidad)}
                        <span class="text-secondary small">| ${_esc(m.fecha)} a las ${_esc(m.hora)}</span>
                    </div>
                    <div>${getStockChangeIndicator(m)}</div>
                </div>
                <div class="row g-2 align-items-center mt-1">
                    <div class="col-md-7">
                        <div class="fw-bold text-dark fs-6"><i class="bi bi-box-seam me-1"></i>${_esc(m.nombre_refaccion || 'Refacción Eliminada')}</div>
                        <div class="text-secondary small">Cód: ${_esc(m.numero_parte || 'S/N')} · Motivo: ${_esc(m.motivo || 'No indicado')}</div>
                    </div>
                    <div class="col-md-5 d-flex justify-content-md-end">
                        ${renderUserBadge(m.nombre_usuario, m.rol_usuario)}
                    </div>
                </div>
            </div>
        `;
        
        item.querySelector('.timeline-card').onclick = () => openDetailModal(m);
        container.appendChild(item);
    });
}

function renderPagination(total) {
    const paginationControls = document.getElementById('paginationControls');
    paginationControls.innerHTML = '';

    const totalPages = Math.ceil(total / limit);
    if (totalPages <= 1) return;

    // Previous Button
    const prevLi = document.createElement('li');
    prevLi.className = `page-item ${currentPage === 1 ? 'disabled' : ''}`;
    prevLi.innerHTML = `<button class="page-link rounded-pill px-3" onclick="fetchMovements(${currentPage - 1})" aria-label="Anterior">&laquo;</button>`;
    paginationControls.appendChild(prevLi);

    // Page Numbers
    const startPage = Math.max(1, currentPage - 2);
    const endPage = Math.min(totalPages, currentPage + 2);

    for (let i = startPage; i <= endPage; i++) {
        const li = document.createElement('li');
        li.className = `page-item mx-1 ${i === currentPage ? 'active' : ''}`;
        li.innerHTML = `<button class="page-link rounded-circle d-flex align-items-center justify-content-center" style="width: 32px; height: 32px;" onclick="fetchMovements(${i})">${i}</button>`;
        paginationControls.appendChild(li);
    }

    // Next Button
    const nextLi = document.createElement('li');
    nextLi.className = `page-item ${currentPage === totalPages ? 'disabled' : ''}`;
    nextLi.innerHTML = `<button class="page-link rounded-pill px-3" onclick="fetchMovements(${currentPage + 1})" aria-label="Siguiente">&raquo;</button>`;
    paginationControls.appendChild(nextLi);
}

// ──────────────────────────────────────────────────────────
// MODAL DETALLE PREMIUM
// ──────────────────────────────────────────────────────────
function openDetailModal(m) {
    document.getElementById('detId').textContent = m.id_movimiento;
    document.getElementById('detFechaHora').textContent = `${m.fecha} a las ${m.hora}`;
    document.getElementById('detTipoBadge').innerHTML = getBadgeTrazabilidad(m.tipo_trazabilidad);
    document.getElementById('detRefaccion').textContent = m.nombre_refaccion || 'Refacción Eliminada';
    document.getElementById('detRefDetail').textContent = `Código de parte: ${m.numero_parte || 'S/N'} · Código interno: ${m.numero_interno || 'S/N'}`;
    
    // Qty change
    const symbol = m.tipo_movimiento === 'entrada' ? '+' : (m.tipo_movimiento === 'salida' ? '-' : '');
    const colorClass = m.tipo_movimiento === 'entrada' ? 'text-success' : (m.tipo_movimiento === 'salida' ? 'text-danger' : 'text-muted');
    document.getElementById('detCantidad').innerHTML = `<span class="${colorClass} fw-bold">${symbol}${_esc(m.cantidad)} unidades</span>`;
    
    document.getElementById('detStockAntesDespues').innerHTML = `
        <span class="text-secondary">Antes: ${_esc(m.stock_antes)}</span>
        <i class="bi bi-arrow-right mx-2 text-primary"></i>
        <span class="text-dark fw-bold">Después: ${_esc(m.stock_despues)}</span>
    `;

    document.getElementById('detUsuario').textContent = m.nombre_usuario || 'Proceso Automático';
    document.getElementById('detRol').textContent = (m.rol_usuario || 'Sistema / Trigger').replace(/_/g, ' ').toUpperCase();
    document.getElementById('detOrigenModulo').textContent = `${m.origen} (Módulo: ${m.modulo || 'General'})`;

    // Relations
    document.getElementById('detUnidad').textContent = m.nombre_unidad 
        ? `${m.nombre_unidad} [Eco: ${m.placas || 'S/P'}]` 
        : 'Ninguna unidad asociada';

    const svcContainer = document.getElementById('detServicioContainer');
    if (m.id_servicio) {
        svcContainer.classList.remove('d-none');
        document.getElementById('detServicio').innerHTML = `
            <a href="servicios.html?id=${encodeURIComponent(m.id_servicio)}" class="text-decoration-none fw-bold">
                <i class="bi bi-wrench-adjustable me-1"></i>#${_esc(m.id_servicio)} - ${_esc(m.concepto_servicio || 'Ver Detalle')}
            </a>
        `;
    } else {
        svcContainer.classList.add('d-none');
    }

    const obsText = (m.motivo ? m.motivo : '') + 
                    (m.observaciones ? "\n\nObservaciones adicionales:\n" + m.observaciones : '');
    document.getElementById('detObservaciones').textContent = obsText.trim() || 'Sin observaciones registradas.';

    document.getElementById('movimientoDetailModal').classList.add('active');
}

function closeDetailModal() {
    document.getElementById('movimientoDetailModal').classList.remove('active');
}

// ──────────────────────────────────────────────────────────
// FILTERS & QUICK FILTER TABS
// ──────────────────────────────────────────────────────────
function toggleView(view) {
    activeView = view;
    
    const btnTable = document.getElementById('btnViewTable');
    const btnTimeline = document.getElementById('btnViewTimeline');
    
    const wrapperTable = document.getElementById('tableViewWrapper');
    const wrapperTimeline = document.getElementById('timelineViewWrapper');
    
    if (view === 'table') {
        btnTable.classList.add('active');
        btnTimeline.classList.remove('active');
        wrapperTable.classList.remove('d-none');
        wrapperTimeline.classList.add('d-none');
        renderTable(currentMovements);
    } else {
        btnTable.classList.remove('active');
        btnTimeline.classList.add('active');
        wrapperTable.classList.add('d-none');
        wrapperTimeline.classList.remove('d-none');
        renderTimeline(currentMovements);
    }
}

function setCategory(category) {
    currentCategory = category;

    // Reset Form
    document.getElementById('filterForm').reset();
    
    // Toggle fields visibility
    const filterGroups = document.querySelectorAll('.filter-group');
    filterGroups.forEach(group => {
        const groups = group.getAttribute('data-groups').split(',');
        if (groups.includes(category) || groups.includes('all')) {
            group.classList.remove('d-none');
        } else {
            group.classList.add('d-none');
        }
    });

    // Special defaults per category
    if (category === 'auditoria') {
        document.getElementById('filterTipo').value = 'CORRECCION_ADMINISTRATIVA';
    } else if (category === 'mantenimientos') {
        document.getElementById('filterTipo').value = 'MANTENIMIENTO';
    }

    fetchMovements(1);
}

function applyFilters() {
    fetchMovements(1);
}

function resetFilters() {
    document.getElementById('filterForm').reset();
    if (currentCategory === 'auditoria') {
        document.getElementById('filterTipo').value = 'CORRECCION_ADMINISTRATIVA';
    } else if (currentCategory === 'mantenimientos') {
        document.getElementById('filterTipo').value = 'MANTENIMIENTO';
    }
    fetchMovements(1);
}

// ──────────────────────────────────────────────────────────
// EXPORTING TOOL (CSV, EXCEL, PRINT PDF)
// ──────────────────────────────────────────────────────────
async function exportData(format) {
    // 1. Fetch current filters from form
    const q = document.getElementById('searchQuery').value;
    const idRef = document.getElementById('filterRefaccion').value;
    const idUser = document.getElementById('filterUsuario').value;
    const tipo = document.getElementById('filterTipo').value;
    const idUnit = document.getElementById('filterUnidad').value;
    const fInicio = document.getElementById('fechaInicio').value;
    const fFin = document.getElementById('fechaFin').value;
    const orderBy = document.getElementById('orderBy').value;

    // Use export=1 parameter to fetch all matching records without pagination limits
    const params = new URLSearchParams({
        category: currentCategory || 'refacciones',
        export: 1,
        order_by: orderBy
    });

    if (q) params.append('q', q);
    if (idRef) params.append('id_refaccion', idRef);
    if (idUser) params.append('id_usuario', idUser);
    if (tipo) params.append('tipo_trazabilidad', tipo);
    if (idUnit) params.append('id_unidad', idUnit);
    if (fInicio) params.append('fecha_inicio', fInicio);
    if (fFin) params.append('fecha_fin', fFin);

    try {
        UI.showLoading();
        const res = await API.get('/trazabilidad/movimientos.php?' + params.toString());
        const dataList = (res.data && res.data.movimientos) ? res.data.movimientos : ((res.data && res.data.items) ? res.data.items : []);
        if (!res.success || !dataList || dataList.length === 0) {
            alert('No se encontraron registros para exportar con los filtros seleccionados.');
            return;
        }
        
        const data = dataList;
        
        if (format === 'csv' || format === 'excel') {
            generateExcelOrCsv(data, format);
        } else if (format === 'pdf') {
            generatePrintPdf(data);
        }
        
    } catch (e) {
        console.error(e);
        alert('Error al exportar datos.');
    } finally {
        UI.hideLoading();
    }
}

function generateExcelOrCsv(data, format) {
    // BOM UTF-8 for Excel support
    let contentStr = "\uFEFF";
    
    // Header
    const headers = ["Folio", "Fecha", "Hora", "Refaccion", "Numero de Parte", "Tipo Trazabilidad", "Tipo Movimiento", "Cantidad", "Stock Antes", "Stock Despues", "Usuario", "Rol", "Unidad", "Modulo", "Motivo/Observaciones"];
    contentStr += headers.map(h => `"${h.replace(/"/g, '""')}"`).join(",") + "\n";
    
    // Rows
    data.forEach(m => {
        const row = [
            m.id_movimiento,
            m.fecha,
            m.hora,
            m.nombre_refaccion || 'Refacción Eliminada',
            m.numero_parte || '',
            m.tipo_trazabilidad,
            m.tipo_movimiento,
            m.cantidad,
            m.stock_antes,
            m.stock_despues,
            m.nombre_usuario || 'Sistema',
            m.rol_usuario || '',
            m.nombre_unidad || '',
            m.modulo || '',
            (m.motivo || '') + ' ' + (m.observaciones || '')
        ];
        contentStr += row.map(v => `"${(v + '').replace(/"/g, '""').replace(/\r?\n/g, ' ')}"`).join(",") + "\n";
    });
    
    const mime = format === 'csv' ? 'text/csv;charset=utf-8;' : 'application/vnd.ms-excel;charset=utf-8;';
    const blob = new Blob([contentStr], { type: mime });
    const url = URL.createObjectURL(blob);
    
    const link = document.createElement("a");
    link.setAttribute("href", url);
    
    const filename = `Trazabilidad_Inventario_${new Date().toISOString().split('T')[0]}.${format === 'csv' ? 'csv' : 'csv'}`;
    link.setAttribute("download", filename);
    link.style.visibility = 'hidden';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

function generatePrintPdf(data) {
    const printWindow = window.open('', '_blank');
    
    let rowsHtml = '';
    rowsHtml += `
            <tr>
                <td>#${_esc(m.id_movimiento)}</td>
                <td>${_esc(m.fecha)} ${_esc(m.hora)}</td>
                <td><strong>${_esc(m.nombre_refaccion || 'Refacción Eliminada')}</strong><br><small>${_esc(m.numero_parte || '')}</small></td>
                <td><span style="font-size: 0.8rem; text-transform: uppercase;">${_esc(String(m.tipo_trazabilidad || '').replace(/_/g, ' '))}</span></td>
                <td style="text-align: right; font-weight: bold;">${m.tipo_movimiento === 'entrada' ? '+' : '-'}${_esc(m.cantidad)}</td>
                <td style="text-align: center;">${_esc(m.stock_antes)} &rarr; ${_esc(m.stock_despues)}</td>
                <td>${_esc(m.nombre_usuario || 'Sistema')}<br><small>${_esc((m.rol_usuario || '').replace(/_/g, ' ').toUpperCase())}</small></td>
                <td>${_esc(m.motivo || '')}</td>
            </tr>
        `;
    
    const html = `
        <!DOCTYPE html>
        <html>
        <head>
            <title>Reporte de Auditoría de Inventarios - SIGMURH</title>
            <style>
                body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; color: #333; margin: 20px; }
                h1 { color: #7E2819; margin-bottom: 5px; }
                h3 { color: #666; margin-top: 0; font-weight: normal; }
                table { width: 100%; border-collapse: collapse; margin-top: 20px; font-size: 0.85rem; }
                th, td { border: 1px solid #ddd; padding: 10px; text-align: left; }
                th { background-color: #f5f5f5; font-weight: bold; color: #444; }
                tr:nth-child(even) { background-color: #fafafa; }
                .footer { margin-top: 30px; font-size: 0.8rem; color: #888; text-align: right; border-top: 1px solid #eee; padding-top: 10px; }
            </style>
        </head>
        <body>
            <h1>SIGMURH - ERP de Construcción</h1>
            <h3>Reporte Oficial de Auditoría y Trazabilidad de Inventario (Refacciones)</h3>
            <p>Generado el: ${new Date().toLocaleString()} | Total registros: ${data.length}</p>
            <table>
                <thead>
                    <tr>
                        <th>Folio</th>
                        <th>Fecha/Hora</th>
                        <th>Refacción</th>
                        <th>Movimiento</th>
                        <th style="text-align: right;">Cant</th>
                        <th style="text-align: center;">Stock A &rarr; D</th>
                        <th>Usuario</th>
                        <th>Observaciones / Motivo</th>
                    </tr>
                </thead>
                <tbody>
                    ${rowsHtml}
                </tbody>
            </table>
            <div class="footer">
                Sistema SIGMURH v1.2.8 - SIGMURH
            </div>
            <script>
                window.onload = function() {
                    window.print();
                    // window.close();
                }
            </script>
        </body>
        </html>
    `;
    
    printWindow.document.open();
    printWindow.document.write(html);
    printWindow.document.close();
}

// ──────────────────────────────────────────────────────────
// SELF-HEALING DATABASE AUDIT
// ──────────────────────────────────────────────────────────
async function runInventoryAudit() {
    if (userRole !== 'administrador_sistema') {
        alert("No tienes permisos para realizar esta acción.");
        return;
    }

    if (!confirm("¿Está seguro de que desea ejecutar la auditoría de inventario?\n\nEste proceso comprobará la integridad del stock físico frente a la bitácora de movimientos y auto-corregirá cualquier desfase de forma inmediata.")) {
        return;
    }

    // Show loading spinner
    const btnAudit = document.getElementById('btnRunAudit');
    const originalHtml = btnAudit.innerHTML;
    btnAudit.disabled = true;
    btnAudit.innerHTML = `<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Auditando...`;

    try {
        const res = await API.post('/refacciones/auditar_inventario.php');
        if (res.success) {
            let msg = `Auditoría completada exitosamente.\n\n` +
                      `· Refacciones revisadas: ${res.data.total_revisadas}\n` +
                      `· Discrepancias corregidas: ${res.data.total_corregidas}`;
            
            if (res.data.total_corregidas > 0) {
                msg += `\n\nDetalle de correcciones:`;
                res.data.correcciones.forEach(c => {
                    msg += `\n- ${c.nombre}: stock anterior: ${c.stock_en_ledger_anterior} -> stock actual: ${c.stock_en_tabla} (Diferencia: ${c.diferencia > 0 ? '+' : ''}${c.diferencia})`;
                });
            }
            alert(msg);
            
            // Reload statistics and log
            await fetchStats();
            fetchMovements(1); 
        } else {
            alert(res.message || 'Error al ejecutar auditoría');
        }
    } catch (err) {
        console.error(err);
        alert('Error de red al ejecutar la auditoría de inventario.');
    } finally {
        btnAudit.disabled = false;
        btnAudit.innerHTML = originalHtml;
    }
}
