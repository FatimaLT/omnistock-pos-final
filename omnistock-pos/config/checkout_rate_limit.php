<?php
declare(strict_types=1);

function checkout_rate_limit_settings(): array
{
    $limitValue = getenv('CHECKOUT_RATE_LIMIT_PER_IP');
    $windowValue = getenv('CHECKOUT_RATE_LIMIT_WINDOW_SECONDS');
    $limit = filter_var(
        $limitValue === false || trim($limitValue) === '' ? '3' : trim($limitValue),
        FILTER_VALIDATE_INT
    );
    $window = filter_var(
        $windowValue === false || trim($windowValue) === '' ? '600' : trim($windowValue),
        FILTER_VALIDATE_INT
    );

    if ($limit === false || $limit < 1 || $limit > 1000) {
        throw new RuntimeException('CHECKOUT_RATE_LIMIT_PER_IP debe estar entre 1 y 1000.');
    }
    if ($window === false || $window < 60 || $window > 86400) {
        throw new RuntimeException('CHECKOUT_RATE_LIMIT_WINDOW_SECONDS debe estar entre 60 y 86400.');
    }

    $hashKey = getenv('CHECKOUT_RATE_LIMIT_HASH_KEY');
    if (!is_string($hashKey) || strlen($hashKey) < 32) {
        throw new RuntimeException('CHECKOUT_RATE_LIMIT_HASH_KEY debe tener al menos 32 caracteres.');
    }

    return [
        'per_ip' => $limit,
        'window_seconds' => $window,
        'hash_key' => $hashKey,
    ];
}

function checkout_client_ip(array $server): string
{
    $remoteAddress = trim((string) ($server['REMOTE_ADDR'] ?? ''));
    if (getenv('TRUST_PROXY') === '1') {
        $forwardedFor = (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($forwardedFor !== '' && strlen($forwardedFor) <= 2048) {
            $addresses = array_slice(array_map('trim', explode(',', $forwardedFor)), -16);
            foreach (array_reverse($addresses) as $address) {
                $packedAddress = @inet_pton($address);
                if ($packedAddress !== false) {
                    return (string) inet_ntop($packedAddress);
                }
            }
        }
    }

    $packedRemoteAddress = @inet_pton($remoteAddress);
    if ($packedRemoteAddress === false) {
        throw new RuntimeException('No se pudo determinar una dirección de cliente válida.');
    }

    return (string) inet_ntop($packedRemoteAddress);
}

function checkout_record_session_attempt(array $attempts, int $now, int $limit = 3, int $windowSeconds = 600): array
{
    $recentAttempts = array_values(array_filter(
        $attempts,
        static fn(mixed $attempt): bool => is_int($attempt) && $attempt > $now - $windowSeconds
    ));

    if (count($recentAttempts) >= $limit) {
        return [
            'allowed' => false,
            'attempts' => $recentAttempts,
            'retry_after' => max(1, min($recentAttempts) + $windowSeconds - $now),
        ];
    }

    $recentAttempts[] = $now;

    return [
        'allowed' => true,
        'attempts' => $recentAttempts,
        'retry_after' => 0,
    ];
}

function checkout_record_ip_attempt(PDO $pdo, string $clientIp, ?int $now = null): array
{
    $settings = checkout_rate_limit_settings();
    $packedAddress = @inet_pton($clientIp);
    if ($packedAddress === false) {
        throw new RuntimeException('No se pudo determinar una dirección de cliente válida.');
    }

    $normalizedAddress = (string) inet_ntop($packedAddress);
    $ipHash = hash_hmac('sha256', $normalizedAddress, $settings['hash_key']);
    $now ??= time();
    $expiredBefore = $now - $settings['window_seconds'];
    $lockName = 'omnistock_checkout_ip_' . substr($ipHash, 0, 40);
    $lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, 3)');
    $lock->execute(['lock_name' => $lockName]);
    if ((int) $lock->fetchColumn() !== 1) {
        throw new RuntimeException('No se pudo validar el límite temporal del checkout.');
    }

    try {
        $purge = $pdo->prepare('DELETE FROM checkout_rate_limit_attempts WHERE attempted_at <= :expired_before');
        $purge->execute(['expired_before' => $expiredBefore]);

        $count = $pdo->prepare(
            'SELECT COUNT(*) AS attempts, MIN(attempted_at) AS first_attempt
             FROM checkout_rate_limit_attempts
             WHERE ip_hash = :ip_hash AND attempted_at > :expired_before'
        );
        $count->execute(['ip_hash' => $ipHash, 'expired_before' => $expiredBefore]);
        $current = $count->fetch(PDO::FETCH_ASSOC);
        $attemptCount = (int) ($current['attempts'] ?? 0);

        if ($attemptCount >= $settings['per_ip']) {
            return [
                'allowed' => false,
                'retry_after' => max(
                    1,
                    (int) $current['first_attempt'] + $settings['window_seconds'] - $now
                ),
                'attempts' => $attemptCount,
            ];
        }

        $insert = $pdo->prepare(
            'INSERT INTO checkout_rate_limit_attempts (ip_hash, attempted_at)
             VALUES (:ip_hash, :attempted_at)'
        );
        $insert->execute(['ip_hash' => $ipHash, 'attempted_at' => $now]);

        return [
            'allowed' => true,
            'retry_after' => 0,
            'attempts' => $attemptCount + 1,
        ];
    } finally {
        try {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lockName]);
        } catch (PDOException) {
            error_log('OmniStock checkout rate limit: lock release failed.');
        }
    }
}
