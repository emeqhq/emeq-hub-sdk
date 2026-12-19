<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Resources;

use Qopli\SdkLaravel\Contracts\ResolvesAccountId;
use Qopli\SdkLaravel\Http\HubConnector;
use Qopli\SdkLaravel\Support\ResolvesAccountContext;

abstract class Resource
{
    use ResolvesAccountContext;

    public function __construct(
        protected readonly HubConnector $connector,
        protected readonly ?ResolvesAccountId $accountIdResolver = null,
    ) {}
}
