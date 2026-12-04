/**
 * UI utility functions
 */

const UI = {
  /**
   * Escapes HTML special characters to prevent XSS
   * @param {string} str 
   * @returns {string}
   */
  escapeHtml: (str) => {
    if (str === null || str === undefined) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  },

  /**
   * Shows a loading spinner overlay
   */
  showLoading: () => {
    let spinner = document.getElementById('global-spinner');
    if (!spinner) {
      spinner = document.createElement('div');
      spinner.id = 'global-spinner';
      spinner.className = 'spinner-overlay';
      spinner.innerHTML = '<div class="spinner"></div>';
      document.body.appendChild(spinner);
    }
    spinner.classList.add('active');
  },

  /**
   * Hides the loading spinner overlay
   */
  hideLoading: () => {
    const spinner = document.getElementById('global-spinner');
    if (spinner) {
      spinner.classList.remove('active');
    }
  },

  /**
   * Shows a toast notification message
   * @param {string} message - The message to display
   * @param {string} type - 'success', 'error', or 'info'
   */
  showToast: (message, type = 'info') => {
    let container = document.getElementById('toast-container');
    if (!container) {
      container = document.createElement('div');
      container.id = 'toast-container';
      document.body.appendChild(container);
    }

    const toast = document.createElement('div');
    toast.className = `toast ${type}`;

    const text = document.createElement('span');
    text.textContent = message;

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'toast-close';
    closeBtn.setAttribute('aria-label', 'Cerrar notificación');
    closeBtn.innerHTML = '&times;';
    closeBtn.onclick = () => UI.removeToast(toast);

    toast.appendChild(text);
    toast.appendChild(closeBtn);
    container.appendChild(toast);

    setTimeout(() => {
      UI.removeToast(toast);
    }, 5000);
  },

  /**
   * Removes a specific toast element with animation
   */
  removeToast: (toast) => {
    if (toast && toast.parentNode) {
      toast.classList.add('hiding');
      toast.addEventListener('animationend', () => {
        if (toast.parentNode) {
          toast.parentNode.removeChild(toast);
        }
      });
    }
  },

  closeMobileMenu: () => {
    const menu = document.querySelector('.nav-menu');
    const toggle = document.querySelector('.menu-toggle');
    if (menu) menu.classList.remove('show');
    document.body.classList.remove('nav-open');
    if (toggle) toggle.setAttribute('aria-expanded', 'false');
  },

  /**
   * Initializes mobile menu toggle if present
   */
  initMobileMenu: () => {
    const toggle = document.querySelector('.menu-toggle');
    const menu = document.querySelector('.nav-menu');

    if (!toggle || !menu) return;

    toggle.setAttribute('aria-expanded', 'false');
    toggle.setAttribute('aria-controls', 'main-nav-menu');
    if (!menu.id) menu.id = 'main-nav-menu';

    toggle.addEventListener('click', (e) => {
      e.stopPropagation();
      const isOpen = menu.classList.toggle('show');
      document.body.classList.toggle('nav-open', isOpen);
      toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');

      if (isOpen) {
        const notif = document.getElementById('notificationsDropdown');
        const profile = document.getElementById('profileDropdown');
        if (notif) notif.classList.remove('active');
        if (profile) profile.classList.remove('active');
      }
    });

    menu.querySelectorAll('.nav-link[href]').forEach((link) => {
      link.addEventListener('click', () => UI.closeMobileMenu());
    });

    document.addEventListener('click', (e) => {
      const nav = document.querySelector('.navbar-tc, .navbar');
      if (menu.classList.contains('show') && nav && !nav.contains(e.target)) {
        UI.closeMobileMenu();
      }
    });

    window.addEventListener('resize', () => {
      if (window.innerWidth >= 992 && menu.classList.contains('show')) {
        UI.closeMobileMenu();
      }
    });
  },

  openProfileDropdown: () => {
    const profileDropdown = document.getElementById('profileDropdown');
    const profileToggle = document.getElementById('profileToggle');
    const notifDropdown = document.getElementById('notificationsDropdown');
    const centerSwitcher = document.getElementById('centerSwitcher');
    if (!profileDropdown) return;

    profileDropdown.classList.add('active');
    const dropdownMenu = profileDropdown.querySelector('.dropdown-menu');
    if (dropdownMenu) dropdownMenu.classList.add('show');
    if (profileToggle) profileToggle.setAttribute('aria-expanded', 'true');

    if (notifDropdown) {
      notifDropdown.classList.remove('active');
      const notifMenu = notifDropdown.querySelector('.notification-dropdown');
      if (notifMenu) notifMenu.classList.remove('show');
    }
    if (centerSwitcher) centerSwitcher.classList.remove('active');
  },

  closeProfileDropdown: () => {
    const profileDropdown = document.getElementById('profileDropdown');
    const profileToggle = document.getElementById('profileToggle');
    if (!profileDropdown) return;

    profileDropdown.classList.remove('active');
    const dropdownMenu = profileDropdown.querySelector('.dropdown-menu');
    if (dropdownMenu) dropdownMenu.classList.remove('show');
    if (profileToggle) profileToggle.setAttribute('aria-expanded', 'false');
  },

  toggleProfileDropdown: () => {
    const profileDropdown = document.getElementById('profileDropdown');
    if (!profileDropdown) return;
    if (profileDropdown.classList.contains('active')) {
      UI.closeProfileDropdown();
    } else {
      UI.openProfileDropdown();
    }
  },

  /**
   * Initializes the profile/user dropdown in the navbar
   * Toggles .active on #profileDropdown, syncs aria attributes,
   * closes other dropdowns, closes on outside click and Escape,
   * renders user avatar, real name, role, email, and binds logout.
   */
  initProfileDropdown: () => {
    const profileToggle = document.getElementById('profileToggle');
    const profileDropdown = document.getElementById('profileDropdown');

    if (!profileToggle || !profileDropdown) return;

    // Accesibilidad y atributos ARIA
    profileToggle.setAttribute('aria-haspopup', 'true');
    profileToggle.setAttribute('aria-expanded', 'false');

    const dropdownMenu = profileDropdown.querySelector('.dropdown-menu');
    if (dropdownMenu) {
      dropdownMenu.setAttribute('role', 'menu');
    }

    if (!document.__sigmurhProfileEventsBound) {
      document.__sigmurhProfileEventsBound = true;

      // Event delegation para capturar cualquier clic sobre #profileToggle o sus hijos
      document.addEventListener('click', (e) => {
        const toggle = e.target.closest('#profileToggle');
        const pDropdown = document.getElementById('profileDropdown');
        if (toggle && pDropdown) {
          e.preventDefault();
          e.stopPropagation();
          UI.toggleProfileDropdown();
          return;
        }

        // Clic fuera del dropdown para cerrar
        if (pDropdown && pDropdown.classList.contains('active')) {
          if (!pDropdown.contains(e.target)) {
            UI.closeProfileDropdown();
          }
        }
      });

      // Tecla Escape para cerrar
      document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' || e.key === 'Esc' || e.keyCode === 27) {
          UI.closeProfileDropdown();
          const notifDropdown = document.getElementById('notificationsDropdown');
          if (notifDropdown) notifDropdown.classList.remove('active');
          const centerSwitcher = document.getElementById('centerSwitcher');
          if (centerSwitcher) centerSwitcher.classList.remove('active');
        }
      });
    }

    // Renderizar datos reales del usuario autenticado (nombre, rol, email y avatar)
    UI.updateProfileDropdownInfo();

    // Centralizar enlace de logout para todas las páginas
    const btnLogout = profileDropdown.querySelector('#btnLogout, .logout');
    if (btnLogout && !btnLogout.dataset.boundLogout) {
      btnLogout.dataset.boundLogout = 'true';
      btnLogout.addEventListener('click', (e) => {
        e.preventDefault();
        UI.closeProfileDropdown();
        if (typeof Auth !== 'undefined' && typeof Auth.logout === 'function') {
          Auth.logout();
        } else {
          localStorage.removeItem('token');
          localStorage.removeItem('usuario');
          window.location.href = 'login.html';
        }
      });
    }

    // Normalizar etiquetas exactas de opciones requeridas
    const items = profileDropdown.querySelectorAll('.dropdown-item');
    items.forEach((item) => {
      const href = item.getAttribute('href') || '';
      if (href.includes('perfil.html')) {
        item.innerHTML = '<i class="bi bi-person-circle me-2"></i> Ver mi perfil';
      } else if (item.id === 'btnLogout' || item.classList.contains('logout')) {
        item.innerHTML = '<i class="bi bi-box-arrow-right me-2"></i> Cerrar sesión';
      }
    });
  },

  /**
   * Updates user info in profile dropdown from localStorage/Auth
   */
  updateProfileDropdownInfo: () => {
    try {
      const profileToggle = document.getElementById('profileToggle');
      const profileDropdown = document.getElementById('profileDropdown');
      if (!profileDropdown) return;

      const userNameEl = document.getElementById('dropdownUserName');
      const userRoleEl = document.getElementById('dropdownUserRole');
      let userEmailEl = document.getElementById('dropdownUserEmail');

      const user = (typeof Auth !== 'undefined' && typeof Auth.getUser === 'function')
        ? Auth.getUser()
        : (localStorage.getItem('usuario') ? JSON.parse(localStorage.getItem('usuario')) : null);

      const realName = (user && user.nombre) || (typeof Auth !== 'undefined' && Auth.getUserName ? Auth.getUserName() : 'Usuario');
      const realRole = (user && user.rol) ? (typeof Auth !== 'undefined' && Auth.formatRole ? Auth.formatRole(user.rol) : user.rol) : 'Usuario';
      const realEmail = (user && user.correo) || '';

      if (userNameEl) {
        userNameEl.textContent = realName || 'Usuario';
      }

      if (userRoleEl) {
        userRoleEl.textContent = realRole || 'Usuario';
      }

      // Inyectar o actualizar email en el encabezado del dropdown si está disponible
      const headerContainer = profileDropdown.querySelector('.p-3.border-bottom') || profileDropdown.querySelector('.dropdown-header');
      if (headerContainer) {
        if (!userEmailEl && realEmail) {
          userEmailEl = document.createElement('div');
          userEmailEl.id = 'dropdownUserEmail';
          userEmailEl.className = 'small text-muted text-truncate mt-1';
          userEmailEl.style.fontSize = '0.78rem';
          userEmailEl.style.maxWidth = '220px';
          headerContainer.appendChild(userEmailEl);
        }
        if (userEmailEl) {
          userEmailEl.textContent = realEmail;
          userEmailEl.title = realEmail;
        }
      }

      if (profileToggle && user && user.foto_perfil) {
        const rawUrl = String(user.foto_perfil);
        const isSafeData = /^data:image\/(png|jpeg|jpg|webp|gif);base64,/i.test(rawUrl);
        const url = (rawUrl.startsWith('http://') || rawUrl.startsWith('https://') || isSafeData)
          ? rawUrl
          : (rawUrl.startsWith('../') ? rawUrl : `../${rawUrl}`);
        profileToggle.innerHTML = '';
        const avatarImg = document.createElement('img');
        avatarImg.src = url;
        avatarImg.alt = 'Avatar';
        avatarImg.style.cssText = 'width: 32px; height: 32px; border-radius: 50%; object-fit: cover; border: 2px solid rgba(255,255,255,0.8);';
        profileToggle.appendChild(avatarImg);
      }
    } catch (err) {
      console.error('Error actualizando información del dropdown:', err);
    }
  },

  /**
   * Initializes notification dropdown logic
   */
  initNotifications: () => {
    const notifToggle = document.getElementById('notificationsToggle');
    const notifDropdown = document.getElementById('notificationsDropdown');
    const profileDropdown = document.getElementById('profileDropdown');

    if (notifToggle && notifDropdown) {
      notifToggle.addEventListener('click', (e) => {
        e.preventDefault();
        e.stopPropagation();
        notifDropdown.classList.toggle('active');
        if (profileDropdown) {
          profileDropdown.classList.remove('active');
          const pMenu = profileDropdown.querySelector('.dropdown-menu');
          if (pMenu) pMenu.classList.remove('show');
        }
      });

      document.addEventListener('click', (e) => {
        if (!notifDropdown.contains(e.target)) {
          notifDropdown.classList.remove('active');
        }
      });
    }
  },


  /**
   * Initializes navigation visibility and menu items strictly based on user role
   */
  initNavigation: () => {
    try {
      const stored = localStorage.getItem('usuario');
      if (!stored) return;
      let user = null;
      try { user = JSON.parse(stored); } catch (e) { return; }
      if (!user || !user.rol) return;

      const rol = String(user.rol).toLowerCase().trim();
      const currentPage = window.location.pathname.split('/').pop() || 'index.html';

      // 1. Configuración de Menú Oficial por Rol (Sprint 22.8)
      const menuConfig = {
        'mecanico': [
          { href: 'dashboard.html', text: 'Inicio' },
          { href: 'unidades.html', text: 'Unidades' },
          { href: 'servicios.html', text: 'Mantenimientos' },
          { href: 'empleados.html', text: 'Empleados' },
          { href: 'herramientas.html', text: 'Herramientas' },
          { href: 'refacciones.html', text: 'Refacciones' }
        ],
        'administrador': [
          { href: 'dashboard.html', text: 'Inicio' },
          { href: 'resumen.html', text: 'Reportes' },
          { href: 'unidades.html', text: 'Unidades' },
          { href: 'servicios.html', text: 'Mantenimientos' },
          { href: 'usuarios.html', text: 'Usuarios' },
          { href: 'empleados.html', text: 'Empleados' },
          { href: 'herramientas.html', text: 'Herramientas' },
          { href: 'refacciones.html', text: 'Refacciones' }
        ],
        'administrador_sistema': [
          { href: 'dashboard.html', text: 'Inicio' },
          { href: 'resumen.html', text: 'Reportes' },
          { href: 'unidades.html', text: 'Unidades' },
          { href: 'servicios.html', text: 'Mantenimientos' },
          { href: 'empleados.html', text: 'Empleados' },
          { href: 'herramientas.html', text: 'Herramientas' },
          { href: 'refacciones.html', text: 'Refacciones' }
        ],
        'nube': [
          { href: 'nube_dashboard.html', text: 'Inicio' },
          { href: 'nube_centros.html', text: 'Centros Operativos' },
          { href: 'nube_admins.html', text: 'Administradores' },
          { href: 'app_movil.html', text: 'Actualizaciones del Sistema' }
        ]
      };

      const subpagesConfig = {
        'mecanico': ['notificaciones.html', 'trazabilidad.html', 'perfil.html'],
        'administrador': ['notificaciones.html', 'reporte_imprimible.html', 'trazabilidad.html', 'perfil.html'],
        'administrador_sistema': ['centros.html', 'notificaciones.html', 'centro_detalle.html', 'reporte_imprimible.html', 'trazabilidad.html', 'perfil.html'],
        'nube': ['nube_perfil.html', 'app_movil.html']
      };

      const allowedNav = menuConfig[rol] || menuConfig['mecanico'];
      const allowedHrefs = allowedNav.map(item => item.href);
      const allowedSubpages = subpagesConfig[rol] || [];
      const totalAllowed = allowedHrefs.concat(allowedSubpages);

      // 2. Control de Acceso / Guarda de Navegación por Ruta
      const publicPages = ['index.html', 'login.html', 'consulta_publica.html'];
      if (!publicPages.includes(currentPage) && !totalAllowed.includes(currentPage)) {
        console.warn(`[UI.initNavigation] Acceso no autorizado para rol "${rol}" a la página "${currentPage}". Redirigiendo...`);
        const fallbackPage = allowedHrefs[0] || 'dashboard.html';
        window.location.href = fallbackPage;
        return;
      }

      // 3. Renderizado del Menú Principal (.nav-menu)
      const navMenu = document.querySelector('.nav-menu');
      if (navMenu) {
        navMenu.innerHTML = allowedNav.map(item => {
          const isActive = (currentPage === item.href);
          return `<a href="${item.href}" class="nav-link ${isActive ? 'active' : ''}">${item.text}</a>`;
        }).join('');
      }

      // 4. Visibilidad del Selector de Centro Operativo (#centerSwitcher)
      const centerSwitcher = document.getElementById('centerSwitcher');
      if (centerSwitcher) {
        if (rol === 'administrador_sistema') {
          centerSwitcher.style.display = '';
        } else {
          centerSwitcher.style.display = 'none';
        }
      }

    } catch (e) {
      console.error('Error initNavigation:', e);
    }
  },

  /**
   * Debounce utility
   */
  debounce: (func, wait) => {
    let timeout;
    return function executedFunction(...args) {
      const later = () => {
        clearTimeout(timeout);
        func(...args);
      };
      clearTimeout(timeout);
      timeout = setTimeout(later, wait);
    };
  },
  /**
   * Initializes AI Assistant Chat dynamically
   * DESACTIVADO: El asistente IA (Gemini) está pausado.
   * Para reactivar: descomentar el cuerpo de esta función y la llamada en DOMContentLoaded.
   */
  initAIAssistant: () => {
    // IA pausada — sin consumo de tokens
    return;

    /* CÓDIGO ORIGINAL (conservado para reactivación futura):
    const path = window.location.pathname;
    if (path.includes('login.html') || path.includes('consulta_publica.html')) {
      return;
    }
    if (!localStorage.getItem('token')) {
      return;
    }
    if (!document.getElementById('aiFab') && !document.querySelector('script[src*="ai-chat.js"]')) {
      const aiScript = document.createElement('script');
      aiScript.src = 'assets/js/ai-chat.js';
      document.body.appendChild(aiScript);
    }
    */
  },

  /**
   * Selector Centralizado de Empleados
   * Se encarga de mostrar un único modal de búsqueda
   * previniendo problemas de re-renderizado de DOM e IDs duplicados.
   */
  SelectorEmpleados: {
    _modalId: 'globalEmpleadoSelectorModal',
    _onSelectCallback: null,
    
    init: function() {
      if (document.getElementById(this._modalId)) return;
      
      const modalHtml = `
      <div class="modal-overlay" id="${this._modalId}" style="z-index: 2000;">
          <div class="modal-container" style="max-width: 500px; width: 90%; background: #fff; border-radius: 12px; box-shadow: 0 10px 25px rgba(0,0,0,0.2); display: flex; flex-direction: column; max-height: 85vh;">
              <div class="p-4 border-bottom bg-light d-flex justify-content-between align-items-center rounded-top" style="border-radius: 12px 12px 0 0;">
                  <h5 class="mb-0 fw-bold text-primary"><i class="bi bi-person-badge me-2"></i>Seleccionar Empleado</h5>
                  <button type="button" class="btn-close shadow-none" onclick="UI.SelectorEmpleados.close()" aria-label="Cerrar"></button>
              </div>
              <div class="p-4 flex-grow-1 overflow-auto">
                  <div class="input-group mb-3">
                      <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                      <input type="text" id="global_emp_search_input" class="form-control shadow-none border-start-0 ps-0" placeholder="Buscar por nombre, puesto..." autocomplete="off">
                  </div>
                  <div id="global_emp_search_results" class="list-group list-group-flush border rounded-3" style="min-height: 100px;">
                      <div class="list-group-item text-muted text-center py-4 small">Escribe para buscar empleados activos...</div>
                  </div>
              </div>
          </div>
      </div>
      `;
      document.body.insertAdjacentHTML('beforeend', modalHtml);
      
      const searchInput = document.getElementById('global_emp_search_input');
      const resultsContainer = document.getElementById('global_emp_search_results');
      
      // Delegación de eventos para asegurar que no se pierdan los clics
      resultsContainer.addEventListener('click', (e) => {
          const btn = e.target.closest('button.emp-select-btn');
          if (!btn) return;
          
          const id = btn.getAttribute('data-id');
          const nombre = btn.getAttribute('data-nombre');
          const puesto = btn.getAttribute('data-puesto');
          
          if (this._onSelectCallback) {
              this._onSelectCallback({ id_empleado: id, nombre, puesto });
          }
          this.close();
      });

      searchInput.addEventListener('input', UI.debounce(async (e) => {
          const q = e.target.value.trim();
          if (!q) {
              resultsContainer.innerHTML = '<div class="list-group-item text-muted text-center py-4 small">Escribe para buscar empleados activos...</div>';
              return;
          }
          
          try {
              resultsContainer.innerHTML = '<div class="list-group-item text-center py-3"><div class="spinner-border spinner-border-sm text-primary" role="status"></div></div>';
              const response = await API.get('/empleados/listar.php?q=' + encodeURIComponent(q));
              const lista = response?.data || [];
              const activos = lista.filter(emp => emp.estado === 'activo');
              
              if (activos.length > 0) {
                  resultsContainer.innerHTML = activos.slice(0, 15).map(emp => `
                      <button type="button" class="list-group-item list-group-item-action emp-select-btn d-flex justify-content-between align-items-center" 
                              data-id="${emp.id_empleado || emp.id}" 
                              data-nombre="${UI.escapeHtml(emp.nombre)}" 
                              data-puesto="${UI.escapeHtml(emp.puesto || '')}">
                          <div>
                              <strong class="d-block text-dark">${UI.escapeHtml(emp.nombre)}</strong>
                              <small class="text-muted">${UI.escapeHtml(emp.puesto || 'Sin puesto')}</small>
                          </div>
                          <i class="bi bi-chevron-right text-muted small"></i>
                      </button>
                  `).join('');
              } else {
                  resultsContainer.innerHTML = '<div class="list-group-item text-muted text-center py-4 small">No se encontraron empleados activos.</div>';
              }
          } catch (err) {
              console.error(err);
              resultsContainer.innerHTML = '<div class="list-group-item text-danger text-center py-4 small">Error al buscar empleados.</div>';
          }
      }, 300));
    },

    open: function(callback) {
      this.init();
      this._onSelectCallback = callback;
      document.getElementById('global_emp_search_input').value = '';
      document.getElementById('global_emp_search_results').innerHTML = '<div class="list-group-item text-muted text-center py-4 small">Escribe para buscar empleados activos...</div>';
      document.getElementById(this._modalId).classList.add('active');
      setTimeout(() => document.getElementById('global_emp_search_input').focus(), 100);
    },

    close: function() {
      const m = document.getElementById(this._modalId);
      if (m) m.classList.remove('active');
    }
  }
};

// Auto initialize common UI features on load
document.addEventListener('DOMContentLoaded', () => {
  UI.initMobileMenu();
  UI.initProfileDropdown();
  UI.initNotifications();
  UI.initNavigation();
  // UI.initAIAssistant(); // PAUSADO — Gemini desactivado
});
