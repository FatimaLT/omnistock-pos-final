<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/app_paths.php';

$user = require_roles_user(['cliente', 'vendedor', 'admin']);
$appBasePath = app_base_path();
$base = htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8');
$username = htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Panel Cliente · OmniStock</title>
  <script src="<?= $base ?>/assets/js/theme-toggle.js"></script>
  <link rel="stylesheet" href="<?= $base ?>/assets/css/app.css">
  <link rel="stylesheet" href="<?= $base ?>/assets/css/theme-toggle.css">
</head>
<body>
  <div class="app-shell">
    <aside class="sidebar">
      <a class="brand" href="<?= $base ?>/views/cliente.php"><span class="brand-mark">O</span><span class="brand-name">omni<span>stock</span><small>PANEL CLIENTE</small></span></a>
      <div class="sidebar-label">CATÁLOGO</div>
      <nav class="main-nav" aria-label="Navegación principal">
        <a class="nav-item active" href="<?= $base ?>/views/cliente.php" aria-current="page"><span>Panel Cliente</span></a>
        <?php if ($user['role'] !== 'cliente'): ?><a class="nav-item" href="<?= $base ?>/index.php"><span>Punto de venta</span></a><?php endif; ?>
      </nav>
      <div class="sidebar-bottom">
        <div class="user-profile">
          <div class="avatar"><?= htmlspecialchars(strtoupper(substr($user['username'], 0, 2)), ENT_QUOTES, 'UTF-8') ?></div>
          <div class="user-copy"><strong><?= $username ?></strong><small><?= htmlspecialchars(ucfirst($user['role']), ENT_QUOTES, 'UTF-8') ?></small></div>
          <a class="more-button" href="<?= $base ?>/logout.php" aria-label="Cerrar sesión" title="Cerrar sesión">↪</a>
        </div>
      </div>
    </aside>
    <main class="workspace">
      <header class="topbar">
        <div class="breadcrumbs"><span>OmniStock</span><span class="crumb-separator">/</span><strong>Panel Cliente</strong></div>
        <div class="topbar-right"><?php require __DIR__ . '/../components/atoms/theme-toggle.php'; ?></div>
      </header>
      <section class="catalog" aria-labelledby="client-catalog-title" data-catalog-url="<?= $base ?>/api/products.php">
        <div class="page-heading"><div><p class="eyebrow">CONSULTA DE PRODUCTOS</p><h1 id="client-catalog-title">Panel Cliente</h1><p class="subtitle">Hola, <?= $username ?>. Consulta el catálogo disponible en modo lectura.</p></div></div>
        <div class="catalog-toolbar"><label class="search-box"><span>Buscar</span><input id="client-search" type="search" placeholder="Nombre, categoría o código" aria-label="Buscar productos"></label></div>
        <p id="client-catalog-status" class="catalog-status" role="status" aria-live="polite">Cargando catálogo...</p>
        <div id="client-products" class="product-grid"></div>
      </section>
    </main>
  </div>
  <script src="<?= $base ?>/assets/js/cliente-catalogo.js" defer></script>
</body>
</html>
