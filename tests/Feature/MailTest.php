<?php

declare(strict_types=1);

use Qopli\SdkLaravel\Exceptions\AuthorizationException;
use Qopli\SdkLaravel\Exceptions\HubException;
use Qopli\SdkLaravel\Exceptions\ServerException;
use Qopli\SdkLaravel\Exceptions\ValidationException;
use Qopli\SdkLaravel\Http\HubConnector;
use Qopli\SdkLaravel\Http\Request\Mail\SendMailRequest;
use Qopli\SdkLaravel\Qopli;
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
        app(Qopli::class)->mail()->send(mailMessage(), 'message-42', 'tenant-1');
    } catch (HubException $e) {
        return $e;
    }

    throw new RuntimeException('send did not throw');
}

it('sends a mail with the account and idempotency key and returns the accepted send', function (): void {
    $accepted = ['status' => 'accepted', 'request_id' => '01MA47W8NB9CHC6VFN78ZTKMXW', 'provider' => 'microsoft'];
    $mock = new MockClient([SendMailRequest::class => MockResponse::make($accepted, 202)]);

    app(HubConnector::class)->withMockClient($mock);

    expect(app(Qopli::class)->mail()->send(mailMessage(), 'message-42', 'tenant-1'))->toBe($accepted);

    $mock->assertSent(function (SendMailRequest $request): bool {
        return $request->getMethod()->value === 'POST'
            && $request->resolveEndpoint() === '/mail/send'
            && $request->headers()->get('X-Account-Id') === 'tenant-1'
            && $request->headers()->get('Idempotency-Key') === 'message-42'
            && $request->body()->all() === mailMessage();
    });
});

it('passes a chosen provider through in the body', function (): void {
    $mock = new MockClient([
        SendMailRequest::class => MockResponse::make(['status' => 'accepted', 'request_id' => '01MA47W8NB9CHC6VFN78ZTKMXW', 'provider' => 'microsoft'], 202),
    ]);

    app(HubConnector::class)->withMockClient($mock);

    app(Qopli::class)->mail()->send(['provider' => 'microsoft', ...mailMessage()], 'message-42', 'tenant-1');

    $mock->assertSent(fn (SendMailRequest $request): bool => $request->body()->all()['provider'] === 'microsoft');
});

it('surfaces an account with more than one mail connection as ambiguous', function (): void {
    $e = failedSend(MockResponse::make([
        'error' => 'ambiguous_mail_provider',
        'message' => 'Dit Account heeft meerdere mailkoppelingen.',
        'providers' => ['microsoft', 'google'],
    ], 409));

    expect($e::class)->toBe(HubException::class)
        ->and($e->error)->toBe('ambiguous_mail_provider')
        ->and($e->status)->toBe(409);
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
