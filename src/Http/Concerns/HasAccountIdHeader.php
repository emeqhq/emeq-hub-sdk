<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Http\Concerns;

trait HasAccountIdHeader
{
    /** @return array<string, string> */
    protected function accountIdHeaders(?string $accountId): array
    {
        if ($accountId === null || $accountId === '') {
            return [];
        }

        return ['X-Account-Id' => $accountId];
    }
}
