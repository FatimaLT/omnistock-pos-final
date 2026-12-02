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
require_once __DIR__ . '/../config/ai.php';
require_once __DIR__ . '/../config/checkout.php';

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
    'validates company length by UTF-8 characters' => static function (): void {
        $asciiCompany = str_repeat('A', 160);
        $accentedCompany = str_repeat('á', 160);
        if (
            checkout_validate_company($asciiCompany) !== $asciiCompany ||
            checkout_validate_company($accentedCompany) !== $accentedCompany
        ) {
            throw new RuntimeException('Company names up to 160 UTF-8 characters should be accepted.');
        }

        try {
            checkout_validate_company(str_repeat('A', 161));
        } catch (InvalidArgumentException) {
            return;
        }

        throw new RuntimeException('Company names longer than 160 UTF-8 characters must be rejected.');
    },
    'validates exactly three unique checkout usernames' => static function (): void {
        $usernames = checkout_validate_usernames(['admin.demo', 'seller_demo', 'client-01']);
        if ($usernames !== ['admin.demo', 'seller_demo', 'client-01']) {
            throw new RuntimeException('A valid three-user checkout should preserve its usernames.');
        }
        checkout_validate_usernames([str_repeat('a', 30), 'seller_demo', 'client-01']);

        foreach ([
            ['admin.demo', 'seller_demo'],
            ['admin.demo', 'seller_demo', 'client-01', 'extra-user'],
            ['admin.demo', 'ADMIN.DEMO', 'client-01'],
            [str_repeat('a', 31), 'seller_demo', 'client-01'],
        ] as $invalidUsernames) {
            try {
                checkout_validate_usernames($invalidUsernames);
            } catch (InvalidArgumentException) {
                continue;
            }

            throw new RuntimeException('Checkout must reject the wrong count or duplicate usernames.');
        }
    },
    'rejects checkout usernames outside the allowed format' => static function (): void {
        foreach ([
            ['ab', 'seller_demo', 'client-01'],
            ['admin name', 'seller_demo', 'client-01'],
            ['admin/demo', 'seller_demo', 'client-01'],
        ] as $invalidUsernames) {
            try {
                checkout_validate_usernames($invalidUsernames);
            } catch (InvalidArgumentException) {
                continue;
            }

            throw new RuntimeException('Checkout must reject usernames shorter than 3 or with disallowed characters.');
        }
    },
    'keeps demo checkout disabled unless explicitly enabled' => static function () use ($withEnvironment): void {
        $withEnvironment(['FEATURE_CHECKOUT' => '0'], static function (): void {
            if (checkout_feature_enabled()) {
                throw new RuntimeException('Demo checkout must remain disabled by default.');
            }
        });
        $withEnvironment(['FEATURE_CHECKOUT' => '1'], static function (): void {
            if (!checkout_feature_enabled()) {
                throw new RuntimeException('The checkout feature flag should enable the demo checkout.');
            }
        });
    },
    'uses zero as the checkout plan price when none is configured' => static function () use ($withEnvironment): void {
        $withEnvironment(['CHECKOUT_PLAN_PRICE' => ''], static function (): void {
            if (checkout_plan_price() !== '0.00') {
                throw new RuntimeException('The checkout plan must not invent a price.');
            }
        });
    },
    'uses the configured checkout plan price' => static function () use ($withEnvironment): void {
        $withEnvironment(['CHECKOUT_PLAN_PRICE' => '125.50'], static function (): void {
            if (checkout_plan_price() !== '125.50') {
                throw new RuntimeException('The configured checkout plan price should be preserved.');
            }
        });
    },
    'detects an available secure AI HTTP transport' => static function (): void {
        $streamsAvailable = filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)
            && extension_loaded('openssl');
        if (!function_exists('curl_init') && !$streamsAvailable) {
            throw new RuntimeException('At least one HTTPS transport should be available in the test runtime.');
        }
        if (!ai_http_transport_available()) {
            throw new RuntimeException('The AI transport helper did not detect the available HTTPS transport.');
        }
    },
    'allows AI configuration with streams and without cURL' => static function (): void {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('The stream-only transport test requires proc_open.');
        }

        $configurationFile = var_export(__DIR__ . '/../config/ai.php', true);
        $probe = 'require ' . $configurationFile . ';'
            . 'putenv("FEATURE_AI=1");'
            . 'putenv("ANTHROPIC_API_KEY=");'
            . 'putenv("ANTHROPIC_MODEL=test-model");'
            . 'putenv("AI_MONTHLY_BUDGET_USD=2");'
            . 'putenv("AI_MAX_REQUESTS_PER_USER_DAY=10");'
            . 'putenv("AI_INPUT_COST_PER_MTOK=1");'
            . 'putenv("AI_OUTPUT_COST_PER_MTOK=1");'
            . '$configuration = ai_configuration();'
            . '$configuration["api_key"] = "fixture";'
            . 'if (function_exists("curl_init") || !ai_http_transport_available() || !ai_is_configured($configuration)) { exit(1); }';
        $process = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=curl_init', '-d', 'allow_url_fopen=1', '-r', $probe],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not launch the stream-only transport test.');
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('AI configuration should accept verified HTTPS streams without cURL.');
        }
    },
    'keeps the AI assistant disabled unless explicitly enabled' => static function () use ($withEnvironment): void {
        $withEnvironment([
            'FEATURE_AI' => '0',
            'ANTHROPIC_API_KEY' => '',
            'ANTHROPIC_MODEL' => '',
            'AI_INPUT_COST_PER_MTOK' => '',
            'AI_OUTPUT_COST_PER_MTOK' => '',
        ], static function (): void {
            if (ai_feature_enabled() || ai_is_configured()) {
                throw new RuntimeException('The AI assistant must remain disabled without explicit configuration.');
            }
        });
    },
    'estimates AI usage cost from configured token rates' => static function (): void {
        $estimated = ai_estimate_cost(1_000_000, 500_000, 2.0, 4.0);
        if ($estimated !== 4.0) {
            throw new RuntimeException('Token costs should use the configured per-million rates.');
        }
    },
    'blocks AI requests at the mocked monthly budget' => static function (): void {
        $providerCalls = 0;
        $mockAnthropic = static function () use (&$providerCalls): void {
            $providerCalls++;
        };
        if (!ai_budget_exhausted(2.0, 2.0)) {
            $mockAnthropic();
        }
        if ($providerCalls !== 0 || ai_budget_exhausted(1.99, 2.0)) {
            throw new RuntimeException('The monthly budget boundary should block at the configured cap.');
        }
    },
    'blocks AI requests at the mocked per-user daily limit' => static function (): void {
        $providerCalls = 0;
        $mockAnthropic = static function () use (&$providerCalls): void {
            $providerCalls++;
        };
        if (!ai_rate_limited(10, 10)) {
            $mockAnthropic();
        }
        if ($providerCalls !== 0 || ai_rate_limited(9, 10)) {
            throw new RuntimeException('The daily request boundary should block at the configured limit.');
        }
    },
    'sanitizes AI response text before returning it' => static function (): void {
        if (ai_sanitize_response(" <b>Resumen</b>\n") !== 'Resumen') {
            throw new RuntimeException('AI response markup should be removed before display.');
        }
    },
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
