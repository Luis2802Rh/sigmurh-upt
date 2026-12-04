<?php
function requireMethod(string $method): void
{
    if ($_SERVER['REQUEST_METHOD'] !== strtoupper($method)) {
        errorResponse('Método no permitido.', 405);
    }
}

function getJsonInput(): array
{
    if (php_sapi_name() === 'cli' && isset($GLOBALS['MOCK_JSON_INPUT'])) {
        return $GLOBALS['MOCK_JSON_INPUT'];
    }

    $rawInput = file_get_contents('php://input');

    if ($rawInput === false || trim($rawInput) === '') {
        return [];
    }

    $data = json_decode($rawInput, true);

    if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
        errorResponse('El cuerpo de la solicitud debe ser JSON válido.', 400);
    }

    return $data;
}

function requireFields(array $data, array $fields): void
{
    $missing = [];

    foreach ($fields as $field) {
        if (!isset($data[$field]) || trim((string)$data[$field]) === '') {
            $missing[] = $field;
        }
    }

    if (!empty($missing)) {
        errorResponse('Faltan campos obligatorios.', 422, $missing);
    }
}

function getQueryParam(string $key, $default = null)
{
    return $_GET[$key] ?? $default;
}
