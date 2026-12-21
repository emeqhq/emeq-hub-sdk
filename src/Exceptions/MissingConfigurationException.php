<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Exceptions;

class MissingConfigurationException extends HubException
{
    public static function missingBaseUrl(): self
    {
        return new self(
            'qopli.base_url / QOPLI_BASE is not configured.',
            error: 'missing_configuration',
            category: 'CONFIGURATION_ERROR',
            status: 503,
        );
    }

    public static function missingPat(): self
    {
        return new self(
            'qopli.pat / QOPLI_PAT is not configured.',
            error: 'missing_configuration',
            category: 'CONFIGURATION_ERROR',
            status: 503,
        );
    }

    public static function missingAccountId(): self
    {
        return new self(
            'Account id is required. Pass it explicitly or bind Qopli\\SdkLaravel\\Contracts\\ResolvesAccountId.',
            error: 'missing_account_id',
            category: 'CONFIGURATION_ERROR',
            status: 503,
        );
    }

    public static function invalidOAuthReturnPath(): self
    {
        return new self(
            'qopli.oauth.return_path must be a relative path starting with / (no scheme or //).',
            error: 'invalid_return_path',
            category: 'CONFIGURATION_ERROR',
            status: 503,
        );
    }

    public static function webhookLockStoreNotLockable(string $store): self
    {
        return new self(
            "Cache store [{$store}] does not support atomic locks, which Hub webhook "
            .'deduplication requires. Run the framework cache_locks migration for the '
            .'database store, or point qopli.webhook.lock_store at redis/memcached.',
            error: 'webhook_lock_store_not_lockable',
            category: 'CONFIGURATION_ERROR',
            status: 503,
        );
    }

    public static function bookingLockStoreNotLockable(string $store): self
    {
        return new self(
            "Cache store [{$store}] does not support atomic locks, which serializing "
            .'booking attempts requires. Run the framework cache_locks migration for the '
            .'database store, or point qopli.booking.lock_store at redis/memcached.',
            error: 'booking_lock_store_not_lockable',
            category: 'CONFIGURATION_ERROR',
            status: 503,
        );
    }

    public static function bookingLockShorterThanTimeout(int $lockSeconds, int $timeoutSeconds): self
    {
        return new self(
            "qopli.booking.lock_seconds ({$lockSeconds}) must exceed qopli.timeout ({$timeoutSeconds}): "
            .'a lock that expires while the send is still in flight lets a second attempt '
            .'start alongside the first. Leave room for attachment rendering as well.',
            error: 'booking_lock_shorter_than_timeout',
            category: 'CONFIGURATION_ERROR',
            status: 503,
        );
    }

    public static function missingAccountResolver(): self
    {
        return new self(
            'Bind Qopli\\SdkLaravel\\Contracts\\ResolvesAccountId before using Hub integration routes.',
            error: 'missing_account_resolver',
            category: 'CONFIGURATION_ERROR',
            status: 503,
        );
    }

    public static function missingWebhookAccountResolver(): self
    {
        return new self(
            'Bind Qopli\\SdkLaravel\\Contracts\\ResolvesWebhookAccount before receiving Hub webhooks.',
            error: 'missing_webhook_account_resolver',
            category: 'CONFIGURATION_ERROR',
            status: 503,
        );
    }
}
