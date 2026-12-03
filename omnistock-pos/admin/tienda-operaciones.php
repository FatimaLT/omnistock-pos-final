<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/app_paths.php';
$user = require_admin_user();
$appBasePath = app_base_path();
$featureTitle = 'Operación de tienda online';
$featureDescription = 'Seguimiento de pedidos, encuestas y reseñas de clientes de la tienda online.';
$activeFeature = 'store-operations';
foreach (['store_operations_csrf', 'ai_csrf'] as $tokenName) {
    if (!isset($_SESSION[$tokenName]) || !is_string($_SESSION[$tokenName])) {
        $_SESSION[$tokenName] = bin2hex(random_bytes(32));
    }
}
$storeOperationsCsrf = $_SESSION['store_operations_csrf'];
$aiCsrf = $_SESSION['ai_csrf'];
require __DIR__ . '/../components/templates/feature-layout-start.php';
?>
<section class="feature-heading store-ops-heading">
  <div>
    <p class="eyebrow">CANAL ONLINE</p>
    <h1>Operación de tienda</h1>
    <p>Prepara recogidas, revisa la experiencia de compra y modera reseñas online. Los cambios requieren acción administrativa.</p>
  </div>
  <a class="secondary-button" href="<?= htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8') ?>/admin/promociones.php">Administrar promociones</a>
  <button class="secondary-button" id="store-ops-refresh" type="button">Actualizar</button>
</section>
<p class="store-ops-state" id="store-ops-state" role="status" aria-live="polite">Consultando datos reales…</p>
<div class="feature-alert error store-ops-error" id="store-ops-error" role="alert" hidden></div>
<section class="store-ops-metrics" id="store-ops-metrics" aria-label="Indicadores de tienda online" hidden></section>
<section class="feature-card store-ops-briefing" aria-labelledby="store-ops-briefing-title">
  <div class="feature-card-heading">
    <div><p class="eyebrow">COPILOTO DE SOLO LECTURA</p><h2 id="store-ops-briefing-title">Pulso operativo</h2></div>
    <button class="secondary-button" id="store-ops-ai" type="button" disabled>Generar resumen IA</button>
  </div>
  <p id="store-ops-briefing" role="status" aria-live="polite">El resumen de IA solo se ejecuta cuando lo solicitas. No puede cambiar pedidos, precios ni inventario.</p>
</section>
<section class="feature-card store-ops-orders" aria-labelledby="store-ops-orders-title">
  <div class="feature-card-heading"><div><p class="eyebrow">PREPARACIÓN</p><h2 id="store-ops-orders-title">Pedidos pendientes</h2></div></div>
  <div class="store-ops-table-wrap">
    <table class="store-ops-table">
      <caption class="sr-only">Pedidos pendientes de entrega, recogida o verificación de pago</caption>
      <thead><tr><th>Folio</th><th>Cliente</th><th>Sucursal</th><th>Total</th><th>Pago</th><th>Estado</th><th>Acción</th></tr></thead>
      <tbody id="store-ops-order-rows"></tbody>
    </table>
  </div>
</section>
<section class="feature-card store-ops-reviews" aria-labelledby="store-ops-reviews-title">
  <div class="feature-card-heading"><div><p class="eyebrow">RESEÑAS ONLINE</p><h2 id="store-ops-reviews-title">Moderación de clientes</h2></div></div>
  <div class="store-ops-review-list" id="store-ops-review-list"></div>
</section>
<script>
  window.omniStockStoreOperations = {
    csrf: <?= json_encode($storeOperationsCsrf) ?>,
    aiCsrf: <?= json_encode($aiCsrf) ?>,
  };
</script>
<script src="<?= htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8') ?>/assets/js/store-operations.js" defer></script>
<?php require __DIR__ . '/../components/templates/feature-layout-end.php'; ?>
