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
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            $missing[] = $field;
            continue;
        }

        if (is_array($data[$field])) {
            if (empty($data[$field])) {
                $missing[] = $field;
            }
            continue;
        }

        if (!is_scalar($data[$field]) || trim((string)$data[$field]) === '') {
            $missing[] = $field;
        }
    }

    if (!empty($missing)) {
        errorResponse('Faltan campos obligatorios: ' . implode(', ', $missing) . '.', 422, $missing);
    }
}

function requirePositiveInt($value, string $fieldLabel): int
{
    if (is_bool($value) || !is_scalar($value) || trim((string)$value) === '' || filter_var($value, FILTER_VALIDATE_INT) === false || (int)$value <= 0) {
        errorResponse("El campo {$fieldLabel} debe ser un identificador numérico entero positivo.", 422, [$fieldLabel => 'Entero positivo requerido.']);
    }

    return (int)$value;
}

function optionalPositiveInt($value, string $fieldLabel): ?int
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return null;
    }

    return requirePositiveInt($value, $fieldLabel);
}

function requireNonNegativeNumber($value, string $fieldLabel, bool $allowZero = true): float
{
    if (is_bool($value) || !is_scalar($value) || trim((string)$value) === '' || !is_numeric($value)) {
        errorResponse("El campo {$fieldLabel} debe ser un valor numérico válido.", 422, [$fieldLabel => 'Número válido requerido.']);
    }

    $num = (float)$value;
    if (!is_finite($num)) {
        errorResponse("El campo {$fieldLabel} debe ser un número finito.", 422, [$fieldLabel => 'Número finito requerido.']);
    }

    if ($allowZero ? ($num < 0) : ($num <= 0)) {
        $msg = $allowZero
            ? "El campo {$fieldLabel} no puede ser negativo."
            : "El campo {$fieldLabel} debe ser mayor a cero.";
        errorResponse($msg, 422, [$fieldLabel => $msg]);
    }

    return $num;
}

function optionalNonNegativeNumber($value, string $fieldLabel, float $default = 0.0, bool $allowZero = true): float
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return $default;
    }

    return requireNonNegativeNumber($value, $fieldLabel, $allowZero);
}

function optionalValidDate($value, string $fieldLabel, string $format = 'Y-m-d'): ?string
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return null;
    }

    if (!is_scalar($value) || is_bool($value)) {
        errorResponse("El campo {$fieldLabel} tiene un formato de fecha inválido.", 422, [$fieldLabel => 'Formato de fecha inválido.']);
    }

    $str = trim((string)$value);
    $dt = DateTime::createFromFormat($format, $str);
    if (!$dt || $dt->format($format) !== $str) {
        errorResponse("El campo {$fieldLabel} debe tener un formato de fecha válido (AAAA-MM-DD).", 422, [$fieldLabel => 'Formato AAAA-MM-DD requerido.']);
    }

    return $str;
}

function optionalValidDateTime($value, string $fieldLabel): ?string
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return null;
    }

    if (!is_scalar($value) || is_bool($value)) {
        errorResponse("El campo {$fieldLabel} tiene un formato de fecha y hora inválido.", 422, [$fieldLabel => 'Formato de fecha/hora inválido.']);
    }

    $str = trim((string)$value);
    foreach (['Y-m-d H:i:s', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d'] as $fmt) {
        $dt = DateTime::createFromFormat($fmt, $str);
        if ($dt && $dt->format($fmt) === $str) {
            return $str;
        }
    }

    errorResponse("El campo {$fieldLabel} debe tener una fecha válida (AAAA-MM-DD o AAAA-MM-DD HH:MM:SS).", 422, [$fieldLabel => 'Fecha inválida.']);
}

function getQueryParam(string $key, $default = null)
{
    return $_GET[$key] ?? $default;
}
