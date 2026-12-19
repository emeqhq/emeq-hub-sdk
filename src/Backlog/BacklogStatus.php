<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Backlog;

use Qopli\SdkLaravel\Booking\HubDocument;

final class BacklogStatus
{
    public const NOT_BOOKED = 'not_booked';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::NOT_BOOKED,
            HubDocument::STATUS_FAILED,
            HubDocument::STATUS_REJECTED,
            HubDocument::STATUS_UNKNOWN,
            HubDocument::STATUS_UNAVAILABLE,
        ];
    }
}
