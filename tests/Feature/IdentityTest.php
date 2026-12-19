<?php

declare(strict_types=1);

use Qopli\SdkLaravel\Exceptions\HubException;
use Qopli\SdkLaravel\Exceptions\NotFoundException;
use Qopli\SdkLaravel\Http\HubConnector;
use Qopli\SdkLaravel\Http\Request\Identity\ExchangeIdentityCodeRequest;
use Qopli\SdkLaravel\Http\Request\Identity\ListIdentityProvidersRequest;
use Qopli\SdkLaravel\Http\Request\Identity\StartIdentitySessionRequest;
use Qopli\SdkLaravel\Qopli;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

it('lists the identity providers without account context', function (): void {
    $providers = [['provider' => 'microsoft', 'name' => 'Microsoft']];
    $mock = new MockClient([ListIdentityProvidersRequest::class => MockResponse::make($providers, 200)]);

    app(HubConnector::class)->withMockClient($mock);

    expect(app(Qopli::class)->identity()->providers())->toBe($providers);

    $mock->assertSent(function (ListIdentityProvidersRequest $request): bool {
        return $request->getMethod()->value === 'GET'
            && $request->resolveEndpoint() === '/identity/providers'
            && $request->headers()->get('X-Account-Id') === null;
    });
});

it('starts a session at the provider with return_url and state', function (): void {
    $session = ['authorize_url' => 'https://hub.example.test/identity/sessions/flow?signature=abc', 'expires_at' => '2026-12-19T12:10:00+00:00'];
    $mock = new MockClient([StartIdentitySessionRequest::class => MockResponse::make($session, 200)]);

    app(HubConnector::class)->withMockClient($mock);

    expect(app(Qopli::class)->identity()->startSession('microsoft', 'https://school-a.planny.nl/sso/return', 'state-123'))
        ->toBe($session);

    $mock->assertSent(function (StartIdentitySessionRequest $request): bool {
        return $request->getMethod()->value === 'POST'
            && $request->resolveEndpoint() === '/identity/microsoft/sessions'
            && $request->headers()->get('X-Account-Id') === null
            && $request->body()->all() === ['return_url' => 'https://school-a.planny.nl/sso/return', 'state' => 'state-123'];
    });
});

it('exchanges the code for the identity', function (): void {
    $identity = [
        'provider' => 'microsoft',
        'subject' => '72f988bf-86f1-41af-91ab-2d7cd011db47:00000000-0000-0000-66f3-3332eca7ea81',
        'tenant_id' => '72f988bf-86f1-41af-91ab-2d7cd011db47',
        'email' => 'jan@contoso.nl',
        'email_verified' => false,
        'name' => 'Jan de Vries',
        'given_name' => 'Jan',
        'family_name' => 'de Vries',
    ];
    $mock = new MockClient([ExchangeIdentityCodeRequest::class => MockResponse::make($identity, 200)]);

    app(HubConnector::class)->withMockClient($mock);

    expect(app(Qopli::class)->identity()->exchange('code-1'))->toBe($identity);

    $mock->assertSent(function (ExchangeIdentityCodeRequest $request): bool {
        return $request->getMethod()->value === 'POST'
            && $request->resolveEndpoint() === '/identity/exchange'
            && $request->headers()->get('X-Account-Id') === null
            && $request->body()->all() === ['code' => 'code-1'];
    });
});

it('surfaces an unknown provider as not found', function (): void {
    app(HubConnector::class)->withMockClient(new MockClient([
        StartIdentitySessionRequest::class => MockResponse::make(['error' => 'unknown_provider', 'message' => "Geen login voor provider 'acme'."], 404),
    ]));

    expect(fn () => app(Qopli::class)->identity()->startSession('acme', 'https://school-a.planny.nl/sso/return', 'state-123'))
        ->toThrow(fn (NotFoundException $e) => expect($e->error)->toBe('unknown_provider')->and($e->status)->toBe(404));
});

it('surfaces a spent code with its own error code', function (): void {
    app(HubConnector::class)->withMockClient(new MockClient([
        ExchangeIdentityCodeRequest::class => MockResponse::make(['error' => 'invalid_identity_code', 'message' => 'De code is onbekend, verlopen of al gebruikt.'], 400),
    ]));

    expect(fn () => app(Qopli::class)->identity()->exchange('code-1'))
        ->toThrow(fn (HubException $e) => expect($e->error)->toBe('invalid_identity_code')->and($e->status)->toBe(400));
});
