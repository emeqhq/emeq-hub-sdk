<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Contracts;

interface ResolvesAccountId
{
    public function accountId(): string;

    public function displayName(): ?string;
}
