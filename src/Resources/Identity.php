<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Resources;

use Qopli\SdkLaravel\Http\Request\Identity\ExchangeIdentityCodeRequest;
use Qopli\SdkLaravel\Http\Request\Identity\ListIdentityProvidersRequest;
use Qopli\SdkLaravel\Http\Request\Identity\StartIdentitySessionRequest;

class Identity extends Resource
{
    /** @return list<array<string, mixed>> */
    public function providers(): array
    {
        $response = $this->connector->send(new ListIdentityProvidersRequest);

        return $this->jsonList($response->json());
    }

    /** @return array<string, mixed> */
    public function startSession(string $provider, string $returnUrl, string $state): array
    {
        $response = $this->connector->send(new StartIdentitySessionRequest($provider, $returnUrl, $state));

        return $this->json($response->json());
    }

    /** @return array<string, mixed> */
    public function exchange(string $code): array
    {
        $response = $this->connector->send(new ExchangeIdentityCodeRequest($code));

        return $this->json($response->json());
    }
}
