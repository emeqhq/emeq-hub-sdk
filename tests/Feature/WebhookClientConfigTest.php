<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Qopli\SdkLaravel\QopliServiceProvider;
use Qopli\SdkLaravel\Webhooks\HubWebhookProfile;
use Qopli\SdkLaravel\Webhooks\ProcessHubWebhookJob;

test('registers hub webhook entry into webhook-client configs on boot', function () {
    $hub = collect(config('webhook-client.configs'))->firstWhere('name', 'qopli');

    expect($hub)->not->toBeNull()
        ->and($hub['webhook_profile'])->toBe(HubWebhookProfile::class)
        ->and($hub['process_webhook_job'])->toBe(ProcessHubWebhookJob::class)
        ->and($hub['name'])->toBe('qopli');
});

test('upserts existing qopli webhook-client entry from qopli.webhook', function () {
    config()->set('qopli.webhook.secret', 'new-secret');
    config()->set('qopli.webhook.name', 'qopli');
    config()->set('qopli.webhook.profile', HubWebhookProfile::class);
    config()->set('qopli.webhook.job', ProcessHubWebhookJob::class);
    config()->set('webhook-client.configs', [
        [
            'name' => 'other',
            'signing_secret' => 'keep-me',
        ],
        [
            'name' => 'qopli',
            'signing_secret' => 'stale',
            'webhook_profile' => HubWebhookProfile::class,
            'process_webhook_job' => ProcessHubWebhookJob::class,
        ],
    ]);

    $provider = new QopliServiceProvider($this->app);
    $method = new ReflectionMethod($provider, 'registerHubWebhookClientConfig');
    $method->invoke($provider);

    $configs = config('webhook-client.configs');
    $hub = collect($configs)->firstWhere('name', 'qopli');
    $other = collect($configs)->firstWhere('name', 'other');

    expect($configs)->toHaveCount(2)
        ->and($hub['signing_secret'])->toBe('new-secret')
        ->and($other['signing_secret'])->toBe('keep-me');
});

test('drops the placeholder entry Spatie merges in by default without logging', function () {
    Log::spy();

    config()->set('webhook-client.configs', [
        [
            'name' => 'default',
            'signing_secret' => null,
            'process_webhook_job' => '',
        ],
    ]);

    $provider = new QopliServiceProvider($this->app);
    $method = new ReflectionMethod($provider, 'registerHubWebhookClientConfig');
    $method->invoke($provider);

    $configs = config('webhook-client.configs');

    expect(collect($configs)->firstWhere('name', 'default'))->toBeNull()
        ->and(collect($configs)->firstWhere('name', 'qopli'))->not->toBeNull();

    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('info');
});

test('logs a warning when an unrelated config is unprocessable', function () {
    Log::spy();

    config()->set('webhook-client.configs', [
        [
            'name' => 'mollie',
            'process_webhook_job' => '',
        ],
    ]);

    $provider = new QopliServiceProvider($this->app);
    $method = new ReflectionMethod($provider, 'registerHubWebhookClientConfig');
    $method->invoke($provider);

    $configs = config('webhook-client.configs');

    expect(collect($configs)->firstWhere('name', 'mollie'))->toBeNull();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'qopli.webhook.dropped_unprocessable_config'
            && $context['names'] === ['mollie'])
        ->once();
});

test('keeps every entry that already names a job', function () {
    config()->set('webhook-client.configs', [
        [
            'name' => 'stripe',
            'process_webhook_job' => 'App\Jobs\ProcessStripeWebhookJob',
        ],
    ]);

    $provider = new QopliServiceProvider($this->app);
    $method = new ReflectionMethod($provider, 'registerHubWebhookClientConfig');
    $method->invoke($provider);

    $configs = config('webhook-client.configs');

    expect(collect($configs)->firstWhere('name', 'stripe'))->not->toBeNull();
});
