<?php

declare(strict_types=1);

use Emeq\HubSdk\Exceptions\AuthorizationException;
use Emeq\HubSdk\Exceptions\HubException;
use Emeq\HubSdk\Exceptions\ServerException;
use Emeq\HubSdk\Exceptions\ValidationException;
use Emeq\HubSdk\Http\HubConnector;
use Emeq\HubSdk\Http\Request\Microsoft\SendMailRequest;
use Emeq\HubSdk\Hub;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

afterEach(function (): void {
    MockClient::destroyGlobal();
});

/** @return array<string, mixed> */
function mailMessage(): array
{
    return [
        'to' => ['ouder@example.com'],
        'subject' => 'Rooster week 52',
        'body' => ['content_type' => 'html', 'content' => '<p>Hoi</p>'],
        'from' => 'info@school.nl',
        'save_to_sent_items' => true,
        'attachments' => [['name' => 'rooster.pdf', 'content_type' => 'application/pdf', 'content' => 'JVBERi0xLjcK']],
    ];
}

function failedSend(MockResponse $response): HubException
{
    app(HubConnector::class)->withMockClient(new MockClient([SendMailRequest::class => $response]));

    try {
        app(Hub::class)->microsoft()->sendMail(mailMessage(), 'message-42', 'tenant-1');
    } catch (HubException $e) {
        return $e;
    }

    throw new RuntimeException('sendMail did not throw');
}

it('sends a mail with the account and idempotency key and returns the request id', function (): void {
    $mock = new MockClient([
        SendMailRequest::class => MockResponse::make(['status' => 'accepted', 'request_id' => '01MA47W8NB9CHC6VFN78ZTKMXW'], 202),
    ]);

    app(HubConnector::class)->withMockClient($mock);

    expect(app(Hub::class)->microsoft()->sendMail(mailMessage(), 'message-42', 'tenant-1'))
        ->toBe('01MA47W8NB9CHC6VFN78ZTKMXW');

    $mock->assertSent(function (SendMailRequest $request): bool {
        return $request->getMethod()->value === 'POST'
            && $request->resolveEndpoint() === '/microsoft/mail/send'
            && $request->headers()->get('X-Account-Id') === 'tenant-1'
            && $request->headers()->get('Idempotency-Key') === 'message-42'
            && $request->body()->all() === mailMessage();
    });
});

it('tells a mailbox without exchange apart from a denied send-as', function (): void {
    $noMailbox = failedSend(MockResponse::make([
        'error' => 'mailbox_not_enabled',
        'message' => 'Het gekoppelde Microsoft-account heeft geen Exchange Online-postvak.',
        'upstream_status' => 404,
        'upstream_detail' => 'MailboxNotEnabledForRESTAPI',
        'category' => 'VALIDATION_ERROR',
        'retryable' => false,
        'request_id' => '01MA47W8NB9CHC6VFN78ZTKMXX',
    ], 422));

    $denied = failedSend(MockResponse::make([
        'error' => 'send_as_denied',
        'message' => 'Het gekoppelde account heeft geen Send As- of Send on behalf-recht op het afzenderpostvak.',
        'upstream_status' => 403,
        'category' => 'AUTHORIZATION_ERROR',
        'retryable' => false,
        'request_id' => '01MA47W8NB9CHC6VFN78ZTKMXY',
    ], 403));

    expect($noMailbox)->toBeInstanceOf(ValidationException::class)
        ->and($noMailbox->error)->toBe('mailbox_not_enabled')
        ->and($noMailbox->status)->toBe(422)
        ->and($denied)->toBeInstanceOf(AuthorizationException::class)
        ->and($denied->error)->toBe('send_as_denied')
        ->and($denied->status)->toBe(403);
});

it('surfaces attachments over the size limit with their error code', function (): void {
    $e = failedSend(MockResponse::make([
        'error' => 'attachment_too_large',
        'message' => 'De bijlagen zijn samen groter dan 3 MB (base64).',
        'category' => 'VALIDATION_ERROR',
        'retryable' => false,
        'request_id' => '01MA47W8NB9CHC6VFN78ZTKMXZ',
    ], 413));

    expect($e)->toBeInstanceOf(ValidationException::class)
        ->and($e->error)->toBe('attachment_too_large')
        ->and($e->status)->toBe(413);
});

it('surfaces a disabled provider as a server error', function (): void {
    $e = failedSend(MockResponse::make([
        'error' => 'provider_disabled',
        'provider' => 'microsoft',
        'category' => 'PROVIDER_UNAVAILABLE',
        'retryable' => true,
        'request_id' => '01MA47W8NB9CHC6VFN78ZTKMY0',
    ], 503));

    expect($e)->toBeInstanceOf(ServerException::class)
        ->and($e->error)->toBe('provider_disabled')
        ->and($e->status)->toBe(503);
});
