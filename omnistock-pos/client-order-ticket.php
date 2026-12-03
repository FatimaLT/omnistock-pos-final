<?php
declare(strict_types=1);

require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/database.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

start_user_session();
if (!isset($_SESSION['user_id'], $_SESSION['role']) || $_SESSION['role'] !== 'cliente') {
    http_response_code(isset($_SESSION['user_id']) ? 403 : 401);
    exit('Inicia sesión con la cuenta cliente que realizó el pedido.');
}

$userId = filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$orderId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($userId === false || $orderId === false) {
    http_response_code(404);
    exit('No se encontró el comprobante solicitado.');
}
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Método no permitido.');
}

try {
    $pdo = database_connection();
    $orderQuery = $pdo->prepare(
        'SELECT id, folio, estado, subtotal, iva, total, nombre_cliente, creado_en,
                metodo_pago, estado_pago, referencia_pago
         FROM pedidos_clientes
         WHERE id = :order_id AND usuario_id = :user_id
         LIMIT 1'
    );
    $orderQuery->execute(['order_id' => $orderId, 'user_id' => $userId]);
    $order = $orderQuery->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        http_response_code(404);
        exit('No se encontró el comprobante solicitado.');
    }

    $detailsQuery = $pdo->prepare(
        'SELECT nombre_producto, precio_unitario, cantidad, subtotal
         FROM pedido_detalle
         WHERE pedido_id = :order_id
         ORDER BY id'
    );
    $detailsQuery->execute(['order_id' => $orderId]);
    $details = $detailsQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    error_log('OmniStock web order receipt: ' . $exception->getMessage());
    http_response_code(503);
    exit('No se pudo cargar el comprobante. Inténtalo nuevamente.');
}

$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$basePath = $escape(app_base_path());
$storeName = getenv('OMNISTOCK_STORE_NAME') ?: 'OMNISTOCK';
$paymentLabels = [
    'efectivo' => 'Efectivo al recoger',
    'tarjeta' => 'Tarjeta demo',
    'transferencia' => 'Transferencia',
];
$paymentStatusLabels = [
    'pendiente' => 'Pendiente de pago',
    'pagado' => 'Pagado',
    'en_verificacion' => 'En verificación',
    'fallido' => 'Fallido',
];
$orderStatusLabels = [
    'pendiente' => 'Pendiente',
    'entregado' => 'Confirmado',
    'cancelado' => 'Cancelado',
];
$subtotal = (float) $order['subtotal'];
$taxRate = $subtotal > 0 ? (float) $order['iva'] / $subtotal * 100 : 0;
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#f4f4f5">
  <title>Ticket <?= $escape($order['folio']) ?> · <?= $escape($storeName) ?></title>
  <link rel="stylesheet" href="<?= $basePath ?>/assets/css/ticket.css">
</head>
<body>
  <div class="receipt-actions">
    <a href="<?= $basePath ?>/tienda.php">← Volver a la tienda</a>
    <button type="button" onclick="window.print()">Imprimir / Guardar PDF</button>
  </div>
  <main class="receipt">
    <header class="receipt-header">
      <div class="receipt-logo">O</div>
      <h1><?= $escape($storeName) ?></h1>
      <p>COMPROBANTE DE PEDIDO WEB</p>
    </header>
    <div class="receipt-meta">
      <div><span>Folio</span><strong><?= $escape($order['folio']) ?></strong></div>
      <div><span>Fecha</span><strong><?= $escape(date('d/m/Y H:i', strtotime((string) $order['creado_en']))) ?></strong></div>
      <div><span>Cliente</span><strong><?= $escape($order['nombre_cliente']) ?></strong></div>
      <div><span>Estado</span><strong><?= $escape($orderStatusLabels[$order['estado']] ?? $order['estado']) ?></strong></div>
    </div>
    <div class="receipt-divider"></div>
    <div class="receipt-columns"><span>DESCRIPCIÓN</span><span>IMPORTE</span></div>
    <div class="receipt-items">
      <?php foreach ($details as $detail): ?>
        <article class="receipt-item">
          <strong><?= $escape($detail['nombre_producto']) ?></strong>
          <div><span><?= (int) $detail['cantidad'] ?> × $<?= number_format((float) $detail['precio_unitario'], 2) ?></span><strong>$<?= number_format((float) $detail['subtotal'], 2) ?></strong></div>
        </article>
      <?php endforeach; ?>
    </div>
    <div class="receipt-divider"></div>
    <div class="receipt-totals">
      <div><span>Subtotal</span><strong>$<?= number_format($subtotal, 2) ?></strong></div>
      <div><span>IVA (<?= number_format($taxRate, 2) ?>%)</span><strong>$<?= number_format((float) $order['iva'], 2) ?></strong></div>
      <div class="receipt-grand-total"><span>TOTAL</span><strong>$<?= number_format((float) $order['total'], 2) ?></strong></div>
    </div>
    <div class="receipt-payment">
      <div><span>Forma de pago</span><strong><?= $escape($paymentLabels[$order['metodo_pago']] ?? $order['metodo_pago']) ?></strong></div>
      <div><span>Estado del pago</span><strong><?= $escape($paymentStatusLabels[$order['estado_pago']] ?? $order['estado_pago']) ?></strong></div>
      <?php if ($order['metodo_pago'] === 'transferencia' && $order['referencia_pago'] !== null): ?>
        <div><span>Referencia</span><strong><?= $escape($order['referencia_pago']) ?></strong></div>
      <?php endif; ?>
    </div>
    <footer class="receipt-footer"><strong>¡Gracias por tu compra!</strong><span>Conserva este comprobante</span></footer>
  </main>
</body>
</html>
