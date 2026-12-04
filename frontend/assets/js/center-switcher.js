/**
 * Center Switcher & Informative Center Badge
 * 
 * - Para `administrador_sistema`: Muestra selector interactivo desplegable para alternar el centro activo.
 * - Para `administrador`, `mecanico`, `operador`, `consulta`: Muestra un indicador informativo de solo lectura
 *   en el navbar indicando el Centro Operativo Asignado.
 *
 * Requiere:
 *  - config.js (window.APP_CONFIG.getImageUrl / getImageUrl)
 *  - api.js    (API.get / API.post)
 *  - auth.js   (Auth.getUser)
 */
const CenterSwitcher = {
  _centers: [],
  _current: null,

  init() {
    const user = (typeof Auth !== 'undefined') ? Auth.getUser() : null;
    if (!user) return;
    if (!document.querySelector('.navbar-brand')) return;
    if (document.getElementById('centerSwitcher') || document.getElementById('centerInfoBadge')) return;

    if (user.rol === 'administrador_sistema') {
      this._inject();
      this._bind();
      this._load();
    } else if (['administrador', 'mecanico', 'operador', 'consulta'].includes(user.rol)) {
      this._injectReadOnlyBadge(user);
    }
  },

  async _injectReadOnlyBadge(user) {
    let nombreCentro = user.nombre_centro || user.nombre_centro_activo || null;

    const html = `
      <div class="nav-item center-info-badge flex-shrink-0 d-flex align-items-center gap-2 ps-2 pe-3 py-1" id="centerInfoBadge" style="margin-left: 0.75rem; background: rgba(255, 255, 255, 0.14); border-radius: 20px; border: 1px solid rgba(255, 255, 255, 0.25); max-width: 260px;" title="Centro Operativo Asignado">
          <span style="width: 26px; height: 26px; border-radius: 50%; background: rgba(255, 255, 255, 0.25); display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
              <i class="bi bi-geo-alt-fill text-warning" style="font-size: 0.85rem;"></i>
          </span>
          <span class="d-none d-sm-inline text-truncate text-white fw-medium" id="centerInfoBadgeLabel" style="font-size: 0.8rem; max-width: 170px;">
              ${nombreCentro ? _escStr(nombreCentro) : 'Cargando centro...'}
          </span>
      </div>
    `;

    const wrapper = document.createElement('div');
    wrapper.innerHTML = html.trim();
    const node = wrapper.firstElementChild;
    const brand = document.querySelector('.navbar-brand');
    if (brand && brand.parentNode) {
      brand.parentNode.insertBefore(node, brand.nextSibling);
    } else {
      const actions = document.querySelector('.navbar-header-actions');
      if (actions) {
        actions.insertBefore(node, actions.firstElementChild);
      }
    }

    try {
      if (typeof API !== 'undefined') {
        const activeRes = await API.get('/auth/actualizar_centro.php');
        if (activeRes && activeRes.success && activeRes.data && activeRes.data.nombre) {
          nombreCentro = activeRes.data.nombre;
          const labelEl = document.getElementById('centerInfoBadgeLabel');
          if (labelEl) labelEl.textContent = nombreCentro;

          if (typeof Auth !== 'undefined') {
            const u = Auth.getUser() || {};
            u.nombre_centro = nombreCentro;
            localStorage.setItem('usuario', JSON.stringify(u));
          }
        }
      }
    } catch (err) {
      console.warn('[CenterSwitcher] No se pudo obtener el nombre del centro:', err);
    }
  },

  _centroActivo() {
    return this._current && this._current.id_centro ? Number(this._current.id_centro) : null;
  },

  _inject() {
    if (!document.getElementById('centerSwitcherStyle')) {
      const style = document.createElement('style');
      style.id = 'centerSwitcherStyle';
      style.textContent = `
        #centerSwitcher .dropdown-menu {
          max-height: 340px;
          overflow-y: auto;
        }
        @media (max-width: 991.98px) {
          #centerSwitcher .dropdown-menu {
            position: fixed;
            top: 56px;
            left: 50% !important;
            right: auto !important;
            transform: translateX(-50%);
            width: 92%;
            max-width: 420px;
            margin-top: 0;
          }
        }
      `;
      document.head.appendChild(style);
    }

    const html = `
      <div class="nav-dropdown center-switcher flex-shrink-0" id="centerSwitcher" style="margin-left: 0.75rem;">
          <button class="btn btn-link text-white p-0 text-decoration-none d-flex align-items-center gap-2 ps-2 pe-2" type="button" id="centerSwitcherToggle" style="height: 35px; max-width: 220px; background: rgba(255,255,255,0.14); border-radius: 20px;">
              <span id="centerSwitcherThumb" class="flex-shrink-0" style="width: 28px; height: 28px; border-radius: 50%; overflow: hidden; display: flex; align-items: center; justify-content: center; background: rgba(255,255,255,0.25);"><i class="bi bi-geo-alt-fill text-white" style="font-size: 0.95rem;"></i></span>
              <span class="d-none d-sm-inline text-truncate text-white fw-medium" id="centerSwitcherLabel" style="font-size: 0.8rem; max-width: 130px;">Centro</span>
              <i class="bi bi-chevron-down text-white-50 ms-1" style="font-size: 0.75rem;"></i>
          </button>
          <div class="dropdown-menu" style="left: 0; right: auto; min-width: 260px;">
              <div class="p-3 border-bottom bg-light rounded-top">
                  <div class="fw-bold text-dark small mb-1"><i class="bi bi-buildings me-1"></i>Centro Operativo</div>
                  <div class="small text-muted">Selecciona el centro que deseas gestionar</div>
              </div>
              <div id="centerSwitcherList" class="py-1">
                  <div class="dropdown-item text-muted text-center py-3 small">
                      <div class="spinner-border spinner-border-sm text-primary me-2 align-middle" role="status"></div>
                      Cargando centros...
                  </div>
              </div>
          </div>
      </div>
    `;

    const wrapper = document.createElement('div');
    wrapper.innerHTML = html.trim();
    const node = wrapper.firstElementChild;
    const brand = document.querySelector('.navbar-brand');
    if (brand && brand.parentNode) {
      brand.parentNode.insertBefore(node, brand.nextSibling);
    } else {
      const actions = document.querySelector('.navbar-header-actions');
      if (actions) {
        actions.insertBefore(node, actions.firstElementChild);
      }
    }
  },

  _bind() {
    const toggle = document.getElementById('centerSwitcherToggle');
    const switcher = document.getElementById('centerSwitcher');
    if (!toggle || !switcher) return;

    toggle.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      switcher.classList.toggle('active');
      const profile = document.getElementById('profileDropdown');
      const notif = document.getElementById('notificationsDropdown');
      if (profile) profile.classList.remove('active');
      if (notif) notif.classList.remove('active');
    });

    document.addEventListener('click', (e) => {
      if (switcher && !switcher.contains(e.target)) {
        switcher.classList.remove('active');
      }
    });

    this._listEl = document.getElementById('centerSwitcherList');
    if (this._listEl) {
      this._listEl.addEventListener('click', (e) => {
        const opt = e.target.closest('.center-switcher-option');
        if (opt) this.switchCenter(Number(opt.getAttribute('data-id')));
      });
    }
  },

  async _load() {
    try {
      const [listRes, activeRes] = await Promise.all([
        API.get('/centros/listar.php?activos=1'),
        API.get('/auth/actualizar_centro.php'),
      ]);

      this._centers = (listRes && listRes.data) || [];
      this._current = (activeRes && activeRes.data) || null;

      // Sincronizar el respaldo visual (localStorage) con el centro activo real
      // de la sesión autenticada. El valor NO se usa para autorización: la API
      // siempre resuelve el centro desde la sesión/token.
      if (activeRes && activeRes.data && typeof Auth !== 'undefined') {
        const u = Auth.getUser() || {};
        if (Object.prototype.hasOwnProperty.call(activeRes.data, 'id_centro')) {
          u.id_centro_activo = activeRes.data.id_centro != null ? Number(activeRes.data.id_centro) : null;
        }
        if (activeRes.data.nombre != null) {
          u.nombre_centro = activeRes.data.nombre;
        }
        localStorage.setItem('usuario', JSON.stringify(u));
      }

      this._renderToggle();
      this._renderList();
    } catch (err) {
      console.error('[CenterSwitcher] Error cargando centros:', err);
      if (this._listEl) {
        this._listEl.innerHTML = '<div class="dropdown-item text-danger text-center py-3 small">Error al cargar los centros.</div>';
      }
    }
  },

  _thumbHtml(centro, size) {
    const sz = size || 30;
    if (centro && centro.imagen) {
      const url = typeof getImageUrl === 'function'
        ? getImageUrl(centro.imagen)
        : (centro.imagen.startsWith('http') ? centro.imagen : '../' + centro.imagen);
      return `<img src="${_escStr(url)}" alt="" style="width:${sz}px;height:${sz}px;border-radius:50%;object-fit:cover;">`;
    }
    return `<div style="width:${sz}px;height:${sz}px;border-radius:50%;background:#D1D5DB;color:#6B7280;display:flex;align-items:center;justify-content:center;"><i class="bi bi-building" style="font-size:${Math.round(sz / 2)}px;"></i></div>`;
  },

  _renderToggle() {
    const active = this._centroActivo();
    const centro = this._centers.find(c => Number(c.id_centro) === active) || null;

    const thumb = document.getElementById('centerSwitcherThumb');
    const label = document.getElementById('centerSwitcherLabel');

    if (thumb) {
      thumb.innerHTML = '<div style="width:32px;height:32px;border-radius:50%;background:rgba(255,255,255,0.15);color:#fff;display:flex;align-items:center;justify-content:center;"><i class="bi bi-geo-alt-fill" style="font-size:1.1rem;"></i></div>';
    }
    if (label) label.textContent = centro ? centro.nombre : 'Sin centro';
  },

  _renderList() {
    if (!this._listEl) return;

    const active = this._centroActivo();

    if (this._centers.length === 0) {
      this._listEl.innerHTML = '<div class="dropdown-item text-muted text-center py-3">No hay centros operativos registrados.</div>';
      return;
    }

    this._listEl.innerHTML = this._centers.map((cent) => {
      const isActive = Number(cent.id_centro) === active;
      const thumb = this._thumbHtml(cent, 30);
      return `
        <button type="button" class="dropdown-item d-flex align-items-center gap-2 py-2 center-switcher-option ${isActive ? 'active-center-opt bg-light fw-bold' : ''}" data-id="${_escStr(cent.id_centro)}"
                style="cursor:pointer;">
            <span class="flex-shrink-0">${thumb}</span>
            <span class="flex-grow-1 text-truncate small">${_escStr(cent.nombre || 'Centro ' + cent.id_centro)}</span>
            ${isActive ? '<i class="bi bi-check-circle-fill text-success ms-1"></i>' : ''}
        </button>
      `;
    }).join('');
  },

  async switchCenter(id) {
    const target = this._centers.find(c => Number(c.id_centro) === id && c.estado === 'activo');
    if (!target) {
      if (typeof UI !== 'undefined' && UI.showToast) UI.showToast('El centro seleccionado no existe o está inactivo.', 'error');
      return;
    }

    if (typeof UI !== 'undefined' && UI.showLoading) UI.showLoading();
    const switcher = document.getElementById('centerSwitcher');
    if (switcher) switcher.classList.remove('active');

    try {
      const res = await API.post('/auth/actualizar_centro.php', { id_centro: id });
      if (res && res.success) {
        this._current = { id_centro: Number(res.data.id_centro), nombre: res.data.nombre };
        
        // Actualizar usuario en localStorage
        if (typeof Auth !== 'undefined') {
          const user = Auth.getUser() || {};
          user.id_centro_activo = Number(res.data.id_centro);
          user.nombre_centro = res.data.nombre;
          localStorage.setItem('usuario', JSON.stringify(user));
        }

        this._renderToggle();
        this._renderList();
        if (typeof Notifications !== 'undefined') {
          Notifications.list = [];
          Notifications.pageList = [];
          Notifications._activeBadgeCount = 0;
          if (typeof Notifications.render === 'function') Notifications.render();
        }
        if (typeof UI !== 'undefined' && UI.showToast) UI.showToast(res.message || 'Centro operativo actualizado.', 'success');
        setTimeout(() => window.location.reload(), 400);
      } else {
        if (typeof UI !== 'undefined' && UI.showToast) UI.showToast('No se pudo cambiar el centro operativo.', 'error');
      }
    } catch (err) {
      console.error('[CenterSwitcher] Error al cambiar centro:', err);
      if (typeof UI !== 'undefined' && UI.showToast) UI.showToast('No se pudo cambiar el centro operativo.', 'error');
    } finally {
      if (typeof UI !== 'undefined' && UI.hideLoading) UI.hideLoading();
    }
  },
};

function _escStr(str) {
  if (str == null) return '';
  return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

document.addEventListener('DOMContentLoaded', () => {
  CenterSwitcher.init();
});