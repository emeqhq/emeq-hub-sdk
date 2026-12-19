<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Facades;

use Illuminate\Support\Facades\Facade;
use Qopli\SdkLaravel\Http\HubConnector;
use Qopli\SdkLaravel\Resources\Accounting;
use Qopli\SdkLaravel\Resources\Accounts;
use Qopli\SdkLaravel\Resources\Connections;
use Qopli\SdkLaravel\Resources\ConnectSessions;
use Qopli\SdkLaravel\Resources\Extraction;
use Qopli\SdkLaravel\Resources\Identity;
use Qopli\SdkLaravel\Resources\Integrations;
use Qopli\SdkLaravel\Resources\Itheorie;
use Qopli\SdkLaravel\Resources\Mail;
use Qopli\SdkLaravel\Resources\OAuth;

/**
 * @method static HubConnector connector()
 * @method static Accounts accounts()
 * @method static Integrations integrations()
 * @method static OAuth oauth()
 * @method static ConnectSessions connectSessions()
 * @method static Connections connections()
 * @method static Accounting accounting()
 * @method static Itheorie itheorie()
 * @method static Extraction extraction()
 * @method static Mail mail()
 * @method static Identity identity()
 */
class Qopli extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Qopli\SdkLaravel\Qopli::class;
    }
}
