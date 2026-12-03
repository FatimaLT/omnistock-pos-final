<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';

start_user_session();

function store_reviews_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    header('Allow: GET');
    store_reviews_json(['error' => 'Método no permitido.'], 405);
}

$rateWindow = (int) ($_SESSION['store_reviews_rate_window'] ?? 0);
$rateCount = (int) ($_SESSION['store_reviews_rate_count'] ?? 0);
$now = time();
if ($now - $rateWindow >= 60) {
    $rateWindow = $now;
    $rateCount = 0;
}
if ($rateCount >= 60) {
    header('Retry-After: ' . max(1, 60 - ($now - $rateWindow)));
    store_reviews_json(['error' => 'Demasiadas consultas a las reseñas. Inténtalo en un momento.'], 429);
}
$_SESSION['store_reviews_rate_window'] = $rateWindow;
$_SESSION['store_reviews_rate_count'] = $rateCount + 1;

try {
    $pdo = database_connection();
    $summary = $pdo->query(
        "SELECT COUNT(*) AS review_count, COALESCE(AVG(calificacion), 0) AS average_rating
         FROM resenas_tienda WHERE estado = 'publicada'"
    )->fetch(PDO::FETCH_ASSOC);
    $reviews = $pdo->query(
        "SELECT autor, calificacion, comentario, creada_en
         FROM resenas_tienda
         WHERE estado = 'publicada'
         ORDER BY creada_en DESC, id DESC
         LIMIT 12"
    )->fetchAll(PDO::FETCH_ASSOC);

    store_reviews_json([
        'summary' => [
            'review_count' => (int) $summary['review_count'],
            'average_rating' => (float) $summary['average_rating'],
        ],
        'reviews' => array_map(static fn(array $review): array => [
            'author' => (string) $review['autor'],
            'rating' => (int) $review['calificacion'],
            'comment' => (string) $review['comentario'],
            'created_at' => (string) $review['creada_en'],
        ], $reviews),
    ]);
} catch (Throwable $exception) {
    error_log('OmniStock public store reviews: ' . $exception->getMessage());
    store_reviews_json(['error' => 'No se pudieron cargar las reseñas de tienda.'], 503);
}
