<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';

function checkout_feature_enabled(): bool
{
    return getenv('FEATURE_CHECKOUT') === '1';
}

function checkout_validate_company(string $company): string
{
    $company = trim($company);
    if ($company === '' || mb_strlen($company, 'UTF-8') > 160) {
        throw new InvalidArgumentException('Ingresa el nombre de la empresa (máximo 160 caracteres).');
    }

    return $company;
}

function checkout_plan_price(): string
{
    $configuredPrice = getenv('CHECKOUT_PLAN_PRICE');
    $price = $configuredPrice === false || trim($configuredPrice) === ''
        ? '0'
        : trim($configuredPrice);

    if (!preg_match('/\A(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?\z/', $price)) {
        throw new RuntimeException('CHECKOUT_PLAN_PRICE debe ser un precio válido de hasta dos decimales.');
    }

    return number_format((float) $price, 2, '.', '');
}

function checkout_validate_usernames(array $usernames): array
{
    if (count($usernames) !== 3) {
        throw new InvalidArgumentException('El plan requiere exactamente tres nombres de usuario.');
    }

    $validated = [];
    $seen = [];
    foreach ($usernames as $username) {
        if (!is_string($username)) {
            throw new InvalidArgumentException('Ingresa tres nombres de usuario válidos.');
        }

        $username = trim($username);
        if (!preg_match('/\A[A-Za-z0-9._-]{3,30}\z/', $username)) {
            throw new InvalidArgumentException('Cada usuario debe tener de 3 a 30 caracteres: letras, números, punto, guion o guion bajo.');
        }

        $normalized = strtolower($username);
        if (isset($seen[$normalized])) {
            throw new InvalidArgumentException('Los tres nombres de usuario deben ser únicos.');
        }

        $seen[$normalized] = true;
        $validated[] = $username;
    }

    return $validated;
}

function checkout_quote_identifier(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}
