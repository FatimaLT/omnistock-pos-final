<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/product_catalog.php';
require_once __DIR__ . '/../config/client_orders.php';
require_once __DIR__ . '/../config/branch_store.php';
require_once __DIR__ . '/../config/payment.php';
require_once __DIR__ . '/../config/promotions.php';

start_user_session();

function client_orders_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function client_orders_reject(string $message, int $status): never
{
    client_order_log_failure($status === 429 ? 'rate_limited' : 'request_rejected');
    client_orders_json(['error' => $message], $status);
}

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    client_orders_reject('Inicia sesión para continuar.', 401);
}
if ($_SESSION['role'] !== 'cliente') {
    client_orders_reject('Solo una cuenta cliente puede realizar pedidos.', 403);
}

$userId = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($userId === false) {
    client_orders_reject('La sesión no es válida. Inicia sesión nuevamente.', 401);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    client_orders_reject('Método no permitido.', 405);
}

try {
    $pdo = database_connection();
} catch (Throwable) {
    client_order_log_failure('database_unavailable');
    client_orders_json(['error' => 'No se pudo conectar con el servicio de pedidos. Inténtalo nuevamente.'], 503);
}

if ($method === 'GET') {
    try {
        if (($_GET['action'] ?? '') === 'transfer_details') {
            $details = transfer_payment_details();
            if (
                $details['bank'] === '' ||
                !transfer_clabe_is_valid($details['clabe']) ||
                $details['holder'] === ''
            ) {
                client_orders_json([
                    'error' => 'La transferencia no está configurada. Elige efectivo o tarjeta demo.',
                ], 503);
            }

            $reference = (string) ($_SESSION['store_transfer_reference'] ?? '');
            if ($reference === '') {
                for ($attempt = 0; $attempt < 5; $attempt++) {
                    $candidate = 'WEB-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
                    $exists = $pdo->prepare(
                        'SELECT 1 FROM pedidos_clientes WHERE referencia_pago = :reference LIMIT 1'
                    );
                    $exists->execute(['reference' => $candidate]);
                    if ($exists->fetchColumn() === false) {
                        $reference = $candidate;
                        $_SESSION['store_transfer_reference'] = $reference;
                        break;
                    }
                }
            }
            if ($reference === '') {
                client_order_log_failure('transfer_reference_unavailable');
                client_orders_json(['error' => 'No se pudo generar la referencia. Inténtalo nuevamente.'], 503);
            }

            client_orders_json([
                'transfer' => [
                    'bank' => $details['bank'],
                    'clabe' => $details['clabe'],
                    'holder' => $details['holder'],
                    'concept' => $details['concept'] !== '' ? $details['concept'] : 'Pedido en línea OmniStock',
                    'reference' => $reference,
                ],
            ]);
        }

        $ordersQuery = $pdo->prepare(
            'SELECT id, folio, estado, subtotal, iva, total, nombre_cliente, correo, telefono, direccion,
                    pickup_branch_id, pickup_code, pickup_status, picked_up_at, notification_sent,
                    survey_completed, creado_en, metodo_pago, estado_pago, referencia_pago, pagado_en
             FROM pedidos_clientes
             WHERE usuario_id = :user_id
             ORDER BY creado_en DESC, id DESC'
        );
        $ordersQuery->execute(['user_id' => $userId]);
        $orders = $ordersQuery->fetchAll(PDO::FETCH_ASSOC);

        if ($orders === []) {
            client_orders_json(['orders' => []]);
        }

        $orderIds = array_map(static fn(array $order): int => (int) $order['id'], $orders);
        $placeholders = [];
        $parameters = [];
        foreach ($orderIds as $index => $orderId) {
            $placeholder = ':order_' . $index;
            $placeholders[] = $placeholder;
            $parameters[$placeholder] = $orderId;
        }

        $detailsQuery = $pdo->prepare(
            'SELECT pedido_id, producto_id, nombre_producto, precio_unitario, cantidad, subtotal
             FROM pedido_detalle
             WHERE pedido_id IN (' . implode(', ', $placeholders) . ')
             ORDER BY id'
        );
        $detailsQuery->execute($parameters);
        $itemsByOrder = [];
        foreach ($detailsQuery->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $itemsByOrder[(int) $item['pedido_id']][] = [
                'id' => (string) $item['producto_id'],
                'name' => (string) $item['nombre_producto'],
                'unit_price' => (float) $item['precio_unitario'],
                'quantity' => (int) $item['cantidad'],
                'subtotal' => (float) $item['subtotal'],
            ];
        }

        foreach ($orders as &$order) {
            $orderId = (int) $order['id'];
            $pickup = null;
            $pickupBranchId = $order['pickup_branch_id'] !== null ? (int) $order['pickup_branch_id'] : null;
            if ($pickupBranchId !== null) {
                try {
                    $pickupBranch = branch_store_find($pdo, $pickupBranchId);
                    $pickup = [
                        'branch_id' => $pickupBranchId,
                        'branch_name' => $pickupBranch['name'],
                        'branch_address' => $pickupBranch['address'],
                        'latitude' => $pickupBranch['latitude'],
                        'longitude' => $pickupBranch['longitude'],
                        'code' => (string) $order['pickup_code'],
                        'status' => (string) $order['pickup_status'],
                        'picked_up_at' => $order['picked_up_at'] !== null ? (string) $order['picked_up_at'] : null,
                        'notification_sent' => (bool) $order['notification_sent'],
                        'survey_completed' => (bool) $order['survey_completed'],
                    ];
                } catch (Throwable) {
                    $pickup = null;
                }
            }
            $order = [
                'id' => $orderId,
                'folio' => (string) $order['folio'],
                'status' => (string) $order['estado'],
                'subtotal' => (float) $order['subtotal'],
                'tax' => (float) $order['iva'],
                'total' => (float) $order['total'],
                'customer' => [
                    'name' => (string) $order['nombre_cliente'],
                    'email' => (string) $order['correo'],
                    'phone' => (string) $order['telefono'],
                    'address' => (string) $order['direccion'],
                ],
                'created_at' => (string) $order['creado_en'],
                'payment' => [
                    'method' => (string) $order['metodo_pago'],
                    'status' => (string) $order['estado_pago'],
                    'reference' => $order['referencia_pago'] !== null ? (string) $order['referencia_pago'] : null,
                    'paid_at' => $order['pagado_en'] !== null ? (string) $order['pagado_en'] : null,
                ],
                'items' => $itemsByOrder[$orderId] ?? [],
                'pickup' => $pickup,
            ];
        }
        unset($order);

        client_orders_json(['orders' => $orders]);
    } catch (Throwable) {
        client_order_log_failure('transaction_failed');
        client_orders_json(['error' => 'No se pudo cargar el historial. Inténtalo nuevamente.'], 500);
    }
}

$contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? null, FILTER_VALIDATE_INT);
if ($contentLength !== false && $contentLength !== null && $contentLength > 65536) {
    client_orders_reject('La solicitud es demasiado grande.', 413);
}
$rawInput = file_get_contents('php://input', false, null, 0, 65537);
if ($rawInput === false || strlen($rawInput) > 65536) {
    client_orders_reject('La solicitud es demasiado grande o no se pudo leer.', 413);
}
$input = json_decode($rawInput, true);
if (!is_array($input)) {
    client_orders_reject('La solicitud no tiene un formato válido.', 422);
}

$csrfToken = (string) ($input['csrf_token'] ?? '');
$orderToken = (string) ($input['order_token'] ?? '');
if (
    !isset($_SESSION['store_csrf'], $_SESSION['store_order_token']) ||
    $csrfToken === '' ||
    $orderToken === '' ||
    !hash_equals((string) $_SESSION['store_csrf'], $csrfToken)
) {
    client_orders_reject('La sesión del formulario venció. Actualiza la página e inténtalo nuevamente.', 403);
}
if (!hash_equals((string) $_SESSION['store_order_token'], $orderToken)) {
    client_orders_reject('Este pedido ya se procesó o el formulario venció. Actualiza la página para continuar.', 409);
}

if (($input['action'] ?? '') === 'submit_survey') {
    $orderId = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $rating = filter_var($input['rating'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
    $foundValue = $input['found'] ?? '';
    $pricesValue = $input['prices'] ?? '';
    $commentValue = $input['comment'] ?? '';
    $waitTimeValue = $input['wait_time'] ?? '';
    $productConditionValue = $input['product_condition'] ?? '';
    $surveyDataTypesValid = is_string($foundValue) && is_string($pricesValue) &&
        is_string($commentValue) && is_string($waitTimeValue) && is_string($productConditionValue);
    $found = is_string($foundValue) ? $foundValue : '';
    $prices = is_string($pricesValue) ? $pricesValue : '';
    $comment = is_string($commentValue) ? trim($commentValue) : '';
    $waitTime = is_string($waitTimeValue) ? $waitTimeValue : '';
    $productCondition = is_string($productConditionValue) ? $productConditionValue : '';
    $recommendation = $input['recommendation'] ?? null;
    $tags = $input['tags'] ?? [];
    $recommendation = $recommendation === '' || $recommendation === null
        ? null
        : filter_var($recommendation, FILTER_VALIDATE_INT);
    $allowedTags = ['rapidez', 'atencion', 'disponibilidad', 'precio', 'calidad'];
    $tagsValid = is_array($tags);
    if (!is_array($tags)) {
        $tags = [];
    } else {
        foreach ($tags as $tag) {
            if (!is_string($tag) || !in_array($tag, $allowedTags, true)) {
                $tagsValid = false;
                break;
            }
        }
        $tags = array_values(array_unique($tags));
    }
    if (
        $orderId === false ||
        $rating === false ||
        !$surveyDataTypesValid ||
        !in_array($found, ['si', 'parcial', 'no'], true) ||
        !in_array($prices, ['excelentes', 'buenos', 'altos'], true) ||
        ($waitTime !== '' && !in_array($waitTime, ['rapido', 'adecuado', 'lento'], true)) ||
        ($productCondition !== '' && !in_array($productCondition, ['excelente', 'aceptable', 'danada'], true)) ||
        ($recommendation !== null && ($recommendation === false || $recommendation < 0 || $recommendation > 10)) ||
        !$tagsValid || count($tags) > count($allowedTags) ||
        mb_strlen($comment, 'UTF-8') > 300
    ) {
        client_orders_reject('La opinión no tiene un formato válido.', 422);
    }
    try {
        $pdo->beginTransaction();
        $surveyQuery = $pdo->prepare(
            'SELECT pickup_status, survey_completed
             FROM pedidos_clientes
             WHERE id = :order_id AND usuario_id = :user_id
             FOR UPDATE'
        );
        $surveyQuery->execute(['order_id' => $orderId, 'user_id' => $userId]);
        $survey = $surveyQuery->fetch(PDO::FETCH_ASSOC);
        if ($survey === false) {
            $pdo->rollBack();
            client_orders_reject('El pedido no pertenece a esta cuenta.', 404);
        }
        if ((string) $survey['pickup_status'] !== 'recogido') {
            $pdo->rollBack();
            client_orders_reject('La encuesta estará disponible después de confirmar la recogida.', 409);
        }
        if ((int) $survey['survey_completed'] === 1) {
            $pdo->commit();
            client_orders_json(['message' => 'Gracias por tu opinión.', 'survey_completed' => true]);
        }
        $saveSurvey = $pdo->prepare(
            'INSERT INTO encuestas_pedido
                (pedido_id, usuario_id, productos_encontrados, opinion_precios, calificacion, comentario,
                 tiempo_espera, condicion_productos, recomendaria, motivos)
             VALUES
                (:order_id, :user_id, :found, :prices, :rating, :comment,
                 :wait_time, :product_condition, :recommendation, :tags)'
        );
        $saveSurvey->execute([
            'order_id' => $orderId,
            'user_id' => $userId,
            'found' => $found,
            'prices' => $prices,
            'rating' => $rating,
            'comment' => $comment,
            'wait_time' => $waitTime !== '' ? $waitTime : null,
            'product_condition' => $productCondition !== '' ? $productCondition : null,
            'recommendation' => $recommendation,
            'tags' => json_encode($tags, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        if (mb_strlen($comment, 'UTF-8') >= 10) {
            $saveReview = $pdo->prepare(
                'INSERT INTO resenas_tienda
                    (pedido_id, usuario_id, calificacion, comentario)
                 VALUES
                    (:order_id, :user_id, :rating, :comment)'
            );
            $saveReview->execute([
                'order_id' => $orderId,
                'user_id' => $userId,
                'rating' => $rating,
                'comment' => $comment,
            ]);
        }
        $updateSurvey = $pdo->prepare(
            'UPDATE pedidos_clientes SET survey_completed = 1
             WHERE id = :order_id AND usuario_id = :user_id'
        );
        $updateSurvey->execute(['order_id' => $orderId, 'user_id' => $userId]);
        $pdo->commit();
        client_orders_json(['message' => 'Gracias por tu opinión.', 'survey_completed' => true]);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        client_order_log_failure('survey_submission_failed');
        client_orders_json(['error' => 'No se pudo guardar tu opinión. Inténtalo nuevamente.'], 500);
    }
}

if (($input['action'] ?? '') === 'confirm_pickup') {
    $orderId = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $pickupCode = strtoupper(trim((string) ($input['pickup_code'] ?? '')));
    if ($orderId === false) {
        client_orders_reject('No se pudo identificar el pedido.', 422);
    }
    try {
        $pdo->beginTransaction();
        $orderQuery = $pdo->prepare(
            'SELECT id, folio, estado, pickup_code, pickup_status, survey_completed
             FROM pedidos_clientes
             WHERE id = :order_id AND usuario_id = :user_id
             FOR UPDATE'
        );
        $orderQuery->execute(['order_id' => $orderId, 'user_id' => $userId]);
        $order = $orderQuery->fetch(PDO::FETCH_ASSOC);
        if ($order === false) {
            $pdo->rollBack();
            client_orders_reject('El pedido no pertenece a esta cuenta.', 404);
        }
        if ($order['estado'] === 'cancelado') {
            $pdo->rollBack();
            client_orders_reject('Un pedido cancelado no se puede recoger.', 409);
        }
        if ($pickupCode === '' || !hash_equals(strtoupper((string) $order['pickup_code']), $pickupCode)) {
            $pdo->rollBack();
            client_orders_reject('El código de recogida no es válido.', 422);
        }
        if ((string) $order['pickup_status'] !== 'recogido') {
            $update = $pdo->prepare(
                'UPDATE pedidos_clientes
                 SET pickup_status = \'recogido\', picked_up_at = CURRENT_TIMESTAMP,
                     notification_sent = 1
                 WHERE id = :order_id AND usuario_id = :user_id'
            );
            $update->execute(['order_id' => $orderId, 'user_id' => $userId]);
            $notification = $pdo->prepare(
                'INSERT INTO notificaciones_cliente
                    (usuario_id, pedido_id, titulo, mensaje)
                 VALUES (:user_id, :order_id, :title, :message)'
            );
            $notification->execute([
                'user_id' => $userId,
                'order_id' => $orderId,
                'title' => 'Recogida confirmada',
                'message' => 'El pedido ' . (string) $order['folio'] . ' fue recogido correctamente.',
            ]);
        }
        $pdo->commit();
        client_orders_json([
            'message' => 'Recogida confirmada.',
            'pickup_status' => 'recogido',
            'survey_completed' => (bool) $order['survey_completed'],
            'survey_sale_id' => (int) $order['id'],
        ]);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        client_order_log_failure('pickup_confirmation_failed');
        client_orders_json(['error' => 'No se pudo confirmar la recogida. Inténtalo nuevamente.'], 500);
    }
}

try {
    $contact = client_order_validate_contact($input);
    $items = client_order_validate_items($input['items'] ?? null);
    $paymentMethod = client_order_payment_method($input['payment_method'] ?? null);

    $paymentReference = null;
    if ($paymentMethod === 'tarjeta') {
        if (($input['demo_card_authorized'] ?? false) !== true) {
            throw new InvalidArgumentException('Valida el PIN demo de 4 dígitos en el formulario de pago.');
        }
    } elseif ($paymentMethod === 'transferencia') {
        $details = transfer_payment_details();
        if (
            $details['bank'] === '' ||
            !transfer_clabe_is_valid($details['clabe']) ||
            $details['holder'] === ''
        ) {
            throw new InvalidArgumentException('La transferencia no está configurada. Elige efectivo o tarjeta demo.');
        }
        $submittedReference = $input['transfer_reference'] ?? null;
        $sessionReference = (string) ($_SESSION['store_transfer_reference'] ?? '');
        if (
            !is_string($submittedReference) ||
            $sessionReference === '' ||
            !hash_equals($sessionReference, $submittedReference)
        ) {
            throw new InvalidArgumentException('Actualiza los datos de transferencia para obtener una referencia válida.');
        }
        $paymentReference = $sessionReference;
    }

    $paymentStatus = client_order_payment_status($paymentMethod);
    $deliveryType = strtolower(trim((string) ($input['delivery_type'] ?? 'pickup')));
    if (!in_array($deliveryType, ['pickup', 'domicilio'], true)) {
        throw new InvalidArgumentException('Selecciona recogida en sucursal o entrega a domicilio.');
    }
    if ($deliveryType === 'pickup' && $paymentMethod !== 'efectivo') {
        throw new InvalidArgumentException('Para recoger en sucursal, el pago queda pendiente en caja.');
    }
    $pickupBranchId = null;
    $pickupBranch = null;
    if ($deliveryType === 'pickup') {
        $pickupBranchId = filter_var($input['pickup_branch_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($pickupBranchId === false) {
            throw new InvalidArgumentException('Selecciona una sucursal activa para recoger tu pedido.');
        }
        try {
            $pickupBranch = branch_store_find($pdo, (int) $pickupBranchId);
        } catch (OutOfBoundsException) {
            throw new InvalidArgumentException('La sucursal seleccionada ya no está disponible.');
        }
        if (!(bool) $pickupBranch['active']) {
            throw new InvalidArgumentException('La sucursal seleccionada no está activa.');
        }
    }
} catch (InvalidArgumentException $exception) {
    client_orders_reject($exception->getMessage(), 422);
}

try {
    $columns = product_catalog_columns($pdo);
    $productMap = product_catalog_map($columns);
    if (!isset($productMap['id'], $productMap['name'], $productMap['price'], $productMap['stock'])) {
        throw new RuntimeException('El catálogo no tiene las columnas necesarias para pedidos.');
    }

    $pdo->beginTransaction();

    $promotionalPrices = promotion_product_prices($pdo, true);
    $expectedPrices = [];
    foreach ($input['items'] as $submittedItem) {
        if (array_key_exists('expected_price_cents', $submittedItem)) {
            $expected = $submittedItem['expected_price_cents'];
            $key = (string) $submittedItem['id'];
            if (!is_int($expected) || $expected < 0 || (isset($expectedPrices[$key]) && $expectedPrices[$key] !== $expected)) {
                throw new InvalidArgumentException('El precio del carrito no es válido. Actualiza el carrito.');
            }
            $expectedPrices[$key] = $expected;
        }
    }

    $userLock = $pdo->prepare('SELECT id FROM usuarios WHERE id = :user_id FOR UPDATE');
    $userLock->execute(['user_id' => $userId]);
    if ($userLock->fetchColumn() === false) {
        $pdo->rollBack();
        client_orders_reject('La cuenta ya no está disponible. Inicia sesión nuevamente.', 401);
    }

    $dailyLimit = $pdo->prepare(
        'SELECT COUNT(*) FROM pedidos_clientes
         WHERE usuario_id = :user_id AND creado_en >= CURRENT_DATE()'
    );
    $dailyLimit->execute(['user_id' => $userId]);
    if ((int) $dailyLimit->fetchColumn() >= 20) {
        $pdo->rollBack();
        client_orders_reject('Alcanzaste el máximo de 20 pedidos por día.', 429);
    }

    $cooldown = $pdo->prepare(
        'SELECT COUNT(*) FROM pedidos_clientes
         WHERE usuario_id = :user_id AND creado_en >= DATE_SUB(NOW(), INTERVAL 30 SECOND)'
    );
    $cooldown->execute(['user_id' => $userId]);
    if ((int) $cooldown->fetchColumn() > 0) {
        $pdo->rollBack();
        client_orders_reject('Espera 30 segundos antes de realizar otro pedido.', 429);
    }

    $idColumn = product_catalog_identifier($productMap['id']);
    $nameColumn = product_catalog_identifier($productMap['name']);
    $priceColumn = product_catalog_identifier($productMap['price']);
    $stockColumn = product_catalog_identifier($productMap['stock']);
    $selectProduct = $pdo->prepare(
        'SELECT ' . $idColumn . ' AS product_id, ' . $nameColumn . ' AS product_name, ' .
        $priceColumn . ' AS product_price, ' . $stockColumn . ' AS product_stock
         FROM `productos`
         WHERE ' . $idColumn . ' = :product_id
         FOR UPDATE'
    );
    $updateStock = $pdo->prepare(
        'UPDATE `productos`
         SET ' . $stockColumn . ' = ' . $stockColumn . ' - :quantity
         WHERE ' . $idColumn . ' = :product_id AND ' . $stockColumn . ' >= :minimum_stock'
    );

    $lineItems = [];
    $subtotalCents = 0;
    foreach ($items as $productId => $quantity) {
        $selectProduct->execute(['product_id' => $productId]);
        $product = $selectProduct->fetch(PDO::FETCH_ASSOC);
        if ($product === false) {
            throw new InvalidArgumentException('Uno de los productos ya no está disponible.');
        }

        $productName = trim((string) $product['product_name']);
        if ($productName === '') {
            throw new RuntimeException('El catálogo contiene un producto sin nombre.');
        }

        $stock = $product['product_stock'];
        if ($stock !== null && (!is_numeric($stock) || (float) $stock < $quantity)) {
            throw new DomainException('Sin stock suficiente para ' . $productName . '.');
        }

        $unitPriceCents = client_order_price_cents($product['product_price']);
        $offer = $promotionalPrices[(string) $product['product_id']] ?? null;
        if ($offer !== null) {
            if ($offer['original_price_cents'] !== $unitPriceCents) {
                throw new DomainException('El precio cambió. Actualiza el carrito antes de continuar.');
            }
            $unitPriceCents = $offer['price_cents'];
        }
        if (isset($expectedPrices[(string) $product['product_id']]) && $expectedPrices[(string) $product['product_id']] !== $unitPriceCents) {
            throw new DomainException('Una oferta o precio cambió. Actualiza el carrito antes de continuar.');
        }
        $lineSubtotalCents = $unitPriceCents * $quantity;
        if ($lineSubtotalCents > 999999999999 || $subtotalCents > 999999999999 - $lineSubtotalCents) {
            throw new InvalidArgumentException('El importe del pedido excede el límite permitido.');
        }
        $subtotalCents += $lineSubtotalCents;
        $lineItems[] = [
            'id' => (string) $product['product_id'],
            'name' => $productName,
            'unit_price_cents' => $unitPriceCents,
            'quantity' => $quantity,
            'subtotal_cents' => $lineSubtotalCents,
            'stock_unlimited' => $stock === null,
        ];
    }

    $totals = client_order_totals($subtotalCents);
    if ($totals['total_cents'] > 999999999999) {
        throw new InvalidArgumentException('El importe del pedido excede el límite permitido.');
    }
    if ($totals['total_cents'] === 0) {
        $paymentStatus = 'pagado';
    }

    $updatedStock = [];
    foreach ($lineItems as $item) {
        if ($item['stock_unlimited']) {
            $updatedStock[] = ['id' => $item['id'], 'stock' => null];
            continue;
        }
        $updateStock->execute([
            'quantity' => $item['quantity'],
            'product_id' => $item['id'],
            'minimum_stock' => $item['quantity'],
        ]);
        if ($updateStock->rowCount() !== 1) {
            throw new DomainException('Sin stock suficiente para ' . $item['name'] . '.');
        }

        $selectProduct->execute(['product_id' => $item['id']]);
        $updated = $selectProduct->fetch(PDO::FETCH_ASSOC);
        if ($updated === false) {
            throw new RuntimeException('No se pudo verificar el inventario actualizado.');
        }
        $updatedStock[] = [
            'id' => (string) $updated['product_id'],
            'stock' => (float) $updated['product_stock'],
        ];
    }

    $insertOrder = $pdo->prepare(
        'INSERT INTO pedidos_clientes
            (usuario_id, folio, estado, subtotal, iva, total, nombre_cliente, correo, telefono, direccion,
             pickup_branch_id, pickup_code, pickup_status, picked_up_at, notification_sent, survey_completed, creado_en,
             metodo_pago, estado_pago, referencia_pago, pagado_en)
         VALUES
            (:user_id, :folio, :status, :subtotal, :tax, :total, :name, :email, :phone, :address,
             :pickup_branch_id, :pickup_code, :pickup_status, NULL, 0, 0, :created_at,
             :payment_method, :payment_status, :payment_reference, :paid_at)'
    );
    $orderId = false;
    $folio = '';
    $createdAt = (string) $pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
    $folioDate = str_replace('-', '', substr($createdAt, 0, 10));
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $folio = 'WEB-' . $folioDate . '-' . strtoupper(bin2hex(random_bytes(3)));
        $pickupCode = $deliveryType === 'pickup'
            ? strtoupper(substr(bin2hex(random_bytes(4)), 0, 8))
            : null;
        try {
            $insertOrder->execute([
                'user_id' => $userId,
                'folio' => $folio,
                'status' => 'pendiente',
                'subtotal' => client_order_money($totals['subtotal_cents']),
                'tax' => client_order_money($totals['tax_cents']),
                'total' => client_order_money($totals['total_cents']),
                'name' => $contact['name'],
                'email' => $contact['email'],
                'phone' => $contact['phone'],
                'address' => $contact['address'],
                'pickup_branch_id' => $pickupBranchId,
                'pickup_code' => $pickupCode,
                'pickup_status' => $deliveryType === 'pickup' ? 'pendiente' : 'recogido',
                'created_at' => $createdAt,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'payment_reference' => $paymentReference,
                'paid_at' => $paymentStatus === 'pagado' ? $createdAt : null,
            ]);
            $orderId = (int) $pdo->lastInsertId();
            break;
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) !== 1062 || $attempt === 2) {
                throw $exception;
            }
        }
    }
    if ($orderId === false) {
        throw new RuntimeException('No se pudo asignar un folio al pedido.');
    }

    $paymentEvent = $pdo->prepare(
        'INSERT INTO pedido_pagos_eventos (pedido_id, estado_anterior, estado_nuevo, metodo_pago, actor_user_id, motivo)
         VALUES (:order_id, :previous, :next, :method, :actor, :reason)'
    );
    $paymentEvent->execute([
        'order_id' => $orderId,
        'previous' => 'creado',
        'next' => $paymentStatus,
        'method' => $paymentMethod,
        'actor' => $userId,
        'reason' => $totals['total_cents'] === 0 ? 'Sin cargo' : 'Creación del pedido',
    ]);

    $insertDetail = $pdo->prepare(
        'INSERT INTO pedido_detalle
            (pedido_id, producto_id, nombre_producto, precio_unitario, cantidad, subtotal)
         VALUES
            (:order_id, :product_id, :name, :unit_price, :quantity, :subtotal)'
    );
    foreach ($lineItems as $item) {
        $insertDetail->execute([
            'order_id' => $orderId,
            'product_id' => $item['id'],
            'name' => $item['name'],
            'unit_price' => client_order_money($item['unit_price_cents']),
            'quantity' => $item['quantity'],
            'subtotal' => client_order_money($item['subtotal_cents']),
        ]);
    }

    $nextOrderToken = bin2hex(random_bytes(32));

    $pdo->commit();
    $_SESSION['store_order_token'] = $nextOrderToken;
    unset($_SESSION['store_transfer_reference']);
    unset($_SESSION['client_offer_cache']);

    client_orders_json([
        'message' => 'Pedido confirmado.',
        'order' => [
            'id' => $orderId,
            'folio' => $folio,
            'status' => 'pendiente',
            'subtotal' => $totals['subtotal_cents'] / 100,
            'tax' => $totals['tax_cents'] / 100,
            'tax_rate' => 16,
            'total' => $totals['total_cents'] / 100,
            'created_at' => $createdAt,
            'delivery_type' => $deliveryType,
            'delivery_address' => $deliveryType === 'domicilio' ? $contact['address'] : null,
            'payment_method' => $paymentMethod,
            'payment_status' => $paymentStatus,
            'payment_reference' => $paymentReference,
            'paid_at' => $paymentStatus === 'pagado' ? $createdAt : null,
            'items' => array_map(
                static fn(array $item): array => [
                    'id' => $item['id'],
                    'name' => $item['name'],
                    'unit_price' => $item['unit_price_cents'] / 100,
                    'quantity' => $item['quantity'],
                    'subtotal' => $item['subtotal_cents'] / 100,
                ],
                $lineItems
            ),
            'updated_stock' => $updatedStock,
            'pickup' => $deliveryType === 'pickup' ? [
                'branch_id' => $pickupBranchId,
                'branch_name' => $pickupBranch['name'],
                'branch_address' => $pickupBranch['address'],
                'latitude' => $pickupBranch['latitude'],
                'longitude' => $pickupBranch['longitude'],
                'code' => $pickupCode,
                'status' => 'pendiente',
            ] : null,
        ],
        'order_token' => $nextOrderToken,
    ]);
} catch (InvalidArgumentException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    client_orders_reject($exception->getMessage(), 422);
} catch (DomainException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    client_orders_reject($exception->getMessage(), 409);
} catch (Throwable) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    client_order_log_failure('transaction_failed');
    client_orders_json(['error' => 'No se pudo completar el pedido. No se realizaron cambios; inténtalo nuevamente.'], 500);
}
