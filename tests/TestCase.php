<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Qopli\SdkLaravel\QopliServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            QopliServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('qopli.base_url', 'https://hub.example.test');
        $app['config']->set('qopli.pat', 'test-pat-token');
        $app['config']->set('qopli.timeout', 10);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('qopli.routes.enabled', false);
    }
}
