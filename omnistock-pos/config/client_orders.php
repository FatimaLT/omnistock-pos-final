<?php
declare(strict_types=1);

function client_order_validate_items(mixed $items): array
{
    if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > 100) {
        throw new InvalidArgumentException('Agrega al menos un producto para continuar.');
    }

    $normalized = [];
    foreach ($items as $item) {
        if (!is_array($item) || !isset($item['id'], $item['quantity'])) {
            throw new InvalidArgumentException('La lista de productos no es válida.');
        }

        if (!is_string($item['id']) && !is_int($item['id'])) {
            throw new InvalidArgumentException('La lista de productos no es válida.');
        }
        $productId = trim((string) $item['id']);
        $quantityValue = $item['quantity'];
        if (
            $productId === '' ||
            strlen($productId) > 100 ||
            !(is_int($quantityValue) || (is_string($quantityValue) && preg_match('/\A[1-9][0-9]{0,2}\z/', $quantityValue) === 1))
        ) {
            throw new InvalidArgumentException('Revisa el producto y la cantidad solicitada.');
        }

        $quantity = (int) $quantityValue;
        if ($quantity < 1 || $quantity > 100) {
            throw new InvalidArgumentException('Cada cantidad debe estar entre 1 y 100.');
        }

        $normalized[$productId] = ($normalized[$productId] ?? 0) + $quantity;
        if ($normalized[$productId] > 100) {
            throw new InvalidArgumentException('La cantidad total de cada producto no puede superar 100.');
        }
    }

    ksort($normalized, SORT_STRING);
    return $normalized;
}

function client_order_validate_contact(array $input): array
{
    foreach (['name', 'email', 'phone', 'address'] as $field) {
        if (!isset($input[$field]) || !is_string($input[$field])) {
            throw new InvalidArgumentException('Completa tus datos de contacto y entrega.');
        }
    }

    $name = trim($input['name']);
    $email = trim($input['email']);
    $phone = trim($input['phone']);
    $address = trim($input['address']);

    if (mb_strlen($name, 'UTF-8') < 1 || mb_strlen($name, 'UTF-8') > 160) {
        throw new InvalidArgumentException('Escribe un nombre de contacto válido.');
    }
    if (mb_strlen($email, 'UTF-8') > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException('Escribe un correo electrónico válido.');
    }
    if (
        mb_strlen($phone, 'UTF-8') < 7 ||
        mb_strlen($phone, 'UTF-8') > 40 ||
        preg_match('/\A\+?[0-9\s().-]{7,40}\z/', $phone) !== 1
    ) {
        throw new InvalidArgumentException('Escribe un teléfono válido.');
    }
    if (mb_strlen($address, 'UTF-8') < 5 || mb_strlen($address, 'UTF-8') > 500) {
        throw new InvalidArgumentException('Escribe una dirección de entrega válida.');
    }

    return [
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'address' => $address,
    ];
}

function client_order_payment_method(mixed $method): string
{
    if ($method === null) {
        return 'efectivo';
    }
    if (!is_string($method) || !in_array($method, ['efectivo', 'tarjeta', 'transferencia'], true)) {
        throw new InvalidArgumentException('Selecciona un método de pago válido.');
    }

    return $method;
}

function client_order_payment_status(string $method): string
{
    return match ($method) {
        'efectivo' => 'pendiente',
        'tarjeta' => 'pagado',
        'transferencia' => 'en_verificacion',
        default => throw new InvalidArgumentException('Selecciona un método de pago válido.'),
    };
}

function client_order_price_cents(mixed $price): int
{
    if (!is_numeric($price) || !is_finite((float) $price) || (float) $price < 0) {
        throw new RuntimeException('El precio del producto no es válido.');
    }

    $cents = (int) round((float) $price * 100);
    if ($cents > 999999999999) {
        throw new RuntimeException('El precio del producto excede el límite permitido.');
    }

    return $cents;
}

function client_order_totals(int $subtotalCents): array
{
    $taxCents = (int) round($subtotalCents * 16 / 100);
    return [
        'subtotal_cents' => $subtotalCents,
        'tax_cents' => $taxCents,
        'total_cents' => $subtotalCents + $taxCents,
    ];
}

function client_order_money(int $cents): string
{
    return number_format($cents / 100, 2, '.', '');
}

function client_order_log_failure(string $category): void
{
    $allowedCategories = [
        'request_rejected',
        'rate_limited',
        'database_unavailable',
        'transaction_failed',
        'pickup_confirmation_failed',
        'survey_submission_failed',
        'transfer_reference_unavailable',
    ];
    if (in_array($category, $allowedCategories, true)) {
        error_log('OmniStock client orders: ' . $category . '.');
    }
}
