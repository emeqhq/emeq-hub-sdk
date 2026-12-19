<?php

declare(strict_types=1);

function qopliConfigWith(array $env): array
{
    foreach ($env as $name => $value) {
        putenv("{$name}={$value}");
    }

    try {
        return require __DIR__.'/../../config/qopli.php';
    } finally {
        foreach (array_keys($env) as $name) {
            putenv($name);
        }
    }
}

it('falls back to the EMEQ_HUB_* name when the QOPLI_* name is unset', function (): void {
    $config = qopliConfigWith(['EMEQ_HUB_PAT' => 'legacy-pat', 'EMEQ_HUB_TIMEOUT' => '45']);

    expect($config['pat'])->toBe('legacy-pat')
        ->and($config['timeout'])->toBe(45);
});

it('falls back to a false EMEQ_HUB_* bool when the QOPLI_* name is unset', function (): void {
    $config = qopliConfigWith(['EMEQ_HUB_WEBHOOK_ENABLED' => 'false']);

    expect($config['webhook']['enabled'])->toBeFalse();
});

it('prefers the QOPLI_* name over the EMEQ_HUB_* name', function (): void {
    $config = qopliConfigWith([
        'EMEQ_HUB_PAT' => 'legacy-pat',
        'QOPLI_PAT' => 'qopli-pat',
        'EMEQ_HUB_TIMEOUT' => '45',
        'QOPLI_TIMEOUT' => '12',
    ]);

    expect($config['pat'])->toBe('qopli-pat')
        ->and($config['timeout'])->toBe(12);
});
