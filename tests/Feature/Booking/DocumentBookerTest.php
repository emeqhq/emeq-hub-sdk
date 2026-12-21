<?php

declare(strict_types=1);

use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Qopli\SdkLaravel\Booking\AccountingChangeRecorder;
use Qopli\SdkLaravel\Booking\BookingMessages;
use Qopli\SdkLaravel\Booking\BookingOutcome;
use Qopli\SdkLaravel\Booking\DocumentBooker;
use Qopli\SdkLaravel\Booking\HubDocument;
use Qopli\SdkLaravel\Contracts\ResolvesAccountId;
use Qopli\SdkLaravel\Exceptions\BookingAlreadyInProgress;
use Qopli\SdkLaravel\Exceptions\BookingTemporarilyUnavailable;
use Qopli\SdkLaravel\Exceptions\MissingConfigurationException;
use Qopli\SdkLaravel\Http\HubConnector;
use Qopli\SdkLaravel\Http\Request\Accounting\CreateDocumentRequest;
use Qopli\SdkLaravel\Qopli;
use Qopli\SdkLaravel\Testing\HubMock;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

function canonicalDocument(array $overrides = []): array
{
    return array_merge([
        'type' => 'sales_invoice',
        'external_id' => 'inv-1',
        'number' => '2026-001',
        'currency' => 'EUR',
        'issue_date' => '2026-08-16',
        'party' => ['role' => 'debtor', 'kind' => 'company', 'name' => 'Acme', 'external_id' => 'company-5'],
        'lines' => [['description' => 'Werk', 'amount' => 100.0, 'tax_rate' => 21.0]],
    ], $overrides);
}

function mockHub(MockResponse $response): MockClient
{
    $mock = new MockClient([CreateDocumentRequest::class => $response]);

    app(HubConnector::class)->withMockClient($mock);

    return $mock;
}

function booker(): DocumentBooker
{
    return app(DocumentBooker::class);
}

function hubError(string $error, int $status = 422, string $category = 'VALIDATION_ERROR', array $headers = [], ?bool $retryable = null): MockResponse
{
    return MockResponse::make(array_filter([
        'error' => $error,
        'message' => "Hub says {$error}.",
        'category' => $category,
        'retryable' => $retryable,
        'request_id' => '01JZZ0000000000000000000RQ',
    ], static fn (mixed $value): bool => $value !== null), $status, $headers);
}

afterEach(function (): void {
    MockClient::destroyGlobal();
    HubDocument::flushEventListeners();
    HubDocument::preventAccessingMissingAttributes(false);
});

it('records what the bookkeeping answered', function (): void {
    $mock = mockHub(HubMock::createDocument());

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($record->external_ref)->toBe('55555555-5555-4555-8555-555555555555')
        ->and($record->external_number)->toBe('26800003')
        ->and($record->booked_at)->not->toBeNull()
        ->and($record->account_id)->toBe('tenant-1')
        ->and($record->type)->toBe('sales_invoice')
        ->and($record->party_external_id)->toBe('company-5');

    $mock->assertSent(function (CreateDocumentRequest $request): bool {
        return $request->headers()->get('Idempotency-Key') === 'inv-1';
    });
});

it('will not resend a document that is already in the bookkeeping', function (): void {
    HubDocument::query()->create([
        'account_id' => 'tenant-1',
        'type' => 'sales_invoice',
        'external_id' => 'inv-1',
        'status' => HubDocument::STATUS_POSTED,
    ]);

    $mock = mockHub(HubMock::createDocument());

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_POSTED);
    $mock->assertNothingSent();
});

it('records a refusal as rejected, not as failed', function (): void {
    mockHub(hubError('upstream_rejected'));

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_REJECTED)
        ->and($record->error)->toBe('upstream_rejected')
        ->and($record->error_message)->toBe('Hub says upstream_rejected.');
});

it('rejects a document Hub cannot map, without reporting it as a bug', function (array $retryable): void {
    Exceptions::fake();

    mockHub(MockResponse::make([
        'status' => 'failed',
        'external_id' => 'inv-1',
        'error' => 'mapping_failed',
        'message' => 'No ledger mapping for category "werk".',
        ...$retryable,
    ], 422));

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_REJECTED)
        ->and($record->error)->toBe('mapping_failed')
        ->and(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_REJECTED);

    Exceptions::assertNothingReported();
})->with([
    'no retryable' => [[]],
    'retryable false' => [['retryable' => false]],
]);

it('records an unexpected Hub error as failed', function (): void {
    mockHub(hubError('unexpected_error'));

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_FAILED)
        ->and($record->error)->toBe('unexpected_error');
});

it('leaves no row when Hub is still working on the same key', function (): void {
    mockHub(hubError('idempotency_request_in_progress', 409, 'CONFLICT'));

    expect(fn () => booker()->book(canonicalDocument()))
        ->toThrow(BookingAlreadyInProgress::class);

    expect(HubDocument::query()->count())->toBe(0);
});

it('records a rate limit or a disabled provider instead of losing the attempt', function (int $status, string $error, string $category): void {
    mockHub(hubError($error, $status, $category, ['Retry-After' => '17']));

    expect(fn () => booker()->book(canonicalDocument()))
        ->toThrow(fn (BookingTemporarilyUnavailable $e) => expect($e->retryAfter)->toBe(17));

    $record = HubDocument::query()->sole();

    expect($record->status)->toBe(HubDocument::STATUS_UNAVAILABLE)
        ->and($record->error)->toBe($error)
        ->and($record->booked_at)->toBeNull();
})->with([
    'rate limit' => [429, 'upstream_rate_limited', 'RATE_LIMIT'],
    'rate limit, other category' => [429, 'upstream_rate_limited', 'AUTHENTICATION_ERROR'],
    'provider disabled' => [503, 'provider_disabled', 'SERVER_ERROR'],
    'provider disabled, other category' => [503, 'provider_disabled', 'AUTHORIZATION_ERROR'],
]);

it('records a conflicted itheorie purchase as rejected, not as unavailable', function (): void {
    mockHub(hubError('purchase_in_flight', 409, 'CONFLICT', retryable: false));

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_REJECTED)
        ->and($record->error)->toBe('purchase_in_flight')
        ->and($record->booked_at)->toBeNull();

    expect(HubDocument::query()->where('status', HubDocument::STATUS_UNAVAILABLE)->count())->toBe(0);
});

it('records an interrupted send as unknown rather than losing the attempt', function (): void {
    mockHub(MockResponse::make()->throw(new RuntimeException('cURL error 28: Operation timed out')));

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and($record->error)->toBe('connection_interrupted')
        ->and($record->booked_at)->toBeNull();
});

it('sends nothing when the attachment cannot be produced', function (): void {
    $mock = mockHub(HubMock::createDocument());

    $record = booker()->book(
        canonicalDocument(),
        attachments: fn () => throw new RuntimeException('template missing'),
    );

    expect($record->status)->toBe(HubDocument::STATUS_FAILED)
        ->and($record->error)->toBe('attachment_render_failed')
        ->and($record->error_message)->toBe('template missing');

    $mock->assertNothingSent();
});

it('carries rendered attachments and drops an empty set', function (): void {
    $attachment = ['filename' => 'f.pdf', 'mime_type' => 'application/pdf', 'content' => 'Zm9v'];

    $mock = mockHub(HubMock::createDocument());
    booker()->book(canonicalDocument(), attachments: fn () => [$attachment]);

    $mock->assertSent(function (CreateDocumentRequest $request) use ($attachment): bool {
        return $request->body()->all()['attachments'] === [$attachment];
    });

    MockClient::destroyGlobal();

    $empty = mockHub(HubMock::createDocument());
    booker()->book(canonicalDocument(['external_id' => 'inv-2']), attachments: fn () => []);

    $empty->assertSent(function (CreateDocumentRequest $request): bool {
        return ! array_key_exists('attachments', $request->body()->all());
    });
});

it('keeps sending the relation key the first attempt used', function (): void {
    HubDocument::query()->create([
        'account_id' => 'tenant-1',
        'type' => 'sales_invoice',
        'external_id' => 'inv-1',
        'status' => HubDocument::STATUS_FAILED,
        'party_external_id' => 'company-5',
    ]);

    $mock = mockHub(HubMock::createDocument());

    booker()->book(canonicalDocument(['party' => ['role' => 'debtor', 'kind' => 'company', 'name' => 'Acme', 'external_id' => 'customer-9']]));

    $mock->assertSent(function (CreateDocumentRequest $request): bool {
        return $request->body()->all()['party']['external_id'] === 'company-5';
    });
});

it('sends the party as given — kind and external_id are the caller\'s to set', function (): void {
    $mock = mockHub(HubMock::createDocument());

    booker()->book(canonicalDocument());

    $mock->assertSent(function (CreateDocumentRequest $request): bool {
        $party = $request->body()->all()['party'];

        return $party['kind'] === 'company' && $party['external_id'] === 'company-5';
    });
});

it('never sends create_if_missing — the Hub decides whether to create the relation', function (): void {
    $mock = mockHub(HubMock::createDocument());

    booker()->book(canonicalDocument());

    $mock->assertSent(function (CreateDocumentRequest $request): bool {
        return ! array_key_exists('create_if_missing', $request->body()->all()['party']);
    });
});

it('carries what Hub reported about the relation on the posted record', function (): void {
    mockHub(HubMock::createDocumentWithWarnings());

    $record = booker()->book(canonicalDocument());

    expect($record->warnings)->toBe([
        [
            'code' => 'relation.matched_by_name',
            'message' => "Relatie 'Fixture Capture B.V.' is herkend op naam in plaats van KvK- of btw-nummer.",
            'context' => [
                'relation_id' => '77777777-7777-4777-8777-777777777777',
                'matched_name' => 'Fixture Capture B.V.',
            ],
        ],
    ]);
});

it('reports no warnings when Hub sends none', function (): void {
    mockHub(HubMock::createDocument());

    $record = booker()->book(canonicalDocument());

    expect($record->warnings)->toBe([]);
});

it('refuses to queue behind a booking that is already running', function (): void {
    mockHub(HubMock::createDocument());

    $held = Cache::lock('hub-document-booking:tenant-1:inv-1', 40);
    $held->get();

    expect(fn () => booker()->book(canonicalDocument()))
        ->toThrow(BookingAlreadyInProgress::class);

    expect(HubDocument::query()->count())->toBe(0);

    $held->release();
});

it('refuses a document with no external id, which is also its idempotency key', function (): void {
    mockHub(HubMock::createDocument());

    expect(fn () => booker()->book(canonicalDocument(['external_id' => ''])))
        ->toThrow(InvalidArgumentException::class);
});

it('treats both of Hub\'s "already running" answers as undecided', function (string $error): void {
    mockHub(hubError($error, 409, 'CONFLICT'));

    expect(fn () => booker()->book(canonicalDocument()))
        ->toThrow(BookingAlreadyInProgress::class);

    expect(HubDocument::query()->count())->toBe(0);
})->with(['idempotency_request_in_progress', 'document_sync_in_progress']);

it('carries the wait Hub asked for, so a retry does not have to guess', function (): void {
    mockHub(hubError('upstream_unavailable', 429, 'RATE_LIMIT', ['Retry-After' => '17']));

    try {
        booker()->book(canonicalDocument());
    } catch (BookingTemporarilyUnavailable $e) {
        expect($e->retryAfter)->toBe(17);

        return;
    }

    $this->fail('Expected a BookingTemporarilyUnavailable.');
});

it('reads a Retry-After Hub sent as an HTTP date', function (): void {
    Carbon::setTestNow('2026-10-21T07:27:00+00:00');

    mockHub(hubError('upstream_unavailable', 429, 'RATE_LIMIT', ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT']));

    try {
        booker()->book(canonicalDocument());
    } catch (BookingTemporarilyUnavailable $e) {
        expect($e->retryAfter)->toBe(60);

        return;
    }

    $this->fail('Expected a BookingTemporarilyUnavailable.');
});

it('floors an HTTP date Retry-After that already passed', function (): void {
    Carbon::setTestNow('2026-10-21T09:00:00+00:00');

    mockHub(hubError('upstream_unavailable', 429, 'RATE_LIMIT', ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT']));

    try {
        booker()->book(canonicalDocument());
    } catch (BookingTemporarilyUnavailable $e) {
        expect($e->retryAfter)->toBe(0);

        return;
    }

    $this->fail('Expected a BookingTemporarilyUnavailable.');
});

it('ignores a Retry-After it cannot read at all', function (): void {
    mockHub(hubError('upstream_unavailable', 429, 'RATE_LIMIT', ['Retry-After' => 'zo snel mogelijk']));

    try {
        booker()->book(canonicalDocument());
    } catch (BookingTemporarilyUnavailable $e) {
        expect($e->retryAfter)->toBeNull();

        return;
    }

    $this->fail('Expected a BookingTemporarilyUnavailable.');
});

it('offers an interrupted document again and settles it on Hub\'s replay', function (): void {
    HubDocument::query()->create([
        'account_id' => 'tenant-1',
        'type' => 'sales_invoice',
        'external_id' => 'inv-1',
        'status' => HubDocument::STATUS_UNKNOWN,
        'error' => 'connection_interrupted',
    ]);

    mockHub(HubMock::createDocument());

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($record->error)->toBeNull()
        ->and(HubDocument::query()->count())->toBe(1);
});

it('keeps the posted answer when a second attempt lost the race to the ledger', function (): void {
    $mock = new MockClient([
        CreateDocumentRequest::class => function () {
            HubDocument::query()->create([
                'account_id' => 'tenant-1',
                'type' => 'sales_invoice',
                'external_id' => 'inv-1',
                'status' => HubDocument::STATUS_FAILED,
                'error' => 'mapping_failed',
            ]);

            return HubMock::createDocument();
        },
    ]);

    app(HubConnector::class)->withMockClient($mock);

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($record->external_ref)->toBe('55555555-5555-4555-8555-555555555555')
        ->and($record->error)->toBeNull()
        ->and(HubDocument::query()->count())->toBe(1);
});

it('does not demote a document the winner already booked', function (): void {
    $mock = new MockClient([
        CreateDocumentRequest::class => function () {
            HubDocument::query()->create([
                'account_id' => 'tenant-1',
                'type' => 'sales_invoice',
                'external_id' => 'inv-1',
                'status' => HubDocument::STATUS_POSTED,
                'external_ref' => 'winner-ref',
            ]);

            return hubError('mapping_failed');
        },
    ]);

    app(HubConnector::class)->withMockClient($mock);

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($record->external_ref)->toBe('winner-ref')
        ->and(HubDocument::query()->count())->toBe(1);
});

it('refuses a lock that would expire while the send is still in flight', function (): void {
    config()->set('qopli.timeout', 30);
    config()->set('qopli.booking.lock_seconds', 30);

    mockHub(HubMock::createDocument());

    expect(fn () => booker()->book(canonicalDocument()))
        ->toThrow(MissingConfigurationException::class);

    expect(HubDocument::query()->count())->toBe(0);
});

it('records which Hub request decided a failure', function (): void {
    mockHub(hubError('unexpected_error'));

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_FAILED)
        ->and($record->request_id)->toBe('01JZZ0000000000000000000RQ')
        ->and($record->category)->toBe('VALIDATION_ERROR');
});

it('clears the trace once the document is booked', function (): void {
    mockHub(hubError('mapping_failed'));
    booker()->book(canonicalDocument());

    mockHub(HubMock::createDocument());
    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($record->request_id)->toBeNull()
        ->and($record->category)->toBeNull();
});

it('leaves no trace on a failure Hub never answered', function (): void {
    mockHub(hubError('mapping_failed'));
    booker()->book(canonicalDocument());

    mockHub(HubMock::createDocument());

    $record = booker()->book(canonicalDocument(), fn () => throw new RuntimeException('pdf stuk'));

    expect($record->error)->toBe('attachment_render_failed')
        ->and($record->request_id)->toBeNull()
        ->and($record->category)->toBeNull();
});

it('waits when Hub says the answer is retryable, even for a code it has never seen', function (): void {
    mockHub(hubError('some_new_lock', 409, 'CONFLICT', retryable: true));

    expect(fn () => booker()->book(canonicalDocument()))
        ->toThrow(BookingAlreadyInProgress::class);

    expect(HubDocument::query()->count())->toBe(0);
});

it('reads rejection off the category once Hub has an opinion', function (): void {
    mockHub(hubError('some_new_refusal', 422, 'PROVIDER_ERROR', retryable: false));

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_REJECTED)
        ->and($record->error)->toBe('some_new_refusal');
});

it('keeps a fixable failure out of the rejected column', function (): void {
    mockHub(hubError('unexpected_error', 422, 'REFERENCE_MAPPING_MISSING', retryable: false));

    expect(booker()->book(canonicalDocument())->status)->toBe(HubDocument::STATUS_FAILED);
});

it('falls back to its own code list against a Hub that sends no opinion', function (): void {
    mockHub(hubError('upstream_rejected'));

    expect(booker()->book(canonicalDocument())->status)->toBe(HubDocument::STATUS_REJECTED);
});

it('books on against a ledger without the trace columns', function (): void {
    Schema::table((new HubDocument)->getTable(), function (Blueprint $table): void {
        $table->dropColumn(HubDocument::TRACE_COLUMNS);
    });
    HubDocument::forgetTraceSupport();

    mockHub(hubError('unexpected_error'));

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_FAILED)
        ->and($record->error)->toBe('unexpected_error');
});

it('always leaves a message on the row, so Hub keeps the last word', function (): void {
    mockHub(MockResponse::make(['error' => 'mapping_failed', 'category' => 'REFERENCE_MAPPING_MISSING'], 422));

    $record = booker()->book(canonicalDocument());

    expect($record->error_message)->toBe('mapping_failed')
        ->and($record->error_message)->not->toBe('');
});

function deletedInAccounting(array $overrides = []): HubDocument
{
    return HubDocument::query()->create(array_merge([
        'account_id' => 'tenant-1',
        'type' => 'sales_invoice',
        'external_id' => 'inv-1',
        'status' => HubDocument::STATUS_POSTED,
        'external_ref' => '11111111-1111-4111-8111-111111111111',
        'external_number' => '26800001',
        'booked_at' => Carbon::parse('2026-08-18 09:00:00'),
        'accounting_changed_at' => Carbon::parse('2026-08-18 14:00:00'),
        'accounting_change_action' => 'deleted',
        'accounting_change_event_id' => 'evt-del-1',
    ], $overrides));
}

it('sends a document the bookkeeping threw away again', function (): void {
    deletedInAccounting();

    $mock = mockHub(HubMock::createDocument());

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($record->external_ref)->toBe('55555555-5555-4555-8555-555555555555')
        ->and($record->external_number)->toBe('26800003');

    $mock->assertSent(CreateDocumentRequest::class);
});

it('gives the second send a key of its own, so Hub cannot replay the first answer', function (): void {
    deletedInAccounting();

    $mock = mockHub(HubMock::createDocument());

    booker()->book(canonicalDocument());

    $mock->assertSent(function (CreateDocumentRequest $request): bool {
        return $request->headers()->get('Idempotency-Key') === 'inv-1:evt-del-1';
    });
});

it('holds the same key across a retry of one re-send', function (): void {
    deletedInAccounting(['accounting_change_event_id' => null]);

    $first = mockHub(hubError('mapping_failed'));
    booker()->book(canonicalDocument());
    $key = $first->getLastRequest()->headers()->get('Idempotency-Key');

    $second = mockHub(hubError('mapping_failed'));
    booker()->book(canonicalDocument());

    expect($second->getLastRequest()->headers()->get('Idempotency-Key'))->toBe($key)
        ->and($key)->not->toBe('inv-1');
});

it('forgets what the bookkeeping did once the document is booked again', function (): void {
    deletedInAccounting();

    mockHub(HubMock::createDocument());

    $record = booker()->book(canonicalDocument());

    expect($record->refresh()->accounting_changed_at)->toBeNull()
        ->and($record->accounting_change_action)->toBeNull()
        ->and($record->accounting_change_event_id)->toBeNull();
});

it('will not resend a document the bookkeeping only edited', function (): void {
    deletedInAccounting(['accounting_change_action' => 'updated']);

    $mock = mockHub(HubMock::createDocument());

    $record = booker()->book(canonicalDocument());

    expect($record->external_number)->toBe('26800001');
    $mock->assertNothingSent();
});

it('books a deleted document again against a ledger without the change columns', function (): void {
    HubDocument::query()->create([
        'account_id' => 'tenant-1',
        'type' => 'sales_invoice',
        'external_id' => 'inv-1',
        'status' => HubDocument::STATUS_POSTED,
        'external_number' => '26800001',
    ]);

    Schema::table((new HubDocument)->getTable(), function (Blueprint $table): void {
        $table->dropColumn(HubDocument::CHANGE_COLUMNS);
    });
    AccountingChangeRecorder::forgetChangeSupport();

    $mock = mockHub(HubMock::createDocument());

    expect(booker()->book(canonicalDocument())->external_number)->toBe('26800001');
    $mock->assertNothingSent();
});

/** @param  array<string, mixed>  $overrides */
function earlierRow(string $status, array $overrides = []): HubDocument
{
    return HubDocument::query()->create(array_merge([
        'account_id' => 'tenant-1',
        'type' => 'sales_invoice',
        'external_id' => 'inv-1',
        'status' => $status,
        'error' => $status === HubDocument::STATUS_POSTED ? null : 'earlier_answer',
    ], $overrides));
}

/** @param  array<string, mixed>|null  $change  null deletes the row */
function mockHubWhileRowChanges(?array $change, MockResponse $response): void
{
    app(HubConnector::class)->withMockClient(new MockClient([
        CreateDocumentRequest::class => function () use ($change, $response): MockResponse {
            $rows = HubDocument::query()->toBase();
            $change === null ? $rows->delete() : $rows->update($change);

            return $response;
        },
    ]));
}

function bookedMeanwhile(): array
{
    return ['status' => HubDocument::STATUS_POSTED, 'external_ref' => 'winner-ref', 'error' => null];
}

it('records an unexplained server answer as unknown, whatever its category or retryable says', function (int $status, string $error, string $category, ?bool $retryable): void {
    Exceptions::fake();
    mockHub(hubError($error, $status, $category, retryable: $retryable));

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and($record->error)->toBe($error)
        ->and($record->error_message)->toBe("Hub says {$error}.")
        ->and($record->request_id)->toBe('01JZZ0000000000000000000RQ')
        ->and($record->category)->toBe($category);

    Exceptions::assertReportedCount(1);
})->with([
    'upstream_error' => [502, 'upstream_error', 'SERVER_ERROR', null],
    'upstream_unavailable' => [503, 'upstream_unavailable', 'SERVER_ERROR', null],
    'sync_outcome_unknown' => [503, 'sync_outcome_unknown', 'SERVER_ERROR', null],
    'timeout' => [504, 'gateway_timeout', 'SERVER_ERROR', null],
    'retryable' => [503, 'upstream_unavailable', 'SERVER_ERROR', true],
    'transient code' => [503, 'document_sync_in_progress', 'CONFLICT', null],
    'rejection code' => [502, 'upstream_rejected', 'PROVIDER_ERROR', false],
    'authentication category' => [500, 'boom', 'AUTHENTICATION_ERROR', null],
    'authorization category' => [502, 'boom', 'AUTHORIZATION_ERROR', null],
    'validation category' => [503, 'boom', 'VALIDATION_ERROR', null],
    'gateway 408' => [408, 'request_timeout', 'UNKNOWN_ERROR', null],
    'retryable 408' => [408, 'request_timeout', 'VALIDATION_ERROR', true],
]);

it('records a gateway page without our envelope as unknown', function (int $status, string $body): void {
    mockHub(MockResponse::make($body, $status));

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and($record->error)->toBe('hub_error')
        ->and($record->category)->toBe('UNKNOWN_ERROR');
})->with([500, 502, 503, 504, 408])->with(['html' => '<h1>Gateway</h1>', 'empty' => '', 'json' => '{}']);

it('still fails a document when the package is not configured, since nothing was sent', function (): void {
    config()->set('qopli.pat', '');
    app()->forgetInstance(HubConnector::class);
    $mock = mockHub(HubMock::createDocument());

    expect(booker()->book(canonicalDocument())->status)->toBe(HubDocument::STATUS_FAILED);
    $mock->assertNothingSent();
});

it('asks for a manual check when Hub says the document was posted or sent before', function (string $error, int $status, string $category, ?bool $retryable): void {
    Exceptions::fake();
    mockHub(hubError($error, $status, $category, retryable: $retryable));

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and($record->error)->toBe($error)
        ->and(BookingOutcome::from($record)->needsManualCheck)->toBeTrue();

    Exceptions::assertNothingReported();
})->with(['document_already_posted', 'idempotency_key_reuse'])->with([
    'conflict' => [409, 'CONFLICT', null],
    'conflict, not retryable' => [409, 'CONFLICT', false],
    'validation' => [422, 'VALIDATION_ERROR', null],
]);

it('trusts retryable before the already-posted codes', function (string $error): void {
    mockHub(hubError($error, 409, 'CONFLICT', retryable: true));

    expect(fn () => booker()->book(canonicalDocument()))
        ->toThrow(BookingAlreadyInProgress::class);

    expect(HubDocument::query()->count())->toBe(0);
})->with(['document_already_posted', 'idempotency_key_reuse']);

it('never overwrites a row that was posted while this attempt ran', function (MockResponse $response, bool $throws): void {
    earlierRow(HubDocument::STATUS_FAILED);
    mockHubWhileRowChanges(bookedMeanwhile(), $response);

    if ($throws) {
        expect(fn () => booker()->book(canonicalDocument()))->toThrow(BookingTemporarilyUnavailable::class);
    } else {
        expect(booker()->book(canonicalDocument())->external_ref)->toBe('winner-ref');
    }

    $row = HubDocument::query()->sole();

    expect($row->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($row->external_ref)->toBe('winner-ref')
        ->and($row->error)->toBeNull();
})->with([
    'refused' => [fn () => hubError('mapping_failed'), false],
    'failed' => [fn () => hubError('unexpected_error'), false],
    'already posted' => [fn () => hubError('document_already_posted', 409, 'CONFLICT'), false],
    'server error' => [fn () => hubError('upstream_error', 502), false],
    'interrupted' => [fn () => MockResponse::make()->throw(new RuntimeException('cURL error 28')), false],
    'rate limit' => [fn () => hubError('rate_limited', 429, 'RATE_LIMIT'), true],
    'provider disabled' => [fn () => hubError('provider_disabled', 503), true],
]);

it('does not let a failing attachment overwrite a row posted while it rendered', function (): void {
    earlierRow(HubDocument::STATUS_UNKNOWN);

    $record = booker()->book(canonicalDocument(), function (): never {
        HubDocument::query()->update(bookedMeanwhile());

        throw new RuntimeException('template missing');
    });

    expect($record->status)->toBe(HubDocument::STATUS_POSTED)
        ->and(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_POSTED);
});

it('keeps a posted row on a ledger without the change columns', function (): void {
    Schema::table((new HubDocument)->getTable(), function (Blueprint $table): void {
        $table->dropColumn(HubDocument::CHANGE_COLUMNS);
    });
    AccountingChangeRecorder::forgetChangeSupport();

    earlierRow(HubDocument::STATUS_FAILED);
    mockHubWhileRowChanges(bookedMeanwhile(), hubError('mapping_failed'));

    expect(booker()->book(canonicalDocument())->status)->toBe(HubDocument::STATUS_POSTED)
        ->and(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_POSTED);
});

it('keeps a posted row the bookkeeping only edited', function (): void {
    earlierRow(HubDocument::STATUS_FAILED);
    mockHubWhileRowChanges([...bookedMeanwhile(), 'accounting_change_action' => 'updated'], hubError('mapping_failed'));

    booker()->book(canonicalDocument());

    expect(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_POSTED);
});

it('lets an answer overwrite a posted row the bookkeeping deleted', function (MockResponse $response, string $status): void {
    deletedInAccounting();
    mockHub($response);

    try {
        booker()->book(canonicalDocument());
    } catch (BookingTemporarilyUnavailable) {
    }

    expect(HubDocument::query()->sole()->status)->toBe($status);
})->with([
    'refused' => [fn () => hubError('mapping_failed'), HubDocument::STATUS_REJECTED],
    'server error' => [fn () => hubError('upstream_error', 502), HubDocument::STATUS_UNKNOWN],
    'rate limit' => [fn () => hubError('rate_limited', 429), HubDocument::STATUS_UNAVAILABLE],
]);

it('protects a deleted row again once another attempt has rebooked it', function (): void {
    deletedInAccounting();
    mockHubWhileRowChanges([...bookedMeanwhile(), 'accounting_change_action' => null], hubError('mapping_failed'));

    expect(booker()->book(canonicalDocument())->external_ref)->toBe('winner-ref')
        ->and(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_POSTED);
});

it('keeps a row posted meanwhile and its change mark against a late answer', function (Closure $before, array $mark, MockResponse $response, bool $throws): void {
    $before();
    mockHubWhileRowChanges([...bookedMeanwhile(), ...$mark], $response);

    if ($throws) {
        expect(fn () => booker()->book(canonicalDocument()))->toThrow(BookingTemporarilyUnavailable::class);
    } else {
        $record = booker()->book(canonicalDocument());

        expect($record->status)->toBe(HubDocument::STATUS_POSTED)
            ->and($record->external_ref)->toBe('winner-ref')
            ->and($record->accounting_change_action)->toBe($mark['accounting_change_action'])
            ->and($record->accounting_change_event_id)->toBe($mark['accounting_change_event_id']);
    }

    $row = HubDocument::query()->sole();

    expect($row->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($row->external_ref)->toBe('winner-ref')
        ->and($row->error)->toBeNull()
        ->and($row->accounting_changed_at?->format('Y-m-d H:i:s'))->toBe('2026-08-18 15:00:00')
        ->and($row->accounting_change_action)->toBe($mark['accounting_change_action'])
        ->and($row->accounting_change_event_id)->toBe($mark['accounting_change_event_id']);
})->with([
    'loaded as failed' => [fn () => earlierRow(HubDocument::STATUS_FAILED)],
    'loaded after an earlier deletion' => [fn () => deletedInAccounting()],
    'loaded after an earlier deletion without event id' => [fn () => deletedInAccounting(['accounting_change_event_id' => null])],
    'loaded as failed with the same deletion' => [fn () => earlierRow(HubDocument::STATUS_FAILED, [
        'accounting_changed_at' => '2026-08-18 15:00:00',
        'accounting_change_action' => 'deleted',
        'accounting_change_event_id' => 'evt-del-2',
    ])],
])->with([
    'deleted' => [['accounting_changed_at' => '2026-08-18 15:00:00', 'accounting_change_action' => 'deleted', 'accounting_change_event_id' => 'evt-del-2']],
    'deleted without event id' => [['accounting_changed_at' => '2026-08-18 15:00:00', 'accounting_change_action' => 'deleted', 'accounting_change_event_id' => null]],
    'updated' => [['accounting_changed_at' => '2026-08-18 15:00:00', 'accounting_change_action' => 'updated', 'accounting_change_event_id' => 'evt-upd-2']],
])->with([
    'posted' => [fn () => HubMock::createDocument(), false],
    'unknown' => [fn () => hubError('upstream_error', 502), false],
    'failed' => [fn () => hubError('unexpected_error'), false],
    'unavailable' => [fn () => hubError('rate_limited', 429, 'RATE_LIMIT'), true],
]);

it('lets the re-send of a deletion replace that deleted row', function (?string $eventId, MockResponse $response, string $status): void {
    deletedInAccounting(['accounting_change_event_id' => $eventId]);
    mockHub($response);

    $record = booker()->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($record->status)->toBe($status)
        ->and($row->status)->toBe($status)
        ->and($row->external_ref)->toBe($status === HubDocument::STATUS_POSTED ? '55555555-5555-4555-8555-555555555555' : '11111111-1111-4111-8111-111111111111')
        ->and($row->accounting_change_action)->toBe($status === HubDocument::STATUS_POSTED ? null : 'deleted');
})->with([
    'with event id' => 'evt-del-1',
    'without event id' => null,
])->with([
    'posted' => [fn () => HubMock::createDocument(), HubDocument::STATUS_POSTED],
    'unknown' => [fn () => hubError('upstream_error', 502), HubDocument::STATUS_UNKNOWN],
    'failed' => [fn () => hubError('unexpected_error'), HubDocument::STATUS_FAILED],
]);

it('writes the re-send of a deletion when the same entry changed again during the send', function (string $action, MockResponse $response, string $status): void {
    deletedInAccounting();
    mockHubWhileRowChanges([
        'accounting_changed_at' => '2026-08-18 15:00:00',
        'accounting_change_action' => $action,
        'accounting_change_event_id' => 'evt-2',
    ], $response);

    $record = booker()->book(canonicalDocument());
    $row = HubDocument::query()->sole();
    $posted = $status === HubDocument::STATUS_POSTED;

    expect($record->status)->toBe($status)
        ->and($row->status)->toBe($status)
        ->and($row->external_ref)->toBe($posted ? '55555555-5555-4555-8555-555555555555' : '11111111-1111-4111-8111-111111111111')
        ->and($row->accounting_change_event_id)->toBe($posted ? null : 'evt-2');
})->with(['deleted', 'updated'])->with([
    'posted' => [fn () => HubMock::createDocument(), HubDocument::STATUS_POSTED],
    'unknown' => [fn () => hubError('upstream_error', 502), HubDocument::STATUS_UNKNOWN],
    'failed' => [fn () => hubError('unexpected_error'), HubDocument::STATUS_FAILED],
    '503' => [fn () => hubError('upstream_unavailable', 503, 'SERVER_ERROR'), HubDocument::STATUS_UNKNOWN],
]);

it('takes the entry only from a row it loaded as posted', function (): void {
    deletedInAccounting(['status' => HubDocument::STATUS_FAILED, 'error' => 'earlier_answer']);
    mockHubWhileRowChanges(['status' => HubDocument::STATUS_POSTED, 'error' => null], hubError('unexpected_error'));

    expect(booker()->book(canonicalDocument())->status)->toBe(HubDocument::STATUS_POSTED)
        ->and(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_POSTED);
});

it('keeps an unknown row on the deleted entry unknown when the re-send decided nothing', function (): void {
    deletedInAccounting();
    mockHubWhileRowChanges(['status' => HubDocument::STATUS_UNKNOWN, 'error' => 'connection_interrupted'], hubError('rate_limited', 429, 'RATE_LIMIT'));

    expect(fn () => booker()->book(canonicalDocument()))->toThrow(BookingTemporarilyUnavailable::class);

    expect(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and(HubDocument::query()->sole()->error)->toBe('connection_interrupted');
});

it('never takes a deleted row without an entry for its own re-send', function (?string $externalRef): void {
    deletedInAccounting(['external_ref' => $externalRef]);
    mockHub(HubMock::createDocument());

    $record = booker()->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($record->external_ref)->toBe($externalRef)
        ->and($record->warnings)->toBe([])
        ->and($row->external_ref)->toBe($externalRef)
        ->and($row->accounting_change_action)->toBe('deleted');
})->with(['null' => null, 'empty' => '']);

it('puts the warnings of its answer only on the entry that answer booked', function (): void {
    earlierRow(HubDocument::STATUS_FAILED);
    mockHubWhileRowChanges(bookedMeanwhile(), MockResponse::make([
        'external_ref' => 'ref-1',
        'external_number' => '1',
        'warnings' => [['code' => 'relation.created', 'message' => 'Aangemaakt.', 'context' => []]],
    ], 201));

    $record = booker()->book(canonicalDocument());

    expect($record->external_ref)->toBe('winner-ref')
        ->and($record->warnings)->toBe([]);
});

it('keeps an unknown re-send of a deletion unknown when the retry decided nothing', function (): void {
    deletedInAccounting(['status' => HubDocument::STATUS_UNKNOWN, 'error' => 'connection_interrupted']);
    mockHub(hubError('rate_limited', 429, 'RATE_LIMIT'));

    expect(fn () => booker()->book(canonicalDocument()))->toThrow(BookingTemporarilyUnavailable::class);

    expect(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and(HubDocument::query()->sole()->error)->toBe('connection_interrupted');
});

it('keeps a row posted meanwhile against a late posting on a ledger without the change columns', function (): void {
    Schema::table((new HubDocument)->getTable(), function (Blueprint $table): void {
        $table->dropColumn(HubDocument::CHANGE_COLUMNS);
    });
    AccountingChangeRecorder::forgetChangeSupport();

    earlierRow(HubDocument::STATUS_FAILED);
    mockHubWhileRowChanges(bookedMeanwhile(), HubMock::createDocument());

    expect(booker()->book(canonicalDocument())->external_ref)->toBe('winner-ref')
        ->and(HubDocument::query()->sole()->external_ref)->toBe('winner-ref');
});

it('keeps an unknown row unknown when the retry decided nothing', function (int $status, string $error, string $category, string $before): void {
    earlierRow($before);
    mockHubWhileRowChanges(
        ['status' => HubDocument::STATUS_UNKNOWN, 'error' => 'connection_interrupted'],
        hubError($error, $status, $category, ['Retry-After' => '17']),
    );

    expect(fn () => booker()->book(canonicalDocument()))
        ->toThrow(fn (BookingTemporarilyUnavailable $e) => expect($e->retryAfter)->toBe(17));

    $row = HubDocument::query()->sole();

    expect($row->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and($row->error)->toBe('connection_interrupted');
})->with([
    'rate limit' => [429, 'rate_limited', 'RATE_LIMIT'],
    'rate limit, other category' => [429, 'rate_limited', 'VALIDATION_ERROR'],
    'provider disabled' => [503, 'provider_disabled', 'SERVER_ERROR'],
])->with([
    'loaded as unknown' => HubDocument::STATUS_UNKNOWN,
    'unknown since loading' => HubDocument::STATUS_FAILED,
    'unavailable when loaded' => HubDocument::STATUS_UNAVAILABLE,
]);

it('answers that the attachment failed without touching the unknown row', function (string $before): void {
    earlierRow($before);

    $record = booker()->book(canonicalDocument(), function (): never {
        HubDocument::query()->update(['status' => HubDocument::STATUS_UNKNOWN, 'error' => 'connection_interrupted']);

        throw new RuntimeException('template missing');
    });

    expect($record->status)->toBe(HubDocument::STATUS_FAILED)
        ->and($record->error)->toBe('attachment_render_failed')
        ->and(BookingOutcome::from($record)->message)->toBe('template missing');

    $record->save();
    $record->update(['external_number' => '26800009']);
    $record->touch();

    $row = HubDocument::query()->sole();

    expect($row->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and($row->error)->toBe('connection_interrupted')
        ->and($row->error_message)->toBeNull()
        ->and($row->external_number)->toBe('26800009');
})->with([HubDocument::STATUS_UNKNOWN, HubDocument::STATUS_FAILED]);

it('still lets a real refusal replace an unknown row', function (string $error, int $httpStatus, string $category, string $status): void {
    earlierRow(HubDocument::STATUS_UNKNOWN);
    mockHub(hubError($error, $httpStatus, $category));

    booker()->book(canonicalDocument());

    expect(HubDocument::query()->sole()->status)->toBe($status);
})->with([
    'validation' => ['validation_error', 422, 'VALIDATION_ERROR', HubDocument::STATUS_FAILED],
    'mapping' => ['mapping_failed', 422, 'VALIDATION_ERROR', HubDocument::STATUS_REJECTED],
    'unauthenticated' => ['unauthenticated', 401, 'AUTHENTICATION_ERROR', HubDocument::STATUS_FAILED],
    'insufficient ability' => ['insufficient_ability', 403, 'AUTHORIZATION_ERROR', HubDocument::STATUS_FAILED],
]);

it('lets a posting replace whatever the row became meanwhile', function (string $before, array $change): void {
    $before === HubDocument::STATUS_POSTED ? deletedInAccounting() : earlierRow($before);
    mockHubWhileRowChanges($change, HubMock::createDocument());

    $record = booker()->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($record->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($row->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($row->external_ref)->toBe('55555555-5555-4555-8555-555555555555')
        ->and($row->error)->toBeNull();
})->with([
    'unknown' => [HubDocument::STATUS_FAILED, ['status' => HubDocument::STATUS_UNKNOWN, 'error' => 'connection_interrupted']],
    'refused, loaded without an error' => [HubDocument::STATUS_POSTED, ['status' => HubDocument::STATUS_REJECTED, 'error' => 'mapping_failed']],
]);

it('writes unknown even when the row it loaded already said the same', function (): void {
    mockHub(hubError('upstream_error', 502));
    booker()->book(canonicalDocument());

    mockHubWhileRowChanges(['status' => HubDocument::STATUS_FAILED, 'error' => 'other'], hubError('upstream_error', 502));
    booker()->book(canonicalDocument());

    $row = HubDocument::query()->sole();

    expect($row->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and($row->error)->toBe('upstream_error');
});

it('returns the posted row when the answer equals what was loaded', function (): void {
    mockHub(hubError('upstream_error', 502));
    booker()->book(canonicalDocument());

    mockHubWhileRowChanges(bookedMeanwhile(), hubError('upstream_error', 502));

    expect(booker()->book(canonicalDocument())->status)->toBe(HubDocument::STATUS_POSTED);
});

it('records the outcome again when the row was removed meanwhile', function (MockResponse $response, string $status): void {
    $old = earlierRow(HubDocument::STATUS_FAILED, ['party_external_id' => 'company-9']);
    mockHubWhileRowChanges(null, $response);

    $record = booker()->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($record->status)->toBe($status)
        ->and($record->is($row))->toBeTrue()
        ->and($row->status)->toBe($status)
        ->and($row->party_external_id)->toBe('company-9')
        ->and($row->external_id)->toBe($old->external_id);
})->with([
    'posted' => [fn () => HubMock::createDocument(), HubDocument::STATUS_POSTED],
    'unknown' => [fn () => hubError('upstream_error', 502), HubDocument::STATUS_UNKNOWN],
]);

it('fires the same model events and keeps the timestamps of a plain save', function (): void {
    Carbon::setTestNow('2026-12-01 10:00:00');
    earlierRow(HubDocument::STATUS_UNKNOWN);

    $fired = [];

    foreach (['saving', 'updating', 'updated', 'saved'] as $event) {
        HubDocument::{$event}(function (HubDocument $row) use ($event, &$fired): void {
            $fired[] = [$event, $row->getOriginal('status'), $row->status];
        });
    }

    Carbon::setTestNow('2026-12-01 10:05:00');
    mockHub(hubError('mapping_failed'));
    $record = booker()->book(canonicalDocument());

    expect($fired)->toBe(array_map(
        fn (string $event): array => [$event, HubDocument::STATUS_UNKNOWN, HubDocument::STATUS_REJECTED],
        ['saving', 'updating', 'updated', 'saved'],
    ))
        ->and($record->isDirty())->toBeFalse()
        ->and($record->wasChanged('status'))->toBeTrue()
        ->and($record->refresh()->updated_at->format('H:i'))->toBe('10:05')
        ->and($record->created_at->format('H:i'))->toBe('10:00');

    $fired = [];
    Carbon::setTestNow('2026-12-01 10:10:00');
    $record = booker()->book(canonicalDocument());

    expect(array_column($fired, 0))->toBe(['saving', 'saved'])
        ->and($record->refresh()->updated_at->format('H:i'))->toBe('10:05');
});

it('announces no saved row when the guard refused the write', function (): void {
    earlierRow(HubDocument::STATUS_FAILED);
    mockHubWhileRowChanges(bookedMeanwhile(), hubError('mapping_failed'));

    $fired = [];
    HubDocument::updated(function () use (&$fired): void {
        $fired[] = 'updated';
    });
    HubDocument::saved(function () use (&$fired): void {
        $fired[] = 'saved';
    });

    booker()->book(canonicalDocument());

    expect($fired)->toBe([]);
});

it('lets a listener veto the write, as a plain save does', function (string $event): void {
    earlierRow(HubDocument::STATUS_FAILED);
    HubDocument::{$event}(fn (): bool => false);
    mockHub(HubMock::createDocument());

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe(HubDocument::STATUS_POSTED)
        ->and(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_FAILED);
})->with(['saving', 'updating']);

/** @param  array<string, mixed>  $overrides */
function mockHubWhileRowAppears(string $status, MockResponse $response, array $overrides = []): void
{
    app(HubConnector::class)->withMockClient(new MockClient([
        CreateDocumentRequest::class => function () use ($status, $response, $overrides): MockResponse {
            earlierRow($status, $overrides);

            return $response;
        },
    ]));
}

it('records unknown when the row that won the insert says the document may be sent again', function (string $winner): void {
    mockHubWhileRowAppears($winner, hubError('upstream_error', 502, 'SERVER_ERROR'));

    $record = booker()->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($record->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and($row->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and($row->error)->toBe('upstream_error')
        ->and($row->category)->toBe('SERVER_ERROR')
        ->and($row->request_id)->toBe('01JZZ0000000000000000000RQ');
})->with([HubDocument::STATUS_UNAVAILABLE, HubDocument::STATUS_FAILED, HubDocument::STATUS_REJECTED]);

it('leaves a posted or unknown insert winner alone when its own outcome is unknown', function (string $winner): void {
    mockHubWhileRowAppears($winner, hubError('upstream_error', 502), ['external_ref' => 'winner-ref', 'error' => 'winner_error']);

    $record = booker()->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($record->status)->toBe($winner)
        ->and($record->error)->toBe('winner_error')
        ->and($row->status)->toBe($winner)
        ->and($row->external_ref)->toBe('winner-ref')
        ->and($row->error)->toBe('winner_error');
})->with([HubDocument::STATUS_POSTED, HubDocument::STATUS_UNKNOWN]);

it('lets a posting replace an insert winner that decided less', function (string $winner): void {
    mockHubWhileRowAppears($winner, HubMock::createDocument());

    $record = booker()->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($record->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($row->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($row->external_ref)->toBe('55555555-5555-4555-8555-555555555555')
        ->and($row->error)->toBeNull();
})->with([
    HubDocument::STATUS_UNKNOWN,
    HubDocument::STATUS_UNAVAILABLE,
    HubDocument::STATUS_REJECTED,
]);

it('keeps a posted insert winner and its change mark, whatever its own outcome', function (string $action, MockResponse $response): void {
    mockHubWhileRowAppears(HubDocument::STATUS_POSTED, $response, [
        'external_ref' => 'old',
        'accounting_changed_at' => '2026-08-18 15:00:00',
        'accounting_change_action' => $action,
        'accounting_change_event_id' => 'evt-2',
    ]);

    $record = booker()->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($record->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($record->external_ref)->toBe('old')
        ->and($record->accounting_change_action)->toBe($action)
        ->and($row->status)->toBe(HubDocument::STATUS_POSTED)
        ->and($row->external_ref)->toBe('old')
        ->and($row->accounting_change_action)->toBe($action)
        ->and($row->accounting_change_event_id)->toBe('evt-2');
})->with(['deleted', 'updated'])->with([
    'unknown' => [fn () => hubError('upstream_error', 502)],
    'posted' => [fn () => HubMock::createDocument()],
]);

it('keeps a posted insert winner against a posting on a ledger without the change columns', function (): void {
    Schema::table((new HubDocument)->getTable(), function (Blueprint $table): void {
        $table->dropColumn(HubDocument::CHANGE_COLUMNS);
    });
    AccountingChangeRecorder::forgetChangeSupport();

    mockHubWhileRowAppears(HubDocument::STATUS_POSTED, HubMock::createDocument(), ['external_ref' => 'old']);

    expect(booker()->book(canonicalDocument())->external_ref)->toBe('old')
        ->and(HubDocument::query()->sole()->external_ref)->toBe('old');
});

it('returns the insert winner unchanged for an outcome that decided less', function (MockResponse $response, string $winner): void {
    mockHubWhileRowAppears($winner, $response);

    try {
        booker()->book(canonicalDocument());
    } catch (BookingTemporarilyUnavailable) {
    }

    expect(HubDocument::query()->sole()->error)->toBe('earlier_answer');
})->with([
    'failed' => [fn () => hubError('unexpected_error')],
    'rejected' => [fn () => hubError('mapping_failed')],
    'unavailable' => [fn () => hubError('rate_limited', 429, 'RATE_LIMIT')],
])->with([HubDocument::STATUS_UNKNOWN, HubDocument::STATUS_UNAVAILABLE]);

it('stores a safe line instead of a gateway body and still reports the answer', function (int $status, string $body, string $raw): void {
    Exceptions::fake();
    mockHub(MockResponse::make($body, $status));

    $record = booker()->book(canonicalDocument());
    $line = BookingMessages::line('error.unknown');

    expect($record->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and($record->error_message)->toBe($line)
        ->and(HubDocument::query()->sole()->error_message)->toBe($line)
        ->and(BookingOutcome::from($record)->message)->toBe($line);

    expect(array_map(fn (Throwable $e): string => $e->getMessage(), Exceptions::reported()))->toContain($raw);
})->with([500, 502, 408])->with([
    'html over 64 KB' => [str_repeat('<p>Gateway</p>', 6000), 'Hub returned a non-JSON error response.'],
    'invalid utf-8' => ["<p>\xB1\x31\xFF</p>", 'Hub returned a non-JSON error response.'],
    'empty' => ['', 'hub_error'],
    'json without a code' => ['{"message":"<b>nginx</b>"}', '<b>nginx</b>'],
    'json with a capitalised phrase for a code' => ['{"error":"Timeout","message":"<b>proxy</b>"}', '<b>proxy</b>'],
    'json with prose for a code' => ['{"error":"Bad gateway at 10.0.0.1"}', 'Bad gateway at 10.0.0.1'],
]);

it('keeps a gateway body off a rate-limited row', function (): void {
    mockHub(MockResponse::make(str_repeat('<p>Slow down</p>', 6000), 429));

    expect(fn () => booker()->book(canonicalDocument()))->toThrow(BookingTemporarilyUnavailable::class);

    expect(HubDocument::query()->sole()->error_message)->toBe(BookingMessages::line('rate_limited'));
});

it('caps what it stores of any answer without cutting a character in half', function (int $status, string $error, string $stored): void {
    Exceptions::fake();
    $message = str_repeat('é€', 40000);
    mockHub(MockResponse::make(['error' => $error, 'message' => $message, 'category' => str_repeat('C', 400)], $status));

    try {
        booker()->book(canonicalDocument());
    } catch (BookingTemporarilyUnavailable) {
    }

    $row = HubDocument::query()->sole();

    expect($row->status)->toBe($stored)
        ->and($row->error_message)->toBe(str_repeat('é€', 1000))
        ->and(mb_strlen($row->category))->toBe(255);

    if ($stored === HubDocument::STATUS_UNKNOWN && $status >= 500) {
        expect(array_map(fn (Throwable $e): string => $e->getMessage(), Exceptions::reported()))->toContain($message);
    }
})->with([
    'lost answer' => [502, 'upstream_error', HubDocument::STATUS_UNKNOWN],
    'already posted' => [409, 'document_already_posted', HubDocument::STATUS_UNKNOWN],
    'rejected' => [422, 'mapping_failed', HubDocument::STATUS_REJECTED],
    'failed' => [422, 'unexpected_error', HubDocument::STATUS_FAILED],
    'unavailable' => [503, 'provider_disabled', HubDocument::STATUS_UNAVAILABLE],
]);

it('caps and cleans the message of anything thrown', function (bool $whileRendering): void {
    Exceptions::fake();
    $raw = "a\0b\xFF".str_repeat('é', 70000);

    if ($whileRendering) {
        $record = booker()->book(canonicalDocument(), fn () => throw new RuntimeException($raw));
    } else {
        mockHub(MockResponse::make()->throw(new RuntimeException($raw)));
        $record = booker()->book(canonicalDocument());
    }

    expect($record->error_message)->toBe('ab?'.str_repeat('é', 1997))
        ->and($record->refresh()->error_message)->toBe('ab?'.str_repeat('é', 1997));

    expect(array_map(fn (Throwable $e): string => $e->getMessage(), Exceptions::reported()))->toContain($raw);
})->with(['interrupted' => false, 'rendering' => true]);

it('keeps gateway text out of every column of an answer without an envelope', function (int $status): void {
    mockHub(MockResponse::make([
        'error' => '<h1>Bad gateway</h1>',
        'message' => '<p>nginx</p>',
        'category' => '<b>edge</b>',
        'request_id' => '<i>ray</i>',
    ], $status));

    try {
        booker()->book(canonicalDocument());
    } catch (BookingTemporarilyUnavailable) {
    }

    $row = HubDocument::query()->sole();

    expect($row->error)->toBe('hub_error')
        ->and($row->category)->toBeNull()
        ->and($row->request_id)->toBeNull()
        ->and($row->error_message)->not->toContain('nginx');
})->with([502, 408, 429]);

it('keeps a readable trace of an answer without an envelope', function (): void {
    mockHub(MockResponse::make(['error' => 'Bad gateway', 'category' => 'SERVER_ERROR', 'request_id' => '01J-ray.7'], 502));

    $record = booker()->book(canonicalDocument());

    expect($record->category)->toBe('SERVER_ERROR')
        ->and($record->request_id)->toBe('01J-ray.7');
});

/** @return array<string, int> statement => transaction level it ran at */
function lockingReads(Closure $book): array
{
    $connection = (new HubDocument)->getConnection();
    $grammar = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(QueryBuilder $query, $value): string
        {
            return $value === true ? '/* for update */' : '';
        }
    });

    $reads = [];
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (str_contains($query->sql, '/* for update */')) {
            $reads[$query->sql] = $query->connection->transactionLevel();
        }
    });

    try {
        $book();
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    return $reads;
}

it('locks the row it is about to judge, in a transaction on the ledger connection', function (string $before, MockResponse $response): void {
    $file = $this->temporaryDatabase();
    $this->useLedgerDatabase($file);
    $before === 'insert race' ? mockHubWhileRowAppears(HubDocument::STATUS_FAILED, $response) : earlierRow($before);
    $before === 'insert race' || mockHub($response);

    $reads = lockingReads(fn () => booker()->book(canonicalDocument()));

    expect($reads)->toHaveCount(1)
        ->and(array_values($reads))->toBe([1])
        ->and(DB::connection('tenant')->transactionLevel())->toBe(0);
})->with([HubDocument::STATUS_FAILED, 'insert race'])->with([
    'unknown' => [fn () => hubError('upstream_error', 502)],
    'posted' => [fn () => HubMock::createDocument()],
]);

it('books inside a transaction of the caller', function (Closure $arrange, MockResponse $response, string $status): void {
    $arrange($response);

    $record = DB::transaction(fn (): HubDocument => booker()->book(canonicalDocument()));
    $row = HubDocument::query()->sole();

    expect($record->status)->toBe($status)
        ->and($record->is($row))->toBeTrue()
        ->and($row->status)->toBe($status)
        ->and(DB::transactionLevel())->toBe(0);
})->with([
    'update' => [function (MockResponse $response): void {
        earlierRow(HubDocument::STATUS_FAILED);
        mockHub($response);
    }],
    'insert race' => [fn (MockResponse $response) => mockHubWhileRowAppears(HubDocument::STATUS_FAILED, $response)],
    'removed meanwhile' => [function (MockResponse $response): void {
        earlierRow(HubDocument::STATUS_FAILED);
        mockHubWhileRowChanges(null, $response);
    }],
])->with([
    'posted' => [fn () => HubMock::createDocument(), HubDocument::STATUS_POSTED],
    'unknown' => [fn () => hubError('upstream_error', 502), HubDocument::STATUS_UNKNOWN],
]);

it('reads no column a strict ledger without the trace columns lacks', function (Closure $book, string $status): void {
    Schema::table((new HubDocument)->getTable(), function (Blueprint $table): void {
        $table->dropColumn(HubDocument::TRACE_COLUMNS);
    });
    HubDocument::forgetTraceSupport();
    HubDocument::preventAccessingMissingAttributes();

    expect($book()->status)->toBe($status);
})->with([
    'insert race' => [function (): HubDocument {
        mockHubWhileRowAppears(HubDocument::STATUS_FAILED, hubError('upstream_error', 502));

        return booker()->book(canonicalDocument());
    }, HubDocument::STATUS_UNKNOWN],
    'identity taken by another row' => [function (): HubDocument {
        earlierRow(HubDocument::STATUS_FAILED);
        earlierRow(HubDocument::STATUS_FAILED, ['type' => 'credit_note']);
        mockHub(hubError('upstream_error', 502));

        return booker()->book(canonicalDocument());
    }, HubDocument::STATUS_UNKNOWN],
    'overlay' => [function (): HubDocument {
        earlierRow(HubDocument::STATUS_UNKNOWN);

        return booker()->book(canonicalDocument(), fn () => throw new RuntimeException('template missing'));
    }, HubDocument::STATUS_FAILED],
]);

it('reads no change column a strict ledger lacks while judging a posted row', function (bool $insertRace): void {
    Schema::table((new HubDocument)->getTable(), function (Blueprint $table): void {
        $table->dropColumn(HubDocument::CHANGE_COLUMNS);
    });
    AccountingChangeRecorder::forgetChangeSupport();

    $booker = new class(app(Qopli::class), app(ResolvesAccountId::class)) extends DocumentBooker
    {
        protected function idempotencyKey(HubDocument $record, string $externalId): string
        {
            return $externalId;
        }
    };

    if ($insertRace) {
        mockHubWhileRowAppears(HubDocument::STATUS_POSTED, hubError('upstream_error', 502));
    } else {
        earlierRow(HubDocument::STATUS_FAILED);
        mockHubWhileRowChanges(bookedMeanwhile(), hubError('mapping_failed'));
    }

    HubDocument::preventAccessingMissingAttributes();

    expect($booker->book(canonicalDocument())->status)->toBe(HubDocument::STATUS_POSTED);
})->with(['update' => false, 'insert race' => true]);

it('leaves the model handed to store() in the state of the stored row', function (?array $change, MockResponse $response, string $status): void {
    $booker = new class(app(Qopli::class), app(ResolvesAccountId::class)) extends DocumentBooker
    {
        public HubDocument $held;

        protected function store(HubDocument $record, array $document, array $outcome): HubDocument
        {
            $this->held = $record;

            return parent::store($record, $document, $outcome);
        }
    };

    earlierRow(HubDocument::STATUS_FAILED);
    mockHubWhileRowChanges($change, $response);

    $returned = $booker->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($booker->held)->toBe($returned)
        ->and($returned->getAttributes())->toEqual($row->getAttributes())
        ->and($row->status)->toBe($status)
        ->and($returned->isDirty())->toBeFalse();
})->with([
    'guard refused' => [fn () => bookedMeanwhile(), fn () => hubError('mapping_failed'), HubDocument::STATUS_POSTED],
    'written over a changed row' => [fn () => ['error' => 'other', 'external_number' => '42'], fn () => hubError('upstream_error', 502), HubDocument::STATUS_UNKNOWN],
    'removed meanwhile' => [fn () => null, fn () => HubMock::createDocument(), HubDocument::STATUS_POSTED],
]);

it('carries the warnings on a posting that replaced what it found', function (Closure $arrange): void {
    $warnings = [['code' => 'relation.created', 'message' => 'Aangemaakt.', 'context' => []]];
    $arrange(MockResponse::make(['external_ref' => 'ref-1', 'external_number' => '1', 'warnings' => $warnings], 201));

    expect(booker()->book(canonicalDocument())->warnings)->toBe($warnings);
})->with([
    'update' => [function (MockResponse $response): void {
        earlierRow(HubDocument::STATUS_UNKNOWN);
        mockHub($response);
    }],
    'insert race' => [fn (MockResponse $response) => mockHubWhileRowAppears(HubDocument::STATUS_UNKNOWN, $response)],
    'removed meanwhile' => [function (MockResponse $response): void {
        earlierRow(HubDocument::STATUS_UNKNOWN);
        mockHubWhileRowChanges(null, $response);
    }],
]);

function arrangeWrite(string $path, MockResponse $response): void
{
    if ($path === 'insert race') {
        mockHubWhileRowAppears(HubDocument::STATUS_FAILED, $response);

        return;
    }

    earlierRow(HubDocument::STATUS_FAILED);
    mockHub($response);
}

function bookExpecting(Throwable $failure): void
{
    try {
        booker()->book(canonicalDocument());
    } catch (Throwable $thrown) {
        expect($thrown)->toBe($failure);

        return;
    }

    test()->fail('Expected the listener\'s own exception.');
}

dataset('write paths', ['update', 'insert race']);

dataset('kept outcomes', [
    'posted' => [fn () => HubMock::createDocument(), HubDocument::STATUS_POSTED],
    'unknown' => [fn () => hubError('upstream_error', 502), HubDocument::STATUS_UNKNOWN],
]);

it('keeps the outcome when a listener throws after the write, and throws it on', function (string $event, string $path, MockResponse $response, string $status): void {
    arrangeWrite($path, $response);

    $failure = new RuntimeException('listener broke');
    $fired = 0;
    HubDocument::{$event}(function (HubDocument $row) use ($failure, &$fired): void {
        if (! $row->wasRecentlyCreated) {
            $fired++;

            throw $failure;
        }
    });

    bookExpecting($failure);

    expect(HubDocument::query()->sole()->status)->toBe($status)
        ->and($fired)->toBe(1)
        ->and(DB::transactionLevel())->toBe(0);
})->with(['updated', 'saved'])->with('write paths')->with('kept outcomes');

it('does not mistake a listener\'s unique violation for an identity collision', function (string $event, string $path, MockResponse $response, string $status): void {
    arrangeWrite($path, $response);

    $failure = new UniqueConstraintViolationException('testing', 'insert into elsewhere', [], new PDOException('UNIQUE constraint failed'));
    $fired = 0;
    HubDocument::{$event}(function (HubDocument $row) use ($failure, &$fired): void {
        if (! $row->wasRecentlyCreated) {
            $fired++;

            throw $failure;
        }
    });

    bookExpecting($failure);

    expect(HubDocument::query()->sole()->status)->toBe($status)
        ->and($fired)->toBe(1);
})->with(['updated', 'saved'])->with('write paths')->with('kept outcomes');

it('does not mistake a listener\'s unique violation for a collision on a refusal', function (string $event, string $status): void {
    arrangeWrite('update', hubError('mapping_failed'));

    $failure = new UniqueConstraintViolationException('testing', 'insert into elsewhere', [], new PDOException('UNIQUE constraint failed'));
    $fired = 0;
    HubDocument::{$event}(function () use ($failure, &$fired): void {
        $fired++;

        throw $failure;
    });

    bookExpecting($failure);

    expect(HubDocument::query()->sole()->status)->toBe($status)
        ->and($fired)->toBe(1);
})->with([
    'updated' => ['updated', HubDocument::STATUS_REJECTED],
    'saved' => ['saved', HubDocument::STATUS_REJECTED],
    'updating' => ['updating', HubDocument::STATUS_FAILED],
    'saving' => ['saving', HubDocument::STATUS_FAILED],
]);

it('lets a listener that throws before the write veto it', function (string $event, string $path, bool $staleChanges): void {
    arrangeWrite($path, HubMock::createDocument());

    $failure = new RuntimeException('not allowed');
    $listen = fn () => HubDocument::{$event}(function (HubDocument $row) use ($failure): void {
        if ($row->exists) {
            throw $failure;
        }
    });

    $booker = new class(app(Qopli::class), app(ResolvesAccountId::class)) extends DocumentBooker
    {
        public Closure $before;

        protected function store(HubDocument $record, array $document, array $outcome): HubDocument
        {
            ($this->before)($record);

            return parent::store($record, $document, $outcome);
        }
    };
    $booker->before = function (HubDocument $record) use ($listen, $staleChanges): void {
        if ($staleChanges && $record->exists) {
            $record->update(['external_number' => 'earlier save']);
        }

        $listen();
    };

    $path === 'insert race' && HubDocument::created($listen);

    try {
        $booker->book(canonicalDocument());
        $thrown = null;
    } catch (Throwable $thrown) {
    }

    expect($thrown)->toBe($failure)
        ->and(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_FAILED);
})->with(['saving', 'updating'])->with('write paths')->with(['clean' => false, 'saved before' => true]);

/** @param  Closure(string): bool  $hits */
function failQueryOnce(Closure $hits, int $times = 1): void
{
    $seen = 0;
    (new HubDocument)->getConnection()->beforeExecuting(function (string $sql) use ($hits, $times, &$seen): void {
        if ($seen < $times && $hits($sql)) {
            $seen++;

            throw new PDOException('Deadlock found when trying to get lock; try restarting transaction');
        }
    });
}

it('tries again after a transient lock error', function (string $path, string $statement, int $times, MockResponse $response, string $status): void {
    arrangeWrite($path, $response);
    $level = fn (): int => (new HubDocument)->getConnection()->transactionLevel();
    failQueryOnce(fn (string $sql): bool => $level() === 1 && str_starts_with($sql, $statement), $times);

    $fired = ['updated' => 0, 'saved' => 0];
    foreach (array_keys($fired) as $event) {
        HubDocument::{$event}(function (HubDocument $row) use ($event, &$fired): void {
            $row->wasRecentlyCreated || $fired[$event]++;
        });
    }

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe($status)
        ->and(HubDocument::query()->sole()->status)->toBe($status)
        ->and($fired)->toBe(['updated' => 1, 'saved' => 1]);
})->with('write paths')->with(['select', 'update'])->with([1, 2])->with('kept outcomes');

it('gives up after three transient lock errors', function (string $path): void {
    arrangeWrite($path, HubMock::createDocument());
    failQueryOnce(fn (string $sql): bool => DB::transactionLevel() === 1 && str_starts_with($sql, 'select'), 3);

    expect(fn () => booker()->book(canonicalDocument()))->toThrow(PDOException::class, 'Deadlock found');
})->with('write paths');

it('writes once more, quietly, when a listener runs into a lock error', function (string $event, string $path, MockResponse $response, string $status): void {
    arrangeWrite($path, $response);

    $failure = new PDOException('Deadlock found when trying to get lock');
    $fired = 0;
    HubDocument::{$event}(function (HubDocument $row) use ($failure, &$fired): void {
        if (! $row->wasRecentlyCreated) {
            $fired++;

            throw $failure;
        }
    });

    bookExpecting($failure);

    expect(HubDocument::query()->sole()->status)->toBe($status)
        ->and($fired)->toBe(1);
})->with(['updated', 'saved'])->with('write paths')->with('kept outcomes');

it('leaves a dead transaction of the caller alone', function (): void {
    arrangeWrite('update', HubMock::createDocument());

    $fired = 0;
    HubDocument::updated(function () use (&$fired): void {
        $fired++;

        throw new PDOException('Deadlock found when trying to get lock');
    });

    $updates = 0;
    DB::listen(function (QueryExecuted $query) use (&$updates): void {
        $updates += str_starts_with($query->sql, 'update') ? 1 : 0;
    });

    expect(fn () => DB::transaction(fn () => booker()->book(canonicalDocument())))->toThrow(DeadlockException::class)
        ->and($fired)->toBe(1)
        ->and($updates)->toBe(1);
});

it('reports a second write that fails too and still throws the listener\'s exception', function (string $path): void {
    Exceptions::fake();
    arrangeWrite($path, HubMock::createDocument());

    $failure = new RuntimeException('listener broke');
    $fired = 0;
    HubDocument::updated(function () use ($failure, &$fired): void {
        $fired++;

        (new HubDocument)->getConnection()->beforeExecuting(function (string $sql): void {
            str_starts_with($sql, 'update') && throw new PDOException('disk full');
        });

        throw $failure;
    });

    bookExpecting($failure);

    Exceptions::assertReportedCount(1);
    expect(Exceptions::reported()[0]->getMessage())->toContain('disk full')
        ->and($fired)->toBe(1)
        ->and(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_FAILED);
})->with('write paths');

it('keeps the attributes a subclass set on the record before storing', function (string $path, ?string $error): void {
    Schema::table((new HubDocument)->getTable(), function (Blueprint $table): void {
        $table->string('note')->nullable();
    });

    $booker = new class(app(Qopli::class), app(ResolvesAccountId::class)) extends DocumentBooker
    {
        protected function store(HubDocument $record, array $document, array $outcome): HubDocument
        {
            $record->note = 'from the subclass';
            $record->status = 'draft';
            $record->error = 'draft';

            return parent::store($record, $document, $outcome);
        }
    };

    $response = $error === null ? HubMock::createDocument() : hubError($error, 502);

    if ($path === 'removed meanwhile') {
        earlierRow(HubDocument::STATUS_FAILED);
        mockHubWhileRowChanges(null, $response);
    } else {
        arrangeWrite($path, $response);
    }

    if ($path === 'update retried') {
        failQueryOnce(fn (string $sql): bool => str_starts_with($sql, 'update'));
    }

    $booker->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($row->note)->toBe($path === 'insert race' ? null : 'from the subclass')
        ->and($row->status)->toBe($error === null ? HubDocument::STATUS_POSTED : HubDocument::STATUS_UNKNOWN)
        ->and($row->error)->toBe($error);
})->with(['update', 'update retried', 'insert race', 'removed meanwhile'])->with(['posted' => null, 'unknown' => 'upstream_error']);

it('lets a created listener update the row that was inserted again', function (): void {
    earlierRow(HubDocument::STATUS_FAILED, ['external_number' => 'old']);
    mockHubWhileRowChanges(null, hubError('upstream_error', 502));
    earlierRow(HubDocument::STATUS_FAILED, ['external_id' => 'other']);

    $originalId = 'unset';
    HubDocument::creating(function (HubDocument $row) use (&$originalId): void {
        $originalId = $row->getOriginal('id');
    });
    HubDocument::created(function (HubDocument $row): void {
        HubDocument::withoutEvents(fn () => $row->update(['external_number' => 'from listener']));
    });

    booker()->book(canonicalDocument());

    expect($originalId)->toBeNull()
        ->and(HubDocument::query()->sole()->external_number)->toBe('from listener')
        ->and(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_UNKNOWN);
});

it('fires no listener again when the commit runs into a lock error', function (string $path, MockResponse $response, string $status): void {
    arrangeWrite($path, $response);
    $seen = 0;
    Event::listen(TransactionCommitting::class, function () use (&$seen): void {
        if ($seen++ === 0) {
            throw new PDOException('Deadlock found when trying to get lock');
        }
    });

    $fired = [];
    foreach (['saving', 'updating', 'updated', 'saved'] as $event) {
        HubDocument::{$event}(function (HubDocument $row) use ($event, &$fired): void {
            if ($row->exists && ! $row->wasRecentlyCreated) {
                $fired[] = $event;
            }
        });
    }

    $record = booker()->book(canonicalDocument());

    expect($record->status)->toBe($status)
        ->and(HubDocument::query()->sole()->status)->toBe($status)
        ->and($fired)->toBe(['saving', 'updating', 'updated', 'saved']);
})->with('write paths')->with('kept outcomes');

it('carries nothing of a failed attempt into a later one', function (): void {
    earlierRow(HubDocument::STATUS_FAILED, ['external_number' => 'loaded']);
    mockHubWhileRowChanges(['external_number' => 'first attempt'], hubError('upstream_error', 502));

    $seen = 0;
    Event::listen(TransactionCommitting::class, function () use (&$seen): void {
        if ($seen++ === 0) {
            throw new PDOException('Deadlock found when trying to get lock');
        }
    });

    $deleting = false;
    (new HubDocument)->getConnection()->beforeExecuting(function (string $sql) use (&$seen, &$deleting): void {
        if ($seen === 1 && ! $deleting && str_starts_with($sql, 'select')) {
            $deleting = true;
            HubDocument::query()->toBase()->delete();
        }
    });

    $record = booker()->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($row->external_number)->toBe('loaded')
        ->and($row->status)->toBe(HubDocument::STATUS_UNKNOWN)
        ->and($record->is($row))->toBeTrue();
});

it('tries the quiet write again after a transient lock error', function (string $path): void {
    arrangeWrite($path, HubMock::createDocument());

    $failure = new RuntimeException('listener broke');
    HubDocument::updated(function () use ($failure): void {
        failQueryOnce(fn (string $sql): bool => DB::transactionLevel() === 1 && str_starts_with($sql, 'select'), 2);

        throw $failure;
    });

    bookExpecting($failure);

    expect(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_POSTED);
})->with('write paths');

it('throws a listener\'s unique violation on when the write also moved the identity', function (string $event): void {
    earlierRow(HubDocument::STATUS_FAILED, ['type' => 'credit_note']);
    mockHub(HubMock::createDocument());

    $failure = new UniqueConstraintViolationException('testing', 'insert into elsewhere', [], new PDOException('UNIQUE constraint failed'));
    HubDocument::{$event}(function () use ($failure): void {
        throw $failure;
    });

    bookExpecting($failure);

    expect(HubDocument::query()->sole()->status)->toBe(HubDocument::STATUS_POSTED)
        ->and(HubDocument::query()->sole()->type)->toBe('sales_invoice');
})->with(['updated', 'saved']);

it('throws that violation on even when the second write fails', function (): void {
    Exceptions::fake();
    earlierRow(HubDocument::STATUS_FAILED, ['type' => 'credit_note']);
    mockHub(HubMock::createDocument());

    $failure = new UniqueConstraintViolationException('testing', 'insert into elsewhere', [], new PDOException('UNIQUE constraint failed'));
    HubDocument::updated(function () use ($failure): void {
        (new HubDocument)->getConnection()->beforeExecuting(function (string $sql): void {
            str_starts_with($sql, 'update') && throw new PDOException('disk full');
        });

        throw $failure;
    });

    bookExpecting($failure);

    Exceptions::assertReportedCount(1);
});

it('leaves the insert winner\'s own columns alone when a listener fills them on the loser', function (string $event, MockResponse $response, string $status): void {
    Schema::table((new HubDocument)->getTable(), function (Blueprint $table): void {
        $table->string('note')->nullable();
    });

    app(HubConnector::class)->withMockClient(new MockClient([
        CreateDocumentRequest::class => function () use ($response): MockResponse {
            HubDocument::withoutEvents(fn () => earlierRow(HubDocument::STATUS_FAILED));
            HubDocument::query()->toBase()->update(['note' => 'from the winner']);

            return $response;
        },
    ]));

    HubDocument::{$event}(function (HubDocument $row): void {
        $row->note ??= 'from the listener';
    });

    booker()->book(canonicalDocument());
    $row = HubDocument::query()->sole();

    expect($row->note)->toBe('from the winner')
        ->and($row->status)->toBe($status);
})->with(['creating', 'saving'])->with('kept outcomes');
