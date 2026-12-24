<?php

declare(strict_types=1);

use Qopli\SdkLaravel\Exceptions\AuthenticationException;
use Qopli\SdkLaravel\Exceptions\HubException;
use Qopli\SdkLaravel\Exceptions\NotFoundException;
use Qopli\SdkLaravel\Exceptions\PurchaseInFlight;
use Qopli\SdkLaravel\Exceptions\ValidationException;
use Qopli\SdkLaravel\Qopli;
use Qopli\SdkLaravel\Resources\Finding;
use Qopli\SdkLaravel\Testing\HubMock;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

const ACCOUNT = 'tenant-1';

afterEach(function (): void {
    MockClient::destroyGlobal();
});

/** @return array<string, mixed> */
function mockedBody(MockResponse $response): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) $response->body(), true, flags: JSON_THROW_ON_ERROR);

    return $decoded;
}

it('answers every accounting read from the captured fixtures', function (): void {
    MockClient::global(HubMock::accounting());

    $accounting = app(Qopli::class)->accounting();

    expect($accounting->capabilities(ACCOUNT))->toBe(HubMock::fixture('capabilities'))
        ->and($accounting->referenceData(ACCOUNT))->toBe(HubMock::fixture('reference-data'))
        ->and($accounting->mapping(ACCOUNT))->toBe(HubMock::fixture('mapping'));

    expect($accounting->documents(['type' => 'sales_invoice'], ACCOUNT)->items)
        ->toBe(HubMock::fixture('documents')['data']);
});

it('serves collection reads as pages that keep their cursor', function (): void {
    MockClient::global(HubMock::accounting());

    $accounting = app(Qopli::class)->accounting();

    $ledger = $accounting->ledgerAccounts([], ACCOUNT);
    expect($ledger->hasMore())->toBeTrue()
        ->and($ledger->nextCursor)->toBe(HubMock::fixture('ledger-accounts')['next_cursor']);

    expect($accounting->customers([], ACCOUNT)->hasMore())->toBeFalse()
        ->and($accounting->suppliers([], ACCOUNT)->items)->toBe(HubMock::fixture('suppliers')['data'])
        ->and($accounting->bankStatements([], ACCOUNT)->items)->toBe([]);
});

it('distinguishes a clean validation from one with findings', function (): void {
    MockClient::global(HubMock::accounting());

    $clean = app(Qopli::class)->accounting()->validateDocument(['type' => 'sales_invoice'], ACCOUNT);

    expect($clean['valid'])->toBeTrue()
        ->and($clean['findings'])->not->toBe([])
        ->and($clean['summary']['errors'])->toBe(0);

    $failing = mockedBody(HubMock::validateDocument(valid: false));

    expect($failing['valid'])->toBeFalse()
        ->and($failing['summary']['errors'])->toBeGreaterThan(0)
        ->and(array_column($failing['findings'], 'severity'))->toContain('error');
});

it('carries the blocking flag Hub decides, not one derived from severity', function (): void {
    $failing = mockedBody(HubMock::validateDocument(valid: false));

    $blocking = [];

    foreach ($failing['findings'] as $finding) {
        $blocking[$finding['code']] = Finding::isBlocking($finding);
    }

    expect($blocking['exact.vat_code.unmapped'])->toBeTrue()
        ->and($blocking['exact.relation.new'])->toBeFalse()
        ->and($failing['summary']['blocking'])->toBe(2);
});

it('books a document and replays the same key onto the same booking', function (): void {
    MockClient::global(['*/v1/accounting/documents' => HubMock::createDocument()]);

    $document = ['type' => 'sales_invoice', 'external_id' => 'invoice-1'];

    $booked = app(Qopli::class)->accounting()->createDocument(
        $document,
        idempotencyKey: $document['external_id'],
        accountId: ACCOUNT,
    );

    $replayed = app(Qopli::class)->accounting()->createDocument(
        $document,
        idempotencyKey: $document['external_id'],
        accountId: ACCOUNT,
    );

    expect($booked['status'])->toBe('posted')
        ->and($booked['external_ref'])->not->toBeNull()
        ->and($replayed)->toBe($booked);
});

it('answers a booking with the list read when the map has no room for both', function (): void {
    MockClient::global(HubMock::accounting());

    $booked = app(Qopli::class)->accounting()->createDocument(
        ['type' => 'sales_invoice', 'external_id' => 'invoice-1'],
        idempotencyKey: 'invoice-1',
        accountId: ACCOUNT,
    );

    expect($booked)->toBe(HubMock::fixture('documents'))
        ->and($booked)->not->toBe(HubMock::fixture('create-document'));
});

it('reports what a re-sync pulled', function (): void {
    MockClient::global(HubMock::accounting());

    expect(app(Qopli::class)->accounting()->sync([], ACCOUNT))
        ->toBe(HubMock::fixture('sync'));
});

it('maps the captured error envelopes to the documented exceptions', function (): void {
    $cases = [
        [HubMock::unauthenticated(), AuthenticationException::class],
        [HubMock::notFound(), NotFoundException::class],
        [HubMock::invalidQuery(), ValidationException::class],
    ];

    foreach ($cases as [$response, $expected]) {
        MockClient::destroyGlobal();
        MockClient::global(['*/v1/accounting/capabilities' => $response]);

        expect(fn () => app(Qopli::class)->accounting()->capabilities(ACCOUNT))->toThrow($expected);
    }
});

it('serves each factory from its own fixture, with the captured status', function (): void {
    $factories = [
        'capabilities' => [HubMock::capabilities(), 200],
        'reference-data' => [HubMock::referenceData(), 200],
        'mapping' => [HubMock::mapping(), 200],
        'documents' => [HubMock::documents(), 200],
        'ledger-accounts' => [HubMock::ledgerAccounts(), 200],
        'tax-codes' => [HubMock::taxCodes(), 200],
        'customers' => [HubMock::customers(), 200],
        'suppliers' => [HubMock::suppliers(), 200],
        'bank-statements-empty' => [HubMock::bankStatements(), 200],
        'create-document' => [HubMock::createDocument(), 201],
        'create-document-with-warnings' => [HubMock::createDocumentWithWarnings(), 201],
        'sync' => [HubMock::sync(), 200],
        'validate-clean' => [HubMock::validateDocument(), 200],
        'validate-findings' => [HubMock::validateDocument(valid: false), 200],
        'error-unauthenticated' => [HubMock::unauthenticated(), 401],
        'error-not-found' => [HubMock::notFound(), 404],
        'error-invalid-query' => [HubMock::invalidQuery(), 400],
        'itheorie-courses' => [HubMock::itheorieCourses(), 200],
        'itheorie-course' => [HubMock::itheorieCourse(), 200],
        'itheorie-purchase' => [HubMock::itheoriePurchase(), 200],
        'itheorie-purchase-in-flight' => [HubMock::itheoriePurchaseInFlight(), 409],
        'itheorie-student' => [HubMock::itheorieStudent(), 200],
        'extraction-profile-version' => [HubMock::extractionProfileVersion(), 201],
        'extraction-run' => [HubMock::extractionRun(), 202],
        'extraction-run-show' => [HubMock::extractionRunShow(), 200],
        'connection' => [HubMock::connection(), 201],
        'account-active' => [HubMock::accountActive(), 200],
        'account-inactive' => [HubMock::accountInactive(), 200],
        'account-erased' => [HubMock::accountErased(), 200],
        'mail-sent' => [HubMock::mailSent(), 202],
        'mailbox-not-enabled' => [HubMock::mailboxNotEnabled(), 422],
        'identity-providers' => [HubMock::identityProviders(), 200],
        'identity-session' => [HubMock::identitySession(), 200],
        'identity-exchange' => [HubMock::identityExchange(), 200],
        'identity-invalid-code' => [HubMock::invalidIdentityCode(), 400],
    ];

    $served = [];

    foreach ($factories as $fixture => [$response, $status]) {
        expect(mockedBody($response))->toBe(HubMock::fixture($fixture))
            ->and($response->status())->toBe($status);

        $served[] = $fixture;
    }

    $shipped = array_map(
        fn (string $path): string => basename($path, '.json'),
        (array) glob(dirname((new ReflectionClass(HubMock::class))->getFileName()).'/fixtures/*.json'),
    );

    sort($shipped);
    sort($served);

    expect($shipped)->toBe($served);
});

it('refuses a fixture name it does not ship', function (): void {
    expect(fn () => HubMock::fixture('not-a-fixture'))
        ->toThrow(HubException::class);
});

it('answers every itheorie read from the captured fixtures', function (): void {
    MockClient::global(HubMock::itheorie());

    $itheorie = app(Qopli::class)->itheorie();

    expect($itheorie->courses())->toBe(HubMock::fixture('itheorie-courses'))
        ->and($itheorie->course('01GC7ABB22TT7Y6883YPVHFCG5'))->toBe(HubMock::fixture('itheorie-course'))
        ->and($itheorie->purchase('01KC6P19PXV5RXM70B6BX78KR4'))->toBe(HubMock::fixture('itheorie-purchase'))
        ->and($itheorie->student('ABCD1234'))->toBe(HubMock::fixture('itheorie-student'))
        ->and($itheorie->studentDetailed('ABCD1234'))->toBe(HubMock::fixture('itheorie-student'));
});

it('serves a conflicted purchase as the exception a consumer has to handle', function (): void {
    MockClient::global(['*/v1/itheorie/purchases*' => HubMock::itheoriePurchaseInFlight()]);

    expect(fn () => app(Qopli::class)->itheorie()->createPurchase(['course' => 'c-1'], 'order-4711'))
        ->toThrow(PurchaseInFlight::class);
});

it('answers every extraction call from the captured fixtures', function (): void {
    MockClient::global(HubMock::extraction());

    $extraction = app(Qopli::class)->extraction();

    expect(app(Qopli::class)->connections()->create(42, 'extraction'))->toBe(HubMock::fixture('connection'))
        ->and($extraction->putProfileVersion('timesheet', 1, ['type' => 'object']))->toBe(HubMock::fixture('extraction-profile-version'))
        ->and($extraction->runText('timesheet', 1, 'Fatima ma 8', 'run-1', ACCOUNT))->toBe(HubMock::fixture('extraction-run'))
        ->and($extraction->runFile('timesheet', 1, '%PDF-1.7', 'weekstaat.pdf', 'run-2', ACCOUNT))->toBe(HubMock::fixture('extraction-run'))
        ->and($extraction->getRun('01JABCD5X7Q2M9V3R8T6W4N1KZ', ACCOUNT))->toBe(HubMock::fixture('extraction-run-show'));
});

it('answers a mail send from the captured fixture', function (): void {
    MockClient::global(HubMock::mail());

    $message = ['to' => ['ouder@example.com'], 'subject' => 'Rooster', 'body' => ['content_type' => 'text', 'content' => 'Hoi']];

    expect(app(Qopli::class)->mail()->send($message, 'message-42', ACCOUNT))
        ->toBe(HubMock::fixture('mail-sent'));
});

it('serves a mailbox without exchange as a validation error with its own code', function (): void {
    MockClient::global(['*/v1/mail/send' => HubMock::mailboxNotEnabled()]);

    $message = ['to' => ['ouder@example.com'], 'subject' => 'Rooster', 'body' => ['content_type' => 'text', 'content' => 'Hoi']];

    expect(fn () => app(Qopli::class)->mail()->send($message, 'message-42', ACCOUNT))
        ->toThrow(fn (ValidationException $e) => expect($e->error)->toBe('mailbox_not_enabled'));
});

it('answers every identity call from the fixtures', function (): void {
    MockClient::global(HubMock::identity());

    $identity = app(Qopli::class)->identity();

    expect($identity->providers())->toBe(HubMock::fixture('identity-providers'))
        ->and($identity->startSession('microsoft', 'https://school-a.planny.nl/sso/return', 'state-123'))->toBe(HubMock::fixture('identity-session'))
        ->and($identity->exchange('code-1'))->toBe(HubMock::fixture('identity-exchange'));
});

it('serves a spent identity code with its own error code', function (): void {
    MockClient::global(['*/v1/identity/exchange' => HubMock::invalidIdentityCode()]);

    expect(fn () => app(Qopli::class)->identity()->exchange('code-1'))
        ->toThrow(fn (HubException $e) => expect($e->error)->toBe('invalid_identity_code')->and($e->status)->toBe(400));
});

it('walks a departing customer through inactive, back to active, and erased', function (): void {
    MockClient::global(HubMock::accounts());

    $accounts = app(Qopli::class)->accounts();

    $active = ['external_id' => 'tenant-1', 'status' => 'active', 'deactivated_at' => null, 'erase_at' => null, 'erased_at' => null];

    expect($accounts->status(ACCOUNT))->toBe($active)
        ->and($accounts->deactivate(ACCOUNT))->toBe([
            'external_id' => 'tenant-1',
            'status' => 'inactive',
            'deactivated_at' => '2027-01-10T08:30:00+00:00',
            'erase_at' => '2027-04-10T08:30:00+00:00',
            'erased_at' => null,
        ])
        ->and($accounts->reactivate(ACCOUNT))->toBe($active);

    MockClient::destroyGlobal();
    MockClient::global(['*/v1/account' => HubMock::accountErased()]);

    expect($accounts->status(ACCOUNT))->toBe([
        'external_id' => 'tenant-1',
        'status' => 'erased',
        'deactivated_at' => '2027-01-10T08:30:00+00:00',
        'erase_at' => '2027-04-10T08:30:00+00:00',
        'erased_at' => '2027-04-11T03:20:00+00:00',
    ]);
});
