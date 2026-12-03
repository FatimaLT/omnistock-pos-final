<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';

const AI_APPLICATION_MAX_MONTHLY_BUDGET_USD = 2.0;
const AI_APPLICATION_MAX_REQUESTS_PER_USER_DAY = 10;
const AI_MAX_OUTPUT_TOKENS = 300;
const AI_REQUEST_TOKEN_RESERVATION_OVERHEAD = 1024;

function ai_feature_enabled(): bool
{
    return getenv('FEATURE_AI') === '1';
}

function ai_http_transport_available(): bool
{
    $streamTransportAvailable = filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)
        && extension_loaded('openssl');

    return function_exists('curl_init') || $streamTransportAvailable;
}

function ai_configuration(): array
{
    $budgetSetting = getenv('AI_MONTHLY_BUDGET_USD');
    $budget = $budgetSetting === false || trim($budgetSetting) === ''
        ? 2.0
        : (is_numeric($budgetSetting) ? (float) $budgetSetting : null);
    $requestLimitSetting = getenv('AI_MAX_REQUESTS_PER_USER_DAY');
    $requestLimit = $requestLimitSetting === false || trim($requestLimitSetting) === ''
        ? 10
        : filter_var($requestLimitSetting, FILTER_VALIDATE_INT);
    $inputCostSetting = getenv('AI_INPUT_COST_PER_MTOK');
    $outputCostSetting = getenv('AI_OUTPUT_COST_PER_MTOK');
    $inputCost = is_string($inputCostSetting) && trim($inputCostSetting) !== '' && is_numeric($inputCostSetting)
        ? (float) $inputCostSetting
        : null;
    $outputCost = is_string($outputCostSetting) && trim($outputCostSetting) !== '' && is_numeric($outputCostSetting)
        ? (float) $outputCostSetting
        : null;

    return [
        'enabled' => ai_feature_enabled(),
        'api_key' => trim((string) (getenv('ANTHROPIC_API_KEY') ?: '')),
        'model' => trim((string) (getenv('ANTHROPIC_MODEL') ?: '')),
        'monthly_budget_usd' => $budget,
        'max_requests_per_user_day' => $requestLimit,
        'input_cost_per_mtok' => $inputCost,
        'output_cost_per_mtok' => $outputCost,
    ];
}

function ai_is_configured(?array $configuration = null): bool
{
    $configuration ??= ai_configuration();

    return $configuration['enabled'] === true
        && $configuration['api_key'] !== ''
        && !str_contains($configuration['api_key'], "\r")
        && !str_contains($configuration['api_key'], "\n")
        && $configuration['model'] !== ''
        && mb_strlen($configuration['model'], 'UTF-8') <= 150
        && !str_contains($configuration['model'], "\r")
        && !str_contains($configuration['model'], "\n")
        && is_float($configuration['monthly_budget_usd'])
        && is_finite($configuration['monthly_budget_usd'])
        && $configuration['monthly_budget_usd'] > 0
        && $configuration['monthly_budget_usd'] <= AI_APPLICATION_MAX_MONTHLY_BUDGET_USD
        && is_int($configuration['max_requests_per_user_day'])
        && $configuration['max_requests_per_user_day'] > 0
        && $configuration['max_requests_per_user_day'] <= AI_APPLICATION_MAX_REQUESTS_PER_USER_DAY
        && is_float($configuration['input_cost_per_mtok'])
        && is_finite($configuration['input_cost_per_mtok'])
        && $configuration['input_cost_per_mtok'] > 0
        && is_float($configuration['output_cost_per_mtok'])
        && is_finite($configuration['output_cost_per_mtok'])
        && $configuration['output_cost_per_mtok'] > 0
        && ai_http_transport_available();
}

function ai_estimate_cost(int $inputTokens, int $outputTokens, float $inputCostPerMtok, float $outputCostPerMtok): float
{
    if (
        $inputTokens < 0 ||
        $outputTokens < 0 ||
        !is_finite($inputCostPerMtok) ||
        !is_finite($outputCostPerMtok) ||
        $inputCostPerMtok < 0 ||
        $outputCostPerMtok < 0
    ) {
        throw new InvalidArgumentException('Los datos para estimar el costo no son válidos.');
    }

    $cost = ($inputTokens * $inputCostPerMtok + $outputTokens * $outputCostPerMtok) / 1_000_000;
    if (!is_finite($cost)) {
        throw new InvalidArgumentException('El costo estimado está fuera del rango permitido.');
    }

    $roundedCost = ceil($cost * 1_000_000) / 1_000_000;
    if (!is_finite($roundedCost)) {
        throw new InvalidArgumentException('El costo estimado está fuera del rango permitido.');
    }

    return $roundedCost;
}

function ai_maximum_request_cost(
    int $requestBytes,
    int $maximumOutputTokens,
    float $inputCostPerMtok,
    float $outputCostPerMtok
): float {
    if ($requestBytes < 0 || $requestBytes > PHP_INT_MAX - AI_REQUEST_TOKEN_RESERVATION_OVERHEAD) {
        throw new InvalidArgumentException('El tamaño de la solicitud para IA no es válido.');
    }

    return ai_estimate_cost(
        $requestBytes + AI_REQUEST_TOKEN_RESERVATION_OVERHEAD,
        $maximumOutputTokens,
        $inputCostPerMtok,
        $outputCostPerMtok
    );
}

function ai_budget_exhausted(float $monthlySpend, float $monthlyBudget): bool
{
    return !is_finite($monthlySpend)
        || !is_finite($monthlyBudget)
        || $monthlySpend < 0
        || $monthlyBudget <= 0
        || $monthlySpend >= $monthlyBudget;
}

function ai_budget_can_reserve(float $monthlySpend, float $reservedCost, float $monthlyBudget): bool
{
    if (
        !is_finite($monthlySpend) ||
        !is_finite($reservedCost) ||
        !is_finite($monthlyBudget) ||
        $monthlySpend < 0 ||
        $reservedCost < 0 ||
        $monthlyBudget <= 0 ||
        $monthlyBudget > AI_APPLICATION_MAX_MONTHLY_BUDGET_USD ||
        $monthlySpend >= $monthlyBudget
    ) {
        return false;
    }

    return $reservedCost <= $monthlyBudget - $monthlySpend;
}

function ai_rate_limited(int $dailyRequests, int $maximumRequests): bool
{
    return $dailyRequests < 0
        || $maximumRequests <= 0
        || $maximumRequests > AI_APPLICATION_MAX_REQUESTS_PER_USER_DAY
        || $dailyRequests >= $maximumRequests;
}

function ai_sanitize_response(string $response): string
{
    $withoutTags = strip_tags($response);
    $withoutControls = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $withoutTags);

    return trim(mb_substr(is_string($withoutControls) ? $withoutControls : '', 0, 5000, 'UTF-8'));
}

function ai_local_client_recommendations(array $context): array
{
    $preferred = array_fill_keys($context['preferred_categories'] ?? [], true);
    $recommendations = [];
    foreach ($context['candidates'] ?? [] as $candidate) {
        if (count($recommendations) >= 4) {
            break;
        }
        $category = (string) ($candidate['category'] ?? 'General');
        if ($preferred !== [] && !isset($preferred[$category])) {
            continue;
        }
        $recommendations[] = [
            'id' => (string) $candidate['id'],
            'reason' => isset($preferred[$category])
                ? 'Relacionado con una categoría de tus compras anteriores.'
                : 'Producto disponible en el catálogo para descubrir.',
        ];
    }

    if ($recommendations === []) {
        foreach (array_slice($context['candidates'] ?? [], 0, 4) as $candidate) {
            $recommendations[] = [
                'id' => (string) $candidate['id'],
                'reason' => 'Producto disponible en el catálogo para descubrir.',
            ];
        }
    }

    return $recommendations;
}

function ai_client_offer_fallback(array $context, string $reason): array
{
    return [
        'payload' => [
            'recommendations' => ai_local_client_recommendations($context),
            'source' => 'catalog',
            'message' => $reason,
        ],
        'status' => 200,
    ];
}

function ai_parse_client_recommendations(string $response, array $context): array
{
    $response = trim($response);
    if (preg_match('/\A```(?:json)?\s*(.*?)\s*```\z/is', $response, $matches) === 1) {
        $response = trim($matches[1]);
    }
    $decoded = json_decode($response, true);
    if (!is_array($decoded) || !is_array($decoded['recommendations'] ?? null)) {
        throw new RuntimeException('La respuesta de recomendaciones no tiene un formato válido.');
    }

    $candidates = [];
    foreach ($context['candidates'] ?? [] as $candidate) {
        $candidates[(string) $candidate['id']] = true;
    }
    $recommendations = [];
    foreach ($decoded['recommendations'] as $recommendation) {
        if (
            !is_array($recommendation) ||
            !is_string($recommendation['id'] ?? null) ||
            !isset($candidates[$recommendation['id']]) ||
            isset($recommendations[$recommendation['id']])
        ) {
            continue;
        }
        $reason = is_string($recommendation['reason'] ?? null)
            ? ai_sanitize_response($recommendation['reason'])
            : '';
        $recommendations[$recommendation['id']] = [
            'id' => $recommendation['id'],
            'reason' => mb_substr($reason, 0, 180, 'UTF-8'),
        ];
        if (count($recommendations) >= 4) {
            break;
        }
    }

    return array_values($recommendations);
}
