<?php

declare(strict_types=1);

use Qopli\SdkLaravel\Contracts\ResolvesAccountId;
use Qopli\SdkLaravel\Exceptions\AuthorizationException;
use Qopli\SdkLaravel\Exceptions\NotFoundException;
use Qopli\SdkLaravel\Http\HubConnector;
use Qopli\SdkLaravel\Qopli;
use Qopli\SdkLaravel\Tests\Doubles\FixedAccountId;
use Saloon\Enums\Method;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

it('calls the account route with the given account header and no body', function (string $call, Method $method, string $path): void {
    $mock = new MockClient([MockResponse::make(['external_id' => 'tenant-1', 'status' => 'active'], 200)]);

    app(HubConnector::class)->withMockClient($mock);

    app(Qopli::class)->accounts()->{$call}('tenant-1');

    $sent = $mock->getLastPendingRequest();

    expect($sent?->getMethod())->toBe($method)
        ->and($sent?->getUrl())->toEndWith($path)
        ->and($sent?->headers()->get('X-Account-Id'))->toBe('tenant-1')
        ->and($sent?->body())->toBeNull();
})->with([
    'status' => ['status', Method::GET, '/v1/account'],
    'deactivate' => ['deactivate', Method::POST, '/v1/account/deactivate'],
    'reactivate' => ['reactivate', Method::POST, '/v1/account/reactivate'],
]);

it('never falls back to the bound account resolver on an empty id', function (string $call): void {
    app()->bind(ResolvesAccountId::class, fn (): ResolvesAccountId => new FixedAccountId('other-tenant'));

    $mock = new MockClient([MockResponse::make(['external_id' => 'other-tenant', 'status' => 'active'], 200)]);

    app(HubConnector::class)->withMockClient($mock);

    app(Qopli::class)->accounts()->{$call}('');

    $mock->assertSentCount(1);

    expect($mock->getLastPendingRequest()?->headers()->get('X-Account-Id'))->toBeNull();
})->with(['status', 'deactivate', 'reactivate']);

it('surfaces an unknown account with its error code', function (): void {
    MockClient::global(['*/v1/account/deactivate' => MockResponse::make([
        'error' => 'account_not_found',
        'message' => 'Account niet gevonden voor deze Consumer.',
    ], 404)]);

    expect(fn () => app(Qopli::class)->accounts()->deactivate('tenant-1'))
        ->toThrow(fn (NotFoundException $e) => expect($e->error)->toBe('account_not_found'));
});

it('tells an inactive account apart from a missing ability', function (): void {
    MockClient::global([
        '*/v1/integrations*' => MockResponse::make(['error' => 'account_inactive', 'message' => 'Dit Account is inactief.'], 403),
        '*/v1/account/deactivate' => MockResponse::make(['error' => 'authorization_error', 'message' => 'Invalid ability provided.'], 403),
    ]);

    expect(fn () => app(Qopli::class)->integrations()->list('tenant-1'))
        ->toThrow(fn (AuthorizationException $e) => expect($e->error)->toBe('account_inactive'))
        ->and(fn () => app(Qopli::class)->accounts()->deactivate('tenant-1'))
        ->toThrow(fn (AuthorizationException $e) => expect($e->error)->toBe('authorization_error'));
});
