<?php
function jsonResponse(bool $success, string $message, $data = null, int $statusCode = 200, array $extra = []): void
{
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Cache-Control: post-check=0, pre-check=0', false);
    header('Pragma: no-cache');

    $response = [
        'success' => $success,
        'message' => $message,
    ];

    if ($data !== null) {
        $response['data'] = $data;
    }

    if (!empty($extra)) {
        foreach ($extra as $k => $v) {
            $response[$k] = $v;
        }
    }

    echo json_encode($response, JSON_UNESCAPED_UNICODE);
    exit;
}

function successResponse(string $message, $data = null, int $statusCode = 200): void
{
    jsonResponse(true, $message, $data, $statusCode);
}

function listResponse(
    array $items,
    ?int $total = null,
    int $page = 1,
    int $limit = 50,
    int $offset = 0,
    string $message = 'Lista obtenida correctamente.',
    ?string $legacyKey = null
): void {
    if (isset($_GET['envelope']) && $_GET['envelope'] === 'true') {
        $totalCount = $total !== null ? $total : count($items);
        $limitVal = $limit > 0 ? $limit : 50;
        $totalPages = $totalCount > 0 ? (int)ceil($totalCount / $limitVal) : 1;

        $payload = [
            'items' => $items,
            'metadata' => [
                'total' => (int)$totalCount,
                'page' => (int)$page,
                'pages' => $totalPages,
                'limit' => (int)$limitVal,
                'offset' => (int)$offset
            ]
        ];
        if ($legacyKey !== null && !empty($legacyKey)) {
            $payload[$legacyKey] = $items;
        }
        successResponse($message, $payload);
    } else {
        successResponse($message, $items);
    }
}

function errorResponse(string $message, int $statusCode = 400, $errors = null): void
{
    $payload = null;
    if ($errors !== null) {
        $payload = ['errors' => $errors];
    }
    jsonResponse(false, $message, $payload, $statusCode);
}
