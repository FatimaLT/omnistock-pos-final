<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/branch_store.php';

function pickup_points_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    header('Allow: GET');
    pickup_points_json(['error' => 'Método no permitido.'], 405);
}

try {
    $pdo = database_connection();
    $branches = branch_store_list($pdo, false);
    pickup_points_json([
        'branches' => array_map(static fn(array $branch): array => [
            'id' => $branch['id'],
            'name' => $branch['name'],
            'address' => $branch['address'],
            'latitude' => $branch['latitude'],
            'longitude' => $branch['longitude'],
        ], $branches),
    ]);
} catch (Throwable) {
    error_log('OmniStock pickup points: request failed.');
    pickup_points_json(['error' => 'No se pudieron cargar las sucursales de recogida.'], 503);
}
