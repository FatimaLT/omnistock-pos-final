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
require_once __DIR__ . '/../config/checkout_rate_limit.php';
require_once __DIR__ . '/../config/reviews.php';
require_once __DIR__ . '/../config/client_orders.php';
require_once __DIR__ . '/../config/captcha.php';
require_once __DIR__ . '/../config/promotions.php';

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
    'calculates category discounts in integer cents without increasing prices' => static function (): void {
        if (promotion_percent_price_cents(10005, 1250) !== 8754 || promotion_percent_price_cents(1, 1) !== 1) {
            throw new RuntimeException('Percentage discounts must round in cents and never increase the price.');
        }
        try {
            promotion_percent_price_cents(1000, 10000);
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('A 100 percent category discount must be rejected.');
    },
    'accepts a captcha only once and keeps its answer out of session' => static function (): void {
        $_SESSION = [];
        $challenge = captcha_issue();
        if (!preg_match('/([0-9]+) \+ ([0-9]+)/', $challenge['question'], $matches)) {
            throw new RuntimeException('Captcha question must contain a solvable sum.');
        }
        $answer = (string) ((int) $matches[1] + (int) $matches[2]);
        if (array_keys($_SESSION['captcha']) !== ['hash', 'expires', 'nonce'] ||
            in_array($answer, $_SESSION['captcha'], true)) {
            throw new RuntimeException('Captcha session must contain only a hash, expiry and nonce.');
        }
        if (!captcha_validate($answer) || captcha_validate($answer)) {
            throw new RuntimeException('A correct captcha must be accepted only once.');
        }
    },
    'rejects expired, incorrect and malformed captcha answers' => static function (): void {
        $_SESSION = [];
        $challenge = captcha_issue();
        preg_match('/([0-9]+) \+ ([0-9]+)/', $challenge['question'], $matches);
        $answer = (string) ((int) $matches[1] + (int) $matches[2]);
        $_SESSION['captcha']['expires'] = time() - 1;
        if (captcha_validate($answer)) {
            throw new RuntimeException('An expired captcha must be rejected.');
        }
        captcha_issue();
        $nonce = $_SESSION['captcha']['nonce'];
        if (captcha_validate('999') || $_SESSION['captcha']['nonce'] === $nonce) {
            throw new RuntimeException('An incorrect answer must be rejected and replaced.');
        }
        if (captcha_validate(['1'])) {
            throw new RuntimeException('A malformed answer must be rejected.');
        }
    },
    'rejects a stale captcha form even when its answer matches the current sum' => static function (): void {
        $_SESSION = [];
        $old = captcha_issue();
        $current = captcha_issue();
        preg_match('/([0-9]+) \+ ([0-9]+)/', $current['question'], $matches);
        $answer = (string) ((int) $matches[1] + (int) $matches[2]);
        if (captcha_validate_form($answer, $old['nonce']) ||
            $_SESSION['captcha']['nonce'] === $current['nonce']) {
            throw new RuntimeException('A stale form must be rejected and its challenge consumed.');
        }
    },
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
    'defaults persistent checkout limits to three per IP per ten minutes' => static function () use ($withEnvironment): void {
        $withEnvironment([
            'CHECKOUT_RATE_LIMIT_PER_IP' => '',
            'CHECKOUT_RATE_LIMIT_WINDOW_SECONDS' => '',
            'CHECKOUT_RATE_LIMIT_HASH_KEY' => str_repeat('test-secret-', 3),
        ], static function (): void {
            $settings = checkout_rate_limit_settings();
            if ($settings['per_ip'] !== 3 || $settings['window_seconds'] !== 600) {
                throw new RuntimeException('Checkout IP limits should default to three per ten minutes.');
            }
        });
    },
    'enforces a sliding checkout session window and retry delay' => static function (): void {
        $attempts = [];
        for ($index = 0; $index < 3; $index++) {
            $result = checkout_record_session_attempt($attempts, 1000);
            if (!$result['allowed']) {
                throw new RuntimeException('The first three session attempts should be accepted.');
            }
            $attempts = $result['attempts'];
        }
        $blocked = checkout_record_session_attempt($attempts, 1001);
        $afterWindow = checkout_record_session_attempt($attempts, 1601);
        if (
            $blocked['allowed'] ||
            $blocked['retry_after'] !== 599 ||
            !$afterWindow['allowed']
        ) {
            throw new RuntimeException('Session attempts should expire by window and report their retry delay.');
        }
    },
    'ignores client-supplied forwarding headers unless proxy trust is enabled' => static function () use ($withEnvironment): void {
        $server = [
            'REMOTE_ADDR' => '192.0.2.9',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.8, 203.0.113.7',
        ];
        $withEnvironment(['TRUST_PROXY' => '0'], static function () use ($server): void {
            if (checkout_client_ip($server) !== '192.0.2.9') {
                throw new RuntimeException('Forwarded headers must be ignored when the proxy is untrusted.');
            }
        });
        $withEnvironment(['TRUST_PROXY' => '1'], static function () use ($server): void {
            if (checkout_client_ip($server) !== '203.0.113.7') {
                throw new RuntimeException('Trusted proxy chains should use the proxy-appended client address.');
            }
        });
    },
    'validates branch review rating, text length, and required branch' => static function (): void {
        $valid = reviews_validate_submission(5, 'Una experiencia excelente', 2);
        if ($valid !== ['rating' => 5, 'comment' => 'Una experiencia excelente', 'branch_id' => 2]) {
            throw new RuntimeException('A valid branch review should be normalized.');
        }

        foreach ([
            [0, 'Comentario suficientemente largo', 2],
            [6, 'Comentario suficientemente largo', 2],
            [4, 'corto', 2],
            [4, str_repeat('á', 1001), 2],
            [4, 'Comentario suficientemente largo', 0],
        ] as [$rating, $comment, $branchId]) {
            try {
                reviews_validate_submission($rating, $comment, $branchId);
            } catch (InvalidArgumentException) {
                continue;
            }
            throw new RuntimeException('Invalid review submissions should be rejected.');
        }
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
    'defaults AI limits to two dollars and ten requests' => static function () use ($withEnvironment): void {
        $withEnvironment([
            'AI_MONTHLY_BUDGET_USD' => '',
            'AI_MAX_REQUESTS_PER_USER_DAY' => '',
        ], static function (): void {
            $configuration = ai_configuration();
            if (
                $configuration['monthly_budget_usd'] !== 2.0 ||
                $configuration['max_requests_per_user_day'] !== 10
            ) {
                throw new RuntimeException('AI limits must default to the project caps.');
            }
        });
    },
    'fails closed when any required AI configuration is incomplete' => static function () use ($withEnvironment): void {
        $completeConfiguration = [
            'FEATURE_AI' => '1',
            'ANTHROPIC_API_KEY' => 'test-key',
            'ANTHROPIC_MODEL' => 'test-model',
            'AI_MONTHLY_BUDGET_USD' => '2',
            'AI_MAX_REQUESTS_PER_USER_DAY' => '10',
            'AI_INPUT_COST_PER_MTOK' => '1',
            'AI_OUTPUT_COST_PER_MTOK' => '2',
        ];
        foreach ([
            'ANTHROPIC_API_KEY',
            'ANTHROPIC_MODEL',
            'AI_INPUT_COST_PER_MTOK',
            'AI_OUTPUT_COST_PER_MTOK',
        ] as $missingSetting) {
            $incompleteConfiguration = $completeConfiguration;
            $incompleteConfiguration[$missingSetting] = '';
            $withEnvironment($incompleteConfiguration, static function () use ($missingSetting): void {
                if (ai_is_configured()) {
                    throw new RuntimeException($missingSetting . ' must be required before enabling AI.');
                }
            });
        }
    },
    'rejects AI limits above the application caps' => static function () use ($withEnvironment): void {
        $completeConfiguration = [
            'FEATURE_AI' => '1',
            'ANTHROPIC_API_KEY' => 'test-key',
            'ANTHROPIC_MODEL' => 'test-model',
            'AI_MONTHLY_BUDGET_USD' => '2.01',
            'AI_MAX_REQUESTS_PER_USER_DAY' => '10',
            'AI_INPUT_COST_PER_MTOK' => '1',
            'AI_OUTPUT_COST_PER_MTOK' => '2',
        ];
        $withEnvironment($completeConfiguration, static function (): void {
            if (ai_is_configured()) {
                throw new RuntimeException('The application budget must not exceed two dollars.');
            }
        });

        $completeConfiguration['AI_MONTHLY_BUDGET_USD'] = '2';
        $completeConfiguration['AI_MAX_REQUESTS_PER_USER_DAY'] = '11';
        $withEnvironment($completeConfiguration, static function (): void {
            if (ai_is_configured()) {
                throw new RuntimeException('The daily request limit must not exceed ten.');
            }
        });
    },
    'requires positive configured AI token rates' => static function () use ($withEnvironment): void {
        $configuration = [
            'FEATURE_AI' => '1',
            'ANTHROPIC_API_KEY' => 'test-key',
            'ANTHROPIC_MODEL' => 'test-model',
            'AI_MONTHLY_BUDGET_USD' => '2',
            'AI_MAX_REQUESTS_PER_USER_DAY' => '10',
            'AI_INPUT_COST_PER_MTOK' => '1',
            'AI_OUTPUT_COST_PER_MTOK' => '2',
        ];
        foreach (['AI_INPUT_COST_PER_MTOK', 'AI_OUTPUT_COST_PER_MTOK'] as $setting) {
            $configuration[$setting] = '0';
            $withEnvironment($configuration, static function () use ($setting): void {
                if (ai_is_configured()) {
                    throw new RuntimeException($setting . ' must be positive to enforce budget tracking.');
                }
            });
            $configuration[$setting] = $setting === 'AI_INPUT_COST_PER_MTOK' ? '1' : '2';
        }
    },
    'estimates AI usage cost from configured token rates' => static function (): void {
        $estimated = ai_estimate_cost(1_000_000, 500_000, 2.0, 4.0);
        if ($estimated !== 4.0) {
            throw new RuntimeException('Token costs should use the configured per-million rates.');
        }
    },
    'rounds AI cost estimates upward to the usage table precision' => static function (): void {
        if (ai_estimate_cost(1, 0, 0.1, 0.0) !== 0.000001) {
            throw new RuntimeException('AI cost estimates must not round down below the stored precision.');
        }
    },
    'reserves a conservative maximum request cost before calling AI' => static function (): void {
        $reservedCost = ai_maximum_request_cost(100, AI_MAX_OUTPUT_TOKENS, 100.0, 200.0);
        if (
            $reservedCost !== 0.1724 ||
            !ai_budget_can_reserve(1.75, 0.25, 2.0) ||
            ai_budget_can_reserve(1.750001, 0.25, 2.0) ||
            ai_budget_can_reserve(2.0, 0.0, 2.0)
        ) {
            throw new RuntimeException('AI must reserve the full possible request cost without exceeding the monthly cap.');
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
    'sanitizes and bounds AI response text before returning it' => static function (): void {
        if (
            ai_sanitize_response(" <b>Resumen</b>\x01\n") !== 'Resumen' ||
            mb_strlen(ai_sanitize_response(str_repeat('a', 5001)), 'UTF-8') !== 5000
        ) {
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
    'normalizes branch whitespace without stripping accents' => static function (): void {
        $branch = branch_store_validate([
            'name' => '  Sucursal   Café ',
            'address' => " Av.\t  Niño 12 ",
            'latitude' => '19.4326',
            'longitude' => '-99.1332',
        ]);
        if ($branch['name'] !== 'Sucursal Café' || $branch['address'] !== 'Av. Niño 12') {
            throw new RuntimeException('Branch names and addresses should trim and collapse whitespace.');
        }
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
    'normalizes duplicate client order items and caps total quantity' => static function (): void {
        $items = client_order_validate_items([
            ['id' => 12, 'quantity' => 2],
            ['id' => '12', 'quantity' => 3],
            ['id' => 'sku-2', 'quantity' => '1'],
        ]);
        if ($items !== ['12' => 5, 'sku-2' => 1]) {
            throw new RuntimeException('Duplicate product IDs should be combined before inventory checks.');
        }
    },
    'rejects malformed or excessive client order quantities' => static function (): void {
        foreach ([
            [['id' => '1', 'quantity' => 0]],
            [['id' => '1', 'quantity' => 101]],
            [['id' => '1', 'quantity' => 1.5]],
            [['id' => '1', 'quantity' => '01']],
            [['id' => '1', 'quantity' => 60], ['id' => '1', 'quantity' => 41]],
        ] as $invalidItems) {
            try {
                client_order_validate_items($invalidItems);
            } catch (InvalidArgumentException) {
                continue;
            }

            throw new RuntimeException('Invalid, fractional, or combined quantities must be rejected.');
        }
    },
    'validates client order contact and delivery address' => static function (): void {
        $contact = client_order_validate_contact([
            'name' => 'Cliente Demo',
            'email' => 'cliente@example.test',
            'phone' => '+52 55 1234 5678',
            'address' => 'Calle Uno 123, Centro',
        ]);
        if ($contact['name'] !== 'Cliente Demo' || $contact['email'] !== 'cliente@example.test') {
            throw new RuntimeException('Valid contact data should be normalized and preserved.');
        }

        try {
            client_order_validate_contact([
                'name' => 'Cliente',
                'email' => 'not-an-email',
                'phone' => '5551234567',
                'address' => 'Calle Uno 123',
            ]);
        } catch (InvalidArgumentException) {
            return;
        }

        throw new RuntimeException('Invalid email addresses must be rejected.');
    },
    'calculates server-side client order totals in cents' => static function (): void {
        $totals = client_order_totals(10004);
        if (
            $totals !== [
                'subtotal_cents' => 10004,
                'tax_cents' => 1601,
                'total_cents' => 11605,
            ] ||
            client_order_money(11605) !== '116.05'
        ) {
            throw new RuntimeException('Client order tax and totals must use cent precision and POS rounding.');
        }
    },
    'assigns explicit non-real payment states for each store payment method' => static function (): void {
        if (
            client_order_payment_method('efectivo') !== 'efectivo' ||
            client_order_payment_status('efectivo') !== 'pendiente' ||
            client_order_payment_status('tarjeta') !== 'pagado' ||
            client_order_payment_status('transferencia') !== 'en_verificacion' ||
            client_order_payment_method(null) !== 'efectivo'
        ) {
            throw new RuntimeException('Store payment methods must map to their explicit payment states.');
        }

        foreach (['card', 'paypal', '', 12] as $invalidMethod) {
            try {
                client_order_payment_method($invalidMethod);
            } catch (InvalidArgumentException) {
                continue;
            }
            throw new RuntimeException('Unsupported store payment methods must be rejected.');
        }
    },
    'recommends only available catalog products from purchased categories' => static function (): void {
        $context = [
            'preferred_categories' => ['Cuidado personal'],
            'candidates' => [
                ['id' => 'p1', 'category' => 'Cuidado personal'],
                ['id' => 'p2', 'category' => 'Alimentos'],
                ['id' => 'p3', 'category' => 'Cuidado personal'],
            ],
        ];
        $recommendations = ai_local_client_recommendations($context);
        if (
            array_column($recommendations, 'id') !== ['p1', 'p3'] ||
            ai_local_client_recommendations(['preferred_categories' => [], 'candidates' => []]) !== []
        ) {
            throw new RuntimeException('Local recommendations must use only eligible catalog candidates.');
        }
    },
    'falls back to catalog recommendations when AI is unavailable' => static function (): void {
        $fallback = ai_client_offer_fallback([
            'preferred_categories' => ['Cuidado personal'],
            'candidates' => [
                ['id' => 'p1', 'category' => 'Cuidado personal'],
                ['id' => 'p2', 'category' => 'Alimentos'],
            ],
        ], 'Recomendaciones del catálogo disponibles.');
        if (
            $fallback['status'] !== 200 ||
            $fallback['payload']['source'] !== 'catalog' ||
            array_column($fallback['payload']['recommendations'], 'id') !== ['p1'] ||
            $fallback['payload']['message'] !== 'Recomendaciones del catálogo disponibles.'
        ) {
            throw new RuntimeException('AI failures must return valid recommendations from the catalog.');
        }
    },
    'filters AI recommendations to known candidate IDs and sanitizes reasons' => static function (): void {
        $context = [
            'candidates' => [
                ['id' => 'p1'],
                ['id' => 'p2'],
                ['id' => 'p3'],
                ['id' => 'p4'],
                ['id' => 'p5'],
            ],
        ];
        $response = json_encode([
            'recommendations' => [
                ['id' => 'missing', 'reason' => 'Not in catalog'],
                ['id' => 'p1', 'reason' => '<b>Combina</b> con tu compra'],
                ['id' => 'p1', 'reason' => 'Duplicado'],
                ['id' => 'p2', 'reason' => 'Otra opción'],
                ['id' => 'p3', 'reason' => 'Tercera opción'],
                ['id' => 'p4', 'reason' => 'Cuarta opción'],
                ['id' => 'p5', 'reason' => 'No excede cuatro'],
            ],
        ], JSON_THROW_ON_ERROR);
        $recommendations = ai_parse_client_recommendations($response, $context);
        if (
            array_column($recommendations, 'id') !== ['p1', 'p2', 'p3', 'p4'] ||
            $recommendations[0]['reason'] !== 'Combina con tu compra'
        ) {
            throw new RuntimeException('AI suggestions must be limited to valid products and safe reasons.');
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
