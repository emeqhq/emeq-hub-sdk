<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Http\Request\Identity;

use Saloon\Enums\Method;
use Saloon\Http\Request;

class ListIdentityProvidersRequest extends Request
{
    protected Method $method = Method::GET;

    public function resolveEndpoint(): string
    {
        return '/identity/providers';
    }
}
