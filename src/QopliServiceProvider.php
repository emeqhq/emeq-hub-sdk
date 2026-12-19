<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Qopli\SdkLaravel\Booking\AccountingChangeRecorder;
use Qopli\SdkLaravel\Console\QopliDoctorCommand;
use Qopli\SdkLaravel\Contracts\ResolvesAccountId;
use Qopli\SdkLaravel\Events\HubWebhookReceived;
use Qopli\SdkLaravel\Http\HubConnector;
use Qopli\SdkLaravel\Support\HubRouteMiddleware;
use Qopli\SdkLaravel\Webhooks\HubWebhookProfile;
use Qopli\SdkLaravel\Webhooks\ProcessHubWebhookJob;
use Qopli\SdkLaravel\Webhooks\SpatieWebhookClientConfig;
use Spatie\LaravelPackageTools\Commands\InstallCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class QopliServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('qopli')
            ->hasConfigFile('qopli')
            ->hasTranslations()
            ->hasMigration('create_webhook_calls_table')
            ->hasMigration('create_hub_documents_table')
            ->hasMigration('add_trace_to_hub_documents_table')
            ->hasCommand(QopliDoctorCommand::class)
            ->hasInstallCommand(function (InstallCommand $command): void {
                $command
                    ->publishConfigFile()
                    ->publishMigrations()
                    ->endWith(function (InstallCommand $command): void {
                        $command->info('Next steps:');
                        $command->line('1. Set QOPLI_* in .env (BASE, PAT, WEBHOOK_SECRET, …)');
                        $command->line('2. Bind ResolvesAccountId (accountId + displayName)');
                        $command->line('3. Bind ResolvesWebhookAccount for inbound Hub webhooks');
                        $command->line('4. Route::webhooks(\'webhooks/qopli\', \'qopli\') + CSRF except');
                        $command->line('5. Migrate webhook_calls on the webhook DB (tenant DB if multi-DB)');
                        $command->line('6. Booking documents? Migrate hub_documents on the DB that holds them');
                        $command->line('   and set qopli.booking.connection when that is not your default');
                        $command->line('7. Listen for HubConnectionRevoked / HubWebhookReceived / HubWebhookIgnored');
                        $command->line('8. Multi-DB: set qopli.webhook.job (+ profile) in config/qopli.php');
                    });
            });
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(HubConnector::class, static fn (): HubConnector => new HubConnector);

        $this->app->singleton(Qopli::class, function ($app): Qopli {
            return new Qopli(
                connector: $app->make(HubConnector::class),
                accountIdResolver: $app->bound(ResolvesAccountId::class)
                    ? $app->make(ResolvesAccountId::class)
                    : null,
            );
        });
    }

    public function packageBooted(): void
    {
        $this->registerHubWebhookClientConfig();
        $this->registerAccountingChangeRecorder();

        if (! (bool) config('qopli.routes.enabled', false)) {
            return;
        }

        HubRouteMiddleware::validated();

        $this->loadRoutesFrom(__DIR__.'/../routes/qopli.php');
    }

    private function registerAccountingChangeRecorder(): void
    {
        /** @var Repository $config */
        $config = $this->app->make('config');

        if (! $config->boolean('qopli.booking.record_accounting_changes', true)) {
            return;
        }

        $echoWindow = $config->integer('qopli.booking.echo_window_seconds', 300);

        $this->app->bind(
            AccountingChangeRecorder::class,
            static fn (): AccountingChangeRecorder => new AccountingChangeRecorder($echoWindow),
        );

        Event::listen(HubWebhookReceived::class, [AccountingChangeRecorder::class, 'handle']);
    }

    private function registerHubWebhookClientConfig(): void
    {
        /** @var Repository $config */
        $config = $this->app->make('config');

        $name = $config->string('qopli.webhook.name', 'qopli');
        $entry = SpatieWebhookClientConfig::make(
            signingSecret: $config->string('qopli.webhook.secret', ''),
            profileClass: $config->string('qopli.webhook.profile', HubWebhookProfile::class),
            jobClass: $config->string('qopli.webhook.job', ProcessHubWebhookJob::class),
            name: $name,
        );

        /** @var list<array<string, mixed>> $configs */
        $configs = array_values($config->array('webhook-client.configs', []));
        $replaced = false;

        foreach ($configs as $index => $existing) {
            if (($existing['name'] ?? null) === $name) {
                $configs[$index] = $entry;
                $replaced = true;
                break;
            }
        }

        if (! $replaced) {
            $configs[] = $entry;
        }

        $config->set('webhook-client.configs', $this->withoutUnprocessableEntries($configs));
    }

    /**
     * @param  list<array<string, mixed>>  $configs
     * @return list<array<string, mixed>>
     */
    private function withoutUnprocessableEntries(array $configs): array
    {
        $dropped = [];

        $kept = array_values(array_filter($configs, function (array $entry) use (&$dropped): bool {
            if (($entry['process_webhook_job'] ?? null) !== '') {
                return true;
            }

            $name = is_string($entry['name'] ?? null) ? $entry['name'] : 'unnamed';

            if ($name !== 'default') {
                $dropped[] = $name;
            }

            return false;
        }));

        if ($dropped !== []) {
            Log::warning('qopli.webhook.dropped_unprocessable_config', ['names' => $dropped]);
        }

        return $kept;
    }
}
