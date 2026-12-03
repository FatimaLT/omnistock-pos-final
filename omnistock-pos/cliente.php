<?php
declare(strict_types=1);

require_once __DIR__ . '/config/app_paths.php';

header('Location: ' . app_base_path() . '/tienda.php', true, 302);
exit;
