<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/reviews.php';

function reviews_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

start_user_session();
if (!isset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['username'])) {
    reviews_json(['error' => 'Inicia sesión para consultar o publicar reseñas.'], 401);
}
$user = [
    'id' => (int) $_SESSION['user_id'],
    'username' => (string) $_SESSION['username'],
];

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    reviews_json(['error' => 'Método no permitido.'], 405);
}

if ($method === 'POST') {
    $request = json_decode((string) file_get_contents('php://input'), true);
    $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_array($request) || !isset($_SESSION['reviews_csrf']) || !hash_equals($_SESSION['reviews_csrf'], $token)) {
        reviews_json(['error' => 'La sesión expiró. Actualiza la página e inténtalo nuevamente.'], 403);
    }
    try {
        $submission = reviews_validate_submission(
            $request['rating'] ?? null,
            $request['comment'] ?? null,
            $request['branch_id'] ?? null
        );
    } catch (InvalidArgumentException $exception) {
        reviews_json(['error' => $exception->getMessage()], 422);
    }
}

try {
    $pdo = database_connection();
    if ($method === 'GET') {
        $branchIdValue = $_GET['branch_id'] ?? null;
        if ($branchIdValue === null || $branchIdValue === '') {
            $branchId = null;
        } else {
            $branchId = filter_var($branchIdValue, FILTER_VALIDATE_INT);
            if ($branchId === false || $branchId < 1) {
                reviews_json(['error' => 'La sucursal seleccionada no es válida.'], 422);
            }
        }
        $response = ['reviews' => reviews_list_for_branch($pdo, $branchId)];
        if ($branchId !== null) {
            $summary = reviews_branch_summaries($pdo, [$branchId])[$branchId];
            $response['summary'] = [
                'average_rating' => $summary['average_rating'],
                'review_count' => $summary['review_count'],
            ];
        }
        reviews_json($response);
    }

    reviews_save_for_branch(
        $pdo,
        $user['id'],
        $user['username'],
        $submission['rating'],
        $submission['comment'],
        $submission['branch_id']
    );
    reviews_json(['success' => true, 'message' => 'Tu reseña se guardó correctamente.']);
} catch (InvalidArgumentException $exception) {
    reviews_json(['error' => $exception->getMessage()], 422);
} catch (OutOfBoundsException $exception) {
    reviews_json(['error' => $exception->getMessage()], 404);
} catch (PDOException | RuntimeException) {
    error_log('OmniStock reviews API: database operation failed.');
    reviews_json(['error' => 'No se pudieron procesar las reseñas. Intenta nuevamente más tarde.'], 500);
}
