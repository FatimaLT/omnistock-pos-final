<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/payment.php';
require_once __DIR__ . '/../config/product_catalog.php';
require_once __DIR__ . '/../config/stock_alerts.php';
require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../config/branch_store.php';

$withEnvironment = static function (array $values, callable $check): void {
    $previousValues = [];
    foreach ($values as $key => $value) {
        $previousValues[$key] = getenv($key);
        putenv($key . '=' . $value);
    }

    try {
        $check();
    } finally {
        foreach ($previousValues as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
    }
};

$checks = [
    'keeps branch administration behind an explicit feature flag' => static function () use ($withEnvironment): void {
        $withEnvironment(['FEATURE_BRANCH_ADMIN' => '0'], static function (): void {
            if (branch_admin_enabled()) {
                throw new RuntimeException('Branch administration must stay disabled unless explicitly enabled.');
            }
        });
        $withEnvironment(['FEATURE_BRANCH_ADMIN' => '1'], static function (): void {
            if (!branch_admin_enabled()) {
                throw new RuntimeException('The branch administration feature flag should enable the feature.');
            }
        });
    },
    'validates branch details and geographic coordinate bounds' => static function (): void {
        $branch = branch_store_validate([
            'name' => 'Sucursal Centro',
            'address' => 'Av. Juárez 123',
            'latitude' => '19.4326',
            'longitude' => '-99.1332',
        ]);
        if ($branch['latitude'] !== 19.4326 || $branch['longitude'] !== -99.1332) {
            throw new RuntimeException('Valid branch coordinates should be normalized to numbers.');
        }

        try {
            branch_store_validate([
                'name' => 'Sucursal inválida',
                'address' => 'Dirección',
                'latitude' => '90.1',
                'longitude' => '0',
            ]);
        } catch (InvalidArgumentException) {
            return;
        }

        throw new RuntimeException('Coordinates outside geographic bounds must be rejected.');
    },
    'disables public demo access in production' => static function () use ($withEnvironment): void {
        $withEnvironment([
            'APP_ENV' => 'production',
            'OMNISTOCK_PUBLIC_DEMO_ENABLED' => '1',
            'OMNISTOCK_ALLOW_PUBLIC_CREDENTIALS' => '0',
        ], static function (): void {
            if (omni_public_demo_enabled() || omni_public_demo_display_enabled()) {
                throw new RuntimeException('Public demo access must stay disabled in production.');
            }
        });
    },
    'displays public credentials in production only with explicit opt-in' => static function () use ($withEnvironment): void {
        $withEnvironment([
            'APP_ENV' => 'production',
            'OMNISTOCK_PUBLIC_DEMO_ENABLED' => '1',
            'OMNISTOCK_ALLOW_PUBLIC_CREDENTIALS' => '1',
        ], static function (): void {
            if (!omni_public_demo_display_enabled() || omni_public_demo_enabled()) {
                throw new RuntimeException('Explicit production display must not enable demo account seeding.');
            }
        });
        $withEnvironment([
            'APP_ENV' => 'production',
            'OMNISTOCK_PUBLIC_DEMO_ENABLED' => '0',
            'OMNISTOCK_ALLOW_PUBLIC_CREDENTIALS' => '1',
        ], static function (): void {
            if (omni_public_demo_display_enabled()) {
                throw new RuntimeException('Credential display must require both flags.');
            }
        });
    },
    'enables public demo access only when explicitly configured outside production' => static function () use ($withEnvironment): void {
        $withEnvironment([
            'APP_ENV' => 'development',
            'OMNISTOCK_PUBLIC_DEMO_ENABLED' => '1',
        ], static function (): void {
            if (!omni_public_demo_enabled()) {
                throw new RuntimeException('Public demo access should be enabled in explicitly configured development.');
            }
        });
    },
    'accepts an 18-digit CLABE' => static function (): void {
        if (!transfer_clabe_is_valid('646180157000000019')) {
            throw new RuntimeException('An 18-digit CLABE should be accepted.');
        }
    },
    'rejects a CLABE with the wrong length' => static function (): void {
        if (transfer_clabe_is_valid('64618015700000001') || transfer_clabe_is_valid('6461801570000000190')) {
            throw new RuntimeException('A CLABE with other than 18 digits should be rejected.');
        }
    },
    'rejects non-numeric CLABE values' => static function (): void {
        if (transfer_clabe_is_valid('64618015700000001A')) {
            throw new RuntimeException('A CLABE containing letters should be rejected.');
        }
    },
    'maps supported product column aliases' => static function (): void {
        $columns = [
            'id_producto' => 'id_producto',
            'descripcion_producto' => 'descripcion_producto',
            'precio_venta' => 'precio_venta',
            'existencia' => 'existencia',
            'codigo_barras' => 'codigo_barras',
        ];
        $expected = [
            'id' => 'id_producto',
            'name' => 'descripcion_producto',
            'price' => 'precio_venta',
            'stock' => 'existencia',
            'code' => 'codigo_barras',
        ];

        if (product_catalog_map($columns) !== $expected) {
            throw new RuntimeException('Supported product column aliases were not mapped correctly.');
        }
    },
    'prefers the first matching product alias' => static function (): void {
        $map = product_catalog_map(['name' => 'name', 'nombre' => 'nombre']);
        if (($map['name'] ?? null) !== 'nombre') {
            throw new RuntimeException('The canonical product alias should take precedence.');
        }
    },
    'returns mapped product values and defaults' => static function (): void {
        $row = ['precio_venta' => 12.5, 'stock' => null];
        $map = ['price' => 'precio_venta', 'stock' => 'stock'];
        if (product_catalog_value($row, $map, 'price') !== 12.5) {
            throw new RuntimeException('The mapped product value was not returned.');
        }
        if (product_catalog_value($row, $map, 'stock', 0) !== 0) {
            throw new RuntimeException('A null product value should return its default.');
        }
        if (product_catalog_value($row, $map, 'missing', 'n/a') !== 'n/a') {
            throw new RuntimeException('A missing product field should return its default.');
        }
    },
    'quotes dynamic SQL identifiers safely' => static function (): void {
        if (product_catalog_identifier('product`name') !== '`product``name`') {
            throw new RuntimeException('Backticks in a SQL identifier should be escaped.');
        }
    },
    'rounds replenishment quantity up for fractional stock gaps' => static function (): void {
        if (critical_stock_replenishment_quantity(2.1, 5) !== 3) {
            throw new RuntimeException('A fractional stock gap should request enough whole units to reach the minimum.');
        }
    },
];

$failures = [];
foreach ($checks as $name => $check) {
    try {
        $check();
        fwrite(STDOUT, "PASS $name\n");
    } catch (Throwable $exception) {
        $failures[] = $name;
        fwrite(STDERR, "FAIL $name: {$exception->getMessage()}\n");
    }
}

fwrite(STDOUT, sprintf("%d checks, %d failures.\n", count($checks), count($failures)));
exit($failures === [] ? 0 : 1);
