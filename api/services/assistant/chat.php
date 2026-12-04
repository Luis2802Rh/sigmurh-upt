<?php
if (php_sapi_name() !== 'cli') {
    require_once __DIR__ . "/../../core/cors.php";
}
require_once __DIR__ . "/../../config/env.php";
require_once __DIR__ . "/../../core/request.php";
require_once __DIR__ . "/../../core/response.php";

// Autenticación según entorno (CLI permite bypass para facilidad de desarrollo/pruebas)
if (php_sapi_name() === 'cli') {
    $user = [
        'id_usuario' => 1,
        'nombre' => 'Sistema (CLI)',
        'usuario' => 'admin',
        'correo' => 'admin@ejemplo.com',
        'rol' => 'administrador_sistema',
        'estado' => 'activo'
    ];
    // CLI: sin centro activo => consultas globales (bypass de desarrollo)
    $centroId = null;
} else {
    require_once __DIR__ . "/../../core/auth.php";
    $user = requireAuth(['administrador', 'mecanico', 'administrador_sistema']);
    // Aislamiento por centro desde la sesión autenticada. 0 => rol sin centro activo => listados vacíos.
    $centroId = getCentroContext($user);
}

// ============================================================
// CONTROL DE ASISTENTE IA (GEMINI API)
// Se habilita automáticamente si GEMINI_API_KEY está configurada y GEMINI_ENABLED !== false.
// ============================================================
$envConfigTop = require __DIR__ . "/../../config/env.php";
$secretsChat = is_file(__DIR__ . "/../../config/secrets.php") ? (require __DIR__ . "/../../config/secrets.php") : [];
$geminiDisabled = isset($secretsChat['GEMINI_ENABLED']) && $secretsChat['GEMINI_ENABLED'] === false;
if (php_sapi_name() !== 'cli' && ($geminiDisabled || empty($envConfigTop['GEMINI_API_KEY']))) {
    http_response_code(503);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'ok'       => false,
        'error'    => 'El asistente IA requiere configurar GEMINI_API_KEY en secrets.php.',
        'response' => 'El asistente IA está temporalmente fuera de servicio hasta configurar GEMINI_API_KEY en el servidor.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Realiza una consulta a la API de Gemini configurando la salida como JSON estructurado.
 */
function callGeminiJSON($prompt) {
    $envConfig = require __DIR__ . "/../../config/env.php";
    $apiKey = $envConfig['GEMINI_API_KEY'] ?? '';

    if (empty($apiKey) || $apiKey === 'TU_GEMINI_API_KEY_AQUI') {
        errorResponse('La clave de API de Gemini no está configurada en api/config/env.php.', 500, 'Clave de API no configurada');
    }

    $data = [
        "contents" => [
            [
                "parts" => [
                    ["text" => $prompt]
                ]
            ]
        ],
        "generationConfig" => [
            "responseMimeType" => "application/json"
        ]
    ];

    $ch = curl_init();

    curl_setopt($ch, CURLOPT_URL,
        "https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent?key=" . $apiKey
    );

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Content-Type: application/json"
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlError) {
        error_log("[Gemini JSON] cURL error: " . $curlError);
        return null;
    }

    $decoded = json_decode($response, true);
    if (isset($decoded['error'])) {
        error_log("[Gemini JSON] API error: " . json_encode($decoded['error']));
    }
    return $decoded;
}

/**
 * Realiza una consulta a la API de Gemini para obtener texto/narrativa libre.
 */
function callGeminiText($prompt) {
    $envConfig = require __DIR__ . "/../../config/env.php";
    $apiKey = $envConfig['GEMINI_API_KEY'] ?? '';

    if (empty($apiKey) || $apiKey === 'TU_GEMINI_API_KEY_AQUI') {
        errorResponse('La clave de API de Gemini no está configurada en api/config/env.php.', 500, 'Clave de API no configurada');
    }

    $data = [
        "contents" => [
            [
                "parts" => [
                    ["text" => $prompt]
                ]
            ]
        ]
    ];

    $ch = curl_init();

    curl_setopt($ch, CURLOPT_URL,
        "https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent?key=" . $apiKey
    );

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Content-Type: application/json"
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlError) {
        error_log("[Gemini Text] cURL error: " . $curlError);
        return null;
    }

    $decoded = json_decode($response, true);
    if (isset($decoded['error'])) {
        error_log("[Gemini Text] API error: " . json_encode($decoded['error']));
    }
    return $decoded;
}

/**
 * Clasifica la consulta del usuario en una de las intenciones de lectura o de escritura.
 */
function detectIntent($message) {
    $prompt = "
Eres un asistente y clasificador inteligente de lenguaje natural para el Sistema SIGMURH (gestión de almacén y mantenimiento de flota).
Analiza el mensaje del usuario y clasifícalo en una de las siguientes opciones (lecturas/intents o escrituras/operaciones).

Opciones de Lectura (Intents de consulta - Phase 1 & 2):
1. \"stock_bajo\": Consultas sobre stock mínimo, inventario bajo o artículos por agotarse (refacciones, herramientas).
   - data opcionales: \"tipo\" (valores: \"refacciones\", \"herramientas\", \"todos\")
2. \"prestamos_pendientes\": Preguntas sobre herramientas prestadas que no se han devuelto aún o préstamos activos.
   - data opcionales: \"empleado\" (nombre o id del técnico), \"herramienta\" (nombre de la herramienta)
3. \"mantenimiento_activo\": Unidades en taller o en reparación actualmente.
   - data opcionales: \"unidad\" (número económico, placas o nombre de unidad)
4. \"unidades_estado\": Estado general de la flota (activas, inactivas, taller, fuera de servicio).
   - data opcionales: \"estado\" (valores: \"activa\", \"inactiva\", \"taller\", \"fuera_servicio\"), \"unidad\" (nombre o número económico)
5. \"reportes_generales\": Estadísticas consolidada de almacén y taller.
   - data opcionales: \"modulo\"

Opciones de Escritura (Operaciones operativas - Phase 3):
6. \"crear_prestamo\": Registrar que se presta una herramienta a un empleado.
   - data: \"herramienta\" (nombre/código de la herramienta), \"empleado\" (nombre/id del empleado), \"observaciones\" (opcional)
7. \"registrar_mantenimiento\": Registrar la realización de un servicio mecánico (preventivo/correctivo/predictivo) a un vehículo/unidad.
   - data: \"unidad\" (nombre/eco/placas), \"concepto\" (obligatorio: qué se le hizo), \"tipo_mantenimiento\" (preventivo/correctivo/predictivo), \"horas_trabajo\" (opcional, número), \"kilometraje\" (opcional, entero), \"observaciones\" (opcional), \"costo_mano_obra\" (opcional), \"costo_refacciones\" (opcional), \"costo_total\" (opcional)
8. \"asignar_herramienta\": Asignar permanentemente una herramienta a un empleado.
   - data: \"herramienta\" (nombre/código), \"empleado\" (nombre/id), \"observaciones\" (opcional)
9. \"registrar_incidencia\": Reportar un daño, accidente, extravío o falla en campo.
   - data: \"descripcion\" (obligatorio: descripción del problema), \"unidad\" (opcional: unidad asociada), \"empleado\" (opcional: empleado asociado), \"tipo\" (falla_unidad, herramienta_danada, herramienta_extraviada, error_sistema, problema_prestamo, accidente, otro), \"prioridad\" (baja, media, alta, critica)
10. \"actualizar_estado_unidad\": Cambiar el estado operacional de un vehículo.
    - data: \"unidad\" (nombre/eco/placas), \"estado\" (activa, inactiva, taller, fuera_servicio)
11. \"movimiento_inventario\": Registrar entrada, salida, ajuste, adición o retiro de inventario de una refacción en stock (ej: \"Registra una entrada de 15 refacciones X\", \"Añade 15 mangueras al inventario\", \"Registra salida de 3 filtros\").
    - data: \"refaccion\" (nombre/código de la refacción o palabra clave como mangueras), \"tipo_movimiento\" (entrada, salida, ajuste), \"cantidad\" (entero positivo), \"motivo\" (opcional), \"observaciones\" (opcional), \"unidad\" (opcional)

12. \"unknown\": Para saludos, despedidas o temas no relacionados.

Regla de Confirmación (requires_confirmation):
Establece \"requires_confirmation\" en true si:
- Es una acción crítica: actualizar_estado_unidad (si el estado es fuera_servicio o inactiva), movimiento_inventario (si la cantidad es mayor a 10 unidades), o si el usuario pide explícitamente confirmar o es una operación con impacto en seguridad.
- En cualquier otro caso de lectura o acciones normales sin riesgos, ponlo en false.

Formato de Respuesta obligatorio (objeto JSON puro sin markdown, sin bloques ```json):
{
  \"operation\": \"nombre_de_la_opcion\",
  \"confidence\": 0.0 - 1.0,
  \"data\": { ... },
  \"requires_confirmation\": true/false
}

Mensaje del usuario a clasificar:
\"$message\"
";

    $result = callGeminiJSON($prompt);
    
    $rawText = $result["candidates"][0]["content"]["parts"][0]["text"] ?? "";
    if (empty($rawText)) {
        return [
            "operation" => "unknown",
            "confidence" => 0.0,
            "data" => [],
            "requires_confirmation" => false
        ];
    }

    $decoded = json_decode($rawText, true);
    if ($decoded === null) {
        return [
            "operation" => "unknown",
            "confidence" => 0.0,
            "data" => [],
            "requires_confirmation" => false
        ];
    }

    return [
        "operation" => $decoded["operation"] ?? $decoded["intent"] ?? "unknown",
        "confidence" => isset($decoded["confidence"]) ? (float)$decoded["confidence"] : 0.0,
        "data" => isset($decoded["data"]) && is_array($decoded["data"]) ? $decoded["data"] : (isset($decoded["params"]) && is_array($decoded["params"]) ? $decoded["params"] : []),
        "requires_confirmation" => isset($decoded["requires_confirmation"]) ? (bool)$decoded["requires_confirmation"] : false
    ];
}

/**
 * Toma los datos reales de MySQL y redacta una respuesta conversacional y amigable en español.
 */
function generateFinalResponse($userMessage, $intent, $data, $user = null) {
    $userName = $user['nombre'] ?? 'Usuario';
    $userRole = $user['rol'] ?? 'Operador';

    $prompt = "
Eres el asistente inteligente de SIGMURH, un sistema ERP de almacén y mantenimiento de flota.
Estás conversando con $userName ($userRole).
Tu tarea es redactar una respuesta amigable, clara y profesional en español basándote en los datos reales obtenidos del sistema MySQL o en el resultado de la operación ejecutada.

Pregunta/Orden del usuario:
\"$userMessage\"

Intención/Operación detectada:
$intent

Datos o resultado obtenido de la base de datos (JSON):
" . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "

Reglas de Redacción:
- Sé preciso, conciso y profesional.
- No inventes datos que no estén presentes en el JSON.
- Si el JSON es el resultado de una operación exitosa (contiene 'ok': true o datos del nuevo registro), redacta una confirmación alegre de que la acción ha sido completada satisfactoriamente, resumiendo los elementos involucrados.
- Si el JSON contiene un error ('ok': false o llave 'error'), explícaselo amablemente al usuario sin tecnicismos.
- Evita explicaciones técnicas como 'según la base de datos', 'el objeto JSON contiene' o referencias a SQL. Habla con naturalidad, como si tú conocieras el estado del sistema directamente.
- Si el intent/operación es 'unknown', saluda de vuelta de forma amigable y explica brevemente que puedes ayudar a consultar el stock, préstamos, estado de unidades, reportes del taller o realizar acciones reales (como prestar herramientas, registrar mantenimientos o movimientos de inventario).
";

    $result = callGeminiText($prompt);
    return $result["candidates"][0]["content"]["parts"][0]["text"] ?? "No se pudo generar una respuesta de texto.";
}

/**
 * Envía la respuesta JSON estructurada y finaliza la ejecución.
 */
function sendResponse($data) {
    if (php_sapi_name() !== 'cli') {
        header('Content-Type: application/json; charset=UTF-8');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Procesamiento del request
if (php_sapi_name() === 'cli') {
    if (isset($argv[1])) {
        $mensaje = $argv[1];
        $confirmed = false;
        $proposedAction = null;
    } else {
        $rawInput = file_get_contents('php://input');
        $decoded = json_decode($rawInput, true);
        $mensaje = $decoded['message'] ?? '';
        $confirmed = isset($decoded['confirmed']) ? (bool)$decoded['confirmed'] : false;
        $proposedAction = $decoded['proposed_action'] ?? null;
    }
} else {
    $body = getJsonInput();
    $mensaje = $body["message"] ?? "";
    $confirmed = isset($body["confirmed"]) ? (bool)$body["confirmed"] : false;
    $proposedAction = $body["proposed_action"] ?? null;
}

if (trim($mensaje) === "" && !$confirmed) {
    errorResponse("El mensaje de consulta es obligatorio.", 400);
}

// 1. Verificar si es una confirmación directa de acción propuesta
if ($confirmed && $proposedAction) {
    $operation = $proposedAction['operation'] ?? '';
    $resolvedData = $proposedAction['data'] ?? [];

    require_once __DIR__ . "/operation_router.php";
    $opResult = executeOperation($operation, $resolvedData, $user, $centroId);
    $response = generateFinalResponse($mensaje, $operation, $opResult, $user);

    sendResponse([
        "ok" => $opResult['ok'] ?? false,
        "operation" => $operation,
        "data" => $opResult,
        "response" => $response
    ]);
}

// 2. Detección de Intent/Operación (IA)
$classification = detectIntent($mensaje);
$operation = $classification['operation'] ?? 'unknown';
$rawParams = $classification['data'] ?? [];
$requiresConfirmation = $classification['requires_confirmation'] ?? false;

// Mapear de vuelta a intent para retrocompatibilidad
$intent = $operation;

// 3. Procesar según Tipo: Lectura vs Escritura
$readIntents = ['stock_bajo', 'prestamos_pendientes', 'mantenimiento_activo', 'unidades_estado', 'reportes_generales'];
$writeOperations = ['crear_prestamo', 'registrar_mantenimiento', 'asignar_herramienta', 'registrar_incidencia', 'actualizar_estado_unidad', 'movimiento_inventario'];

if (in_array($operation, $readIntents)) {
    // Pipeline de Lectura (Fase 2)
    require_once __DIR__ . "/action_router.php";
    $data = executeAction($operation, $rawParams, $centroId);
    
    if (!isset($data['error'])) {
        $response = generateFinalResponse($mensaje, $operation, $data, $user);
    } else {
        $response = "Lo siento, ocurrió un problema al consultar el sistema.";
    }

    sendResponse([
        "ok" => true,
        "intent" => $operation,
        "data" => $data,
        "response" => $response
    ]);

} elseif (in_array($operation, $writeOperations)) {
    // Pipeline de Escritura (Fase 3)
    require_once __DIR__ . "/operation_router.php";
    
    $pdo = Database::getConnection();
    $resolvedData = [];
    $resolutionError = null;

    // Resolución de Entidades (Name-to-ID)
    if ($operation === 'crear_prestamo' || $operation === 'asignar_herramienta') {
        $resTool = resolveHerramienta($rawParams['herramienta'] ?? '', $pdo, $centroId);
        if (!$resTool['ok']) {
            $resolutionError = $resTool['error'];
        } else {
            $resolvedData['id_herramienta'] = $resTool['id'];
            $resolvedData['herramienta_nombre'] = $resTool['nombre'];
        }

        $resEmp = resolveEmpleado($rawParams['empleado'] ?? '', $pdo, $centroId);
        if (!$resEmp['ok']) {
            $resolutionError = $resolutionError ?? $resEmp['error'];
        } else {
            $resolvedData['id_empleado'] = $resEmp['id'];
            $resolvedData['empleado_nombre'] = $resEmp['nombre'];
        }
        $resolvedData['observaciones'] = $rawParams['observaciones'] ?? null;

    } elseif ($operation === 'registrar_mantenimiento') {
        $resUnidad = resolveUnidad($rawParams['unidad'] ?? '', $pdo, $centroId);
        if (!$resUnidad['ok']) {
            $resolutionError = $resUnidad['error'];
        } else {
            $resolvedData['id_unidad'] = $resUnidad['id'];
            $resolvedData['unidad_nombre'] = $resUnidad['nombre_unidad'];
        }
        $resolvedData['concepto'] = $rawParams['concepto'] ?? '';
        $resolvedData['tipo_mantenimiento'] = $rawParams['tipo_mantenimiento'] ?? 'preventivo';
        if (isset($rawParams['horas_trabajo'])) $resolvedData['horas_trabajo'] = $rawParams['horas_trabajo'];
        if (isset($rawParams['kilometraje'])) $resolvedData['kilometraje'] = $rawParams['kilometraje'];
        if (isset($rawParams['costo_mano_obra'])) $resolvedData['costo_mano_obra'] = $rawParams['costo_mano_obra'];
        if (isset($rawParams['costo_refacciones'])) $resolvedData['costo_refacciones'] = $rawParams['costo_refacciones'];
        if (isset($rawParams['costo_total'])) $resolvedData['costo_total'] = $rawParams['costo_total'];
        $resolvedData['observaciones'] = $rawParams['observaciones'] ?? null;

    } elseif ($operation === 'registrar_incidencia') {
        $resolvedData['descripcion'] = $rawParams['descripcion'] ?? '';
        if (isset($rawParams['unidad']) && trim((string)$rawParams['unidad']) !== '') {
            $resUnidad = resolveUnidad($rawParams['unidad'], $pdo, $centroId);
            if ($resUnidad['ok']) {
                $resolvedData['id_unidad'] = $resUnidad['id'];
                $resolvedData['unidad_nombre'] = $resUnidad['nombre_unidad'];
            }
        }
        if (isset($rawParams['empleado']) && trim((string)$rawParams['empleado']) !== '') {
            $resEmp = resolveEmpleado($rawParams['empleado'], $pdo, $centroId);
            if ($resEmp['ok']) {
                $resolvedData['id_empleado'] = $resEmp['id'];
                $resolvedData['empleado_nombre'] = $resEmp['nombre'];
            }
        }
        $resolvedData['tipo'] = $rawParams['tipo'] ?? 'otro';
        $resolvedData['prioridad'] = $rawParams['prioridad'] ?? 'media';

    } elseif ($operation === 'actualizar_estado_unidad') {
        $resUnidad = resolveUnidad($rawParams['unidad'] ?? '', $pdo, $centroId);
        if (!$resUnidad['ok']) {
            $resolutionError = $resUnidad['error'];
        } else {
            $resolvedData['id_unidad'] = $resUnidad['id'];
            $resolvedData['unidad_nombre'] = $resUnidad['nombre_unidad'];
        }
        $resolvedData['estado'] = $rawParams['estado'] ?? '';

    } elseif ($operation === 'movimiento_inventario') {
        $resRef = resolveRefaccion($rawParams['refaccion'] ?? '', $pdo, $centroId);
        if (!$resRef['ok']) {
            $resolutionError = $resRef['error'];
        } else {
            $resolvedData['id_refaccion'] = $resRef['id'];
            $resolvedData['refaccion_nombre'] = $resRef['nombre'];
        }
        $resolvedData['tipo_movimiento'] = $rawParams['tipo_movimiento'] ?? '';
        $resolvedData['cantidad'] = (float)($rawParams['cantidad'] ?? 0);
        $resolvedData['motivo'] = $rawParams['motivo'] ?? null;
        $resolvedData['observaciones'] = $rawParams['observaciones'] ?? null;
        if (isset($rawParams['unidad']) && trim((string)$rawParams['unidad']) !== '') {
            $resUnidad = resolveUnidad($rawParams['unidad'], $pdo, $centroId);
            if ($resUnidad['ok']) {
                $resolvedData['id_unidad'] = $resUnidad['id'];
                $resolvedData['unidad_nombre'] = $resUnidad['nombre_unidad'];
            }
        }
    }

    // Retornar error de resolución si no se encontró la entidad
    if ($resolutionError !== null) {
        sendResponse([
            "ok" => false,
            "error" => "Error de resolución: " . $resolutionError,
            "response" => "Lo siento, no pude identificar los elementos necesarios en el sistema: " . $resolutionError
        ]);
    }

    // Procesar flujo de confirmación vs ejecución directa
    if ($requiresConfirmation) {
        $promptConf = "
Eres el asistente inteligente de SIGMURH.
Propón una confirmación amigable en español para la siguiente acción:
Operación: $operation
Parámetros resueltos: " . json_encode($resolvedData, JSON_UNESCAPED_UNICODE) . "

Redacta una pregunta directa y clara, mencionando los nombres de los elementos (ej. la herramienta, el empleado, el vehículo o la cantidad). Pregunta si desea confirmar el registro de esta operación.
";
        $resConfText = callGeminiText($promptConf);
        $confirmationMsg = $resConfText["candidates"][0]["content"]["parts"][0]["text"] ?? "¿Confirmas que deseas registrar esta operación?";

        sendResponse([
            "ok" => true,
            "requires_confirmation" => true,
            "proposed_action" => [
                "operation" => $operation,
                "data" => $resolvedData
            ],
            "response" => trim($confirmationMsg)
        ]);
    } else {
        // Ejecución Directa
        $opResult = executeOperation($operation, $resolvedData, $user, $centroId);
        $response = generateFinalResponse($mensaje, $operation, $opResult, $user);

        sendResponse([
            "ok" => $opResult['ok'] ?? false,
            "operation" => $operation,
            "data" => $opResult,
            "response" => $response
        ]);
    }

} else {
    // Intent Desconocido / Saludos
    $response = generateFinalResponse($mensaje, 'unknown', [], $user);
    sendResponse([
        "ok" => true,
        "intent" => "unknown",
        "data" => [],
        "response" => $response
    ]);
}