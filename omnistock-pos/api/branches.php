<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/branch_store.php';

function branches_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function branches_request_data(): array
{
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        $decoded = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($decoded)) {
            branches_json(['error' => 'El cuerpo JSON no es válido.'], 400);
        }

        return $decoded;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        return $_POST;
    }

    parse_str((string) file_get_contents('php://input'), $data);

    return is_array($data) ? $data : [];
}

function branches_request_id(array $data): int
{
    $id = filter_var($data['id'] ?? $_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id < 1) {
        branches_json(['error' => 'Indica un identificador de sucursal válido.'], 422);
    }

    return $id;
}

function branches_request_active(mixed $value): bool
{
    if (in_array($value, [true, 1, '1'], true)) {
        return true;
    }
    if (in_array($value, [false, 0, '0'], true)) {
        return false;
    }

    branches_json(['error' => 'El estado de la sucursal no es válido.'], 422);
}

start_user_session();
if (!isset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['username'])) {
    branches_json(['error' => 'Inicia sesión para consultar sucursales.'], 401);
}
$user = ['id' => (int) $_SESSION['user_id'], 'role' => (string) $_SESSION['role']];
if (!branch_admin_enabled()) {
    branches_json(['error' => 'La administración de sucursales no está habilitada.'], 404);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], true)) {
    header('Allow: GET, POST, PUT, DELETE');
    branches_json(['error' => 'Método no permitido.'], 405);
}
if ($method !== 'GET' && $user['role'] !== 'admin') {
    branches_json(['error' => 'Solo un administrador puede modificar sucursales.'], 403);
}
if ($method !== 'GET') {
    $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!isset($_SESSION['branches_csrf']) || !hash_equals($_SESSION['branches_csrf'], $token)) {
        branches_json(['error' => 'La sesión expiró. Actualiza la página e inténtalo nuevamente.'], 403);
    }
}

try {
    $pdo = database_connection();
    if ($method === 'GET') {
        branches_json([
            'branches' => branch_store_list($pdo),
        ]);
    }

    $data = branches_request_data();
    if ($method === 'POST') {
        branches_json(['branch' => branch_store_create($pdo, $data)], 201);
    }

    $id = branches_request_id($data);
    if ($method === 'DELETE') {
        branches_json(['branch' => branch_store_set_active($pdo, $id, false)]);
    }

    $hasBranchFields = array_intersect(['name', 'address', 'latitude', 'longitude'], array_keys($data)) !== [];
    if (!$hasBranchFields && array_key_exists('active', $data)) {
        branches_json(['branch' => branch_store_set_active($pdo, $id, branches_request_active($data['active']))]);
    }
    if (!$hasBranchFields) {
        branches_json(['error' => 'Indica los datos que deseas actualizar.'], 422);
    }
    if (array_key_exists('active', $data)) {
        branches_json(['error' => 'Actualiza los datos y el estado en solicitudes separadas.'], 422);
    }

    branches_json(['branch' => branch_store_update($pdo, $id, $data)]);
} catch (BranchDuplicateException $exception) {
    branches_json([
        'error' => $exception->getMessage(),
        'existing_branch_id' => (int) $exception->existingBranch['id'],
        'existing_branch_active' => (bool) $exception->existingBranch['active'],
        'can_reactivate_existing' => !(bool) $exception->existingBranch['active'],
    ], 409);
} catch (InvalidArgumentException $exception) {
    branches_json(['error' => $exception->getMessage()], 422);
} catch (OutOfBoundsException $exception) {
    branches_json(['error' => $exception->getMessage()], 404);
} catch (PDOException $exception) {
    error_log('OmniStock branches API: ' . $exception->getMessage());
    branches_json(['error' => 'No se pudo completar la operación de sucursales.'], 500);
} catch (RuntimeException $exception) {
    branches_json(['error' => $exception->getMessage()], 503);
}
