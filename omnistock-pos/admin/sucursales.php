<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/branch_store.php';

$admin = require_admin_user();
if (!branch_admin_enabled()) {
    http_response_code(404);
    exit('La administración de sucursales no está habilitada.');
}

if (!isset($_SESSION['branches_csrf'])) {
    $_SESSION['branches_csrf'] = bin2hex(random_bytes(32));
}
$errorMessage = '';
$successMessage = '';
$duplicateBranch = null;
$pdo = database_connection();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $csrfToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals((string) $_SESSION['branches_csrf'], $csrfToken)) {
        $errorMessage = 'La sesión expiró. Actualiza la página e inténtalo nuevamente.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'create') {
                branch_store_create($pdo, $_POST);
                $successMessage = 'La sucursal se creó correctamente.';
            } elseif ($action === 'update') {
                $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
                if ($id === false || $id === null || $id < 1) {
                    throw new InvalidArgumentException('Indica una sucursal válida para editar.');
                }
                branch_store_update($pdo, $id, $_POST);
                $successMessage = 'Los datos de la sucursal se actualizaron.';
            } elseif ($action === 'status') {
                $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
                $active = filter_var($_POST['active'] ?? null, FILTER_VALIDATE_INT);
                if ($id === false || $id === null || $id < 1 || !in_array($active, [0, 1], true)) {
                    throw new InvalidArgumentException('La solicitud de estado no es válida.');
                }
                branch_store_set_active($pdo, $id, $active === 1);
                $successMessage = $active === 1
                    ? 'La sucursal se activó correctamente.'
                    : 'La sucursal se desactivó correctamente.';
            } else {
                throw new InvalidArgumentException('La acción solicitada no es válida.');
            }
            $_SESSION['branches_csrf'] = bin2hex(random_bytes(32));
        } catch (BranchDuplicateException $exception) {
            $errorMessage = $exception->getMessage();
            if (!$exception->existingBranch['active']) {
                $duplicateBranch = $exception->existingBranch;
            }
        } catch (InvalidArgumentException | OutOfBoundsException $exception) {
            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('OmniStock branch administration: ' . $exception->getMessage());
            $errorMessage = 'No se pudo guardar la sucursal. Revisa la conexión a la base de datos.';
        } catch (RuntimeException $exception) {
            $errorMessage = $exception->getMessage();
        }
    }
}

$branches = branch_store_list($pdo, true);
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$csrfToken = (string) $_SESSION['branches_csrf'];
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#0b1120">
  <title>Sucursales · OmniStock POS</title>
  <script src="../assets/js/theme-toggle.js"></script>
  <link rel="stylesheet" href="../assets/css/app.css">
  <link rel="stylesheet" href="../assets/css/admin.css">
  <link rel="stylesheet" href="../assets/css/advanced-features.css">
  <link rel="stylesheet" href="../assets/css/theme-toggle.css">
  <link rel="stylesheet" href="../assets/css/premium-admin.css">
</head>
<body class="admin-page omni-premium-admin">
  <div class="admin-shell">
    <aside class="admin-sidebar">
      <a class="brand admin-brand" href="index.php"><span class="brand-mark">O</span><span class="brand-name">omni<span>stock</span><small>POS ENGINE</small></span></a>
      <div class="sidebar-label">ADMINISTRACIÓN</div>
      <nav class="admin-nav" aria-label="Navegación principal">
        <a class="admin-nav-link" href="index.php"><span>Catálogo</span></a>
        <a class="admin-nav-link" href="reports.php"><span>Reportes</span></a>
        <a class="admin-nav-link" href="sucursal-resumen.php"><span>Resumen de sucursales</span></a>
        <a class="admin-nav-link" href="tienda-operaciones.php"><span>Operación de tienda</span></a>
        <a class="admin-nav-link selected" href="sucursales.php" aria-current="page"><span>Administrar sucursales</span></a>
        <a class="admin-nav-link" href="messages.php"><span>Mensajería</span></a>
        <a class="admin-nav-link" href="users.php"><span>Usuarios</span></a>
        <a class="admin-nav-link" href="../index.php"><span>Punto de venta</span></a>
      </nav>
      <div class="admin-sidebar-footer">
        <div class="admin-user-avatar"><?= $escape(strtoupper(substr($admin['username'], 0, 2))) ?></div>
        <div class="admin-user-copy"><strong><?= $escape($admin['username']) ?></strong><span>Administrador</span></div>
        <a class="admin-logout" href="../logout.php" title="Cerrar sesión" aria-label="Cerrar sesión">↪</a>
      </div>
    </aside>
    <main class="admin-main">
      <header class="admin-topbar"><div><span>Administración</span><b>/</b><strong>Sucursales</strong></div><div class="theme-header-actions"><a href="../index.php" class="view-pos-link">Abrir POS <span>↗</span></a><?php require __DIR__ . '/../components/atoms/theme-toggle.php'; ?></div></header>
      <div class="admin-content feature-content">
        <section class="feature-heading">
          <div><p class="eyebrow">UBICACIONES</p><h1>Administrar sucursales</h1><p>Agrega ubicaciones, corrige sus datos y controla cuáles aparecen en el mapa.</p></div>
        </section>
        <?php if ($errorMessage !== ''): ?>
          <div class="feature-alert error" role="alert"><?= $escape($errorMessage) ?></div>
          <?php if ($duplicateBranch !== null): ?>
            <form method="post" class="branch-reactivate-offer">
              <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
              <input type="hidden" name="action" value="status">
              <input type="hidden" name="id" value="<?= $escape($duplicateBranch['id']) ?>">
              <input type="hidden" name="active" value="1">
              <button class="secondary-button" type="submit">Reactivar sucursal existente</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
        <?php if ($successMessage !== ''): ?><div class="feature-alert success" role="status"><?= $escape($successMessage) ?></div><?php endif; ?>
        <div class="branch-admin-grid">
          <section class="feature-card">
            <div class="feature-card-heading"><div><p class="eyebrow">NUEVA UBICACIÓN</p><h2>Agregar sucursal</h2></div><span aria-hidden="true">＋</span></div>
            <form class="branch-admin-form" method="post">
              <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
              <input type="hidden" name="action" value="create">
              <label>Nombre<input name="name" maxlength="120" required></label>
              <label>Dirección<input name="address" maxlength="255" required></label>
              <div class="branch-coordinate-fields">
                <label>Latitud<input name="latitude" type="number" min="-90" max="90" step="any" required></label>
                <label>Longitud<input name="longitude" type="number" min="-180" max="180" step="any" required></label>
              </div>
              <button class="primary-button" type="submit">Agregar sucursal</button>
            </form>
          </section>
          <section class="feature-card">
            <div class="feature-card-heading"><div><p class="eyebrow">UBICACIONES REGISTRADAS</p><h2>Sucursales</h2></div><span aria-hidden="true"><?= count($branches) ?></span></div>
            <?php if ($branches === []): ?>
              <p class="branch-empty">No hay sucursales registradas.</p>
            <?php else: ?>
              <div class="branch-admin-list">
                <?php foreach ($branches as $branch): ?>
                  <article class="branch-admin-item">
                    <div class="branch-admin-item-heading">
                      <strong><?= $escape($branch['name']) ?></strong>
                      <span class="branch-status<?= $branch['active'] ? '' : ' inactive' ?>"><?= $branch['active'] ? 'Activa' : 'Inactiva' ?></span>
                    </div>
                    <form class="branch-admin-form branch-edit-form" method="post">
                      <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                      <input type="hidden" name="action" value="update">
                      <input type="hidden" name="id" value="<?= $escape($branch['id']) ?>">
                      <label>Nombre<input name="name" maxlength="120" value="<?= $escape($branch['name']) ?>" required></label>
                      <label>Dirección<input name="address" maxlength="255" value="<?= $escape($branch['address']) ?>" required></label>
                      <div class="branch-coordinate-fields">
                        <label>Latitud<input name="latitude" type="number" min="-90" max="90" step="any" value="<?= $escape($branch['latitude']) ?>" required></label>
                        <label>Longitud<input name="longitude" type="number" min="-180" max="180" step="any" value="<?= $escape($branch['longitude']) ?>" required></label>
                      </div>
                      <button class="secondary-button" type="submit">Guardar cambios</button>
                    </form>
                    <form class="branch-status-form" method="post">
                      <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                      <input type="hidden" name="action" value="status">
                      <input type="hidden" name="id" value="<?= $escape($branch['id']) ?>">
                      <input type="hidden" name="active" value="<?= $branch['active'] ? '0' : '1' ?>">
                      <button class="secondary-button" type="submit"><?= $branch['active'] ? 'Desactivar' : 'Activar' ?></button>
                    </form>
                  </article>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </section>
        </div>
      </div>
    </main>
  </div>
</body>
</html>
