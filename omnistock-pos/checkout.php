<?php
declare(strict_types=1);

require_once __DIR__ . '/config/checkout.php';
require_once __DIR__ . '/config/checkout_rate_limit.php';

if (!checkout_feature_enabled()) {
    http_response_code(404);
    exit('No encontrado.');
}

require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/database.php';

start_user_session();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if (!isset($_SESSION['checkout_csrf'])) {
    $_SESSION['checkout_csrf'] = bin2hex(random_bytes(32));
}

$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$postString = static fn(string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$errorMessage = '';
$temporaryCredentials = [];
$company = trim($postString('empresa'));
$email = trim($postString('email'));
$submittedUsernames = [
    $postString('username_admin'),
    $postString('username_seller'),
    $postString('username_client'),
];
$pdo = null;
$plan = null;

try {
    $pdo = database_connection();
    $planStatement = $pdo->prepare(
        'SELECT id, nombre, max_usuarios, precio FROM planes
         WHERE nombre = :name AND activo = 1 LIMIT 1'
    );
    $planStatement->execute(['name' => 'Plan 3 registros']);
    $plan = $planStatement->fetch();
    if ($plan === false || (int) $plan['max_usuarios'] !== 3) {
        throw new RuntimeException('El plan de demostración no está disponible.');
    }
} catch (PDOException) {
    error_log('OmniStock demo checkout: database unavailable.');
    http_response_code(503);
    $errorMessage = 'El checkout no está disponible en este momento. Inténtalo más tarde.';
} catch (RuntimeException) {
    error_log('OmniStock demo checkout: plan configuration unavailable.');
    http_response_code(503);
    $errorMessage = 'El checkout no está disponible en este momento. Inténtalo más tarde.';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $now = time();
    try {
        if (!$pdo instanceof PDO) {
            throw new RuntimeException('Checkout storage is unavailable.');
        }
        $ipLimit = checkout_record_ip_attempt($pdo, checkout_client_ip($_SERVER), $now);
    } catch (PDOException | RuntimeException) {
        error_log('OmniStock demo checkout: rate limit could not be enforced.');
        http_response_code(503);
        $errorMessage = 'El checkout no está disponible en este momento. Inténtalo más tarde.';
        $ipLimit = null;
    }

    if ($ipLimit !== null && !$ipLimit['allowed']) {
        http_response_code(429);
        header('Retry-After: ' . $ipLimit['retry_after']);
        $errorMessage = 'Se alcanzó el límite de compras desde esta conexión. Espera antes de volver a intentarlo.';
    } elseif ($ipLimit !== null) {
        $sessionLimit = checkout_record_session_attempt($_SESSION['checkout_attempts'] ?? [], $now);
        $_SESSION['checkout_attempts'] = $sessionLimit['attempts'];
        if (!$sessionLimit['allowed']) {
            http_response_code(429);
            header('Retry-After: ' . $sessionLimit['retry_after']);
            $errorMessage = 'Se alcanzó el límite de 3 intentos por sesión. Espera antes de volver a intentarlo.';
        } else {
            $submittedToken = $postString('csrf_token');

            if (!hash_equals((string) $_SESSION['checkout_csrf'], $submittedToken)) {
                $errorMessage = 'La sesión expiró. Actualiza la página e inténtalo nuevamente.';
            } elseif ($postString('website') !== '') {
                $errorMessage = 'No se pudo procesar la solicitud.';
            } else {
                $_SESSION['checkout_csrf'] = bin2hex(random_bytes(32));

            try {
                $company = checkout_validate_company($company);
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                    throw new InvalidArgumentException('Ingresa un correo válido de hasta 190 caracteres.');
                }
                $usernames = checkout_validate_usernames($submittedUsernames);
            } catch (InvalidArgumentException $exception) {
                $errorMessage = $exception->getMessage();
            }

            if ($errorMessage === '' && $pdo instanceof PDO && is_array($plan)) {
                try {
                $userColumns = [];
                foreach ($pdo->query('SHOW COLUMNS FROM `usuarios`')->fetchAll() as $column) {
                    $userColumns[strtolower((string) $column['Field'])] = $column;
                }
                $columnByAlias = static function (array $columns, array $aliases): ?array {
                    foreach ($aliases as $alias) {
                        if (isset($columns[$alias])) {
                            return $columns[$alias];
                        }
                    }

                    return null;
                };
                $idColumn = $columnByAlias($userColumns, ['id', 'usuario_id', 'id_usuario']);
                $nameColumn = $columnByAlias($userColumns, ['nombre_usuario', 'nombre', 'username', 'usuario']);
                $loginColumn = $columnByAlias($userColumns, ['nombre_usuario', 'username', 'usuario']);
                $passwordColumn = $columnByAlias($userColumns, ['password_hash', 'password', 'contrasena', 'contraseña']);
                $roleColumn = $columnByAlias($userColumns, ['tipo_usuario', 'rol', 'role']);
                $emailColumn = $columnByAlias($userColumns, ['email', 'correo']);

                if (
                    $idColumn === null || $nameColumn === null || $loginColumn === null ||
                    $nameColumn['Field'] !== $loginColumn['Field'] ||
                    $passwordColumn === null || $roleColumn === null
                ) {
                    http_response_code(503);
                    $errorMessage = 'La tabla de usuarios no permite crear cuentas de checkout de forma segura.';
                } else {
                    $quote = static fn(string $identifier): string => checkout_quote_identifier($identifier);
                    $emailHasUniqueIndex = false;
                    if ($emailColumn !== null) {
                        if ($emailColumn['Null'] !== 'YES' && $emailColumn['Default'] === null) {
                            http_response_code(503);
                            $errorMessage = 'La columna de correo debe permitir valores vacíos para las cuentas de vendedor y cliente.';
                        }
                        foreach ($pdo->query('SHOW INDEX FROM `usuarios`')->fetchAll() as $index) {
                            if (
                                (int) $index['Non_unique'] === 0 &&
                                strcasecmp((string) $index['Column_name'], (string) $emailColumn['Field']) === 0
                            ) {
                                $emailHasUniqueIndex = true;
                                break;
                            }
                        }
                        if ($emailHasUniqueIndex && $emailColumn['Null'] !== 'YES') {
                            http_response_code(503);
                            $errorMessage = 'La columna de correo con índice único debe aceptar valores vacíos para crear las tres cuentas.';
                        }
                    }

                    $hasUsableEmail = $emailColumn !== null;
                    if ($emailColumn !== null && $emailHasUniqueIndex) {
                        $existingEmail = $pdo->prepare(
                            'SELECT 1 FROM `usuarios` WHERE ' . $quote((string) $emailColumn['Field']) .
                            ' = :email LIMIT 1'
                        );
                        $existingEmail->execute(['email' => $email]);
                        if ($existingEmail->fetchColumn() !== false) {
                            $canOmitEmail = $emailColumn['Null'] === 'YES' || $emailColumn['Default'] !== null;
                            if (!$canOmitEmail) {
                                $errorMessage = 'Ese correo ya está asociado a una cuenta y la base de datos lo requiere para cada usuario.';
                            } else {
                                $hasUsableEmail = false;
                            }
                        }
                    }

                    if ($errorMessage === '') {
                        $lockAcquired = false;
                        try {
                            $databaseName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
                            $lockName = 'omnistock_checkout_' . substr(hash('sha256', $databaseName), 0, 24);
                            $lockStatement = $pdo->prepare('SELECT GET_LOCK(:lock_name, 5)');
                            $lockStatement->execute(['lock_name' => $lockName]);
                            if ((int) $lockStatement->fetchColumn() !== 1) {
                                throw new RuntimeException('Checkout could not acquire its account-creation lock.');
                            }
                            $lockAcquired = true;
                            $pdo->beginTransaction();

                            $activePlan = $pdo->prepare(
                                'SELECT id, max_usuarios FROM planes WHERE id = :id AND activo = 1 FOR UPDATE'
                            );
                            $activePlan->execute(['id' => (int) $plan['id']]);
                            $lockedPlan = $activePlan->fetch();
                            if ($lockedPlan === false || (int) $lockedPlan['max_usuarios'] !== 3) {
                                throw new RuntimeException('Checkout plan is no longer available.');
                            }

                            $duplicateUser = $pdo->prepare(
                                'SELECT 1 FROM `usuarios` WHERE LOWER(' . $quote((string) $loginColumn['Field']) .
                                ') = LOWER(:username) LIMIT 1'
                            );
                            foreach ($usernames as $username) {
                                $duplicateUser->execute(['username' => $username]);
                                if ($duplicateUser->fetchColumn() !== false) {
                                    throw new InvalidArgumentException('Uno de los nombres de usuario ya existe. Elige otros tres.');
                                }
                            }

                            $purchaseReference = 'demo_' . bin2hex(random_bytes(16));
                            $purchase = $pdo->prepare(
                                'INSERT INTO compras (plan_id, empresa, email, estado, proveedor, referencia)
                                 VALUES (:plan_id, :company, :email, :state, :provider, :reference)'
                            );
                            $purchase->execute([
                                'plan_id' => (int) $plan['id'],
                                'company' => $company,
                                'email' => $email,
                                'state' => 'demo_pagado',
                                'provider' => 'demo',
                                'reference' => $purchaseReference,
                            ]);
                            $purchaseId = (int) $pdo->lastInsertId();
                            if ($purchaseId < 1) {
                                throw new RuntimeException('Checkout could not identify the new purchase.');
                            }
                            $roles = ['admin', 'vendedor', 'cliente'];
                            $insertUser = $pdo->prepare(
                                'INSERT INTO `usuarios` (' .
                                implode(', ', array_map($quote, array_filter([
                                    (string) $nameColumn['Field'],
                                    (string) $passwordColumn['Field'],
                                    (string) $roleColumn['Field'],
                                    $hasUsableEmail && $emailColumn !== null ? (string) $emailColumn['Field'] : null,
                                ]))) .
                                ') VALUES (' . implode(', ', array_map(
                                    static fn(string $placeholder): string => ':' . $placeholder,
                                    array_filter(['username', 'password_hash', 'role', $hasUsableEmail && $emailColumn !== null ? 'email' : null])
                                )) . ')'
                            );
                            $insertLink = $pdo->prepare(
                                'INSERT INTO compra_usuarios (compra_id, usuario_id, rol, cleanup_protected)
                                 VALUES (:purchase_id, :user_id, :role, 0)'
                            );

                            foreach ($roles as $index => $role) {
                                $temporaryPassword = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
                                $userValues = [
                                    'username' => $usernames[$index],
                                    'password_hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
                                    'role' => $role,
                                ];
                                if ($hasUsableEmail && $emailColumn !== null && $role === 'admin') {
                                    $userValues['email'] = $email;
                                }
                                $insertUser->execute($userValues);
                                $userId = (int) $pdo->lastInsertId();
                                if ($userId < 1) {
                                    throw new RuntimeException('Checkout could not identify a new account.');
                                }
                                $insertLink->execute([
                                    'purchase_id' => $purchaseId,
                                    'user_id' => $userId,
                                    'role' => $role,
                                ]);
                                $temporaryCredentials[] = [
                                    'role' => $role,
                                    'username' => $usernames[$index],
                                    'password' => $temporaryPassword,
                                ];
                            }

                            if (count($temporaryCredentials) !== (int) $lockedPlan['max_usuarios']) {
                                throw new RuntimeException('Checkout did not create the configured account count.');
                            }
                            $pdo->commit();
                        } catch (InvalidArgumentException $exception) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            $temporaryCredentials = [];
                            $errorMessage = $exception->getMessage();
                        } catch (PDOException) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            $temporaryCredentials = [];
                            error_log('OmniStock demo checkout: purchase transaction failed.');
                            $errorMessage = 'No se pudo completar la compra. Verifica los usuarios e inténtalo nuevamente.';
                        } catch (RuntimeException) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            $temporaryCredentials = [];
                            error_log('OmniStock demo checkout: purchase transaction failed.');
                            $errorMessage = 'No se pudo completar la compra en este momento. Inténtalo más tarde.';
                        } finally {
                            if ($lockAcquired) {
                                try {
                                    $releaseLock = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                                    $releaseLock->execute(['lock_name' => $lockName]);
                                } catch (PDOException) {
                                    error_log('OmniStock demo checkout: database lock release failed.');
                                }
                            }
                        }

                        if ($temporaryCredentials !== []) {
                            $company = '';
                            $email = '';
                            $submittedUsernames = ['', '', ''];
                        }
                    }
                }
                } catch (PDOException) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $temporaryCredentials = [];
                    error_log('OmniStock demo checkout: user schema lookup failed.');
                    http_response_code(503);
                    $errorMessage = 'No se pudo validar la configuración de usuarios para el checkout.';
                }
            }
        }
    }
}
}

$displayPrice = is_array($plan) ? number_format((float) $plan['precio'], 2, '.', ',') : '0.00';
$csrfToken = (string) $_SESSION['checkout_csrf'];
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Checkout demo · OmniStock POS</title>
  <link rel="stylesheet" href="assets/css/app.css">
  <style>
    .demo-checkout{min-height:100vh;padding:48px 20px;background:#0b1120;color:#e5e7eb;font-family:system-ui,-apple-system,"Segoe UI",sans-serif}
    .demo-checkout-wrap{max-width:980px;margin:0 auto}
    .demo-checkout-brand{color:#fff;font-size:1.15rem;font-weight:800;text-decoration:none}
    .demo-checkout-brand span{color:#34d399}
    .demo-checkout-grid{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(260px,.65fr);gap:24px;margin-top:30px}
    .demo-checkout-card{padding:28px;border:1px solid #263449;border-radius:20px;background:#111b2d;box-shadow:0 20px 60px #0003}
    .demo-checkout h1{margin:0 0 8px;color:#fff;font-size:clamp(1.7rem,4vw,2.4rem)}
    .demo-checkout h2{margin:0;color:#fff;font-size:1.2rem}
    .demo-checkout p{color:#aab8ca;line-height:1.6}
    .demo-checkout-banner{padding:14px 16px;border:1px solid #a16207;border-radius:12px;background:#422006;color:#fde68a;font-weight:700}
    .demo-checkout-form{display:grid;gap:16px;margin-top:24px}
    .demo-checkout-form label{display:grid;gap:7px;color:#dbe5f1;font-weight:650}
    .demo-checkout-form input{width:100%;padding:12px 14px;border:1px solid #3b4b62;border-radius:10px;background:#0b1423;color:#fff;font:inherit}
    .demo-checkout-form input:focus{outline:2px solid #34d399;outline-offset:1px}
    .demo-checkout-users{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
    .demo-checkout-button{padding:13px 18px;border:0;border-radius:10px;background:#10b981;color:#052e24;font:inherit;font-weight:800;cursor:pointer}
    .demo-checkout-error{padding:12px 14px;border:1px solid #b91c1c;border-radius:10px;background:#450a0a;color:#fecaca}
    .demo-checkout-plan{position:sticky;top:24px;height:max-content}
    .demo-checkout-price{display:block;margin:20px 0;color:#fff;font-size:2rem;font-weight:800}
    .demo-checkout-list{padding-left:20px;color:#cbd5e1;line-height:1.9}
    .demo-checkout-credentials{display:grid;gap:14px;margin-top:18px}
    .demo-checkout-credential{padding:16px;border:1px solid #334155;border-radius:12px;background:#0b1423}
    .demo-checkout-credential strong{display:block;margin-bottom:8px;color:#6ee7b7;text-transform:capitalize}
    .demo-checkout-credential code{display:block;overflow-wrap:anywhere;color:#f8fafc}
    .demo-checkout-note{font-size:.9rem}
    .demo-checkout-trap{position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden}
    @media(max-width:720px){.demo-checkout-grid{grid-template-columns:1fr}.demo-checkout-plan{position:static}.demo-checkout-users{grid-template-columns:1fr}.demo-checkout-card{padding:22px}}
  </style>
</head>
<body>
<main class="demo-checkout">
  <div class="demo-checkout-wrap">
    <a class="demo-checkout-brand" href="login.php">omni<span>stock</span></a>
    <div class="demo-checkout-grid">
      <section class="demo-checkout-card">
        <h1>Checkout de demostración</h1>
        <p>Registra tu empresa y crea las tres cuentas incluidas en el plan.</p>
        <div class="demo-checkout-banner" role="note">Pago de demostración, no se cobra dinero real.</div>
        <?php if ($errorMessage !== ''): ?><div class="demo-checkout-error" role="alert" style="margin-top:16px"><?= $escape($errorMessage) ?></div><?php endif; ?>

        <?php if ($temporaryCredentials !== []): ?>
          <h2 style="margin-top:24px">Compra demo completada</h2>
          <p role="status">Compra completada: tus productos te llegaron. Las tres cuentas están listas.</p>
          <p>Guarda estas contraseñas ahora. Se muestran solo en esta respuesta y no se pueden recuperar desde el checkout.</p>
          <div class="demo-checkout-credentials">
            <?php foreach ($temporaryCredentials as $credential): ?>
              <article class="demo-checkout-credential">
                <strong><?= $escape(match ($credential['role']) {
                    'admin' => 'Administrador',
                    'vendedor' => 'Vendedor',
                    'cliente' => 'Cliente',
                    default => 'Cuenta',
                }) ?></strong>
                <code>Usuario: <?= $escape($credential['username']) ?></code>
                <code>Contraseña temporal: <?= $escape($credential['password']) ?></code>
              </article>
            <?php endforeach; ?>
          </div>
          <p class="demo-checkout-note">Entrega: las credenciales se muestran aquí una sola vez; no se envía correo. Comparte las credenciales únicamente con las personas autorizadas y cambia las contraseñas después de iniciar sesión.</p>
          <a class="demo-checkout-button" href="login.php" style="display:inline-block;text-decoration:none">Ir al inicio de sesión</a>
        <?php else: ?>
          <form class="demo-checkout-form" method="post" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <label class="demo-checkout-trap" aria-hidden="true">Deja este campo vacío<input name="website" tabindex="-1" autocomplete="off"></label>
            <label>Empresa
              <input name="empresa" maxlength="160" value="<?= $escape($company) ?>" required>
            </label>
            <label>Correo de contacto
              <input name="email" type="email" maxlength="190" value="<?= $escape($email) ?>" autocomplete="email" required>
            </label>
            <div class="demo-checkout-users">
              <label>Usuario admin
                <input name="username_admin" minlength="3" maxlength="30" pattern="[A-Za-z0-9._-]{3,30}" value="<?= $escape($submittedUsernames[0]) ?>" autocomplete="username" required>
              </label>
              <label>Usuario vendedor
                <input name="username_seller" minlength="3" maxlength="30" pattern="[A-Za-z0-9._-]{3,30}" value="<?= $escape($submittedUsernames[1]) ?>" required>
              </label>
              <label>Usuario cliente
                <input name="username_client" minlength="3" maxlength="30" pattern="[A-Za-z0-9._-]{3,30}" value="<?= $escape($submittedUsernames[2]) ?>" required>
              </label>
            </div>
            <button class="demo-checkout-button" type="submit">Crear las 3 cuentas demo</button>
            <p class="demo-checkout-note">Se generará una contraseña temporal segura para cada cuenta. No se piden datos de tarjeta ni se realizan cobros.</p>
          </form>
        <?php endif; ?>
      </section>
      <aside class="demo-checkout-card demo-checkout-plan">
        <p style="margin-top:0;color:#6ee7b7;font-weight:800;letter-spacing:.08em;text-transform:uppercase">Plan disponible</p>
        <h2><?= $escape(is_array($plan) ? $plan['nombre'] : 'Plan 3 registros') ?></h2>
        <span class="demo-checkout-price">$<?= $escape($displayPrice) ?></span>
        <ul class="demo-checkout-list">
          <li>Máximo de usuarios: <?= $escape(is_array($plan) ? $plan['max_usuarios'] : '3') ?></li>
          <li>1 cuenta admin</li>
          <li>1 cuenta vendedor</li>
          <li>1 cuenta cliente</li>
        </ul>
        <p class="demo-checkout-note">Modo demo. El precio es informativo; este checkout no procesa pagos reales.</p>
      </aside>
    </div>
  </div>
</main>
</body>
</html>
