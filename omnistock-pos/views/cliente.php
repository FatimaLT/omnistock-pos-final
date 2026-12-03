<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/app_paths.php';

start_user_session();
if (isset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['username'])) {
    $user = [
        'id' => (int) $_SESSION['user_id'],
        'role' => (string) $_SESSION['role'],
        'username' => (string) $_SESSION['username'],
    ];
} else {
    $user = [
        'id' => 0,
        'role' => 'invitado',
        'username' => 'Invitado',
    ];
}
$appBasePath = app_base_path();
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$username = $escape($user['username']);
$canOrder = $user['role'] === 'cliente';

if (!isset($_SESSION['store_csrf']) || !is_string($_SESSION['store_csrf']) || strlen($_SESSION['store_csrf']) < 64) {
    $_SESSION['store_csrf'] = bin2hex(random_bytes(32));
}
if ($canOrder && (!isset($_SESSION['ai_csrf']) || !is_string($_SESSION['ai_csrf']))) {
    $_SESSION['ai_csrf'] = bin2hex(random_bytes(32));
}
if (!isset($_SESSION['store_order_token']) || !is_string($_SESSION['store_order_token']) || strlen($_SESSION['store_order_token']) < 64) {
    $_SESSION['store_order_token'] = bin2hex(random_bytes(32));
}

$base = $escape($appBasePath);
$csrfToken = $escape($_SESSION['store_csrf']);
$orderToken = $escape($_SESSION['store_order_token']);
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <meta name="description" content="Compra en línea en OmniStock: catálogo con precios y existencias reales, pago demo, recogida en sucursal y seguimiento de tu pedido.">
  <meta name="theme-color" content="#f5f8fc">
  <title>Tienda en línea · OmniStock</title>
  <link rel="stylesheet" href="<?= $base ?>/assets/css/storefront.css">
  <link rel="stylesheet" href="<?= $base ?>/assets/css/receipt-satisfaction.css">
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script>
</head>
<body class="storefront-body">
  <a class="store-skip-link" href="#store-catalog">Saltar al catálogo</a>
  <div
    class="store-app"
    id="store-app"
    data-base-path="<?= $base ?>"
    data-catalog-url="<?= $base ?>/api/products.php"
    data-promotions-url="<?= $base ?>/api/promotions.php"
    data-orders-url="<?= $base ?>/api/client-orders.php"
    data-order-ticket-url="<?= $base ?>/client-order-ticket.php"
    data-pickup-url="<?= $base ?>/api/pickup-points.php"
    data-notifications-url="<?= $base ?>/api/client-notifications.php"
    data-reviews-url="<?= $base ?>/api/store-reviews.php"
    data-ai-url="<?= $base ?>/api/ai.php"
    data-csrf-token="<?= $csrfToken ?>"
    data-order-token="<?= $orderToken ?>"
    data-ai-csrf-token="<?= $canOrder ? $escape($_SESSION['ai_csrf']) : '' ?>"
    data-can-order="<?= $canOrder ? 'true' : 'false' ?>"
    data-cart-owner="<?= $canOrder ? (int) $user['id'] : 'guest' ?>"
    data-login-url="<?= $base ?>/login.php?next=tienda"
    data-purchase-mode="<?= ($_GET['mode'] ?? '') === 'presencial' ? 'presencial' : 'enlinea' ?>"
  >
    <header class="store-header">
      <a class="store-brand" href="<?= $base ?>/tienda.php">
        <span class="store-brand-mark" aria-hidden="true">O</span>
        <span class="store-brand-word">omni<span>stock</span><small>TIENDA EN LÍNEA</small></span>
      </a>
      <form class="store-search" role="search" id="store-search-form">
        <label class="sr-only" for="store-search">Buscar productos</label>
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg>
        <input id="store-search" type="search" autocomplete="off" placeholder="¿Qué estás buscando hoy?" aria-label="Buscar por producto, categoría o código">
        <button type="submit">Buscar</button>
      </form>
      <nav class="store-actions" aria-label="Cuenta y carrito">
        <?php if ($canOrder): ?>
          <button class="store-notification-button" id="store-notifications-open" type="button" aria-label="Notificaciones" aria-haspopup="dialog">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
            <span id="store-notification-count" hidden>0</span>
          </button>
          <button class="store-orders-button" id="store-orders-open" type="button">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3h10v18l-5-3-5 3z"/><path d="M9.5 8h5M9.5 12h5"/></svg>
            <span>Mis pedidos</span>
          </button>
        <?php endif; ?>
        <span class="store-user"><span class="store-user-dot" aria-hidden="true"></span><?= $username ?></span>
        <a class="store-logout" href="<?= $base ?>/logout.php">Salir</a>
        <?php if ($canOrder): ?>
          <button class="store-cart-button" id="store-cart-open" type="button" aria-haspopup="dialog" aria-controls="store-cart-dialog">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4h2l2.1 11.1a2 2 0 0 0 2 1.6h8.8a2 2 0 0 0 1.9-1.4L22 8H6"/><circle cx="10" cy="20" r="1"/><circle cx="18" cy="20" r="1"/></svg>
            <span>Carrito</span><span class="store-cart-count" id="store-cart-count" aria-label="0 productos">0</span>
          </button>
        <?php endif; ?>
      </nav>
    </header>

    <nav class="store-section-nav" aria-label="Secciones de la tienda">
      <a href="#store-catalog">Catálogo</a>
      <?php if ($canOrder): ?><a href="#store-recommendations">Para ti</a><?php endif; ?>
      <a href="#store-customer-reviews">Opiniones verificadas</a>
    </nav>

    <main>
      <fieldset class="store-purchase-mode">
        <legend>¿Cómo quieres comprar?</legend>
        <label><input type="radio" name="purchase_mode" value="enlinea" <?= ($_GET['mode'] ?? '') !== 'presencial' ? 'checked' : '' ?>><span><strong>En línea</strong><small>Entrega a domicilio</small></span></label>
        <label><input type="radio" name="purchase_mode" value="presencial" <?= ($_GET['mode'] ?? '') === 'presencial' ? 'checked' : '' ?>><span><strong>Presencial</strong><small>Recoger y pagar en sucursal</small></span></label>
        <?php if (!$canOrder && $user['role'] === 'invitado'): ?><button class="store-secondary-button" type="button" id="store-mode-login">Iniciar sesión para comprar</button><?php endif; ?>
      </fieldset>
      <section class="store-hero" aria-labelledby="store-hero-title">
        <div class="store-hero-copy">
          <p class="store-eyebrow"><span aria-hidden="true">✦</span> TODO LO QUE NECESITAS, EN UN SOLO LUGAR</p>
          <h1 id="store-hero-title">Tu próxima compra<br><span>empieza aquí.</span></h1>
          <p class="store-hero-text">Explora productos seleccionados, encuentra lo que buscas y recíbelo sin complicaciones.</p>
          <a class="store-primary-button" href="#store-catalog">Comprar ahora <span aria-hidden="true">→</span></a>
          <?php if (!$canOrder): ?>
            <p class="store-role-notice">Tu cuenta puede consultar el catálogo. Para comprar, inicia sesión con una cuenta cliente.</p>
            <?php if ($user['role'] === 'invitado'): ?>
              <a class="store-secondary-button store-login-link" href="<?= $base ?>/login.php?next=tienda">Iniciar sesión para comprar</a>
            <?php endif; ?>
          <?php endif; ?>
          <div class="store-hero-stats" aria-label="Resumen del catálogo">
            <span><strong id="store-live-product-count">—</strong><small>productos del catálogo</small></span>
            <span class="store-hero-stat-divider" aria-hidden="true"></span>
            <span><strong id="store-live-stock-count">—</strong><small>con existencias</small></span>
          </div>
        </div>
        <div class="store-hero-art" aria-hidden="true">
          <div class="store-hero-products" id="store-hero-products"></div>
        </div>
      </section>

      <section class="store-benefits" aria-label="Beneficios de la tienda">
        <div class="store-benefit">
          <span class="store-benefit-icon" aria-hidden="true">↗</span>
          <span><strong>Envío demo</strong><small>Sin costo en esta demostración</small></span>
        </div>
        <div class="store-benefit">
          <span class="store-benefit-icon store-benefit-icon-blue" aria-hidden="true">◇</span>
          <span><strong>Pago seguro demo</strong><small>No se realiza ningún cobro</small></span>
        </div>
        <div class="store-benefit">
          <span class="store-benefit-icon store-benefit-icon-amber" aria-hidden="true">↺</span>
          <span><strong>Compra sin riesgo</strong><small>Pedidos de demostración</small></span>
        </div>
      </section>

      <section
        class="store-category-carousel"
        id="store-category-carousel"
        role="region"
        aria-roledescription="carrusel"
        aria-labelledby="store-category-carousel-title"
        hidden
      >
        <div class="store-category-carousel-heading">
          <div>
            <p class="store-eyebrow">DESCUBRE EL CATÁLOGO</p>
            <h2 id="store-category-carousel-title">Explora por categoría</h2>
            <p>Un producto destacado de cada categoría disponible.</p>
          </div>
          <div class="store-category-carousel-controls" aria-label="Controles del carrusel">
            <button type="button" id="store-category-carousel-prev" aria-label="Ver categoría anterior">
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
            </button>
            <button type="button" id="store-category-carousel-toggle" aria-label="Pausar carrusel">
              <svg class="store-carousel-pause-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5h3v14H8zM15 5h3v14h-3z"/></svg>
              <svg class="store-carousel-play-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m8 5 12 7-12 7z"/></svg>
            </button>
            <button type="button" id="store-category-carousel-next" aria-label="Ver categoría siguiente">
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
            </button>
          </div>
        </div>
        <div class="store-category-carousel-track" id="store-category-carousel-track" role="list" aria-label="Productos por categoría" tabindex="0" aria-live="off"></div>
        <div class="store-category-carousel-indicators" id="store-category-carousel-indicators" aria-label="Elegir una categoría"></div>
        <p class="sr-only" id="store-category-carousel-status" aria-live="polite" aria-atomic="true"></p>
      </section>

      <?php if ($canOrder): ?>
        <section class="store-recommendations" id="store-recommendations" aria-labelledby="store-recommendations-title" hidden>
          <div class="store-recommendations-heading">
            <div>
              <p class="store-eyebrow">SELECCIÓN PERSONALIZADA</p>
              <h2 id="store-recommendations-title">Ideas que combinan con tus compras</h2>
              <p id="store-recommendations-message" role="status" aria-live="polite">Buscando productos disponibles para ti…</p>
            </div>
            <span class="store-recommendations-trust">Basado en tu historial y el catálogo real</span>
          </div>
          <div class="store-recommendations-grid" id="store-recommendations-grid"></div>
        </section>
      <?php endif; ?>

      <section class="store-catalog-section" id="store-offers" aria-labelledby="store-offers-title">
        <div class="store-section-heading"><div><p class="store-eyebrow">PROMOCIONES VIGENTES</p><h2 id="store-offers-title">OFERTONES</h2><p id="store-offers-status" role="status">Cargando ofertas…</p></div></div>
        <div class="store-product-grid" id="store-offers-grid"></div>
      </section>
      <section class="store-catalog-section" id="store-catalog" aria-labelledby="store-catalog-title">
        <div class="store-section-heading">
          <div>
            <p class="store-eyebrow">CATÁLOGO OMNISTOCK</p>
            <h2 id="store-catalog-title">Encuentra tus favoritos</h2>
            <p>Productos disponibles para ti, con existencias actualizadas.</p>
          </div>
          <label class="store-sort-label" for="store-sort">
            <span>Ordenar por</span>
            <select id="store-sort">
              <option value="relevance">Relevancia</option>
              <option value="price-low">Precio: menor a mayor</option>
              <option value="price-high">Precio: mayor a menor</option>
              <option value="name">Nombre</option>
            </select>
          </label>
        </div>

        <div class="store-catalog-tools">
          <div class="store-category-chips" id="store-category-chips" role="group" aria-label="Filtrar por categoría"></div>
          <label class="store-available-filter">
            <input id="store-available-only" type="checkbox">
            <span class="store-switch" aria-hidden="true"></span>
            <span>Solo disponibles</span>
          </label>
        </div>

        <p class="store-status" id="store-status" role="status" aria-live="polite">Cargando productos…</p>
        <button class="store-secondary-button" id="store-retry" type="button" hidden>Intentar nuevamente</button>
        <div class="store-product-grid" id="store-product-grid" aria-live="polite" aria-busy="true"></div>
      </section>

      <section class="store-customer-reviews" id="store-customer-reviews" aria-labelledby="store-customer-reviews-title">
        <div class="store-section-heading">
          <div>
            <p class="store-eyebrow">COMPRAS VERIFICADAS</p>
            <h2 id="store-customer-reviews-title">Opiniones de clientes</h2>
            <p id="store-customer-review-summary" role="status" aria-live="polite">Cargando opiniones aprobadas…</p>
          </div>
        </div>
        <div class="store-customer-review-list" id="store-customer-review-list"></div>
      </section>
    </main>

    <footer class="store-footer">
      <a class="store-brand store-brand-footer" href="<?= $base ?>/tienda.php">
        <span class="store-brand-mark" aria-hidden="true">O</span>
        <span class="store-brand-word">omni<span>stock</span></span>
      </a>
      <p>Experiencia de compra de demostración. No se procesan pagos reales.</p>
      <span>© OmniStock</span>
    </footer>

    <div class="store-toast" id="store-toast" role="status" aria-live="polite" hidden></div>

    <dialog class="store-dialog store-quick-dialog" id="store-quick-dialog" aria-labelledby="store-quick-title">
      <div class="store-dialog-heading">
        <h2 id="store-quick-title">Vista rápida</h2>
        <button class="store-icon-button" type="button" data-dialog-close aria-label="Cerrar vista rápida">×</button>
      </div>
      <div id="store-quick-content"></div>
    </dialog>

    <?php if ($canOrder): ?>
      <dialog class="store-dialog store-drawer" id="store-cart-dialog" aria-labelledby="store-cart-title">
        <div class="store-dialog-heading">
          <div><p class="store-eyebrow">TU SELECCIÓN</p><h2 id="store-cart-title">Tu carrito <span id="store-cart-heading-count"></span></h2></div>
          <button class="store-icon-button" type="button" data-dialog-close aria-label="Cerrar carrito">×</button>
        </div>
        <section id="store-cart-step" aria-label="Productos en el carrito">
          <div id="store-cart-empty" class="store-empty-state" hidden>
            <div class="store-empty-art" aria-hidden="true"><span>⌑</span></div>
            <h3>Tu carrito está esperando</h3>
            <p>Agrega productos del catálogo para empezar tu compra.</p>
            <button class="store-secondary-button" type="button" data-dialog-close>Seguir explorando</button>
          </div>
          <div class="store-cart-lines" id="store-cart-lines"></div>
          <div class="store-cart-summary" id="store-cart-summary">
            <div><span>Subtotal</span><strong id="store-cart-subtotal"></strong></div>
            <div><span>IVA (16%)</span><strong id="store-cart-tax"></strong></div>
            <div class="store-total-row"><span>Total</span><strong id="store-cart-total"></strong></div>
            <p>El pago y el envío son de demostración. No se realiza ningún cobro.</p>
            <button class="store-primary-button store-full-button" id="store-checkout-open" type="button">Finalizar compra <span aria-hidden="true">→</span></button>
          </div>
        </section>
        <section id="store-checkout-step" aria-label="Datos del pedido" hidden>
          <button class="store-back-button" id="store-checkout-back" type="button">← Volver al carrito</button>
          <div class="store-checkout-intro">
            <ol class="store-checkout-progress" aria-label="Progreso de compra">
              <li><span>1</span> Carrito</li>
              <li class="is-current" data-checkout-progress="delivery" aria-current="step"><span>2</span> Entrega</li>
              <li data-checkout-progress="payment"><span>3</span> Pago</li>
              <li data-checkout-progress="confirmation"><span>4</span> Confirmación</li>
            </ol>
            <p class="store-eyebrow">COMPRA SEGURA DE DEMOSTRACIÓN</p>
            <h3>¿A dónde lo enviamos?</h3>
            <p>Completa tus datos y elige cómo quieres pagar. La tarjeta es una simulación; no se realiza ningún cobro.</p>
          </div>
          <form id="store-checkout-form" novalidate>
            <section id="store-delivery-stage" aria-label="Paso de entrega">
            <label class="store-field">Nombre completo
              <input name="name" type="text" maxlength="160" autocomplete="name" required>
            </label>
            <div class="store-form-row">
              <label class="store-field">Correo electrónico
                <input name="email" type="email" maxlength="190" autocomplete="email" required>
              </label>
              <label class="store-field">Teléfono
                <input name="phone" type="tel" maxlength="40" autocomplete="tel" required>
              </label>
            </div>
            <label class="store-field">Dirección de entrega
              <textarea name="address" maxlength="500" rows="3" autocomplete="street-address" required></textarea>
            </label>
            <fieldset class="store-delivery-options">
              <legend>¿Cómo recibes tu pedido?</legend>
              <label><input type="radio" name="delivery_type" value="pickup"><span><strong>Recoger en sucursal</strong><small>Elegir punto de recogida</small></span></label>
              <label><input type="radio" name="delivery_type" value="domicilio" checked><span><strong>Entrega a domicilio</strong><small>Demostración sin costo</small></span></label>
            </fieldset>
            <section class="store-pickup-section" id="store-pickup-section" aria-label="Sucursales de recogida">
              <button class="store-secondary-button" id="store-use-location" type="button">Usar mi ubicación</button>
              <p class="store-map-status" id="store-map-status" role="status" aria-live="polite">Cargando sucursales…</p>
              <div class="store-pickup-map" id="store-pickup-map" role="region" aria-label="Mapa de sucursales"></div>
              <div class="store-pickup-list" id="store-pickup-list"></div>
              <input type="hidden" name="pickup_branch_id" id="store-pickup-branch-id">
            </section>
            <div class="store-delivery-note"><span aria-hidden="true">↗</span><span><strong>Envío a domicilio</strong><small>Modalidad de entrega demo, sin costo</small></span></div>
            <button class="store-primary-button store-full-button" id="store-payment-next" type="button">Continuar al pago <span aria-hidden="true">→</span></button>
            </section>

            <section id="store-payment-stage" aria-label="Paso de pago" hidden>
              <button class="store-back-button" id="store-payment-back" type="button">← Volver a entrega</button>
              <fieldset class="store-payment-options" id="store-payment-options" tabindex="-1">
                <legend>Elige tu método de pago</legend>
                <label class="store-payment-option">
                  <input type="radio" name="payment_method" value="efectivo" checked>
                  <span class="store-payment-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M6 9h.01M18 15h.01"/></svg></span>
                  <span><strong>Efectivo al recoger</strong><small>Paga en la sucursal cuando recibas tu pedido.</small></span>
                </label>
                <label class="store-payment-option">
                  <input type="radio" name="payment_method" value="tarjeta">
                  <span class="store-payment-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h3"/></svg></span>
                  <span><strong>Tarjeta demo</strong><small>Autorización simulada, no se cobra.</small></span>
                </label>
                <label class="store-payment-option">
                  <input type="radio" name="payment_method" value="transferencia">
                  <span class="store-payment-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 8h15m-4-4 4 4-4 4M20 16H5m4 4-4-4 4-4"/></svg></span>
                  <span><strong>Transferencia</strong><small>Recibirás una referencia única para validar tu pago.</small></span>
                </label>
              </fieldset>

              <div class="store-payment-panel" id="store-cash-panel">
                <strong>Paga al recoger</strong>
                <p>Tu pedido quedará pendiente de pago. Lleva el total exacto a la sucursal seleccionada.</p>
              </div>
              <div class="store-payment-panel" id="store-card-panel" hidden>
                <label class="store-field">PIN demo de 4 dígitos
                  <input id="store-demo-card-pin" type="password" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" autocomplete="off" aria-describedby="store-card-note">
                </label>
                <p id="store-card-note" class="store-payment-hint">Solo se valida en este navegador. No se envía ni se guarda. Simulación sin cargo real.</p>
              </div>
              <div class="store-payment-panel" id="store-transfer-panel" hidden>
                <p class="store-payment-hint" id="store-transfer-status" role="status" aria-live="polite">Cargando datos bancarios…</p>
                <dl class="store-transfer-details">
                  <div><dt>Banco</dt><dd id="store-transfer-bank"></dd></div>
                  <div><dt>CLABE</dt><dd id="store-transfer-clabe"></dd></div>
                  <div><dt>Titular</dt><dd id="store-transfer-holder"></dd></div>
                  <div><dt>Concepto</dt><dd id="store-transfer-concept"></dd></div>
                  <div><dt>Referencia de tu pedido</dt><dd id="store-transfer-reference"></dd></div>
                </dl>
                <p class="store-transfer-countdown" id="store-transfer-countdown" role="timer" aria-live="off">Tiempo sugerido para completar: 05:00</p>
                <p class="store-payment-hint">Al confirmar, el pedido quedará <strong>en verificación</strong>; el sistema no confirma depósitos automáticamente.</p>
              </div>

              <div class="store-payment-summary" aria-label="Resumen del pedido">
                <div><span>Subtotal</span><strong id="store-checkout-subtotal"></strong></div>
                <div><span>IVA (16%)</span><strong id="store-checkout-tax"></strong></div>
                <div class="store-payment-summary-total"><span>Total</span><strong id="store-checkout-total"></strong></div>
              </div>
              <button class="store-primary-button store-full-button" id="store-order-submit" type="submit">Pagar y confirmar pedido <span aria-hidden="true">→</span></button>
            </section>
            <p class="store-form-error" id="store-form-error" role="alert" hidden></p>
          </form>
        </section>
      </dialog>

      <dialog class="store-dialog store-orders-dialog" id="store-orders-dialog" aria-labelledby="store-orders-title">
        <div class="store-dialog-heading">
          <div><p class="store-eyebrow">TU ACTIVIDAD</p><h2 id="store-orders-title">Mis pedidos</h2></div>
          <button class="store-icon-button" type="button" data-dialog-close aria-label="Cerrar mis pedidos">×</button>
        </div>
        <div id="store-orders-list" class="store-orders-list" aria-live="polite"></div>
      </dialog>

      <dialog class="store-dialog store-tracking-dialog" id="store-tracking-dialog" aria-labelledby="store-tracking-title">
        <div class="store-dialog-heading">
          <div><p class="store-eyebrow">SEGUIMIENTO</p><h2 id="store-tracking-title">Tu pedido</h2></div>
          <button class="store-icon-button" type="button" data-dialog-close aria-label="Cerrar seguimiento">×</button>
        </div>
        <div id="store-tracking-content" class="store-tracking-content"></div>
        <?php require __DIR__ . '/../components/molecules/store-satisfaction-form.php'; ?>
      </dialog>

      <dialog class="store-dialog store-notifications-dialog" id="store-notifications-dialog" aria-labelledby="store-notifications-title">
        <div class="store-dialog-heading">
          <div><p class="store-eyebrow">ACTUALIZACIONES</p><h2 id="store-notifications-title">Notificaciones</h2></div>
          <button class="store-icon-button" type="button" data-dialog-close aria-label="Cerrar notificaciones">×</button>
        </div>
        <button class="store-secondary-button store-browser-notifications" id="store-enable-browser-notifications" type="button">Activar avisos del navegador</button>
        <p class="store-map-status" id="store-browser-notifications-status" role="status" aria-live="polite">Los avisos del navegador solo se solicitan si los activas.</p>
        <p class="store-map-status" id="store-notifications-load-status" role="status" aria-live="polite"></p>
        <div id="store-notifications-list" class="store-notifications-list"></div>
      </dialog>

      <dialog class="store-dialog store-confirmation-dialog" id="store-confirmation-dialog" aria-labelledby="store-confirmation-title">
        <div class="store-confirmation-mark" aria-hidden="true">✓</div>
        <p class="store-eyebrow">¡LISTO!</p>
        <h2 id="store-confirmation-title">Pedido confirmado</h2>
        <p class="store-confirmation-copy" id="store-confirmation-copy"></p>
        <div class="store-confirmation-folio"><span>Folio de pedido</span><strong id="store-confirmation-folio"></strong></div>
        <div class="store-confirmation-payment" id="store-confirmation-delivery"></div>
        <div class="store-confirmation-lines" id="store-confirmation-lines"></div>
        <div class="store-confirmation-amounts"><span>Subtotal</span><strong id="store-confirmation-subtotal"></strong><span>IVA (16%)</span><strong id="store-confirmation-tax"></strong></div>
        <div class="store-confirmation-total"><span>Total</span><strong id="store-confirmation-total"></strong></div>
        <div class="store-confirmation-payment" id="store-confirmation-payment"></div>
        <button class="store-secondary-button store-full-button" id="store-confirmation-print" type="button">Imprimir ticket</button>
        <a class="store-secondary-button store-order-ticket-link" id="store-confirmation-ticket" target="_blank" rel="noopener" hidden>Ver / imprimir ticket</a>
        <button class="store-secondary-button store-full-button" id="store-confirmation-track" type="button">Ver dónde estará mi pedido</button>
        <button class="store-primary-button store-full-button" id="store-continue-shopping" type="button">Cerrar y seguir comprando</button>
      </dialog>
      <div class="store-processing-overlay" id="store-processing-overlay" hidden role="status" aria-live="assertive" aria-atomic="true">
        <div class="store-processing-card"><span class="store-processing-spinner" aria-hidden="true"></span><strong>Procesando pago</strong><small>Espera un momento, no cierres esta ventana.</small></div>
      </div>
    <?php endif; ?>
  </div>
  <script src="<?= $base ?>/assets/js/storefront-utils.js" defer></script>
  <script src="<?= $base ?>/assets/js/cliente-storefront.js" defer></script>
</body>
</html>
