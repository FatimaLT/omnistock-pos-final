<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/promotions.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['error' => 'Método no permitido.']);
    exit;
}

try {
    $promotions = array_values(promotion_product_prices(database_connection()));
    echo json_encode(['promotions' => $promotions], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $exception) {
    error_log('OmniStock promotions: ' . $exception->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'No se pudieron cargar las ofertas.']);
}
