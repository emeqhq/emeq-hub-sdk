<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Resources;

use Qopli\SdkLaravel\Http\Request\Connections\CreateConnectionRequest;
use Qopli\SdkLaravel\Http\Request\Connections\DeleteConnectionRequest;
use Qopli\SdkLaravel\Http\Request\Connections\GetConnectionRequest;

class Connections extends Resource
{
    /** @return array<string, mixed> */
    public function create(string|int $accountId, string $provider): array
    {
        $response = $this->connector->send(new CreateConnectionRequest($accountId, $provider));

        return $this->json($response->json());
    }

    /** @return array<string, mixed> */
    public function get(string|int $connectionId): array
    {
        $response = $this->connector->send(new GetConnectionRequest($connectionId));

        return $this->json($response->json());
    }

    public function delete(string|int $connectionId): void
    {
        $this->connector->send(new DeleteConnectionRequest($connectionId));
    }
}
