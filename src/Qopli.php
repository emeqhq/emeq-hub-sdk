<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel;

use Qopli\SdkLaravel\Contracts\ResolvesAccountId;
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

class Qopli
{
    public function __construct(
        private readonly HubConnector $connector,
        private readonly ?ResolvesAccountId $accountIdResolver = null,
    ) {}

    public function connector(): HubConnector
    {
        return $this->connector;
    }

    public function accounts(): Accounts
    {
        return new Accounts($this->connector);
    }

    public function integrations(): Integrations
    {
        return new Integrations($this->connector, $this->accountIdResolver);
    }

    public function oauth(): OAuth
    {
        return new OAuth($this->connector, $this->accountIdResolver);
    }

    public function connectSessions(): ConnectSessions
    {
        return new ConnectSessions($this->connector, $this->accountIdResolver);
    }

    public function connections(): Connections
    {
        return new Connections($this->connector);
    }

    public function accounting(): Accounting
    {
        return new Accounting($this->connector, $this->accountIdResolver);
    }

    public function itheorie(): Itheorie
    {
        return new Itheorie($this->connector);
    }

    public function extraction(): Extraction
    {
        return new Extraction($this->connector, $this->accountIdResolver);
    }

    public function mail(): Mail
    {
        return new Mail($this->connector, $this->accountIdResolver);
    }

    public function identity(): Identity
    {
        return new Identity($this->connector);
    }
}
