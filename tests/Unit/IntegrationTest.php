<?php

declare(strict_types=1);

use Qopli\SdkLaravel\Resources\Integration;

test('reads true when reconnect_required is true', function (): void {
    expect(Integration::reconnectRequired([
        'key' => 'microsoft',
        'status' => 'disconnected',
        'reconnect_required' => true,
    ]))->toBeTrue();
});

test('reads false when reconnect_required is absent', function (): void {
    expect(Integration::reconnectRequired([
        'key' => 'exact',
        'status' => 'disconnected',
    ]))->toBeFalse();
});

test('reads false for a non-boolean reconnect_required value', function (): void {
    expect(Integration::reconnectRequired(['reconnect_required' => '1']))->toBeFalse();
});
