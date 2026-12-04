/**
 * Asistente IA de SIGMURH - Integración Frontend
 */

(function () {
  // Evitar inicializar dos veces
  if (window.AIChatInitialized) return;
  window.AIChatInitialized = true;

  // Inyectar Estilos CSS en la cabecera
  const style = document.createElement('style');
  style.innerHTML = `
    .ai-fab {
      position: fixed;
      bottom: 25px;
      right: 25px;
      width: 56px;
      height: 56px;
      border-radius: 50% !important;
      z-index: 1040;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 24px;
      border: none;
      background-color: var(--tc-primary, #A93720) !important;
      color: white !important;
      transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
      box-shadow: 0 4px 12px rgba(0,0,0,0.25) !important;
    }
    .ai-fab:hover {
      transform: scale(1.08) translateY(-2px);
      background-color: var(--tc-primary-hover, #832A1B) !important;
      box-shadow: 0 6px 16px rgba(0,0,0,0.3) !important;
    }
    .ai-fab:active {
      transform: scale(0.95) translateY(0);
    }
    .ai-panel-header {
      background-color: var(--tc-header, #7E2819) !important;
      color: white !important;
    }
    #aiMessages {
      scrollbar-width: thin;
      scrollbar-color: #ced4da transparent;
    }
    #aiMessages::-webkit-scrollbar {
      width: 6px;
    }
    #aiMessages::-webkit-scrollbar-track {
      background: transparent;
    }
    #aiMessages::-webkit-scrollbar-thumb {
      background-color: #ced4da;
      border-radius: 3px;
    }
    .ai-bubble-user {
      display: inline-block;
      text-align: left;
      background-color: var(--tc-primary, #A93720) !important;
      color: white !important;
      border-radius: 12px 12px 0 12px !important;
      padding: 8px 14px;
      box-shadow: 0 1px 3px rgba(0,0,0,0.1);
      font-size: 0.95rem;
      max-width: 85%;
      word-break: break-word;
    }
    .ai-bubble-bot {
      display: inline-block;
      text-align: left;
      border-radius: 0 12px 12px 12px !important;
      padding: 10px 14px;
      box-shadow: 0 1px 3px rgba(0,0,0,0.08);
      font-size: 0.95rem;
      max-width: 85%;
      word-break: break-word;
    }
    .ai-avatar {
      width: 32px;
      height: 32px;
      border-radius: 50%;
      background-color: var(--tc-primary, #A93720);
      color: white;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 16px;
      flex-shrink: 0;
    }
    .ai-loading-dots span {
      width: 6px;
      height: 6px;
      margin: 0 1px;
      background-color: #6c757d;
      border-radius: 50%;
      display: inline-block;
      animation: ai-bounce 1.4s infinite ease-in-out both;
    }
    .ai-loading-dots span:nth-child(1) { animation-delay: -0.32s; }
    .ai-loading-dots span:nth-child(2) { animation-delay: -0.16s; }
    .ai-loading-dots span:nth-child(3) { animation-delay: -0.08s; }

    @keyframes ai-bounce {
      0%, 80%, 100% { transform: scale(0); }
      40% { transform: scale(1.0); }
    }
  `;
  document.head.appendChild(style);

  // Inyectar HTML del Offcanvas y el FAB
  const container = document.createElement('div');
  container.innerHTML = `
    <!-- Botón Flotante Global -->
    <button class="btn ai-fab" id="aiFab" type="button" aria-label="Abrir Asistente IA">
      <i class="bi bi-chat-dots-fill"></i>
    </button>

    <!-- Panel de Chat (Offcanvas) -->
    <div class="offcanvas offcanvas-end" tabindex="-1" id="aiPanel" aria-labelledby="aiPanelLabel" style="width: 400px; z-index: 1050;">
      <div class="offcanvas-header ai-panel-header">
        <h5 class="offcanvas-title d-flex align-items-center" id="aiPanelLabel">
          <i class="bi bi-robot me-2"></i> Asistente IA SIGMURH
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" aria-label="Cerrar"></button>
      </div>

      <div class="offcanvas-body d-flex flex-column" style="background-color: #f4f5f7;">
        <!-- Historial de Mensajes -->
        <div id="aiMessages" class="flex-grow-1 overflow-auto mb-3 p-2 d-flex flex-column gap-3">
          <!-- Mensaje de Bienvenida -->
          <div class="d-flex align-items-start gap-2">
            <div class="ai-avatar">
              <i class="bi bi-robot"></i>
            </div>
            <div class="ai-bubble-bot alert alert-secondary mb-0 border-0 shadow-sm">
              ¡Hola! Soy tu asistente de IA para el Sistema SIGMURH.<br>
              ¿En qué puedo ayudarte hoy? Por ejemplo, puedes preguntarme:
              <ul class="mb-0 mt-1 ps-3 small text-muted">
                <li><a href="#" class="ai-suggestion-link text-decoration-none" style="color: var(--tc-primary, #A93720)">¿Qué herramientas están prestadas?</a></li>
                <li><a href="#" class="ai-suggestion-link text-decoration-none" style="color: var(--tc-primary, #A93720)">Presta la pistola de impacto a Roberto Gómez</a></li>
                <li><a href="#" class="ai-suggestion-link text-decoration-none" style="color: var(--tc-primary, #A93720)">Reporta una manguera hidráulica rota en VOLTEO urgente</a></li>
                <li><a href="#" class="ai-suggestion-link text-decoration-none" style="color: var(--tc-primary, #A93720)">¿Qué refacciones tienen stock bajo?</a></li>
              </ul>
            </div>
          </div>
        </div>

        <!-- Input de Texto -->
        <div class="input-group shadow-sm mt-auto bg-white p-2 rounded border">
          <input type="text" id="aiInput" class="form-control border-0 bg-transparent shadow-none" placeholder="Escribe tu consulta o comando..." aria-label="Consulta de Asistente IA">
          <button class="btn btn-link text-primary shadow-none border-0 px-3 d-flex align-items-center justify-content-center" id="aiSendBtn" aria-label="Enviar mensaje">
            <i class="bi bi-send-fill" style="color: var(--tc-primary, #A93720); font-size: 1.2rem;"></i>
          </button>
        </div>
      </div>
    </div>
  `;
  document.body.appendChild(container);

  // Inicializar Offcanvas de Bootstrap 5 lazily al hacer click
  let aiOffcanvasInstance = null;
  const aiFab = document.getElementById('aiFab');
  const aiMessages = document.getElementById('aiMessages');
  const aiInput = document.getElementById('aiInput');
  const aiSendBtn = document.getElementById('aiSendBtn');

  if (aiFab) {
    aiFab.addEventListener('click', () => {
      if (!aiOffcanvasInstance && typeof bootstrap !== 'undefined') {
        const offcanvasEl = document.getElementById('aiPanel');
        if (offcanvasEl) {
          aiOffcanvasInstance = new bootstrap.Offcanvas(offcanvasEl);
        }
      }
      if (aiOffcanvasInstance) {
        aiOffcanvasInstance.toggle();
      }
    });
  }

  // Desplazar al final del chat
  function scrollToBottom() {
    aiMessages.scrollTop = aiMessages.scrollHeight;
  }

  // Limpiar y formatear respuestas de texto/Markdown básico
  function formatResponseText(text) {
    if (!text) return "";
    
    // Escapar HTML básico para prevenir XSS
    let html = text
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;");

    // Negritas: **texto**
    html = html.replace(/\*\*(.*?)\*\*/g, "<strong>$1</strong>");

    // Listas con viñetas
    const lines = html.split('\n');
    let inList = false;
    const processedLines = lines.map(line => {
      const trimmed = line.trim();
      if (trimmed.startsWith('* ') || trimmed.startsWith('- ')) {
        const content = trimmed.substring(2);
        let prefix = '';
        if (!inList) {
          inList = true;
          prefix = '<ul class="mb-2 ps-3">';
        }
        return prefix + `<li>${content}</li>`;
      } else {
        let suffix = '';
        if (inList) {
          inList = false;
          suffix = '</ul>';
        }
        return suffix + line;
      }
    });
    if (inList) {
      processedLines[processedLines.length - 1] += '</ul>';
    }
    html = processedLines.join('\n');

    // Cambiar saltos de línea a <br>
    html = html.replace(/\n/g, '<br>');

    // Destacar emojis y alertas
    html = html.replace(/🚨/g, '<span class="text-danger">🚨</span>');
    html = html.replace(/⚠️/g, '<span class="text-warning">⚠️</span>');
    html = html.replace(/📉/g, '<span class="text-warning">📉</span>');
    html = html.replace(/📊/g, '<span class="text-info">📊</span>');

    return html;
  }

  // Obtener clase de alerta Bootstrap según el intent o contenido
  function getAlertClass(intent, text) {
    const textLower = text.toLowerCase();
    if (intent === 'stock_bajo' || textLower.includes('stock bajo') || textLower.includes('agotada') || textLower.includes('📉')) {
      return 'alert-warning';
    }
    if (intent === 'registrar_incidencia' || textLower.includes('🚨') || textLower.includes('urgente') || textLower.includes('falla') || textLower.includes('error')) {
      return 'alert-danger';
    }
    if (intent === 'actualizar_estado_unidad' || intent === 'crear_prestamo' || intent === 'registrar_mantenimiento') {
      return 'alert-success';
    }
    return 'alert-secondary';
  }

  // Mostrar mensaje de Usuario en el chat
  function appendUserMessage(text) {
    const msgDiv = document.createElement('div');
    msgDiv.className = 'd-flex justify-content-end mb-2';
    msgDiv.innerHTML = `
      <div class="ai-bubble-user">
        ${formatResponseText(text)}
      </div>
    `;
    aiMessages.appendChild(msgDiv);
    scrollToBottom();
  }

  // Mostrar indicador de carga "Pensando..."
  let loadingDiv = null;
  function showLoading() {
    if (loadingDiv) return;
    loadingDiv = document.createElement('div');
    loadingDiv.className = 'd-flex align-items-start gap-2 mb-2';
    loadingDiv.innerHTML = `
      <div class="ai-avatar">
        <i class="bi bi-robot"></i>
      </div>
      <div class="ai-bubble-bot alert alert-secondary mb-0 border-0 shadow-sm py-2">
        <div class="ai-loading-dots">
          <span></span><span></span><span></span>
        </div>
      </div>
    `;
    aiMessages.appendChild(loadingDiv);
    scrollToBottom();
  }

  // Ocultar indicador de carga
  function hideLoading() {
    if (loadingDiv && loadingDiv.parentNode) {
      loadingDiv.parentNode.removeChild(loadingDiv);
    }
    loadingDiv = null;
  }

  // Mostrar respuesta de la IA en el chat
  function appendBotMessage(text, intent = 'unknown') {
    const msgDiv = document.createElement('div');
    msgDiv.className = 'd-flex align-items-start gap-2 mb-2';
    
    const alertClass = getAlertClass(intent, text);
    
    msgDiv.innerHTML = `
      <div class="ai-avatar">
        <i class="bi bi-robot"></i>
      </div>
      <div class="ai-bubble-bot alert ${alertClass} mb-0 border-0 shadow-sm">
        ${formatResponseText(text)}
      </div>
    `;
    aiMessages.appendChild(msgDiv);
    scrollToBottom();
  }

  // Mostrar tarjeta de confirmación de acción (Phase 3)
  function appendConfirmationCard(proposedAction, responseText) {
    const msgDiv = document.createElement('div');
    msgDiv.className = 'd-flex align-items-start gap-2 mb-2';
    
    const id = 'conf-' + Date.now();
    
    msgDiv.innerHTML = `
      <div class="ai-avatar">
        <i class="bi bi-robot"></i>
      </div>
      <div class="ai-bubble-bot alert alert-info mb-0 border-0 shadow-sm p-3" id="${id}">
        <p class="mb-2"><i class="bi bi-exclamation-triangle-fill me-1 text-warning"></i> <strong>Confirmación Requerida:</strong></p>
        <p class="mb-3 small">${formatResponseText(responseText)}</p>
        <div class="d-flex gap-2">
          <button class="btn btn-success btn-sm px-3 fw-bold" id="${id}-yes">
            <i class="bi bi-check-circle me-1"></i> Sí, confirmar
          </button>
          <button class="btn btn-outline-secondary btn-sm px-3" id="${id}-no">
            Cancelar
          </button>
        </div>
      </div>
    `;
    aiMessages.appendChild(msgDiv);
    scrollToBottom();

    // Event Listeners para Confirmar/Cancelar
    const yesBtn = document.getElementById(`${id}-yes`);
    const noBtn = document.getElementById(`${id}-no`);
    const cardBody = document.getElementById(id);

    yesBtn.addEventListener('click', async () => {
      // Deshabilitar botones
      yesBtn.disabled = true;
      noBtn.disabled = true;
      cardBody.classList.remove('alert-info');
      cardBody.classList.add('alert-secondary');
      
      // Mostrar estado de carga interno
      yesBtn.innerHTML = `<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Ejecutando...`;
      
      try {
        // Enviar la confirmación al backend
        const confirmPayload = {
          message: "Sí, confírmalo",
          confirmed: true,
          proposed_action: proposedAction
        };
        
        const res = await API.post('/assistant/chat.php', confirmPayload);
        
        if (res && res.response) {
          // Reemplazar tarjeta de confirmación por la confirmación final exitosa
          cardBody.innerHTML = `
            <p class="mb-1 text-success"><i class="bi bi-check-circle-fill me-1"></i> <strong>Operación Registrada:</strong></p>
            <p class="mb-0 small">${formatResponseText(res.response)}</p>
          `;
          cardBody.classList.remove('alert-secondary');
          cardBody.classList.add('alert-success');
        } else {
          throw new Error("No se recibió respuesta válida del servidor.");
        }
      } catch (e) {
        console.error(e);
        const safeErrMsg = String(e.message || 'Error de conexión.').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        cardBody.innerHTML = `
          <p class="mb-1 text-danger"><i class="bi bi-x-circle-fill me-1"></i> <strong>Error de Operación:</strong></p>
          <p class="mb-0 small">No se pudo registrar la operación. ${safeErrMsg}</p>
        `;
        cardBody.classList.remove('alert-secondary');
        cardBody.classList.add('alert-danger');
      }
      scrollToBottom();
    });

    noBtn.addEventListener('click', () => {
      // Cancelar acción localmente
      yesBtn.disabled = true;
      noBtn.disabled = true;
      cardBody.innerHTML = `
        <p class="mb-0 small text-muted"><i class="bi bi-slash-circle me-1"></i> Operación cancelada por el usuario.</p>
      `;
      cardBody.classList.remove('alert-info');
      cardBody.classList.add('alert-light');
      scrollToBottom();
    });
  }

  // Enviar mensaje al backend
  async function sendAI(messageText) {
    if (!messageText || messageText.trim() === '') return;

    // Deshabilitar entrada
    aiInput.value = '';
    aiInput.disabled = true;
    aiSendBtn.disabled = true;

    // Mostrar mensaje del usuario
    appendUserMessage(messageText);
    
    // Mostrar cargando
    showLoading();

    try {
      // Enviar solicitud POST al backend PHP chat.php
      const res = await API.post('/assistant/chat.php', { message: messageText });
      
      hideLoading();

      if (res) {
        if (res.requires_confirmation && res.proposed_action) {
          // Si requiere confirmación, renderizar tarjeta interactiva
          appendConfirmationCard(res.proposed_action, res.response || "¿Confirmas esta acción?");
        } else {
          // Si es respuesta normal de consulta o ejecución directa exitosa
          appendBotMessage(res.response || "No recibí respuesta.", res.intent || 'unknown');
        }
      } else {
        appendBotMessage("No se obtuvo respuesta del asistente de IA.");
      }
    } catch (error) {
      hideLoading();
      console.error('Error en sendAI:', error);
      appendBotMessage("Hubo un error al intentar conectarme con el servidor del asistente de IA. Por favor, intenta de nuevo. (" + (error.message || "Conexión rechazada") + ")", "error");
    } finally {
      // Habilitar entrada
      aiInput.disabled = false;
      aiSendBtn.disabled = false;
      aiInput.focus();
    }
  }

  // Enlazar evento clic en el botón de enviar
  if (aiSendBtn) {
    aiSendBtn.addEventListener('click', () => {
      sendAI(aiInput.value);
    });
  }

  // Enlazar tecla Enter en el input
  if (aiInput) {
    aiInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        sendAI(aiInput.value);
      }
    });
  }

  // Enlazar enlaces de sugerencias rápidas
  document.addEventListener('click', (e) => {
    if (e.target && e.target.classList.contains('ai-suggestion-link')) {
      e.preventDefault();
      const suggestText = e.target.textContent;
      sendAI(suggestText);
    }
  });

})();
