/**
 * Centro de alertas operativas SIGMURH (Bootstrap local)
 */
(function loadNotifStyles() {
    if (document.getElementById('sigmurh-notif-css')) return;
    const link = document.createElement('link');
    link.id = 'sigmurh-notif-css';
    link.rel = 'stylesheet';
    link.href = 'assets/css/notifications.css?v=9.0';
    document.head.appendChild(link);
})();

const TAG_DIV = 'd' + 'iv';

const Notifications = {
    list: [],
    pageList: [],
    mainFilter: 'activas',
    subFilter: 'todas',
    priorityFilter: 'todas',
    searchQuery: '',
    _isActionPending: false,
    _collapseBound: false,

    init: async () => {
        Notifications.bindCollapseEvents();

        if (window.location.pathname.includes('notificaciones.html')) {
            const urlParams = new URLSearchParams(window.location.search);
            const filtroParam = urlParams.get('filtro');
            if (filtroParam && ['activas', 'criticas', 'resueltas', 'archivadas', 'ignoradas'].includes(filtroParam)) {
                Notifications.mainFilter = filtroParam;
            }
            Notifications.syncFilterUI();
        }

        // Disparar sincronización de alertas (herramientas, stock, unidades) al cargar.
        // Se ejecuta como POST al endpoint dedicado — los GETs siguen siendo solo lectura.
        Notifications._sincronizar();

        await Notifications.fetch();
        setInterval(Notifications.fetch, 10000);
        // Re-sincronizar cada 5 minutos para refrescar estado operativo
        setInterval(Notifications._sincronizar, 5 * 60 * 1000);

        ['btnMarkAllRead', 'markAllDropdown'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    Notifications.markAllRead();
                });
            }
        });
    },

    _sincronizar: async () => {
        try {
            await API.post('/notificaciones/sincronizar.php', {});
        } catch (e) {
            // Silencioso — la sincronización es best-effort
        }
    },

    expandedIds: new Set(),

    bindCollapseEvents() {
        if (Notifications._collapseBound) return;
        Notifications._collapseBound = true;
        
        document.addEventListener('shown.bs.collapse', (e) => {
            const el = e.target;
            if (!el.classList.contains('notif-collapse-panel')) return;
            const id = el.getAttribute('data-notif-id');
            if (!id) return;
            Notifications.expandedIds.add(String(id));
            const n = (Notifications.pageList || []).find((x) => String(Notifications.itemId(x)) === String(id));
            if (n && Notifications.isUnread(n)) {
                Notifications.markAsRead(id, false);
            }
        });

        document.addEventListener('hidden.bs.collapse', (e) => {
            const el = e.target;
            if (!el.classList.contains('notif-collapse-panel')) return;
            const id = el.getAttribute('data-notif-id');
            if (!id) return;
            Notifications.expandedIds.delete(String(id));

            // Al cerrarse el último panel expandido, ejecutar un único fetch() de sincronización y reanudar el polling normal
            if (Notifications.expandedIds.size === 0) {
                Notifications.fetch();
            }
        });
    },

    isUnread(n) {
        const visual = n.estado_visual;
        if (visual === 'no_leida') return true;
        if (visual === 'leida') return false;
        return !(n.leido == 1 || n.leida == 1);
    },

    isResolved(n) {
        return (n.estado_resolucion || 'pendiente') === 'resuelta';
    },

    getActiveItems() {
        return Notifications.list.filter((n) => !Notifications.isResolved(n));
    },

    _activeBadgeCount: null,

    getUnreadCount() {
        if (Notifications._activeBadgeCount !== null && Notifications.mainFilter !== 'activas') {
            return Notifications._activeBadgeCount;
        }
        return Notifications.getActiveItems().filter((n) => Notifications.isUnread(n)).length;
    },

    isInventoryItem(n) {
        const t = (n.tipo || n.tipo_alerta || '').toLowerCase();
        const m = (n.modulo || n.modulo_destino || '').toLowerCase();
        return m === 'refacciones' || !!n.id_refaccion || t === 'alerta_stock' || t === 'stock_bajo';
    },

    isToolItem(n) {
        const t = (n.tipo || n.tipo_alerta || '').toLowerCase();
        const m = (n.modulo || n.modulo_destino || '').toLowerCase();
        return m === 'herramientas' || !!n.id_herramienta || t.includes('herramienta') || t.includes('prestamo');
    },

    isUnitItem(n) {
        const t = (n.tipo || n.tipo_alerta || '').toLowerCase();
        const m = (n.modulo || n.modulo_destino || '').toLowerCase();
        return m === 'unidades' || !!n.id_unidad || ['mantenimiento', 'horas', 'kilometros', 'tiempo', 'unidad_inactiva', 'unidad'].includes(t);
    },

    safeDomId(id) {
        return String(id).replace(/[^a-zA-Z0-9_-]/g, '_');
    },

    fetch: async () => {
        try {
            // Pausar polling si hay una acción en progreso o si existe al menos una alerta expandida en lectura
            if (Notifications._isActionPending) {
                return;
            }
            if (Notifications.expandedIds && Notifications.expandedIds.size > 0) {
                return;
            }

            const isNotifPage = !!document.getElementById('inventoryNotifications') || window.location.pathname.includes('notificaciones');
            const targetFilter = (isNotifPage && Notifications.mainFilter) ? Notifications.mainFilter : 'activas';

            const notifRes = await API.get('/notificaciones/listar.php?filtro=' + targetFilter);
            if (notifRes && notifRes.success) {
                const items = Array.isArray(notifRes.data) ? notifRes.data : [];
                if (targetFilter === 'activas') {
                    Notifications.list = items;
                    Notifications.pageList = items;
                } else {
                    Notifications.pageList = items;
                }

                if (notifRes.kpis && typeof notifRes.kpis.no_leidas === 'number') {
                    Notifications._activeBadgeCount = notifRes.kpis.no_leidas;
                } else if (notifRes.kpis && typeof notifRes.kpis.alertas_activas === 'number') {
                    Notifications._activeBadgeCount = notifRes.kpis.alertas_activas;
                }
            }
            
            Notifications.render();
        } catch (error) {
            console.error('Error fetching notifications:', error);
        }
    },

    onSearchInput(val) {
        Notifications.searchQuery = (val || '').trim().toLowerCase();
        const clearBtn = document.getElementById('btnClearSearch');
        if (clearBtn) {
            clearBtn.classList.toggle('d-none', !val);
        }
        Notifications.render();
    },

    clearSearch() {
        const input = document.getElementById('notifSearchInput');
        if (input) input.value = '';
        Notifications.searchQuery = '';
        const clearBtn = document.getElementById('btnClearSearch');
        if (clearBtn) clearBtn.classList.add('d-none');
        Notifications.render();
    },

    switchPriorityFilter(prio) {
        Notifications.priorityFilter = prio || 'todas';
        Notifications.render();
    },

    resetAllFilters() {
        Notifications.searchQuery = '';
        Notifications.priorityFilter = 'todas';
        Notifications.subFilter = 'todas';

        const searchInput = document.getElementById('notifSearchInput');
        if (searchInput) searchInput.value = '';
        const clearBtn = document.getElementById('btnClearSearch');
        if (clearBtn) clearBtn.classList.add('d-none');

        const prioSelect = document.getElementById('selectFiltroPrioridad');
        if (prioSelect) prioSelect.value = 'todas';

        const subSelect = document.getElementById('subFiltroLectura');
        if (subSelect) subSelect.value = 'todas';

        if (Notifications.mainFilter !== 'activas') {
            Notifications.switchMainFilter('activas');
        } else {
            Notifications.render();
        }
    },

    getFilteredList() {
        let items = Notifications.pageList || [];

        // 1. Sub-filtro de estado de lectura
        if (Notifications.subFilter === 'no_leidas') {
            items = items.filter(n => Notifications.isUnread(n));
        } else if (Notifications.subFilter === 'leidas') {
            items = items.filter(n => !Notifications.isUnread(n));
        }

        // 2. Filtro dedicado de prioridad
        if (Notifications.priorityFilter && Notifications.priorityFilter !== 'todas') {
            items = items.filter(n => {
                const meta = n.metadata || {};
                const rawPrio = n.prioridad != null ? n.prioridad : (meta.prioridad != null ? meta.prioridad : (n.nivel || ''));
                const p = String(rawPrio).toLowerCase();
                if (Notifications.priorityFilter === 'critica') {
                    return p === 'critica' || p === 'crítica' || p === 'alta' || p === 'urgente' || p === '1';
                }
                if (Notifications.priorityFilter === 'media') {
                    return p === 'media' || p === 'normal' || p === 'moderada' || p === '2';
                }
                if (Notifications.priorityFilter === 'baja') {
                    return p === 'baja' || p === 'info' || p === 'informativa' || p === '3';
                }
                return true;
            });
        }

        // 3. Búsqueda de texto en tiempo real reactiva
        if (Notifications.searchQuery) {
            const q = Notifications.searchQuery;
            items = items.filter(n => {
                const meta = n.metadata || {};
                const fields = [
                    n.titulo,
                    n.mensaje,
                    n.descripcion,
                    n.entidad,
                    n.tipo,
                    n.tipo_alerta,
                    n.nombre_centro,
                    n.centro_nombre,
                    n.quien_resolvio,
                    meta.nombre,
                    meta.numero_parte,
                    meta.unidad_nombre,
                    meta.numero_economico,
                    meta.placas,
                    meta.marca,
                    meta.modelo,
                    meta.codigo,
                    meta.numero_interno,
                    meta.responsable_nombre,
                    meta.responsable,
                    meta.operador_asignado,
                    meta.ubicacion,
                    meta.ubicacion_almacen
                ];
                return fields.some(f => f && String(f).toLowerCase().includes(q));
            });
        }

        return items;
    },

    getDisplayItems() {
        let items = Notifications.getFilteredList();
        if (Notifications.mainFilter !== 'resueltas') {
            items = items.filter(n => !Notifications.isResolved(n));
        }
        return items;
    },

    actionButtonsHtml(n) {
        const idJs = Notifications.itemIdJs(n);
        let html = '<div class="notif-actions-bar">';
        
        if (Notifications.mainFilter === 'archivadas') {
            html +=
                '<button type="button" class="btn btn-notif-action btn-outline-secondary" onclick="event.stopPropagation();Notifications.unarchive(' +
                idJs +
                ', this)"><i class="bi bi-arrow-counterclockwise"></i>Restaurar</button>';
        } else if (Notifications.mainFilter === 'ignoradas') {
            html +=
                '<button type="button" class="btn btn-notif-action btn-outline-primary" onclick="event.stopPropagation();Notifications.unignore(' +
                idJs +
                ', this)"><i class="bi bi-eye"></i>Dejar de ignorar</button>';
        } else if (Notifications.mainFilter === 'resueltas') {
            html +=
                '<div class="p-2 px-3 rounded-3 bg-light border w-100 small text-muted d-flex flex-wrap justify-content-between align-items-center gap-2">' +
                '<span><i class="bi bi-check-circle-fill text-success me-2"></i>Resuelta por: <strong>' + Notifications.escapeHtml(n.quien_resolvio || 'Administrador') + '</strong></span>' +
                '<span><i class="bi bi-calendar-check me-1"></i>Fecha: ' + Notifications.escapeHtml(Notifications.formatTime(n.fecha_resolucion || n.fecha)) + '</span>' +
                '<span><i class="bi bi-hourglass-split me-1 text-primary"></i>Atendida en: <strong>' + Notifications.escapeHtml(n.tiempo_abierto_horas != null ? n.tiempo_abierto_horas + ' hrs' : '—') + '</strong></span>' +
                '</div>';
        } else {
            if (Notifications.isUnread(n)) {
                html +=
                    '<button type="button" class="btn btn-notif-action btn-notif-read" onclick="event.stopPropagation();Notifications.markAsRead(' +
                    idJs +
                    ', true, this)"><i class="bi bi-check2 me-1"></i>Marcar leída</button>';
            }
            html +=
                '<button type="button" class="btn btn-notif-action btn-outline-secondary" onclick="event.stopPropagation();Notifications.archive(' +
                idJs +
                ', this)"><i class="bi bi-archive me-1"></i>Archivar</button>';
            html +=
                '<button type="button" class="btn btn-notif-action btn-outline-warning" onclick="event.stopPropagation();Notifications.ignore(' +
                idJs +
                ', this)"><i class="bi bi-slash-circle me-1"></i>Ignorar</button>';
        }
        
        if (!Notifications.isResolved(n)) {
            // Acción directa en la propia tarjeta: Marcar resuelta
            html +=
                '<button type="button" class="btn btn-notif-action btn-outline-success" onclick="event.stopPropagation();Notifications.markResolved(' +
                idJs +
                ', this)"><i class="bi bi-check2-circle me-1"></i>Marcar resuelta</button>';

            // Acción de navegación específica según el tipo de entidad
            const isInv = Notifications.isInventoryItem(n);
            const isTool = Notifications.isToolItem(n);
            const isUnit = Notifications.isUnitItem(n);

            let navBtnLabel = '<i class="bi bi-arrow-right-circle me-1"></i>Ir al módulo';
            if (isUnit) {
                navBtnLabel = '<i class="bi bi-truck me-1"></i>Ver unidad / mantenimiento';
            } else if (isInv) {
                navBtnLabel = '<i class="bi bi-box-seam me-1"></i>Ver refacción';
            } else if (isTool) {
                navBtnLabel = '<i class="bi bi-tools me-1"></i>Ver herramienta / préstamo';
            }

            html +=
                '<button type="button" class="btn btn-notif-action btn-notif-resolve ms-auto" onclick="event.stopPropagation();Notifications.goResolve(' +
                idJs +
                ')">' + navBtnLabel + '</button>';
        }
        html += '</div>';
        return html;
    },

    ignore: async function(id, btnElement = null) {
        if (Notifications._isActionPending) return;
        Notifications._isActionPending = true;

        let origHtml = '';
        if (btnElement) {
            origHtml = btnElement.innerHTML;
            btnElement.disabled = true;
            btnElement.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Ignorando...';
        }

        try {
            const item = Notifications.list.find((x) => String(Notifications.itemId(x)) === String(id)) || (Notifications.pageList || []).find((x) => String(Notifications.itemId(x)) === String(id));
            const fuente = item ? item.fuente : null;
            await API.post('/notificaciones/ignorar.php', { id, fuente });
            UI.showToast('Alerta ignorada correctamente.', 'info');
            await Notifications.fetch();
        } catch (err) {
            console.error(err);
            if (btnElement && origHtml) {
                btnElement.disabled = false;
                btnElement.innerHTML = origHtml;
            }
        } finally {
            Notifications._isActionPending = false;
        }
    },

    unignore: async function(id, btnElement = null) {
        if (Notifications._isActionPending) return;
        Notifications._isActionPending = true;

        let origHtml = '';
        if (btnElement) {
            origHtml = btnElement.innerHTML;
            btnElement.disabled = true;
            btnElement.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Activando...';
        }

        try {
            const item = Notifications.list.find((x) => String(Notifications.itemId(x)) === String(id)) || (Notifications.pageList || []).find((x) => String(Notifications.itemId(x)) === String(id));
            const fuente = item ? item.fuente : null;
            await API.post('/notificaciones/designorar.php', { id, fuente });
            UI.showToast('Alerta reactivada correctamente.', 'success');
            await Notifications.fetch();
        } catch (err) {
            console.error(err);
            if (btnElement && origHtml) {
                btnElement.disabled = false;
                btnElement.innerHTML = origHtml;
            }
        } finally {
            Notifications._isActionPending = false;
        }
    },

    render() {
        const unread = Notifications.getUnreadCount();
        const countBadge = document.getElementById('notificationCount');
        if (countBadge) {
            if (unread > 0) {
                countBadge.textContent = unread > 99 ? '99+' : String(unread);
                countBadge.classList.remove('d-none');
            } else {
                countBadge.classList.add('d-none');
                countBadge.textContent = '0';
            }
        }

        const openIds = Notifications.getOpenNotificationIds();

        const listContainer = document.getElementById('notificationList');
        if (listContainer) {
            Notifications.renderDropdown(listContainer, openIds);
        }

        const inventoryContainer = document.getElementById('inventoryNotifications');
        const unitContainer = document.getElementById('unitNotifications');
        const toolContainer = document.getElementById('toolNotifications');
        
        if (inventoryContainer) {
            const displayList = Notifications.getDisplayItems();
            const inventoryList = displayList.filter((n) => Notifications.isInventoryItem(n));
            const toolList = displayList.filter((n) => Notifications.isToolItem(n));
            const unitList = displayList.filter(
                (n) => Notifications.isUnitItem(n) || (!Notifications.isInventoryItem(n) && !Notifications.isToolItem(n))
            );

            const invAccId = 'notifAccordion_inv';
            const unitAccId = 'notifAccordion_unit';
            const toolAccId = 'notifAccordion_tool';
            
            inventoryContainer.innerHTML = inventoryList.length
                ? Notifications.wrapAccordion(
                      inventoryList.map((n) => Notifications.renderAccordionItem(n, invAccId, openIds)).join(''),
                      invAccId
                  )
                : Notifications.emptyStateHtml('No hay alertas de inventario encontradas.');

            if (unitContainer) {
                unitContainer.innerHTML = unitList.length
                    ? Notifications.wrapAccordion(
                          unitList.map((n) => Notifications.renderAccordionItem(n, unitAccId, openIds)).join(''),
                          unitAccId
                      )
                    : Notifications.emptyStateHtml('No hay alertas de unidades encontradas.');
            }

            if (toolContainer) {
                toolContainer.innerHTML = toolList.length
                    ? Notifications.wrapAccordion(
                          toolList.map((n) => Notifications.renderAccordionItem(n, toolAccId, openIds)).join(''),
                          toolAccId
                      )
                    : Notifications.emptyStateHtml('No hay alertas de herramientas encontradas.');
            }

            const unitCountEl = document.getElementById('unitAlertsCount');
            if (unitCountEl) {
                const unitUnread = unitList.filter((n) => Notifications.isUnread(n)).length;
                unitCountEl.textContent = String(unitUnread || unitList.length);
                unitCountEl.classList.toggle('d-none', unitList.length === 0);
            }

            const invCountEl = document.getElementById('inventoryAlertsCount');
            if (invCountEl) {
                const invUnread = inventoryList.filter((n) => Notifications.isUnread(n)).length;
                invCountEl.textContent = String(invUnread || inventoryList.length);
                invCountEl.classList.toggle('d-none', inventoryList.length === 0);
            }
            
            const toolCountEl = document.getElementById('toolAlertsCount');
            if (toolCountEl) {
                const toolUnread = toolList.filter((n) => Notifications.isUnread(n)).length;
                toolCountEl.textContent = String(toolUnread || toolList.length);
                toolCountEl.classList.toggle('d-none', toolList.length === 0);
            }

            // Actualizar indicador de conteo en la Command Bar
            const filteredCountEl = document.getElementById('notifFilteredCount');
            if (filteredCountEl) {
                const totalMatching = displayList.length;
                const text = `${totalMatching} encontrada${totalMatching === 1 ? '' : 's'}`;
                const innerSpan = filteredCountEl.querySelector('span');
                if (innerSpan) innerSpan.textContent = text;
                else filteredCountEl.innerHTML = `<i class="bi bi-funnel text-primary"></i><span>${text}</span>`;
            }

            // Mostrar/ocultar botón de limpiar filtros
            const resetBtn = document.getElementById('btnResetFilters');
            if (resetBtn) {
                const hasFilters = Notifications.searchQuery !== '' || 
                                   Notifications.priorityFilter !== 'todas' || 
                                   Notifications.subFilter !== 'todas' || 
                                   Notifications.mainFilter !== 'activas';
                resetBtn.classList.toggle('d-none', !hasFilters);
            }

            // Si hay un parámetro id en la URL, auto-enfocar y expandir esa alerta en el Centro de Notificaciones
            Notifications.handleUrlFocus();
        }
    },

    emptyStateHtml(msg, submsg = null) {
        const hasFilters = Notifications.searchQuery !== '' || 
                           Notifications.priorityFilter !== 'todas' || 
                           Notifications.subFilter !== 'todas';
        return (
            '<' +
            TAG_DIV +
            ' class="notif-empty-state text-center bg-white rounded-4 border p-4 p-md-5 shadow-sm my-3">' +
            '<div class="rounded-circle bg-light d-inline-flex p-3 mb-3 text-muted" style="width:60px;height:60px;align-items:center;justify-content:center;">' +
            '<i class="bi bi-bell-slash fs-2 text-secondary"></i>' +
            '</div>' +
            '<h6 class="fw-bold text-dark mb-1">' +
            Notifications.escapeHtml(msg) +
            '</h6>' +
            (submsg
                ? '<p class="small text-muted mb-3">' + Notifications.escapeHtml(submsg) + '</p>'
                : (hasFilters
                    ? '<p class="small text-muted mb-3">No hay alertas que coincidan con la búsqueda o filtros aplicados.</p>'
                    : '<p class="small text-muted mb-3">No hay alertas registradas en este centro para este criterio.</p>')) +
            (hasFilters
                ? '<button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 shadow-sm" onclick="Notifications.resetAllFilters()"><i class="bi bi-arrow-counterclockwise me-1"></i>Restablecer filtros</button>'
                : '') +
            '</' +
            TAG_DIV +
            '>'
        );
    },

    wrapAccordion(inner, accordionId) {
        return (
            '<' +
            TAG_DIV +
            ' class="accordion accordion-flush notif-centro-accordion" id="' +
            accordionId +
            '">' +
            inner +
            '</' +
            TAG_DIV +
            '>'
        );
    },

    itemId(n) {
        return n.id ?? n.id_notificacion;
    },

    itemIdJs(n) {
        const id = Notifications.itemId(n);
        if (typeof id !== 'string') return id;
        const safe = String(id)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, "\\'");
        return "'" + safe + "'";
    },

    tipoLabel(n) {
        const map = {
            alerta_stock: 'Stock bajo',
            stock_bajo: 'Stock bajo',
            mantenimiento: 'Mantenimiento',
            horas: 'Horas de uso',
            kilometros: 'Kilometraje',
            tiempo: 'Tiempo',
            herramienta_pendiente: 'Herramienta',
            unidad_inactiva: 'Unidad',
        };
        const t = (n.tipo || n.tipo_alerta || 'alerta').toLowerCase();
        return map[t] || 'Alerta';
    },

    iconClass(n) {
        if (Notifications.isInventoryItem(n)) return 'bi-box-seam';
        if (Notifications.isToolItem(n)) return 'bi-tools';
        if (Notifications.isUnitItem(n)) return 'bi-truck';
        return 'bi-exclamation-triangle';
    },

    estadoBadgeHtml(n) {
        const unread = Notifications.isUnread(n);
        return unread
            ? '<span class="badge rounded-pill notif-badge-unread">No leída</span>'
            : '<span class="badge rounded-pill notif-badge-read">Leída</span>';
    },

    renderMetaBody(n) {
        const meta = n.metadata || {};
        const esc = Notifications.escapeHtml;
        const isInv = Notifications.isInventoryItem(n);
        const isTool = n.modulo_destino === 'herramientas' || meta.id_herramienta != null || (n.tipo || '').includes('herramienta');
        const isUnit = n.modulo_destino === 'unidades' || meta.id_unidad != null || (n.tipo || '').includes('horas') || (n.tipo || '').includes('kilometros') || (n.tipo || '').includes('mantenimiento');
        
        let tilesHtml = '';
        let stockMeterHtml = '';

        if (isInv) {
            const unidad = meta.unidad || meta.unidad_medida || 'pz';
            let stockActVal = meta.stock_actual != null ? parseFloat(meta.stock_actual) : null;
            let stockMinVal = meta.stock_minimo != null ? parseFloat(meta.stock_minimo) : null;
            let faltante = (stockActVal !== null && stockMinVal !== null) ? (stockMinVal - stockActVal) : null;
            
            const numInterno = meta.numero_interno || meta.numero_parte || '—';
            const cat = meta.categoria || '—';
            const marca = meta.marca || '—';
            const estInv = meta.estado_inventario || (stockActVal === 0 ? 'Agotado' : (stockActVal <= stockMinVal ? 'Bajo Stock' : 'Activa'));
            const fRegistro = meta.fecha_registro ? Notifications.formatTime(meta.fecha_registro) : '—';
            const fActualizacion = meta.fecha_actualizacion ? Notifications.formatTime(meta.fecha_actualizacion) : (meta.fecha_registro ? Notifications.formatTime(meta.fecha_registro) : '—');
            const centro = meta.nombre_centro || n.entidad || ('Centro #' + (n.id_centro || meta.id_centro || 1));

            // Barra visual de nivel de stock
            if (stockActVal !== null && stockMinVal !== null) {
                const pct = stockMinVal > 0 ? Math.min(100, Math.round((stockActVal / stockMinVal) * 100)) : (stockActVal > 0 ? 100 : 0);
                const isCrit = stockActVal <= stockMinVal;
                stockMeterHtml = `
                    <div class="stock-level-container mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="small fw-bold text-muted text-uppercase"><i class="bi bi-speedometer2 me-1 text-primary"></i>Nivel de Existencias vs Stock Mínimo</span>
                            <span class="badge ${isCrit ? 'bg-danger' : 'bg-success'}">${stockActVal} / mín. ${stockMinVal} ${esc(unidad)} (${pct}%)</span>
                        </div>
                        <div class="stock-level-bar">
                            <div class="stock-level-fill ${isCrit ? 'bg-danger' : 'bg-success'}" style="width: ${pct}%;"></div>
                        </div>
                    </div>
                `;
            }

            tilesHtml = `
                <div class="notif-detail-grid">
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-upc-scan text-primary"></i>Código / No. Parte</span>
                        <span class="stat-value"><code>${esc(numInterno)}</code></span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-bookmark text-secondary"></i>Categoría / Marca</span>
                        <span class="stat-value">${esc(cat)} &bull; ${esc(marca)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-boxes text-danger"></i>Stock Actual / Mínimo</span>
                        <span class="stat-value text-danger fw-bold">${stockActVal ?? '—'} / ${stockMinVal ?? '—'} ${esc(unidad)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-cart-plus text-warning"></i>Faltante de Reposición</span>
                        <span class="stat-value text-danger fw-bold">${faltante != null && faltante > 0 ? faltante.toFixed(1) + ' ' + esc(unidad) : '0 ' + esc(unidad)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-geo-alt text-primary"></i>Centro Operativo</span>
                        <span class="stat-value">${esc(centro)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-activity text-info"></i>Estado Inventario</span>
                        <span class="stat-value"><span class="badge ${stockActVal === 0 ? 'bg-danger' : 'bg-warning text-dark'}">${esc(estInv)}</span></span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-calendar-event text-secondary"></i>Fecha Creación</span>
                        <span class="stat-value small">${esc(fRegistro)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-clock-history text-secondary"></i>Última Modificación</span>
                        <span class="stat-value small">${esc(fActualizacion)}</span>
                    </div>
                </div>
            `;
        } else if (isUnit) {
            const eco = meta.numero_economico || '—';
            const placas = meta.placas || '—';
            const nom = meta.nombre_unidad || meta.nombre || n.entidad || '—';
            const marca = meta.marca || '—';
            const mod = meta.modelo || '—';
            const anio = meta.anio || '—';
            const est = meta.estado_actual || meta.estado || '—';
            const horAct = meta.horometro_actual != null ? meta.horometro_actual + ' hrs' : '—';
            const kmAct = meta.kilometraje_actual != null ? meta.kilometraje_actual + ' km' : '—';
            const proxHor = meta.proximo_horometro_servicio != null ? meta.proximo_horometro_servicio + ' hrs' : '—';
            const proxKm = meta.proximo_kilometraje_servicio != null ? meta.proximo_kilometraje_servicio + ' km' : '—';
            const op = meta.operador_asignado || 'Sin asignar';
            const resp = meta.responsable_asignado || 'Sin asignar';
            const fAlerta = meta.fecha_alerta ? Notifications.formatTime(meta.fecha_alerta) : (n.fecha ? Notifications.formatTime(n.fecha) : '—');

            tilesHtml = `
                <div class="notif-detail-grid">
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-truck text-primary"></i>No. Económico / Placas</span>
                        <span class="stat-value"><strong>${esc(eco)}</strong> &bull; <code>${esc(placas)}</code></span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-card-text text-secondary"></i>Unidad / Modelo</span>
                        <span class="stat-value">${esc(nom)} (${esc(marca)} ${esc(mod)} ${esc(anio)})</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-speedometer text-info"></i>Horómetro / Próx. Serv.</span>
                        <span class="stat-value">${esc(horAct)} / ${esc(proxHor)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-signpost-2 text-info"></i>Kilometraje / Próx. Serv.</span>
                        <span class="stat-value">${esc(kmAct)} / ${esc(proxKm)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-person text-secondary"></i>Operador Asignado</span>
                        <span class="stat-value">${esc(op)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-person-check text-secondary"></i>Responsable</span>
                        <span class="stat-value">${esc(resp)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-shield-check text-secondary"></i>Estado Operativo</span>
                        <span class="stat-value"><span class="badge bg-dark">${esc(est)}</span></span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-calendar-event text-secondary"></i>Fecha de Alerta</span>
                        <span class="stat-value small">${esc(fAlerta)}</span>
                    </div>
                </div>
            `;
        } else if (isTool) {
            const cod = meta.codigo || meta.numero_interno || '—';
            const cat = meta.categoria || '—';
            const marca = meta.marca || '—';
            const medida = meta.medida || '—';
            const ubi = meta.ubicacion || '—';
            const est = meta.estado || '—';
            const respNombre = meta.responsable_nombre || meta.responsable || 'Sin asignar';
            const respNumero = meta.responsable_numero || '—';
            const respArea = meta.responsable_area || 'Producción';
            const usrPresto = meta.usuario_presto || '—';
            const usrRecibio = meta.usuario_recibio || '—';
            const fPrestamo = meta.fecha_prestamo ? Notifications.formatTime(meta.fecha_prestamo) : '—';
            const fDevolucion = meta.fecha_devolucion ? Notifications.formatTime(meta.fecha_devolucion) : '—';
            const fEvento = meta.fecha_evento ? Notifications.formatTime(meta.fecha_evento) : (n.fecha ? Notifications.formatTime(n.fecha) : '—');
            const obs = meta.observaciones || n.mensaje || '—';

            tilesHtml = `
                <div class="notif-detail-grid">
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-tools text-warning"></i>Código / Herramienta</span>
                        <span class="stat-value"><code>${esc(cod)}</code></span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-tag text-secondary"></i>Categoría / Medida</span>
                        <span class="stat-value">${esc(cat)} &bull; ${esc(marca)} ${medida !== '—' ? '(' + esc(medida) + ')' : ''}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-geo-alt text-secondary"></i>Ubicación Física</span>
                        <span class="stat-value">${esc(ubi)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-shield-exclamation text-warning"></i>Estado Operativo</span>
                        <span class="stat-value"><span class="badge bg-warning text-dark">${esc(est)}</span></span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-person-badge text-primary"></i>Responsable Incidente</span>
                        <span class="stat-value">${esc(respNombre)} <small class="text-muted">(${esc(respArea)})</small></span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-arrow-left-right text-info"></i>Último Movimiento</span>
                        <span class="stat-value small">Presto: ${esc(usrPresto)} | Dev.: ${esc(usrRecibio)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-calendar2-range text-secondary"></i>Fechas Préstamo/Dev.</span>
                        <span class="stat-value small">${esc(fPrestamo)} &rarr; ${esc(fDevolucion)}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-chat-left-text text-secondary"></i>Observaciones</span>
                        <span class="stat-value small text-truncate" title="${esc(obs)}">${esc(obs)}</span>
                    </div>
                </div>
            `;
        } else {
            tilesHtml = `
                <div class="notif-detail-grid">
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-tag text-secondary"></i>Tipo</span>
                        <span class="stat-value">${esc(Notifications.tipoLabel(n))}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-box text-secondary"></i>Entidad</span>
                        <span class="stat-value">${esc(n.entidad || 'Sistema')}</span>
                    </div>
                    <div class="notif-stat-tile">
                        <span class="stat-label"><i class="bi bi-clock text-secondary"></i>Fecha</span>
                        <span class="stat-value">${esc(Notifications.formatTime(n.fecha || n.fecha_creacion))}</span>
                    </div>
                </div>
            `;
        }

        return (
            '<div class="mb-2">' +
            (n.descripcion ? '<p class="small text-muted mb-3"><i class="bi bi-info-circle me-1 text-primary"></i>' + esc(n.descripcion) + '</p>' : '') +
            stockMeterHtml +
            tilesHtml +
            Notifications.actionButtonsHtml(n) +
            '</div>'
        );
    },

    getOpenNotificationIds() {
        const openPanels = document.querySelectorAll('.notif-collapse-panel.show');
        const ids = new Set(Notifications.expandedIds || []);
        openPanels.forEach((el) => {
            const id = el.getAttribute('data-notif-id');
            if (id) ids.add(String(id));
        });
        return ids;
    },

    renderAccordionItem(n, parentAccordionId, openIds = new Set()) {
        const d = TAG_DIV;
        const id = Notifications.itemId(n);
        const domId = Notifications.safeDomId(id);
        const collapseId = parentAccordionId + '_collapse_' + domId;
        const unread = Notifications.isUnread(n);
        const resolved = Notifications.isResolved(n);
        const isPage = parentAccordionId.indexOf('notifAccordion_') === 0 && parentAccordionId !== 'notifAccordion_nav';
        const meta = n.metadata || {};

        const isInv = Notifications.isInventoryItem(n);
        const isTool = Notifications.isToolItem(n);
        const isUnit = Notifications.isUnitItem(n);

        let iconTypeClass = 'icon-system';
        let iconName = 'bi-bell-fill';
        if (isInv) {
            iconTypeClass = 'icon-inventory';
            iconName = 'bi-box-seam-fill';
        } else if (isTool) {
            iconTypeClass = 'icon-tool';
            iconName = 'bi-tools';
        } else if (isUnit) {
            iconTypeClass = 'icon-unit';
            iconName = 'bi-truck-front-fill';
        }

        const stateCls = resolved ? 'notif-resolved' : (unread ? 'notif-unread' : 'notif-read');
        const itemCls = isPage
            ? ('accordion-item notif-card-modern ' + stateCls)
            : ('accordion-item ' + (unread ? 'notif-unread' : 'notif-read') + ' border-0 border-bottom');

        // Determinación de severidad / prioridad
        let priority = String(n.prioridad != null ? n.prioridad : (meta.prioridad != null ? meta.prioridad : '')).toLowerCase();
        if (!priority) {
            if (isInv && meta.stock_actual != null && Number(meta.stock_actual) === 0) {
                priority = 'critica';
            } else if (isInv && meta.stock_actual != null && meta.stock_minimo != null && Number(meta.stock_actual) <= Number(meta.stock_minimo) / 2) {
                priority = 'critica';
            } else {
                priority = 'media';
            }
        }
        let priorityBadge = '';
        if (priority === 'critica' || priority === 'alta') {
            priorityBadge = '<span class="badge-priority-critica"><i class="bi bi-exclamation-octagon-fill"></i>Crítica</span>';
        } else if (priority === 'baja') {
            priorityBadge = '<span class="badge-priority-baja"><i class="bi bi-info-circle-fill"></i>Baja</span>';
        } else {
            priorityBadge = '<span class="badge-priority-media"><i class="bi bi-exclamation-triangle-fill"></i>Media</span>';
        }

        // Badge de estado
        let stateBadge = '';
        if (resolved) {
            stateBadge = '<span class="badge-state-resolved"><i class="bi bi-check-circle-fill"></i>Resuelta</span>';
        } else if (unread) {
            stateBadge = '<span class="badge-state-unread"><i class="bi bi-circle-fill" style="font-size:0.45rem;"></i>No leída</span>';
        } else {
            stateBadge = '<span class="badge-state-read"><i class="bi bi-check2"></i>Leída</span>';
        }

        // Centro operativo
        const idCentro = n.id_centro || meta.id_centro || 1;
        const nombreCentro = n.nombre_centro || meta.nombre_centro || '';
        const centroChip = isPage
            ? ('<span class="badge-centro-chip"><i class="bi bi-geo-alt-fill"></i>#' + Notifications.escapeHtml(idCentro) + (nombreCentro ? ' ' + Notifications.escapeHtml(nombreCentro) : '') + '</span>')
            : '';

        const checkboxHtml = isPage
            ? '<div class="form-check me-2 ms-3 align-self-center" onclick="event.stopPropagation();">' +
              '<input class="form-check-input notif-checkbox" type="checkbox" value="' + Notifications.escapeHtml(String(id)) + '" data-fuente="' + Notifications.escapeHtml(n.fuente) + '" onchange="Notifications.toggleBatchActions()">' +
              '</div>'
            : '';

        const isOpen = openIds.has(String(id)) || (Notifications.expandedIds && Notifications.expandedIds.has(String(id)));
        const btnCls = 'accordion-button gap-3 flex-grow-1' + (isOpen ? '' : ' collapsed');
        const ariaExp = isOpen ? 'true' : 'false';
        const panelCls = 'accordion-collapse collapse notif-collapse-panel' + (isOpen ? ' show' : '');
        const fechaStr = Notifications.formatTime(n.fecha || n.fecha_creacion || n.fecha_alerta);

        return (
            '<' + d + ' class="' + itemCls + '">' +
            '<div class="accordion-header d-flex align-items-center">' +
            checkboxHtml +
            '<button class="' + btnCls + '" type="button" data-bs-toggle="collapse" data-bs-target="#' + collapseId + '" aria-expanded="' + ariaExp + '">' +
            '<div class="notif-icon-box ' + iconTypeClass + '"><i class="bi ' + iconName + '"></i></div>' +
            '<div class="d-flex flex-column flex-grow-1 overflow-hidden text-start">' +
            '  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">' +
            '    <span class="notif-title-text text-truncate">' + Notifications.escapeHtml(n.titulo || '') + '</span>' +
            '    <div class="d-flex flex-wrap align-items-center gap-1">' +
                   priorityBadge +
                   stateBadge +
            '    </div>' +
            '  </div>' +
            '  <div class="notif-subtitle-text text-truncate w-100 mb-2">' +
                 Notifications.escapeHtml(n.mensaje || n.descripcion || '') +
            '  </div>' +
            '  <div class="d-flex flex-wrap align-items-center gap-2">' +
                 centroChip +
            '    <span class="badge bg-light text-dark border rounded-pill px-2 py-1 small"><i class="bi bi-tag me-1 text-secondary"></i>' + Notifications.escapeHtml(Notifications.tipoLabel(n)) + '</span>' +
            '    <span class="text-muted ms-auto small" style="font-size:0.78rem;"><i class="bi bi-clock me-1"></i>' + Notifications.escapeHtml(fechaStr) + '</span>' +
            '  </div>' +
            '</div>' +
            '</button></div>' +
            '<' + d + ' id="' + collapseId + '" class="' + panelCls + '" data-notif-id="' + Notifications.escapeHtml(String(id)) + '">' +
            '<' + d + ' class="accordion-body">' +
            Notifications.renderMetaBody(n) +
            '</' + d + '></' + d + '></' + d + '>'
        );
    },

    formatTimeSummary(dateString) {
        if (!dateString) return '';
        const date = Notifications.parseApiDateTime(dateString);
        if (!date) return String(dateString);
        const now = new Date();
        const diffMs = now.getTime() - date.getTime();
        const diffSec = Math.max(0, Math.floor(diffMs / 1000));
        
        if (diffSec < 60) return 'Hace un momento';
        if (diffSec < 3600) return `Hace ${Math.floor(diffSec / 60)} min`;
        
        const isSameDay = now.getDate() === date.getDate() && 
                          now.getMonth() === date.getMonth() && 
                          now.getFullYear() === date.getFullYear();
        if (isSameDay) {
            const hours = Math.floor(diffSec / 3600);
            if (hours === 1) return 'Hace 1 hora';
            if (hours < 6) return `Hace ${hours} horas`;
            return 'Hoy';
        }

        const yesterday = new Date(now);
        yesterday.setDate(now.getDate() - 1);
        const isYesterday = yesterday.getDate() === date.getDate() && 
                            yesterday.getMonth() === date.getMonth() && 
                            yesterday.getFullYear() === date.getFullYear();
        if (isYesterday) return 'Ayer';

        const diffDays = Math.floor(diffSec / 86400);
        if (diffDays === 1) return 'Ayer';
        if (diffDays < 7) return `Hace ${diffDays} días`;

        const d = String(date.getDate()).padStart(2, '0');
        const m = String(date.getMonth() + 1).padStart(2, '0');
        return `${d}/${m}/${date.getFullYear()}`;
    },

    onDropdownItemClick(event, id) {
        if (window.location.pathname.includes('notificaciones.html')) {
            event.preventDefault();
            const dd = document.getElementById('notificationsDropdown');
            if (dd) dd.classList.remove('active');
            if (window.history && window.history.replaceState) {
                const url = new URL(window.location);
                url.searchParams.set('id', id);
                window.history.replaceState({}, '', url);
            }
            Notifications._hasFocusedTarget = false;
            Notifications.handleUrlFocus();
        }
    },

    handleUrlFocus() {
        if (!window.location.pathname.includes('notificaciones.html')) return;
        const urlParams = new URLSearchParams(window.location.search);
        const targetId = urlParams.get('id') || urlParams.get('id_alerta') || urlParams.get('alerta_id');
        if (!targetId || Notifications._hasFocusedTarget) return;

        const allItems = [...(Notifications.list || []), ...(Notifications.pageList || [])];
        const item = allItems.find((x) => String(Notifications.itemId(x)) === String(targetId));
        if (!item) return;

        // Determinar pestaña operativa
        let targetTab = 'inventario';
        if (Notifications.isToolItem(item)) {
            targetTab = 'herramientas';
        } else if (Notifications.isUnitItem(item)) {
            targetTab = 'unidades';
        }

        // Si la pestaña no está activa, cambiarla
        if (typeof switchTab === 'function') {
            switchTab(targetTab);
        }

        // Si el filtro no coincide con el estado del ítem, sincronizar filtro
        const isRes = Notifications.isResolved(item);
        if (isRes && Notifications.mainFilter !== 'resueltas') {
            Notifications.switchMainFilter('resueltas');
        } else if (item.estado === 'archivada' && Notifications.mainFilter !== 'archivadas') {
            Notifications.switchMainFilter('archivadas');
        } else if (item.estado === 'ignorada' && Notifications.mainFilter !== 'ignoradas') {
            Notifications.switchMainFilter('ignoradas');
        }

        setTimeout(() => {
            const domId = Notifications.safeDomId(targetId);
            const panel = document.querySelector(`[data-notif-id="${targetId}"]`)
                || document.getElementById(`notifAccordion_${targetTab.slice(0, 3)}_collapse_${domId}`)
                || document.querySelector(`[id*="_collapse_${domId}"]`);

            if (panel) {
                Notifications._hasFocusedTarget = true;
                panel.classList.add('show');
                Notifications.expandedIds.add(String(targetId));

                const btn = panel.previousElementSibling ? panel.previousElementSibling.querySelector('.accordion-button') : null;
                if (btn) {
                    btn.classList.remove('collapsed');
                    btn.setAttribute('aria-expanded', 'true');
                }

                const card = panel.closest('.accordion-item') || panel;
                card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                card.classList.add('notif-focused-highlight');
                setTimeout(() => {
                    card.classList.remove('notif-focused-highlight');
                }, 3500);

                if (Notifications.isUnread(item)) {
                    Notifications.markAsRead(targetId, false);
                }
            }
        }, 200);
    },

    renderDropdown(container, openIds = new Set()) {
        const active = Notifications.getActiveItems();
        const sorted = [...active].sort((a, b) => {
            const ua = Notifications.isUnread(a) ? 0 : 1;
            const ub = Notifications.isUnread(b) ? 0 : 1;
            if (ua !== ub) return ua - ub;
            const fa = String(a.fecha || a.fecha_creacion || a.fecha_alerta || '');
            const fb = String(b.fecha || b.fecha_creacion || b.fecha_alerta || '');
            return fb.localeCompare(fa);
        });

        // Limitar a aproximadamente las 5 notificaciones más recientes
        const topFive = sorted.slice(0, 5);

        if (!topFive.length) {
            container.innerHTML = `
                <div class="p-4 text-center text-muted">
                    <i class="bi bi-bell-slash fs-3 d-block mb-2 text-secondary"></i>
                    <span class="small fw-semibold">No hay alertas activas</span>
                    <p class="small text-muted mb-0 mt-1" style="font-size:0.75rem;">Todas las notificaciones operativas están al día.</p>
                </div>
            `;
            return;
        }

        const itemsHtml = topFive.map((n) => {
            const id = Notifications.itemId(n);
            const unread = Notifications.isUnread(n);
            const isInv = Notifications.isInventoryItem(n);
            const isTool = Notifications.isToolItem(n);
            const isUnit = Notifications.isUnitItem(n);
            const meta = n.metadata || {};

            let iconTypeClass = 'icon-system';
            let iconName = 'bi-bell-fill';
            if (isInv) {
                iconTypeClass = 'icon-inventory';
                iconName = 'bi-box-seam-fill';
            } else if (isTool) {
                iconTypeClass = 'icon-tool';
                iconName = 'bi-tools';
            } else if (isUnit) {
                iconTypeClass = 'icon-unit';
                iconName = 'bi-truck-front-fill';
            }

            // Título conciso
            let title = n.titulo || '';
            if (!title) {
                if (isInv) title = 'Stock de refacción';
                else if (isTool) title = 'Alerta de herramienta';
                else if (isUnit) title = 'Alerta de unidad';
                else title = 'Notificación operativa';
            }

            // Descripción breve (máximo 2 líneas por CSS clamp)
            const desc = n.mensaje || n.descripcion || '';

            // Prioridad presentada discretamente
            let priority = String(n.prioridad != null ? n.prioridad : (meta.prioridad != null ? meta.prioridad : '')).toLowerCase();
            if (!priority) {
                if (isInv && meta.stock_actual != null && Number(meta.stock_actual) === 0) {
                    priority = 'critica';
                } else if (isInv && meta.stock_actual != null && meta.stock_minimo != null && Number(meta.stock_actual) <= Number(meta.stock_minimo) / 2) {
                    priority = 'critica';
                } else {
                    priority = 'media';
                }
            }

            let priorityText = 'Prioridad media';
            let priorityClass = 'p-media';
            if (priority === 'critica' || priority === 'alta') {
                priorityText = 'Urgente';
                priorityClass = 'p-urgente';
            } else if (priority === 'baja') {
                priorityText = 'Baja';
                priorityClass = 'p-baja';
            }

            const stateText = unread ? 'Sin leer' : 'Leída';
            const timeText = Notifications.formatTimeSummary(n.fecha || n.fecha_creacion || n.fecha_alerta);

            return `
                <a href="notificaciones.html?id=${encodeURIComponent(String(id))}" 
                   class="notif-quick-item ${unread ? 'unread' : 'read'}" 
                   onclick="Notifications.onDropdownItemClick(event, '${Notifications.escapeHtml(String(id))}')"
                   title="Ver detalle de alerta en Centro de Notificaciones">
                    <div class="notif-quick-icon ${iconTypeClass}">
                        <i class="bi ${iconName}"></i>
                    </div>
                    <div class="notif-quick-body">
                        <div class="notif-quick-top">
                            <span class="notif-quick-title">${Notifications.escapeHtml(title)}</span>
                            ${unread ? '<span class="notif-unread-dot" title="Sin leer"></span>' : ''}
                        </div>
                        <p class="notif-quick-desc">${Notifications.escapeHtml(desc)}</p>
                        <div class="notif-quick-meta">
                            <span class="notif-meta-priority ${priorityClass}">${priorityText}</span>
                            <span class="notif-meta-dot">&bull;</span>
                            <span class="notif-meta-state">${stateText}</span>
                            <span class="notif-meta-dot">&bull;</span>
                            <span class="notif-meta-time">${Notifications.escapeHtml(timeText)}</span>
                        </div>
                    </div>
                </a>
            `;
        }).join('');

        container.innerHTML = itemsHtml;
        container.classList.add('p-0');
    },

    getCurrentTab() {
        const activeTabEl = document.querySelector('.nav-pills .nav-link.active');
        if (!activeTabEl) {
            const urlParams = new URLSearchParams(window.location.search);
            return urlParams.get('tab') || 'inventario';
        }
        const onclickAttr = activeTabEl.getAttribute('onclick') || '';
        if (onclickAttr.includes("'unidades'")) return 'unidades';
        if (onclickAttr.includes("'herramientas'")) return 'herramientas';
        if (onclickAttr.includes("'hibrido'")) return 'hibrido';
        return 'inventario';
    },

    syncFilterUI() {
        const filter = Notifications.mainFilter;
        const selectFiltro = document.getElementById('selectFiltroEstado');
        if (selectFiltro) {
            selectFiltro.value = filter;
        }
        
        ['activas', 'archivadas', 'resueltas', 'criticas', 'ignoradas'].forEach(f => {
            const btn = document.getElementById('btnFiltro' + f.charAt(0).toUpperCase() + f.slice(1));
            if (btn) {
                if (f === filter) btn.classList.add('active');
                else btn.classList.remove('active');
            }
        });
        
        // Actualizar texto e icono del dropdown del filtro principal
        const dropdownText = document.getElementById('dropdownFiltroText');
        const dropdownIcon = document.getElementById('dropdownFiltroIcon');
        if (dropdownText) {
            const labelMap = {
                'activas': 'Activas',
                'criticas': 'Críticas',
                'archivadas': 'Archivadas',
                'resueltas': 'Resueltas',
                'ignoradas': 'Ignoradas'
            };
            dropdownText.textContent = labelMap[filter] || 'Activas';
        }
        if (dropdownIcon) {
            dropdownIcon.className = '';
            if (filter === 'activas') dropdownIcon.className = 'bi bi-bell-fill me-2';
            else if (filter === 'archivadas') dropdownIcon.className = 'bi bi-archive-fill me-2';
            else if (filter === 'resueltas') dropdownIcon.className = 'bi bi-check-circle-fill me-2';
        }
        
        const btnArchivar = document.getElementById('btnBatchArchivar');
        const btnRestaurar = document.getElementById('btnBatchRestaurar');
        const btnResolver = document.getElementById('btnBatchResolver');
        
        if (btnArchivar) btnArchivar.classList.toggle('d-none', filter !== 'activas');
        if (btnRestaurar) btnRestaurar.classList.toggle('d-none', filter !== 'archivadas');
        if (btnResolver) btnResolver.classList.toggle('d-none', filter === 'resueltas');
        
        const batchGroup = document.getElementById('batchActionsGroup');
        if (batchGroup) batchGroup.classList.add('d-none');
    },

    switchMainFilter(filter) {
        Notifications.mainFilter = filter;
        
        if (window.location.pathname.includes('notificaciones.html')) {
            const currentTab = Notifications.getCurrentTab();
            const url = new URL(window.location);
            url.searchParams.set('tab', currentTab);
            url.searchParams.set('filtro', filter);
            if (window.history && window.history.replaceState) {
                window.history.replaceState({}, '', url);
            }
        }

        Notifications.syncFilterUI();
        Notifications.fetch();
    },

    applySubFilter() {
        const select = document.getElementById('subFiltroLectura');
        if (select) {
            Notifications.subFilter = select.value;
        }
        Notifications.render();
    },

    toggleBatchActions() {
        const checked = document.querySelectorAll('.notif-checkbox:checked').length;
        const batchGroup = document.getElementById('batchActionsGroup');
        if (batchGroup) {
            if (checked > 0) {
                batchGroup.classList.remove('d-none');
                batchGroup.classList.add('d-flex');
            } else {
                batchGroup.classList.add('d-none');
                batchGroup.classList.remove('d-flex');
            }
        }
    },

    batchAction: async (action) => {
        const checkboxes = document.querySelectorAll('.notif-checkbox:checked');
        if (!checkboxes.length) return;
        
        const promises = Array.from(checkboxes).map(cb => {
            const id = cb.value;
            const fuente = cb.getAttribute('data-fuente');
            
            if (action === 'archivar') {
                return API.post('/notificaciones/archivar.php', { id: id, fuente: fuente });
            } else if (action === 'restaurar') {
                return API.post('/notificaciones/desarchivar.php', { id: id, fuente: fuente });
            } else if (action === 'resolver') {
                return API.post('/notificaciones/marcar_resuelta.php', { id: id, fuente: fuente });
            }
        });
        
        try {
            await Promise.all(promises);
            if (typeof UI !== 'undefined') {
                UI.showToast('Acción masiva completada con éxito.', 'success');
            }
            
            const batchGroup = document.getElementById('batchActionsGroup');
            if (batchGroup) batchGroup.classList.add('d-none');
            
            if (window.location.pathname.includes('notificaciones.html')) {
                window.location.reload();
            } else {
                await Notifications.fetch();
            }
        } catch (error) {
            console.error('Error in batch action:', error);
            if (typeof UI !== 'undefined') {
                UI.showToast('Error al procesar la acción masiva.', 'error');
            }
        }
    },

    archive: async (id, btnElement = null) => {
        if (Notifications._isActionPending) return;
        Notifications._isActionPending = true;

        let origHtml = '';
        if (btnElement) {
            origHtml = btnElement.innerHTML;
            btnElement.disabled = true;
            btnElement.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Archivando...';
        }

        try {
            const n = (Notifications.pageList || []).find((x) => String(Notifications.itemId(x)) === String(id));
            await API.post('/notificaciones/archivar.php', { id: id, fuente: n ? n.fuente : undefined });
            if (typeof UI !== 'undefined') UI.showToast('Elemento archivado.', 'success');
            await Notifications.fetch();
        } catch (error) {
            console.error('Error archiving notification:', error);
            if (btnElement && origHtml) {
                btnElement.disabled = false;
                btnElement.innerHTML = origHtml;
            }
        } finally {
            Notifications._isActionPending = false;
        }
    },
    
    unarchive: async (id, btnElement = null) => {
        if (Notifications._isActionPending) return;
        Notifications._isActionPending = true;

        let origHtml = '';
        if (btnElement) {
            origHtml = btnElement.innerHTML;
            btnElement.disabled = true;
            btnElement.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Restaurando...';
        }

        try {
            const n = (Notifications.pageList || []).find((x) => String(Notifications.itemId(x)) === String(id));
            await API.post('/notificaciones/desarchivar.php', { id: id, fuente: n ? n.fuente : undefined });
            if (typeof UI !== 'undefined') UI.showToast('Elemento restaurado.', 'success');
            await Notifications.fetch();
        } catch (error) {
            console.error('Error restoring notification:', error);
            if (btnElement && origHtml) {
                btnElement.disabled = false;
                btnElement.innerHTML = origHtml;
            }
        } finally {
            Notifications._isActionPending = false;
        }
    },

    goResolve(id) {
        const n = (Notifications.list || []).find((x) => String(Notifications.itemId(x)) === String(id))
            || (Notifications.pageList || []).find((x) => String(Notifications.itemId(x)) === String(id));
        if (!n) return;

        if (n.url_resolver) {
            if (Notifications.isUnread(n)) {
                Notifications.markAsRead(id, false);
            }
            window.location.href = n.url_resolver;
            return;
        }
        
        const meta = n.metadata || {};
        const refId = n.id_refaccion || meta.id_refaccion || (n.modulo_destino === 'refacciones' ? n.id_relacionado : null);
        const toolId = n.id_herramienta || meta.id_herramienta || (n.modulo_destino === 'herramientas' ? n.id_relacionado : null);
        const unitId = n.id_unidad || meta.id_unidad || (n.modulo_destino === 'unidades' ? n.id_relacionado : null);

        if (unitId || n.modulo_destino === 'unidades' || (n.tipo || '').includes('horas') || (n.tipo || '').includes('kilometros') || (n.tipo || '').includes('mantenimiento')) {
            const targetId = unitId || (n.modulo_destino === 'unidades' ? n.id_relacionado : null);
            if (targetId) {
                if (Notifications.isUnread(n)) {
                    Notifications.markAsRead(id, false);
                }
                window.location.href = `unidades.html?action=historial&id=${targetId}&origin=notification`;
                return;
            }
        }
        
        if (toolId || n.modulo_destino === 'herramientas' || (n.tipo || '').includes('herramienta')) {
            const targetId = toolId || (n.modulo_destino === 'herramientas' ? n.id_relacionado : null);
            if (targetId) {
                if (Notifications.isUnread(n)) {
                    Notifications.markAsRead(id, false);
                }
                window.location.href = `herramientas.html?action=edit&id=${targetId}&origin=notification`;
                return;
            }
        }

        if (Notifications.isInventoryItem(n) || refId) {
            const targetId = refId || (n.modulo_destino === 'refacciones' ? n.id_relacionado : null);
            if (targetId) {
                if (Notifications.isUnread(n)) {
                    Notifications.markAsRead(id, false);
                }
                window.location.href = `refacciones.html?action=edit&id=${targetId}&from_notif=1`;
                return;
            }
        }

        const url = Notifications.buildUrl(n);
        if (Notifications.isUnread(n)) {
            Notifications.markAsRead(id, false);
        }
        window.location.href = url;
    },

    buildUrl(n) {
        const modulo = n.modulo_destino || 'dashboard';
        const idRel =
            n.id_relacionado ||
            (n.metadata && (n.metadata.id_refaccion || n.metadata.id_unidad || n.metadata.id_herramienta));
        const pages = {
            refacciones: 'refacciones.html',
            unidades: 'unidades.html',
            herramientas: 'herramientas.html',
            servicios: 'servicios.html',
        };
        const page = pages[modulo] || 'dashboard.html';
        if (!idRel) {
            if (modulo === 'herramientas' && (n.tipo || '').includes('prestamo')) {
                return page + '?tab=prestamos';
            }
            return page;
        }
        const q = new URLSearchParams({ id: String(idRel) });
        if (modulo === 'herramientas' && (n.tipo || '').includes('prestamo')) {
            q.set('tab', 'prestamos');
        }
        return page + '?' + q.toString();
    },

    markAsRead: async (id, showToast = true) => {
        try {
            const n = Notifications.list.find((x) => String(Notifications.itemId(x)) === String(id));
            
            // Actualizar estado local inmediatamente para no tener que hacer un fetch completo que destruya el DOM
            if (n) {
                if (n.estado_visual) n.estado_visual = 'leida';
                n.leido = 1;
                n.leida = 1;
            }
            
            await API.post('/notificaciones/marcar_leida.php', { id: id, fuente: n ? n.fuente : undefined });
            if (typeof HybridArchitecture !== 'undefined') {
                HybridArchitecture.loadDashboard();
            }
            if (showToast && typeof UI !== 'undefined') {
                UI.showToast('Marcada como leída. Permanece hasta resolver el problema.', 'success');
            }
            
            // Actualizar visualmente en el DOM sin recargar todo el HTML
            const items = document.querySelectorAll(`[data-notif-id="${Notifications.escapeHtml(String(id))}"]`);
            let updatedDom = false;
            
            items.forEach(panel => {
                const item = panel.closest('.accordion-item');
                if (item) {
                    item.classList.remove('notif-unread');
                    item.classList.add('notif-read');
                    
                    const badgeContainer = item.querySelector('.d-flex.justify-content-between.align-items-center.mb-1.gap-2');
                    if (badgeContainer) {
                        const oldBadge = badgeContainer.querySelector('.notif-badge-unread');
                        if (oldBadge) {
                            oldBadge.outerHTML = '<span class="badge rounded-pill notif-badge-read">Leída</span>';
                        }
                    }
                    
                    const actionsContainer = item.querySelector('.notif-actions');
                    if (actionsContainer) {
                        Array.from(actionsContainer.querySelectorAll('button')).forEach(b => {
                            if (b.textContent.includes('Marcar leída')) b.remove();
                        });
                    }
                    updatedDom = true;
                }
            });
            
            if (!updatedDom) {
                // Si no se encontró el elemento en el DOM, hacer el fetch normal
                await Notifications.fetch();
                return;
            }
            
            // Actualizar contadores globales visuales
            const unread = Notifications.getUnreadCount();
            const countBadge = document.getElementById('notificationCount');
            if (countBadge) {
                if (unread > 0) {
                    countBadge.textContent = unread > 99 ? '99+' : String(unread);
                    countBadge.classList.remove('d-none');
                } else {
                    countBadge.classList.add('d-none');
                    countBadge.textContent = '0';
                }
            }
            
            // Actualizar contadores de página si estamos en notificaciones.html
            const active = Notifications.getActiveItems();
            const unitCountEl = document.getElementById('unitAlertsCount');
            if (unitCountEl) {
                const unitList = active.filter((x) => Notifications.isUnitItem(x) || (x.fuente === 'alerta' && !Notifications.isInventoryItem(x)));
                const unitUnread = unitList.filter((x) => Notifications.isUnread(x)).length;
                unitCountEl.textContent = String(unitUnread || unitList.length);
                unitCountEl.classList.toggle('d-none', unitList.length === 0);
            }

            const invCountEl = document.getElementById('inventoryAlertsCount');
            if (invCountEl) {
                const inventoryList = active.filter((x) => Notifications.isInventoryItem(x));
                const invUnread = inventoryList.filter((x) => Notifications.isUnread(x)).length;
                invCountEl.textContent = String(invUnread || inventoryList.length);
                invCountEl.classList.toggle('d-none', inventoryList.length === 0);
            }
            
        } catch (error) {
            console.error('Error marking as read:', error);
        }
    },

    markResolved: async (id, btnElement = null, estado = 'atendida') => {
        if (Notifications._isActionPending) return;
        Notifications._isActionPending = true;

        let origHtml = '';
        if (btnElement) {
            origHtml = btnElement.innerHTML;
            btnElement.disabled = true;
            btnElement.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span>Resolviendo...';
        }

        const n = Notifications.list.find((x) => String(Notifications.itemId(x)) === String(id))
            || (Notifications.pageList || []).find((x) => String(Notifications.itemId(x)) === String(id));

        try {
            await API.post('/notificaciones/marcar_resuelta.php', {
                id: id,
                fuente: n ? n.fuente : undefined,
                estado: estado,
            });
            if (typeof UI !== 'undefined') UI.showToast('Alerta marcada como resuelta exitosamente.', 'success');
            if (typeof HybridArchitecture !== 'undefined' && HybridArchitecture.loadDashboard) {
                HybridArchitecture.loadDashboard();
            }
            await Notifications.fetch();
        } catch (error) {
            console.error('Error resolving notification:', error);
            if (typeof UI !== 'undefined') UI.showToast('Error al resolver la alerta: ' + (error.message || 'error desconocido'), 'error');
            if (btnElement && origHtml) {
                btnElement.disabled = false;
                btnElement.innerHTML = origHtml;
            }
        } finally {
            Notifications._isActionPending = false;
        }
    },

    markAllRead: async () => {
        try {
            await API.post('/notificaciones/marcar_leida.php', {});
            if (typeof HybridArchitecture !== 'undefined') {
                HybridArchitecture.loadDashboard();
            }
            if (typeof UI !== 'undefined') UI.showToast('Todas marcadas como leídas.', 'success');
            await Notifications.fetch();
        } catch (error) {
            console.error('Error marking all as read:', error);
        }
    },

    formatTime(dateString) {
        if (!dateString) return '';
        const date = Notifications.parseApiDateTime(dateString);
        if (!date) return String(dateString);
        const now = new Date();
        const diffInSeconds = Math.floor((now - date) / 1000);
        if (diffInSeconds < 60) return 'Hace un momento';
        if (diffInSeconds < 3600) return 'Hace ' + Math.floor(diffInSeconds / 60) + ' min';
        if (diffInSeconds < 86400) return 'Hace ' + Math.floor(diffInSeconds / 3600) + ' h';
        const [datePart] = String(dateString).split(' ');
        const [year, month, day] = datePart.split('-');
        return year && month && day ? `${day}/${month}/${year}` : String(dateString);
    },

    parseApiDateTime(dateString) {
        const [datePart, timePart = '00:00:00'] = String(dateString).split(' ');
        const [year, month, day] = datePart.split('-').map(Number);
        const [hour = 0, minute = 0, second = 0] = timePart.split(':').map(Number);
        if (!year || !month || !day) return null;
        return new Date(year, month - 1, day, hour, minute, second);
    },

    escapeHtml(s) {
        if (s == null) return '';
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    },
};

document.addEventListener('DOMContentLoaded', () => {
    const rawUser = localStorage.getItem('usuario');
    if (rawUser) {
        try {
            const userObj = JSON.parse(rawUser);
            if (userObj && userObj.rol === 'nube') {
                return;
            }
        } catch (e) {}
        Notifications.init();
    }
    if (localStorage.getItem('token')) {
        import('./push-notifications.js')
            .then((mod) => {
                const Push = mod.default || window.PushNotifications;
                if (Push && Push.init) {
                    return Push.init().then(() => Push.showNavHintOnce && Push.showNavHintOnce());
                }
                return undefined;
            })
            .catch(() => {});
    }
});
