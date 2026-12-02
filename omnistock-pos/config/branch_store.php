<?php
declare(strict_types=1);

function branch_admin_enabled(): bool
{
    return getenv('FEATURE_BRANCH_ADMIN') === '1';
}

final class BranchDuplicateException extends RuntimeException
{
    public function __construct(public readonly array $existingBranch)
    {
        parent::__construct(
            $existingBranch['active']
                ? 'Ya existe una sucursal activa con ese nombre y dirección.'
                : 'Ya existe una sucursal inactiva con ese nombre y dirección. Puedes reactivarla.'
        );
    }
}

function branch_store_normalize_text(string $value): string
{
    $normalized = preg_replace('/\s+/u', ' ', trim($value));
    if (!is_string($normalized)) {
        throw new InvalidArgumentException('El nombre o la dirección contienen texto no válido.');
    }

    return trim($normalized);
}

function branch_store_table_exists(PDO $pdo): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND TABLE_TYPE = :table_type'
    );
    $statement->execute(['table_name' => 'sucursales', 'table_type' => 'BASE TABLE']);

    return $statement->fetchColumn() !== false;
}

function branch_store_configured(): array
{
    $configuration = require __DIR__ . '/branches.php';

    return array_map(
        static fn(array $branch): array => [
            'id' => null,
            'name' => (string) $branch['name'],
            'address' => (string) $branch['address'],
            'latitude' => (float) $branch['latitude'],
            'longitude' => (float) $branch['longitude'],
            'active' => true,
            'created_at' => null,
        ],
        $configuration
    );
}

function branch_store_row(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'name' => (string) $row['nombre'],
        'address' => (string) $row['direccion'],
        'latitude' => (float) $row['latitud'],
        'longitude' => (float) $row['longitud'],
        'active' => (bool) $row['activa'],
        'created_at' => (string) $row['created_at'],
    ];
}

function branch_store_list(PDO $pdo, bool $includeInactive = false): array
{
    if (!branch_store_table_exists($pdo)) {
        return branch_store_configured();
    }

    $sql = 'SELECT id, nombre, direccion, latitud, longitud, activa, created_at FROM sucursales';
    if (!$includeInactive) {
        $sql .= ' WHERE activa = 1';
    }
    $sql .= ' ORDER BY id ASC';

    return array_map(
        'branch_store_row',
        $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC)
    );
}

function branch_store_find(PDO $pdo, int $id): array
{
    $statement = $pdo->prepare(
        'SELECT id, nombre, direccion, latitud, longitud, activa, created_at
         FROM sucursales WHERE id = :id'
    );
    $statement->execute(['id' => $id]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new OutOfBoundsException('No se encontró la sucursal solicitada.');
    }

    return branch_store_row($row);
}

function branch_store_validate(array $data): array
{
    $name = branch_store_normalize_text(is_string($data['name'] ?? null) ? $data['name'] : '');
    $address = branch_store_normalize_text(is_string($data['address'] ?? null) ? $data['address'] : '');
    $latitudeValue = $data['latitude'] ?? null;
    $longitudeValue = $data['longitude'] ?? null;

    if ($name === '' || mb_strlen($name, 'UTF-8') > 120) {
        throw new InvalidArgumentException('El nombre es obligatorio y debe tener hasta 120 caracteres.');
    }
    if ($address === '' || mb_strlen($address, 'UTF-8') > 255) {
        throw new InvalidArgumentException('La dirección es obligatoria y debe tener hasta 255 caracteres.');
    }
    if (!is_scalar($latitudeValue) || !is_numeric((string) $latitudeValue)) {
        throw new InvalidArgumentException('Ingresa una latitud válida entre -90 y 90.');
    }
    if (!is_scalar($longitudeValue) || !is_numeric((string) $longitudeValue)) {
        throw new InvalidArgumentException('Ingresa una longitud válida entre -180 y 180.');
    }

    $latitude = (float) $latitudeValue;
    $longitude = (float) $longitudeValue;
    if (!is_finite($latitude) || $latitude < -90 || $latitude > 90) {
        throw new InvalidArgumentException('Ingresa una latitud válida entre -90 y 90.');
    }
    if (!is_finite($longitude) || $longitude < -180 || $longitude > 180) {
        throw new InvalidArgumentException('Ingresa una longitud válida entre -180 y 180.');
    }

    return [
        'name' => $name,
        'address' => $address,
        'latitude' => $latitude,
        'longitude' => $longitude,
    ];
}

function branch_store_with_write_lock(PDO $pdo, callable $operation): mixed
{
    $databaseName = $pdo->query('SELECT DATABASE()')->fetchColumn();
    if (!is_string($databaseName) || $databaseName === '') {
        throw new RuntimeException('No se pudo identificar la base de datos de sucursales.');
    }

    $lockName = 'omnistock_branch_' . substr(hash('sha256', $databaseName), 0, 24);
    $lockStatement = $pdo->prepare('SELECT GET_LOCK(:lock_name, 5)');
    $lockStatement->execute(['lock_name' => $lockName]);
    if ((int) $lockStatement->fetchColumn() !== 1) {
        throw new RuntimeException('Las sucursales están siendo modificadas. Inténtalo nuevamente.');
    }

    try {
        if (!$pdo->beginTransaction()) {
            throw new RuntimeException('No se pudo iniciar la operación de sucursales.');
        }

        $result = $operation();
        if (!$pdo->commit()) {
            throw new RuntimeException('No se pudo confirmar la operación de sucursales.');
        }

        return $result;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    } finally {
        try {
            $releaseStatement = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $releaseStatement->execute(['lock_name' => $lockName]);
        } catch (PDOException) {
            error_log('OmniStock branch store: write lock release failed.');
        }
    }
}

function branch_store_find_duplicate(PDO $pdo, array $branch, ?int $excludeId = null): ?array
{
    $candidateName = branch_store_normalize_text((string) $branch['name']);
    $candidateAddress = branch_store_normalize_text((string) $branch['address']);
    $rows = $pdo->query(
        'SELECT id, nombre, direccion, latitud, longitud, activa, created_at
         FROM sucursales FOR UPDATE'
    )->fetchAll(PDO::FETCH_ASSOC);
    $comparison = $pdo->prepare(
        'SELECT
            (CONVERT(:existing_name USING utf8mb4) COLLATE utf8mb4_unicode_ci =
             CONVERT(:candidate_name USING utf8mb4) COLLATE utf8mb4_unicode_ci)
            AND
            (CONVERT(:existing_address USING utf8mb4) COLLATE utf8mb4_unicode_ci =
             CONVERT(:candidate_address USING utf8mb4) COLLATE utf8mb4_unicode_ci)'
    );

    foreach ($rows as $row) {
        if ($excludeId !== null && (int) $row['id'] === $excludeId) {
            continue;
        }

        $comparison->execute([
            'existing_name' => branch_store_normalize_text((string) $row['nombre']),
            'candidate_name' => $candidateName,
            'existing_address' => branch_store_normalize_text((string) $row['direccion']),
            'candidate_address' => $candidateAddress,
        ]);
        if ((int) $comparison->fetchColumn() === 1) {
            return branch_store_row($row);
        }
    }

    return null;
}

function branch_store_create(PDO $pdo, array $data): array
{
    $branch = branch_store_validate($data);

    return branch_store_with_write_lock($pdo, static function () use ($pdo, $branch): array {
        $duplicate = branch_store_find_duplicate($pdo, $branch);
        if ($duplicate !== null) {
            throw new BranchDuplicateException($duplicate);
        }

        $statement = $pdo->prepare(
            'INSERT INTO sucursales (nombre, direccion, latitud, longitud)
             VALUES (:name, :address, :latitude, :longitude)'
        );
        $statement->execute($branch);

        return branch_store_find($pdo, (int) $pdo->lastInsertId());
    });
}

function branch_store_update(PDO $pdo, int $id, array $data): array
{
    $branch = branch_store_validate($data);

    return branch_store_with_write_lock($pdo, static function () use ($pdo, $id, $branch): array {
        $duplicate = branch_store_find_duplicate($pdo, $branch, $id);
        if ($duplicate !== null) {
            throw new BranchDuplicateException($duplicate);
        }

        $statement = $pdo->prepare(
            'UPDATE sucursales
             SET nombre = :name, direccion = :address, latitud = :latitude, longitud = :longitude
             WHERE id = :id'
        );
        $statement->execute($branch + ['id' => $id]);

        return branch_store_find($pdo, $id);
    });
}

function branch_store_set_active(PDO $pdo, int $id, bool $active): array
{
    return branch_store_with_write_lock($pdo, static function () use ($pdo, $id, $active): array {
        $branch = branch_store_find($pdo, $id);
        if ($active) {
            $duplicate = branch_store_find_duplicate($pdo, [
                'name' => $branch['name'],
                'address' => $branch['address'],
            ], $id);
            if ($duplicate !== null) {
                throw new BranchDuplicateException($duplicate);
            }
        }

        $statement = $pdo->prepare('UPDATE sucursales SET activa = :active WHERE id = :id');
        $statement->execute(['active' => $active ? 1 : 0, 'id' => $id]);

        return branch_store_find($pdo, $id);
    });
}
