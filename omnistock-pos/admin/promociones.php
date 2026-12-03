<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/promotions.php';
$user = require_admin_user();
$appBasePath = app_base_path();
$featureTitle = 'Promociones';
$featureDescription = 'Administración de promociones de la tienda.';
$activeFeature = 'store-operations';
$_SESSION['promotions_csrf'] ??= bin2hex(random_bytes(32));
$pdo = database_connection();
$catalog = promotion_catalog($pdo);
$products = [];
$categories = [];
foreach ($catalog as $item) {
    $products[(string) $item['id']] = $item;
    if (trim((string) $item['category']) !== '') {
        $categories[(string) $item['category']] = true;
    }
}
$message = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['promotions_csrf'], $token)) {
        $error = 'La sesión expiró. Actualiza la página.';
    } else {
        try {
            $id = filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($id === false) {
                throw new InvalidArgumentException('Promoción no válida.');
            }
            if (($_POST['action'] ?? '') === 'toggle') {
                if ($id < 1) {
                    throw new InvalidArgumentException('Promoción no válida.');
                }
                $update = $pdo->prepare('UPDATE promociones SET activa = 1 - activa WHERE id = :id');
                $update->execute(['id' => $id]);
                if ($update->rowCount() !== 1) {
                    throw new InvalidArgumentException('No se encontró la promoción.');
                }
                $message = 'Estado actualizado.';
            } else {
                $title = is_string($_POST['titulo'] ?? null) ? trim($_POST['titulo']) : '';
                $description = is_string($_POST['descripcion'] ?? null) ? trim($_POST['descripcion']) : '';
                $category = is_string($_POST['categoria'] ?? null) ? trim($_POST['categoria']) : '';
                $type = $_POST['tipo'] ?? '';
                $productIds = $_POST['productos'] ?? [];
                $start = is_string($_POST['desde'] ?? null) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $_POST['desde']) : false;
                $end = is_string($_POST['hasta'] ?? null) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $_POST['hasta']) : false;
                if ($title === '' || mb_strlen($title) > 160 || mb_strlen($description) > 500 || !$start || !$end ||
                    $start->format('Y-m-d\TH:i') !== $_POST['desde'] || $end->format('Y-m-d\TH:i') !== $_POST['hasta'] || $start >= $end) {
                    throw new InvalidArgumentException('Revisa el título, descripción y vigencia.');
                }
                $percent = null;
                $previous = null;
                $promotional = null;
                $selected = [];
                if ($type === 'categoria') {
                    $value = $_POST['porcentaje'] ?? null;
                    if (!isset($categories[$category]) || !is_string($value) || !preg_match('/\A\d{1,2}(?:\.\d{1,2})?\z/', $value) || (float) $value <= 0 || (float) $value >= 100) {
                        throw new InvalidArgumentException('Elige una categoría y un porcentaje entre 0 y 100.');
                    }
                    $percent = $value;
                } elseif ($type === 'productos' && is_array($productIds)) {
                    $selected = array_values(array_unique(array_filter($productIds, 'is_string')));
                    $previous = $_POST['anterior'] ?? null;
                    $promotional = $_POST['promocional'] ?? null;
                    if ($selected === [] || !is_string($previous) || !is_string($promotional) ||
                        !preg_match('/\A\d{1,10}(?:\.\d{1,2})?\z/', $previous) ||
                        !preg_match('/\A\d{1,10}(?:\.\d{1,2})?\z/', $promotional) ||
                        client_order_price_cents($promotional) <= 0 || client_order_price_cents($promotional) >= client_order_price_cents($previous)) {
                        throw new InvalidArgumentException('Elige productos y precios válidos: el promocional debe ser menor.');
                    }
                    foreach ($selected as $productId) {
                        if (!isset($products[$productId]) || client_order_price_cents($products[$productId]['price']) !== client_order_price_cents($previous)) {
                            throw new InvalidArgumentException('El precio anterior debe coincidir con el precio actual de cada producto elegido.');
                        }
                    }
                    $category = '';
                } else {
                    throw new InvalidArgumentException('Selecciona el alcance de la promoción.');
                }
                $pdo->beginTransaction();
                $values = [
                    'title' => $title, 'description' => $description, 'category' => $category !== '' ? $category : null,
                    'percent' => $percent, 'previous' => $previous, 'price' => $promotional,
                    'start' => $start->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s'),
                ];
                if ($id > 0) {
                    $lock = $pdo->prepare('SELECT id FROM promociones WHERE id = :id FOR UPDATE');
                    $lock->execute(['id' => $id]);
                    if ($lock->fetchColumn() === false) {
                        throw new InvalidArgumentException('No se encontró la promoción.');
                    }
                    $statement = $pdo->prepare('UPDATE promociones SET titulo=:title, descripcion=:description, categoria=:category, porcentaje=:percent, precio_anterior=:previous, precio_promocional=:price, vigente_desde=:start, vigente_hasta=:end, producto_id=NULL, activa=0 WHERE id=:id');
                    $statement->execute($values + ['id' => $id]);
                    $delete = $pdo->prepare('DELETE FROM promocion_productos WHERE promocion_id=:id');
                    $delete->execute(['id' => $id]);
                } else {
                    $statement = $pdo->prepare('INSERT INTO promociones (titulo, descripcion, categoria, porcentaje, precio_anterior, precio_promocional, vigente_desde, vigente_hasta, activa) VALUES (:title, :description, :category, :percent, :previous, :price, :start, :end, 0)');
                    $statement->execute($values);
                    $id = (int) $pdo->lastInsertId();
                }
                $insert = $pdo->prepare('INSERT INTO promocion_productos (promocion_id, producto_id) VALUES (:promotion, :product)');
                foreach ($selected as $productId) {
                    $insert->execute(['promotion' => $id, 'product' => $productId]);
                }
                $pdo->commit();
                $message = 'Promoción guardada inactiva. Revisa los productos afectados antes de activarla.';
            }
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('OmniStock promotions admin: ' . $exception->getMessage());
            $error = 'No se pudo guardar la promoción.';
        }
    }
}
$promotions = $pdo->query('SELECT * FROM promociones ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
$links = $pdo->query('SELECT promocion_id, producto_id FROM promocion_productos')->fetchAll(PDO::FETCH_ASSOC);
$linked = [];
foreach ($links as $link) $linked[(int) $link['promocion_id']][] = (string) $link['producto_id'];
$editId = filter_var($_GET['edit'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
$editing = null;
foreach ($promotions as $promotion) if ((int) $promotion['id'] === $editId) $editing = $promotion;
$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
require __DIR__ . '/../components/templates/feature-layout-start.php';
?>
<section class="feature-heading"><div><p class="eyebrow">TIENDA</p><h1>Promociones</h1><p>Guarda inactiva, revisa los productos afectados y después actívala.</p></div></section>
<?php if ($error !== ''): ?><p class="feature-alert error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
<?php if ($message !== ''): ?><p role="status"><?= $escape($message) ?></p><?php endif; ?>
<section class="users-card"><h2><?= $editing ? 'Editar promoción' : 'Nueva promoción' ?></h2>
<form class="users-form" method="post">
<input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['promotions_csrf']) ?>">
<input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
<label>Título<input name="titulo" maxlength="160" required value="<?= $escape($editing['titulo'] ?? '') ?>"></label>
<label>Descripción<input name="descripcion" maxlength="500" value="<?= $escape($editing['descripcion'] ?? '') ?>"></label>
<label>Alcance<select name="tipo"><option value="productos" <?= $editing && $editing['categoria'] === null ? 'selected' : '' ?>>Productos seleccionados · precio fijo</option><option value="categoria" <?= $editing && $editing['categoria'] !== null ? 'selected' : '' ?>>Categoría · porcentaje</option></select></label>
<label>Categoría<select name="categoria"><option value="">Selecciona una categoría</option><?php foreach (array_keys($categories) as $category): ?><option value="<?= $escape($category) ?>" <?= ($editing['categoria'] ?? '') === $category ? 'selected' : '' ?>><?= $escape($category) ?></option><?php endforeach; ?></select></label>
<label>Porcentaje de descuento<input type="number" name="porcentaje" min="0.01" max="99.99" step="0.01" value="<?= $escape($editing['porcentaje'] ?? '') ?>"></label>
<fieldset><legend>Productos para precio fijo</legend><?php foreach ($products as $productId => $product): ?><label><input type="checkbox" name="productos[]" value="<?= $escape($productId) ?>" <?= in_array((string) $productId, $linked[$editId] ?? [], true) ? 'checked' : '' ?>> <?= $escape($product['name']) ?> · $<?= $escape($product['price']) ?></label><br><?php endforeach; ?></fieldset>
<label>Precio anterior<input type="number" name="anterior" min="0.01" step="0.01" value="<?= $escape($editing['precio_anterior'] ?? '') ?>"></label>
<label>Precio promocional<input type="number" name="promocional" min="0.01" step="0.01" value="<?= $escape($editing['precio_promocional'] ?? '') ?>"></label>
<label>Desde<input type="datetime-local" name="desde" required value="<?= $escape(isset($editing['vigente_desde']) ? str_replace(' ', 'T', substr($editing['vigente_desde'], 0, 16)) : '') ?>"></label>
<label>Hasta<input type="datetime-local" name="hasta" required value="<?= $escape(isset($editing['vigente_hasta']) ? str_replace(' ', 'T', substr($editing['vigente_hasta'], 0, 16)) : '') ?>"></label>
<button class="primary-button" type="submit">Guardar inactiva y revisar</button></form></section>
<section class="users-card"><h2>Promociones guardadas</h2>
<?php foreach ($promotions as $promotion): ?>
<article><h3><?= $escape($promotion['titulo']) ?> · <?= $promotion['activa'] ? 'Activa' : 'Inactiva' ?></h3>
<p><?= $escape($promotion['vigente_desde']) ?> — <?= $escape($promotion['vigente_hasta']) ?></p>
<p>Productos afectados:</p><ul><?php foreach ($products as $productId => $product): if (($promotion['categoria'] !== null && $promotion['categoria'] === $product['category']) || in_array((string) $productId, $linked[(int) $promotion['id']] ?? [], true) || (string) ($promotion['producto_id'] ?? '') === (string) $productId): ?><li><?= $escape($product['name']) ?> · $<?= $escape($product['price']) ?></li><?php endif; endforeach; ?></ul>
<a href="?edit=<?= (int) $promotion['id'] ?>">Editar</a>
<form method="post"><input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['promotions_csrf']) ?>"><input type="hidden" name="id" value="<?= (int) $promotion['id'] ?>"><input type="hidden" name="action" value="toggle"><button class="secondary-button" type="submit"><?= $promotion['activa'] ? 'Desactivar' : 'Activar' ?></button></form></article>
<?php endforeach; ?>
</section>
<?php require __DIR__ . '/../components/templates/feature-layout-end.php'; ?>
