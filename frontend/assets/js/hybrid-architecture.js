/**
 * SIGMURH — Fase 3: Módulo de Visualización de Arquitectura Híbrida (MySQL + MongoDB Atlas)
 * Consume:
 *   - GET  /api/services/notificaciones/hibrido_dashboard.php
 *   - GET  /api/services/notificaciones/hibrido_entidad.php
 *   - POST /api/services/notificaciones/hibrido_simular_push.php
 */
const HybridArchitecture = {
    data: null,
    selectedEntityType: 'refacciones',
    selectedEntityId: null,
    filters: {
        categoria: 'todas',
        estado: 'todos',
        fecha_desde: '',
        fecha_hasta: ''
    },

    init: async () => {
        if (!document.getElementById('tab-hibrido')) return;
        await HybridArchitecture.loadDashboard();
    },

    loadDashboard: async () => {
        const statusBanner = document.getElementById('hybridStatusBanner');
        try {
            const params = new URLSearchParams({
                categoria: HybridArchitecture.filters.categoria || 'todas',
                estado: HybridArchitecture.filters.estado || 'todos',
                fecha_desde: HybridArchitecture.filters.fecha_desde || '',
                fecha_hasta: HybridArchitecture.filters.fecha_hasta || '',
                limit: '40'
            });

            const res = await API.get('/notificaciones/hibrido_dashboard.php?' + params.toString());
            if (!res || !res.success || !res.data) {
                throw new Error((res && res.message) || 'No se pudo cargar el panel híbrido');
            }

            HybridArchitecture.data = res.data;
            HybridArchitecture.renderTopBanner(res.data);
            HybridArchitecture.renderAggregations(res.data);
            HybridArchitecture.renderEntitySelector(res.data);
            HybridArchitecture.renderDocumentaryFeed(res.data);

            // Actualizar contador de la pestaña híbrida
            const tabBadge = document.getElementById('hybridAlertsCount');
            if (tabBadge && res.data.feed_documental) {
                const totalDocs = (res.data.feed_documental.notificaciones?.length || 0) + (res.data.feed_documental.eventos?.length || 0);
                tabBadge.textContent = String(totalDocs);
                tabBadge.classList.toggle('d-none', totalDocs === 0);
            }
        } catch (err) {
            console.error('[HybridArchitecture] Error:', err);
            if (statusBanner) {
                statusBanner.innerHTML = `
                    <div class="alert alert-warning d-flex align-items-center justify-content-between mb-4 rounded-4 shadow-sm border-warning">
                        <div>
                            <i class="bi bi-exclamation-triangle-fill me-2"></i>
                            <strong>Modo Contingencia:</strong> No se pudo consultar el panel híbrido en este momento (${HybridArchitecture.esc(err.message)}).
                        </div>
                        <button class="btn btn-sm btn-outline-dark rounded-pill" onclick="HybridArchitecture.loadDashboard()">
                            <i class="bi bi-arrow-clockwise me-1"></i>Reintentar
                        </button>
                    </div>
                `;
            }
        }
    },

    renderTopBanner: (data) => {
        const el = document.getElementById('hybridStatusBanner');
        if (!el) return;
        const st = (data && data.mongo_status) ? data.mongo_status : null;
        if (st && st.connected === false) {
            const motivo = st.error || 'No se pudo establecer comunicación con MongoDB Atlas.';
            const phpVer = st.php_version ? `PHP ${st.php_version}` : 'PHP';
            const extInfo = st.ext_mongodb ? 'ext-mongodb: activa' : 'ext-mongodb: no activa';
            const privInfo = st.config_via_sigmurh_private ? 'sigmurh_private: leído OK' : 'sigmurh_private: NO detectado';
            el.innerHTML = `
                <div class="alert alert-danger d-flex align-items-center justify-content-between mb-4 rounded-4 shadow-sm border-danger">
                    <div>
                        <div>
                            <i class="bi bi-exclamation-octagon-fill me-2"></i>
                            <strong>Error de conexión con MongoDB Atlas:</strong>
                            ${HybridArchitecture.esc(motivo)}
                        </div>
                        <div class="small mt-1 opacity-75">
                            Diagnóstico: <code>${HybridArchitecture.esc(phpVer)}</code> &bull;
                            <code>${HybridArchitecture.esc(extInfo)}</code> &bull;
                            <code>${HybridArchitecture.esc(privInfo)}</code>
                        </div>
                    </div>
                    <button class="btn btn-sm btn-outline-danger rounded-pill ms-3 flex-shrink-0" onclick="HybridArchitecture.loadDashboard()">
                        <i class="bi bi-arrow-clockwise me-1"></i>Reintentar
                    </button>
                </div>
            `;
            return;
        }
        if (st && st.connected === true) {
            const driverLabel = st.driver_mode ? ` | Driver: ${st.driver_mode}` : '';
            el.innerHTML = `
                <div class="alert alert-success d-flex align-items-center justify-content-between py-2 px-3 mb-4 rounded-4 shadow-sm border-success">
                    <div class="small">
                        <i class="bi bi-check-circle-fill me-2"></i>
                        <strong>MongoDB Atlas Conectado:</strong> Base documental <code>${HybridArchitecture.esc(st.database || 'sigmurh_fase2')}</code> activa (${HybridArchitecture.esc(st.ping_ms ?? 'OK')} ms${HybridArchitecture.esc(driverLabel)}).
                    </div>
                    <button class="btn btn-sm btn-outline-success rounded-pill py-0 px-3" onclick="switchTab('hibrido')">
                        Ver registros NoSQL
                    </button>
                </div>
            `;
            return;
        }
        el.innerHTML = '';
    },

    renderAggregations: (data) => {
        const container = document.getElementById('hybridAggregationsContainer');
        if (!container) return;

        const ind = data.indicadores || {};
        const evCat = ind.eventos_por_categoria || [];
        const notifEst = ind.notificaciones_por_estado || [];
        const alCentro = ind.alertas_por_centro || [];
        const incRec = ind.incidencias_recientes || [];

        // Corrección de llaves de datos
        const totalEventos = evCat.reduce((acc, x) => acc + (Number(x.total_eventos || x.total) || 0), 0);
        const totalNotif = notifEst.reduce((acc, x) => acc + (Number(x.total) || 0), 0);
        const totalCentrosConAlertas = alCentro.length;

        // Formateo de categorías con normalización de nombres
        const catItems = evCat.length
            ? evCat.map(c => {
                let catName = (c.categoria || 'sin_categoria').toLowerCase();
                if (catName === 'refaccion') catName = 'refacciones';
                const count = c.total_eventos || c.total || 0;
                return `
                    <div class="kpi-breakdown-item">
                        <span class="text-capitalize"><i class="bi bi-dot text-primary fs-5 align-middle"></i>${HybridArchitecture.esc(catName)}</span>
                        <span class="badge bg-light text-dark border fw-bold">${HybridArchitecture.esc(count)}</span>
                    </div>
                `;
            }).join('')
            : '<div class="text-muted small py-2">Sin eventos documentales registrados</div>';

        // Formateo de estados de despacho y lectura
        const estItems = notifEst.length
            ? notifEst.map(e => `
                <div class="kpi-breakdown-item">
                    <span><code>${HybridArchitecture.esc(e.estado_envio)}</code></span>
                    <span>
                        <span class="badge bg-primary-subtle text-primary me-1" title="Total documentos">${HybridArchitecture.esc(e.total)}</span>
                        <span class="badge bg-success-subtle text-success" title="Lecturas"><i class="bi bi-check2-all"></i> ${HybridArchitecture.esc(e.total_lecturas || e.con_lecturas || 0)}</span>
                    </span>
                </div>
            `).join('')
            : '<div class="text-muted small py-2">Sin notificaciones documentales</div>';

        // Formateo de aislamiento por centro con cifra numérica
        const centroItems = alCentro.length
            ? alCentro.map(ac => {
                const totalAlertas = ac.total_notificaciones != null ? ac.total_notificaciones : (ac.total_alertas != null ? ac.total_alertas : (ac.total != null ? ac.total : 0));
                const cNombre = ac.nombre_centro || ('Centro #' + (ac.id_centro ?? 1));
                return `
                    <div class="kpi-breakdown-item">
                        <span class="text-truncate me-1" style="max-width: 170px;" title="${HybridArchitecture.esc(cNombre)}">
                            <i class="bi bi-building me-1 text-secondary"></i>#${HybridArchitecture.esc(ac.id_centro)} ${HybridArchitecture.esc(cNombre)}
                        </span>
                        <span class="badge bg-dark fw-bold">${HybridArchitecture.esc(totalAlertas)} docs</span>
                    </div>
                `;
            }).join('')
            : '<div class="text-muted small py-2">Sin datos por centro</div>';

        // Formateo de incidencias recientes
        const incItems = incRec.slice(0, 3).map(inc => {
            const entidadTipo = inc.referencia_relacional ? inc.referencia_relacional.tipo_entidad : (inc.categoria || 'sistema');
            const entidadId = inc.referencia_relacional ? inc.referencia_relacional.id_entidad : (inc.id_entidad ?? '—');
            const actorNom = inc.actor_nombre || inc.actor?.nombre || 'Sistema';
            const fStr = (inc.timestamp || '').slice(0, 16);

            return `
                <div class="py-2 border-bottom border-light">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="badge bg-secondary-subtle text-dark small" style="font-size:0.7rem;">${HybridArchitecture.esc(inc.tipo_evento)}</span>
                        <span class="text-muted" style="font-size:0.72rem;"><i class="bi bi-clock me-1"></i>${HybridArchitecture.esc(fStr)}</span>
                    </div>
                    <div class="text-truncate text-muted small" style="font-size:0.78rem;">
                        ${HybridArchitecture.esc(entidadTipo)} <strong>#${HybridArchitecture.esc(entidadId)}</strong> &bull; Actor: <em>${HybridArchitecture.esc(actorNom)}</em>
                    </div>
                </div>
            `;
        }).join('') || '<div class="text-muted small py-2">Sin incidencias recientes</div>';

        container.innerHTML = `
            <div class="row g-3 mb-4">
                <!-- KPI 1: Eventos por Categoría ($group) -->
                <div class="col-12 col-md-6 col-xl-3">
                    <div class="kpi-card-premium">
                        <div>
                            <div class="kpi-card-header">
                                <span class="kpi-card-label">Eventos Operativos</span>
                                <div class="kpi-card-icon" style="background-color: var(--tc-primary-light); color: var(--tc-primary);">
                                    <i class="bi bi-journal-code"></i>
                                </div>
                            </div>
                            <div class="kpi-card-number">${totalEventos}</div>
                            <div class="small text-muted" style="font-size:0.75rem;">Colección: <code>eventos_sigmurh</code></div>
                        </div>
                        <div class="kpi-breakdown-list">${catItems}</div>
                    </div>
                </div>

                <!-- KPI 2: Notificaciones y Despacho ($group) -->
                <div class="col-12 col-md-6 col-xl-3">
                    <div class="kpi-card-premium">
                        <div>
                            <div class="kpi-card-header">
                                <span class="kpi-card-label">Notificaciones Documentales</span>
                                <div class="kpi-card-icon" style="background-color: var(--tc-accent-light); color: var(--tc-accent);">
                                    <i class="bi bi-send-check-fill"></i>
                                </div>
                            </div>
                            <div class="kpi-card-number">${totalNotif}</div>
                            <div class="small text-muted" style="font-size:0.75rem;">Colección: <code>notificaciones</code></div>
                        </div>
                        <div class="kpi-breakdown-list">${estItems}</div>
                    </div>
                </div>

                <!-- KPI 3: Aislamiento por Centro ($group) -->
                <div class="col-12 col-md-6 col-xl-3">
                    <div class="kpi-card-premium">
                        <div>
                            <div class="kpi-card-header">
                                <span class="kpi-card-label">Aislamiento por Centro</span>
                                <div class="kpi-card-icon" style="background-color: rgba(15, 23, 42, 0.08); color: var(--tc-slate-800);">
                                    <i class="bi bi-shield-lock-fill"></i>
                                </div>
                            </div>
                            <div class="kpi-card-number">${totalCentrosConAlertas} <span class="fs-6 fw-normal text-muted">centros</span></div>
                            <div class="small text-muted" style="font-size:0.75rem;">Partición estricta: <code>id_centro</code></div>
                        </div>
                        <div class="kpi-breakdown-list">${centroItems}</div>
                    </div>
                </div>

                <!-- KPI 4: Incidencias Recientes ($sort + $limit) -->
                <div class="col-12 col-md-6 col-xl-3">
                    <div class="kpi-card-premium">
                        <div>
                            <div class="kpi-card-header">
                                <span class="kpi-card-label">Incidencias Recientes</span>
                                <div class="kpi-card-icon" style="background-color: var(--tc-danger-bg); color: var(--tc-danger);">
                                    <i class="bi bi-activity"></i>
                                </div>
                            </div>
                            <div class="kpi-card-number">${incRec.length} <span class="fs-6 fw-normal text-muted">últimas</span></div>
                            <div class="small text-muted" style="font-size:0.75rem;">Tiempo real BSON <code>UTCDateTime</code></div>
                        </div>
                        <div class="kpi-breakdown-list">${incItems}</div>
                    </div>
                </div>
            </div>
        `;
    },

    renderEntitySelector: (data) => {
        const selectTypeEl = document.getElementById('hybridSelectEntityType');
        const selectEntityEl = document.getElementById('hybridSelectEntityId');
        if (!selectTypeEl || !selectEntityEl) return;

        const catalog = data.catalogo_entidades_mysql || {};
        const type = selectTypeEl.value || HybridArchitecture.selectedEntityType || 'refacciones';
        HybridArchitecture.selectedEntityType = type;

        const items = catalog[type] || [];
        if (!items.length) {
            selectEntityEl.innerHTML = '<option value="">No hay registros en este centro operativo</option>';
            return;
        }

        selectEntityEl.innerHTML = items.map(item => {
            let label = '';
            if (type === 'refacciones') {
                label = `#${item.id} — ${item.nombre} (Parte: ${item.numero_parte || 'S/N'} | Stock: ${item.stock_actual}/${item.stock_minimo})`;
            } else if (type === 'unidades') {
                label = `#${item.id} — ${item.nombre} (Eco: ${item.numero_economico || 'S/N'} | Estado: ${item.estado})`;
            } else {
                label = `#${item.id} (${item.codigo}) — ${item.nombre} (Estado: ${item.estado})`;
            }
            return `<option value="${HybridArchitecture.esc(item.id)}">${HybridArchitecture.esc(label)}</option>`;
        }).join('');

        // Cargar automáticamente la primera entidad para demostración inmediata
        if (items[0] && items[0].id) {
            HybridArchitecture.inspectSelectedEntity();
        }
    },

    onEntityTypeChange: () => {
        if (!HybridArchitecture.data) return;
        const selectTypeEl = document.getElementById('hybridSelectEntityType');
        if (selectTypeEl) {
            HybridArchitecture.selectedEntityType = selectTypeEl.value;
        }
        HybridArchitecture.renderEntitySelector(HybridArchitecture.data);
    },

    inspectSelectedEntity: async () => {
        const selectTypeEl = document.getElementById('hybridSelectEntityType');
        const selectEntityEl = document.getElementById('hybridSelectEntityId');
        const resultContainer = document.getElementById('hybridSqlNoSqlComparison');
        if (!selectTypeEl || !selectEntityEl || !resultContainer) return;

        const tipo = selectTypeEl.value;
        const id = selectEntityEl.value;
        if (!id) {
            resultContainer.innerHTML = '<div class="alert alert-light border text-muted">Selecciona una entidad del catálogo para consultar MySQL y MongoDB Atlas en paralelo.</div>';
            return;
        }

        resultContainer.innerHTML = `
            <div class="text-center py-5">
                <div class="spinner-border text-primary mb-2"></div>
                <div class="text-muted small">Consultando registro transaccional en MySQL y documentos vinculados en MongoDB Atlas...</div>
            </div>
        `;

        try {
            const res = await API.get(`/notificaciones/hibrido_entidad.php?tipo_entidad=${encodeURIComponent(tipo)}&id_entidad=${encodeURIComponent(id)}`);
            if (!res || !res.success || !res.data) {
                throw new Error((res && res.message) || 'Error al consultar entidad híbrida');
            }

            const d = res.data;
            const sql = d.mysql_transaccional || {};
            const reg = sql.registro_entidad || {};
            const histSql = sql.historial_sql || [];
            const alertasSql = sql.alertas_relacionales || [];

            const mongo = d.mongodb_documental || {};
            const eventosMongo = mongo.eventos_sigmurh || [];
            const notifsMongo = mongo.notificaciones || [];

            let sqlFieldsHtml = '';
            if (d.tipo_entidad === 'refacciones') {
                sqlFieldsHtml = `
                    <tr><th>ID Refacción (PK)</th><td><code>#${HybridArchitecture.esc(reg.id_refaccion)}</code></td></tr>
                    <tr><th>Nombre / No. Parte</th><td><strong>${HybridArchitecture.esc(reg.nombre)}</strong> (<code>${HybridArchitecture.esc(reg.numero_parte || '—')}</code>)</td></tr>
                    <tr><th>Centro Operativo (FK)</th><td>#${HybridArchitecture.esc(reg.id_centro)} — ${HybridArchitecture.esc(reg.nombre_centro || '')}</td></tr>
                    <tr><th>Stock Actual / Mínimo</th><td><span class="badge ${Number(reg.stock_actual) <= Number(reg.stock_minimo) ? 'bg-danger' : 'bg-success'}">${HybridArchitecture.esc(reg.stock_actual)} / mín. ${HybridArchitecture.esc(reg.stock_minimo)} ${HybridArchitecture.esc(reg.unidad_medida || 'pz')}</span></td></tr>
                    <tr><th>Ubicación / Marca</th><td>${HybridArchitecture.esc(reg.ubicacion_almacen || '—')} &bull; ${HybridArchitecture.esc(reg.marca || '—')}</td></tr>
                `;
            } else if (d.tipo_entidad === 'unidades') {
                sqlFieldsHtml = `
                    <tr><th>ID Unidad (PK)</th><td><code>#${HybridArchitecture.esc(reg.id_unidad)}</code></td></tr>
                    <tr><th>Unidad / No. Económico</th><td><strong>${HybridArchitecture.esc(reg.nombre_unidad)}</strong> (Eco: <code>${HybridArchitecture.esc(reg.numero_economico || '—')}</code>)</td></tr>
                    <tr><th>Centro Operativo (FK)</th><td>#${HybridArchitecture.esc(reg.id_centro)} — ${HybridArchitecture.esc(reg.nombre_centro || '')}</td></tr>
                    <tr><th>Estado Operativo</th><td><span class="badge bg-dark">${HybridArchitecture.esc(reg.estado)}</span></td></tr>
                    <tr><th>Horómetro / Kilometraje</th><td>${HybridArchitecture.esc(reg.horas_actuales ?? 0)} hrs &bull; ${HybridArchitecture.esc(reg.kilometraje_actual ?? 0)} km</td></tr>
                `;
            } else {
                sqlFieldsHtml = `
                    <tr><th>ID Herramienta (PK)</th><td><code>#${HybridArchitecture.esc(reg.id_herramienta)}</code> (Código: <code>${HybridArchitecture.esc(reg.codigo_unico)}</code>)</td></tr>
                    <tr><th>Nombre / Marca / Medida</th><td><strong>${HybridArchitecture.esc(reg.nombre)}</strong> (${HybridArchitecture.esc(reg.marca || '—')} / ${HybridArchitecture.esc(reg.medida || '—')})</td></tr>
                    <tr><th>Centro Operativo (FK)</th><td>#${HybridArchitecture.esc(reg.id_centro)} — ${HybridArchitecture.esc(reg.nombre_centro || '')}</td></tr>
                    <tr><th>Estado Individual</th><td><span class="badge bg-warning text-dark">${HybridArchitecture.esc(reg.estado)}</span></td></tr>
                    <tr><th>Ubicación</th><td>${HybridArchitecture.esc(reg.ubicacion || '—')}</td></tr>
                `;
            }

            const mongoDocsCombined = [
                ...eventosMongo.map(ev => ({ _col: 'eventos_sigmurh', ...ev })),
                ...notifsMongo.map(nf => ({ _col: 'notificaciones', ...nf }))
            ];

            const mongoDocsHtml = mongoDocsCombined.length
                ? mongoDocsCombined.slice(0, 5).map((doc, idx) => {
                    const colName = doc._col;
                    const isEv = colName === 'eventos_sigmurh';
                    const docJson = JSON.stringify(doc, null, 2);
                    const shortId = String(doc._id || '').slice(-8);
                    const titleText = doc.tipo_evento || doc.tipo || doc.titulo || 'Documento BSON';
                    const timeText = (doc.timestamp || doc.fecha_creacion || '').slice(0, 19);
                    const rawEsc = HybridArchitecture.esc(docJson);

                    return `
                        <div class="json-viewer-box">
                            <div class="json-viewer-header">
                                <div class="json-viewer-title">
                                    <span class="badge ${isEv ? 'bg-primary' : 'bg-teal'}" style="background-color: ${isEv ? 'var(--tc-primary)' : 'var(--tc-accent)'};">
                                        ${HybridArchitecture.esc(colName)}
                                    </span>
                                    <span class="text-white fw-bold">${HybridArchitecture.esc(titleText)}</span>
                                </div>
                                <div class="json-viewer-actions">
                                    <span class="text-muted small me-2" style="font-size:0.7rem;"><code>_id: ${HybridArchitecture.esc(shortId)}</code> | ${HybridArchitecture.esc(timeText)}</span>
                                    <button type="button" class="btn-json-copy" onclick="HybridArchitecture.copyJsonToClipboard(this, ${JSON.stringify(docJson)})">
                                        <i class="bi bi-clipboard me-1"></i>Copiar JSON
                                    </button>
                                </div>
                            </div>
                            <pre class="json-code-content mb-0"><code>${HybridArchitecture.syntaxHighlightJson(docJson)}</code></pre>
                        </div>
                    `;
                }).join('')
                : `<div class="p-4 bg-light rounded-3 text-center text-muted small">
                    <i class="bi bi-cloud-slash fs-3 d-block mb-2"></i>
                    No existen documentos en MongoDB Atlas vinculados a esta entidad todavía.
                    Pulsa <strong>"Simular Push (Dry-Run)"</strong> arriba para generar evidencia documental inmediata.
                   </div>`;

            // Formateo de movimientos SQL
            let histSqlHtml = '';
            if (histSql.length === 0) {
                histSqlHtml = `<div class="p-3 bg-light rounded-3 text-center text-muted small my-2"><i class="bi bi-clock-history me-1"></i>Sin movimientos o servicios registrados para esta entidad en SQL</div>`;
            } else {
                const histJson = JSON.stringify(histSql, null, 2);
                histSqlHtml = `
                    <div class="json-viewer-box my-2">
                        <div class="json-viewer-header">
                            <div class="json-viewer-title"><i class="bi bi-clock-history text-primary"></i>Registros Transaccionales (${histSql.length})</div>
                            <button type="button" class="btn-json-copy" onclick="HybridArchitecture.copyJsonToClipboard(this, ${JSON.stringify(histJson)})">
                                <i class="bi bi-clipboard me-1"></i>Copiar
                            </button>
                        </div>
                        <pre class="json-code-content mb-0" style="max-height:140px;"><code>${HybridArchitecture.syntaxHighlightJson(histJson)}</code></pre>
                    </div>
                `;
            }

            // Formateo de alertas relacionales
            let alertasSqlHtml = '';
            if (alertasSql.length === 0) {
                alertasSqlHtml = `<div class="p-3 bg-light rounded-3 text-center text-muted small my-2"><i class="bi bi-check-circle me-1 text-success"></i>Sin alertas relacionales pendientes en MySQL</div>`;
            } else {
                const alJson = JSON.stringify(alertasSql, null, 2);
                alertasSqlHtml = `
                    <div class="json-viewer-box my-2">
                        <div class="json-viewer-header">
                            <div class="json-viewer-title"><i class="bi bi-bell-fill text-warning"></i>Alertas MySQL (${alertasSql.length})</div>
                            <button type="button" class="btn-json-copy" onclick="HybridArchitecture.copyJsonToClipboard(this, ${JSON.stringify(alJson)})">
                                <i class="bi bi-clipboard me-1"></i>Copiar
                            </button>
                        </div>
                        <pre class="json-code-content mb-0" style="max-height:120px;"><code>${HybridArchitecture.syntaxHighlightJson(alJson)}</code></pre>
                    </div>
                `;
            }

            resultContainer.innerHTML = `
                <div class="row g-4">
                    <!-- Columna Izquierda: MySQL Relacional -->
                    <div class="col-12 col-lg-6">
                        <div class="split-card">
                            <div class="split-card-header-sql">
                                <span class="fw-bold small"><i class="bi bi-database-fill me-2"></i>1. MySQL Relacional (Transaccional)</span>
                                <span class="badge bg-light text-dark">Fuente de Verdad ACID</span>
                            </div>
                            <div class="split-card-body">
                                <div class="small text-muted mb-2">
                                    <strong>Rol de MySQL:</strong> Integridad referencial con foreign keys, inventario físico estricto, transacciones y bloqueos de fila (<code>SELECT FOR UPDATE</code>).
                                </div>
                                <div class="table-responsive">
                                    <table class="table-structured">
                                        <tbody>${sqlFieldsHtml}</tbody>
                                    </table>
                                </div>
                                <div class="fw-bold small text-dark mt-2 mb-1"><i class="bi bi-clock-history me-1 text-primary"></i>Últimos Movimientos / Servicios en MySQL:</div>
                                ${histSqlHtml}
                                <div class="fw-bold small text-dark mt-2 mb-1"><i class="bi bi-exclamation-diamond me-1 text-warning"></i>Alertas Relacionales:</div>
                                ${alertasSqlHtml}
                            </div>
                        </div>
                    </div>

                    <!-- Columna Derecha: MongoDB Atlas Documental -->
                    <div class="col-12 col-lg-6">
                        <div class="split-card">
                            <div class="split-card-header-nosql">
                                <span class="fw-bold small"><i class="bi bi-cloud-check-fill me-2"></i>2. MongoDB Atlas (NoSQL Documental)</span>
                                <span class="badge bg-light text-dark">${eventosMongo.length} eventos &bull; ${notifsMongo.length} notifs</span>
                            </div>
                            <div class="split-card-body">
                                <div class="small text-muted mb-3">
                                    <strong>Rol de Atlas:</strong> Eventos operacionales semiestructurados, bitácora de auditoría inmutable, metadatos enriquecidos y tracking de notificaciones push.
                                </div>
                                ${mongoDocsHtml}
                            </div>
                        </div>
                    </div>
                </div>
            `;
        } catch (err) {
            resultContainer.innerHTML = `<div class="alert alert-danger small mb-0">Error al inspeccionar entidad: ${HybridArchitecture.esc(err.message)}</div>`;
        }
    },

    simulateDryRunPush: async () => {
        const container = document.getElementById('hybridDryRunResult');
        const selectTypeEl = document.getElementById('hybridSelectEntityType');
        const selectEntityEl = document.getElementById('hybridSelectEntityId');
        if (!container) return;

        const tipoEntidad = selectTypeEl ? selectTypeEl.value : 'refacciones';
        const idEntidad = selectEntityEl ? Number(selectEntityEl.value || 0) : 0;

        container.classList.remove('d-none');
        container.innerHTML = `
            <div class="alert alert-info d-flex align-items-center mb-3 rounded-4">
                <div class="spinner-border spinner-border-sm me-2"></div>
                <span>Evaluando reglas de aislamiento por centro y tokens de destinatarios en modo <strong>Dry-Run (sin despacho real a dispositivos externos)</strong>...</span>
            </div>
        `;

        try {
            const res = await API.post('/notificaciones/hibrido_simular_push.php', {
                tipo_entidad: tipoEntidad,
                id_entidad: idEntidad,
                tipo: 'simulacion_fase3',
                titulo: `[Dry-Run Fase 3] Alerta de ${tipoEntidad} #${idEntidad}`,
                mensaje: `Verificación de aislamiento por centro y selección de tokens FCM para ${tipoEntidad} #${idEntidad}.`
            });

            if (!res || !res.success || !res.data) {
                throw new Error((res && res.message) || 'Error en simulación Dry-Run');
            }

            const r = res.data.dry_run_report || res.data;
            const centroDest = r.id_centro_objetivo ?? r.id_centro_destino ?? 1;
            const totalEleg = r.usuarios_elegibles_count ?? r.total_usuarios_elegibles ?? 0;
            const totalSel = r.dispositivos_seleccionados_count ?? r.total_dispositivos_seleccionados ?? 0;
            const totalExc = r.dispositivos_excluidos_count ?? r.total_dispositivos_excluidos ?? 0;

            const selRows = (r.dispositivos_seleccionados || []).map(d => `
                <tr>
                    <td>#${HybridArchitecture.esc(d.id_usuario)} — <strong>${HybridArchitecture.esc(d.nombre_usuario || d.nombre || 'Usuario')}</strong> (${HybridArchitecture.esc(d.rol)})</td>
                    <td><code>${HybridArchitecture.esc(d.origen_tabla || d.fuente_tabla || 'fcm_tokens')}</code></td>
                    <td><code>${HybridArchitecture.esc(d.token_masked || d.token_enmascarado)}</code></td>
                    <td><span class="badge bg-success">ELEGIBLE (Centro #${HybridArchitecture.esc(d.id_centro ?? d.token_centro ?? centroDest)})</span></td>
                </tr>
            `).join('') || '<tr><td colspan="4" class="text-center text-muted small">Ningún dispositivo con sesión activa y centro coincidente en este momento</td></tr>';

            const excRows = (r.dispositivos_excluidos || []).slice(0, 10).map(e => `
                <tr>
                    <td>#${HybridArchitecture.esc(e.id_usuario)} (${HybridArchitecture.esc(e.rol)})</td>
                    <td><code>${HybridArchitecture.esc(e.token_masked || e.token_enmascarado)}</code></td>
                    <td>#${HybridArchitecture.esc(e.id_centro_token ?? e.token_centro ?? 'NULL')}</td>
                    <td><span class="badge bg-danger-subtle text-danger">${HybridArchitecture.esc(e.motivo || e.motivo_exclusion)}</span></td>
                </tr>
            `).join('') || '<tr><td colspan="4" class="text-center text-muted small">Sin dispositivos excluidos</td></tr>';

            container.innerHTML = `
                <div class="dryrun-banner">
                    <div class="dryrun-badge">
                        <i class="bi bi-shield-check me-1"></i>SIMULACIÓN SEGURA (FCM DRY-RUN) &bull; TOKENS DE PRODUCCIÓN PRESERVADOS
                    </div>
                    <h5 class="fw-bold mb-2"><i class="bi bi-broadcast-pin text-warning me-2"></i>Resultado de Aislamiento de Despacho FCM</h5>
                    <p class="small text-muted mb-3">
                        El motor evaluó los roles autorizados y la pertenencia obligatoria al Centro <strong>#${HybridArchitecture.esc(centroDest)}</strong>. Ningún mensaje fue emitido a Firebase externo.
                    </p>

                    <div class="dryrun-stats-grid">
                        <div class="dryrun-stat-card">
                            <div class="stat-number text-dark">#${HybridArchitecture.esc(centroDest)}</div>
                            <div class="stat-label">Centro Destino</div>
                        </div>
                        <div class="dryrun-stat-card">
                            <div class="stat-number text-primary">${HybridArchitecture.esc(totalEleg)}</div>
                            <div class="stat-label">Usuarios Elegibles</div>
                        </div>
                        <div class="dryrun-stat-card">
                            <div class="stat-number text-success">${HybridArchitecture.esc(totalSel)}</div>
                            <div class="stat-label">Dispositivos Seleccionados</div>
                        </div>
                        <div class="dryrun-stat-card">
                            <div class="stat-number text-danger">${HybridArchitecture.esc(totalExc)}</div>
                            <div class="stat-label">Dispositivos Excluidos</div>
                        </div>
                    </div>

                    <div class="mt-3">
                        <h6 class="fw-bold small text-success mb-2"><i class="bi bi-check-circle-fill me-1"></i>Dispositivos Seleccionados (Tokens Enmascarados):</h6>
                        <div class="table-responsive mb-3">
                            <table class="table table-sm table-bordered bg-white small mb-0">
                                <thead class="table-light">
                                    <tr><th>Usuario</th><th>Origen</th><th>Token FCM</th><th>Estado</th></tr>
                                </thead>
                                <tbody>${selRows}</tbody>
                            </table>
                        </div>

                        <h6 class="fw-bold small text-danger mb-2"><i class="bi bi-shield-x me-1"></i>Muestra de Dispositivos Excluidos por Reglas de Aislamiento:</h6>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered bg-white small mb-0">
                                <thead class="table-light">
                                    <tr><th>Usuario</th><th>Token Enmascarado</th><th>Centro Token</th><th>Motivo de Exclusión Verificado</th></tr>
                                </thead>
                                <tbody>${excRows}</tbody>
                            </table>
                        </div>
                    </div>
                </div>
            `;

            // Recargar indicadores para reflejar el documento en Atlas
            await HybridArchitecture.loadDashboard();
        } catch (err) {
            container.innerHTML = `<div class="alert alert-danger small">Error al ejecutar Dry-Run: ${HybridArchitecture.esc(err.message)}</div>`;
        }
    },

    applyFeedFilters: () => {
        const catEl = document.getElementById('hybridFilterCategoria');
        const estEl = document.getElementById('hybridFilterEstado');
        const desdeEl = document.getElementById('hybridFilterFechaDesde');
        const hastaEl = document.getElementById('hybridFilterFechaHasta');

        HybridArchitecture.filters.categoria = catEl ? catEl.value : 'todas';
        HybridArchitecture.filters.estado = estEl ? estEl.value : 'todos';
        HybridArchitecture.filters.fecha_desde = desdeEl ? desdeEl.value : '';
        HybridArchitecture.filters.fecha_hasta = hastaEl ? hastaEl.value : '';

        HybridArchitecture.loadDashboard();
    },

    renderDocumentaryFeed: (data) => {
        const container = document.getElementById('hybridDocumentaryFeed');
        if (!container) return;

        const feed = data.feed_documental || {};
        const notifs = feed.notificaciones || [];
        const eventos = feed.eventos || [];

        if (!notifs.length && !eventos.length) {
            container.innerHTML = `
                <div class="text-center p-5 bg-white rounded-4 border text-muted small">
                    <i class="bi bi-inbox fs-2 d-block mb-2 text-secondary"></i>
                    No se encontraron documentos en MongoDB Atlas con los filtros seleccionados para el centro activo.
                </div>
            `;
            return;
        }

        const notifCards = notifs.map((n, idx) => {
            const collapseId = `hybridNotifDetail_${idx}`;
            const leida = !!n.leida_usuario_actual || (Array.isArray(n.lecturas) && n.lecturas.length > 0);
            const prio = (n.prioridad || 'media').toUpperCase();
            const prioBadge = prio === 'ALTA' || prio === 'CRITICA' ? 'bg-danger' : (prio === 'MEDIA' ? 'bg-warning text-dark' : 'bg-secondary');
            const refRel = n.referencia_relacional || {};
            const docJson = JSON.stringify(n, null, 2);

            return `
                <div class="card border-0 shadow-sm rounded-4 mb-3" style="border-left: 4px solid ${leida ? '#CBD5E1' : 'var(--tc-primary)'} !important;">
                    <div class="card-body p-3">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                            <div>
                                <div class="d-flex flex-wrap align-items-center gap-1 mb-1">
                                    <span class="badge" style="background-color: var(--tc-accent); color: white;">notificaciones</span>
                                    <span class="badge ${prioBadge}">${HybridArchitecture.esc(prio)}</span>
                                    <span class="badge ${leida ? 'bg-secondary-subtle text-secondary' : 'bg-danger-subtle text-danger'}">
                                        ${leida ? 'Leída' : 'No leída'}
                                    </span>
                                    <span class="badge bg-light text-dark border">Envío: <code>${HybridArchitecture.esc(n.estado_envio || 'registrada')}</code></span>
                                    ${refRel.tipo_entidad ? `<span class="badge bg-dark">${HybridArchitecture.esc(refRel.tipo_entidad)} #${HybridArchitecture.esc(refRel.id_entidad)}</span>` : ''}
                                </div>
                                <h6 class="fw-bold mb-1 text-dark">${HybridArchitecture.esc(n.titulo || n.tipo || 'Notificación Documental')}</h6>
                                <p class="small text-muted mb-0">${HybridArchitecture.esc(n.mensaje || '')}</p>
                            </div>
                            <div class="text-end">
                                <div class="small text-muted mb-1" style="font-size:0.75rem;"><i class="bi bi-clock me-1"></i>${HybridArchitecture.esc((n.fecha_creacion || '').slice(0, 19))}</div>
                                <button class="btn btn-sm btn-outline-secondary rounded-pill px-3" type="button" data-bs-toggle="collapse" data-bs-target="#${collapseId}">
                                    <i class="bi bi-code-slash me-1"></i>BSON
                                </button>
                            </div>
                        </div>
                        <div class="collapse mt-2" id="${collapseId}">
                            <div class="json-viewer-box mb-0">
                                <div class="json-viewer-header">
                                    <span class="json-viewer-title">BSON Payload &bull; notificaciones</span>
                                    <button type="button" class="btn-json-copy" onclick="HybridArchitecture.copyJsonToClipboard(this, ${JSON.stringify(docJson)})">
                                        <i class="bi bi-clipboard me-1"></i>Copiar
                                    </button>
                                </div>
                                <pre class="json-code-content mb-0"><code>${HybridArchitecture.syntaxHighlightJson(docJson)}</code></pre>
                            </div>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        const eventCards = eventos.map((ev, idx) => {
            const collapseId = `hybridEventDetail_${idx}`;
            const refRel = ev.referencia_relacional || {};
            const actor = ev.actor || {};
            const docJson = JSON.stringify(ev, null, 2);

            return `
                <div class="card border-0 shadow-sm rounded-4 mb-3" style="border-left: 4px solid var(--tc-accent) !important;">
                    <div class="card-body p-3">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                            <div>
                                <div class="d-flex flex-wrap align-items-center gap-1 mb-1">
                                    <span class="badge bg-primary">eventos_sigmurh</span>
                                    <span class="badge bg-light text-dark border text-uppercase">${HybridArchitecture.esc(ev.categoria || 'operacion')}</span>
                                    <span class="badge bg-info-subtle text-dark"><code>${HybridArchitecture.esc(ev.tipo_evento || 'EVENTO')}</code></span>
                                    ${refRel.tipo_entidad ? `<span class="badge bg-dark">${HybridArchitecture.esc(refRel.tipo_entidad)} #${HybridArchitecture.esc(refRel.id_entidad)}</span>` : ''}
                                </div>
                                <div class="small text-dark">
                                    <strong>Actor:</strong> Usuario #${HybridArchitecture.esc(actor.id_usuario ?? '—')} (${HybridArchitecture.esc(actor.rol || 'sistema')})
                                    &bull; <strong>Origen:</strong> <code>${HybridArchitecture.esc(ev.origen || 'sigmurh_fase3')}</code>
                                </div>
                            </div>
                            <div class="text-end">
                                <div class="small text-muted mb-1" style="font-size:0.75rem;"><i class="bi bi-clock me-1"></i>${HybridArchitecture.esc((ev.timestamp || '').slice(0, 19))}</div>
                                <button class="btn btn-sm btn-outline-secondary rounded-pill px-3" type="button" data-bs-toggle="collapse" data-bs-target="#${collapseId}">
                                    <i class="bi bi-code-slash me-1"></i>BSON
                                </button>
                            </div>
                        </div>
                        <div class="collapse mt-2" id="${collapseId}">
                            <div class="json-viewer-box mb-0">
                                <div class="json-viewer-header">
                                    <span class="json-viewer-title">BSON Payload &bull; eventos_sigmurh</span>
                                    <button type="button" class="btn-json-copy" onclick="HybridArchitecture.copyJsonToClipboard(this, ${JSON.stringify(docJson)})">
                                        <i class="bi bi-clipboard me-1"></i>Copiar
                                    </button>
                                </div>
                                <pre class="json-code-content mb-0"><code>${HybridArchitecture.syntaxHighlightJson(docJson)}</code></pre>
                            </div>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        container.innerHTML = `
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 p-2 px-3 bg-light rounded-3 border">
                <span class="small text-muted fw-semibold">
                    <i class="bi bi-filetype-json text-primary me-1"></i>Colecciones Atlas en Tiempo Real: <strong>${notifs.length} notificaciones</strong> &bull; <strong>${eventos.length} eventos</strong>
                </span>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" onclick="HybridArchitecture.toggleAllBson(true)">
                        <i class="bi bi-arrows-expand me-1"></i>Expandir todos los BSON
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" onclick="HybridArchitecture.toggleAllBson(false)">
                        <i class="bi bi-arrows-collapse me-1"></i>Contraer todos
                    </button>
                </div>
            </div>
            <div class="row g-3">
                <div class="col-12 col-lg-6">
                    <h6 class="fw-bold mb-3"><i class="bi bi-bell-fill text-primary me-2"></i>Notificaciones Documentales en Atlas (${notifs.length})</h6>
                    ${notifCards || '<div class="text-muted small">Sin notificaciones documentales con estos filtros.</div>'}
                </div>
                <div class="col-12 col-lg-6">
                    <h6 class="fw-bold mb-3"><i class="bi bi-journal-code text-success me-2"></i>Eventos Operativos en Atlas (${eventos.length})</h6>
                    ${eventCards || '<div class="text-muted small">Sin eventos operativos con estos filtros.</div>'}
                </div>
            </div>
        `;
    },

    toggleAllBson: (expand) => {
        const panels = document.querySelectorAll('#hybridDocumentaryFeed .collapse');
        panels.forEach(p => {
            if (expand) {
                p.classList.add('show');
            } else {
                p.classList.remove('show');
            }
        });
    },

    syntaxHighlightJson: (json) => {
        if (typeof json !== 'string') {
            json = JSON.stringify(json, null, 2);
        }
        json = json.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        return json.replace(/("(\\u[a-zA-Z0-9]{4}|\\[^u]|[^\\"])*"(\s*:)?|\b(true|false|null)\b|-?\d+(?:\.\d*)?(?:[eE][+\-]?\d+)?)/g, function (match) {
            let cls = 'json-number';
            if (/^"/.test(match)) {
                if (/:$/.test(match)) {
                    cls = 'json-key';
                } else {
                    cls = 'json-string';
                }
            } else if (/true|false/.test(match)) {
                cls = 'json-boolean';
            } else if (/null/.test(match)) {
                cls = 'json-null';
            }
            return '<span class="' + cls + '">' + match + '</span>';
        });
    },

    copyJsonToClipboard: (btn, text) => {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(() => {
                const orig = btn.innerHTML;
                btn.innerHTML = '<i class="bi bi-check2 text-success me-1"></i>¡Copiado!';
                btn.classList.add('border-success');
                setTimeout(() => {
                    btn.innerHTML = orig;
                    btn.classList.remove('border-success');
                }, 2000);
            }).catch(err => {
                console.error('Error al copiar JSON:', err);
            });
        } else {
            // Fallback manual para navegadores sin navigator.clipboard
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            try {
                document.execCommand('copy');
                const orig = btn.innerHTML;
                btn.innerHTML = '<i class="bi bi-check2 text-success me-1"></i>¡Copiado!';
                setTimeout(() => { btn.innerHTML = orig; }, 2000);
            } catch (e) {
                console.error('Fallback execCommand copy error:', e);
            }
            document.body.removeChild(ta);
        }
    },

    esc: (s) => {
        if (s == null) return '';
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }
};

document.addEventListener('DOMContentLoaded', () => {
    setTimeout(() => {
        HybridArchitecture.init();
    }, 150);
});
