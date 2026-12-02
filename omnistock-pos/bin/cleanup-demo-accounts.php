<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/checkout_rate_limit.php';
require_once __DIR__ . '/../config/checkout_cleanup.php';

$arguments = array_slice($argv, 1);
$dryRun = $arguments === ['--dry-run'];
$isProduction = strtolower(trim((string) (getenv('APP_ENV') ?: ''))) === 'production';
$hasProductionConfirmation = count($arguments) === 3 &&
    $arguments[2] === '--confirm-production-backup-and-authorization';
$validApplyArgumentCount = $isProduction ? $hasProductionConfirmation : count($arguments) === 2;
$apply = $validApplyArgumentCount &&
    $arguments[0] === '--apply' &&
    preg_match('/\A[a-f0-9]{64}\z/', $arguments[1]) === 1;
if (!$dryRun && !$apply) {
    fwrite(STDERR, "Uso: php bin/cleanup-demo-accounts.php --dry-run\n");
    fwrite(STDERR, "Para desactivar tras revisar el dry-run: --apply <huella-confirmada>\n");
    if ($isProduction) {
        fwrite(
            STDERR,
            "En producción, añade --confirm-production-backup-and-authorization solo tras verificar un respaldo y obtener autorización explícita.\n"
        );
    }
    exit(2);
}

try {
    $pdo = database_connection();
    $count = checkout_demo_cleanup_count($pdo);
    $fingerprint = checkout_demo_cleanup_fingerprint($pdo);

    if ($dryRun) {
        fwrite(
            STDOUT,
            sprintf(
                "Dry-run: %d cuentas elegibles para desactivar. Borrado físico: 0. Huella: %s\n",
                $count,
                $fingerprint
            )
        );
        exit(0);
    }

    if (!hash_equals($fingerprint, $arguments[1])) {
        fwrite(STDERR, "La elegibilidad cambió desde el dry-run. Vuelve a revisar con --dry-run.\n");
        exit(3);
    }

    $deactivated = checkout_demo_cleanup_deactivate($pdo, $arguments[1]);
    fwrite(
        STDOUT,
        sprintf("Lote completado: %d cuentas desactivadas. Borrado físico: 0.\n", $deactivated)
    );
    exit(0);
} catch (PDOException | RuntimeException) {
    error_log('OmniStock demo cleanup: operation failed.');
    fwrite(STDERR, "No se pudo completar la limpieza de cuentas demo.\n");
    exit(1);
}
