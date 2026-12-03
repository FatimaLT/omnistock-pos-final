<?php
declare(strict_types=1);

require_once __DIR__ . '/checkout.php';

function omni_table_columns(PDO $pdo, string $table): array
{
    $allowedTables = [
        'productos',
        'usuarios',
        'ventas',
        'detalle_ventas',
        'mensajes_almacen',
        'resenas',
        'compra_usuarios',
        'checkout_rate_limit_attempts',
        'pedidos_clientes',
        'pedido_detalle',
        'notificaciones_cliente',
        'encuestas_pedido',
        'resenas_tienda',
    ];
    if (!in_array($table, $allowedTables, true)) {
        throw new InvalidArgumentException('Tabla de migración no permitida.');
    }

    $columns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll() as $column) {
        $columns[strtolower((string) $column['Field'])] = (string) $column['Field'];
    }

    return $columns;
}

function omni_ensure_column(PDO $pdo, string $table, string $column, string $definition): void
{
    if (!isset(omni_table_columns($pdo, $table)[strtolower($column)])) {
        $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
    }
}

function omni_table_exists(PDO $pdo, string $table): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND TABLE_TYPE = :table_type'
    );
    $statement->execute(['table_name' => $table, 'table_type' => 'BASE TABLE']);

    return $statement->fetchColumn() !== false;
}

function omni_table_indexes(PDO $pdo, string $table): array
{
    $statement = $pdo->prepare(
        'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name
         ORDER BY INDEX_NAME, SEQ_IN_INDEX'
    );
    $statement->execute(['table_name' => $table]);
    $indexes = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = (string) $row['INDEX_NAME'];
        $indexes[$name] ??= [
            'unique' => (int) $row['NON_UNIQUE'] === 0,
            'columns' => [],
        ];
        $indexes[$name]['columns'][] = (string) $row['COLUMN_NAME'];
    }

    return $indexes;
}

function omni_seed_user(PDO $pdo, string $login, string $displayName, string $role, string $password, bool $resetExistingPassword = false): void
{
    if (strlen($password) < 12 || strlen($password) > 200) {
        throw new RuntimeException('Las contraseñas iniciales deben tener entre 12 y 200 caracteres.');
    }

    $columns = omni_table_columns($pdo, 'usuarios');
    $nameColumn = null;
    foreach (['nombre', 'nombre_usuario', 'username', 'usuario'] as $candidate) {
        if (isset($columns[$candidate])) {
            $nameColumn = $columns[$candidate];
            break;
        }
    }
    $emailColumn = $columns['email'] ?? $columns['correo'] ?? null;
    $passwordColumn = $columns['password_hash'] ?? $columns['password'] ?? $columns['contrasena'] ?? $columns['contraseña'] ?? null;
    $roleColumn = $columns['rol'] ?? $columns['tipo_usuario'] ?? $columns['role'] ?? null;
    $loginColumn = str_contains($login, '@') && $emailColumn !== null ? $emailColumn : $nameColumn;

    if ($loginColumn === null || $passwordColumn === null || $roleColumn === null) {
        throw new RuntimeException('La tabla usuarios no permite crear cuentas iniciales con un hash seguro.');
    }

    $exists = $pdo->prepare(
        'SELECT 1 FROM `usuarios` WHERE `' . str_replace('`', '``', $loginColumn) . '` = :login LIMIT 1'
    );
    $exists->execute(['login' => $login]);
    if ($exists->fetchColumn() !== false) {
        if ($resetExistingPassword) {
            $update = $pdo->prepare(
                'UPDATE `usuarios` SET `' . str_replace('`', '``', $passwordColumn) .
                '` = :password WHERE `' . str_replace('`', '``', $loginColumn) . '` = :login'
            );
            $update->execute([
                'password' => password_hash($password, PASSWORD_DEFAULT),
                'login' => $login,
            ]);
        }
        return;
    }

    $insertData = [
        $loginColumn => $login,
        $passwordColumn => password_hash($password, PASSWORD_DEFAULT),
        $roleColumn => $role,
    ];
    if ($nameColumn !== null && $nameColumn !== $loginColumn) {
        $insertData[$nameColumn] = $displayName;
    }
    if ($emailColumn !== null && $emailColumn !== $loginColumn && filter_var($login, FILTER_VALIDATE_EMAIL)) {
        $insertData[$emailColumn] = $login;
    }

    $insertColumns = array_keys($insertData);
    $placeholders = [];
    foreach ($insertColumns as $index => $_column) {
        $placeholders[] = ':value_' . $index;
    }
    $statement = $pdo->prepare(
        'INSERT INTO `usuarios` (' .
        implode(', ', array_map(static fn(string $column): string => '`' . str_replace('`', '``', $column) . '`', $insertColumns)) .
        ') VALUES (' . implode(', ', $placeholders) . ')'
    );
    $statement->execute(array_combine($placeholders, array_values($insertData)));
}

function omni_seed_configured_users(PDO $pdo): void
{
    $adminPassword = getenv('OMNISTOCK_INITIAL_ADMIN_PASSWORD');
    if (is_string($adminPassword) && $adminPassword !== '') {
        $adminLogin = getenv('OMNISTOCK_INITIAL_ADMIN_USERNAME') ?: 'admin@omnistock.com';
        $omniAdminName = getenv('OMNISTOCK_INITIAL_ADMIN_NAME') ?: 'Administrador';
        omni_seed_user($pdo, $adminLogin, $omniAdminName, 'admin', $adminPassword);
    }

    if (getenv('OMNISTOCK_SEED_DEMO_SELLER') === '1') {
        $sellerPassword = getenv('OMNISTOCK_DEFAULT_SELLER_PASSWORD');
        if (!is_string($sellerPassword) || $sellerPassword === '') {
            throw new RuntimeException('Define OMNISTOCK_DEFAULT_SELLER_PASSWORD para habilitar la cuenta de prueba del vendedor.');
        }
        omni_seed_user($pdo, 'vendedor@omnistock.com', 'Vendedor de prueba', 'vendedor', $sellerPassword);
    }

    if (omni_public_demo_enabled()) {
        $demoUsers = [
            [
                'username_env' => 'OMNISTOCK_PUBLIC_DEMO_ADMIN_USERNAME',
                'password_env' => 'OMNISTOCK_PUBLIC_DEMO_ADMIN_PASSWORD',
                'name' => 'Administrador de demostración',
                'role' => 'admin',
            ],
            [
                'username_env' => 'OMNISTOCK_PUBLIC_DEMO_SELLER_USERNAME',
                'password_env' => 'OMNISTOCK_PUBLIC_DEMO_SELLER_PASSWORD',
                'name' => 'Cajero de demostración',
                'role' => 'vendedor',
            ],
            [
                'username_env' => 'OMNISTOCK_PUBLIC_DEMO_CLIENTE_USERNAME',
                'password_env' => 'OMNISTOCK_PUBLIC_DEMO_CLIENTE_PASSWORD',
                'name' => 'Cliente de demostración',
                'role' => 'cliente',
            ],
        ];

        foreach ($demoUsers as $demoUser) {
            $demoUsername = trim((string) (getenv($demoUser['username_env']) ?: ''));
            $demoPassword = (string) (getenv($demoUser['password_env']) ?: '');
            if ($demoUsername === '' || $demoPassword === '') {
                continue;
            }
            if (strlen($demoUsername) > 80) {
                throw new RuntimeException('Los usuarios de demostración no pueden exceder 80 caracteres.');
            }

            omni_seed_user($pdo, $demoUsername, $demoUser['name'], $demoUser['role'], $demoPassword);
        }
    }
}

function initialize_database_schema(PDO $pdo): void
{
    static $initialized = false;
    if ($initialized) {
        return;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS omnistock_schema_migrations (
            version INT UNSIGNED NOT NULL PRIMARY KEY,
            applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
    );

    $lockName = 'omnistock_schema_init_' . substr(hash('sha256', (string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 24);
    $lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, 10)');
    $lock->execute(['lock_name' => $lockName]);
    if ((int) $lock->fetchColumn() !== 1) {
        throw new RuntimeException('No se pudo obtener el bloqueo para inicializar el esquema de OmniStock.');
    }

    try {
        $migration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 1');
        $migration->execute();
        if ($migration->fetchColumn() === false) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS usuarios (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    nombre_usuario VARCHAR(80) NOT NULL,
                    password_hash VARCHAR(255) NOT NULL,
                    tipo_usuario ENUM('vendedor', 'admin') NOT NULL DEFAULT 'vendedor',
                    creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_usuarios_nombre_usuario (nombre_usuario)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS ventas (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    vendedor_id BIGINT UNSIGNED NOT NULL,
                    vendedor_nombre VARCHAR(80) NOT NULL,
                    subtotal DECIMAL(12,2) NOT NULL,
                    iva_porcentaje DECIMAL(5,2) NOT NULL DEFAULT 0.00,
                    iva DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    total DECIMAL(12,2) NOT NULL,
                    metodo_pago ENUM('efectivo', 'tarjeta', 'transferencia') NOT NULL DEFAULT 'efectivo',
                    efectivo_recibido DECIMAL(12,2) NULL,
                    cambio DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    referencia_transferencia VARCHAR(50) NULL,
                    fecha_venta DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_ventas_vendedor_fecha (vendedor_id, fecha_venta)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS detalle_ventas (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    venta_id BIGINT UNSIGNED NOT NULL,
                    producto_id VARCHAR(100) NOT NULL,
                    nombre_producto VARCHAR(255) NOT NULL,
                    precio_unitario DECIMAL(12,2) NOT NULL,
                    cantidad INT UNSIGNED NOT NULL,
                    subtotal_linea DECIMAL(12,2) NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_detalle_ventas_venta (venta_id),
                    KEY idx_detalle_ventas_producto (producto_id)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mensajes_almacen (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    emisor_id BIGINT UNSIGNED NOT NULL,
                    receptor_rol ENUM('vendedor', 'admin') NOT NULL,
                    receptor_id BIGINT UNSIGNED NULL,
                    respuesta_a BIGINT UNSIGNED NULL,
                    tipo ENUM('aviso', 'alerta_stock', 'solicitud_reabastecimiento') NOT NULL DEFAULT 'aviso',
                    asunto VARCHAR(150) NOT NULL,
                    mensaje TEXT NOT NULL,
                    imagen_adjunta VARCHAR(255) NULL,
                    producto_id VARCHAR(100) NULL,
                    cantidad_sugerida INT UNSIGNED NULL,
                    cantidad_recibida INT UNSIGNED NULL,
                    leido BOOLEAN NOT NULL DEFAULT FALSE,
                    estado ENUM('pendiente', 'atendida') NOT NULL DEFAULT 'pendiente',
                    atendida_por BIGINT UNSIGNED NULL,
                    atendida_en DATETIME NULL,
                    fecha_envio DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_mensajes_receptor (receptor_rol, receptor_id, fecha_envio),
                    KEY idx_mensajes_respuesta (respuesta_a),
                    KEY idx_mensajes_fecha (fecha_envio)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS mensajes_almacen_lecturas (
                    mensaje_id BIGINT UNSIGNED NOT NULL,
                    usuario_id BIGINT UNSIGNED NOT NULL,
                    leido_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (mensaje_id, usuario_id),
                    KEY idx_mensajes_lecturas_usuario (usuario_id, leido_en)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );

            foreach ([
                'vendedor_id' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
                'vendedor_nombre' => "VARCHAR(80) NOT NULL DEFAULT ''",
                'subtotal' => 'DECIMAL(12,2) NOT NULL DEFAULT 0.00',
                'iva_porcentaje' => 'DECIMAL(5,2) NOT NULL DEFAULT 0.00',
                'iva' => 'DECIMAL(12,2) NOT NULL DEFAULT 0.00',
                'total' => 'DECIMAL(12,2) NOT NULL DEFAULT 0.00',
                'metodo_pago' => "ENUM('efectivo', 'tarjeta', 'transferencia') NOT NULL DEFAULT 'efectivo'",
                'efectivo_recibido' => 'DECIMAL(12,2) NULL',
                'cambio' => 'DECIMAL(12,2) NOT NULL DEFAULT 0.00',
                'referencia_transferencia' => 'VARCHAR(50) NULL',
                'fecha_venta' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
            ] as $column => $definition) {
                omni_ensure_column($pdo, 'ventas', $column, $definition);
            }

            foreach ([
                'venta_id' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
                'producto_id' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'nombre_producto' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'precio_unitario' => 'DECIMAL(12,2) NOT NULL DEFAULT 0.00',
                'cantidad' => 'INT UNSIGNED NOT NULL DEFAULT 1',
                'subtotal_linea' => 'DECIMAL(12,2) NOT NULL DEFAULT 0.00',
            ] as $column => $definition) {
                omni_ensure_column($pdo, 'detalle_ventas', $column, $definition);
            }

            foreach ([
                'receptor_id' => 'BIGINT UNSIGNED NULL',
                'respuesta_a' => 'BIGINT UNSIGNED NULL',
                'tipo' => "ENUM('aviso', 'alerta_stock', 'solicitud_reabastecimiento') NOT NULL DEFAULT 'aviso'",
                'asunto' => "VARCHAR(150) NOT NULL DEFAULT ''",
                'mensaje' => 'TEXT NULL',
                'imagen_adjunta' => 'VARCHAR(255) NULL',
                'producto_id' => 'VARCHAR(100) NULL',
                'cantidad_sugerida' => 'INT UNSIGNED NULL',
                'cantidad_recibida' => 'INT UNSIGNED NULL',
                'leido' => 'BOOLEAN NOT NULL DEFAULT FALSE',
                'estado' => "ENUM('pendiente', 'atendida') NOT NULL DEFAULT 'pendiente'",
                'atendida_por' => 'BIGINT UNSIGNED NULL',
                'atendida_en' => 'DATETIME NULL',
                'fecha_envio' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
            ] as $column => $definition) {
                omni_ensure_column($pdo, 'mensajes_almacen', $column, $definition);
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (1)');
        }

        $catalogMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 2');
        $catalogMigration->execute();
        if ($catalogMigration->fetchColumn() === false) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS productos (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    nombre VARCHAR(180) NOT NULL,
                    descripcion TEXT NULL,
                    precio DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    stock INT UNSIGNED NOT NULL DEFAULT 0,
                    stock_minimo INT UNSIGNED NOT NULL DEFAULT 5,
                    imagen_url VARCHAR(255) NULL,
                    categoria VARCHAR(120) NOT NULL DEFAULT 'General',
                    codigo VARCHAR(100) NULL,
                    creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_productos_codigo (codigo)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (2)');
        }

        $reviewMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 3');
        $reviewMigration->execute();
        if ($reviewMigration->fetchColumn() === false) {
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
            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (3)');
        }

        $currencyMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 4');
        $currencyMigration->execute();
        if ($currencyMigration->fetchColumn() === false) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS tipos_cambio (
                    codigo CHAR(3) NOT NULL,
                    mxn_por_unidad DECIMAL(12,6) NOT NULL,
                    actualizado_por BIGINT UNSIGNED NULL,
                    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (codigo)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "INSERT IGNORE INTO tipos_cambio (codigo, mxn_por_unidad)
                 VALUES ('USD', 17.200000), ('EUR', 18.600000), ('GBP', 22.000000)"
            );
            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (4)');
        }

        $replenishmentMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 5');
        $replenishmentMigration->execute();
        if ($replenishmentMigration->fetchColumn() === false) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS ordenes_compra (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    producto_id VARCHAR(100) NOT NULL,
                    nombre_producto VARCHAR(255) NOT NULL,
                    stock_actual DECIMAL(12,3) NOT NULL,
                    stock_minimo INT UNSIGNED NOT NULL,
                    cantidad_solicitada INT UNSIGNED NOT NULL,
                    solicitada_por BIGINT UNSIGNED NOT NULL,
                    solicitada_por_nombre VARCHAR(80) NOT NULL,
                    estado ENUM('pendiente', 'atendida') NOT NULL DEFAULT 'pendiente',
                    solicitada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_ordenes_compra_producto_estado (producto_id, estado, id)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (5)');
        }

        $credentialResetMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 6');
        $credentialResetMigration->execute();
        if (
            $credentialResetMigration->fetchColumn() === false &&
            getenv('OMNISTOCK_RESET_INITIAL_USERS_ONCE') === '1'
        ) {
            $adminPassword = getenv('OMNISTOCK_INITIAL_ADMIN_PASSWORD');
            if (!is_string($adminPassword) || $adminPassword === '') {
                throw new RuntimeException('Define OMNISTOCK_INITIAL_ADMIN_PASSWORD antes de restablecer la cuenta admin.');
            }

            $adminLogin = getenv('OMNISTOCK_INITIAL_ADMIN_USERNAME') ?: 'admin@omnistock.com';
            $adminName = getenv('OMNISTOCK_INITIAL_ADMIN_NAME') ?: 'Administrador';
            omni_seed_user($pdo, $adminLogin, $adminName, 'admin', $adminPassword, true);

            if (getenv('OMNISTOCK_SEED_DEMO_SELLER') === '1') {
                $sellerPassword = getenv('OMNISTOCK_DEFAULT_SELLER_PASSWORD');
                if (!is_string($sellerPassword) || $sellerPassword === '') {
                    throw new RuntimeException('Define OMNISTOCK_DEFAULT_SELLER_PASSWORD antes de restablecer el vendedor.');
                }
                omni_seed_user($pdo, 'vendedor@omnistock.com', 'Vendedor de prueba', 'vendedor', $sellerPassword, true);
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (6)');
        }

        $clientRoleMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 7');
        $clientRoleMigration->execute();
        if ($clientRoleMigration->fetchColumn() === false) {
            $roleColumn = $pdo->prepare(
                'SELECT c.COLUMN_TYPE, c.IS_NULLABLE, c.COLUMN_DEFAULT, c.COLLATION_NAME,
                        c.COLUMN_COMMENT, c.EXTRA, t.TABLE_COLLATION
                 FROM information_schema.COLUMNS AS c
                 INNER JOIN information_schema.TABLES AS t
                     ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
                 WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = :table_name
                     AND c.COLUMN_NAME = :column_name'
            );
            $roleColumn->execute(['table_name' => 'usuarios', 'column_name' => 'tipo_usuario']);
            $roleDefinition = $roleColumn->fetch(PDO::FETCH_ASSOC);
            if ($roleDefinition === false) {
                throw new RuntimeException('No se encontró usuarios.tipo_usuario para la migración del rol cliente.');
            }

            $columnType = (string) $roleDefinition['COLUMN_TYPE'];
            if (!preg_match("/(?:^(?i:enum)\\(|,)\\s*'cliente'\\s*(?:,|\\))/", $columnType)) {
                $default = $roleDefinition['COLUMN_DEFAULT'];
                if (
                    !preg_match("/^(?i:enum)\\(\\s*'vendedor'\\s*,\\s*'admin'\\s*\\)$/", $columnType) ||
                    $roleDefinition['IS_NULLABLE'] !== 'NO' ||
                    !in_array($default, ['vendedor', "'vendedor'"], true) ||
                    $roleDefinition['COLLATION_NAME'] !== $roleDefinition['TABLE_COLLATION'] ||
                    $roleDefinition['COLUMN_COMMENT'] !== '' ||
                    $roleDefinition['EXTRA'] !== ''
                ) {
                    throw new RuntimeException('La definición de usuarios.tipo_usuario no permite una migración segura del rol cliente.');
                }

                $pdo->exec(
                    "ALTER TABLE usuarios MODIFY COLUMN tipo_usuario ENUM('vendedor','admin','cliente') NOT NULL DEFAULT 'vendedor'"
                );
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (7)');
        }

        $branchesMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 8');
        $branchesMigration->execute();
        if ($branchesMigration->fetchColumn() === false) {
            $branchesTable = $pdo->prepare(
                'SELECT 1 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND TABLE_TYPE = :table_type'
            );
            $branchesTable->execute(['table_name' => 'sucursales', 'table_type' => 'BASE TABLE']);
            if ($branchesTable->fetchColumn() === false) {
                $pdo->exec(
                    'CREATE TABLE sucursales (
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
            }

            $branchCount = (int) $pdo->query('SELECT COUNT(*) FROM sucursales')->fetchColumn();
            if ($branchCount === 0) {
                $branchConfiguration = require __DIR__ . '/branches.php';
                $insertBranch = $pdo->prepare(
                    'INSERT INTO sucursales (nombre, direccion, latitud, longitud, activa)
                     VALUES (:name, :address, :latitude, :longitude, 1)'
                );
                foreach ($branchConfiguration as $branch) {
                    $insertBranch->execute([
                        'name' => $branch['name'],
                        'address' => $branch['address'],
                        'latitude' => $branch['latitude'],
                        'longitude' => $branch['longitude'],
                    ]);
                }
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (8)');
        }

        $aiUsageMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 9');
        $aiUsageMigration->execute();
        if ($aiUsageMigration->fetchColumn() === false) {
            $aiUsageTable = $pdo->prepare(
                'SELECT 1 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND TABLE_TYPE = :table_type'
            );
            $aiUsageTable->execute(['table_name' => 'ia_uso', 'table_type' => 'BASE TABLE']);
            if ($aiUsageTable->fetchColumn() === false) {
                $pdo->exec(
                    'CREATE TABLE ia_uso (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        usuario_id BIGINT UNSIGNED NOT NULL,
                        endpoint VARCHAR(60) NOT NULL,
                        modelo VARCHAR(150) NOT NULL,
                        input_tokens INT UNSIGNED NOT NULL,
                        output_tokens INT UNSIGNED NOT NULL,
                        costo_estimado_usd DECIMAL(12,6) NOT NULL,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (id),
                        KEY idx_ia_uso_usuario_fecha (usuario_id, created_at),
                        KEY idx_ia_uso_fecha (created_at)
                    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
                );
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (9)');
        }

        $checkoutMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 10');
        $checkoutMigration->execute();
        if ($checkoutMigration->fetchColumn() === false) {
            $checkoutTables = [
                'planes' => [
                    'CREATE TABLE planes (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        nombre VARCHAR(120) NOT NULL,
                        max_usuarios INT UNSIGNED NOT NULL,
                        precio DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                        activo BOOLEAN NOT NULL DEFAULT TRUE,
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_planes_nombre (nombre),
                        KEY idx_planes_activo (activo)
                    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                    ['id', 'nombre', 'max_usuarios', 'precio', 'activo'],
                ],
                'compras' => [
                    'CREATE TABLE compras (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        plan_id BIGINT UNSIGNED NOT NULL,
                        empresa VARCHAR(160) NOT NULL,
                        email VARCHAR(190) NOT NULL,
                        estado VARCHAR(30) NOT NULL,
                        proveedor VARCHAR(40) NOT NULL,
                        referencia VARCHAR(100) NOT NULL,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (id),
                        KEY idx_compras_plan (plan_id),
                        KEY idx_compras_email (email),
                        KEY idx_compras_created_at (created_at)
                    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                    ['id', 'plan_id', 'empresa', 'email', 'estado', 'proveedor', 'referencia', 'created_at'],
                ],
                'compra_usuarios' => [
                    'CREATE TABLE compra_usuarios (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        compra_id BIGINT UNSIGNED NOT NULL,
                        usuario_id BIGINT UNSIGNED NOT NULL,
                        rol VARCHAR(30) NOT NULL,
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_compra_usuario (compra_id, usuario_id),
                        UNIQUE KEY uq_compra_rol (compra_id, rol),
                        KEY idx_compra_usuarios_usuario (usuario_id)
                    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                    ['id', 'compra_id', 'usuario_id', 'rol'],
                ],
            ];

            foreach ($checkoutTables as $tableName => [$createSql, $requiredColumns]) {
                if (!omni_table_exists($pdo, $tableName)) {
                    $pdo->exec($createSql);
                }

                $columnQuery = $pdo->prepare(
                    'SELECT COLUMN_NAME FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
                );
                $columnQuery->execute(['table_name' => $tableName]);
                $presentColumns = array_map(
                    'strtolower',
                    $columnQuery->fetchAll(PDO::FETCH_COLUMN)
                );
                foreach ($requiredColumns as $requiredColumn) {
                    if (!in_array($requiredColumn, $presentColumns, true)) {
                        throw new RuntimeException('La tabla de checkout existente no tiene el esquema requerido.');
                    }
                }
            }

            $planName = 'Plan 3 registros';
            $findPlan = $pdo->prepare('SELECT id FROM planes WHERE nombre = :name LIMIT 1');
            $findPlan->execute(['name' => $planName]);
            if ($findPlan->fetchColumn() === false) {
                $insertPlan = $pdo->prepare(
                    'INSERT INTO planes (nombre, max_usuarios, precio, activo)
                     VALUES (:name, 3, :price, 1)'
                );
                $insertPlan->execute(['name' => $planName, 'price' => checkout_plan_price()]);
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (10)');
        }

        $branchReviewsMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 11');
        $branchReviewsMigration->execute();
        if ($branchReviewsMigration->fetchColumn() === false) {
            if (!omni_table_exists($pdo, 'resenas')) {
                throw new RuntimeException('No se encontró la tabla resenas para habilitar reseñas por sucursal.');
            }

            omni_ensure_column($pdo, 'resenas', 'branch_id', 'BIGINT UNSIGNED NULL');
            $branchColumn = $pdo->prepare(
                'SELECT COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
            );
            $branchColumn->execute(['table_name' => 'resenas', 'column_name' => 'branch_id']);
            $branchDefinition = $branchColumn->fetch(PDO::FETCH_ASSOC);
            $branchColumnType = is_array($branchDefinition)
                ? preg_replace('/\([0-9]+\)/', '', strtolower((string) $branchDefinition['COLUMN_TYPE']))
                : null;
            if (
                $branchDefinition === false ||
                $branchColumnType !== 'bigint unsigned' ||
                $branchDefinition['IS_NULLABLE'] !== 'YES'
            ) {
                throw new RuntimeException('resenas.branch_id debe ser BIGINT UNSIGNED NULL para conservar reseñas anteriores.');
            }

            $indexes = omni_table_indexes($pdo, 'resenas');
            if (isset($indexes['idx_resenas_branch_fecha'])) {
                if (
                    $indexes['idx_resenas_branch_fecha']['unique'] ||
                    $indexes['idx_resenas_branch_fecha']['columns'] !== ['branch_id', 'actualizada_en']
                ) {
                    throw new RuntimeException('El índice idx_resenas_branch_fecha existente tiene una definición incompatible.');
                }
            } else {
                $pdo->exec('CREATE INDEX idx_resenas_branch_fecha ON resenas (branch_id, actualizada_en)');
            }

            $indexes = omni_table_indexes($pdo, 'resenas');
            if (isset($indexes['uq_resenas_usuario_sucursal'])) {
                if (
                    !$indexes['uq_resenas_usuario_sucursal']['unique'] ||
                    $indexes['uq_resenas_usuario_sucursal']['columns'] !== ['usuario_id', 'branch_id']
                ) {
                    throw new RuntimeException('El índice uq_resenas_usuario_sucursal existente tiene una definición incompatible.');
                }
            } else {
                $pdo->exec(
                    'CREATE UNIQUE INDEX uq_resenas_usuario_sucursal
                     ON resenas (usuario_id, branch_id)'
                );
            }

            foreach (omni_table_indexes($pdo, 'resenas') as $indexName => $index) {
                if (
                    $indexName !== 'PRIMARY' &&
                    $index['unique'] &&
                    $index['columns'] === ['usuario_id']
                ) {
                    $pdo->exec('ALTER TABLE resenas DROP INDEX `' . str_replace('`', '``', $indexName) . '`');
                }
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (11)');
        }

        $checkoutSafetyMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 12');
        $checkoutSafetyMigration->execute();
        if ($checkoutSafetyMigration->fetchColumn() === false) {
            if (!omni_table_exists($pdo, 'compra_usuarios')) {
                throw new RuntimeException('No se encontró compra_usuarios para proteger cuentas de checkout.');
            }

            omni_ensure_column($pdo, 'compra_usuarios', 'cleanup_protected', 'BOOLEAN NOT NULL DEFAULT TRUE');
            omni_ensure_column($pdo, 'compra_usuarios', 'first_login_at', 'DATETIME NULL');
            omni_ensure_column($pdo, 'compra_usuarios', 'deactivated_at', 'DATETIME NULL');
            $cleanupColumns = $pdo->prepare(
                'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
            );
            $cleanupColumns->execute(['table_name' => 'compra_usuarios']);
            $cleanupDefinitions = [];
            foreach ($cleanupColumns->fetchAll(PDO::FETCH_ASSOC) as $column) {
                $cleanupDefinitions[strtolower((string) $column['COLUMN_NAME'])] = $column;
            }
            if (
                strtolower((string) ($cleanupDefinitions['cleanup_protected']['COLUMN_TYPE'] ?? '')) !== 'tinyint(1)' ||
                ($cleanupDefinitions['cleanup_protected']['IS_NULLABLE'] ?? null) !== 'NO' ||
                !in_array($cleanupDefinitions['cleanup_protected']['COLUMN_DEFAULT'] ?? null, [1, '1'], true) ||
                strtolower((string) ($cleanupDefinitions['first_login_at']['COLUMN_TYPE'] ?? '')) !== 'datetime' ||
                ($cleanupDefinitions['first_login_at']['IS_NULLABLE'] ?? null) !== 'YES' ||
                strtolower((string) ($cleanupDefinitions['deactivated_at']['COLUMN_TYPE'] ?? '')) !== 'datetime' ||
                ($cleanupDefinitions['deactivated_at']['IS_NULLABLE'] ?? null) !== 'YES'
            ) {
                throw new RuntimeException('Las columnas de protección de checkout tienen una definición incompatible.');
            }

            $cleanupIndex = omni_table_indexes($pdo, 'compra_usuarios');
            if (isset($cleanupIndex['idx_compra_cleanup_candidates'])) {
                if (
                    $cleanupIndex['idx_compra_cleanup_candidates']['unique'] ||
                    $cleanupIndex['idx_compra_cleanup_candidates']['columns'] !== [
                        'cleanup_protected',
                        'first_login_at',
                        'deactivated_at',
                    ]
                ) {
                    throw new RuntimeException('El índice idx_compra_cleanup_candidates tiene una definición incompatible.');
                }
            } else {
                $pdo->exec(
                    'CREATE INDEX idx_compra_cleanup_candidates
                     ON compra_usuarios (cleanup_protected, first_login_at, deactivated_at)'
                );
            }

            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS checkout_rate_limit_attempts (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    ip_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    attempted_at BIGINT UNSIGNED NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_checkout_rate_ip_time (ip_hash, attempted_at),
                    KEY idx_checkout_rate_time (attempted_at)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );
            $attemptColumns = omni_table_columns($pdo, 'checkout_rate_limit_attempts');
            foreach (['id', 'ip_hash', 'attempted_at'] as $requiredColumn) {
                if (!isset($attemptColumns[$requiredColumn])) {
                    throw new RuntimeException('La tabla de límites del checkout tiene un esquema incompleto.');
                }
            }
            $attemptIndexes = omni_table_indexes($pdo, 'checkout_rate_limit_attempts');
            foreach ([
                'idx_checkout_rate_ip_time' => ['ip_hash', 'attempted_at'],
                'idx_checkout_rate_time' => ['attempted_at'],
            ] as $indexName => $indexColumns) {
                if (isset($attemptIndexes[$indexName])) {
                    if (
                        $attemptIndexes[$indexName]['unique'] ||
                        $attemptIndexes[$indexName]['columns'] !== $indexColumns
                    ) {
                        throw new RuntimeException('Un índice del límite de checkout tiene una definición incompatible.');
                    }
                    continue;
                }

                $pdo->exec(
                    'CREATE INDEX `' . $indexName . '` ON checkout_rate_limit_attempts (' .
                    implode(', ', array_map(
                        static fn(string $column): string => '`' . str_replace('`', '``', $column) . '`',
                        $indexColumns
                    )) . ')'
                );
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (12)');
        }

        $clientOrdersMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 13');
        $clientOrdersMigration->execute();
        if ($clientOrdersMigration->fetchColumn() === false) {
            $clientOrderTables = [
                'pedidos_clientes' => [
                    'sql' => "CREATE TABLE IF NOT EXISTS pedidos_clientes (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        usuario_id BIGINT UNSIGNED NOT NULL,
                        folio VARCHAR(32) NOT NULL,
                        estado ENUM('pendiente', 'entregado', 'cancelado') NOT NULL DEFAULT 'entregado',
                        subtotal DECIMAL(12,2) NOT NULL,
                        iva DECIMAL(12,2) NOT NULL,
                        total DECIMAL(12,2) NOT NULL,
                        nombre_cliente VARCHAR(160) NOT NULL,
                        correo VARCHAR(190) NOT NULL,
                        telefono VARCHAR(40) NOT NULL,
                        direccion VARCHAR(500) NOT NULL,
                        creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_pedidos_clientes_folio (folio),
                        KEY idx_pedidos_clientes_usuario_fecha (usuario_id, creado_en)
                    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
                    'columns' => [
                        'id',
                        'usuario_id',
                        'folio',
                        'estado',
                        'subtotal',
                        'iva',
                        'total',
                        'nombre_cliente',
                        'correo',
                        'telefono',
                        'direccion',
                        'creado_en',
                    ],
                    'indexes' => [
                        'uq_pedidos_clientes_folio' => [true, ['folio']],
                        'idx_pedidos_clientes_usuario_fecha' => [false, ['usuario_id', 'creado_en']],
                    ],
                ],
                'pedido_detalle' => [
                    'sql' => 'CREATE TABLE IF NOT EXISTS pedido_detalle (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        pedido_id BIGINT UNSIGNED NOT NULL,
                        producto_id VARCHAR(100) NOT NULL,
                        nombre_producto VARCHAR(255) NOT NULL,
                        precio_unitario DECIMAL(12,2) NOT NULL,
                        cantidad INT UNSIGNED NOT NULL,
                        subtotal DECIMAL(12,2) NOT NULL,
                        PRIMARY KEY (id),
                        KEY idx_pedido_detalle_pedido (pedido_id),
                        KEY idx_pedido_detalle_producto (producto_id)
                    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                    'columns' => [
                        'id',
                        'pedido_id',
                        'producto_id',
                        'nombre_producto',
                        'precio_unitario',
                        'cantidad',
                        'subtotal',
                    ],
                    'indexes' => [
                        'idx_pedido_detalle_pedido' => [false, ['pedido_id']],
                        'idx_pedido_detalle_producto' => [false, ['producto_id']],
                    ],
                ],
            ];

            foreach ($clientOrderTables as $tableName => $definition) {
                $pdo->exec($definition['sql']);
                $columnsQuery = $pdo->prepare(
                    'SELECT COLUMN_NAME FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
                );
                $columnsQuery->execute(['table_name' => $tableName]);
                $presentColumns = array_map(
                    'strtolower',
                    $columnsQuery->fetchAll(PDO::FETCH_COLUMN)
                );
                foreach ($definition['columns'] as $requiredColumn) {
                    if (!in_array($requiredColumn, $presentColumns, true)) {
                        throw new RuntimeException('El esquema existente de pedidos de clientes está incompleto.');
                    }
                }

                $indexes = omni_table_indexes($pdo, $tableName);
                foreach ($definition['indexes'] as $indexName => [$unique, $indexColumns]) {
                    if (isset($indexes[$indexName])) {
                        if (
                            $indexes[$indexName]['unique'] !== $unique ||
                            $indexes[$indexName]['columns'] !== $indexColumns
                        ) {
                            throw new RuntimeException('Un índice del esquema de pedidos de clientes es incompatible.');
                        }
                        continue;
                    }

                    $quotedColumns = implode(
                        ', ',
                        array_map(
                            static fn(string $column): string => '`' . str_replace('`', '``', $column) . '`',
                            $indexColumns
                        )
                    );
                    $pdo->exec(
                        'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX `' . $indexName .
                        '` ON `' . $tableName . '` (' . $quotedColumns . ')'
                    );
                }
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (13)');
        }

        $pickupMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 14');
        $pickupMigration->execute();
        if ($pickupMigration->fetchColumn() === false) {
            omni_ensure_column($pdo, 'pedidos_clientes', 'pickup_branch_id', 'BIGINT UNSIGNED NULL');
            omni_ensure_column($pdo, 'pedidos_clientes', 'pickup_code', 'VARCHAR(12) NULL');
            omni_ensure_column($pdo, 'pedidos_clientes', 'pickup_status', "ENUM('pendiente','listo','recogido') NOT NULL DEFAULT 'pendiente'");
            omni_ensure_column($pdo, 'pedidos_clientes', 'picked_up_at', 'DATETIME NULL');
            omni_ensure_column($pdo, 'pedidos_clientes', 'notification_sent', 'TINYINT(1) NOT NULL DEFAULT 0');
            omni_ensure_column($pdo, 'pedidos_clientes', 'survey_completed', 'TINYINT(1) NOT NULL DEFAULT 0');

            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS notificaciones_cliente (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    usuario_id BIGINT UNSIGNED NOT NULL,
                    pedido_id BIGINT UNSIGNED NOT NULL,
                    titulo VARCHAR(160) NOT NULL,
                    mensaje VARCHAR(500) NOT NULL,
                    leida TINYINT(1) NOT NULL DEFAULT 0,
                    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_notificaciones_cliente_usuario_fecha (usuario_id, creado_en),
                    KEY idx_notificaciones_cliente_pedido (pedido_id)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );
            $pickupBranchIndex = omni_table_indexes($pdo, 'pedidos_clientes');
            if (!isset($pickupBranchIndex['idx_pedidos_clientes_pickup'])) {
                $pdo->exec('CREATE INDEX idx_pedidos_clientes_pickup ON pedidos_clientes (pickup_branch_id)');
            }
            if (!isset($pickupBranchIndex['uq_pedidos_clientes_pickup_code'])) {
                $pdo->exec('CREATE UNIQUE INDEX uq_pedidos_clientes_pickup_code ON pedidos_clientes (pickup_code)');
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (14)');
        }

        $paymentMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 15');
        $paymentMigration->execute();
        if ($paymentMigration->fetchColumn() === false) {
            omni_ensure_column(
                $pdo,
                'pedidos_clientes',
                'metodo_pago',
                "ENUM('efectivo','tarjeta','transferencia') NOT NULL DEFAULT 'efectivo'"
            );
            omni_ensure_column(
                $pdo,
                'pedidos_clientes',
                'estado_pago',
                "ENUM('pendiente','pagado','en_verificacion','fallido') NOT NULL DEFAULT 'pendiente'"
            );
            omni_ensure_column($pdo, 'pedidos_clientes', 'referencia_pago', 'VARCHAR(64) NULL');
            omni_ensure_column($pdo, 'pedidos_clientes', 'pagado_en', 'DATETIME NULL');

            $paymentIndexes = omni_table_indexes($pdo, 'pedidos_clientes');
            if (isset($paymentIndexes['uq_pedidos_clientes_referencia_pago'])) {
                if (
                    !$paymentIndexes['uq_pedidos_clientes_referencia_pago']['unique'] ||
                    $paymentIndexes['uq_pedidos_clientes_referencia_pago']['columns'] !== ['referencia_pago']
                ) {
                    throw new RuntimeException('El índice de referencia de pago tiene una definición incompatible.');
                }
            } else {
                $pdo->exec(
                    'CREATE UNIQUE INDEX uq_pedidos_clientes_referencia_pago
                     ON pedidos_clientes (referencia_pago)'
                );
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (15)');
        }

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS encuestas_pedido (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                pedido_id BIGINT UNSIGNED NOT NULL,
                usuario_id BIGINT UNSIGNED NOT NULL,
                productos_encontrados ENUM('si','parcial','no') NOT NULL,
                opinion_precios ENUM('excelentes','buenos','altos') NOT NULL,
                calificacion TINYINT UNSIGNED NOT NULL,
                comentario VARCHAR(300) NOT NULL DEFAULT '',
                creada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_encuestas_pedido_pedido (pedido_id),
                KEY idx_encuestas_pedido_usuario_fecha (usuario_id, creada_en)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );

        $storeExperienceMigration = $pdo->prepare(
            'SELECT 1 FROM omnistock_schema_migrations WHERE version = 16'
        );
        $storeExperienceMigration->execute();
        if ($storeExperienceMigration->fetchColumn() === false) {
            omni_ensure_column(
                $pdo,
                'encuestas_pedido',
                'tiempo_espera',
                "ENUM('rapido','adecuado','lento') NULL"
            );
            omni_ensure_column(
                $pdo,
                'encuestas_pedido',
                'condicion_productos',
                "ENUM('excelente','aceptable','danada') NULL"
            );
            omni_ensure_column($pdo, 'encuestas_pedido', 'recomendaria', 'TINYINT UNSIGNED NULL');
            omni_ensure_column($pdo, 'encuestas_pedido', 'motivos', "VARCHAR(500) NOT NULL DEFAULT ''");

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS resenas_tienda (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    pedido_id BIGINT UNSIGNED NOT NULL,
                    usuario_id BIGINT UNSIGNED NOT NULL,
                    autor VARCHAR(80) NOT NULL DEFAULT 'Cliente verificado',
                    calificacion TINYINT UNSIGNED NOT NULL,
                    comentario VARCHAR(1000) NOT NULL,
                    estado ENUM('pendiente','publicada','rechazada') NOT NULL DEFAULT 'pendiente',
                    creada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    actualizada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_resenas_tienda_pedido (pedido_id),
                    KEY idx_resenas_tienda_estado_fecha (estado, creada_en),
                    KEY idx_resenas_tienda_usuario_fecha (usuario_id, creada_en)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );

            $storeReviewColumns = omni_table_columns($pdo, 'resenas_tienda');
            foreach ([
                'id',
                'pedido_id',
                'usuario_id',
                'autor',
                'calificacion',
                'comentario',
                'estado',
                'creada_en',
                'actualizada_en',
            ] as $requiredColumn) {
                if (!isset($storeReviewColumns[$requiredColumn])) {
                    throw new RuntimeException('El esquema de reseñas de tienda está incompleto.');
                }
            }

            $storeReviewIndexes = omni_table_indexes($pdo, 'resenas_tienda');
            foreach ([
                'uq_resenas_tienda_pedido' => [true, ['pedido_id']],
                'idx_resenas_tienda_estado_fecha' => [false, ['estado', 'creada_en']],
                'idx_resenas_tienda_usuario_fecha' => [false, ['usuario_id', 'creada_en']],
            ] as $indexName => [$unique, $indexColumns]) {
                if (isset($storeReviewIndexes[$indexName])) {
                    if (
                        $storeReviewIndexes[$indexName]['unique'] !== $unique ||
                        $storeReviewIndexes[$indexName]['columns'] !== $indexColumns
                    ) {
                        throw new RuntimeException('Un índice de reseñas de tienda tiene una definición incompatible.');
                    }
                    continue;
                }

                $quotedColumns = implode(
                    ', ',
                    array_map(
                        static fn(string $column): string => '`' . str_replace('`', '``', $column) . '`',
                        $indexColumns
                    )
                );
                $pdo->exec(
                    'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX `' . $indexName .
                    '` ON `resenas_tienda` (' . $quotedColumns . ')'
                );
            }

            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (16)');
        }

        $promotionsMigration = $pdo->prepare('SELECT 1 FROM omnistock_schema_migrations WHERE version = 17');
        $promotionsMigration->execute();
        if ($promotionsMigration->fetchColumn() === false) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS promociones (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    titulo VARCHAR(160) NOT NULL,
                    descripcion VARCHAR(500) NOT NULL DEFAULT '',
                    producto_id VARCHAR(100) NULL,
                    categoria VARCHAR(160) NULL,
                    porcentaje DECIMAL(5,2) NULL,
                    precio_anterior DECIMAL(12,2) NULL,
                    precio_promocional DECIMAL(12,2) NULL,
                    vigente_desde DATETIME NOT NULL,
                    vigente_hasta DATETIME NOT NULL,
                    activa TINYINT(1) NOT NULL DEFAULT 0,
                    creada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    actualizada_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    KEY idx_promociones_vigencia (activa, vigente_desde, vigente_hasta),
                    KEY idx_promociones_producto (producto_id)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            );
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS promocion_productos (
                    promocion_id BIGINT UNSIGNED NOT NULL,
                    producto_id VARCHAR(100) NOT NULL,
                    PRIMARY KEY (promocion_id, producto_id),
                    KEY idx_promocion_productos_producto (producto_id)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS pedido_pagos_eventos (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    pedido_id BIGINT UNSIGNED NOT NULL,
                    estado_anterior VARCHAR(32) NOT NULL,
                    estado_nuevo VARCHAR(32) NOT NULL,
                    metodo_pago VARCHAR(32) NOT NULL,
                    actor_user_id BIGINT UNSIGNED NOT NULL,
                    motivo VARCHAR(500) NOT NULL,
                    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_pedido_pagos_eventos_pedido (pedido_id)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );
            foreach ([
                'promociones' => ['id', 'titulo', 'descripcion', 'producto_id', 'categoria', 'porcentaje', 'precio_anterior', 'precio_promocional', 'vigente_desde', 'vigente_hasta', 'activa', 'creada_en', 'actualizada_en'],
                'promocion_productos' => ['promocion_id', 'producto_id'],
                'pedido_pagos_eventos' => ['id', 'pedido_id', 'estado_anterior', 'estado_nuevo', 'metodo_pago', 'actor_user_id', 'motivo', 'creado_en'],
            ] as $table => $requiredColumns) {
                $query = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table');
                $query->execute(['table' => $table]);
                if (array_diff($requiredColumns, $query->fetchAll(PDO::FETCH_COLUMN))) {
                    throw new RuntimeException('El esquema de promociones y pagos está incompleto.');
                }
            }
            foreach ([
                'promociones' => ['idx_promociones_vigencia' => [false, ['activa', 'vigente_desde', 'vigente_hasta']], 'idx_promociones_producto' => [false, ['producto_id']]],
                'promocion_productos' => ['PRIMARY' => [true, ['promocion_id', 'producto_id']], 'idx_promocion_productos_producto' => [false, ['producto_id']]],
                'pedido_pagos_eventos' => ['idx_pedido_pagos_eventos_pedido' => [false, ['pedido_id']]],
            ] as $table => $requiredIndexes) {
                $indexes = omni_table_indexes($pdo, $table);
                foreach ($requiredIndexes as $name => [$unique, $columns]) {
                    if (!isset($indexes[$name]) || $indexes[$name]['unique'] !== $unique || $indexes[$name]['columns'] !== $columns) {
                        throw new RuntimeException('Un índice de promociones o pagos falta o es incompatible.');
                    }
                }
            }
            $pdo->exec('INSERT INTO omnistock_schema_migrations (version) VALUES (17)');
        }

        omni_seed_configured_users($pdo);
        $initialized = true;
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $release->execute(['lock_name' => $lockName]);
    }
}
