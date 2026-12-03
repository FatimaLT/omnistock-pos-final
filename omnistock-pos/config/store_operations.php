<?php
declare(strict_types=1);

function store_operations_metrics(PDO $pdo): array
{
    $orders = $pdo->query(
        "SELECT COUNT(*) AS order_count, COALESCE(SUM(total), 0) AS revenue
         FROM pedidos_clientes
         WHERE estado <> 'cancelado'
           AND creado_en >= CURRENT_DATE - INTERVAL 29 DAY
           AND creado_en < CURRENT_DATE + INTERVAL 1 DAY"
    )->fetch(PDO::FETCH_ASSOC);
    $pickup = $pdo->query(
        "SELECT SUM(pickup_branch_id IS NOT NULL AND pickup_status = 'pendiente') AS pickup_pending,
                SUM(pickup_branch_id IS NOT NULL AND pickup_status = 'listo') AS pickup_ready,
                SUM(estado_pago = 'en_verificacion') AS payment_verification
         FROM pedidos_clientes
         WHERE estado <> 'cancelado'"
    )->fetch(PDO::FETCH_ASSOC);
    $survey = $pdo->query(
        'SELECT COUNT(*) AS response_count,
                COALESCE(AVG(calificacion), 0) AS average_rating,
                COALESCE(AVG(recomendaria), 0) AS average_recommendation,
                SUM(tiempo_espera = \'lento\') AS slow_pickups,
                SUM(condicion_productos = \'danada\') AS damaged_products
         FROM encuestas_pedido'
    )->fetch(PDO::FETCH_ASSOC);
    $pendingReviews = (int) $pdo->query(
        "SELECT COUNT(*) FROM resenas_tienda WHERE estado = 'pendiente'"
    )->fetchColumn();

    return [
        'order_count' => (int) $orders['order_count'],
        'revenue' => (float) $orders['revenue'],
        'pickup_pending' => (int) ($pickup['pickup_pending'] ?? 0),
        'pickup_ready' => (int) ($pickup['pickup_ready'] ?? 0),
        'payment_verification' => (int) ($pickup['payment_verification'] ?? 0),
        'survey_count' => (int) $survey['response_count'],
        'average_rating' => (float) $survey['average_rating'],
        'average_recommendation' => (float) $survey['average_recommendation'],
        'slow_pickups' => (int) ($survey['slow_pickups'] ?? 0),
        'damaged_products' => (int) ($survey['damaged_products'] ?? 0),
        'pending_reviews' => $pendingReviews,
    ];
}
