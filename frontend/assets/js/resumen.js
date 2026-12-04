/**
 * Centro de Inteligencia (Dashboard Analítico & Trazabilidad) Logic
 * SIGMURH v1.2.8
 */

// Global state for Dashboard
const charts = {
    mant: null,
    costos: null,
    herr: null,
    refacc: null
};

function _esc(str) {
    if (str == null) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

const themeColors = {
    primary: '#A93720',
    primaryHover: '#832A1B',
    blue: '#3B82F6',
    green: '#10B981',
    orange: '#F59E0B',
    red: '#EF4444',
    gray: '#6B7280',
    lightGray: '#E5E7EB'
};

const inversionCharts = {
    dist: null,
    tipos: null
};

// Global state for Trazabilidad
let currentPage = 1;
const limit = 50;
let currentUser = null;
let userRole = '';
let activeView = 'table';
let currentMovements = [];
let activeQuickFilter = '';
let currentCategory = 'refacciones';
let trazabilidadInitialized = false;

// ──────────────────────────────────────────────────────────
// CORE INITIALIZATION (DOMContentLoaded)
// ──────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', async () => {
    Auth.checkRoleAccess(['administrador_sistema', 'administrador', 'mecanico']);
    currentUser = Auth.getUser();
    if (!currentUser) return;
    
    userRole = currentUser.rol;

    // Show Run Audit button only to administrador_sistema
    if (userRole === 'administrador_sistema') {
        const btnAudit = document.getElementById('btnRunAudit');
        if (btnAudit) btnAudit.classList.remove('d-none');
        const mobileBtnAudit = document.getElementById('mobileBtnRunAudit');
        if (mobileBtnAudit) mobileBtnAudit.classList.remove('d-none');
    }

    // Show Usuarios tab to admins
    if (userRole === 'administrador_sistema' || userRole === 'administrador') {
        const tabUsers = document.getElementById('tabContainerUsuarios');
        if (tabUsers) tabUsers.classList.remove('d-none');
    }

    // Handle dashboard dates & reloading
    const inputInicio = document.getElementById('global_fecha_inicio');
    const inputFin = document.getElementById('global_fecha_fin');
    const btnActualizar = document.getElementById('btnActualizarDash');

    // Default dates: 1 month prior to today up to today
    const today = new Date();
    const lastMonth = new Date(today);
    lastMonth.setMonth(today.getMonth() - 1);
    
    const formatDateStr = (d) => d.toISOString().split('T')[0];
    
    if (inputInicio && !inputInicio.value) inputInicio.value = formatDateStr(lastMonth);
    if (inputFin && !inputFin.value) inputFin.value = formatDateStr(today);

    // Load initial dashboard data
    await loadDashboardData();

    // Listeners for dashboard data reload
    let debounceTimer;
    const reloadWithDebounce = () => {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(loadDashboardData, 500);
    };

    if (inputInicio) inputInicio.addEventListener('change', reloadWithDebounce);
    if (inputFin) inputFin.addEventListener('change', reloadWithDebounce);
    if (btnActualizar) btnActualizar.addEventListener('click', loadDashboardData);

    // Costo popover (position:fixed anchored to body)
    const costoPopover = document.createElement('div');
    costoPopover.id = 'kpi-costo-popover';
    costoPopover.textContent = '$0.00';
    costoPopover.style.position = 'fixed';
    document.body.appendChild(costoPopover);

    const costoIcon = document.getElementById('kpi-costo-icon');
    if (costoIcon) {
        costoIcon.style.cursor = 'pointer';
        costoIcon.addEventListener('click', (e) => {
            e.stopPropagation();
            if (costoPopover.classList.contains('visible')) {
                costoPopover.classList.remove('visible');
                return;
            }
            const rect = costoIcon.getBoundingClientRect();
            costoPopover.style.left = (rect.left + rect.width / 2) + 'px';
            costoPopover.style.top  = (rect.top + window.scrollY - 14) + 'px';
            costoPopover.style.transform = 'translateX(-50%) translateY(-100%)';
            costoPopover.classList.add('visible');
        });
    }

    document.addEventListener('click', () => {
        costoPopover.classList.remove('visible');
    });

    const btnLogout = document.getElementById('btnLogout');
    if (btnLogout) {
        btnLogout.addEventListener('click', (e) => {
            e.preventDefault();
            Auth.logout();
        });
    }
    // Route parameter check to open Trazabilidad tab directly
    const urlParams = new URLSearchParams(window.location.search);
    const targetTab = urlParams.get('tab');
    if (targetTab === 'trazabilidad') {
        await switchResumenTab('trazabilidad');
    }
});

// ──────────────────────────────────────────────────────────
// DASHBOARD EXECUTIVE FUNCTIONS
// ──────────────────────────────────────────────────────────
function formatCompact(value) {
    const abs = Math.abs(value);
    if (abs >= 1_000_000) {
        return '$' + (value / 1_000_000).toFixed(1).replace(/\.0$/, '') + 'M';
    } else if (abs >= 10_000) {
        return '$' + (value / 1_000).toFixed(1).replace(/\.0$/, '') + 'K';
    } else {
        return new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN', maximumFractionDigits: 0 }).format(value);
    }
}

function formatCurrency(value) {
    return new Intl.NumberFormat('es-MX', {
        style: 'currency',
        currency: 'MXN',
        maximumFractionDigits: 2
    }).format(Number(value) || 0);
}

function closeInversionModal(event) {
    if (!event || event.target.id === 'invModal') {
        document.getElementById('invModal')?.classList.remove('open');
    }
}

async function openInversionModal() {
    const dashboardData = window._dashboardData;
    if (!dashboardData) {
        UI.showToast('Aun no hay datos del dashboard para mostrar.', 'warning');
        return;
    }

    const inicio = document.getElementById('global_fecha_inicio').value;
    const fin = document.getElementById('global_fecha_fin').value;
    const costos = dashboardData.graficas?.costos_mantenimiento || {};
    const manoObra = Number(costos.mano_obra) || 0;
    const refacciones = Number(costos.refacciones) || 0;
    const total = Number(costos.total) || (manoObra + refacciones);
    const servicios = Number(dashboardData.kpis?.mantenimientos) || 0;
    const pctMano = total > 0 ? Math.round((manoObra / total) * 100) : 0;
    const pctRefacciones = total > 0 ? 100 - pctMano : 0;

    document.getElementById('inv-modal-periodo').textContent = `Periodo: ${inicio} al ${fin}`;
    document.getElementById('inv-modal-total').textContent = formatCurrency(total);
    document.getElementById('inv-pill-mano').textContent = formatCurrency(manoObra);
    document.getElementById('inv-pill-refacc').textContent = formatCurrency(refacciones);
    document.getElementById('inv-pill-serv').textContent = servicios.toLocaleString('es-MX');
    document.getElementById('inv-pct-mano').textContent = `${pctMano}%`;
    document.getElementById('inv-pct-refacc').textContent = `${pctRefacciones}%`;
    document.getElementById('inv-bar-mano').style.width = `${pctMano}%`;

    document.getElementById('invModal').classList.add('open');

    Object.keys(inversionCharts).forEach(key => {
        if (inversionCharts[key]) {
            inversionCharts[key].destroy();
            inversionCharts[key] = null;
        }
    });

    let costosPorTipo = {};
    try {
        const res = await API.get(`/reportes/mantenimientos.php?fecha_inicio=${inicio}&fecha_fin=${fin}`);
        const mantenimientos = Array.isArray(res?.data) ? res.data : [];
        mantenimientos.forEach(item => {
            const tipo = item.tipo_mantenimiento || 'Sin tipo';
            const costo = Number(item.costo_total) || 0;
            costosPorTipo[tipo] = (costosPorTipo[tipo] || 0) + costo;
        });
    } catch (error) {
        console.error('Error loading investment detail', error);
        costosPorTipo = {};
    }

    const tiposLabels = Object.keys(costosPorTipo);
    const tiposData = tiposLabels.map(tipo => costosPorTipo[tipo]);
    if (tiposLabels.length === 0) {
        tiposLabels.push('Sin datos');
        tiposData.push(0);
    }

    const distCtx = document.getElementById('invChartDist').getContext('2d');
    if (inversionCharts.dist) {
        inversionCharts.dist.destroy();
    }
    inversionCharts.dist = new Chart(distCtx, {
        type: 'doughnut',
        data: {
            labels: ['Mano de Obra', 'Refacciones'],
            datasets: [{
                data: [manoObra, refacciones],
                backgroundColor: [themeColors.blue, themeColors.orange],
                borderWidth: 0
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'bottom' },
                tooltip: { callbacks: { label: ctx => `${ctx.label}: ${formatCurrency(ctx.raw)}` } }
            },
            cutout: '68%'
        }
    });

    const tiposCtx = document.getElementById('invChartTipos').getContext('2d');
    if (inversionCharts.tipos) {
        inversionCharts.tipos.destroy();
    }
    inversionCharts.tipos = new Chart(tiposCtx, {
        type: 'bar',
        data: {
            labels: tiposLabels,
            datasets: [{
                label: 'Costo',
                data: tiposData,
                backgroundColor: [themeColors.primary, themeColors.orange, themeColors.blue, themeColors.green],
                borderRadius: 8
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            indexAxis: 'y',
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { label: ctx => formatCurrency(ctx.raw) } }
            },
            scales: {
                x: { beginAtZero: true, ticks: { callback: val => formatCompact(val) } },
                y: { grid: { display: false } }
            }
        }
    });
}

function animateValue(obj, start, end, duration, isCurrency = false) {
    if (!obj) return;
    let startTimestamp = null;
    const step = (timestamp) => {
        if (!startTimestamp) startTimestamp = timestamp;
        const progress = Math.min((timestamp - startTimestamp) / duration, 1);
        const easeProgress = progress * (2 - progress); 
        const current = Math.floor(easeProgress * (end - start) + start);
        
        if (isCurrency) {
            obj.innerHTML = formatCompact(current);
        } else {
            obj.innerHTML = current.toLocaleString('es-MX');
        }
        
        if (progress < 1) {
            window.requestAnimationFrame(step);
        } else {
            if (isCurrency) {
                obj.innerHTML = formatCompact(end);
            } else {
                obj.innerHTML = end.toLocaleString('es-MX');
            }
        }
    };
    window.requestAnimationFrame(step);
}

async function loadDashboardData() {
    const inicio = document.getElementById('global_fecha_inicio').value;
    const fin = document.getElementById('global_fecha_fin').value;

    if (!inicio || !fin) return;

    document.getElementById('printDateRange').textContent = `Periodo del reporte: ${inicio} al ${fin}`;
    document.getElementById('printCurrentDate').textContent = new Date().toLocaleDateString('es-MX');

    const kpiValues = document.querySelectorAll('.kpi-value');
    kpiValues.forEach(el => {
        el.innerHTML = '<div class="skeleton skeleton-text" style="height: 1.5rem; width: 50%; margin:0;"></div>';
    });

    try {
        const res = await API.get(`/reportes/dashboard_resumen.php?fecha_inicio=${inicio}&fecha_fin=${fin}`);
        if (res.success && res.data) {
            renderDashboard(res.data);
        }
    } catch (error) {
        console.error("Error loading dashboard", error);
    }
}

function renderDashboard(data) {
    animateValue(document.getElementById('kpi-mant'), 0, data.kpis.mantenimientos, 1000);
    animateValue(document.getElementById('kpi-costo'), 0, data.kpis.costo_total, 1200, true);

    window._dashboardData = data;

    animateValue(document.getElementById('kpi-herr-prestadas'), 0, data.kpis.herramientas_prestadas, 1000);
    animateValue(document.getElementById('kpi-herr-danadas'), 0, data.kpis.herramientas_danadas, 1000);
    animateValue(document.getElementById('kpi-stock'), 0, data.kpis.stock_bajo, 1000);
    
    const unidadesStr = `${_esc(data.kpis.unidades_activas)} <span style="font-size: 1rem; color: #9CA3AF; font-weight: 500;">/ ${_esc(data.kpis.unidades_inactivas)} inact</span>`;
    animateValue(document.getElementById('kpi-unidades'), 0, data.kpis.unidades_activas, 1000);
    setTimeout(() => { document.getElementById('kpi-unidades').innerHTML = unidadesStr; }, 1050);

    Object.keys(charts).forEach(key => {
        if (charts[key]) {
            charts[key].destroy();
            charts[key] = null;
        }
    });

    Chart.defaults.font.family = "'Inter', sans-serif";
    Chart.defaults.color = "#6B7280";

    const ctxMant = document.getElementById('chartMantTipos').getContext('2d');
    const mantLabels = data.graficas.mantenimientos_tipo.map(i => i.tipo_mantenimiento);
    const mantData = data.graficas.mantenimientos_tipo.map(i => i.total);
    
    if (mantData.length === 0) { mantLabels.push('Sin datos'); mantData.push(1); }

    charts.mant = new Chart(ctxMant, {
        type: 'doughnut',
        data: {
            labels: mantLabels,
            datasets: [{
                data: mantData,
                backgroundColor: [themeColors.primary, themeColors.orange, themeColors.blue, themeColors.green],
                borderWidth: 0,
                hoverOffset: 4
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { position: 'bottom' } },
            cutout: '70%'
        }
    });

    const ctxCostos = document.getElementById('chartCostos').getContext('2d');
    charts.costos = new Chart(ctxCostos, {
        type: 'bar',
        data: {
            labels: ['Mano de Obra', 'Refacciones', 'Total'],
            datasets: [{
                label: 'Inversión ($)',
                data: [
                    data.graficas.costos_mantenimiento.mano_obra,
                    data.graficas.costos_mantenimiento.refacciones,
                    data.graficas.costos_mantenimiento.total
                ],
                backgroundColor: [themeColors.blue, themeColors.orange, themeColors.green],
                borderRadius: 6
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: { legend: { display: false } },
            scales: {
                y: { beginAtZero: true, grid: { borderDash: [4, 4] } },
                x: { grid: { display: false } }
            }
        }
    });

    const ctxHerr = document.getElementById('chartHerramientas').getContext('2d');
    const labelMap = {
        'disponible': 'Disponible',
        'prestada': 'Prestada',
        'asignada_empleado': 'Asignada a Empleado',
        'mantenimiento': 'En Mantenimiento',
        'danada': 'Dañada',
        'extraviada': 'Extraviada',
        'baja': 'Baja'
    };
    const herrLabels = data.graficas.herramientas_estado.map(i => {
        const key = (i.estado_herramienta || i.estado || '').toLowerCase();
        return labelMap[key] || (key ? key.replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase()) : 'Desconocido');
    });
    const herrData = data.graficas.herramientas_estado.map(i => i.total);
    
    if (herrData.length === 0) { herrLabels.push('Sin datos'); herrData.push(1); }

    charts.herr = new Chart(ctxHerr, {
        type: 'polarArea',
        data: {
            labels: herrLabels,
            datasets: [{
                data: herrData,
                backgroundColor: [
                    'rgba(16, 185, 129, 0.7)',
                    'rgba(245, 158, 11, 0.7)',
                    'rgba(239, 68, 68, 0.7)',
                    'rgba(99, 102, 241, 0.7)'
                ],
                borderWidth: 1
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { position: 'bottom' } }
        }
    });

    const ctxRef = document.getElementById('chartRefacciones').getContext('2d');
    const refLabels = data.graficas.movimiento_refacciones.map(i => i.fecha);
    const refEntradas = data.graficas.movimiento_refacciones.map(i => i.entradas);
    const refSalidas = data.graficas.movimiento_refacciones.map(i => i.salidas);

    charts.refacc = new Chart(ctxRef, {
        type: 'line',
        data: {
            labels: refLabels,
            datasets: [
                {
                    label: 'Entradas',
                    data: refEntradas,
                    borderColor: themeColors.green,
                    backgroundColor: 'rgba(16, 185, 129, 0.1)',
                    borderWidth: 2,
                    tension: 0.3,
                    fill: true
                },
                {
                    label: 'Salidas',
                    data: refSalidas,
                    borderColor: themeColors.primary,
                    backgroundColor: 'rgba(169, 55, 32, 0.1)',
                    borderWidth: 2,
                    tension: 0.3,
                    fill: true
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: { legend: { position: 'top' } },
            scales: {
                y: { beginAtZero: true, grid: { borderDash: [4, 4] } },
                x: { grid: { display: false } }
            }
        }
    });
}

// ──────────────────────────────────────────────────────────
// TAB SWITCHING HANDLER
// ──────────────────────────────────────────────────────────
async function switchResumenTab(tabName) {
    document.querySelectorAll('#resumenTabs .nav-link').forEach(btn => {
        btn.classList.remove('active');
    });
    const activeBtn = document.getElementById(`tab-btn-${tabName}`);
    if (activeBtn) activeBtn.classList.add('active');

    const dashboardPanel = document.getElementById('panel-dashboard');
    const trazabilidadPanel = document.getElementById('panel-trazabilidad');

    if (tabName === 'dashboard') {
        if (dashboardPanel) dashboardPanel.classList.remove('d-none');
        if (trazabilidadPanel) trazabilidadPanel.classList.add('d-none');
    } else {
        if (dashboardPanel) dashboardPanel.classList.add('d-none');
        if (trazabilidadPanel) trazabilidadPanel.classList.remove('d-none');
        
        // Lazy initialize trazabilidad UI and data
        if (!trazabilidadInitialized) {
            trazabilidadInitialized = true;
            await loadFilterDropdowns();
            setCategory('refacciones');
            await fetchStats();
        }
    }
}

// ──────────────────────────────────────────────────────────
// TRAZABILIDAD (AUDIT TRAIL) LOGIC
// ──────────────────────────────────────────────────────────
async function loadFilterDropdowns() {

    try {
        const res = await API.get('/unidades/listar.php');
        const selectUnit = document.getElementById('filterUnidad');
        if (res.success && res.data && res.data.unidades && selectUnit) {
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

    const selectUser = document.getElementById('filterUsuario');
    if (selectUser) {
        if (userRole === 'administrador_sistema' || userRole === 'administrador' || userRole === 'nube') {
            try {
                let url = '/usuarios/listar.php';

                // Contexto de centro operativo:
                // - 'administrador' usa su propio centro; el backend lo resuelve desde la sesión.
                // - 'administrador_sistema' / 'nube' requieren id_centro explícito: se usa el centro
                //   actualmente seleccionado en la sesión (viaja por /auth/actualizar_centro.php).
                if (userRole !== 'administrador') {
                    const centroRes = await API.get('/auth/actualizar_centro.php');
                    const idCentro = centroRes && centroRes.success && centroRes.data
                        ? centroRes.data.id_centro
                        : (currentUser && currentUser.id_centro ? currentUser.id_centro : null);
                    if (idCentro) {
                        url += `?id_centro=${encodeURIComponent(idCentro)}`;
                    }
                }

                const res = await API.get(url);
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
            if (currentUser) {
                const opt = document.createElement('option');
                opt.value = currentUser.id_usuario;
                opt.textContent = `${currentUser.nombre} (Tú)`;
                selectUser.appendChild(opt);
            }
        }
    }
}
async function fetchStats() {
    try {
        let url = `/refacciones/listar_movimientos.php?limit=1000`;
        if (currentCategory === 'unidades') {
            url = `/unidades/listar_movimientos.php?limit=1000`;
        }
        const res = await API.get(url);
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

            if (currentCategory === 'unidades') {
                movs.forEach(m => {
                    const tm = m.tipo_movimiento;
                    if (['alta', 'asignacion', 'compatibilidad_alta', 'mantenimiento_alta'].includes(tm)) {
                        entries++;
                    } else if (['baja', 'desasignacion', 'compatibilidad_baja', 'mantenimiento_baja'].includes(tm)) {
                        exits++;
                    } else if (['estado'].includes(tm)) {
                        devoluciones++;
                    } else {
                        ajustes++;
                    }
                });
            } else {
                movs.forEach(m => {
                    const tt = m.tipo_trazabilidad;
                    if (['ENTRADA', 'ALTA_INICIAL', 'ENTRADA_STOCK'].includes(tt)) {
                        entries++;
                    } else if (['SALIDA', 'MANTENIMIENTO', 'EDICION_MANTENIMIENTO', 'SALIDA_STOCK', 'USO_EN_MANTENIMIENTO'].includes(tt)) {
                        exits++;
                    } else if (['AJUSTE_POSITIVO', 'AJUSTE_NEGATIVO', 'CORRECCION_ADMINISTRATIVA'].includes(tt)) {
                        ajustes++;
                    } else if (['DEVOLUCION', 'ELIMINACION_MANTENIMIENTO', 'DEVOLUCION_MANTENIMIENTO'].includes(tt)) {
                        devoluciones++;
                    }
                });
            }
            
            const totalEl = document.getElementById('statTotal');
            const entriesEl = document.getElementById('statEntradas');
            const exitsEl = document.getElementById('statSalidas');
            const adjustmentsEl = document.getElementById('statAjustes');
            const devolucionesEl = document.getElementById('statDevoluciones');
            const lastMovEl = document.getElementById('statUltimoMov');

            if (totalEl) totalEl.textContent = res.data.total;
            if (entriesEl) entriesEl.textContent = entries;
            if (exitsEl) exitsEl.textContent = exits;
            if (adjustmentsEl) adjustmentsEl.textContent = ajustes;
            if (devolucionesEl) devolucionesEl.textContent = devoluciones;
            if (lastMovEl) lastMovEl.textContent = ultimoMov;
        }
    } catch (e) {
        console.warn("Failed to fetch stats:", e);
    }
}

async function fetchMovements(page = 1) {
    currentPage = page;
    const offset = (page - 1) * limit;

    const q = document.getElementById('searchQuery').value;
    const userSelect = document.getElementById('filterUsuario') ? document.getElementById('filterUsuario').value : '';
    const tipoMov = document.getElementById('filterTipoMovimiento') ? document.getElementById('filterTipoMovimiento').value : '';
    const fInicio = document.getElementById('fechaInicio').value;
    const fFin = document.getElementById('fechaFin').value;
    const orderBy = document.getElementById('orderBy').value;

    const params = new URLSearchParams({
        limit: limit,
        offset: offset,
        order_by: orderBy
    });

    if (q) params.append('q', q);
    if (userSelect) params.append('id_usuario', userSelect);
    if (tipoMov) params.append('tipo_movimiento', tipoMov);
    if (fInicio) params.append('fecha_inicio', fInicio);
    if (fFin) params.append('fecha_fin', fFin);

    let url = '/refacciones/listar_movimientos.php';

    if (currentCategory === 'unidades') {
        url = '/unidades/listar_movimientos.php';
        
        const nombreUnidad = document.getElementById('filterNombreUnidad') ? document.getElementById('filterNombreUnidad').value : '';
        const numeroEconomico = document.getElementById('filterNumeroEconomico') ? document.getElementById('filterNumeroEconomico').value : '';
        const placas = document.getElementById('filterPlacas') ? document.getElementById('filterPlacas').value : '';
        const tipoUnidades = document.getElementById('filterTipoUnidades') ? document.getElementById('filterTipoUnidades').value : '';

        if (nombreUnidad) params.append('nombre_unidad', nombreUnidad);
        if (numeroEconomico) params.append('numero_economico', numeroEconomico);
        if (placas) params.append('placas', placas);
        if (tipoUnidades) params.append('tipo_trazabilidad', tipoUnidades);
    } else if (currentCategory === 'mantenimientos') {
        url = '/servicios_mecanicos/listar_movimientos.php';
        
        const nombreUnidad = document.getElementById('filterNombreUnidad') ? document.getElementById('filterNombreUnidad').value : '';
        const tipoMants = document.getElementById('filterTipoMantenimientos') ? document.getElementById('filterTipoMantenimientos').value : '';

        if (nombreUnidad) params.append('nombre_unidad', nombreUnidad);
        if (tipoMants) params.append('tipo_trazabilidad', tipoMants);
    } else if (currentCategory === 'herramientas') {
        url = '/herramientas/listar_movimientos.php';

        const tipoHerr   = document.getElementById('filterTipoHerramientas')       ? document.getElementById('filterTipoHerramientas').value       : '';
        const empleadoHerr = document.getElementById('filterEmpleadoTrace')         ? document.getElementById('filterEmpleadoTrace').value           : '';
        const estadoHerr = document.getElementById('filterEstadoHerramientaTrace') ? document.getElementById('filterEstadoHerramientaTrace').value  : '';
        const nombreHerr = document.getElementById('filterNombreHerramienta')      ? document.getElementById('filterNombreHerramienta').value       : '';
        const codigoHerr = document.getElementById('filterCodigoHerramienta')      ? document.getElementById('filterCodigoHerramienta').value       : '';
        const marcaHerr  = document.getElementById('filterMarcaHerramienta')       ? document.getElementById('filterMarcaHerramienta').value        : '';

        if (tipoHerr)    params.append('tipo_trazabilidad',   tipoHerr);
        if (empleadoHerr) params.append('id_empleado',        empleadoHerr);
        if (estadoHerr)  params.append('estado_herramienta',  estadoHerr);
        if (nombreHerr)  params.append('nombre_herramienta',  nombreHerr);
        if (codigoHerr)  params.append('codigo_herramienta',  codigoHerr);
        if (marcaHerr)   params.append('marca',               marcaHerr);
    } else if (currentCategory === 'empleados') {
        url = '/trazabilidad/movimientos.php';
        params.append('category', 'empleados');

        const tipoEmp = document.getElementById('filterTipoEmpleados') ? document.getElementById('filterTipoEmpleados').value : '';
        if (tipoEmp) params.append('tipo_trazabilidad', tipoEmp);
    } else if (currentCategory === 'usuarios') {
        url = '/refacciones/listar_movimientos.php';

        const tipoUser = document.getElementById('filterTipoUsuarios') ? document.getElementById('filterTipoUsuarios').value : '';
        if (tipoUser) params.append('tipo_trazabilidad', tipoUser);
    } else {
        const nombreRef = document.getElementById('filterNombreRefaccion') ? document.getElementById('filterNombreRefaccion').value : '';
        const numParte = document.getElementById('filterNumeroParte') ? document.getElementById('filterNumeroParte').value : '';
        const tipo = document.getElementById('filterTipo') ? document.getElementById('filterTipo').value : '';
        const idUnit = document.getElementById('filterUnidad') ? document.getElementById('filterUnidad').value : '';
        const idSvc = document.getElementById('filterServicio') ? document.getElementById('filterServicio').value : '';

        if (nombreRef) params.append('nombre_refaccion', nombreRef);
        if (numParte) params.append('numero_parte', numParte);
        if (tipo) params.append('tipo_trazabilidad', tipo);
        if (idUnit) params.append('id_unidad', idUnit);
        if (idSvc) params.append('id_servicio', idSvc);
    }

    try {
        UI.showLoading();
        updateTableHeaders(currentCategory);
        const res = await API.get(url + '?' + params.toString());
        if (res.success && res.data) {
            currentMovements = res.data.movimientos || [];
            
            if (activeView === 'table') {
                renderTable(currentMovements);
            } else {
                renderTimeline(currentMovements);
            }

            renderPagination(res.data.total);
            
            const totalRecordsEl = document.getElementById('totalRecords');
            if (totalRecordsEl) totalRecordsEl.textContent = `${res.data.total} movimientos`;
            
            const startIdx = res.data.total === 0 ? 0 : offset + 1;
            const endIdx = Math.min(offset + limit, res.data.total);
            
            const pagStartEl = document.getElementById('pagStart');
            const pagEndEl = document.getElementById('pagEnd');
            const pagTotalEl = document.getElementById('pagTotal');

            if (pagStartEl) pagStartEl.textContent = startIdx;
            if (pagEndEl) pagEndEl.textContent = endIdx;
            if (pagTotalEl) pagTotalEl.textContent = res.data.total;
        } else {
            console.error(res.message);
        }
    } catch (err) {
        console.error("Error fetching trace list:", err);
    } finally {
        UI.hideLoading();
    }
}

function updateTableHeaders(category = currentCategory) {
    const tableHeaders = document.querySelector('.table-trace thead tr');
    if (!tableHeaders) return;

    if (category === 'empleados') {
        tableHeaders.innerHTML = `
            <th scope="col" class="ps-3" style="width: 80px;">Folio</th>
            <th scope="col" style="width: 140px;">Fecha/Hora</th>
            <th scope="col">Empleado</th>
            <th scope="col" style="width: 140px;">Puesto</th>
            <th scope="col" style="width: 160px;">Unidad</th>
            <th scope="col" style="width: 200px;">Tipo de Movimiento</th>
            <th scope="col" style="width: 180px;">Usuario</th>
            <th scope="col" class="text-center" style="width: 60px;">Ver</th>
        `;
        return;
    }

    let elementoLabel = 'Refacción';
    if (category === 'unidades') elementoLabel = 'Unidad';
    else if (category === 'mantenimientos') elementoLabel = 'Mantenimiento';
    else if (category === 'herramientas') elementoLabel = 'Herramienta';
    else if (category === 'usuarios') elementoLabel = 'Usuario / Elemento';

    tableHeaders.innerHTML = `
        <th scope="col" class="ps-3" style="width: 80px;">Folio</th>
        <th scope="col" style="width: 140px;">Fecha/Hora</th>
        <th scope="col">${elementoLabel}</th>
        <th scope="col" style="width: 200px;">Tipo de Movimiento</th>
        <th scope="col" style="text-align: right; width: 100px;">Cantidad</th>
        <th scope="col" style="width: 160px;">Stock Antes → Después</th>
        <th scope="col" style="width: 180px;">Usuario</th>
        <th scope="col" class="text-center" style="width: 60px;">Ver</th>
    `;
}

function renderTipoMovimientoBadge(tipoMovimiento) {
    if (!tipoMovimiento) return '';
    const tm = String(tipoMovimiento).toLowerCase();
    const escTm = _esc(tm);
    
    if (['alta', 'registro', 'creacion', 'entrada'].includes(tm)) {
        return `<span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-2 py-1 text-uppercase fw-semibold" style="font-size: 0.72rem;"><i class="bi bi-arrow-down-left me-1"></i>${escTm}</span>`;
    }
    if (['salida', 'baja', 'eliminacion'].includes(tm)) {
        return `<span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-2 py-1 text-uppercase fw-semibold" style="font-size: 0.72rem;"><i class="bi bi-arrow-up-right me-1"></i>${escTm}</span>`;
    }
    if (['asignacion', 'reasignacion'].includes(tm)) {
        return `<span class="badge bg-primary-subtle text-primary border border-primary-subtle rounded-pill px-2 py-1 text-uppercase fw-semibold" style="font-size: 0.72rem;"><i class="bi bi-person-check me-1"></i>${escTm}</span>`;
    }
    if (['desasignacion'].includes(tm)) {
        return `<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-2 py-1 text-uppercase fw-semibold" style="font-size: 0.72rem;"><i class="bi bi-person-dash me-1"></i>${escTm}</span>`;
    }
    if (['prestamo'].includes(tm)) {
        return `<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-2 py-1 text-uppercase fw-semibold" style="font-size: 0.72rem;"><i class="bi bi-box-arrow-up-right me-1"></i>${escTm}</span>`;
    }
    if (['devolucion'].includes(tm)) {
        return `<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle rounded-pill px-2 py-1 text-uppercase fw-semibold" style="font-size: 0.72rem;"><i class="bi bi-arrow-counterclockwise me-1"></i>${escTm}</span>`;
    }
    if (['edicion', 'actualizacion', 'modificacion', 'ajuste'].includes(tm)) {
        return `<span class="badge bg-purple-subtle text-purple border border-purple-subtle rounded-pill px-2 py-1 text-uppercase fw-semibold" style="font-size: 0.72rem;"><i class="bi bi-pencil-square me-1"></i>${escTm}</span>`;
    }
    
    return `<span class="badge bg-light text-dark border rounded-pill px-2 py-1 text-uppercase fw-semibold" style="font-size: 0.72rem;">${escTm}</span>`;
}

function getUserInitials(name) {
    if (!name) return 'S';
    const parts = name.trim().split(/\s+/);
    if (parts.length >= 2) {
        return (parts[0][0] + parts[1][0]).toUpperCase();
    }
    return name.substring(0, 2).toUpperCase();
}

function getAvatarColor(name) {
    if (!name) return '#6b7280';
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
        <div class="d-flex align-items-center gap-2 text-start">
            <div class="avatar-circle flex-shrink-0" style="background-color: ${avColor};">${_esc(initials)}</div>
            <div>
                <div class="fw-bold text-dark text-truncate" style="max-width: 140px;" title="${_esc(nombre || 'Sistema')}">${_esc(nombre || 'Sistema')}</div>
                <span class="badge-role ${roleClass}">${roleLabel}</span>
            </div>
        </div>
    `;
}

function getBadgeTrazabilidad(tipo) {
    if (!tipo) tipo = 'ENTRADA';
    const traceTypeClean = tipo.toLowerCase();
    
    const traceLabels = {
        // Refacciones
        'ALTA_INICIAL': 'Alta Inicial',
        'ALTA_REFACCION': 'Alta de Refacción',
        'EDICION_REFACCION': 'Edición de Refacción',
        'ENTRADA_STOCK': 'Entrada de Stock',
        'SALIDA_STOCK': 'Salida de Stock',
        'ENTRADA': 'Entrada de Stock',
        'SALIDA': 'Salida de Stock',
        'USO_EN_MANTENIMIENTO': 'Uso en Mantenimiento',
        'DEVOLUCION_MANTENIMIENTO': 'Devolución de Stock',
        'AJUSTE_POSITIVO': 'Ajuste Positivo (+)',
        'AJUSTE_NEGATIVO': 'Ajuste Negativo (-)',
        'CORRECCION_ADMINISTRATIVA': 'Corrección Admin',
        'ELIMINACION_REFACCION': 'Eliminación Refacción',

        // Unidades
        'ALTA_UNIDAD': 'Alta de Unidad',
        'EDICION_UNIDAD': 'Edición de Unidad',
        'ELIMINACION_UNIDAD': 'Eliminación de Unidad',
        'CAMBIO_ESTADO_UNIDAD': 'Cambio de Estado',
        'ASIGNACION_EMPLEADO': 'Asignación Operador',
        'DESASIGNACION_EMPLEADO': 'Desvinculación Operador',
        'COMPATIBILIDAD_REFACCION_AGREGADA': 'Compatibilidad +',
        'COMPATIBILIDAD_REFACCION_ELIMINADA': 'Compatibilidad -',
        'CAMBIO_INTERVALO_MANTENIMIENTO': 'Cambio Intervalo',
        'CAMBIO_TIPO_INTERVALO': 'Cambio Tipo Int.',
        'CAMBIO_IMAGEN': 'Actualización Imagen',
        'CAMBIO_RESPONSABLE': 'Cambio Responsable',
        'SERVICIO_MECANICO_REGISTRADO': 'Servicio Registrado',
        'SERVICIO_MECANICO_ELIMINADO': 'Servicio Eliminado',
        'SERVICIO_MECANICO_ACTUALIZADO': 'Servicio Actualizado',
        'INCIDENCIA_REPORTADA': 'Incidencia Reportada',

        // Mantenimientos
        'ALTA_MANTENIMIENTO': 'Registro Mantenimiento',
        'CREACION_MANTENIMIENTO': 'Registro Mantenimiento',
        'MANTENIMIENTO': 'Registro Mantenimiento',
        'EDICION_MANTENIMIENTO': 'Edición Mantenimiento',
        'ELIMINACION_MANTENIMIENTO': 'Eliminación Mantenimiento',
        'REFACCIONES_AGREGADAS': 'Refacciones Agregadas',
        'REFACCIONES_ELIMINADAS': 'Refacciones Eliminadas',
        'REFACCIONES_MODIFICADAS': 'Refacciones Modificadas',

        // Herramientas
        'ALTA_HERRAMIENTA': 'Alta de Herramienta',
        'EDICION_HERRAMIENTA': 'Edición de Herramienta',
        'ELIMINACION_HERRAMIENTA': 'Baja de Herramienta',
        'BAJA': 'Baja de Herramienta',
        'ASIGNACION': 'Asignación',
        'DESASIGNACION': 'Desasignación',
        'REASIGNACION': 'Reasignación',
        'PRESTAMO': 'Préstamo',
        'DEVOLUCION': 'Devolución',
        'PRESTAMO_HERRAMIENTA': 'Préstamo de Herramienta',
        'DEVOLUCION_HERRAMIENTA': 'Devolución de Herramienta',
        'HERRAMIENTA_DANADA': 'Herramienta Dañada',
        'HERRAMIENTA_EXTRAVIADA': 'Herramienta Extraviada',
        'HERRAMIENTA_REPARADA': 'Herramienta Reparada',
        'REPARACION': 'Reparación',
        'REEMPLAZO': 'Reemplazo',
        'RECONCILIACION': 'Ajuste de Inventario',

        // Empleados
        'ALTA_EMPLEADO': 'Alta de Empleado',
        'EDICION_EMPLEADO': 'Edición de Expediente',
        'BAJA_EMPLEADO': 'Baja de Empleado',
        'ASIGNACION_HERRAMIENTA': 'Asignación Fija',
        'DESASIGNACION_HERRAMIENTA': 'Desasignación / Liberación'
    };

    const traceLabel = traceLabels[tipo] || String(tipo || 'ENTRADA').replace(/_/g, ' ');

    let icon = 'bi-tag-fill';
    if (['ALTA_INICIAL', 'ALTA_REFACCION', 'ALTA_UNIDAD', 'ALTA_HERRAMIENTA', 'ALTA_EMPLEADO', 'ALTA_MANTENIMIENTO', 'CREACION_MANTENIMIENTO', 'MANTENIMIENTO', 'REFACCIONES_AGREGADAS', 'SERVICIO_MECANICO_REGISTRADO', 'HERRAMIENTA_REPARADA'].includes(tipo)) icon = 'bi-person-plus-fill';
    else if (['ENTRADA', 'ENTRADA_STOCK', 'AJUSTE_POSITIVO'].includes(tipo)) icon = 'bi-arrow-down-left';
    else if (['SALIDA', 'SALIDA_STOCK', 'AJUSTE_NEGATIVO', 'ELIMINACION_REFACCION', 'ELIMINACION_UNIDAD', 'ELIMINACION_HERRAMIENTA', 'BAJA_EMPLEADO', 'ELIMINACION_MANTENIMIENTO', 'BAJA', 'SERVICIO_MECANICO_ELIMINADO', 'REFACCIONES_ELIMINADAS'].includes(tipo)) icon = 'bi-person-x-fill';
    else if (['PRESTAMO', 'PRESTAMO_HERRAMIENTA', 'USO_EN_MANTENIMIENTO'].includes(tipo)) icon = 'bi-box-arrow-up-right';
    else if (['DEVOLUCION', 'DEVOLUCION_HERRAMIENTA', 'DEVOLUCION_MANTENIMIENTO'].includes(tipo)) icon = 'bi-arrow-counterclockwise';
    else if (['DESASIGNACION_HERRAMIENTA', 'DESASIGNACION', 'DESASIGNACION_EMPLEADO'].includes(tipo)) icon = 'bi-person-dash-fill';
    else if (['ASIGNACION_HERRAMIENTA', 'ASIGNACION', 'ASIGNACION_EMPLEADO', 'REASIGNACION'].includes(tipo)) icon = 'bi-person-check-fill';
    else if (['EDICION_REFACCION', 'EDICION_UNIDAD', 'EDICION_HERRAMIENTA', 'EDICION_EMPLEADO', 'EDICION_MANTENIMIENTO', 'REFACCIONES_MODIFICADAS', 'SERVICIO_MECANICO_ACTUALIZADO', 'CAMBIO_INTERVALO_MANTENIMIENTO'].includes(tipo)) icon = 'bi-pencil-square';
    else if (['HERRAMIENTA_DANADA', 'INCIDENCIA_REPORTADA', 'REPARACION'].includes(tipo)) icon = 'bi-wrench-adjustable';
    else if (['HERRAMIENTA_EXTRAVIADA', 'CORRECCION_ADMINISTRATIVA', 'RECONCILIACION'].includes(tipo)) icon = 'bi-shield-exclamation';

    return `
        <span class="badge-trace badge-trace-${_esc(traceTypeClean)}">
            <i class="bi ${icon}"></i>${_esc(traceLabel)}
        </span>
    `;
}

function getBadgeTrazabilidadUnidades(tipo) {
    return getBadgeTrazabilidad(tipo);
}

function getBadgeTrazabilidadMantenimientos(tipo) {
    return getBadgeTrazabilidad(tipo);
}

function getBadgeTrazabilidadHerramientas(tipo) {
    return getBadgeTrazabilidad(tipo);
}

function getStockChangeIndicator(m) {
    const antes = m.stock_antes !== null && m.stock_antes !== undefined ? parseInt(m.stock_antes, 10) : null;
    const despues = m.stock_despues !== null && m.stock_despues !== undefined ? parseInt(m.stock_despues, 10) : null;
    
    if (antes !== null && despues !== null && !isNaN(antes) && !isNaN(despues)) {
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
    
    const motivoText = m.motivo || 'Auditoría';
    return `<div class="text-secondary small text-truncate" style="max-width: 150px;" title="${motivoText}">${motivoText}</div>`;
}

// ──────────────────────────────────────────────────────────
// TABLE & TIMELINE RENDERING
// ──────────────────────────────────────────────────────────
function renderTable(movimientos) {
    const tbody = document.getElementById('traceListBody');
    if (!tbody) return;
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

// Column 1: Folio
        const folioTd = `<td class="ps-3 fw-semibold text-secondary">#${_esc(m.id_movimiento)}</td>`;
        
        // Column 2: Fecha / Hora
        const fechaTd = `
            <td>
                <div class="fw-semibold text-dark">${_esc(m.fecha)}</div>
                <div class="text-secondary small">${_esc(m.hora)}</div>
            </td>
        `;

        // Column 3: Elemento
        if (currentCategory === 'empleados') {
            const empNombre = m.nombre_empleado || m.nombre_entidad || (m.detalles && m.detalles.nombre_empleado) || 'Empleado Eliminado';
            const empPuesto = m.puesto || (m.detalles && m.detalles.puesto) || 'Sin puesto';
            const empUnidad = m.nombre_unidad || (m.detalles && m.detalles.nombre_unidad) || 'Sin unidad';
            
            const empleadoTd = `
                <td>
                    <div class="fw-bold text-dark text-truncate text-start" style="max-width: 200px;" title="${_esc(empNombre)}">${_esc(empNombre)}</div>
                </td>
            `;
            const puestoTd = `
                <td>
                    <span class="badge bg-light text-dark border text-truncate" style="max-width: 130px;" title="${_esc(empPuesto)}">${_esc(empPuesto)}</span>
                </td>
            `;
            const unidadTd = `
                <td class="text-secondary small">
                    <i class="bi bi-truck me-1"></i>${_esc(empUnidad)}
                </td>
            `;
            const traceBadgeTd = `<td>${getBadgeTrazabilidad(m.tipo_trazabilidad || m.tipo_movimiento)}</td>`;
            const usuarioTd = `<td>${renderUserBadge(m.nombre_usuario, m.rol_usuario)}</td>`;
            const verTd = `
                <td class="text-center">
                    <button class="btn btn-sm btn-link p-0 text-primary fs-5" aria-label="Ver detalle">
                        <i class="bi bi-eye-fill"></i>
                    </button>
                </td>
            `;

            tr.innerHTML = folioTd + fechaTd + empleadoTd + puestoTd + unidadTd + traceBadgeTd + usuarioTd + verTd;
            tbody.appendChild(tr);
            return;
        }

        let elementoTd = '';
        if (currentCategory === 'unidades') {
            elementoTd = `
                <td>
                    <div class="fw-bold text-dark text-truncate text-start" style="max-width: 220px;" title="${_esc(m.nombre_unidad || 'Unidad Eliminada')}">${_esc(m.nombre_unidad || 'Unidad Eliminada')}</div>
                    <div class="text-secondary small text-start">Eco: ${_esc(m.numero_economico || 'S/E')} · Placas: ${_esc(m.placas || 'S/P')}</div>
                </td>
            `;
        } else if (currentCategory === 'mantenimientos') {
            elementoTd = `
                <td>
                    <div class="fw-bold text-dark text-truncate text-start" style="max-width: 220px;" title="${_esc(m.concepto || 'Mantenimiento')}">${_esc(m.concepto || 'Mantenimiento')}</div>
                    <div class="text-secondary small text-start">Unidad: ${_esc(m.nombre_unidad || 'N/A')} (Eco: ${_esc(m.numero_economico || 'S/E')})</div>
                </td>
            `;
        } else if (currentCategory === 'herramientas') {
            const empleadoHerr = m.nombre_empleado || m.empleado_assigned || '';
            elementoTd = `
                <td>
                    <div class="fw-bold text-dark text-truncate text-start" style="max-width: 220px;" title="${_esc(m.nombre_herramienta || 'Herramienta Eliminada')}">${_esc(m.nombre_herramienta || 'Herramienta Eliminada')}</div>
                    <div class="text-secondary small text-start">Cód: ${_esc(m.codigo_herramienta || 'S/C')} · Estado: ${_esc(m.estado_herramienta || 'N/A')}${empleadoHerr ? ' · Asignado a: ' + _esc(empleadoHerr) : ''}</div>
                </td>
            `;
        } else {
            elementoTd = `
                <td>
                    <div class="fw-bold text-dark text-truncate text-start" style="max-width: 220px;" title="${_esc(m.nombre_refaccion || 'Refacción Eliminada')}">${_esc(m.nombre_refaccion || 'Refacción Eliminada')}</div>
                    <div class="text-secondary small text-start">Parte: ${_esc(m.numero_parte || 'S/N')}</div>
                </td>
            `;
        }

        // Column 4: Tipo de Movimiento (Badge)
        const traceBadgeTd = `<td>${getBadgeTrazabilidad(m.tipo_trazabilidad || m.tipo_movimiento)}</td>`;

        // Column 5: Cantidad
        let qtyFormatted = '';
        const tm = (m.tipo_movimiento || '').toLowerCase();
        const tt = (m.tipo_trazabilidad || '').toUpperCase();
        const cantVal = (m.cantidad !== undefined && m.cantidad !== null) ? m.cantidad : 1;

        if (tm === 'entrada' || tm === 'alta' || tt.includes('ENTRADA') || tt.includes('ALTA') || tt.includes('POSITIVO')) {
            qtyFormatted = `<span class="text-success fw-bold">+${_esc(cantVal)}</span>`;
        } else if (tm === 'salida' || tm === 'baja' || tt.includes('SALIDA') || tt.includes('ELIMINACION') || tt.includes('BAJA') || tt.includes('NEGATIVO')) {
            qtyFormatted = `<span class="text-danger fw-bold">-${_esc(cantVal)}</span>`;
        } else {
            qtyFormatted = `<span class="text-muted fw-bold">${_esc(cantVal)}</span>`;
        }
        const cantidadTd = `<td style="text-align: right;">${qtyFormatted}</td>`;

        // Column 6: Stock Antes → Después
        const stockTd = `<td>${getStockChangeIndicator(m)}</td>`;

        // Column 7: Usuario
        const usuarioTd = `<td>${renderUserBadge(m.nombre_usuario, m.rol_usuario)}</td>`;

        // Column 8: Ver
        const verTd = `
            <td class="text-center">
                <button class="btn btn-sm btn-link p-0 text-primary fs-5" aria-label="Ver detalle">
                    <i class="bi bi-eye-fill"></i>
                </button>
            </td>
        `;

        tr.innerHTML = folioTd + fechaTd + elementoTd + traceBadgeTd + cantidadTd + stockTd + usuarioTd + verTd;
        tbody.appendChild(tr);
    });
}

function renderTimeline(movimientos) {
    const container = document.getElementById('timelineContainerBody');
    if (!container) return;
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

        if (currentCategory === 'unidades') {
            const tt = m.tipo_trazabilidad;
            if (['ALTA_UNIDAD', 'SERVICIO_MECANICO_REGISTRADO'].includes(tt)) {
                borderClass = 'border-success';
                iconHtml = '<span class="text-success" style="font-size: 0.6rem;">&bull;</span>';
            } else if (['ELIMINACION_UNIDAD', 'SERVICIO_MECANICO_ELIMINADO', 'INCIDENCIA_REPORTADA'].includes(tt)) {
                borderClass = 'border-danger';
                iconHtml = '<span class="text-danger" style="font-size: 0.6rem;">&bull;</span>';
            } else if (['EDICION_UNIDAD', 'SERVICIO_MECANICO_ACTUALIZADO'].includes(tt)) {
                borderClass = 'border-purple';
                iconHtml = '<span class="text-purple" style="font-size: 0.6rem;">&bull;</span>';
            } else {
                borderClass = 'border-info';
                iconHtml = '<span class="text-info" style="font-size: 0.6rem;">&bull;</span>';
            }

            item.innerHTML = `
                <div class="timeline-circle ${borderClass}">${iconHtml}</div>
                <div class="timeline-card text-start" style="cursor: pointer;">
                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-2 mb-2">
<div class="d-flex align-items-center gap-2 flex-wrap">
                        <strong class="text-dark">#${_esc(m.id_movimiento)}</strong>
                        ${getBadgeTrazabilidadUnidades(m.tipo_trazabilidad)}
                        <span class="text-secondary small">| ${_esc(m.fecha)} a las ${_esc(m.hora)}</span>
                    </div>
                    <div>${renderTipoMovimientoBadge(m.tipo_movimiento)}</div>
                </div>
                <div class="row g-2 align-items-center mt-1">
                    <div class="col-md-7">
                        <div class="fw-bold text-dark fs-6"><i class="bi bi-truck me-1"></i>${_esc(m.nombre_unidad || 'Unidad Eliminada')}</div>
                        <div class="text-secondary small">Eco: ${_esc(m.numero_economico || 'S/E')} · Placas: ${_esc(m.placas || 'S/P')} · Motivo: ${_esc(m.motivo || 'No indicado')}</div>
                    </div>
                    <div class="col-md-5 d-flex justify-content-md-end">
                        ${renderUserBadge(m.nombre_usuario, m.rol_usuario)}
                    </div>
                </div>
            </div>
        `;
        } else if (currentCategory === 'mantenimientos') {
            const tt = m.tipo_trazabilidad;
            if (['ALTA_MANTENIMIENTO', 'REFACCIONES_AGREGADAS'].includes(tt)) {
                borderClass = 'border-success';
                iconHtml = '<span class="text-success" style="font-size: 0.6rem;">&bull;</span>';
            } else if (['ELIMINACION_MANTENIMIENTO', 'REFACCIONES_ELIMINADAS'].includes(tt)) {
                borderClass = 'border-danger';
                iconHtml = '<span class="text-danger" style="font-size: 0.6rem;">&bull;</span>';
            } else if (['EDICION_MANTENIMIENTO', 'REFACCIONES_MODIFICADAS'].includes(tt)) {
                borderClass = 'border-purple';
                iconHtml = '<span class="text-purple" style="font-size: 0.6rem;">&bull;</span>';
            } else {
                borderClass = 'border-info';
                iconHtml = '<span class="text-info" style="font-size: 0.6rem;">&bull;</span>';
            }

            item.innerHTML = `
                <div class="timeline-circle ${borderClass}">${iconHtml}</div>
                <div class="timeline-card text-start" style="cursor: pointer;">
                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-2 mb-2">
<div class="d-flex align-items-center gap-2 flex-wrap">
                        <strong class="text-dark">#${_esc(m.id_movimiento)}</strong>
                        ${getBadgeTrazabilidadMantenimientos(m.tipo_trazabilidad)}
                        <span class="text-secondary small">| ${_esc(m.fecha)} a las ${_esc(m.hora)}</span>
                    </div>
                    <div>${renderTipoMovimientoBadge(m.tipo_movimiento)}</div>
                </div>
                <div class="row g-2 align-items-center mt-1">
                    <div class="col-md-7">
                        <div class="fw-bold text-dark fs-6"><i class="bi bi-tools me-1"></i>${_esc(m.concepto || 'Mantenimiento')}</div>
                        <div class="text-secondary small">Unidad: ${_esc(m.nombre_unidad || 'N/A')} (Eco: ${_esc(m.numero_economico || 'S/E')}) · Motivo: ${_esc(m.motivo || 'No indicado')}</div>
                    </div>
                    <div class="col-md-5 d-flex justify-content-md-end">
                        ${renderUserBadge(m.nombre_usuario, m.rol_usuario)}
                    </div>
                </div>
            </div>
        `;
        } else {
            const tt = m.tipo_trazabilidad;
            if (['ENTRADA', 'AJUSTE_POSITIVO', 'ALTA_INICIAL', 'ENTRADA_STOCK'].includes(tt)) {
                borderClass = 'border-success';
                iconHtml = '<span class="text-success" style="font-size: 0.6rem;">&bull;</span>';
            } else if (['SALIDA', 'AJUSTE_NEGATIVO', 'MANTENIMIENTO', 'EDICION_MANTENIMIENTO', 'SALIDA_STOCK', 'USO_EN_MANTENIMIENTO'].includes(tt)) {
                borderClass = 'border-danger';
                iconHtml = '<span class="text-danger" style="font-size: 0.6rem;">&bull;</span>';
            } else if (tt === 'CORRECCION_ADMINISTRATIVA') {
                borderClass = 'border-dark';
                iconHtml = '<span class="text-dark" style="font-size: 0.6rem;">&bull;</span>';
            } else if (['DEVOLUCION', 'ELIMINACION_MANTENIMIENTO', 'DEVOLUCION_MANTENIMIENTO'].includes(tt)) {
                borderClass = 'border-info';
                iconHtml = '<span class="text-info" style="font-size: 0.6rem;">&bull;</span>';
            }

            item.innerHTML = `
                <div class="timeline-circle ${borderClass}">${iconHtml}</div>
                <div class="timeline-card text-start" style="cursor: pointer;">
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
        }
        
        item.querySelector('.timeline-card').onclick = () => openDetailModal(m);
        container.appendChild(item);
    });
}

function renderPagination(total) {
    const paginationControls = document.getElementById('paginationControls');
    if (!paginationControls) return;
    paginationControls.innerHTML = '';

    const totalPages = Math.ceil(total / limit);
    if (totalPages <= 1) return;

    const prevLi = document.createElement('li');
    prevLi.className = `page-item ${currentPage === 1 ? 'disabled' : ''}`;
    prevLi.innerHTML = `<button class="page-link rounded-pill px-3" onclick="fetchMovements(${currentPage - 1})" aria-label="Anterior">&laquo;</button>`;
    paginationControls.appendChild(prevLi);

    const startPage = Math.max(1, currentPage - 2);
    const endPage = Math.min(totalPages, currentPage + 2);

    for (let i = startPage; i <= endPage; i++) {
        const li = document.createElement('li');
        li.className = `page-item mx-1 ${i === currentPage ? 'active' : ''}`;
        li.innerHTML = `<button class="page-link rounded-circle d-flex align-items-center justify-content-center" style="width: 32px; height: 32px;" onclick="fetchMovements(${i})">${i}</button>`;
        paginationControls.appendChild(li);
    }

    const nextLi = document.createElement('li');
    nextLi.className = `page-item ${currentPage === totalPages ? 'disabled' : ''}`;
    nextLi.innerHTML = `<button class="page-link rounded-pill px-3" onclick="fetchMovements(${currentPage + 1})" aria-label="Siguiente">&raquo;</button>`;
    paginationControls.appendChild(nextLi);
}

// ──────────────────────────────────────────────────────────
// DETAILS MODAL & VIEWS TOGGLING
// ──────────────────────────────────────────────────────────
function openDetailModal(m) {
    const modal = document.getElementById('movimientoDetailModal');
    if (!modal) return;

    document.getElementById('detId').textContent = m.id_movimiento;
    document.getElementById('detFechaHora').textContent = `${m.fecha} a las ${m.hora}`;

    if (currentCategory === 'unidades') {
        document.getElementById('detTipoBadge').innerHTML = getBadgeTrazabilidadUnidades(m.tipo_trazabilidad);
        document.getElementById('detRefaccionLabel').textContent = 'Unidad';
        document.getElementById('detRefaccion').textContent = m.nombre_unidad || 'Unidad Eliminada';
        document.getElementById('detRefDetail').innerHTML = `
            <div class="row g-2 mt-1 fs-7">
                <div class="col-md-6"><strong>Número Económico:</strong> ${_esc(m.numero_economico || 'S/E')}</div>
                <div class="col-md-6"><strong>Placas:</strong> ${_esc(m.placas || 'S/P')}</div>
                <div class="col-md-6"><strong>Modelo:</strong> ${_esc(m.modelo || 'S/M')}</div>
                <div class="col-md-6"><strong>Marca:</strong> ${_esc(m.marca || 'S/M')}</div>
                <div class="col-md-6"><strong>Tipo de Control:</strong> ${_esc(m.tipo_control || 'S/C')}</div>
                <div class="col-md-6"><strong>Estado de Unidad:</strong> <span class="badge bg-secondary text-white">${_esc(m.estado_unidad || 'S/E')}</span></div>
            </div>
        `;
        document.getElementById('detCantidadLabel').textContent = 'Acción';
        document.getElementById('detCantidad').innerHTML = `<span class="badge bg-light text-dark border text-uppercase">${_esc(m.tipo_movimiento)}</span>`;
        document.getElementById('detStockCol').classList.add('d-none');
    } else if (currentCategory === 'mantenimientos') {
        document.getElementById('detTipoBadge').innerHTML = getBadgeTrazabilidadMantenimientos(m.tipo_trazabilidad);
        document.getElementById('detRefaccionLabel').textContent = 'Mantenimiento';
        document.getElementById('detRefaccion').textContent = m.concepto || 'Mantenimiento';
        document.getElementById('detRefDetail').innerHTML = `
            <div class="row g-2 mt-1 fs-7">
                <div class="col-md-6"><strong>Mantenimiento ID:</strong> #${_esc(m.id_mantenimiento || 'N/A')}</div>
                <div class="col-md-6"><strong>Tipo Mantenimiento:</strong> <span class="badge bg-secondary text-white text-uppercase">${_esc(m.tipo_mantenimiento || 'S/T')}</span></div>
                <div class="col-md-6"><strong>Responsable original:</strong> ${_esc(m.responsable || 'S/R')}</div>
                <div class="col-md-6"><strong>Costo Total:</strong> $${_esc(m.costo_total !== null ? m.costo_total : '0.00')}</div>
                <div class="col-md-6"><strong>Unidad:</strong> ${_esc(m.nombre_unidad || 'N/A')}</div>
                <div class="col-md-6"><strong>Eco:</strong> ${_esc(m.numero_economico || 'S/E')} · <strong>Placas:</strong> ${_esc(m.placas || 'S/P')}</div>
            </div>
        `;
        document.getElementById('detCantidadLabel').textContent = 'Acción';
        document.getElementById('detCantidad').innerHTML = `<span class="badge bg-light text-dark border text-uppercase">${_esc(m.tipo_movimiento)}</span>`;
        document.getElementById('detStockCol').classList.add('d-none');
    } else if (currentCategory === 'empleados') {
        document.getElementById('detTipoBadge').innerHTML = getBadgeTrazabilidad(m.tipo_trazabilidad || m.tipo_movimiento);
        document.getElementById('detRefaccionLabel').textContent = 'Empleado';
        const empName = m.nombre_empleado || m.nombre_entidad || (m.detalles && m.detalles.nombre_empleado) || 'Empleado Eliminado';
        document.getElementById('detRefaccion').textContent = empName;

        const puesto = m.puesto || (m.detalles && m.detalles.puesto) || 'Sin puesto';
        const telefono = m.telefono || (m.detalles && m.detalles.telefono) || 'Sin teléfono';
        const estadoEmp = m.estado_empleado || (m.detalles && m.detalles.estado_empleado) || 'activo';
        const unidadAssigned = m.nombre_unidad || (m.detalles && m.detalles.nombre_unidad) || 'Sin unidad';
        const herrAsociada = m.nombre_herramienta || (m.detalles && m.detalles.herramienta_asociada && m.detalles.herramienta_asociada.nombre) || null;
        const marcaHerr = m.marca_herramienta || (m.detalles && m.detalles.herramienta_asociada && m.detalles.herramienta_asociada.marca) || '';

        document.getElementById('detRefDetail').innerHTML = `
            <div class="row g-2 mt-1 fs-7">
                <div class="col-md-6"><strong>Puesto:</strong> ${_esc(puesto)}</div>
                <div class="col-md-6"><strong>Teléfono:</strong> ${_esc(telefono)}</div>
                <div class="col-md-6"><strong>Estado Empleado:</strong> <span class="badge bg-secondary text-white text-uppercase">${_esc(estadoEmp)}</span></div>
                <div class="col-md-6"><strong>Unidad Asignada:</strong> ${_esc(unidadAssigned)}</div>
                ${herrAsociada ? `
                    <div class="col-12 mt-2">
                        <div class="p-2 bg-warning-subtle border border-warning-subtle rounded-3 text-dark">
                            <strong><i class="bi bi-wrench me-1"></i>Herramienta Asociada:</strong> ${_esc(herrAsociada)} ${marcaHerr ? '(' + _esc(marcaHerr) + ')' : ''}
                        </div>
                    </div>
                ` : ''}
            </div>
        `;
        document.getElementById('detCantidadLabel').textContent = 'Acción';
        document.getElementById('detCantidad').innerHTML = `<span class="badge bg-light text-dark border text-uppercase">${_esc(m.tipo_movimiento)}</span>`;
        document.getElementById('detStockCol').classList.add('d-none');
    } else if (currentCategory === 'herramientas') {
        document.getElementById('detTipoBadge').innerHTML = getBadgeTrazabilidadHerramientas(m.tipo_trazabilidad);
        document.getElementById('detRefaccionLabel').textContent = 'Herramienta';
        document.getElementById('detRefaccion').textContent = m.nombre_herramienta || 'Herramienta Eliminada';
        document.getElementById('detRefDetail').innerHTML = `
            <div class="row g-2 mt-1 fs-7">
                <div class="col-md-6"><strong>Código:</strong> ${_esc(m.codigo_herramienta || 'S/C')}</div>
                <div class="col-md-6"><strong>Marca:</strong> ${_esc(m.marca || 'S/M')}</div>
                <div class="col-md-6"><strong>Medida / Modelo:</strong> ${_esc(m.medida || 'S/M')}</div>
                <div class="col-md-6"><strong>Estado:</strong> <span class="badge bg-secondary text-white">${_esc(m.estado_herramienta || 'S/E')}</span></div>
                <div class="col-md-6"><strong>Ubicación:</strong> ${_esc(m.ubicacion || 'S/U')}</div>
                <div class="col-md-6"><strong>Costo:</strong> $${_esc(m.costo !== null && m.costo !== undefined ? parseFloat(m.costo).toFixed(2) : '0.00')}</div>
                ${m.nombre_empleado || m.empleado_assigned ? `<div class="col-12"><strong>Empleado:</strong> <span class="badge bg-info text-dark"><i class="bi bi-person-fill me-1"></i>${_esc(m.nombre_empleado || m.empleado_assigned)}</span></div>` : ''}
            </div>
        `;
        document.getElementById('detCantidadLabel').textContent = 'Acción';
        document.getElementById('detCantidad').innerHTML = `<span class="badge bg-light text-dark border text-uppercase">${_esc(m.tipo_movimiento)}</span>`;
        document.getElementById('detStockCol').classList.add('d-none');
    } else {
        document.getElementById('detTipoBadge').innerHTML = getBadgeTrazabilidad(m.tipo_trazabilidad);
        document.getElementById('detRefaccionLabel').textContent = 'Refacción';
        document.getElementById('detRefaccion').textContent = m.nombre_refaccion || 'Refacción Eliminada';
        document.getElementById('detRefDetail').innerHTML = `
            <div class="row g-2 mt-1 fs-7">
                <div class="col-md-6"><strong>Código de parte:</strong> ${_esc(m.numero_parte || 'S/N')}</div>
                <div class="col-md-6"><strong>Marca:</strong> ${_esc(m.marca || 'S/M')}</div>
                <div class="col-md-6"><strong>Ubicación:</strong> ${_esc(m.ubicacion || 'S/U')}</div>
                <div class="col-md-6"><strong>Stock mínimo:</strong> ${_esc(m.stock_minimo !== null ? m.stock_minimo : 'N/D')}</div>
                <div class="col-12 mt-1"><strong>Compatibilidad (Unidades):</strong> <span class="badge bg-secondary text-white">${_esc(m.compatibilidad || 'S/C')}</span></div>
            </div>
        `;
        document.getElementById('detCantidadLabel').textContent = 'Cantidad Afectada';
        const symbol = m.tipo_movimiento === 'entrada' ? '+' : (m.tipo_movimiento === 'salida' ? '-' : '');
        const colorClass = m.tipo_movimiento === 'entrada' ? 'text-success' : (m.tipo_movimiento === 'salida' ? 'text-danger' : 'text-muted');
        document.getElementById('detCantidad').innerHTML = `<span class="${colorClass} fw-bold">${symbol}${_esc(m.cantidad)} unidades</span>`;
        
        document.getElementById('detStockCol').classList.remove('d-none');
        document.getElementById('detStockAntesDespues').innerHTML = `
            <span class="text-secondary">Antes: ${_esc(m.stock_antes)}</span>
            <i class="bi bi-arrow-right mx-2 text-primary"></i>
            <span class="text-dark fw-bold">Después: ${_esc(m.stock_despues)}</span>
        `;
    }

    document.getElementById('detUsuario').textContent = m.nombre_usuario || 'Proceso Automático';
    document.getElementById('detRol').textContent = (m.rol_usuario || 'Sistema / Trigger').replace(/_/g, ' ').toUpperCase();
    document.getElementById('detOrigenModulo').textContent = `${m.origen || 'General'} (Módulo: ${m.modulo || 'General'})`;

    document.getElementById('detUnidad').textContent = m.nombre_unidad 
        ? `${m.nombre_unidad} [Eco: ${m.numero_economico || 'S/E'}]` 
        : 'Ninguna unidad asociada';

    const svcContainer = document.getElementById('detServicioContainer');
    const targetServicioId = m.id_servicio || m.id_mantenimiento;
    const targetServicioConcepto = m.concepto_servicio || m.concepto || 'Ver Detalle';
    if (targetServicioId && svcContainer) {
        svcContainer.classList.remove('d-none');
        document.getElementById('detServicio').innerHTML = `
            <a href="servicios.html?id=${encodeURIComponent(targetServicioId)}" class="text-decoration-none fw-bold">
                <i class="bi bi-wrench-adjustable me-1"></i>#${_esc(targetServicioId)} - ${_esc(targetServicioConcepto)}
            </a>
        `;
    } else if (svcContainer) {
        svcContainer.classList.add('d-none');
    }

    const obsText = (m.motivo ? m.motivo : '') + 
                    (m.observaciones ? "\n\nObservaciones adicionales:\n" + m.observaciones : '');
    document.getElementById('detObservaciones').textContent = obsText.trim() || 'Sin observaciones registradas.';

    modal.classList.add('active');
}

function closeDetailModal() {
    const modal = document.getElementById('movimientoDetailModal');
    if (modal) modal.classList.remove('active');
}

function toggleView(view) {
    activeView = view;
    
    const btnTable = document.getElementById('btnViewTable');
    const btnTimeline = document.getElementById('btnViewTimeline');
    
    const wrapperTable = document.getElementById('tableViewWrapper');
    const wrapperTimeline = document.getElementById('timelineViewWrapper');
    
    if (view === 'table') {
        if (btnTable) btnTable.classList.add('active');
        if (btnTimeline) btnTimeline.classList.remove('active');
        if (wrapperTable) wrapperTable.classList.remove('d-none');
        if (wrapperTimeline) wrapperTimeline.classList.add('d-none');
        renderTable(currentMovements);
    } else {
        if (btnTable) btnTable.classList.remove('active');
        if (btnTimeline) btnTimeline.classList.add('active');
        if (wrapperTable) wrapperTable.classList.add('d-none');
        if (wrapperTimeline) wrapperTimeline.classList.remove('d-none');
        renderTimeline(currentMovements);
    }
}

function setCategory(category) {
    currentCategory = category;

    document.getElementById('filterForm').reset();
    
    const searchInput = document.getElementById('searchQuery');
    if (searchInput) {
        if (category === 'refacciones') {
            searchInput.placeholder = "Buscar por refacción, número de parte o folio...";
        } else if (category === 'unidades') {
            searchInput.placeholder = "Buscar por unidad, placas, eco o folio...";
        } else if (category === 'mantenimientos') {
            searchInput.placeholder = "Buscar por unidad, mecánico, concepto o folio...";
        } else if (category === 'herramientas') {
            searchInput.placeholder = "Buscar por herramienta, código, marca, medida, estado o folio...";
        } else if (category === 'empleados') {
            searchInput.placeholder = "Buscar por empleado, puesto, teléfono, herramienta o folio...";
        } else if (category === 'usuarios') {
            searchInput.placeholder = "Buscar por usuario, correo, nombre o folio...";
        } else {
            searchInput.placeholder = "Buscar texto o folio...";
        }
    }
    
    const filterGroups = document.querySelectorAll('.filter-group');
    filterGroups.forEach(group => {
        const attr = group.getAttribute('data-groups') || '';
        const groups = attr.split(',');
        if (groups.includes(category) || groups.includes('all')) {
            group.classList.remove('d-none');
        } else {
            group.classList.add('d-none');
        }
    });

    // Populate employees dropdown for herramientas
    if (category === 'herramientas') {
        const selectEmp = document.getElementById('filterEmpleadoTrace');
        if (selectEmp && selectEmp.options.length <= 1) {
            API.get('/empleados/listar.php?limit=500').then(res => {
                if (res.success && res.data && res.data.empleados) {
                    res.data.empleados.forEach(e => {
                        const opt = document.createElement('option');
                        opt.value = e.id_empleado;
                        opt.textContent = e.nombre;
                        selectEmp.appendChild(opt);
                    });
                }
            }).catch(() => {});
        }
    }

    fetchMovements(1);
}

function applyFilters() {
    fetchMovements(1);
}

function resetFilters() {
    document.getElementById('filterForm').reset();
    fetchMovements(1);
}

// ──────────────────────────────────────────────────────────
// EXPORTING TOOL (CSV, EXCEL, PRINT PDF)
// ──────────────────────────────────────────────────────────
async function exportData(format) {
    const q = document.getElementById('searchQuery').value;
    const userSelect = document.getElementById('filterUsuario') ? document.getElementById('filterUsuario').value : '';
    const tipoMov = document.getElementById('filterTipoMovimiento') ? document.getElementById('filterTipoMovimiento').value : '';
    const fInicio = document.getElementById('fechaInicio').value;
    const fFin = document.getElementById('fechaFin').value;
    const orderBy = document.getElementById('orderBy').value;

    const params = new URLSearchParams({
        limit: 5000,
        offset: 0,
        order_by: orderBy
    });

    if (q) params.append('q', q);
    if (userSelect) params.append('id_usuario', userSelect);
    if (tipoMov) params.append('tipo_movimiento', tipoMov);
    if (fInicio) params.append('fecha_inicio', fInicio);
    if (fFin) params.append('fecha_fin', fFin);

    let url = '/refacciones/listar_movimientos.php';

    if (currentCategory === 'unidades') {
        url = '/unidades/listar_movimientos.php';
        
        const nombreUnidad = document.getElementById('filterNombreUnidad') ? document.getElementById('filterNombreUnidad').value : '';
        const numeroEconomico = document.getElementById('filterNumeroEconomico') ? document.getElementById('filterNumeroEconomico').value : '';
        const placas = document.getElementById('filterPlacas') ? document.getElementById('filterPlacas').value : '';
        const tipoUnidades = document.getElementById('filterTipoUnidades') ? document.getElementById('filterTipoUnidades').value : '';

        if (nombreUnidad) params.append('nombre_unidad', nombreUnidad);
        if (numeroEconomico) params.append('numero_economico', numeroEconomico);
        if (placas) params.append('placas', placas);
        if (tipoUnidades) params.append('tipo_trazabilidad', tipoUnidades);
    } else if (currentCategory === 'mantenimientos') {
        url = '/servicios_mecanicos/listar_movimientos.php';
        
        const nombreUnidad = document.getElementById('filterNombreUnidad') ? document.getElementById('filterNombreUnidad').value : '';
        const tipoMants = document.getElementById('filterTipoMantenimientos') ? document.getElementById('filterTipoMantenimientos').value : '';

        if (nombreUnidad) params.append('nombre_unidad', nombreUnidad);
        if (tipoMants) params.append('tipo_trazabilidad', tipoMants);
    } else if (currentCategory === 'herramientas') {
        url = '/herramientas/listar_movimientos.php';

        const tipoHerr   = document.getElementById('filterTipoHerramientas')       ? document.getElementById('filterTipoHerramientas').value       : '';
        const empleadoHerr = document.getElementById('filterEmpleadoTrace')         ? document.getElementById('filterEmpleadoTrace').value           : '';
        const estadoHerr = document.getElementById('filterEstadoHerramientaTrace') ? document.getElementById('filterEstadoHerramientaTrace').value  : '';
        const nombreHerr = document.getElementById('filterNombreHerramienta')      ? document.getElementById('filterNombreHerramienta').value       : '';
        const codigoHerr = document.getElementById('filterCodigoHerramienta')      ? document.getElementById('filterCodigoHerramienta').value       : '';
        const marcaHerr  = document.getElementById('filterMarcaHerramienta')       ? document.getElementById('filterMarcaHerramienta').value        : '';

        if (tipoHerr)     params.append('tipo_trazabilidad',   tipoHerr);
        if (empleadoHerr) params.append('id_empleado',         empleadoHerr);
        if (estadoHerr)   params.append('estado_herramienta',  estadoHerr);
        if (nombreHerr)   params.append('nombre_herramienta',  nombreHerr);
        if (codigoHerr)   params.append('codigo_herramienta',  codigoHerr);
        if (marcaHerr)    params.append('marca',               marcaHerr);
    } else if (currentCategory === 'empleados') {
        url = '/trazabilidad/movimientos.php';
        params.append('category', 'empleados');

        const tipoEmp = document.getElementById('filterTipoEmpleados') ? document.getElementById('filterTipoEmpleados').value : '';
        if (tipoEmp) params.append('tipo_trazabilidad', tipoEmp);
    } else if (currentCategory === 'usuarios') {
        url = '/refacciones/listar_movimientos.php';

        const tipoUser = document.getElementById('filterTipoUsuarios') ? document.getElementById('filterTipoUsuarios').value : '';
        if (tipoUser) params.append('tipo_trazabilidad', tipoUser);
    } else {
        const nombreRef = document.getElementById('filterNombreRefaccion') ? document.getElementById('filterNombreRefaccion').value : '';
        const numParte = document.getElementById('filterNumeroParte') ? document.getElementById('filterNumeroParte').value : '';
        const tipo = document.getElementById('filterTipo') ? document.getElementById('filterTipo').value : '';
        const idUnit = document.getElementById('filterUnidad') ? document.getElementById('filterUnidad').value : '';
        const idSvc = document.getElementById('filterServicio') ? document.getElementById('filterServicio').value : '';

        if (nombreRef) params.append('nombre_refaccion', nombreRef);
        if (numParte) params.append('numero_parte', numParte);
        if (tipo) params.append('tipo_trazabilidad', tipo);
        if (idUnit) params.append('id_unidad', idUnit);
        if (idSvc) params.append('id_servicio', idSvc);
    }

    try {
        UI.showLoading();
        const res = await API.get(url + '?' + params.toString());
        if (!res.success || !res.data || !res.data.movimientos) {
            alert('No se encontraron registros para exportar.');
            return;
        }
        
        const data = res.data.movimientos;
        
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
    let contentStr = "\uFEFF";
    const cleanVal = (v) => (v === null || v === undefined) ? '' : v;
    
    if (currentCategory === 'unidades') {
        const headers = ["Folio", "Fecha", "Hora", "Unidad", "Eco", "Placas", "Modelo", "Marca", "Tipo Control", "Estado Unidad", "Horas Actuales", "Tipo Trazabilidad", "Tipo Movimiento", "Usuario", "Rol", "Mantenimiento Concepto", "Motivo/Observaciones"];
        contentStr += headers.map(h => `"${h.replace(/"/g, '""')}"`).join(",") + "\n";
        
        data.forEach(m => {
            const row = [
                m.id_movimiento,
                m.fecha,
                m.hora,
                m.nombre_unidad || 'Unidad Eliminada',
                m.numero_economico || '',
                m.placas || '',
                m.modelo || '',
                m.marca || '',
                m.tipo_control || '',
                m.estado_unidad || '',
                m.horas_actuales !== null && m.horas_actuales !== undefined ? m.horas_actuales : '',
                m.tipo_trazabilidad,
                m.tipo_movimiento,
                m.nombre_usuario || 'Sistema',
                m.rol_usuario || '',
                m.concepto_servicio || '',
                (m.motivo || '') + ' ' + (m.observaciones || '')
            ];
            contentStr += row.map(v => `"${(cleanVal(v) + '').replace(/"/g, '""').replace(/\r?\n/g, ' ')}"`).join(",") + "\n";
        });
    } else if (currentCategory === 'mantenimientos') {
        const headers = ["Folio", "Fecha", "Hora", "Mantenimiento ID", "Mantenimiento Concepto", "Tipo Mantenimiento", "Responsable/Mecanico", "Unidad", "Eco", "Placas", "Tipo Trazabilidad", "Tipo Movimiento", "Costo Total", "Usuario", "Rol", "Motivo/Detalle"];
        contentStr += headers.map(h => `"${h.replace(/"/g, '""')}"`).join(",") + "\n";
        
        data.forEach(m => {
            const row = [
                m.id_movimiento,
                m.fecha,
                m.hora,
                m.id_mantenimiento || '',
                m.concepto || 'Mantenimiento',
                m.tipo_mantenimiento || '',
                m.responsable || '',
                m.nombre_unidad || '',
                m.numero_economico || '',
                m.placas || '',
                m.tipo_trazabilidad,
                m.tipo_movimiento,
                m.costo_total !== null && m.costo_total !== undefined ? m.costo_total : '',
                m.nombre_usuario || 'Sistema',
                m.rol_usuario || '',
                (m.motivo || '') + ' ' + (m.observaciones || '')
            ];
            contentStr += row.map(v => `"${(cleanVal(v) + '').replace(/"/g, '""').replace(/\r?\n/g, ' ')}"`).join(",") + "\n";
        });
    } else if (currentCategory === 'herramientas') {
        const headers = ["Folio", "Fecha", "Hora", "Herramienta", "Código", "Marca", "Medida", "Estado", "Ubicación", "Costo", "Tipo Trazabilidad", "Tipo Movimiento", "Empleado", "Usuario", "Rol", "Motivo/Observaciones"];
        contentStr += headers.map(h => `"${h.replace(/"/g, '""')}"`).join(",") + "\n";
        
        data.forEach(m => {
            const row = [
                m.id_movimiento,
                m.fecha,
                m.hora,
                m.nombre_herramienta || 'Herramienta Eliminada',
                m.codigo_herramienta || '',
                m.marca || '',
                m.medida || '',
                m.estado_herramienta || '',
                m.ubicacion || '',
                m.costo !== null && m.costo !== undefined ? m.costo : '',
                m.tipo_trazabilidad,
                m.tipo_movimiento,
                m.nombre_empleado || m.empleado_assigned || '',
                m.nombre_usuario || 'Sistema',
                m.rol_usuario || '',
                (m.motivo || '') + ' ' + (m.observaciones || '')
            ];
            contentStr += row.map(v => `"${(cleanVal(v) + '').replace(/"/g, '""').replace(/\r?\n/g, ' ')}"`).join(",") + "\n";
        });
    } else if (currentCategory === 'empleados') {
        const headers = ["Folio", "Fecha", "Hora", "Empleado", "Puesto", "Teléfono", "Estado Empleado", "Unidad", "Tipo Trazabilidad", "Tipo Movimiento", "Herramienta Asociada", "Usuario", "Rol", "Motivo/Observaciones"];
        contentStr += headers.map(h => `"${h.replace(/"/g, '""')}"`).join(",") + "\n";
        
        data.forEach(m => {
            const row = [
                m.id_movimiento,
                m.fecha,
                m.hora,
                m.nombre_empleado || m.nombre_entidad || 'Empleado Eliminado',
                m.puesto || '',
                m.telefono || '',
                m.estado_empleado || '',
                m.nombre_unidad || '',
                m.tipo_trazabilidad,
                m.tipo_movimiento,
                m.nombre_herramienta || '',
                m.nombre_usuario || 'Sistema',
                m.rol_usuario || '',
                (m.motivo || '') + ' ' + (m.observaciones || '')
            ];
            contentStr += row.map(v => `"${(cleanVal(v) + '').replace(/"/g, '""').replace(/\r?\n/g, ' ')}"`).join(",") + "\n";
        });
    } else {
        const headers = ["Folio", "Fecha", "Hora", "Refaccion", "Numero de Parte", "Tipo Trazabilidad", "Tipo Movimiento", "Cantidad", "Stock Antes", "Stock Despues", "Usuario", "Rol", "Unidad", "Modulo", "Motivo/Observaciones"];
        contentStr += headers.map(h => `"${h.replace(/"/g, '""')}"`).join(",") + "\n";
        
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
            contentStr += row.map(v => `"${(cleanVal(v) + '').replace(/"/g, '""').replace(/\r?\n/g, ' ')}"`).join(",") + "\n";
        });
    }
    
    const mime = format === 'csv' ? 'text/csv;charset=utf-8;' : 'application/vnd.ms-excel;charset=utf-8;';
    const blob = new Blob([contentStr], { type: mime });
    const url = URL.createObjectURL(blob);
    
    const link = document.createElement("a");
    link.setAttribute("href", url);
    
    const categoryName = currentCategory === 'unidades' ? 'Auditoria_Unidades' : (currentCategory === 'mantenimientos' ? 'Auditoria_Mantenimientos' : (currentCategory === 'herramientas' ? 'Auditoria_Herramientas' : (currentCategory === 'empleados' ? 'Auditoria_Empleados' : 'Trazabilidad_Inventario')));
    const filename = `${categoryName}_${new Date().toISOString().split('T')[0]}.${format === 'csv' ? 'csv' : 'xls'}`;
    link.setAttribute("download", filename);
    link.style.visibility = 'hidden';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}


function generatePrintPdf(data) {
    const printWindow = window.open('', '_blank');
    let rowsHtml = '';
    
    if (currentCategory === 'unidades') {
        data.forEach(m => {
            rowsHtml += `
                <tr>
                    <td>#${_esc(m.id_movimiento)}</td>
                    <td>${_esc(m.fecha)} ${_esc(m.hora)}</td>
                    <td><strong>${_esc(m.nombre_unidad || 'Unidad Eliminada')}</strong><br><small>Eco: ${_esc(m.numero_economico || 'S/E')} · Placas: ${_esc(m.placas || 'S/P')}</small></td>
                    <td><span style="font-size: 0.8rem; text-transform: uppercase;">${_esc(String(m.tipo_trazabilidad || '').replace(/_/g, ' '))}</span></td>
                    <td style="text-align: center; text-transform: uppercase;">${_esc(m.tipo_movimiento || '')}</td>
                    <td>${_esc(m.nombre_usuario || 'Sistema')}<br><small>${_esc(String(m.rol_usuario || '').replace(/_/g, ' ').toUpperCase())}</small></td>
                    <td>${_esc(m.motivo || '')}</td>
                </tr>
            `;
        });
    } else if (currentCategory === 'mantenimientos') {
        data.forEach(m => {
            rowsHtml += `
                <tr>
                    <td>#${_esc(m.id_movimiento)}</td>
                    <td>${_esc(m.fecha)} ${_esc(m.hora)}</td>
                    <td><strong>${_esc(m.concepto || 'Mantenimiento')}</strong><br><small>Unidad: ${_esc(m.nombre_unidad || 'N/A')} (Eco: ${_esc(m.numero_economico || 'S/E')})</small></td>
                    <td><span style="font-size: 0.8rem; text-transform: uppercase;">${_esc(String(m.tipo_trazabilidad || '').replace(/_/g, ' '))}</span></td>
                    <td style="text-align: center; text-transform: uppercase;">${_esc(m.tipo_movimiento || '')}</td>
                    <td>${_esc(m.nombre_usuario || 'Sistema')}<br><small>${_esc(String(m.rol_usuario || '').replace(/_/g, ' ').toUpperCase())}</small></td>
                    <td>${_esc(m.motivo || '')}</td>
                </tr>
            `;
        });
    } else if (currentCategory === 'herramientas') {
        data.forEach(m => {
            rowsHtml += `
                <tr>
                    <td>#${_esc(m.id_movimiento)}</td>
                    <td>${_esc(m.fecha)} ${_esc(m.hora)}</td>
                    <td><strong>${_esc(m.nombre_herramienta || 'Herramienta Eliminada')}</strong><br><small>Cód: ${_esc(m.codigo_herramienta || 'S/C')} · Estado: ${_esc(m.estado_herramienta || 'N/A')}</small></td>
                    <td><span style="font-size: 0.8rem; text-transform: uppercase;">${_esc(String(m.tipo_trazabilidad || '').replace(/_/g, ' '))}</span></td>
                    <td style="text-align: center; text-transform: uppercase;">${_esc(m.tipo_movimiento || '')}</td>
                    <td>${_esc(m.nombre_usuario || 'Sistema')}<br><small>${_esc(String(m.rol_usuario || '').replace(/_/g, ' ').toUpperCase())}</small></td>
                    <td>${_esc(m.motivo || '')}</td>
                </tr>
            `;
        });
    } else if (currentCategory === 'empleados') {
        data.forEach(m => {
            rowsHtml += `
                <tr>
                    <td>#${_esc(m.id_movimiento)}</td>
                    <td>${_esc(m.fecha)} ${_esc(m.hora)}</td>
                    <td><strong>${_esc(m.nombre_empleado || m.nombre_entidad || 'Empleado Eliminado')}</strong><br><small>Puesto: ${_esc(m.puesto || 'S/P')} · Unidad: ${_esc(m.nombre_unidad || 'Sin unidad')}</small></td>
                    <td><span style="font-size: 0.8rem; text-transform: uppercase;">${_esc(String(m.tipo_trazabilidad || '').replace(/_/g, ' '))}</span></td>
                    <td style="text-align: center; text-transform: uppercase;">${_esc(m.tipo_movimiento || '')}</td>
                    <td>${_esc(m.nombre_usuario || 'Sistema')}<br><small>${_esc(String(m.rol_usuario || '').replace(/_/g, ' ').toUpperCase())}</small></td>
                    <td>${_esc(m.motivo || '')} ${_esc(m.observaciones || '')}</td>
                </tr>
            `;
        });
    } else {
        data.forEach(m => {
            rowsHtml += `
                <tr>
                    <td>#${_esc(m.id_movimiento)}</td>
                    <td>${_esc(m.fecha)} ${_esc(m.hora)}</td>
                    <td><strong>${_esc(m.nombre_refaccion || 'Refacción Eliminada')}</strong><br><small>${_esc(m.numero_parte || '')}</small></td>
                    <td><span style="font-size: 0.8rem; text-transform: uppercase;">${_esc(String(m.tipo_trazabilidad || '').replace(/_/g, ' '))}</span></td>
                    <td style="text-align: right; font-weight: bold;">${m.tipo_movimiento === 'entrada' ? '+' : '-'}${_esc(m.cantidad)}</td>
                    <td style="text-align: center;">${_esc(m.stock_antes)} &rarr; ${_esc(m.stock_despues)}</td>
                    <td>${_esc(m.nombre_usuario || 'Sistema')}<br><small>${_esc(String(m.rol_usuario || '').replace(/_/g, ' ').toUpperCase())}</small></td>
                    <td>${_esc(m.motivo || '')}</td>
                </tr>
            `;
        });
    }
    
    const title = currentCategory === 'unidades' ? 'Auditoría de Unidades' : (currentCategory === 'mantenimientos' ? 'Auditoría de Mantenimientos' : (currentCategory === 'herramientas' ? 'Auditoría de Herramientas' : (currentCategory === 'empleados' ? 'Auditoría de Empleados' : 'Auditoría y Trazabilidad de Inventario (Refacciones)')));
    let tableHeaderHtml = '';
    if (currentCategory === 'unidades' || currentCategory === 'mantenimientos') {
        tableHeaderHtml = `
            <thead><tr>
                <th>Folio</th><th>Fecha/Hora</th>
                <th>${currentCategory === 'unidades' ? 'Unidad' : 'Mantenimiento'}</th>
                <th>Acción</th><th style="text-align: center;">Movimiento</th>
                <th>Usuario</th><th>Observaciones / Motivo</th>
            </tr></thead>`;
    } else if (currentCategory === 'herramientas' || currentCategory === 'empleados') {
        tableHeaderHtml = `
            <thead><tr>
                <th>Folio</th><th>Fecha/Hora</th>
                <th>${currentCategory === 'empleados' ? 'Empleado' : 'Herramienta'}</th><th>Acción</th>
                <th style="text-align: center;">Movimiento</th>
                <th>Usuario</th><th>Observaciones / Motivo</th>
            </tr></thead>`;
    } else {
        tableHeaderHtml = `
            <thead><tr>
                <th>Folio</th><th>Fecha/Hora</th>
                <th>Refacción</th><th>Movimiento</th>
                <th style="text-align: right;">Cant</th>
                <th style="text-align: center;">Stock A &rarr; D</th>
                <th>Usuario</th><th>Observaciones / Motivo</th>
            </tr></thead>`;
    }
    
    const html = `
        <!DOCTYPE html>
        <html>
        <head>
            <title>Reporte de ${title} - SIGMURH</title>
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
            <h3>Reporte Oficial de ${title}</h3>
            <p>Generado el: ${new Date().toLocaleString()} | Total registros: ${data.length}</p>
            <table>
                ${tableHeaderHtml}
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
