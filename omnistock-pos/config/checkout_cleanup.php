<?php
declare(strict_types=1);

function checkout_cleanup_user_columns(PDO $pdo): array
{
    $columns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM `usuarios`')->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $columns[strtolower((string) $column['Field'])] = (string) $column['Field'];
    }

    $idColumn = $columns['id'] ?? $columns['usuario_id'] ?? $columns['id_usuario'] ?? null;
    $roleColumn = $columns['tipo_usuario'] ?? $columns['rol'] ?? $columns['role'] ?? null;
    if ($idColumn === null || $roleColumn === null) {
        throw new RuntimeException('No se pudo determinar el identificador y rol de usuarios para la limpieza.');
    }

    return ['id' => $idColumn, 'role' => $roleColumn];
}

function checkout_cleanup_reference_predicates(PDO $pdo, string $userIdExpression): array
{
    $knownReferenceColumns = [
        'admin_id',
        'actor_id',
        'atendida_por',
        'atendido_por',
        'author_id',
        'autor_id',
        'created_by',
        'creado_por',
        'emisor_id',
        'owner_id',
        'receptor_id',
        'responsable_id',
        'solicitada_por',
        'updated_by',
        'actualizado_por',
        'usuario_id',
        'user_id',
        'vendedor_id',
    ];
    $excludedTables = [
        'usuarios',
        'compra_usuarios',
        'compras',
        'planes',
        'checkout_rate_limit_attempts',
        'omnistock_schema_migrations',
    ];
    $metadata = $pdo->query(
        'SELECT c.TABLE_NAME, c.COLUMN_NAME, k.REFERENCED_TABLE_NAME
         FROM information_schema.COLUMNS AS c
         INNER JOIN information_schema.TABLES AS t
            ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
         LEFT JOIN information_schema.KEY_COLUMN_USAGE AS k
            ON k.TABLE_SCHEMA = c.TABLE_SCHEMA AND k.TABLE_NAME = c.TABLE_NAME
            AND k.COLUMN_NAME = c.COLUMN_NAME
         WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = \'BASE TABLE\''
    )->fetchAll(PDO::FETCH_ASSOC);
    $quote = static fn(string $identifier): string => '`' . str_replace('`', '``', $identifier) . '`';
    $predicates = [];
    $seen = [];

    foreach ($metadata as $column) {
        $table = (string) $column['TABLE_NAME'];
        $name = strtolower((string) $column['COLUMN_NAME']);
        if (
            in_array(strtolower($table), $excludedTables, true) ||
            (!in_array($name, $knownReferenceColumns, true) &&
                strcasecmp((string) ($column['REFERENCED_TABLE_NAME'] ?? ''), 'usuarios') !== 0)
        ) {
            continue;
        }

        $key = strtolower($table . '.' . $name);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $alias = 'checkout_reference_' . count($predicates);
        $predicates[] = 'NOT EXISTS (SELECT 1 FROM ' . $quote($table) . ' AS ' . $quote($alias) .
            ' WHERE ' . $quote($alias) . '.' . $quote((string) $column['COLUMN_NAME']) .
            ' = ' . $userIdExpression . ')';
    }

    return $predicates;
}

function checkout_demo_cleanup_candidates(PDO $pdo, int $limit = 0, bool $lockRows = false): array
{
    if ($limit < 0 || $limit > 1000) {
        throw new InvalidArgumentException('El lote de limpieza debe estar entre 0 y 1000 cuentas.');
    }
    if ($lockRows && !$pdo->inTransaction()) {
        throw new LogicException('La selección bloqueada requiere una transacción activa.');
    }

    $columns = checkout_cleanup_user_columns($pdo);
    $quote = static fn(string $identifier): string => '`' . str_replace('`', '``', $identifier) . '`';
    $userId = 'u.' . $quote($columns['id']);
    $referencePredicates = checkout_cleanup_reference_predicates($pdo, $userId);
    $sql = 'SELECT cu.id AS link_id, ' . $userId . ' AS user_id, cu.rol AS role
            FROM compra_usuarios AS cu
            INNER JOIN compras AS c ON c.id = cu.compra_id
            INNER JOIN usuarios AS u ON ' . $userId . ' = cu.usuario_id
            WHERE c.proveedor = \'demo\'
              AND c.created_at <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 30 DAY)
              AND cu.cleanup_protected = 0
              AND cu.first_login_at IS NULL
              AND cu.deactivated_at IS NULL
              AND cu.rol IN (\'vendedor\', \'cliente\')
              AND u.' . $quote($columns['role']) . ' <> \'admin\'' .
            ($referencePredicates === [] ? '' : ' AND ' . implode(' AND ', $referencePredicates)) .
            ' ORDER BY cu.id';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    if ($lockRows) {
        $sql .= ' FOR UPDATE';
    }

    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function checkout_demo_cleanup_count(PDO $pdo): int
{
    return count(checkout_demo_cleanup_candidates($pdo));
}

function checkout_demo_cleanup_fingerprint(PDO $pdo): string
{
    $linkIds = array_map(
        static fn(array $candidate): int => (int) $candidate['link_id'],
        checkout_demo_cleanup_candidates($pdo)
    );
    sort($linkIds, SORT_NUMERIC);
    $settings = checkout_rate_limit_settings();

    return hash_hmac('sha256', implode(',', $linkIds), $settings['hash_key']);
}

function checkout_demo_cleanup_deactivate(PDO $pdo, string $expectedFingerprint, int $batchSize = 100): int
{
    if ($batchSize < 1 || $batchSize > 1000) {
        throw new InvalidArgumentException('El tamaño de lote debe estar entre 1 y 1000.');
    }
    if (preg_match('/\A[a-f0-9]{64}\z/', $expectedFingerprint) !== 1) {
        throw new InvalidArgumentException('La huella confirmada no es válida.');
    }

    $initialLinkIds = array_map(
        static fn(array $candidate): int => (int) $candidate['link_id'],
        checkout_demo_cleanup_candidates($pdo)
    );
    sort($initialLinkIds, SORT_NUMERIC);
    $settings = checkout_rate_limit_settings();
    $currentFingerprint = hash_hmac('sha256', implode(',', $initialLinkIds), $settings['hash_key']);
    if (!hash_equals($currentFingerprint, $expectedFingerprint)) {
        throw new RuntimeException('La elegibilidad cambió desde el dry-run. Vuelve a revisar con --dry-run.');
    }

    $deactivatedCount = 0;
    $remainingLinkIds = array_fill_keys($initialLinkIds, true);
    do {
        $pdo->beginTransaction();
        try {
            $currentCandidates = checkout_demo_cleanup_candidates($pdo, 0, true);
            foreach ($currentCandidates as $candidate) {
                if (!isset($remainingLinkIds[(int) $candidate['link_id']])) {
                    throw new RuntimeException('La elegibilidad cambió durante la limpieza. No se desactivaron cuentas nuevas.');
                }
            }

            $candidates = array_slice($currentCandidates, 0, $batchSize);
            if ($candidates === []) {
                $pdo->commit();
                break;
            }

            $placeholders = [];
            $parameters = [];
            foreach ($candidates as $index => $candidate) {
                $placeholder = ':link_' . $index;
                $placeholders[] = $placeholder;
                $parameters[$placeholder] = (int) $candidate['link_id'];
            }
            $update = $pdo->prepare(
                'UPDATE compra_usuarios
                 SET deactivated_at = CURRENT_TIMESTAMP
                 WHERE id IN (' . implode(', ', $placeholders) . ') AND deactivated_at IS NULL'
            );
            $update->execute($parameters);
            $deactivatedCount += $update->rowCount();
            $pdo->commit();
            foreach ($candidates as $candidate) {
                unset($remainingLinkIds[(int) $candidate['link_id']]);
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    } while (count($candidates) === $batchSize);

    return $deactivatedCount;
}

function checkout_record_linked_user_login(PDO $pdo, int $userId): bool
{
    $exists = $pdo->prepare('SELECT 1 FROM compra_usuarios WHERE usuario_id = :user_id LIMIT 1');
    $exists->execute(['user_id' => $userId]);
    if ($exists->fetchColumn() === false) {
        return true;
    }

    $pdo->beginTransaction();
    try {
        $links = $pdo->prepare(
            'SELECT deactivated_at, cleanup_protected
             FROM compra_usuarios WHERE usuario_id = :user_id FOR UPDATE'
        );
        $links->execute(['user_id' => $userId]);
        $rows = $links->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $link) {
            if ($link['deactivated_at'] !== null) {
                $pdo->rollBack();
                return false;
            }
        }

        $record = $pdo->prepare(
            'UPDATE compra_usuarios
             SET first_login_at = COALESCE(first_login_at, CURRENT_TIMESTAMP)
             WHERE usuario_id = :user_id AND cleanup_protected = 0 AND deactivated_at IS NULL'
        );
        $record->execute(['user_id' => $userId]);
        $pdo->commit();

        return true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
