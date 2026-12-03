<?php
declare(strict_types=1);

require_once __DIR__ . '/product_catalog.php';
require_once __DIR__ . '/client_orders.php';

function promotion_percent_price_cents(int $base, int $basisPoints): int
{
    if ($base < 0 || $basisPoints < 1 || $basisPoints > 9999) {
        throw new InvalidArgumentException('El porcentaje de una promoción no es válido.');
    }
    return intdiv($base * (10000 - $basisPoints) + 5000, 10000);
}

function promotion_catalog(PDO $pdo): array
{
    $map = product_catalog_map(product_catalog_columns($pdo));
    if (!isset($map['id'], $map['name'], $map['price'])) {
        throw new RuntimeException('El catálogo no permite calcular promociones.');
    }
    $id = product_catalog_identifier($map['id']);
    $name = product_catalog_identifier($map['name']);
    $price = product_catalog_identifier($map['price']);
    $category = isset($map['category']) ? 'p.' . product_catalog_identifier($map['category']) : "''";
    $join = '';
    if (isset($map['category_id'])) {
        $categoryExists = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categorias'")->fetchColumn();
        if ($categoryExists) {
            $categories = product_catalog_map(product_catalog_columns($pdo, 'categorias'));
            if (isset($categories['id'], $categories['name'])) {
                $category = 'c.' . product_catalog_identifier($categories['name']);
                $join = ' LEFT JOIN categorias AS c ON p.' . product_catalog_identifier($map['category_id']) .
                    ' = c.' . product_catalog_identifier($categories['id']);
            }
        }
    }
    return $pdo->query("SELECT p.$id AS id, p.$name AS name, p.$price AS price, $category AS category FROM productos AS p$join ORDER BY p.$name")->fetchAll(PDO::FETCH_ASSOC);
}

function promotion_product_prices(PDO $pdo, bool $lock = false): array
{
    $rows = promotion_catalog($pdo);
    $promotions = $pdo->query(
        'SELECT id, titulo, descripcion, producto_id, categoria, porcentaje, precio_promocional, vigente_hasta
         FROM promociones WHERE activa = 1 AND vigente_desde <= CURRENT_TIMESTAMP AND vigente_hasta >= CURRENT_TIMESTAMP
         ORDER BY id' . ($lock ? ' FOR UPDATE' : '')
    )->fetchAll(PDO::FETCH_ASSOC);
    $associations = $pdo->query('SELECT promocion_id, producto_id FROM promocion_productos' . ($lock ? ' FOR UPDATE' : ''))->fetchAll(PDO::FETCH_ASSOC);
    $linked = [];
    foreach ($associations as $association) {
        $linked[(string) $association['promocion_id']][(string) $association['producto_id']] = true;
    }

    $result = [];
    foreach ($rows as $product) {
        $base = client_order_price_cents($product['price']);
        $productId = (string) $product['id'];
        foreach ($promotions as $promotion) {
            $categoryPromotion = $promotion['categoria'] !== null && $promotion['categoria'] !== '';
            $matches = $categoryPromotion
                ? (string) $promotion['categoria'] === (string) $product['category']
                : ((string) ($promotion['producto_id'] ?? '') === $productId || isset($linked[(string) $promotion['id']][$productId]));
            if (!$matches) {
                continue;
            }
            if ($categoryPromotion) {
                $basisPoints = (int) round((float) $promotion['porcentaje'] * 100);
                $discounted = promotion_percent_price_cents($base, $basisPoints);
            } else {
                $discounted = client_order_price_cents($promotion['precio_promocional']);
            }
            if ($discounted <= 0 || $discounted >= $base || (isset($result[$productId]) && $result[$productId]['price_cents'] <= $discounted)) {
                continue;
            }
            $result[$productId] = [
                'id' => (int) $promotion['id'],
                'product_id' => $productId,
                'title' => (string) $promotion['titulo'],
                'description' => (string) $promotion['descripcion'],
                'original_price_cents' => $base,
                'price_cents' => $discounted,
                'ends_at' => (string) $promotion['vigente_hasta'],
            ];
        }
    }
    return $result;
}
