<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';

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
        && is_int($configuration['max_requests_per_user_day'])
        && $configuration['max_requests_per_user_day'] > 0
        && is_float($configuration['input_cost_per_mtok'])
        && is_finite($configuration['input_cost_per_mtok'])
        && $configuration['input_cost_per_mtok'] >= 0
        && is_float($configuration['output_cost_per_mtok'])
        && is_finite($configuration['output_cost_per_mtok'])
        && $configuration['output_cost_per_mtok'] >= 0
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

    return round(
        $cost,
        6
    );
}

function ai_budget_exhausted(float $monthlySpend, float $monthlyBudget): bool
{
    return $monthlyBudget <= 0 || $monthlySpend >= $monthlyBudget;
}

function ai_rate_limited(int $dailyRequests, int $maximumRequests): bool
{
    return $maximumRequests <= 0 || $dailyRequests >= $maximumRequests;
}

function ai_sanitize_response(string $response): string
{
    $withoutTags = strip_tags($response);
    $withoutControls = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $withoutTags);

    return trim(mb_substr(is_string($withoutControls) ? $withoutControls : '', 0, 5000, 'UTF-8'));
}
