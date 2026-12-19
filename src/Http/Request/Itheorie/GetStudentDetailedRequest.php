<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Http\Request\Itheorie;

use Saloon\Enums\Method;
use Saloon\Http\Request;

class GetStudentDetailedRequest extends Request
{
    protected Method $method = Method::GET;

    public function __construct(
        private readonly string $accessCode,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/itheorie/students/'.rawurlencode($this->accessCode).'/detailed';
    }
}
