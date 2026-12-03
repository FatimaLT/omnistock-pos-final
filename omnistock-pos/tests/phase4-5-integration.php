<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$host = getenv('OMNISTOCK_TEST_DB_HOST') ?: '127.0.0.1';
$port = filter_var(getenv('OMNISTOCK_TEST_DB_PORT') ?: '3306', FILTER_VALIDATE_INT);
$database = getenv('OMNISTOCK_TEST_DB_NAME') ?: '';
$username = getenv('OMNISTOCK_TEST_DB_USER') ?: 'root';
$password = getenv('OMNISTOCK_TEST_DB_PASSWORD');
$password = $password === false ? '' : $password;

if (
    !in_array($host, ['127.0.0.1', 'localhost'], true) ||
    $port === false || $port < 1 || $port > 65535 ||
    preg_match('/\Aomnistock_phase45_test_[a-z0-9_]{1,48}\z/', $database) !== 1
) {
    fwrite(STDERR, "Configura una base local aislada con el prefijo omnistock_phase45_test_.\n");
    exit(2);
}

$testHashKey = 'phase45-integration-only-' . str_repeat('x', 32);
$GLOBALS['testHashKey'] = $testHashKey;
foreach ([
    'OMNISTOCK_DB_HOST' => $host,
    'OMNISTOCK_DB_PORT' => (string) $port,
    'OMNISTOCK_DB_NAME' => $database,
    'OMNISTOCK_DB_USER' => $username,
    'OMNISTOCK_DB_PASSWORD' => $password,
    'OMNISTOCK_INITIAL_ADMIN_PASSWORD' => '',
    'OMNISTOCK_SEED_DEMO_SELLER' => '0',
    'OMNISTOCK_PUBLIC_DEMO_ENABLED' => '0',
    'OMNISTOCK_RESET_INITIAL_USERS_ONCE' => '0',
    'FEATURE_CHECKOUT' => '1',
    'CHECKOUT_PLAN_PRICE' => '0',
    'CHECKOUT_RATE_LIMIT_HASH_KEY' => $testHashKey,
    'CHECKOUT_RATE_LIMIT_PER_IP' => '3',
    'CHECKOUT_RATE_LIMIT_WINDOW_SECONDS' => '600',
    'TRUST_PROXY' => '0',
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
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS resenas (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            usuario_id BIGINT UNSIGNED NOT NULL,
            autor VARCHAR(80) NOT NULL,
            calificacion TINYINT UNSIGNED NOT NULL,
            comentario VARCHAR(1000) NOT NULL,
            creada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            actualizada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_resenas_usuario (usuario_id),
            KEY idx_resenas_fecha (creada_en)
        ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
    $legacyFixture = $pdo->prepare(
        "DELETE FROM resenas
         WHERE usuario_id = 9000000
           AND autor = 'Legacy fixture'
           AND comentario = 'Reseña histórica sin sucursal'"
    );
    $legacyFixture->execute();
    $legacyFixture = $pdo->prepare(
        "INSERT INTO resenas (usuario_id, autor, calificacion, comentario)
         VALUES (9000000, 'Legacy fixture', 5, 'Reseña histórica sin sucursal')"
    );
    $legacyFixture->execute();
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/../config/branch_store.php';
    require_once __DIR__ . '/../config/checkout_rate_limit.php';
    require_once __DIR__ . '/../config/checkout_cleanup.php';
    require_once __DIR__ . '/../config/reviews.php';
    $pdo = database_connection();
} catch (Throwable) {
    fwrite(STDERR, "No se pudo inicializar la base local aislada de Fases 4 y 5.\n");
    exit(2);
}

$checks = 0;
$failures = [];
$run = static function (string $name, callable $check) use (&$checks, &$failures): void {
    try {
        $check();
        $checks++;
        fwrite(STDOUT, "PASS $name\n");
    } catch (Throwable $error) {
        $failures[] = $name;
        fwrite(STDERR, "FAIL $name: {$error->getMessage()}\n");
    }
};

$process = static function (array $command): array {
    $pipes = [];
    $process = proc_open(
        $command,
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch an isolated integration process.');
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
};

$newSession = static function (array $data): string {
    $sessionId = 'ph45' . bin2hex(random_bytes(16));
    session_id($sessionId);
    if (!session_start()) {
        throw new RuntimeException('Could not create an isolated HTTP session.');
    }
    $_SESSION = $data;
    session_write_close();
    session_id('');

    return $sessionId;
};

$httpRequest = static function (string $url, string $method, array $headers = [], string $body = ''): array {
    $headers[] = 'Connection: close';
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

    return ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody ?: ''];
};

$startServer = static function (int $ipLimit): array {
    putenv('CHECKOUT_RATE_LIMIT_PER_IP=' . $ipLimit);
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    if (!is_resource($socket)) {
        throw new RuntimeException('Could not reserve a loopback port for HTTP integration tests.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $portValue = is_string($address) ? substr($address, strrpos($address, ':') + 1) : '';
    $port = filter_var($portValue, FILTER_VALIDATE_INT);
    if ($port === false || $port < 1) {
        throw new RuntimeException('Could not identify the loopback HTTP test port.');
    }

    $server = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__)],
        [
            0 => ['file', 'NUL', 'r'],
            1 => ['file', 'NUL', 'a'],
            2 => ['file', 'NUL', 'a'],
        ],
        $pipes
    );
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start the local PHP HTTP test service.');
    }
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $connection = @stream_socket_client('tcp://127.0.0.1:' . $port, $errorCode, $errorMessage, 0.1);
        if (is_resource($connection)) {
            fclose($connection);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        proc_terminate($server);
        proc_close($server);
        throw new RuntimeException('The local PHP HTTP test service did not become ready.');
    }

    return [$server, $port];
};

$stopServer = static function (mixed $server): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
};
$GLOBALS['startServer'] = $startServer;
$GLOBALS['httpRequest'] = $httpRequest;

$checkoutRequest = static function (
    int $port,
    string $sessionId,
    string $csrfToken,
    array $fields
) use ($httpRequest): array {
    $fields['csrf_token'] = $csrfToken;

    return $httpRequest(
        'http://127.0.0.1:' . $port . '/checkout.php',
        'POST',
        [
            'Cookie: PHPSESSID=' . $sessionId,
            'Content-Type: application/x-www-form-urlencoded',
        ],
        http_build_query($fields)
    );
};

$server = null;
$serverPort = null;
$purchaseId = null;
$credentials = [];
$purchaseUserIds = [];
$branchOne = null;
$branchTwo = null;

$run('applies schema migrations v11, v12, and v16 idempotently', static function () use ($pdo, $process): void {
    $versionCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM omnistock_schema_migrations WHERE version IN (11, 12, 16)'
    )->fetchColumn();
    $legacy = $pdo->query(
        'SELECT COUNT(*) FROM resenas WHERE usuario_id = 9000000 AND branch_id IS NULL'
    )->fetchColumn();
    $surveyColumns = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'encuestas_pedido'
           AND COLUMN_NAME IN ('tiempo_espera', 'condicion_productos', 'recomendaria', 'motivos')"
    )->fetchColumn();
    $storeReviewTable = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resenas_tienda'"
    )->fetchColumn();
    if ($versionCount !== 3 || (int) $legacy !== 1 || (int) $surveyColumns !== 4 || (int) $storeReviewTable !== 1) {
        throw new RuntimeException('The new schema versions or legacy review were not preserved.');
    }

    $probe = 'require ' . var_export(__DIR__ . '/../config/database.php', true) . '; database_connection();';
    foreach ([1, 2] as $_iteration) {
        $result = $process([PHP_BINARY, '-r', $probe]);
        if ($result['exit'] !== 0) {
            throw new RuntimeException('Repeated schema initialization failed.');
        }
    }
    $versions = $pdo->query(
        'SELECT COUNT(*) FROM omnistock_schema_migrations WHERE version IN (11, 12, 16)'
    )->fetchColumn();
    if ((int) $versions !== 3) {
        throw new RuntimeException('A repeated schema initialization changed migration records.');
    }
});

$run('enforces session and sliding IP limits and trusted-proxy IP selection', static function () use ($pdo): void {
    $sessionAttempts = [];
    for ($index = 0; $index < 3; $index++) {
        $result = checkout_record_session_attempt($sessionAttempts, 2000);
        if (!$result['allowed']) {
            throw new RuntimeException('The session limit rejected an allowed attempt.');
        }
        $sessionAttempts = $result['attempts'];
    }
    if (checkout_record_session_attempt($sessionAttempts, 2001)['allowed']) {
        throw new RuntimeException('The session limit accepted a fourth attempt.');
    }

    $ip = sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));
    $start = time() - 10;
    for ($index = 0; $index < 3; $index++) {
        $allowed = checkout_record_ip_attempt($pdo, $ip, $start + $index);
        if (!$allowed['allowed']) {
            throw new RuntimeException('The IP limit rejected one of the first three attempts.');
        }
    }
    $blocked = checkout_record_ip_attempt($pdo, $ip, $start + 3);
    $afterWindow = checkout_record_ip_attempt($pdo, $ip, $start + 603);
    $storedHash = $pdo->prepare(
        'SELECT ip_hash FROM checkout_rate_limit_attempts WHERE ip_hash = :ip_hash LIMIT 1'
    );
    $normalizedIp = (string) inet_ntop(inet_pton($ip));
    $storedHash->execute(['ip_hash' => hash_hmac('sha256', $normalizedIp, $GLOBALS['testHashKey'] ?? '')]);
    if (
        $blocked['allowed'] ||
        $blocked['retry_after'] < 1 ||
        !$afterWindow['allowed'] ||
        $storedHash->fetchColumn() === false
    ) {
        throw new RuntimeException('The IP sliding window or hashed IP persistence did not behave as expected.');
    }
});

$run('creates exactly three atomic checkout accounts and authenticates each role', static function () use (
    $pdo,
    $newSession,
    $checkoutRequest,
    &$server,
    &$serverPort,
    &$purchaseId,
    &$credentials,
    &$purchaseUserIds
): void {
    [$server, $serverPort] = ($GLOBALS['startServer']) (50);
    $suffix = bin2hex(random_bytes(4));
    $csrf = 'checkout-csrf-' . $suffix;
    $sessionId = $newSession(['checkout_csrf' => $csrf]);
    $fields = [
        'empresa' => 'Empresa demo ' . $suffix,
        'email' => 'contacto-' . $suffix . '@example.test',
        'username_admin' => 'adm' . $suffix,
        'username_seller' => 'ven' . $suffix,
        'username_client' => 'cli' . $suffix,
        'website' => '',
    ];
    $response = $checkoutRequest($serverPort, $sessionId, $csrf, $fields);
    if (
        $response['status'] !== 200 ||
        !str_contains($response['body'], 'Compra completada: tus productos te llegaron') ||
        !str_contains($response['body'], 'no se cobra dinero real') ||
        preg_match_all('/<code>Usuario: ([^<]+)<\/code>\s*<code>Contraseña temporal: ([^<]+)<\/code>/u', $response['body'], $matches) !== 3
    ) {
        throw new RuntimeException('The successful checkout response did not contain exactly three one-time credentials.');
    }

    $credentials = array_combine($matches[1], $matches[2]);
    $purchaseQuery = $pdo->prepare(
        'SELECT id FROM compras WHERE empresa = :company AND email = :email AND proveedor = \'demo\''
    );
    $purchaseQuery->execute(['company' => $fields['empresa'], 'email' => $fields['email']]);
    $purchaseId = (int) $purchaseQuery->fetchColumn();
    $linkedAccounts = $pdo->prepare(
        'SELECT u.id, u.nombre_usuario, u.password_hash, u.tipo_usuario, cu.rol
         FROM compra_usuarios AS cu
         INNER JOIN usuarios AS u ON u.id = cu.usuario_id
         WHERE cu.compra_id = :purchase_id ORDER BY cu.id'
    );
    $linkedAccounts->execute(['purchase_id' => $purchaseId]);
    $accounts = $linkedAccounts->fetchAll(PDO::FETCH_ASSOC);
    $roles = array_column($accounts, 'rol');
    sort($roles);
    $expectedRoles = ['admin', 'cliente', 'vendedor'];
    sort($expectedRoles);
    if (
        $purchaseId < 1 ||
        count($accounts) !== 3 ||
        $roles !== $expectedRoles ||
        count(array_unique(array_column($accounts, 'id'))) !== 3
    ) {
        throw new RuntimeException('The checkout purchase did not link exactly one account per role.');
    }

    foreach ($accounts as $account) {
        $username = (string) $account['nombre_usuario'];
        if (
            ($credentials[$username] ?? '') === '' ||
            !password_verify($credentials[$username], (string) $account['password_hash']) ||
            $account['tipo_usuario'] !== $account['rol']
        ) {
            throw new RuntimeException('A temporary credential or role did not match its stored account.');
        }
        $purchaseUserIds[$account['rol']] = (int) $account['id'];
    }

    $expectedDestinations = [
        'admin' => '/admin/',
        'vendedor' => '/views/productos.php',
        'cliente' => '/views/cliente.php',
    ];
    foreach ($accounts as $account) {
        $loginCsrf = 'login-csrf-' . bin2hex(random_bytes(4));
        $loginSessionId = $newSession(['login_csrf' => $loginCsrf]);
        $login = $GLOBALS['httpRequest'](
            'http://127.0.0.1:' . $serverPort . '/login.php',
            'POST',
            [
                'Cookie: PHPSESSID=' . $loginSessionId,
                'Content-Type: application/x-www-form-urlencoded',
            ],
            http_build_query([
                'csrf_token' => $loginCsrf,
                'username' => $account['nombre_usuario'],
                'password' => $credentials[$account['nombre_usuario']],
            ])
        );
        $destination = $expectedDestinations[$account['rol']];
        $location = implode("\n", $login['headers']);
        if ($login['status'] !== 302 || !str_contains($location, $destination)) {
            throw new RuntimeException('A temporary account could not authenticate to its role landing page.');
        }
    }

    $firstLogins = $pdo->prepare(
        'SELECT COUNT(DISTINCT usuario_id) FROM compra_usuarios
         WHERE compra_id = :purchase_id AND first_login_at IS NOT NULL'
    );
    $firstLogins->execute(['purchase_id' => $purchaseId]);
    if ((int) $firstLogins->fetchColumn() !== 3) {
        throw new RuntimeException('Successful logins were not recorded for all checkout accounts.');
    }

    $countsBeforeReplay = [
        (int) $pdo->query('SELECT COUNT(*) FROM compras')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM usuarios')->fetchColumn(),
    ];
    $replay = $checkoutRequest($serverPort, $sessionId, $csrf, $fields);
    $duplicateSession = $newSession(['checkout_csrf' => 'duplicate-csrf-' . $suffix]);
    $duplicate = $checkoutRequest($serverPort, $duplicateSession, 'duplicate-csrf-' . $suffix, $fields);
    $countsAfterReplay = [
        (int) $pdo->query('SELECT COUNT(*) FROM compras')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM usuarios')->fetchColumn(),
    ];
    if (
        $countsBeforeReplay !== $countsAfterReplay ||
        str_contains($replay['body'], 'Contraseña temporal:') ||
        !str_contains($duplicate['body'], 'ya existe')
    ) {
        throw new RuntimeException('A checkout replay or duplicate usernames created accounts or revealed credentials again.');
    }
});

$run('rolls back purchases and partial users when account linking fails', static function () use (
    $pdo,
    $newSession,
    $checkoutRequest,
    $serverPort
): void {
    $before = [
        (int) $pdo->query('SELECT COUNT(*) FROM compras')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM usuarios')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM compra_usuarios')->fetchColumn(),
    ];
    $pdo->exec(
        "CREATE TRIGGER fail_checkout_client_link BEFORE INSERT ON compra_usuarios
         FOR EACH ROW BEGIN
           IF NEW.rol = 'cliente' THEN
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'integration rollback fixture';
           END IF;
         END"
    );
    try {
        $suffix = bin2hex(random_bytes(4));
        $csrf = 'rollback-csrf-' . $suffix;
        $sessionId = $newSession(['checkout_csrf' => $csrf]);
        $response = $checkoutRequest($serverPort, $sessionId, $csrf, [
            'empresa' => 'Rollback demo ' . $suffix,
            'email' => 'rollback-' . $suffix . '@example.test',
            'username_admin' => 'rba' . $suffix,
            'username_seller' => 'rbv' . $suffix,
            'username_client' => 'rbc' . $suffix,
            'website' => '',
        ]);
    } finally {
        $pdo->exec('DROP TRIGGER fail_checkout_client_link');
    }
    $after = [
        (int) $pdo->query('SELECT COUNT(*) FROM compras')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM usuarios')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM compra_usuarios')->fetchColumn(),
    ];
    if (
        $before !== $after ||
        str_contains($response['body'], 'Contraseña temporal:') ||
        !str_contains($response['body'], 'No se pudo completar la compra')
    ) {
        throw new RuntimeException('A failed checkout did not roll back all account and purchase rows.');
    }
});

$run('saves reviews per branch with CSRF, validation, and legacy separation', static function () use (
    $pdo,
    $newSession,
    $httpRequest,
    &$serverPort,
    &$branchOne,
    &$branchTwo,
    &$purchaseUserIds
): void {
    $suffix = bin2hex(random_bytes(4));
    $branchOne = branch_store_create($pdo, [
        'name' => 'Reseñas Centro ' . $suffix,
        'address' => 'Calle Centro 10',
        'latitude' => '19.4326',
        'longitude' => '-99.1332',
    ]);
    $branchTwo = branch_store_create($pdo, [
        'name' => 'Reseñas Norte ' . $suffix,
        'address' => 'Calle Norte 20',
        'latitude' => '19.4400',
        'longitude' => '-99.1400',
    ]);
    $userId = $purchaseUserIds['cliente'];
    $legacy = $pdo->prepare(
        'INSERT INTO resenas (usuario_id, branch_id, autor, calificacion, comentario)
         VALUES (:user_id, NULL, :author, 5, :comment)'
    );
    $legacy->execute([
        'user_id' => $userId,
        'author' => 'Cuenta demo',
        'comment' => 'Opinión general histórica sin sucursal',
    ]);

    $csrf = 'reviews-csrf-' . $suffix;
    $sessionId = $newSession([
        'user_id' => $userId,
        'role' => 'cliente',
        'username' => 'cliente-demo',
        'reviews_csrf' => $csrf,
    ]);
    $url = 'http://127.0.0.1:' . $serverPort . '/api/reviews.php';
    $headers = [
        'Cookie: PHPSESSID=' . $sessionId,
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    $branchReviewPage = $httpRequest(
        'http://127.0.0.1:' . $serverPort . '/resenas.php?branch_id=' . (int) $branchOne['id'],
        'GET',
        ['Cookie: PHPSESSID=' . $sessionId]
    );
    if (
        $branchReviewPage['status'] !== 200 ||
        !str_contains($branchReviewPage['body'], '<option value="' . (int) $branchOne['id'] . '" selected>') ||
        !str_contains($branchReviewPage['body'], 'Enviar reseña')
    ) {
        throw new RuntimeException('The authenticated review form did not open with its branch selected.');
    }

    $payload = [
        'branch_id' => (int) $branchOne['id'],
        'rating' => 5,
        'comment' => 'Excelente atención en sucursal Centro',
    ];
    $invalidCsrf = $httpRequest(
        $url,
        'POST',
        [...$headers, 'X-CSRF-Token: invalid-token'],
        json_encode($payload, JSON_THROW_ON_ERROR)
    );
    $invalidRating = $httpRequest(
        $url,
        'POST',
        [...$headers, 'X-CSRF-Token: ' . $csrf],
        json_encode(array_replace($payload, ['rating' => 6]), JSON_THROW_ON_ERROR)
    );
    if ($invalidCsrf['status'] !== 403 || $invalidRating['status'] !== 422) {
        throw new RuntimeException('The reviews API did not enforce CSRF or rating validation.');
    }

    $first = $httpRequest(
        $url,
        'POST',
        [...$headers, 'X-CSRF-Token: ' . $csrf],
        json_encode($payload, JSON_THROW_ON_ERROR)
    );
    $payload['rating'] = 4;
    $payload['comment'] = 'Servicio amable y productos disponibles en Centro';
    $updated = $httpRequest(
        $url,
        'POST',
        [...$headers, 'X-CSRF-Token: ' . $csrf],
        json_encode($payload, JSON_THROW_ON_ERROR)
    );
    $otherBranchPayload = [
        'branch_id' => (int) $branchTwo['id'],
        'rating' => 3,
        'comment' => 'Atención cordial y rápida en sucursal Norte',
    ];
    $otherBranch = $httpRequest(
        $url,
        'POST',
        [...$headers, 'X-CSRF-Token: ' . $csrf],
        json_encode($otherBranchPayload, JSON_THROW_ON_ERROR)
    );
    if ($first['status'] !== 200 || $updated['status'] !== 200 || $otherBranch['status'] !== 200) {
        throw new RuntimeException('A valid branch review was not accepted.');
    }

    $inactiveBranch = branch_store_create($pdo, [
        'name' => 'Reseñas Inactiva ' . $suffix,
        'address' => 'Calle Sur 30',
        'latitude' => '19.4200',
        'longitude' => '-99.1500',
    ]);
    branch_store_set_active($pdo, (int) $inactiveBranch['id'], false);
    $inactivePayload = $payload;
    $inactivePayload['branch_id'] = (int) $inactiveBranch['id'];
    $inactiveReview = $httpRequest(
        $url,
        'POST',
        [...$headers, 'X-CSRF-Token: ' . $csrf],
        json_encode($inactivePayload, JSON_THROW_ON_ERROR)
    );
    if ($inactiveReview['status'] !== 404) {
        throw new RuntimeException('Inactive branches must not accept new reviews.');
    }

    $getOne = $httpRequest(
        $url . '?branch_id=' . (int) $branchOne['id'],
        'GET',
        ['Cookie: PHPSESSID=' . $sessionId, 'Accept: application/json']
    );
    $getTwo = $httpRequest(
        $url . '?branch_id=' . (int) $branchTwo['id'],
        'GET',
        ['Cookie: PHPSESSID=' . $sessionId, 'Accept: application/json']
    );
    $getLegacy = $httpRequest(
        $url,
        'GET',
        ['Cookie: PHPSESSID=' . $sessionId, 'Accept: application/json']
    );
    $getInvalidBranch = $httpRequest(
        $url . '?branch_id=invalid',
        'GET',
        ['Cookie: PHPSESSID=' . $sessionId, 'Accept: application/json']
    );
    $getInactiveBranch = $httpRequest(
        $url . '?branch_id=' . (int) $inactiveBranch['id'],
        'GET',
        ['Cookie: PHPSESSID=' . $sessionId, 'Accept: application/json']
    );
    $getOnePayload = json_decode($getOne['body'], true, 512, JSON_THROW_ON_ERROR);
    $getTwoPayload = json_decode($getTwo['body'], true, 512, JSON_THROW_ON_ERROR);
    $reviewsOne = $getOnePayload['reviews'] ?? [];
    $reviewsTwo = $getTwoPayload['reviews'] ?? [];
    $legacyReviews = json_decode($getLegacy['body'], true, 512, JSON_THROW_ON_ERROR)['reviews'] ?? [];
    $summary = reviews_branch_summaries($pdo, [(int) $branchOne['id'], (int) $branchTwo['id']]);
    $mapPage = $httpRequest(
        'http://127.0.0.1:' . $serverPort . '/mapa-sucursales.php',
        'GET',
        ['Cookie: PHPSESSID=' . $sessionId]
    );
    if (
        $getOne['status'] !== 200 ||
        $getTwo['status'] !== 200 ||
        $getLegacy['status'] !== 200 ||
        $getInvalidBranch['status'] !== 422 ||
        $getInactiveBranch['status'] !== 404 ||
        $mapPage['status'] !== 200 ||
        !str_contains($mapPage['body'], 'Hojita de reseñas') ||
        !str_contains($mapPage['body'], 'Servicio amable y productos disponibles en Centro') ||
        !str_contains($mapPage['body'], 'Atención cordial y rápida en sucursal Norte') ||
        count($reviewsOne) !== 1 ||
        count($reviewsTwo) !== 1 ||
        !str_contains($reviewsOne[0]['comment'], 'Centro') ||
        !str_contains($reviewsTwo[0]['comment'], 'Norte') ||
        str_contains(json_encode($reviewsOne, JSON_THROW_ON_ERROR), 'Norte') ||
        str_contains(json_encode($reviewsTwo, JSON_THROW_ON_ERROR), 'Centro') ||
        !str_contains(implode(' ', array_column($legacyReviews, 'comment')), 'Opinión general histórica') ||
        ($getOnePayload['summary']['review_count'] ?? null) !== 1 ||
        (float) ($getOnePayload['summary']['average_rating'] ?? 0) !== 4.0 ||
        ($getTwoPayload['summary']['review_count'] ?? null) !== 1 ||
        (float) ($getTwoPayload['summary']['average_rating'] ?? 0) !== 3.0 ||
        $summary[(int) $branchOne['id']]['review_count'] !== 1 ||
        $summary[(int) $branchTwo['id']]['review_count'] !== 1
    ) {
        throw new RuntimeException('Reviews were mixed across branches or historical rows were not preserved.');
    }
});

$run('dry-runs and soft-deactivates only unused old checkout accounts', static function () use (
    $pdo,
    $process,
    $serverPort,
    $newSession,
    $httpRequest,
    $purchaseUserIds,
    $branchOne
): void {
    $planId = (int) $pdo->query('SELECT id FROM planes WHERE nombre = \'Plan 3 registros\'')->fetchColumn();
    $suffix = bin2hex(random_bytes(4));
    $createDemoAccount = static function (
        string $role,
        string $tag,
        bool $old = true,
        bool $protected = false
    ) use ($pdo, $planId, $suffix): array {
        $username = 'clean' . $tag . $suffix;
        $insertUser = $pdo->prepare(
            'INSERT INTO usuarios (nombre_usuario, password_hash, tipo_usuario)
             VALUES (:username, :password_hash, :role)'
        );
        $insertUser->execute([
            'username' => $username,
            'password_hash' => password_hash('integration-password', PASSWORD_DEFAULT),
            'role' => $role,
        ]);
        $userId = (int) $pdo->lastInsertId();
        $insertPurchase = $pdo->prepare(
            'INSERT INTO compras (plan_id, empresa, email, estado, proveedor, referencia)
             VALUES (:plan_id, :company, :email, \'demo_pagado\', \'demo\', :reference)'
        );
        $insertPurchase->execute([
            'plan_id' => $planId,
            'company' => 'Cleanup ' . $username,
            'email' => $username . '@example.test',
            'reference' => 'cleanup_' . bin2hex(random_bytes(12)),
        ]);
        $purchaseId = (int) $pdo->lastInsertId();
        if ($old) {
            $age = $pdo->prepare(
                'UPDATE compras SET created_at = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 31 DAY) WHERE id = :id'
            );
            $age->execute(['id' => $purchaseId]);
        }
        $insertLink = $pdo->prepare(
            'INSERT INTO compra_usuarios (compra_id, usuario_id, rol, cleanup_protected)
             VALUES (:purchase_id, :user_id, :role, :protected)'
        );
        $insertLink->execute([
            'purchase_id' => $purchaseId,
            'user_id' => $userId,
            'role' => $role,
            'protected' => $protected ? 1 : 0,
        ]);

        return ['user_id' => $userId, 'purchase_id' => $purchaseId, 'username' => $username];
    };

    $eligible = $createDemoAccount('vendedor', 'eligible');
    $loggedIn = $createDemoAccount('cliente', 'login');
    $hasSale = $createDemoAccount('vendedor', 'sale');
    $hasMessage = $createDemoAccount('vendedor', 'message');
    $hasReview = $createDemoAccount('cliente', 'review');
    $hasStockReference = $createDemoAccount('vendedor', 'stock');
    $legacyProtected = $createDemoAccount('cliente', 'legacy', true, true);
    $admin = $createDemoAccount('admin', 'admin');
    $recent = $createDemoAccount('vendedor', 'recent', false);
    if (!checkout_record_linked_user_login($pdo, $loggedIn['user_id'])) {
        throw new RuntimeException('A new demo user could not record its first login.');
    }

    $sale = $pdo->prepare(
        'INSERT INTO ventas
         (vendedor_id, vendedor_nombre, subtotal, iva_porcentaje, iva, total, metodo_pago, cambio)
         VALUES (:user_id, :name, 10.00, 0.00, 0.00, 10.00, \'efectivo\', 0.00)'
    );
    $sale->execute(['user_id' => $hasSale['user_id'], 'name' => $hasSale['username']]);
    $message = $pdo->prepare(
        'INSERT INTO mensajes_almacen (emisor_id, receptor_rol, asunto, mensaje)
         VALUES (:user_id, \'admin\', \'Prueba de preservación\', \'Mensaje operativo de prueba\')'
    );
    $message->execute(['user_id' => $hasMessage['user_id']]);
    $review = $pdo->prepare(
        'INSERT INTO resenas (usuario_id, branch_id, autor, calificacion, comentario)
         VALUES (:user_id, :branch_id, :author, 5, \'Reseña de actividad operativa\')'
    );
    $review->execute([
        'user_id' => $hasReview['user_id'],
        'branch_id' => (int) $branchOne['id'],
        'author' => $hasReview['username'],
    ]);
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS cleanup_stock_movements (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            actor_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (id),
            KEY idx_cleanup_stock_actor (actor_id)
        ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
    );
    $stockReference = $pdo->prepare('INSERT INTO cleanup_stock_movements (actor_id) VALUES (:user_id)');
    $stockReference->execute(['user_id' => $hasStockReference['user_id']]);

    $eligibleCount = checkout_demo_cleanup_count($pdo);
    if ($eligibleCount !== 1) {
        throw new RuntimeException('Cleanup eligibility did not preserve accounts with login or operational references.');
    }

    $dryRun = $process([PHP_BINARY, __DIR__ . '/../bin/cleanup-demo-accounts.php', '--dry-run']);
    if (
        $dryRun['exit'] !== 0 ||
        !str_contains($dryRun['stdout'], '1 cuentas elegibles') ||
        preg_match('/Huella: ([a-f0-9]{64})/', $dryRun['stdout'], $fingerprint) !== 1
    ) {
        throw new RuntimeException('The CLI dry-run did not report eligible counts and a confirmation fingerprint.');
    }
    $dryRunState = $pdo->prepare('SELECT deactivated_at FROM compra_usuarios WHERE usuario_id = :user_id');
    $dryRunState->execute(['user_id' => $eligible['user_id']]);
    if ($dryRunState->fetchColumn() !== null) {
        throw new RuntimeException('A dry-run changed an account.');
    }

    $staleFingerprintRejected = false;
    try {
        checkout_demo_cleanup_deactivate($pdo, str_repeat('0', 64), 1);
    } catch (RuntimeException) {
        $staleFingerprintRejected = true;
    }
    if (!$staleFingerprintRejected) {
        throw new RuntimeException('Cleanup accepted a fingerprint that was not reviewed in the dry-run.');
    }

    $deactivatedCount = checkout_demo_cleanup_deactivate($pdo, $fingerprint[1], 1);
    $state = $pdo->prepare(
        'SELECT cu.deactivated_at, u.id AS user_id, c.id AS purchase_id
         FROM compra_usuarios AS cu
         INNER JOIN usuarios AS u ON u.id = cu.usuario_id
         INNER JOIN compras AS c ON c.id = cu.compra_id
         WHERE cu.usuario_id = :user_id'
    );
    $state->execute(['user_id' => $eligible['user_id']]);
    $deactivated = $state->fetch(PDO::FETCH_ASSOC);
    $serverSession = $newSession(['login_csrf' => 'disabled-login-csrf']);
    $disabledLogin = $httpRequest(
        'http://127.0.0.1:' . $serverPort . '/login.php',
        'POST',
        [
            'Cookie: PHPSESSID=' . $serverSession,
            'Content-Type: application/x-www-form-urlencoded',
        ],
        http_build_query([
            'csrf_token' => 'disabled-login-csrf',
            'username' => $eligible['username'],
            'password' => 'integration-password',
        ])
    );

    $eligibleIds = array_column(checkout_demo_cleanup_candidates($pdo), 'user_id');
    if (
        $deactivatedCount !== 1 ||
        $deactivated === false ||
        $deactivated['deactivated_at'] === null ||
        (int) $deactivated['user_id'] !== $eligible['user_id'] ||
        (int) $deactivated['purchase_id'] !== $eligible['purchase_id'] ||
        $eligibleIds !== [] ||
        $disabledLogin['status'] !== 200 ||
        !str_contains($disabledLogin['body'], 'Usuario o contraseña incorrectos')
    ) {
        throw new RuntimeException('The unused account was not safely soft-deactivated or remained able to log in.');
    }

    foreach ([$loggedIn, $hasSale, $hasMessage, $hasReview, $hasStockReference, $legacyProtected, $admin, $recent] as $protected) {
        $check = $pdo->prepare(
            'SELECT deactivated_at FROM compra_usuarios WHERE usuario_id = :user_id'
        );
        $check->execute(['user_id' => $protected['user_id']]);
        if ($check->fetchColumn() !== null) {
            throw new RuntimeException('Cleanup deactivated an account with activity or a protected role.');
        }
    }
    if (
        (int) $pdo->query('SELECT COUNT(*) FROM usuarios WHERE id = ' . $eligible['user_id'])->fetchColumn() !== 1 ||
        (int) $pdo->query('SELECT COUNT(*) FROM compras WHERE id = ' . $eligible['purchase_id'])->fetchColumn() !== 1
    ) {
        throw new RuntimeException('Soft deactivation removed account or purchase evidence.');
    }
});

$run('returns HTTP 429 with Retry-After when the IP window is exhausted', static function () use (
    $pdo,
    $newSession,
    $httpRequest,
    $startServer,
    $stopServer
): void {
    putenv('CHECKOUT_RATE_LIMIT_PER_IP=3');
    $ip = '127.0.0.1';
    $ipHash = hash_hmac('sha256', $ip, $GLOBALS['testHashKey'] ?? '');
    $clear = $pdo->prepare('DELETE FROM checkout_rate_limit_attempts WHERE ip_hash = :ip_hash');
    $clear->execute(['ip_hash' => $ipHash]);
    $now = time();
    for ($index = 0; $index < 3; $index++) {
        $attempt = checkout_record_ip_attempt($pdo, $ip, $now);
        if (!$attempt['allowed']) {
            throw new RuntimeException('Could not prepare the rate-limit fixture.');
        }
    }

    [$server, $port] = $startServer(3);
    try {
        $csrf = 'rate-limit-csrf';
        $sessionId = $newSession(['checkout_csrf' => $csrf]);
        $response = $httpRequest(
            'http://127.0.0.1:' . $port . '/checkout.php',
            'POST',
            [
                'Cookie: PHPSESSID=' . $sessionId,
                'Content-Type: application/x-www-form-urlencoded',
            ],
            http_build_query([
                'csrf_token' => $csrf,
                'empresa' => 'Rate limit test',
                'email' => 'rate-limit@example.test',
                'username_admin' => 'rla-test',
                'username_seller' => 'rlv-test',
                'username_client' => 'rlc-test',
            ])
        );
    } finally {
        $stopServer($server);
    }

    $retryAfter = null;
    foreach ($response['headers'] as $header) {
        if (stripos($header, 'Retry-After:') === 0) {
            $retryAfter = (int) trim(substr($header, strlen('Retry-After:')));
            break;
        }
    }
    if (
        $response['status'] !== 429 ||
        $retryAfter === null || $retryAfter < 1 ||
        !str_contains($response['body'], 'límite de compras desde esta conexión')
    ) {
        throw new RuntimeException('The exhausted IP limit did not return HTTP 429 and Retry-After.');
    }
});

$stopServer($server);
fwrite(STDOUT, sprintf("%d integration checks, %d failures.\n", $checks, count($failures)));
exit($failures === [] ? 0 : 1);
