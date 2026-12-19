<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Tests;

class RoutesEnabledTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('qopli.routes.enabled', true);
        $app['config']->set('qopli.routes.prefix', 'api');
        $app['config']->set('qopli.routes.middleware', ['api']);
        $app['config']->set('qopli.routes.allow_unauthenticated', true);
        $app['config']->set('qopli.oauth.return_path', '/integrations/oauth-callback');
    }
}
