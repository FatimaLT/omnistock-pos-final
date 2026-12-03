<?php
declare(strict_types=1);

function captcha_issue(): array
{
    $previous = $_SESSION['captcha'] ?? null;
    do {
        $left = random_int(1, 9);
        $right = random_int(1, 9);
        $answer = (string) ($left + $right);
    } while (
        is_array($previous) &&
        isset($previous['hash'], $previous['nonce']) &&
        is_string($previous['hash']) &&
        is_string($previous['nonce']) &&
        hash_equals($previous['hash'], hash('sha256', $previous['nonce'] . ':' . $answer))
    );

    $nonce = bin2hex(random_bytes(32));
    $_SESSION['captcha'] = [
        'hash' => hash('sha256', $nonce . ':' . $answer),
        'expires' => time() + 300,
        'nonce' => $nonce,
    ];

    return ['question' => '¿Cuánto es ' . $left . ' + ' . $right . '?', 'nonce' => $nonce];
}

function captcha_validate(mixed $answer, bool $consume = true): bool
{
    $challenge = $_SESSION['captcha'] ?? null;
    $valid = is_array($challenge) &&
        isset($challenge['hash'], $challenge['expires'], $challenge['nonce']) &&
        is_string($challenge['hash']) &&
        is_int($challenge['expires']) &&
        is_string($challenge['nonce']) &&
        $challenge['expires'] > time() &&
        is_string($answer) &&
        preg_match('/\A[0-9]+\z/', $answer) === 1 &&
        hash_equals($challenge['hash'], hash('sha256', $challenge['nonce'] . ':' . $answer));

    if ($consume) {
        captcha_issue();
    }

    return $valid;
}

function captcha_validate_form(mixed $answer, mixed $nonce): bool
{
    $expectedNonce = $_SESSION['captcha']['nonce'] ?? null;
    $nonceValid = is_string($nonce) && is_string($expectedNonce) && hash_equals($expectedNonce, $nonce);
    $answerValid = captcha_validate($answer);

    return $nonceValid && $answerValid;
}
