<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';

start_user_session();

function notification_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!isset($_SESSION['user_id'], $_SESSION['role']) || $_SESSION['role'] !== 'cliente') {
    notification_json(['error' => 'Inicia sesión para consultar tus notificaciones.'], 401);
}
$userId = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($userId === false) {
    notification_json(['error' => 'La sesión no es válida.'], 401);
}

try {
    $pdo = database_connection();
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'GET') {
        $query = $pdo->prepare(
            'SELECT id, pedido_id, titulo, mensaje, leida, creado_en
             FROM notificaciones_cliente
             WHERE usuario_id = :user_id
             ORDER BY creado_en DESC, id DESC
             LIMIT 20'
        );
        $query->execute(['user_id' => $userId]);
        $notifications = $query->fetchAll(PDO::FETCH_ASSOC);
        $countQuery = $pdo->prepare(
            'SELECT COUNT(*) FROM notificaciones_cliente
             WHERE usuario_id = :user_id AND leida = 0'
        );
        $countQuery->execute(['user_id' => $userId]);
        notification_json([
            'notifications' => $notifications,
            'unread_count' => (int) $countQuery->fetchColumn(),
        ]);
    }
    if ($method === 'POST') {
        $csrfToken = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!isset($_SESSION['store_csrf']) || !hash_equals((string) $_SESSION['store_csrf'], $csrfToken)) {
            notification_json(['error' => 'La sesión expiró. Actualiza la página.'], 403);
        }
        $pdo->prepare(
            'UPDATE notificaciones_cliente SET leida = 1
             WHERE usuario_id = :user_id'
        )->execute(['user_id' => $userId]);
        notification_json(['unread_count' => 0]);
    }
    header('Allow: GET, POST');
    notification_json(['error' => 'Método no permitido.'], 405);
} catch (Throwable) {
    error_log('OmniStock client notifications: request failed.');
    notification_json(['error' => 'No se pudieron cargar las notificaciones.'], 500);
}
