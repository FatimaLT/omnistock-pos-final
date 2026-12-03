<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/store_operations.php';

function admin_store_operations_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

start_user_session();
if (!isset($_SESSION['user_id'], $_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    admin_store_operations_json(['error' => 'Esta sección está disponible únicamente para administradores.'], 403);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    admin_store_operations_json(['error' => 'Método no permitido.'], 405);
}

try {
    $pdo = database_connection();
    if ($method === 'GET') {
        $orders = $pdo->query(
            "SELECT id, folio, nombre_cliente, pickup_branch_id, pickup_status,
                    metodo_pago, estado_pago, total, creado_en
             FROM pedidos_clientes
             WHERE pickup_branch_id IS NOT NULL
               AND pickup_status IN ('pendiente', 'listo')
             ORDER BY creado_en DESC, id DESC
             LIMIT 100"
        )->fetchAll(PDO::FETCH_ASSOC);
        $reviews = $pdo->query(
            "SELECT review.id, review.pedido_id, review.autor, review.calificacion,
                    review.comentario, review.estado, review.creada_en, order_record.folio
             FROM resenas_tienda AS review
             INNER JOIN pedidos_clientes AS order_record ON order_record.id = review.pedido_id
             ORDER BY CASE review.estado WHEN 'pendiente' THEN 0 ELSE 1 END,
                      review.creada_en DESC, review.id DESC
             LIMIT 100"
        )->fetchAll(PDO::FETCH_ASSOC);
        $metrics = store_operations_metrics($pdo);

        admin_store_operations_json([
            'generated_at' => gmdate('c'),
            'metrics' => $metrics,
            'orders' => array_map(static fn(array $order): array => [
                'id' => (int) $order['id'],
                'folio' => (string) $order['folio'],
                'customer' => (string) $order['nombre_cliente'],
                'branch_id' => (int) $order['pickup_branch_id'],
                'pickup_status' => (string) $order['pickup_status'],
                'payment_method' => (string) $order['metodo_pago'],
                'payment_status' => (string) $order['estado_pago'],
                'total' => (float) $order['total'],
                'created_at' => (string) $order['creado_en'],
            ], $orders),
            'reviews' => array_map(static fn(array $review): array => [
                'id' => (int) $review['id'],
                'order_id' => (int) $review['pedido_id'],
                'folio' => (string) $review['folio'],
                'author' => (string) $review['autor'],
                'rating' => (int) $review['calificacion'],
                'comment' => (string) $review['comentario'],
                'status' => (string) $review['estado'],
                'created_at' => (string) $review['creada_en'],
            ], $reviews),
        ]);
    }

    $csrfToken = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (
        !isset($_SESSION['store_operations_csrf']) ||
        !hash_equals((string) $_SESSION['store_operations_csrf'], $csrfToken)
    ) {
        admin_store_operations_json(['error' => 'La sesión expiró. Actualiza la página e inténtalo nuevamente.'], 403);
    }

    $rawInput = file_get_contents('php://input', false, null, 0, 8193);
    if ($rawInput === false || strlen($rawInput) > 8192) {
        admin_store_operations_json(['error' => 'La solicitud es demasiado grande o no se pudo leer.'], 413);
    }
    $input = json_decode($rawInput, true);
    if (!is_array($input)) {
        admin_store_operations_json(['error' => 'La solicitud no tiene un formato válido.'], 422);
    }

    if (($input['action'] ?? '') === 'mark_ready') {
        $orderId = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($orderId === false) {
            admin_store_operations_json(['error' => 'Indica un pedido válido.'], 422);
        }

        $pdo->beginTransaction();
        $orderQuery = $pdo->prepare(
            'SELECT id, usuario_id, folio, pickup_branch_id, pickup_status
             FROM pedidos_clientes WHERE id = :id FOR UPDATE'
        );
        $orderQuery->execute(['id' => $orderId]);
        $order = $orderQuery->fetch(PDO::FETCH_ASSOC);
        if ($order === false || $order['pickup_branch_id'] === null) {
            $pdo->rollBack();
            admin_store_operations_json(['error' => 'No se encontró un pedido de recogida válido.'], 404);
        }
        if ((string) $order['pickup_status'] === 'recogido') {
            $pdo->rollBack();
            admin_store_operations_json(['error' => 'El pedido ya fue recogido y no puede volver a estado listo.'], 409);
        }
        if ((string) $order['pickup_status'] === 'pendiente') {
            $update = $pdo->prepare(
                "UPDATE pedidos_clientes
                 SET pickup_status = 'listo', notification_sent = 1
                 WHERE id = :id AND pickup_status = 'pendiente'"
            );
            $update->execute(['id' => $orderId]);
            $notification = $pdo->prepare(
                'INSERT INTO notificaciones_cliente (usuario_id, pedido_id, titulo, mensaje)
                 VALUES (:user_id, :order_id, :title, :message)'
            );
            $notification->execute([
                'user_id' => (int) $order['usuario_id'],
                'order_id' => $orderId,
                'title' => 'Pedido listo para recoger',
                'message' => 'El pedido ' . (string) $order['folio'] . ' ya está listo en la sucursal seleccionada.',
            ]);
        }
        $pdo->commit();
        admin_store_operations_json(['success' => true, 'pickup_status' => 'listo']);
    }

    if (($input['action'] ?? '') === 'moderate_review') {
        $reviewId = filter_var($input['review_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $status = is_string($input['status'] ?? null) ? $input['status'] : '';
        if ($reviewId === false || !in_array($status, ['publicada', 'rechazada'], true)) {
            admin_store_operations_json(['error' => 'La revisión solicitada no es válida.'], 422);
        }

        $pdo->beginTransaction();
        $reviewQuery = $pdo->prepare('SELECT estado FROM resenas_tienda WHERE id = :id FOR UPDATE');
        $reviewQuery->execute(['id' => $reviewId]);
        $currentStatus = $reviewQuery->fetchColumn();
        if ($currentStatus === false) {
            $pdo->rollBack();
            admin_store_operations_json(['error' => 'No se encontró la reseña.'], 404);
        }
        if ($currentStatus !== $status) {
            if ($currentStatus !== 'pendiente') {
                $pdo->rollBack();
                admin_store_operations_json(['error' => 'Solo se pueden moderar reseñas pendientes.'], 409);
            }
            $update = $pdo->prepare(
                'UPDATE resenas_tienda SET estado = :status
                 WHERE id = :id AND estado = \'pendiente\''
            );
            $update->execute(['status' => $status, 'id' => $reviewId]);
        }
        $pdo->commit();
        admin_store_operations_json(['success' => true, 'status' => $status]);
    }

    admin_store_operations_json(['error' => 'La acción solicitada no es válida.'], 422);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('OmniStock admin store operations: ' . $exception->getMessage());
    admin_store_operations_json(['error' => 'No se pudo completar la operación de tienda. Inténtalo nuevamente.'], 500);
}
