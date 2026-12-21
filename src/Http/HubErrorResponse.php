<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Http;

use Illuminate\Support\Carbon;
use Qopli\SdkLaravel\Exceptions\HubException;
use Saloon\Http\Response;
use Throwable;

final class HubErrorResponse
{
    public static function toException(Response $response, ?Throwable $previous = null): HubException
    {
        return HubException::fromEnvelope(
            self::body($response),
            $response->status(),
            $previous,
            self::retryAfter($response),
        );
    }

    private static function retryAfter(Response $response): ?int
    {
        $header = $response->header('Retry-After');

        if (! is_string($header)) {
            return null;
        }

        $header = mb_trim($header);

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $at = strtotime($header);

        if ($at === false) {
            return null;
        }

        return max(0, $at - Carbon::now()->getTimestamp());
    }

    /** @return array<string, mixed> */
    private static function body(Response $response): array
    {
        try {
            $decoded = $response->json();
        } catch (Throwable) {
            return ['message' => 'Hub returned a non-JSON error response.'];
        }

        if (! is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
