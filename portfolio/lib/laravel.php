<?php
declare(strict_types=1);

require_once __DIR__ . '/kernel.php';

function messageFields(array $input): array
{
    $telegram = str_starts_with($input['contact'], '@');
    $body = [
        sprintf("[%s · %s]", $input['intent'] === 'vacancy' ? 'Vakansiya' : 'Loyiha', strtoupper($input['lang'])),
        $input['message'],
    ];
    if ($input['deadline'] !== '') {
        $body[] = 'Muddat: ' . $input['deadline'];
    }
    if ($input['document'] !== '') {
        $body[] = 'Hujjat: ' . $input['document'];
    }
    $fields = [
        'name' => $input['name'],
        $telegram ? 'telegram' : 'email' => $input['contact'],
        'budget' => $input['budget'] === '' ? null : $input['budget'],
        'body' => implode("\n\n", $body),
    ];
    if (isset($input['idempotency_key'])) {
        $fields['idempotency_key'] = $input['idempotency_key'];
    }
    return $fields;
}

function forwardToLaravel(array $input): void
{
    [$code, $body] = portfolioCall('/messages', '', messageFields($input), $input['lang']);
    if ($code === 429) {
        reject(429, 'rate_limit');
    }
    if ($code === 409) {
        reject(409, 'idempotency_conflict');
    }
    if ($code !== 201 || !is_string($body['message'] ?? null)) {
        reject(502, 'delivery');
    }
}
