<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$host = getenv('OMNISTOCK_TEST_DB_HOST') ?: '';
$port = filter_var(getenv('OMNISTOCK_TEST_DB_PORT') ?: '3306', FILTER_VALIDATE_INT);
$database = getenv('OMNISTOCK_TEST_DB_NAME') ?: '';
$username = getenv('OMNISTOCK_TEST_DB_USER') ?: '';
$password = getenv('OMNISTOCK_TEST_DB_PASSWORD');
$password = $password === false ? '' : $password;

if (
    !in_array($host, ['127.0.0.1', 'localhost'], true) ||
    $port === false || $port < 1 || $port > 65535 ||
    preg_match('/\Aomnistock_(?:client_orders|phase45)_test_[a-z0-9_]{1,48}\z/', $database) !== 1 ||
    $username === ''
) {
    fwrite(STDERR, "Configura una base MySQL local aislada con prefijo omnistock_client_orders_test_ o omnistock_phase45_test_.\n");
    exit(2);
}

foreach ([
    'OMNISTOCK_DB_HOST' => $host,
    'OMNISTOCK_DB_PORT' => (string) $port,
    'OMNISTOCK_DB_NAME' => $database,
    'OMNISTOCK_DB_USER' => $username,
    'OMNISTOCK_DB_PASSWORD' => $password,
    'OMNISTOCK_INITIAL_ADMIN_PASSWORD' => '',
    'OMNISTOCK_SEED_DEMO_SELLER' => '0',
    'OMNISTOCK_RESET_INITIAL_USERS_ONCE' => '0',
    'APP_ENV' => 'development',
] as $key => $value) {
    putenv($key . '=' . $value);
}

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database),
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/../config/product_catalog.php';
    require_once __DIR__ . '/../config/payment.php';
    $pdo = database_connection();
} catch (Throwable) {
    fwrite(STDERR, "No se pudo inicializar la base local aislada para pedidos.\n");
    exit(2);
}

$checks = 0;
$failures = [];
$run = static function (string $name, callable $check) use (&$checks, &$failures): void {
    try {
        $check();
        $checks++;
        fwrite(STDOUT, "PASS $name\n");
    } catch (Throwable $exception) {
        $failures[] = $name;
        fwrite(STDERR, "FAIL $name: {$exception->getMessage()}\n");
    }
};

$sessionFactory = static function (int $userId, string $username, string $role = 'cliente'): array {
    $sessionId = 'co' . bin2hex(random_bytes(16));
    $csrf = bin2hex(random_bytes(32));
    $orderToken = bin2hex(random_bytes(32));
    session_id($sessionId);
    if (!session_start()) {
        throw new RuntimeException('Could not create an isolated session.');
    }
    $_SESSION = [
        'user_id' => $userId,
        'role' => $role,
        'username' => $username,
        'store_csrf' => $csrf,
        'store_order_token' => $orderToken,
        'store_operations_csrf' => $csrf,
    ];
    session_write_close();
    session_id('');

    return ['id' => $sessionId, 'csrf' => $csrf, 'token' => $orderToken];
};

$request = static function (string $url, string $method, string $sessionId, array $payload = [], string $csrfHeader = ''): array {
    $headers = [
        'Cookie: PHPSESSID=' . $sessionId,
        'Accept: application/json',
    ];
    $body = '';
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/json';
        if ($csrfHeader !== '') $headers[] = 'X-CSRF-Token: ' . $csrfHeader;
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
    }
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 8,
        ],
    ]);
    $responseBody = @file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header ?? [];
    if ($responseBody === false && $responseHeaders === []) {
        throw new RuntimeException('The local HTTP test service did not respond.');
    }
    $status = 0;
    foreach ($responseHeaders as $header) {
        if (preg_match('/\s([0-9]{3})\s/', $header, $match) === 1) {
            $status = (int) $match[1];
            break;
        }
    }

    return [
        'status' => $status,
        'body' => $responseBody ?: '',
        'json' => json_decode($responseBody ?: '', true),
    ];
};

$server = null;
$fixtureUserIds = [];
$productId = null;
$triggerName = '';
$productMap = [];
$testPromoIds = [];
$baseUrl = '';
$ticketUrl = '';
$userOne = null;
$userTwo = null;
$userRateDaily = null;
$userRateCooldown = null;

try {
    foreach ([
        'OMNISTOCK_TRANSFER_BANK' => 'Integration Bank',
        'OMNISTOCK_TRANSFER_CLABE' => '646180157000000019',
        'OMNISTOCK_TRANSFER_HOLDER' => 'Integration Test',
        'OMNISTOCK_TRANSFER_CONCEPT' => 'Prueba aislada',
        'OMNISTOCK_TRANSFER_AUTHORIZATION' => 'integration-only',
    ] as $key => $value) {
        putenv($key . '=' . $value);
    }

    $suffix = bin2hex(random_bytes(5));
    $createUser = $pdo->prepare(
        'INSERT INTO usuarios (nombre_usuario, password_hash, tipo_usuario)
         VALUES (:username, :password_hash, :role)'
    );
    foreach (['buyer-one', 'buyer-two', 'rate-daily', 'rate-wait', 'buyer-offer', 'admin'] as $tag) {
        $accountName = 'store-' . $tag . '-' . $suffix;
        $createUser->execute([
            'username' => $accountName,
            'password_hash' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
            'role' => $tag === 'admin' ? 'admin' : 'cliente',
        ]);
        $fixtureUserIds[$tag] = (int) $pdo->lastInsertId();
    }

    $productMap = product_catalog_map(product_catalog_columns($pdo));
    if (!isset($productMap['id'], $productMap['name'], $productMap['price'], $productMap['stock'])) {
        throw new RuntimeException('The isolated catalog does not support product orders.');
    }
    $insertProduct = $pdo->prepare(
        'INSERT INTO `productos` (' .
        implode(', ', array_map(
            static fn(string $column): string => product_catalog_identifier($column),
            [$productMap['name'], $productMap['price'], $productMap['stock']]
        )) .
        ') VALUES (:name, :price, :stock)'
    );
    $insertProduct->execute([
        'name' => 'Producto de integración ' . $suffix,
        'price' => '100.00',
        'stock' => 5,
    ]);
    $productId = (string) $pdo->lastInsertId();
    $userOne = $sessionFactory($fixtureUserIds['buyer-one'], 'buyer-one');
    $userTwo = $sessionFactory($fixtureUserIds['buyer-two'], 'buyer-two');
    $userRateDaily = $sessionFactory($fixtureUserIds['rate-daily'], 'rate-daily');
    $userRateCooldown = $sessionFactory($fixtureUserIds['rate-wait'], 'rate-wait');
    $userOffer = $sessionFactory($fixtureUserIds['buyer-offer'], 'buyer-offer');
    $adminSession = $sessionFactory($fixtureUserIds['admin'], 'admin', 'admin');

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    if (!is_resource($socket)) {
        throw new RuntimeException('Could not reserve a loopback port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $portValue = is_string($address) ? substr($address, strrpos($address, ':') + 1) : '';
    $serverPort = filter_var($portValue, FILTER_VALIDATE_INT);
    if ($serverPort === false || $serverPort < 1) {
        throw new RuntimeException('Could not identify the local HTTP port.');
    }

    $server = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $serverPort, '-t', dirname(__DIR__)],
        [
            0 => ['file', 'NUL', 'r'],
            1 => ['file', 'NUL', 'a'],
            2 => ['file', 'NUL', 'a'],
        ],
        $pipes
    );
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start the local HTTP service.');
    }
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $connection = @stream_socket_client('tcp://127.0.0.1:' . $serverPort, $errorCode, $errorMessage, 0.1);
        if (is_resource($connection)) {
            fclose($connection);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        throw new RuntimeException('The local HTTP service did not become ready.');
    }

    $baseUrl = 'http://127.0.0.1:' . $serverPort . '/api/client-orders.php';
    $ticketUrl = 'http://127.0.0.1:' . $serverPort . '/client-order-ticket.php';
    $initialStock = static function () use ($pdo, $productMap, $productId): int {
        $query = $pdo->prepare(
            'SELECT ' . product_catalog_identifier($productMap['stock']) . '
             FROM `productos`
             WHERE ' . product_catalog_identifier($productMap['id']) . ' = :product_id'
        );
        $query->execute(['product_id' => $productId]);
        return (int) $query->fetchColumn();
    };
    $orderCount = static function (int $userId) use ($pdo): int {
        $query = $pdo->prepare('SELECT COUNT(*) FROM pedidos_clientes WHERE usuario_id = :user_id');
        $query->execute(['user_id' => $userId]);
        return (int) $query->fetchColumn();
    };
    $validPayload = static function (array $session, int $quantity) use ($productId): array {
        return [
            'csrf_token' => $session['csrf'],
            'order_token' => $session['token'],
            'items' => [['id' => $productId, 'quantity' => $quantity]],
            'delivery_type' => 'domicilio',
            'name' => 'Cliente de prueba',
            'email' => 'buyer@example.test',
            'phone' => '+52 55 1234 5678',
            'address' => 'Calle de prueba 123, Centro',
        ];
    };

    $run('applies additive v13 order schema with a unique folio and no foreign keys', static function () use ($pdo): void {
        $migrationCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM omnistock_schema_migrations WHERE version = 13'
        )->fetchColumn();
        $productIdColumn = $pdo->query(
            "SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'pedido_detalle'
               AND COLUMN_NAME = 'producto_id'"
        )->fetch(PDO::FETCH_ASSOC);
        $folioIndex = $pdo->query(
            "SELECT NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS indexed_columns
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'pedidos_clientes'
               AND INDEX_NAME = 'uq_pedidos_clientes_folio'
             GROUP BY INDEX_NAME"
        )->fetch(PDO::FETCH_ASSOC);
        $foreignKeyCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME IN ('pedidos_clientes', 'pedido_detalle')
               AND REFERENCED_TABLE_NAME IS NOT NULL"
        )->fetchColumn();
        if (
            $migrationCount !== 1 ||
            ($productIdColumn['DATA_TYPE'] ?? '') !== 'varchar' ||
            (int) ($productIdColumn['CHARACTER_MAXIMUM_LENGTH'] ?? 0) !== 100 ||
            (int) ($folioIndex['NON_UNIQUE'] ?? 1) !== 0 ||
            ($folioIndex['indexed_columns'] ?? '') !== 'folio' ||
            $foreignKeyCount !== 0
        ) {
            throw new RuntimeException('The isolated database did not receive the expected additive order schema.');
        }
    });

    $run('applies additive v14 pickup, notification and survey fields', static function () use ($pdo): void {
        $migrationCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM omnistock_schema_migrations WHERE version = 14'
        )->fetchColumn();
        $pickupColumns = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'pedidos_clientes'
               AND COLUMN_NAME IN (
                 'pickup_branch_id','pickup_code','pickup_status','picked_up_at',
                 'notification_sent','survey_completed'
               )"
        )->fetchColumn();
        $notificationTable = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'notificaciones_cliente'
               AND TABLE_TYPE = 'BASE TABLE'"
        )->fetchColumn();
        if ($migrationCount !== 1 || $pickupColumns !== 6 || $notificationTable !== 1) {
            throw new RuntimeException('The isolated database did not receive the expected pickup schema.');
        }
    });

    $run('applies additive v15 payment fields and unique transfer references', static function () use ($pdo): void {
        initialize_database_schema($pdo);
        $migrationCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM omnistock_schema_migrations WHERE version = 15'
        )->fetchColumn();
        $paymentColumns = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'pedidos_clientes'
               AND COLUMN_NAME IN ('metodo_pago','estado_pago','referencia_pago','pagado_en')"
        )->fetchColumn();
        $referenceIndex = $pdo->query(
            "SELECT NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS indexed_columns
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'pedidos_clientes'
               AND INDEX_NAME = 'uq_pedidos_clientes_referencia_pago'
             GROUP BY INDEX_NAME"
        )->fetch(PDO::FETCH_ASSOC);
        $pinColumns = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'pedidos_clientes'
               AND COLUMN_NAME LIKE '%pin%'"
        )->fetchColumn();
        if (
            $migrationCount !== 1 ||
            $paymentColumns !== 4 ||
            (int) ($referenceIndex['NON_UNIQUE'] ?? 1) !== 0 ||
            ($referenceIndex['indexed_columns'] ?? '') !== 'referencia_pago' ||
            $pinColumns !== 0
        ) {
            throw new RuntimeException('The isolated database did not receive the expected payment schema.');
        }
    });

    $run('applies additive v16 survey and verified store review schema idempotently', static function () use ($pdo): void {
        initialize_database_schema($pdo);
        $migrationCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM omnistock_schema_migrations WHERE version = 16'
        )->fetchColumn();
        $surveyColumns = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'encuestas_pedido'
               AND COLUMN_NAME IN ('tiempo_espera','condicion_productos','recomendaria','motivos')"
        )->fetchColumn();
        $reviewIndex = $pdo->query(
            "SELECT NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS indexed_columns
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resenas_tienda'
               AND INDEX_NAME = 'uq_resenas_tienda_pedido'
             GROUP BY INDEX_NAME"
        )->fetch(PDO::FETCH_ASSOC);
        if (
            $migrationCount !== 1 ||
            $surveyColumns !== 4 ||
            (int) ($reviewIndex['NON_UNIQUE'] ?? 1) !== 0 ||
            ($reviewIndex['indexed_columns'] ?? '') !== 'pedido_id'
        ) {
            throw new RuntimeException('The isolated database did not receive the expected v16 experience schema.');
        }
    });

    $run('returns only each authenticated client order history', static function () use ($request, $baseUrl, $userOne, $userTwo): void {
        $one = $request($baseUrl, 'GET', $userOne['id']);
        $two = $request($baseUrl, 'GET', $userTwo['id']);
        if (
            $one['status'] !== 200 || ($one['json']['orders'] ?? null) !== [] ||
            $two['status'] !== 200 || ($two['json']['orders'] ?? null) !== []
        ) {
            throw new RuntimeException('An empty isolated order history was not returned.');
        }
    });

    $run('rejects invalid CSRF and invalid quantities without changing stock', static function () use (
        $request,
        $baseUrl,
        $userOne,
        $validPayload,
        $initialStock
    ): void {
        $invalidCsrf = $validPayload($userOne, 1);
        $invalidCsrf['csrf_token'] = 'invalid';
        $csrfResponse = $request($baseUrl, 'POST', $userOne['id'], $invalidCsrf);
        $invalidQuantity = $validPayload($userOne, 101);
        $quantityResponse = $request($baseUrl, 'POST', $userOne['id'], $invalidQuantity);
        if (
            $csrfResponse['status'] !== 403 ||
            $quantityResponse['status'] !== 422 ||
            $initialStock() !== 5
        ) {
            throw new RuntimeException('CSRF or quantity validation did not reject safely.');
        }
    });

    $run('rolls back stock and order rows when detail insertion fails', static function () use (
        $pdo,
        $request,
        $baseUrl,
        $userOne,
        $validPayload,
        $initialStock,
        $orderCount,
        $fixtureUserIds,
        &$triggerName
    ): void {
        $triggerName = 'fail_order_detail_' . bin2hex(random_bytes(4));
        $pdo->exec(
            'CREATE TRIGGER `' . $triggerName . '` BEFORE INSERT ON pedido_detalle
             FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'integration fixture\''
        );
        try {
            $response = $request($baseUrl, 'POST', $userOne['id'], $validPayload($userOne, 1));
        } finally {
            $pdo->exec('DROP TRIGGER `' . $triggerName . '`');
            $triggerName = '';
        }
        if (
            $response['status'] !== 500 ||
            $initialStock() !== 5 ||
            $orderCount($fixtureUserIds['buyer-one']) !== 0
        ) {
            throw new RuntimeException('The failed order left stock or order rows behind.');
        }
    });

    $run('uses server prices, calculates IVA, and persists the purchased stock change', static function () use (
        $request,
        $baseUrl,
        &$userOne,
        $validPayload,
        $initialStock,
        $orderCount,
        $fixtureUserIds,
        $pdo
    ): void {
        $payload = $validPayload($userOne, 2);
        $userOne['used_order_token'] = $userOne['token'];
        $payload['price'] = 0.01;
        $payload['subtotal'] = 0.01;
        $payload['tax'] = 0;
        $payload['total'] = 0.01;
        $response = $request($baseUrl, 'POST', $userOne['id'], $payload);
        $detail = $pdo->prepare(
            'SELECT precio_unitario, cantidad, subtotal
             FROM pedido_detalle
             WHERE pedido_id = :order_id'
        );
        $orderId = (int) ($response['json']['order']['id'] ?? 0);
        $detail->execute(['order_id' => $orderId]);
        $storedDetail = $detail->fetch(PDO::FETCH_ASSOC);
        $storedOrderQuery = $pdo->prepare(
            'SELECT metodo_pago, estado_pago, referencia_pago, pagado_en
             FROM pedidos_clientes WHERE id = :order_id'
        );
        $storedOrderQuery->execute(['order_id' => $orderId]);
        $storedOrder = $storedOrderQuery->fetch(PDO::FETCH_ASSOC);
        $userOne['token'] = (string) ($response['json']['order_token'] ?? '');
        $userOne['order_id'] = $orderId;
        $userOne['order_folio'] = (string) ($response['json']['order']['folio'] ?? '');
        if (
            $response['status'] !== 200 ||
            ($response['json']['order']['subtotal'] ?? null) !== 200 ||
            ($response['json']['order']['tax'] ?? null) !== 32 ||
            ($response['json']['order']['total'] ?? null) !== 232 ||
            ($response['json']['order']['delivery_type'] ?? '') !== 'domicilio' ||
            ($response['json']['order']['delivery_address'] ?? '') !== $payload['address'] ||
            ($response['json']['order']['folio'] ?? '') === '' ||
            substr((string) $response['json']['order']['folio'], 4, 8) !==
                str_replace('-', '', substr((string) ($response['json']['order']['created_at'] ?? ''), 0, 10)) ||
            ($response['json']['order']['status'] ?? '') !== 'pendiente' ||
            $initialStock() !== 3 ||
            $orderCount($fixtureUserIds['buyer-one']) !== 1 ||
            $storedDetail === false ||
            (float) $storedDetail['precio_unitario'] !== 100.0 ||
            (int) $storedDetail['cantidad'] !== 2 ||
            (float) $storedDetail['subtotal'] !== 200.0 ||
            $storedOrder === false ||
            $storedOrder['metodo_pago'] !== 'efectivo' ||
            $storedOrder['estado_pago'] !== 'pendiente' ||
            $storedOrder['referencia_pago'] !== null ||
            $storedOrder['pagado_en'] !== null
        ) {
            throw new RuntimeException('Cash order totals, payment status or stock were not persisted correctly. HTTP ' .
                $response['status'] . ': ' . ($response['json']['error'] ?? 'unexpected order data'));
        }
    });

    $run('prints the saved order total only for its owning client', static function () use (
        $request,
        $ticketUrl,
        $userOne,
        $userTwo
    ): void {
        $orderId = (int) ($userOne['order_id'] ?? 0);
        $folio = (string) ($userOne['order_folio'] ?? '');
        $ownTicket = $request($ticketUrl . '?id=' . $orderId, 'GET', $userOne['id']);
        $otherClientTicket = $request($ticketUrl . '?id=' . $orderId, 'GET', $userTwo['id']);
        if (
            $orderId < 1 ||
            $folio === '' ||
            $ownTicket['status'] !== 200 ||
            !str_contains($ownTicket['body'], $folio) ||
            !str_contains($ownTicket['body'], '$232.00') ||
            $otherClientTicket['status'] !== 404 ||
            str_contains($otherClientTicket['body'], '$232.00')
        ) {
            throw new RuntimeException('The web order ticket was not rendered or was exposed to another client.');
        }
    });

    $run('prevents a repeated confirmation and isolates the order history', static function () use (
        $request,
        $baseUrl,
        $userOne,
        $userTwo,
        $validPayload,
        $initialStock,
        $orderCount,
        $fixtureUserIds
    ): void {
        $payload = $validPayload($userOne, 2);
        $payload['order_token'] = $userOne['used_order_token'];
        $replay = $request($baseUrl, 'POST', $userOne['id'], $payload);
        $oneHistory = $request($baseUrl, 'GET', $userOne['id']);
        $otherHistory = $request($baseUrl, 'GET', $userTwo['id']);
        if (
            $replay['status'] !== 409 ||
            $initialStock() !== 3 ||
            $orderCount($fixtureUserIds['buyer-one']) !== 1 ||
            count($oneHistory['json']['orders'] ?? []) !== 1 ||
            count($otherHistory['json']['orders'] ?? []) !== 0
        ) {
            throw new RuntimeException('A replay changed stock or exposed another user order.');
        }
    });

    $run('rejects an unvalidated demo card without reserving stock', static function () use (
        $request,
        $baseUrl,
        $userTwo,
        $validPayload,
        $initialStock,
        $orderCount,
        $fixtureUserIds
    ): void {
        $payload = $validPayload($userTwo, 1);
        $payload['payment_method'] = 'tarjeta';
        $payload['demo_card_authorized'] = false;
        $response = $request($baseUrl, 'POST', $userTwo['id'], $payload);
        if (
            $response['status'] !== 422 ||
            $initialStock() !== 3 ||
            $orderCount($fixtureUserIds['buyer-two']) !== 0
        ) {
            throw new RuntimeException('An unvalidated demo card changed stock or created an order.');
        }
    });

    $run('keeps transfer references session-bound and marks orders for verification', static function () use (
        $pdo,
        $request,
        $baseUrl,
        &$userTwo,
        $userOne,
        $validPayload,
        $initialStock
    ): void {
        $details = $request($baseUrl . '?action=transfer_details', 'GET', $userTwo['id']);
        $repeatedDetails = $request($baseUrl . '?action=transfer_details', 'GET', $userTwo['id']);
        $otherUserDetails = $request($baseUrl . '?action=transfer_details', 'GET', $userOne['id']);
        $transfer = $details['json']['transfer'] ?? [];
        $reference = (string) ($transfer['reference'] ?? '');
        $payload = $validPayload($userTwo, 1);
        $payload['payment_method'] = 'transferencia';
        $payload['transfer_reference'] = $reference;
        $purchase = $request($baseUrl, 'POST', $userTwo['id'], $payload);
        $orderId = (int) ($purchase['json']['order']['id'] ?? 0);
        $storedOrderQuery = $pdo->prepare(
            'SELECT metodo_pago, estado_pago, referencia_pago, pagado_en
             FROM pedidos_clientes WHERE id = :order_id'
        );
        $storedOrderQuery->execute(['order_id' => $orderId]);
        $storedOrder = $storedOrderQuery->fetch(PDO::FETCH_ASSOC);
        $userTwo['token'] = (string) ($purchase['json']['order_token'] ?? '');
        $userTwo['transfer_order_id'] = $orderId;
        if (
            $details['status'] !== 200 ||
            $repeatedDetails['status'] !== 200 ||
            $otherUserDetails['status'] !== 200 ||
            $reference === '' ||
            $reference !== ($repeatedDetails['json']['transfer']['reference'] ?? null) ||
            $reference === ($otherUserDetails['json']['transfer']['reference'] ?? null) ||
            array_key_exists('authorization', $transfer) ||
            $purchase['status'] !== 200 ||
            ($purchase['json']['order']['payment_method'] ?? '') !== 'transferencia' ||
            ($purchase['json']['order']['payment_status'] ?? '') !== 'en_verificacion' ||
            ($purchase['json']['order']['payment_reference'] ?? '') !== $reference ||
            $initialStock() !== 2 ||
            $storedOrder === false ||
            $storedOrder['metodo_pago'] !== 'transferencia' ||
            $storedOrder['estado_pago'] !== 'en_verificacion' ||
            $storedOrder['referencia_pago'] !== $reference ||
            $storedOrder['pagado_en'] !== null
        ) {
            throw new RuntimeException('Transfer references or verification state were not persisted safely.');
        }
    });

    $run('marks the card demo as paid without storing card data', static function () use (
        $pdo,
        $request,
        $baseUrl,
        &$userTwo,
        $validPayload,
        $initialStock
    ): void {
        $ageTransferOrder = $pdo->prepare(
            'UPDATE pedidos_clientes SET creado_en = DATE_SUB(NOW(), INTERVAL 31 SECOND)
             WHERE id = :order_id'
        );
        $ageTransferOrder->execute(['order_id' => $userTwo['transfer_order_id']]);
        $payload = $validPayload($userTwo, 1);
        $payload['payment_method'] = 'tarjeta';
        $payload['demo_card_authorized'] = true;
        $response = $request($baseUrl, 'POST', $userTwo['id'], $payload);
        $orderId = (int) ($response['json']['order']['id'] ?? 0);
        $storedOrderQuery = $pdo->prepare(
            'SELECT metodo_pago, estado_pago, referencia_pago, pagado_en
             FROM pedidos_clientes WHERE id = :order_id'
        );
        $storedOrderQuery->execute(['order_id' => $orderId]);
        $storedOrder = $storedOrderQuery->fetch(PDO::FETCH_ASSOC);
        $userTwo['token'] = (string) ($response['json']['order_token'] ?? '');
        $userTwo['card_order_id'] = $orderId;
        if (
            $response['status'] !== 200 ||
            ($response['json']['order']['payment_status'] ?? '') !== 'pagado' ||
            $initialStock() !== 1 ||
            $storedOrder === false ||
            $storedOrder['metodo_pago'] !== 'tarjeta' ||
            $storedOrder['estado_pago'] !== 'pagado' ||
            $storedOrder['referencia_pago'] !== null ||
            $storedOrder['pagado_en'] === null
        ) {
            throw new RuntimeException('The card demo did not persist only its explicit paid state.');
        }
    });

    $run('allows buying the remaining stock and rejects a later exhausted attempt', static function () use (
        $pdo,
        $request,
        $baseUrl,
        &$userTwo,
        $validPayload,
        $initialStock
    ): void {
        $ageCardOrder = $pdo->prepare(
            'UPDATE pedidos_clientes SET creado_en = DATE_SUB(NOW(), INTERVAL 31 SECOND)
             WHERE id = :order_id'
        );
        $ageCardOrder->execute(['order_id' => $userTwo['card_order_id']]);
        $purchase = $request($baseUrl, 'POST', $userTwo['id'], $validPayload($userTwo, 1));
        $userTwo['token'] = (string) ($purchase['json']['order_token'] ?? '');
        $orderId = (int) ($purchase['json']['order']['id'] ?? 0);
        $setCooldownPast = $pdo->prepare(
            'UPDATE pedidos_clientes SET creado_en = DATE_SUB(NOW(), INTERVAL 31 SECOND) WHERE id = :order_id'
        );
        $setCooldownPast->execute(['order_id' => $orderId]);
        $retryPayload = $validPayload($userTwo, 1);
        $retry = $request($baseUrl, 'POST', $userTwo['id'], $retryPayload);
        if (
            $purchase['status'] !== 200 ||
            $initialStock() !== 0 ||
            $retry['status'] !== 409 ||
            !str_contains((string) ($retry['json']['error'] ?? ''), 'Sin stock suficiente') ||
            $initialStock() !== 0
        ) {
            throw new RuntimeException('Exhausted stock was not rejected without another decrement.');
        }
    });

    $run('enforces the 20-orders-per-day and 30-second per-user limits', static function () use (
        $pdo,
        $request,
        $baseUrl,
        $userRateDaily,
        $userRateCooldown,
        $fixtureUserIds,
        $productId,
        $initialStock
    ): void {
        $insertFixtureOrder = $pdo->prepare(
            'INSERT INTO pedidos_clientes
                (usuario_id, folio, estado, subtotal, iva, total, nombre_cliente, correo, telefono, direccion)
             VALUES
                (:user_id, :folio, \'entregado\', 1.00, 0.16, 1.16, \'Prueba\', \'test@example.test\', \'5551234567\', \'Calle de prueba 123\')'
        );
        for ($index = 0; $index < 20; $index++) {
            $insertFixtureOrder->execute([
                'user_id' => $fixtureUserIds['rate-daily'],
                'folio' => 'WEB-D' . substr(bin2hex(random_bytes(5)), 0, 8) . '-' . $index,
            ]);
        }
        $insertFixtureOrder->execute([
            'user_id' => $fixtureUserIds['rate-wait'],
            'folio' => 'WEB-W' . bin2hex(random_bytes(5)),
        ]);

        $dailyPayload = [
            'csrf_token' => $userRateDaily['csrf'],
            'order_token' => $userRateDaily['token'],
            'items' => [['id' => $productId, 'quantity' => 1]],
            'delivery_type' => 'domicilio',
            'name' => 'Cliente de prueba',
            'email' => 'daily@example.test',
            'phone' => '5551234567',
            'address' => 'Calle de prueba 123',
        ];
        $cooldownPayload = [
            'csrf_token' => $userRateCooldown['csrf'],
            'order_token' => $userRateCooldown['token'],
            'items' => [['id' => $productId, 'quantity' => 1]],
            'delivery_type' => 'domicilio',
            'name' => 'Cliente de prueba',
            'email' => 'cooldown@example.test',
            'phone' => '5551234567',
            'address' => 'Calle de prueba 123',
        ];
        $daily = $request($baseUrl, 'POST', $userRateDaily['id'], $dailyPayload);
        $cooldown = $request($baseUrl, 'POST', $userRateCooldown['id'], $cooldownPayload);
        if (
            $daily['status'] !== 429 ||
            $cooldown['status'] !== 429 ||
            $initialStock() !== 0
        ) {
            throw new RuntimeException('The per-user daily or cooldown limit did not reject the request.');
        }
    });

    $run('applies v17 idempotently and selects only eligible lowest promotion prices', static function () use ($pdo, $productId, $productMap, &$testPromoIds): void {
        require_once __DIR__ . '/../config/promotions.php';
        $count = (int) $pdo->query('SELECT COUNT(*) FROM omnistock_schema_migrations WHERE version = 17')->fetchColumn();
        if ($count !== 1) throw new RuntimeException('Migration v17 must be recorded once.');
        $insert = $pdo->prepare(
            'INSERT INTO promociones (titulo, producto_id, categoria, porcentaje, precio_anterior, precio_promocional, vigente_desde, vigente_hasta, activa)
             VALUES (:title, :product, :category, :percent, :previous, :price, :start, :end, :active)'
        );
        foreach ([
            ['fixed', $productId, null, null, '100.00', '80.00', '2000-01-01 00:00:00', '2099-01-01 00:00:00', 1],
            ['category', null, 'General', '10.00', null, null, '2000-01-01 00:00:00', '2099-01-01 00:00:00', 1],
            ['inactive', $productId, null, null, '100.00', '1.00', '2000-01-01 00:00:00', '2099-01-01 00:00:00', 0],
            ['expired', $productId, null, null, '100.00', '2.00', '2000-01-01 00:00:00', '2001-01-01 00:00:00', 1],
        ] as [$title, $product, $category, $percent, $previous, $price, $start, $end, $active]) {
            $insert->execute(compact('title', 'product', 'category', 'percent', 'previous', 'price', 'start', 'end', 'active'));
            $testPromoIds[] = (int) $pdo->lastInsertId();
        }
        $offers = promotion_product_prices($pdo);
        $offer = $offers[$productId] ?? null;
        if ($offer === null || $offer['price_cents'] !== 8000 || $offer['original_price_cents'] !== 10000 || $offer['id'] !== $testPromoIds[0]) {
            throw new RuntimeException('Only the lowest eligible current promotion should apply.');
        }
        $pdo->exec('UPDATE promociones SET activa = 0 WHERE id = ' . $testPromoIds[0]);
        $offers = promotion_product_prices($pdo);
        if (($offers[$productId]['price_cents'] ?? null) !== 9000) {
            throw new RuntimeException('A category percentage must apply to the real product price.');
        }
        $pdo->exec('UPDATE promociones SET activa = 1 WHERE id = ' . $testPromoIds[0]);
        $updateStock = $pdo->prepare('UPDATE productos SET ' . product_catalog_identifier($productMap['stock']) . ' = 5 WHERE ' . product_catalog_identifier($productMap['id']) . ' = :id');
        $updateStock->execute(['id' => $productId]);
    });

    $run('rejects changed prices and applies the server promotion to a cash delivery ticket', static function () use ($request, $baseUrl, &$userOffer, $validPayload, $initialStock): void {
        $payload = $validPayload($userOffer, 1);
        $payload['items'][0]['expected_price_cents'] = 1;
        $bad = $request($baseUrl, 'POST', $userOffer['id'], $payload);
        if ($bad['status'] !== 409 || $initialStock() !== 5) throw new RuntimeException('Manipulated prices must be rejected without stock changes.');
        $payload['items'][0]['expected_price_cents'] = 8000;
        $response = $request($baseUrl, 'POST', $userOffer['id'], $payload);
        $order = $response['json']['order'] ?? [];
        if ($response['status'] !== 200 || ($order['subtotal'] ?? null) !== 80 || ($order['tax'] ?? null) !== 12.8 ||
            ($order['status'] ?? '') !== 'pendiente' || ($order['payment_status'] ?? '') !== 'pendiente' ||
            !isset($order['folio'], $order['delivery_address']) || $initialStock() !== 4 ||
            str_contains(strtolower($response['body']), '"pin"') || str_contains(strtolower($response['body']), '"cvv"')) {
            throw new RuntimeException('The discounted order and ticket must use server totals and contain no card data.');
        }
        $userOffer['order_id'] = (int) $order['id'];
        $userOffer['token'] = (string) $response['json']['order_token'];
    });

    $run('restricts cash collection to admins and records an idempotent payment transition', static function () use ($pdo, $request, $baseUrl, $userOffer, $adminSession): void {
        $adminUrl = str_replace('client-orders.php', 'admin-store-operations.php', $baseUrl);
        $payload = ['action' => 'collect_delivery', 'order_id' => $userOffer['order_id']];
        $denied = $request($adminUrl, 'POST', $userOffer['id'], $payload, $userOffer['csrf']);
        $first = $request($adminUrl, 'POST', $adminSession['id'], $payload, $adminSession['csrf']);
        $second = $request($adminUrl, 'POST', $adminSession['id'], $payload, $adminSession['csrf']);
        $statement = $pdo->prepare('SELECT estado, estado_pago, pagado_en FROM pedidos_clientes WHERE id = :id');
        $statement->execute(['id' => $userOffer['order_id']]);
        $order = $statement->fetch();
        $events = $pdo->prepare("SELECT COUNT(*) FROM pedido_pagos_eventos WHERE pedido_id = :id AND estado_nuevo = 'pagado'");
        $events->execute(['id' => $userOffer['order_id']]);
        if ($denied['status'] !== 403 || $first['status'] !== 200 || $second['status'] !== 200 ||
            $order['estado'] !== 'entregado' || $order['estado_pago'] !== 'pagado' || $order['pagado_en'] === null ||
            (int) $events->fetchColumn() !== 1) {
            throw new RuntimeException('Only admins may collect once, atomically recording payment.');
        }
        $cancel = $request($adminUrl, 'POST', $adminSession['id'], ['action' => 'cancel_order', 'order_id' => $userOffer['order_id']], $adminSession['csrf']);
        if ($cancel['status'] !== 409) throw new RuntimeException('Paid orders cannot be cancelled automatically.');
    });

    $run('expires offers and requires an active pickup branch', static function () use ($pdo, $request, $baseUrl, $testPromoIds, $userOffer, $validPayload, $initialStock): void {
        $pdo->exec('UPDATE promociones SET activa = 0 WHERE id IN (' . implode(',', array_map('intval', $testPromoIds)) . ')');
        $pdo->exec('UPDATE pedidos_clientes SET creado_en = DATE_SUB(NOW(), INTERVAL 31 SECOND) WHERE id = ' . (int) $userOffer['order_id']);
        $payload = $validPayload($userOffer, 1);
        $payload['items'][0]['expected_price_cents'] = 8000;
        $response = $request($baseUrl, 'POST', $userOffer['id'], $payload);
        if ($response['status'] !== 409 || $initialStock() !== 4) throw new RuntimeException('Expired offers must be rejected before stock changes.');
        $payload['items'][0]['expected_price_cents'] = 10000;
        $payload['delivery_type'] = 'pickup';
        $response = $request($baseUrl, 'POST', $userOffer['id'], $payload);
        if ($response['status'] !== 422 || $initialStock() !== 4) throw new RuntimeException('Pickup requires an active branch.');
        $offersUrl = str_replace('client-orders.php', 'promotions.php', $baseUrl);
        $offers = $request($offersUrl, 'GET', $userOffer['id']);
        if ($offers['status'] !== 200 || ($offers['json']['promotions'] ?? null) !== []) {
            throw new RuntimeException('Expired and inactive promotions must not appear publicly.');
        }
    });

    $run('pickup confirmation does not collect cash and admin can collect once', static function () use ($pdo, $request, $baseUrl, &$userOffer, $adminSession, $validPayload): void {
        $payload = $validPayload($userOffer, 1);
        $payload['delivery_type'] = 'pickup';
        $payload['pickup_branch_id'] = (int) $pdo->query('SELECT id FROM sucursales WHERE activa = 1 LIMIT 1')->fetchColumn();
        $cardPayload = $payload;
        $cardPayload['payment_method'] = 'tarjeta';
        $cardPayload['demo_card_authorized'] = true;
        $card = $request($baseUrl, 'POST', $userOffer['id'], $cardPayload);
        if ($card['status'] !== 422) {
            throw new RuntimeException('Pickup must remain pending for payment at the branch.');
        }
        $purchase = $request($baseUrl, 'POST', $userOffer['id'], $payload);
        $order = $purchase['json']['order'] ?? [];
        if ($purchase['status'] !== 200 || ($order['payment_status'] ?? '') !== 'pendiente' || empty($order['pickup']['code'])) {
            throw new RuntimeException('Pickup must include a code and pending cash payment.');
        }
        $userOffer['token'] = (string) $purchase['json']['order_token'];
        $userOffer['pickup_order_id'] = (int) $order['id'];
        $confirm = $request($baseUrl, 'POST', $userOffer['id'], [
            'csrf_token' => $userOffer['csrf'], 'order_token' => $userOffer['token'],
            'action' => 'confirm_pickup', 'order_id' => $order['id'], 'pickup_code' => $order['pickup']['code'],
        ]);
        $query = $pdo->prepare('SELECT pickup_status, estado_pago FROM pedidos_clientes WHERE id = :id');
        $query->execute(['id' => $order['id']]);
        $before = $query->fetch();
        $adminUrl = str_replace('client-orders.php', 'admin-store-operations.php', $baseUrl);
        $collected = $request($adminUrl, 'POST', $adminSession['id'], ['action' => 'collect_pickup', 'order_id' => $order['id']], $adminSession['csrf']);
        $query->execute(['id' => $order['id']]);
        $after = $query->fetch();
        if ($confirm['status'] !== 200 || $before['pickup_status'] !== 'recogido' || $before['estado_pago'] !== 'pendiente' ||
            $collected['status'] !== 200 || $after['pickup_status'] !== 'recogido' || $after['estado_pago'] !== 'pagado') {
            throw new RuntimeException('Client pickup and admin collection must remain separate.');
        }
    });

    $run('verifies or rejects transfers only through an admin', static function () use ($pdo, $request, $baseUrl, $adminSession, $userTwo, $fixtureUserIds): void {
        $adminUrl = str_replace('client-orders.php', 'admin-store-operations.php', $baseUrl);
        $verified = $request($adminUrl, 'POST', $adminSession['id'], ['action' => 'verify_transfer', 'order_id' => $userTwo['transfer_order_id']], $adminSession['csrf']);
        $insert = $pdo->prepare("INSERT INTO pedidos_clientes (usuario_id, folio, estado, subtotal, iva, total, nombre_cliente, correo, telefono, direccion, metodo_pago, estado_pago) VALUES (:user, :folio, 'pendiente', 1, 0.16, 1.16, 'Test', 'test@example.test', '5551234567', 'Calle prueba', 'transferencia', 'en_verificacion')");
        $insert->execute(['user' => $fixtureUserIds['buyer-two'], 'folio' => 'WEB-T' . strtoupper(bin2hex(random_bytes(5)))]);
        $rejectId = (int) $pdo->lastInsertId();
        $missingReason = $request($adminUrl, 'POST', $adminSession['id'], ['action' => 'reject_transfer', 'order_id' => $rejectId], $adminSession['csrf']);
        $rejected = $request($adminUrl, 'POST', $adminSession['id'], ['action' => 'reject_transfer', 'order_id' => $rejectId, 'reason' => 'No se encontró el depósito'], $adminSession['csrf']);
        $query = $pdo->prepare('SELECT estado_pago, pagado_en FROM pedidos_clientes WHERE id = :id');
        $query->execute(['id' => $userTwo['transfer_order_id']]);
        $paid = $query->fetch();
        $query->execute(['id' => $rejectId]);
        $failed = $query->fetch();
        if ($verified['status'] !== 200 || $missingReason['status'] !== 422 || $rejected['status'] !== 200 ||
            $paid['estado_pago'] !== 'pagado' || $paid['pagado_en'] === null ||
            $failed['estado_pago'] !== 'fallido' || $failed['pagado_en'] !== null) {
            throw new RuntimeException('Transfer verification and rejection must persist correct payment states.');
        }
    });

    $run('cancels unpaid orders once and restores stock without allowing unpaid delivery', static function () use ($pdo, $request, $baseUrl, $adminSession, $userOffer, $validPayload, $initialStock): void {
        $pdo->exec('UPDATE pedidos_clientes SET creado_en = DATE_SUB(NOW(), INTERVAL 31 SECOND) WHERE id = ' . (int) $userOffer['pickup_order_id']);
        $payload = $validPayload($userOffer, 1);
        $payload['delivery_type'] = 'pickup';
        $payload['pickup_branch_id'] = (int) $pdo->query('SELECT id FROM sucursales WHERE activa = 1 LIMIT 1')->fetchColumn();
        $purchase = $request($baseUrl, 'POST', $userOffer['id'], $payload);
        $orderId = (int) ($purchase['json']['order']['id'] ?? 0);
        $stockAfterPurchase = $initialStock();
        $adminUrl = str_replace('client-orders.php', 'admin-store-operations.php', $baseUrl);
        $delivery = $request($adminUrl, 'POST', $adminSession['id'], ['action' => 'deliver_paid', 'order_id' => $orderId], $adminSession['csrf']);
        $cancel = $request($adminUrl, 'POST', $adminSession['id'], ['action' => 'cancel_order', 'order_id' => $orderId], $adminSession['csrf']);
        $again = $request($adminUrl, 'POST', $adminSession['id'], ['action' => 'cancel_order', 'order_id' => $orderId], $adminSession['csrf']);
        $confirm = $request($baseUrl, 'POST', $userOffer['id'], [
            'csrf_token' => $userOffer['csrf'], 'order_token' => $purchase['json']['order_token'] ?? '',
            'action' => 'confirm_pickup', 'order_id' => $orderId,
            'pickup_code' => $purchase['json']['order']['pickup']['code'] ?? '',
        ]);
        $query = $pdo->prepare('SELECT estado, estado_pago, pickup_status FROM pedidos_clientes WHERE id = :id');
        $query->execute(['id' => $orderId]);
        $order = $query->fetch();
        if ($purchase['status'] !== 200 || $delivery['status'] !== 409 || $cancel['status'] !== 200 || $again['status'] !== 200 ||
            $confirm['status'] !== 409 || $order['pickup_status'] !== 'pendiente' ||
            $order['estado'] !== 'cancelado' || $order['estado_pago'] !== 'fallido' || $initialStock() !== $stockAfterPurchase + 1) {
            throw new RuntimeException('Cancellation must restore stock once and reject unpaid delivery.');
        }
    });
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if ($triggerName !== '') {
        try {
            $pdo->exec('DROP TRIGGER `' . $triggerName . '`');
            $triggerName = '';
        } catch (Throwable) {
            $failures[] = 'isolated trigger cleanup';
            fwrite(STDERR, "FAIL isolated trigger cleanup\n");
        }
    }
    if ($fixtureUserIds !== []) {
        try {
            if ($testPromoIds !== []) {
                $ids = implode(',', array_map('intval', $testPromoIds));
                $pdo->exec('DELETE FROM promocion_productos WHERE promocion_id IN (' . $ids . ')');
                $pdo->exec('DELETE FROM promociones WHERE id IN (' . $ids . ')');
            }
            $placeholders = implode(', ', array_fill(0, count($fixtureUserIds), '?'));
            $deleteEvents = $pdo->prepare('DELETE e FROM pedido_pagos_eventos AS e INNER JOIN pedidos_clientes AS o ON o.id = e.pedido_id WHERE o.usuario_id IN (' . $placeholders . ')');
            $deleteEvents->execute(array_values($fixtureUserIds));
            $deleteDetails = $pdo->prepare(
                'DELETE d FROM pedido_detalle AS d
                 INNER JOIN pedidos_clientes AS o ON o.id = d.pedido_id
                 WHERE o.usuario_id IN (' . $placeholders . ')'
            );
            $deleteDetails->execute(array_values($fixtureUserIds));
            $deleteOrders = $pdo->prepare(
                'DELETE FROM pedidos_clientes WHERE usuario_id IN (' . $placeholders . ')'
            );
            $deleteOrders->execute(array_values($fixtureUserIds));
            $deleteUsers = $pdo->prepare('DELETE FROM usuarios WHERE id IN (' . $placeholders . ')');
            $deleteUsers->execute(array_values($fixtureUserIds));
            if ($productId !== null) {
                $deleteProduct = $pdo->prepare(
                    'DELETE FROM productos WHERE ' . product_catalog_identifier($productMap['id']) . ' = :product_id'
                );
                $deleteProduct->execute(['product_id' => $productId]);
            }
        } catch (Throwable) {
            $failures[] = 'isolated fixture cleanup';
            fwrite(STDERR, "FAIL isolated fixture cleanup\n");
        }
    }
}

fwrite(STDOUT, sprintf("%d checks, %d failures.\n", $checks, count($failures)));
exit($failures === [] ? 0 : 1);
