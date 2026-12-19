<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Booking\Contracts;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Qopli\SdkLaravel\Backlog\Contracts\ProvidesBacklogSources;
use Qopli\SdkLaravel\Booking\BookableDocument;
use Qopli\SdkLaravel\Exceptions\DocumentNotAuthorized;
use Qopli\SdkLaravel\Exceptions\DocumentNotBookable;

interface ResolvesBookableDocument
{
    /**
     * @param  string  $module  one of the names {@see ProvidesBacklogSources::modules()} declares
     * @param  string  $id  however this consumer addresses the document — commonly its uuid
     *
     * @throws ModelNotFoundException no document with that id exists
     * @throws DocumentNotAuthorized this user may not book it
     * @throws DocumentNotBookable it can never be sent as it stands
     */
    public function resolve(string $module, string $id): BookableDocument;
}
