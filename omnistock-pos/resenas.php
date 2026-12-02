<?php
declare(strict_types=1);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/app_paths.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/branch_store.php';
$user = require_authenticated_user();
$appBasePath = app_base_path();
$reviewBranches = [];
$reviewBranchLoadError = '';
$selectedReviewBranchId = null;
try {
    $reviewBranches = array_values(array_filter(
        branch_store_list(database_connection()),
        static fn(array $branch): bool => $branch['active'] && is_int($branch['id']) && $branch['id'] > 0
    ));
    $requestedBranchId = filter_var($_GET['branch_id'] ?? null, FILTER_VALIDATE_INT);
    if ($requestedBranchId !== false && $requestedBranchId !== null && $requestedBranchId > 0) {
        foreach ($reviewBranches as $branch) {
            if ($branch['id'] === $requestedBranchId) {
                $selectedReviewBranchId = $requestedBranchId;
                break;
            }
        }
    }
} catch (PDOException | RuntimeException) {
    error_log('OmniStock reviews page: branches could not be loaded.');
    $reviewBranchLoadError = 'No se pudieron cargar las sucursales. Inténtalo más tarde.';
}
if (!isset($_SESSION['reviews_csrf'])) {
    $_SESSION['reviews_csrf'] = bin2hex(random_bytes(32));
}
$reviewCsrf = $_SESSION['reviews_csrf'];
require __DIR__ . '/components/pages/reviews-page.php';
