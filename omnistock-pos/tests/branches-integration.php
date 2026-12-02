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
    preg_match('/\Aomnistock_branch_test_[a-z0-9_]{1,48}\z/', $database) !== 1
) {
    fwrite(STDERR, "Configure una base local aislada con el prefijo omnistock_branch_test_.\n");
    exit(2);
}

require_once __DIR__ . '/../config/branch_store.php';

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
} catch (Throwable) {
    fwrite(STDERR, "No se pudo conectar a la base local aislada de pruebas.\n");
    exit(2);
}

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS sucursales (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        nombre VARCHAR(120) NOT NULL,
        direccion VARCHAR(255) NOT NULL,
        latitud DECIMAL(10,7) NOT NULL,
        longitud DECIMAL(10,7) NOT NULL,
        activa BOOLEAN NOT NULL DEFAULT TRUE,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_sucursales_activa (activa)
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
);
$pdo->exec('DELETE FROM sucursales');

$checks = 0;
$failures = [];
$run = static function (string $name, callable $check) use (&$checks, &$failures): void {
    try {
        $check();
        $checks++;
        fwrite(STDOUT, "PASS $name\n");
    } catch (Throwable) {
        $failures[] = $name;
        fwrite(STDERR, "FAIL $name\n");
    }
};

$validBranch = static fn(string $name, string $address): array => [
    'name' => $name,
    'address' => $address,
    'latitude' => '19.4326',
    'longitude' => '-99.1332',
];

$expectDuplicate = static function (callable $operation, bool $expectedActive, ?int $expectedId = null): void {
    try {
        $operation();
    } catch (BranchDuplicateException $exception) {
        if (
            (bool) $exception->existingBranch['active'] !== $expectedActive ||
            ($expectedId !== null && (int) $exception->existingBranch['id'] !== $expectedId)
        ) {
            throw new RuntimeException('Unexpected duplicate branch details.');
        }
        return;
    }

    throw new RuntimeException('Expected a duplicate branch rejection.');
};

try {
    $run('rejects an exact duplicate', static function () use ($pdo, $validBranch, $expectDuplicate): void {
        $branch = branch_store_create($pdo, $validBranch('Sucursal Demo', 'Av. Centro 10'));
        $expectDuplicate(
            static fn() => branch_store_create($pdo, $validBranch('Sucursal Demo', 'Av. Centro 10')),
            true,
            (int) $branch['id']
        );
    });

    $run('rejects duplicates regardless of case, accents, or repeated spaces', static function () use ($pdo, $validBranch, $expectDuplicate): void {
        $branch = branch_store_create($pdo, $validBranch('Sucursal Café', 'Av. Niño 12'));
        $expectDuplicate(
            static fn() => branch_store_create($pdo, $validBranch('sUcUrSaL cAfE', 'AV. NINO 12')),
            true,
            (int) $branch['id']
        );
        $expectDuplicate(
            static fn() => branch_store_create($pdo, $validBranch('  Sucursal   Café ', ' Av.   Niño 12 ')),
            true,
            (int) $branch['id']
        );
    });

    $run('allows the same name at a different address', static function () use ($pdo, $validBranch): void {
        branch_store_create($pdo, $validBranch('Sucursal Centro', 'Av. Centro 1'));
        $second = branch_store_create($pdo, $validBranch('Sucursal Centro', 'Av. Centro 2'));
        if ($second['address'] !== 'Av. Centro 2') {
            throw new RuntimeException('A different address should be allowed.');
        }
    });

    $run('reports an inactive duplicate and reactivates that branch', static function () use ($pdo, $validBranch, $expectDuplicate): void {
        $branch = branch_store_create($pdo, $validBranch('Sucursal Inactiva', 'Calle Norte 5'));
        branch_store_set_active($pdo, (int) $branch['id'], false);
        $expectDuplicate(
            static fn() => branch_store_create($pdo, $validBranch('Sucursal Inactiva', 'Calle Norte 5')),
            false,
            (int) $branch['id']
        );

        $reactivated = branch_store_set_active($pdo, (int) $branch['id'], true);
        if (!$reactivated['active']) {
            throw new RuntimeException('The existing inactive branch should be reactivated.');
        }
    });

    $run('edits branches and excludes the branch itself from duplicate checks', static function () use ($pdo, $validBranch): void {
        $branch = branch_store_create($pdo, $validBranch('Sucursal Edición', 'Calle Uno 1'));
        $updated = branch_store_update($pdo, (int) $branch['id'], $validBranch('Sucursal Edición', 'Calle Dos 2'));
        if ($updated['address'] !== 'Calle Dos 2') {
            throw new RuntimeException('The branch edit was not saved.');
        }
    });

    $run('does not list inactive branches for public branch consumers', static function () use ($pdo, $validBranch): void {
        $branch = branch_store_create($pdo, $validBranch('Sucursal Oculta', 'Calle Sur 7'));
        branch_store_set_active($pdo, (int) $branch['id'], false);
        $activeIds = array_column(branch_store_list($pdo), 'id');
        $allIds = array_column(branch_store_list($pdo, true), 'id');
        if (in_array((int) $branch['id'], $activeIds, true) || !in_array((int) $branch['id'], $allIds, true)) {
            throw new RuntimeException('Inactive branches must be hidden unless explicitly requested.');
        }
    });

    $run('filters inactive branches from the API for administrators', static function () use ($pdo, $validBranch): void {
        $inactive = branch_store_create($pdo, $validBranch('Sucursal API Inactiva', 'Calle Este 8'));
        branch_store_set_active($pdo, (int) $inactive['id'], false);
        $active = branch_store_create($pdo, $validBranch('Sucursal API Activa', 'Calle Oeste 9'));
        $apiPath = var_export(__DIR__ . '/../api/branches.php', true);
        $probe = 'session_id(bin2hex(random_bytes(16))); session_start();'
            . '$_SESSION["user_id"] = 1; $_SESSION["role"] = "admin"; $_SESSION["username"] = "integration-test";'
            . 'putenv("FEATURE_BRANCH_ADMIN=1");'
            . 'putenv("OMNISTOCK_DB_HOST=" . getenv("OMNISTOCK_TEST_DB_HOST"));'
            . 'putenv("OMNISTOCK_DB_PORT=" . getenv("OMNISTOCK_TEST_DB_PORT"));'
            . 'putenv("OMNISTOCK_DB_NAME=" . getenv("OMNISTOCK_TEST_DB_NAME"));'
            . 'putenv("OMNISTOCK_DB_USER=" . getenv("OMNISTOCK_TEST_DB_USER"));'
            . 'putenv("OMNISTOCK_DB_PASSWORD=" . (getenv("OMNISTOCK_TEST_DB_PASSWORD") ?: ""));'
            . '$_SERVER["REQUEST_METHOD"] = "GET";'
            . 'require ' . $apiPath . ';';
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-r', $probe],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not launch the branch API listing probe.');
        }

        fclose($pipes[0]);
        $body = stream_get_contents($pipes[1]) ?: '';
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('The branch API listing probe failed.');
        }

        $payload = json_decode($body, true);
        $listedIds = is_array($payload) && is_array($payload['branches'] ?? null)
            ? array_column($payload['branches'], 'id')
            : [];
        if (
            !in_array((int) $active['id'], $listedIds, true) ||
            in_array((int) $inactive['id'], $listedIds, true)
        ) {
            throw new RuntimeException('The branch API must only return active branches.');
        }
    });

    $run('serializes simultaneous duplicate submissions', static function () use ($pdo, $validBranch): void {
        $pdo->exec('DELETE FROM sucursales');
        $branchStorePath = var_export(__DIR__ . '/../config/branch_store.php', true);
        $worker = 'require ' . $branchStorePath . ';'
            . '$pdo = new PDO("mysql:host=" . getenv("OMNISTOCK_TEST_DB_HOST")'
            . ' . ";port=" . getenv("OMNISTOCK_TEST_DB_PORT")'
            . ' . ";dbname=" . getenv("OMNISTOCK_TEST_DB_NAME")'
            . ' . ";charset=utf8mb4", getenv("OMNISTOCK_TEST_DB_USER"),'
            . 'getenv("OMNISTOCK_TEST_DB_PASSWORD") ?: "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);'
            . 'usleep(250000);'
            . 'try { branch_store_create($pdo, ' . var_export($validBranch('Concurrente Café', 'Av. Paralela 20'), true) . '); echo "created"; }'
            . 'catch (BranchDuplicateException) { echo "duplicate"; }';
        $processes = [];

        for ($index = 0; $index < 2; $index++) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, '-r', $worker],
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Could not launch simultaneous test request.');
            }
            fclose($pipes[0]);
            $processes[] = [$process, $pipes[1], $pipes[2]];
        }

        $outcomes = [];
        foreach ($processes as [$process, $stdout, $stderr]) {
            $outcomes[] = trim(stream_get_contents($stdout) ?: '');
            stream_get_contents($stderr);
            fclose($stdout);
            fclose($stderr);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('A simultaneous test request failed.');
            }
        }
        sort($outcomes);
        if ($outcomes !== ['created', 'duplicate'] || (int) $pdo->query('SELECT COUNT(*) FROM sucursales')->fetchColumn() !== 1) {
            throw new RuntimeException('Concurrent submits must create exactly one branch.');
        }
    });

    $run('requires admin role and valid CSRF for API mutations', static function (): void {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('API authorization probes require proc_open.');
        }

        $apiPath = var_export(__DIR__ . '/../api/branches.php', true);
        $runProbe = static function (string $role, string $csrfToken, string $expectedStatus, string $expectedMessage) use ($apiPath): void {
            $probe = 'session_id(bin2hex(random_bytes(16))); session_start();'
                . '$_SESSION["user_id"] = 1; $_SESSION["role"] = ' . var_export($role, true) . ';'
                . '$_SESSION["username"] = "integration-test"; $_SESSION["branches_csrf"] = "expected-token";'
                . '$_SERVER["REQUEST_METHOD"] = "POST";'
                . '$_SERVER["HTTP_X_CSRF_TOKEN"] = ' . var_export($csrfToken, true) . ';'
                . 'putenv("FEATURE_BRANCH_ADMIN=1");'
                . 'register_shutdown_function(static function (): void { fwrite(STDERR, "STATUS:" . http_response_code()); });'
                . 'require ' . $apiPath . ';';
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, '-r', $probe],
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Could not launch API authorization probe.');
            }

            fclose($pipes[0]);
            $body = stream_get_contents($pipes[1]) ?: '';
            $stderr = stream_get_contents($pipes[2]) ?: '';
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (
                proc_close($process) !== 0 ||
                !str_contains($stderr, 'STATUS:' . $expectedStatus) ||
                !str_contains($body, $expectedMessage)
            ) {
                throw new RuntimeException('The branch API authorization guard did not reject the request.');
            }
        };

        $runProbe('vendedor', 'expected-token', '403', 'Solo un administrador');
        $runProbe('admin', '', '403', 'La sesión expiró');
    });
} finally {
    $pdo->exec('DELETE FROM sucursales');
}

fwrite(STDOUT, sprintf("%d integration checks, %d failures.\n", $checks, count($failures)));
exit($failures === [] ? 0 : 1);
