/**
 * Consulta Publica Module Logic
 */

const esc = (v) => UI.escapeHtml(v);

let typingTimer;
const doneTypingInterval = 500; // 500ms

document.addEventListener('DOMContentLoaded', () => {
    // Search input listener with debounce
    const searchInput = document.getElementById('searchInput');
    if (searchInput) {
        searchInput.addEventListener('keyup', () => {
            clearTimeout(typingTimer);
            typingTimer = setTimeout(() => {
                const query = searchInput.value.trim();
                if (query.length > 2) {
                    searchUnidadesPublica(query);
                } else if (query.length === 0) {
                    showInitialState();
                }
            }, doneTypingInterval);
        });
    }
});

function showInitialState() {
    const container = document.getElementById('unidadesList');
    container.innerHTML = `
        <div class="card" id="initialState">
            <div class="card-body text-center text-secondary">
                Escriba en el buscador para encontrar unidades.
            </div>
        </div>
    `;
}

// API Calls
async function searchUnidadesPublica(query) {
    try {
        UI.showLoading();
        const savedCentro = localStorage.getItem('centro_publico');
        const cIdParam = savedCentro ? `&id_centro=${encodeURIComponent(savedCentro)}` : '';
        const response = await API.getPublic(`/consulta_publica/buscar_unidad.php?q=${encodeURIComponent(query)}${cIdParam}`);
        if (response && response.data) {
            renderUnidadesPublica(response.data);
        }
    } catch (error) {
        // Error already handled
    } finally {
        UI.hideLoading();
    }
}

async function loadDetallePublica(id_unidad) {
    try {
        UI.showLoading();
        const savedCentro = localStorage.getItem('centro_publico');
        const cIdParam = savedCentro ? `&id_centro=${encodeURIComponent(savedCentro)}` : '';
        const response = await API.getPublic(`/consulta_publica/detalle_unidad.php?id_unidad=${encodeURIComponent(id_unidad)}${cIdParam}`);
        if (response && response.data) {
            openDetailModal(response.data);
        }
    } catch (error) {
        // Error already handled
    } finally {
        UI.hideLoading();
    }
}

// Modals logic
function openDetailModal(unidad) {
    document.getElementById('detailTitle').textContent = unidad.nombre_unidad || 'Detalle de Unidad';
    
    const content = document.getElementById('detailContent');
    content.innerHTML = `
        <div class="mb-3">
            <span class="badge badge-${esc(unidad.estado)}">${esc(formatStatus(unidad.estado))}</span>
        </div>
        <div class="grid-cards" style="grid-template-columns: 1fr 1fr;">
            <div class="detail-item">
                <span class="detail-label">No. Económico</span>
                <span class="detail-value">${esc(unidad.numero_economico || '-')}</span>
            </div>
            <div class="detail-item">
                <span class="detail-label">Placas</span>
                <span class="detail-value">${esc(unidad.placas || '-')}</span>
            </div>
            <div class="detail-item">
                <span class="detail-label">Marca</span>
                <span class="detail-value">${esc(unidad.marca || '-')}</span>
            </div>
            <div class="detail-item">
                <span class="detail-label">Modelo</span>
                <span class="detail-value">${esc(unidad.modelo || '-')}</span>
            </div>
            <div class="detail-item" style="grid-column: span 2;">
                <span class="detail-label">Control / Intervalo</span>
                <span class="detail-value" style="text-transform: capitalize;">${esc(unidad.tipo_control || '-')} (${esc(formatIntervaloPublica(unidad))})</span>
            </div>
        </div>
        <hr style="border: 0; border-top: 1px solid var(--border-color); margin: 1rem 0;">
        <div class="detail-item">
            <span class="detail-label">Descripción Pública</span>
            <span class="detail-value">${esc(unidad.descripcion || 'Sin descripción disponible')}</span>
        </div>
    `;
    
    document.getElementById('detailModal').classList.add('active');
}

function closeDetailModal() {
    document.getElementById('detailModal').classList.remove('active');
}

// UI Rendering
function renderUnidadesPublica(unidades) {
    const container = document.getElementById('unidadesList');
    container.innerHTML = '';

    if (!unidades || unidades.length === 0) {
        container.innerHTML = '<div class="card"><div class="card-body text-center text-secondary">No se encontraron unidades con ese criterio.</div></div>';
        return;
    }

    unidades.forEach(u => {
        const card = document.createElement('div');
        card.className = 'card';
        card.style.cursor = 'pointer';
        // En la consulta pública, asumimos que 'id_unidad' o similar nos permite ir al detalle
        const idUnidad = u.id_unidad || u.id; 
        if(idUnidad) {
            card.onclick = () => loadDetallePublica(idUnidad);
        }
        
        card.innerHTML = `
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h3 class="card-title" style="margin: 0; font-size: 1.1rem;">${esc(u.nombre_unidad)}</h3>
                    <span class="badge badge-${esc(u.estado)}">${esc(formatStatus(u.estado))}</span>
                </div>
                <div class="text-secondary mb-1"><strong>No. Eco:</strong> ${esc(u.numero_economico || '-')}</div>
                <div class="text-secondary mb-1"><strong>Placas:</strong> ${esc(u.placas || '-')}</div>
                <div class="text-secondary mb-1"><strong>Control / Intervalo:</strong> <span style="text-transform: capitalize;">${esc(u.tipo_control || '-')}</span> (${esc(formatIntervaloPublica(u))})</div>
                <div class="mt-2 text-primary" style="font-size: 0.875rem;">Ver detalle &rarr;</div>
            </div>
        `;
        container.appendChild(card);
    });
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

function formatIntervaloPublica(u) {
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
