<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/store_operations.php';
require_once __DIR__ . '/../config/product_catalog.php';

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
            "SELECT id, folio, nombre_cliente, estado, pickup_branch_id, pickup_status,
                    metodo_pago, estado_pago, total, creado_en
             FROM pedidos_clientes
             WHERE estado <> 'cancelado'
               AND (estado = 'pendiente' OR estado_pago = 'en_verificacion')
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
                'branch_id' => $order['pickup_branch_id'] === null ? null : (int) $order['pickup_branch_id'],
                'status' => (string) $order['estado'],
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
            'SELECT id, usuario_id, folio, estado, pickup_branch_id, pickup_status
             FROM pedidos_clientes WHERE id = :id FOR UPDATE'
        );
        $orderQuery->execute(['id' => $orderId]);
        $order = $orderQuery->fetch(PDO::FETCH_ASSOC);
        if ($order === false || $order['pickup_branch_id'] === null) {
            $pdo->rollBack();
            admin_store_operations_json(['error' => 'No se encontró un pedido de recogida válido.'], 404);
        }
        if ((string) $order['estado'] === 'cancelado' || (string) $order['pickup_status'] === 'recogido') {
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

    if (in_array($input['action'] ?? '', ['collect_delivery', 'collect_pickup', 'deliver_paid', 'verify_transfer', 'reject_transfer', 'cancel_order'], true)) {
        $action = $input['action'];
        $orderId = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if ($orderId === false || mb_strlen($reason, 'UTF-8') > 500 || ($action === 'reject_transfer' && $reason === '')) {
            admin_store_operations_json(['error' => 'Indica un pedido válido y el motivo cuando sea necesario.'], 422);
        }
        $pdo->beginTransaction();
        $query = $pdo->prepare(
            'SELECT id, estado, estado_pago, metodo_pago, pickup_branch_id, pickup_status
             FROM pedidos_clientes WHERE id = :id FOR UPDATE'
        );
        $query->execute(['id' => $orderId]);
        $order = $query->fetch(PDO::FETCH_ASSOC);
        if ($order === false) {
            $pdo->rollBack();
            admin_store_operations_json(['error' => 'No se encontró el pedido.'], 404);
        }
        $status = (string) $order['estado'];
        $payment = (string) $order['estado_pago'];
        $method = (string) $order['metodo_pago'];
        $pickup = $order['pickup_branch_id'] !== null;
        $alreadyDone = ($action === 'collect_delivery' && !$pickup && $status === 'entregado' && $payment === 'pagado')
            || ($action === 'collect_pickup' && $pickup && $order['pickup_status'] === 'recogido' && $payment === 'pagado')
            || ($action === 'deliver_paid' && !$pickup && $status === 'entregado' && $payment === 'pagado')
            || ($action === 'verify_transfer' && $method === 'transferencia' && $payment === 'pagado')
            || ($action === 'reject_transfer' && $method === 'transferencia' && $payment === 'fallido')
            || ($action === 'cancel_order' && $status === 'cancelado');
        if ($alreadyDone) {
            $pdo->commit();
            admin_store_operations_json(['success' => true]);
        }
        $valid = $status !== 'cancelado' && match ($action) {
            'collect_delivery' => !$pickup && $status === 'pendiente' && $method === 'efectivo' && $payment === 'pendiente',
            'collect_pickup' => $pickup && $status === 'pendiente' && $method === 'efectivo' && $payment === 'pendiente',
            'deliver_paid' => !$pickup && $status === 'pendiente' && $payment === 'pagado',
            'verify_transfer', 'reject_transfer' => $method === 'transferencia' && $payment === 'en_verificacion',
            'cancel_order' => $status === 'pendiente' && $payment !== 'pagado' && (!$pickup || $order['pickup_status'] !== 'recogido'),
        };
        if (!$valid) {
            $pdo->rollBack();
            admin_store_operations_json(['error' => 'La transición no está permitida para este pedido.'], 409);
        }
        $newPayment = in_array($action, ['collect_delivery', 'collect_pickup', 'verify_transfer', 'deliver_paid'], true) ? 'pagado' : 'fallido';
        $newStatus = in_array($action, ['collect_delivery', 'collect_pickup', 'deliver_paid'], true) ? 'entregado' : ($action === 'cancel_order' ? 'cancelado' : $status);
        $newPickup = $action === 'collect_pickup' ? 'recogido' : (string) $order['pickup_status'];
        if ($action === 'cancel_order') {
            $map = product_catalog_map(product_catalog_columns($pdo));
            if (!isset($map['id'], $map['stock'])) {
                throw new RuntimeException('El catálogo no permite devolver existencias.');
            }
            $details = $pdo->prepare('SELECT producto_id, cantidad FROM pedido_detalle WHERE pedido_id = :id ORDER BY producto_id');
            $details->execute(['id' => $orderId]);
            $stock = product_catalog_identifier($map['stock']);
            $id = product_catalog_identifier($map['id']);
            $restore = $pdo->prepare("UPDATE productos SET $stock = CASE WHEN $stock IS NULL THEN NULL ELSE $stock + :quantity END WHERE $id = :id");
            foreach ($details->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $restore->execute(['quantity' => (int) $item['cantidad'], 'id' => $item['producto_id']]);
                if ($restore->rowCount() !== 1) {
                    $exists = $pdo->prepare("SELECT 1 FROM productos WHERE $id = :id AND $stock IS NULL");
                    $exists->execute(['id' => $item['producto_id']]);
                    if ($exists->fetchColumn() === false) {
                        throw new RuntimeException('No se pudo devolver el inventario del pedido cancelado.');
                    }
                }
            }
        }
        $update = $pdo->prepare(
            "UPDATE pedidos_clientes SET estado = :status, estado_pago = :payment,
             pickup_status = :pickup, picked_up_at = CASE WHEN :collect = 1 THEN COALESCE(picked_up_at, CURRENT_TIMESTAMP) ELSE picked_up_at END,
             pagado_en = CASE WHEN :paid = 1 THEN CURRENT_TIMESTAMP ELSE pagado_en END WHERE id = :id"
        );
        $update->execute([
            'status' => $newStatus, 'payment' => $newPayment, 'pickup' => $newPickup,
            'collect' => $action === 'collect_pickup' ? 1 : 0, 'paid' => $newPayment === 'pagado' && $payment !== 'pagado' ? 1 : 0, 'id' => $orderId,
        ]);
        $event = $pdo->prepare(
            'INSERT INTO pedido_pagos_eventos (pedido_id, estado_anterior, estado_nuevo, metodo_pago, actor_user_id, motivo)
             VALUES (:id, :old, :new, :method, :actor, :reason)'
        );
        if ($payment !== $newPayment || in_array($action, ['cancel_order', 'deliver_paid'], true)) {
            $event->execute([
                'id' => $orderId, 'old' => $payment, 'new' => $newPayment, 'method' => $method,
                'actor' => (int) $_SESSION['user_id'], 'reason' => $reason !== '' ? $reason : $action,
            ]);
        }
        $pdo->commit();
        admin_store_operations_json(['success' => true, 'payment_status' => $newPayment, 'status' => $newStatus]);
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
