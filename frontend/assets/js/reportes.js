/**
 * Reportes Module Logic - Rediseñado
 */

let lastReportData = null;
let lastReportType = null;

function formatApiDate(value) {
    if (!value) return '';
    const [datePart] = String(value).split(' ');
    const [year, month, day] = datePart.split('-');
    return year && month && day ? `${day}/${month}/${year}` : String(value);
}

function formatApiDateTime(value) {
    if (!value) return '';
    const [datePart, timePart = ''] = String(value).split(' ');
    const formattedDate = formatApiDate(datePart);
    return timePart ? `${formattedDate} ${timePart.slice(0, 5)}` : formattedDate;
}

function setDateDefaults() {
    const today = new Date();
    const lastMonth = new Date(today);
    lastMonth.setMonth(today.getMonth() - 1);
    
    const formatDate = (date) => date.toISOString().split('T')[0];

    const start = document.getElementById('global_fecha_inicio');
    const end = document.getElementById('global_fecha_fin');
    
    if (start && !start.value) start.value = formatDate(lastMonth);
    if (end && !end.value) end.value = formatDate(today);
}

async function generarReporte(tipo) {
    const inicio = document.getElementById('global_fecha_inicio').value;
    const fin = document.getElementById('global_fecha_fin').value;

    if (!inicio || !fin) {
        UI.showToast('Por favor selecciona ambas fechas.', 'warning');
        return;
    }

    try {
        UI.showLoading();
        const response = await API.get(`/reportes/${tipo}.php?fecha_inicio=${inicio}&fecha_fin=${fin}`);
        
        if (response && response.success) {
            lastReportData = response.data;
            lastReportType = tipo;
            renderPreview(tipo, response.data);
            UI.showToast('Reporte generado exitosamente.', 'success');
        }
    } catch (error) {
        console.error('Error generating report:', error);
    } finally {
        UI.hideLoading();
    }
}

function renderPreview(tipo, data) {
    const container = document.getElementById('reportePreviewContainer');
    const body = document.getElementById('previewBody');
    const title = document.getElementById('previewTitle');

    const titles = {
        'mantenimientos': 'Mantenimientos Realizados',
        'refacciones': 'Movimientos de Refacciones',
        'herramientas': 'Préstamos de Herramientas',
        'historial_general': 'Historial General de Actividades'
    };

    title.textContent = `Resultados: ${titles[tipo] || 'Reporte'}`;
    container.style.display = 'block';

    if (!data || data.length === 0) {
        body.innerHTML = '<div style="padding: 3rem; text-align: center; color: var(--text-secondary);">No se encontraron registros en el periodo seleccionado.</div>';
        return;
    }

    let html = '<div class="table-responsive"><table class="table" style="width: 100%; margin-bottom: 0; font-size: 0.9rem;"><thead><tr style="background: #f8f9fa;">';
    
    if (tipo === 'mantenimientos') {
        html += '<th>Fecha</th><th>Unidad</th><th>Tipo</th><th>Concepto</th><th>Responsable</th><th>Costo</th></tr></thead><tbody>';
        data.forEach(item => {
            html += `<tr>
                <td style="white-space:nowrap;">${item.fecha_servicio}</td>
                <td><strong>${item.numero_economico || ''}</strong><br><small>${item.nombre_unidad}</small></td>
                <td><span class="badge" style="background: #eee; color: #333;">${item.tipo_mantenimiento}</span></td>
                <td style="max-width: 250px;">${item.concepto}</td>
                <td>${item.responsable_nombre || '—'}</td>
                <td style="font-weight: 600; color: var(--color-primary);">$${parseFloat(item.costo_total || 0).toLocaleString()}</td>
            </tr>`;
        });
    } else if (tipo === 'refacciones') {
        html += '<th>Fecha</th><th>Refacción</th><th>Tipo</th><th>Cant.</th><th>Motivo / Unidad</th><th>Responsable</th></tr></thead><tbody>';
        data.forEach(item => {
            html += `<tr>
                <td style="white-space:nowrap;">${formatApiDate(item.fecha_movimiento)}</td>
                <td><strong>${item.numero_parte}</strong><br><small>${item.refaccion_nombre}</small></td>
                <td><span class="badge ${item.tipo_movimiento === 'salida' ? 'badge-danger' : 'badge-success'}" style="background: ${item.tipo_movimiento === 'salida' ? '#fee2e2' : '#dcfce7'}; color: ${item.tipo_movimiento === 'salida' ? '#991b1b' : '#166534'};">${item.tipo_movimiento.toUpperCase()}</span></td>
                <td style="font-weight:700;">${item.cantidad}</td>
                <td>${item.motivo || '—'}${item.nombre_unidad ? `<br><small>Unidad: ${item.nombre_unidad}</small>` : ''}</td>
                <td>${item.usuario_nombre || '—'}</td>
            </tr>`;
        });
    } else if (tipo === 'herramientas') {
        html += '<th>Fecha Préstamo</th><th>Devolución</th><th>Herramienta</th><th>Solicitante</th><th>Autorizó</th></tr></thead><tbody>';
        data.forEach(item => {
            html += `<tr>
                <td style="white-space:nowrap;">${formatApiDateTime(item.fecha_prestamo)}</td>
                <td style="white-space:nowrap;">${item.fecha_devolucion ? formatApiDateTime(item.fecha_devolucion) : '<span style="color: var(--danger-color); font-weight:600;">PENDIENTE</span>'}</td>
                <td><strong>${item.herramienta_codigo}</strong><br><small>${item.herramienta_nombre}</small></td>
                <td>${item.empleado_nombre || '—'}</td>
                <td>${item.usuario_entrega_nombre || '—'}</td>
            </tr>`;
        });
    } else if (tipo === 'historial_general') {
        html += '<th>Fecha</th><th>Evento</th><th>Descripción</th><th>Usuario</th></tr></thead><tbody>';
        data.forEach(item => {
            html += `<tr>
                <td style="white-space:nowrap;">${formatApiDateTime(item.fecha)}</td>
                <td><span class="badge" style="background: #e0e7ff; color: #3730a3; padding: 0.25rem 0.6rem;">${item.tipo_evento.toUpperCase()}</span></td>
                <td>${item.descripcion}</td>
                <td>${item.usuario || '—'}</td>
            </tr>`;
        });
    }

    html += '</tbody></table></div>';
    body.innerHTML = html;
}

function imprimirReporteActual() {
    if (!lastReportData || !lastReportType) {
        UI.showToast('No hay datos para imprimir.', 'warning');
        return;
    }
    
    const inicio = document.getElementById('global_fecha_inicio').value;
    const fin = document.getElementById('global_fecha_fin').value;

    const reportWindow = window.open('reporte_imprimible.html', '_blank');
    
    reportWindow.onload = () => {
        if (typeof reportWindow.initReport === 'function') {
            reportWindow.initReport(lastReportType, lastReportData, inicio, fin);
        } else {
            // Re-intento si no ha cargado el script interno
            setTimeout(() => {
                reportWindow.initReport(lastReportType, lastReportData, inicio, fin);
            }, 500);
        }
    };
}

// Initialize on load
document.addEventListener('DOMContentLoaded', () => {
    setDateDefaults();
});
