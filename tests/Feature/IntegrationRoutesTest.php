<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Qopli\SdkLaravel\Contracts\ResolvesAccountId;
use Qopli\SdkLaravel\Contracts\ResolvesConnectSessionContext;
use Qopli\SdkLaravel\Http\HubConnector;
use Qopli\SdkLaravel\Http\Request\ConnectSessions\CreateConnectSessionRequest;
use Qopli\SdkLaravel\Http\Request\Integrations\ListIntegrationsRequest;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Request;

describe('with account resolver', function (): void {
    beforeEach(function (): void {
        $this->app->bind(ResolvesAccountId::class, fn (): ResolvesAccountId => new class implements ResolvesAccountId
        {
            public function accountId(): string
            {
                return 'tenant-77';
            }

            public function displayName(): ?string
            {
                return 'Demo BV';
            }
        });
    });

    it('lists integrations ignoring spoofed X-Account-Id', function (): void {
        $mock = new MockClient([
            ListIntegrationsRequest::class => MockResponse::make([
                [
                    'key' => 'exact',
                    'label' => 'Exact Online',
                    'connectable' => true,
                    'status' => 'disconnected',
                ],
            ], 200),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $response = $this
            ->withHeader('X-Account-Id', 'spoofed-tenant')
            ->getJson('/api/integrations?account_external_id=spoofed-tenant');

        $response->assertOk()->assertJsonPath('0.key', 'exact');

        $mock->assertSent(function (Request $request): bool {
            if (! $request instanceof ListIntegrationsRequest) {
                return false;
            }

            return ($request->query()->all()['account_external_id'] ?? null) === 'tenant-77';
        });
    });

    it('mints a Hub hosted connect-session URL', function (): void {
        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make([
                'url' => 'https://hub.example.test/connect/acc?signature=abc',
                'expires_at' => '2026-08-11T22:00:00+00:00',
            ], 200),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->postJson('/api/integrations/connect-session')
            ->assertOk()
            ->assertJsonPath('url', 'https://hub.example.test/connect/acc?signature=abc');

        $mock->assertSent(function (Request $request): bool {
            if (! $request instanceof CreateConnectSessionRequest) {
                return false;
            }

            $body = $request->body()->all();

            return ($body['account_external_id'] ?? null) === 'tenant-77'
                && ($body['display_name'] ?? null) === 'Demo BV'
                && str_ends_with((string) ($body['return_url'] ?? ''), '/integrations/oauth-callback');
        });
    });

    it('connect-session passes the consumer context through to Hub', function (): void {
        $this->app->bind(ResolvesConnectSessionContext::class, fn (): ResolvesConnectSessionContext => new class implements ResolvesConnectSessionContext
        {
            public function context(?Authenticatable $user): array
            {
                return [
                    'categories' => [['key' => 'fuel', 'label' => 'Brandstof', 'type' => 'expense']],
                    'mode' => 'view',
                    'actor' => ['name' => (string) $user?->getAuthIdentifier(), 'email' => 'jan@example.test'],
                ];
            }
        });

        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make(['url' => 'https://hub.example.test/connect'], 200),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->actingAs(new GenericUser(['id' => 'user-5']))
            ->postJson('/api/integrations/connect-session')
            ->assertOk();

        $mock->assertSent(function (Request $request): bool {
            if (! $request instanceof CreateConnectSessionRequest) {
                return false;
            }

            $body = $request->body()->all();

            return ($body['account_external_id'] ?? null) === 'tenant-77'
                && ($body['categories'] ?? null) === [['key' => 'fuel', 'label' => 'Brandstof', 'type' => 'expense']]
                && ($body['mode'] ?? null) === 'view'
                && ($body['actor'] ?? null) === ['name' => 'user-5', 'email' => 'jan@example.test']
                && ! array_key_exists('capabilities', $body);
        });
    });

    it('connect-session sends no context when none is bound', function (): void {
        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make(['url' => 'https://hub.example.test/connect'], 200),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->postJson('/api/integrations/connect-session')->assertOk();

        $mock->assertSent(function (Request $request): bool {
            if (! $request instanceof CreateConnectSessionRequest) {
                return false;
            }

            return array_keys($request->body()->all()) === ['account_external_id', 'display_name', 'return_url'];
        });
    });

    it('connect-session passes capabilities from the context hook to Hub', function (): void {
        $this->app->bind(ResolvesConnectSessionContext::class, fn (): ResolvesConnectSessionContext => new class implements ResolvesConnectSessionContext
        {
            public function context(?Authenticatable $user): array
            {
                return ['capabilities' => ['mail.send']];
            }
        });

        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make(['url' => 'https://hub.example.test/connect'], 200),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->postJson('/api/integrations/connect-session')->assertOk();

        $mock->assertSent(function (Request $request): bool {
            return $request instanceof CreateConnectSessionRequest
                && ($request->body()->all()['capabilities'] ?? null) === ['mail.send'];
        });
    });

    it('connect-session ignores capabilities sent by the browser', function (): void {
        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make(['url' => 'https://hub.example.test/connect'], 200),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->postJson('/api/integrations/connect-session', ['capabilities' => ['mail.send']])->assertOk();

        $mock->assertSent(function (Request $request): bool {
            return $request instanceof CreateConnectSessionRequest
                && ! array_key_exists('capabilities', $request->body()->all());
        });
    });

    it('connect-session hands a Hub unsupported_capability rejection to the browser as 422', function (): void {
        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make([
                'error' => 'unsupported_capability',
                'message' => 'Capability not connectable.',
                'unsupported_capabilities' => ['mail.read'],
                'allowed_capabilities' => ['mail.send'],
            ], 422),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->postJson('/api/integrations/connect-session')
            ->assertStatus(422)
            ->assertJsonPath('error', 'unsupported_capability')
            ->assertJsonPath('hub_status', 422);
    });

    it('connect-session still answers 502 for any other Hub 422', function (): void {
        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make([
                'error' => 'validation_error',
                'message' => 'The given data was invalid.',
            ], 422),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->postJson('/api/integrations/connect-session')
            ->assertStatus(502)
            ->assertJsonPath('error', 'validation_error')
            ->assertJsonPath('hub_status', 422);
    });

    it('connect-session passes the requested provider through to Hub', function (): void {
        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make(['url' => 'https://hub.example.test/connect'], 200),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->postJson('/api/integrations/connect-session', ['provider' => 'microsoft'])->assertOk();

        $mock->assertSent(function (Request $request): bool {
            if (! $request instanceof CreateConnectSessionRequest) {
                return false;
            }

            return ($request->body()->all()['provider'] ?? null) === 'microsoft';
        });
    });

    it('connect-session rejects a malformed provider without calling Hub', function (mixed $provider): void {
        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make(['url' => 'https://hub.example.test/connect'], 200),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->postJson('/api/integrations/connect-session', ['provider' => $provider])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('provider');

        $mock->assertNothingSent();
    })->with([
        'too long' => [str_repeat('a', 65)],
        'not a string' => [['microsoft']],
    ]);

    it('answers 502 without the transport error when Hub cannot be reached', function (string $method, string $uri, string $request): void {
        Log::spy();
        $mock = new MockClient([
            $request => MockResponse::make()->throw(fn (PendingRequest $pending): FatalRequestException => new FatalRequestException(
                new RuntimeException('cURL error 6: Could not resolve host: hub.internal.test'),
                $pending,
            )),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $response = $this->json($method, $uri);

        $response->assertStatus(502)
            ->assertJsonPath('error', 'hub_unreachable')
            ->assertJsonPath('hub_status', null);
        expect($response->getContent())->not->toContain('cURL')->not->toContain('hub.internal.test');
        Log::shouldHaveReceived('warning')->once()->with('Hub unreachable', ['exception' => FatalRequestException::class]);
    })->with([
        'index' => ['GET', '/api/integrations', ListIntegrationsRequest::class],
        'connect-session' => ['POST', '/api/integrations/connect-session', CreateConnectSessionRequest::class],
    ]);

    it('answers 502 invalid_response without the body when Hub answers 2xx with non-JSON', function (string $method, string $uri, string $request): void {
        Log::spy();
        $mock = new MockClient([
            $request => MockResponse::make('<html><body>Proxy login page</body></html>', 200, ['Content-Type' => 'text/html']),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $response = $this->json($method, $uri);

        $response->assertStatus(502)
            ->assertJsonPath('error', 'invalid_response')
            ->assertJsonPath('request_id', null)
            ->assertJsonPath('hub_status', null);
        expect($response->getContent())->not->toContain('html')->not->toContain('Proxy login page');
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => ! str_contains((string) json_encode($context), 'Proxy login page'),
        );
    })->with([
        'index' => ['GET', '/api/integrations', ListIntegrationsRequest::class],
        'connect-session' => ['POST', '/api/integrations/connect-session', CreateConnectSessionRequest::class],
    ]);

    it('connect-session answers 502 when Hub returns no url', function (array $body): void {
        Log::spy();
        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make($body, 200),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $response = $this->postJson('/api/integrations/connect-session');

        $response->assertStatus(502)
            ->assertJsonPath('error', 'invalid_response')
            ->assertJsonPath('hub_status', null);
        expect($response->json())->not->toHaveKey('url');
        Log::shouldHaveReceived('warning')->once();
    })->with([
        'missing' => [['expires_at' => '2026-08-11T22:00:00+00:00']],
        'not a string' => [['url' => ['x']]],
        'empty' => [['url' => '']],
    ]);

    it('connect-session answers 403 when the context resolver denies the user', function (): void {
        $this->app->bind(ResolvesConnectSessionContext::class, fn (): ResolvesConnectSessionContext => new class implements ResolvesConnectSessionContext
        {
            public function context(?Authenticatable $user): array
            {
                throw new AuthorizationException;
            }
        });

        $mock = new MockClient([]);
        app(HubConnector::class)->withMockClient($mock);

        $this->postJson('/api/integrations/connect-session')->assertForbidden();

        $mock->assertNothingSent();
    });

    it('connect-session narrows a non-string Hub expires_at to null instead of leaking it', function (): void {
        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make([
                'url' => 'https://hub.example.test/connect',
                'expires_at' => 1234567890,
            ], 200),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->postJson('/api/integrations/connect-session')
            ->assertOk()
            ->assertExactJson(['url' => 'https://hub.example.test/connect', 'expires_at' => null]);
    });

    it('connect-session omits return_url when return_path is empty', function (): void {
        config(['qopli.oauth.return_path' => '']);

        $mock = new MockClient([
            CreateConnectSessionRequest::class => MockResponse::make([
                'url' => 'https://hub.example.test/connect/acc?signature=abc',
                'expires_at' => '2026-08-11T22:00:00+00:00',
            ], 200),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->postJson('/api/integrations/connect-session')->assertOk();

        $mock->assertSent(function (Request $request): bool {
            if (! $request instanceof CreateConnectSessionRequest) {
                return false;
            }

            return ! array_key_exists('return_url', $request->body()->all());
        });
    });

    it('connect-session rejects absolute return_path from config', function (): void {
        config(['qopli.oauth.return_path' => 'https://evil.example/phish']);

        $response = $this->postJson('/api/integrations/connect-session');

        $response->assertStatus(503)
            ->assertJsonPath('error', 'invalid_return_path');
    });

    it('does not expose per-provider connect or destroy BFF routes', function (): void {
        $connect = $this->postJson('/api/integrations/exact/connect');
        expect($connect->status())->toBeIn([404, 405]);

        $destroy = $this->deleteJson('/api/integrations/99');
        expect($destroy->status())->toBeIn([404, 405]);
    });
});

it('returns 503 when ResolvesAccountId is not bound', function (): void {
    $response = $this->getJson('/api/integrations');

    $response->assertStatus(503)
        ->assertJsonPath('error', 'missing_account_resolver');
});

describe('upstream failures', function (): void {
    beforeEach(function (): void {
        $this->app->bind(ResolvesAccountId::class, fn (): ResolvesAccountId => new class implements ResolvesAccountId
        {
            public function accountId(): string
            {
                return 'tenant-77';
            }

            public function displayName(): ?string
            {
                return 'Demo BV';
            }
        });
    });

    it('never hands a Hub auth failure to the browser as the user\'s own', function (): void {
        $mock = new MockClient([
            ListIntegrationsRequest::class => MockResponse::make([
                'error' => 'unauthenticated',
                'category' => 'AUTHENTICATION_ERROR',
                'message' => 'PAT rejected.',
                'request_id' => 'req-42',
            ], 401),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->getJson('/api/integrations')
            ->assertStatus(502)
            ->assertJsonPath('error', 'unauthenticated')
            ->assertJsonPath('request_id', 'req-42')
            ->assertJsonPath('hub_status', 401);
    });

    it('turns a Hub rate limit into a wait the caller can act on', function (): void {
        $mock = new MockClient([
            ListIntegrationsRequest::class => MockResponse::make(
                ['error' => 'rate_limited', 'message' => 'Slow down.'],
                429,
                ['Retry-After' => '12'],
            ),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $response = $this->getJson('/api/integrations');

        $response->assertStatus(503)
            ->assertJsonPath('hub_status', 429);

        expect($response->headers->get('Retry-After'))->toBe('12');
    });

    it('answers a Hub error with a non-JSON body without passing the body on', function (): void {
        Log::spy();
        $mock = new MockClient([
            ListIntegrationsRequest::class => MockResponse::make('<html><body>Internal gateway trace</body></html>', 500, ['Content-Type' => 'text/html']),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $response = $this->getJson('/api/integrations');

        $response->assertStatus(502)
            ->assertJsonPath('hub_status', 500);
        expect($response->getContent())->not->toContain('html')->not->toContain('Internal gateway trace');
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => ! str_contains((string) json_encode($context), 'Internal gateway trace'),
        );
    });

    it('does not answer 404 for an account Hub does not know', function (): void {
        $mock = new MockClient([
            ListIntegrationsRequest::class => MockResponse::make(['error' => 'account_not_found'], 404),
        ]);
        app(HubConnector::class)->withMockClient($mock);

        $this->getJson('/api/integrations')
            ->assertStatus(502)
            ->assertJsonPath('hub_status', 404);
    });
});
