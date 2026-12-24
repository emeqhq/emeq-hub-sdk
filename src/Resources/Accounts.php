<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Resources;

use Qopli\SdkLaravel\Http\Request\Accounts\CreateAccountRequest;
use Qopli\SdkLaravel\Http\Request\Accounts\DeactivateAccountRequest;
use Qopli\SdkLaravel\Http\Request\Accounts\GetAccountStatusRequest;
use Qopli\SdkLaravel\Http\Request\Accounts\ReactivateAccountRequest;

class Accounts extends Resource
{
    /** @return array<string, mixed> */
    public function create(string $externalId, ?string $displayName = null): array
    {
        $response = $this->connector->send(new CreateAccountRequest($externalId, $displayName));

        return $this->json($response->json());
    }

    /** @return array<string, mixed> */
    public function status(string $externalId): array
    {
        $response = $this->connector->send(new GetAccountStatusRequest($externalId));

        return $this->json($response->json());
    }

    /** @return array<string, mixed> */
    public function deactivate(string $externalId): array
    {
        $response = $this->connector->send(new DeactivateAccountRequest($externalId));

        return $this->json($response->json());
    }

    /** @return array<string, mixed> */
    public function reactivate(string $externalId): array
    {
        $response = $this->connector->send(new ReactivateAccountRequest($externalId));

        return $this->json($response->json());
    }
}
