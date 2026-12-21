<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use JsonException;
use Qopli\SdkLaravel\Contracts\ResolvesAccountId;
use Qopli\SdkLaravel\Contracts\ResolvesConnectSessionContext;
use Qopli\SdkLaravel\Exceptions\HubException;
use Qopli\SdkLaravel\Exceptions\MissingConfigurationException;
use Qopli\SdkLaravel\Exceptions\RateLimitException;
use Qopli\SdkLaravel\Exceptions\UnsupportedCapability;
use Qopli\SdkLaravel\Qopli;
use Qopli\SdkLaravel\Support\OAuthReturnUrl;
use Saloon\Exceptions\Request\FatalRequestException;

class IntegrationController extends Controller
{
    public function __construct(
        private readonly Qopli $hub,
        private readonly ?ResolvesAccountId $accountIdResolver = null,
        private readonly ?ResolvesConnectSessionContext $connectSessionContext = null,
    ) {}

    /**
     * List the integrations this account can connect.
     *
     * Answers `list<array<string, mixed>>`, the same shape `Integrations::list()`
     * declares. Item keys stay untyped on purpose: Hub's discovery payload is
     * data-driven per provider, and narrowing keys here would mean hard-coding
     * a schema ADR-0001 deliberately keeps out of the SDK.
     */
    public function index(): JsonResponse
    {
        try {
            $this->assertAccountResolverBound();

            return response()->json($this->hub->integrations()->list());
        } catch (HubException $e) {
            return $this->hubError($e);
        } catch (FatalRequestException $e) {
            return $this->hubUnreachable($e);
        } catch (JsonException $e) {
            return $this->hubError($this->nonJsonResponse($e));
        }
    }

    /**
     * Mint Hub's hosted connect handoff page URL.
     *
     * The only input read from the request is an optional `provider`, which
     * opens the page at that provider; Hub decides whether it is connectable.
     * The account comes from ResolvesAccountId, the return path from config, and
     * categories, mode, actor and capabilities from ResolvesConnectSessionContext
     * when bound.
     */
    public function connectSession(Request $request): JsonResponse
    {
        $validated = $request->validate(['provider' => 'nullable|string|max:64']);

        try {
            $externalId = $this->accountId();
            $returnUrl = OAuthReturnUrl::fromConfigPath(
                $request->getSchemeAndHttpHost(),
                $this->returnPath(),
            );
            $context = $this->connectSessionContext?->context($request->user()) ?? [];
            $session = $this->hub->connectSessions()->create(
                accountExternalId: $externalId,
                displayName: $this->accountIdResolver->displayName(),
                returnUrl: $returnUrl,
                categories: $context['categories'] ?? null,
                mode: $context['mode'] ?? null,
                actor: $context['actor'] ?? null,
                capabilities: $context['capabilities'] ?? null,
                provider: $validated['provider'] ?? null,
            );

            return response()->json($this->connectSessionResponse($session));
        } catch (HubException $e) {
            return $this->hubError($e);
        } catch (FatalRequestException $e) {
            return $this->hubUnreachable($e);
        } catch (JsonException $e) {
            return $this->hubError($this->nonJsonResponse($e));
        }
    }

    /**
     * Hub's response is untrusted JSON, narrowed the same way `returnPath()`
     * narrows config — a non-string value reads as absent rather than
     * widening the generated OpenAPI schema (and consumer TypeScript) to `any`.
     *
     * @param  array<string, mixed>  $session
     * @return array{url: string, expires_at: string|null}
     */
    private function connectSessionResponse(array $session): array
    {
        $url = $session['url'] ?? null;

        if (! is_string($url) || $url === '') {
            throw new HubException(
                'Expected a connect-session url from Hub.',
                error: 'invalid_response',
                category: 'PROVIDER_ERROR',
            );
        }

        return [
            'url' => $url,
            'expires_at' => is_string($session['expires_at'] ?? null) ? $session['expires_at'] : null,
        ];
    }

    private function nonJsonResponse(JsonException $e): HubException
    {
        return new HubException(
            'Hub returned a non-JSON response.',
            error: 'invalid_response',
            category: 'PROVIDER_ERROR',
            previous: $e,
        );
    }

    private function returnPath(): string
    {
        $path = Config::get('qopli.oauth.return_path', '');

        return is_string($path) ? $path : '';
    }

    /** @phpstan-assert !null $this->accountIdResolver */
    private function accountId(): string
    {
        $this->assertAccountResolverBound();

        return $this->accountIdResolver->accountId();
    }

    /** @phpstan-assert !null $this->accountIdResolver */
    private function assertAccountResolverBound(): void
    {
        if ($this->accountIdResolver === null) {
            throw MissingConfigurationException::missingAccountResolver();
        }
    }

    /** The transport message can name the Hub host or URL, so only the class is logged. */
    private function hubUnreachable(FatalRequestException $e): JsonResponse
    {
        Log::warning('Hub unreachable', ['exception' => $e::class]);

        return response()->json([
            'message' => 'Qopli Hub could not be reached.',
            'error' => 'hub_unreachable',
            'request_id' => null,
            'hub_status' => null,
        ], 502);
    }

    private function hubError(HubException $e): JsonResponse
    {
        Log::warning('Hub API error', [
            'request_id' => $e->requestId,
            'error' => $e->error,
            'status' => $e->status,
            'message' => $e->getMessage(),
        ]);

        $body = [
            'message' => $e->getMessage(),
            'error' => $e->error,
            'request_id' => $e->requestId,
        ];

        if ($e instanceof MissingConfigurationException) {
            return response()->json($body, $e->status ?? 503);
        }

        $body['hub_status'] = $e->status;

        if ($e instanceof UnsupportedCapability) {
            return response()->json($body, 422);
        }

        if ($e instanceof RateLimitException) {
            return response()->json(
                $body,
                503,
                $e->retryAfter === null ? [] : ['Retry-After' => (string) $e->retryAfter],
            );
        }

        return response()->json($body, 502);
    }
}
