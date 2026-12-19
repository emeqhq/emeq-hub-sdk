<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Qopli\SdkLaravel\Http\Controllers\IntegrationController;
use Qopli\SdkLaravel\Support\HubRouteMiddleware;

$prefix = trim((string) config('qopli.routes.prefix', 'api'), '/');
$middleware = HubRouteMiddleware::validated();

Route::middleware($middleware)
    ->prefix($prefix)
    ->group(function (): void {
        Route::get('/integrations', [IntegrationController::class, 'index'])
            ->name('qopli.integrations.index');
        Route::post('/integrations/connect-session', [IntegrationController::class, 'connectSession'])
            ->name('qopli.integrations.connect-session');
    });
