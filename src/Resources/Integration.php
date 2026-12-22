<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Resources;

final class Integration
{
    /** @param  array<string, mixed>  $integration */
    public static function reconnectRequired(array $integration): bool
    {
        return ($integration['reconnect_required'] ?? null) === true;
    }
}
