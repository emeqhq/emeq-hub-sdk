# Qopli SDK for Laravel

Laravel 13 consumer client for the Qopli `/v1` API (Saloon v4).

**Provider-agnostic:** new Hub partners (Moneybird, …) appear via
`Qopli::integrations()->list()` and `Qopli::oauth()->init($provider, …)` without an
SDK release. Partner wire stays in the Hub + `emeq/*-api` packages — this SDK
does **not** expose per-partner pass-through.

Payload shapes, OAuth UX, and OpenAPI live in the Hub docs — see
[Further reading](#further-reading). This README covers install, call sites and
the API surface; webhook wiring lives in [`docs/webhooks.md`](docs/webhooks.md).

## Install

```bash
composer config repositories.qopli-sdk-laravel vcs https://github.com/emeqhq/qopli-sdk-laravel.git
composer require qopli/sdk-laravel:^0.40
```

```bash
php artisan qopli:install
# or publish selectively:
php artisan vendor:publish --tag=qopli-config
php artisan vendor:publish --tag=qopli-migrations
```

```env
QOPLI_BASE=https://api.qopli.nl
QOPLI_PAT=your-sanctum-pat
QOPLI_TIMEOUT=30
QOPLI_WEBHOOK_SECRET=shared-with-hub-consumer-callback-secret
# Opt-in BFF routes (default off) — enable + tune middleware to your guard
QOPLI_ROUTES=true
QOPLI_ROUTES_PREFIX=api
# Default when unset: api,auth:sanctum,throttle:60,1 — this var is comma-split,
# so use a named limiter (throttle:hub) if you override it.
QOPLI_ROUTES_MIDDLEWARE=api,auth:sanctum
# Cache store for webhook dedupe locks. Empty = default store (must support locks).
QOPLI_WEBHOOK_LOCK_STORE=redis
# How long one delivery may hold that lock.
QOPLI_WEBHOOK_LOCK_SECONDS=30
# Relative path on YOUR host only (no https://…). Empty = omit return_url.
QOPLI_OAUTH_RETURN_PATH=/settings/integrations?oauth=1
# Booking documents? See "Booking documents" below.
QOPLI_BOOKING_CONNECTION=
QOPLI_BOOKING_LOCK_STORE=redis
```

### Checklist

1. Publish config + migrations (`qopli:install` or tags above).
2. Set `QOPLI_*` in `.env`.
3. Bind `ResolvesAccountId` (`accountId()` + `displayName()`).
4. Receiving Hub webhooks? Bind `ResolvesWebhookAccount`, register the route and
   migrate `webhook_calls` — [`docs/webhooks.md`](docs/webhooks.md). The package
   does **not** auto-run migrations. Hub webhooks need that binding: without
   it the `qopli` route throws `MissingConfigurationException` and answers 5xx,
   so Hub retries the delivery. An app that receives no Hub webhooks needs no
   binding; its own `webhook-client` routes keep working.
5. Booking documents? Migrate `hub_documents` onto the database that holds them
   and set `qopli.booking.connection` when that is not your default —
   [Booking documents](#booking-documents).
6. Run `php artisan qopli:doctor` — see [Checking the wiring](#checking-the-wiring).

### Checking the wiring

```bash
php artisan qopli:doctor          # configuration only, no network
php artisan qopli:doctor --ping   # also calls Hub with the configured PAT
```

It reads exactly what this application booted with and reports per check:
base URL and PAT, request timeout, both lock stores and their windows —
by taking and releasing a throwaway lock, so the `database` store missing its
`cache_locks` table fails here instead of at the first booking —
`ResolvesAccountId` / `ResolvesWebhookAccount` bindings, the `hub_documents`
table (and whether it carries the trace and accounting-change columns) on the
connection `qopli.booking.connection` names, the `webhook-client` entry and its
signing secret, `webhook_calls` on the default connection, the BFF middleware
stack and the OAuth return path.

Exit code is non-zero when a check **fails**; warnings do not fail the command.
A warning means the feature that check covers is off or unmigrated — fine when
this app does not use it, a missing deploy step when it does.

One thing it cannot see: in a multi-database application `webhook_calls` must
also exist on the connection `ResolvesWebhookAccount::prepare()` binds, and the
command can only inspect the default connection. Check that one yourself —
[`docs/webhooks.md`](docs/webhooks.md).

The package registers auth-protected routes when `QOPLI_ROUTES=true`
(default `false`). Middleware must be non-empty **and carry an `auth`-family
entry** — exactly `auth`, `auth:*` or `auth.basic` (case-sensitive;
`auth.session` does not count). Otherwise boot fails. If your auth middleware is
named something else (`tenant.auth`), set `qopli.routes.allow_unauthenticated` to
`true` to declare that deliberate.

| Method | Path | Action |
|---|---|---|
| `GET` | `/{prefix}/integrations` | optional: list providers + status |
| `POST` | `/{prefix}/integrations/connect-session` | mint Hub hosted `/connect` URL; optional body `provider` |

**Recommended UX:** one button that `POST`s `connect-session` and redirects to
`url`. To open the page at one provider, send `{"provider": "microsoft"}`. Hub
checks that the consumer can connect it and answers 422 otherwise; the route
itself only checks that it is a string of at most 64 characters. Users manage every provider (connect / disconnect / status) on Hub —
do not re-implement per-provider OAuth in your app. Use `Qopli::oauth()` /
`Qopli::connections()` only for server-side automation.

Set `QOPLI_OAUTH_RETURN_PATH` to a path on **your** host (or leave empty).
The SDK never assumes an app-specific URL.

## Account binding

Bind your tenant → Hub `external_id` server-side:

```php
use Qopli\SdkLaravel\Contracts\ResolvesAccountId;

class HubAccountIdResolver implements ResolvesAccountId
{
    public function accountId(): string
    {
        return (string) current_tenant_id(); // your app
    }

    public function displayName(): ?string
    {
        return current_tenant_name(); // null is fine — Hub names the account
    }
}

// AppServiceProvider
$this->app->bind(ResolvesAccountId::class, HubAccountIdResolver::class);
```

Optionally bind `ResolvesConnectSessionContext` to send the connect page your
`categories`, a `mode` (`manage` / `view`) and the `actor` for the logged-in
user. Throw from it (e.g. `abort(403)`) to deny the session. Unbound, the
connect-session route sends none of them.

Return `capabilities` (such as `['mail.send']`) to choose which rights the
connection asks for. Left out, Hub asks for every connectable capability. Only
this hook sets them: a `capabilities` field in the browser request is ignored.
Hub checks them against the chosen provider, or against every connectable
provider when none is chosen, and an unknown one reaches the browser as 422
with `error: "unsupported_capability"`.

```php
use Qopli\SdkLaravel\Contracts\ResolvesConnectSessionContext;
use Illuminate\Contracts\Auth\Authenticatable;

class HubConnectSessionContext implements ResolvesConnectSessionContext
{
    public function context(?Authenticatable $user): array
    {
        return [
            'categories' => [['key' => 'fuel', 'label' => 'Brandstof', 'type' => 'expense']],
            'mode' => $user?->can('manage-integrations') ? 'manage' : 'view',
            'actor' => ['name' => $user->name, 'email' => $user->email],
            'capabilities' => ['mail.send'],
        ];
    }
}
```

## Inbound Hub webhooks

Spatie `webhook-client` bases live in the SDK; apps only wire tenancy + handlers.
One published file: `config/qopli.php` — at boot the package upserts the Hub entry
into Spatie’s `webhook-client.configs` from `qopli.webhook.*`. Listen for these
rather than cargo-culting empty profile/job subclasses:

| Event | When |
|---|---|
| `HubWebhookReceived` | Every accepted envelope (before per-event hooks) |
| `HubConnectionRevoked` | `connection.revoked` |
| `HubWebhookHandled` | An event your job's `handles()` claims |
| `HubWebhookIgnored` | Any other canonical event (default: log only) |

Override `handles(): array` on a `ProcessHubWebhookJob` subclass to name the
`HubWebhookEvent` cases you act on, and `onEvent()` to act on them — cleaner
than claiming an event inside `onIgnored()` before calling `parent::`.

Wiring, multi-DB connection placement (**gets this wrong and it fails
silently**), and deduplication: [`docs/webhooks.md`](docs/webhooks.md).

## Booking documents

`Qopli::accounting()->createDocument()` is the raw call. Everything below it —
the ledger, the retry policy, the backlog, the batch loop — ships here, and
three interfaces are what you implement.

| You write | The SDK takes over |
|---|---|
| a mapper: your model → canonical document | `DocumentBooker` — lock, send, classify, record |
| `ResolvesBookableDocument` — find, authorise, map | `BookingRunner` — check / book, one or a batch |
| `ProvidesBacklogSources` — your tables → nine columns | `BacklogRepository` — join, filter, sort, page, summarise |

Nothing here knows your data model, and nothing in your app has to know Hub's
retry rules.

### Booking one document

```php
use Qopli\SdkLaravel\Booking\BookingOutcome;
use Qopli\SdkLaravel\Booking\DocumentBooker;

$record = app(DocumentBooker::class)->book(
    $this->mapper->toDocument($invoice),      // your mapping, your models
    attachments: fn () => [$this->pdf->render($invoice)],
);

$outcome = BookingOutcome::from($record);     // booked / refused / needs a human
```

Call `book()` outside your own database transaction. On MySQL a caller's
transaction can deadlock or time out on the ledger's locks and roll back a
posting; see the 0.35.0 known limits in the changelog.

Mapping stays in your app: what a sales invoice looks like is your data model.
Throw `Qopli\SdkLaravel\Exceptions\DocumentNotBookable` from your mapper for
documents that can never be sent (a draft, a missing party) — nothing is sent
and nothing is recorded.

`party.kind` (`company` | `person`) and `party.external_id` are required; an
optional `party.relation_id` pins the resolved relation and skips Hub's
matching ladder entirely. There is no flag for "create the relation if it does
not exist" — Hub decides that deterministically and reports what it did in
`warnings[]` on the posted record (`relation.created`, `relation.matched_by_name`,
`relation.name_differs`, `relation.relinked`), reachable as `$record->warnings`
and, once resolved, `$outcome->warnings`.

That list is Hub's, not this package's: warnings are passed through unread, so a
code Hub adds arrives without an SDK release. Treat an unknown `code` as
something to show rather than something to drop — `relation.relinked` is exactly
what the previous release would have swallowed.

Rules the ledger encodes, and the reason it exists rather than asking Hub every
time ([ADR-0003](docs/adr/0003-the-booking-ledger-lives-in-the-consumer.md)):

| Hub answered | Ledger | Retry |
|---|---|---|
| `201` | `posted` + `external_ref` / `external_number` | never — a correction is a credit note |
| `upstream_rejected`, `mapping_failed` | `rejected` | only after fixing the document |
| `document_already_posted`, `idempotency_key_reuse` | `unknown` | no, check the bookkeeping by hand |
| any other Hub error | `failed` (reported) | after fixing the cause |
| `429`, `provider_disabled` (`5xx`) | `unavailable`, and throws `BookingTemporarilyUnavailable` | yes, same key |
| any other `5xx`, `408` | `unknown` (reported) | not automatically; check the bookkeeping by hand |
| `idempotency_request_in_progress`, `document_sync_in_progress` | **no row** — throws `BookingAlreadyInProgress` | yes, once the run in front finishes |
| transport dropped mid-send | `unknown` (reported) | not automatically; check the bookkeeping by hand |

"No row" and "a row saying failed" mean different things to the next run. That
is the whole retry policy.

An `unknown` row means nobody knows whether the document landed, and
`$outcome->needsManualCheck` is true for it. When the answer was lost (a dropped
send, a `5xx` or a `408`), a person can offer the same document again unchanged:
Hub replays the response it stored against that idempotency key, and once that
has expired its per-connection guard recognises the document by content
fingerprint and answers `deduplicated` instead of booking it twice. Change the
content in between and you get `document_already_posted`: the row stays
`unknown`, and a correction is a credit note. Nothing retries this for you: only
your app knows the document is unchanged.

A later answer never erases what the ledger already knows. Only another posting
replaces a `posted` row, unless the bookkeeping deleted that document. A `429`,
a `provider_disabled` or an attachment that fails to render leaves an `unknown`
row as it is; the caller still gets that answer. If the attachment failed, the
returned record says `failed` while the stored row stays `unknown`.

### Retrying under load

`BookingTemporarilyUnavailable`, `BookingAlreadyInProgress` and both outcome
types carry `retryAfter` — the seconds Hub asked you to wait, taken from its
`Retry-After` header. Honour it. Hub rate-limits per consumer, so a fleet that
retries on a fixed interval synchronises itself into one throttled herd.

The SDK deliberately does not retry inside the call: waiting there pins a PHP
worker for the duration. Retry from a queue instead.

```php
class BookDocumentJob implements ShouldQueue
{
    public int $tries = 5;

    public function handle(BookingRunner $runner): void
    {
        $outcome = $runner->bookOne('invoice', $this->uuid);

        if ($outcome->mayRetry()) {
            $this->release($outcome->retryAfter ?? $this->backoffSeconds());
        }
    }
}
```

`mayRetry()` is true only for 503 — the answers that say nothing about your
document. A 422 or 502 must not be retried blindly.

### Booking from a controller

Implement `ResolvesBookableDocument` once — find the record, authorise it, map
it — and `BookingRunner` answers for one document or a batch:

```php
use Qopli\SdkLaravel\Booking\BookableDocument;
use Qopli\SdkLaravel\Booking\Contracts\ResolvesBookableDocument;
use Qopli\SdkLaravel\Exceptions\DocumentNotAuthorized;

class BookableDocuments implements ResolvesBookableDocument
{
    public function resolve(string $module, string $id): BookableDocument
    {
        $invoice = Invoice::where('uuid', $id)->firstOrFail();   // ModelNotFoundException → 404

        if ($request->user()->cannot('book', $invoice)) {
            throw new DocumentNotAuthorized;                     // → 403
        }

        return new BookableDocument(
            $this->mapper->toDocument($invoice),                 // DocumentNotBookable → 422
            attachments: fn () => [$this->pdf->render($invoice)],
        );
    }
}
```

```php
$outcome = app(BookingRunner::class)->bookOne('invoice', $uuid);
$results = app(BookingRunner::class)->book($request->documents());   // stops on its time budget
$checks  = app(BookingRunner::class)->check($request->documents());  // free, catches most refusals
```

A batch stops once `qopli.booking.batch_seconds` is spent and returns fewer
results than asked. Repeat with the remainder — safe, because an already-posted
document is never sent twice.

A batch also stops at the first `429`. Every document from that one on comes
back with `$outcome->rateLimited` true, status `503` and `retryAfter` (Hub's
`Retry-After`, or 60 seconds without one). The documents after it are not
checked and not sent; each still fires `DocumentBookingFailed` with that
`rateLimited` outcome, so you get one event per requested document. Retry them
all after the wait: each document is sent under the same
`Idempotency-Key` again, so a retry never books one twice.

Routes, request validation and your response envelope stay yours; the SDK ships
`Booking\Resources\*` and `Backlog\Resources\*` for the payload shapes.

### The backlog

"Which of my documents are not booked yet" is a join over your own tables, which
Hub cannot participate in. Implement `ProvidesBacklogSources` — return one query
per module with the nine columns the interface names, excluding posted documents
with `PostedDocuments::excluding()` — and:

```php
$page    = app(BacklogRepository::class)->paginate($filters);  // rows carry hub_document
$summary = app(BacklogRepository::class)->summary($filters);   // whole filter, not the page
```

Filters: `search_term`, `start_date`, `end_date`, `modules`, `status`,
`direction`, `min_amount`, `max_amount`, `sort_by`, `order`, `page_length`,
`accounting_changed`. Validate `sort_by` / `direction` / `status` against
`BacklogRepository::SORTS`, `::DIRECTIONS` and `BacklogStatus::all()`, and
`page_length` against `::MAX_PAGE_LENGTH`.

A document the bookkeeping changed after this consumer booked it — an
`accounting.*.changed` webhook naming a document already `posted` — belongs
back in the backlog even though `PostedDocuments::excluding()` would otherwise
drop it: `excluding()` only drops a posted document while
`accounting_changed_at` is still null. `accounting_changed: true` filters to
exactly those; it composes with `status` rather than replacing it (a changed
document is `posted` *and* changed, not a `BacklogStatus` case), so pass it
without a `status` filter to see them. The summary carries a matching
`accounting_changed` count, a sibling of `by_status`, and every row exposes
`accounting_changed_at` (ISO 8601) / `accounting_change_action` directly —
no need to read into `booking` for the marker.

Nothing to wire for the marker itself: `AccountingChangeRecorder` listens for
`HubWebhookReceived` and writes those columns when a change event names a
document this consumer posted. It joins on `external_ref` — the provider's own
id, which Hub returns when you book and repeats as `entity_id` on the event —
scoped to the account, and it ignores the echo of your own write so a booking
does not badge itself seconds later.

```env
# Off if you write the columns yourself. Off also means the filter stays empty.
QOPLI_BOOKING_RECORD_ACCOUNTING_CHANGES=true
# How long after a booking a change still counts as that write's echo.
QOPLI_BOOKING_ECHO_WINDOW_SECONDS=300
```

A ledger without the three columns — a consumer that books nothing, or one on a
stub from before 0.18 — is left alone rather than failing the delivery.

### Watching a booking happen

`BookingRunner` announces every attempt, so an activity log or an audit trail is
written once instead of at each call site:

| Event | When |
|---|---|
| `DocumentBooked` | the document reached the bookkeeping |
| `DocumentBookingFailed` | every other outcome — refused, unauthorised, missing, upstream error, undecided |

Both carry `module`, `id`, the `BookingOutcome`, and whatever your
`ResolvesBookableDocument` hung on the `BookableDocument` as `subject`:

```php
return new BookableDocument($this->mapper->toDocument($invoice), subject: $invoice);
```

Without it a listener has to find and authorise the record a second time just to
name it. `DocumentBookingFailed` covers outcomes that are not alike — read
`$outcome->status` and `$outcome->mayRetry()` rather than treating a 422 like a
503. `check()` announces nothing: it books no document.

### Configuration

```env
# Connection holding hub_documents. Empty = your default connection.
QOPLI_BOOKING_CONNECTION=tenant
# Cache store serializing attempts on one document. Empty = default (must lock).
QOPLI_BOOKING_LOCK_STORE=redis
QOPLI_BOOKING_LOCK_SECONDS=40
QOPLI_BOOKING_BATCH_SECONDS=60
QOPLI_BOOKING_PAGE_LENGTH=25
```

`QOPLI_BOOKING_LOCK_SECONDS` must exceed `QOPLI_TIMEOUT`, and booking
refuses to run when it does not: a lock that expires while the send is still in
flight lets a second attempt start alongside the first. Leave room for
attachment rendering on top of the timeout.

Publish `qopli-migrations` and migrate `hub_documents` onto the database that
holds the documents it tracks — the backlog joins the two, so they cannot live
on separate connections. A ledger on the wrong connection reads as "not booked
yet", and the next run posts a duplicate into a real administration. Every
backlog query runs on `qopli.booking.connection`, not on your default connection,
so the source builders `ProvidesBacklogSources` hands back have to be readable
from there.

**Roll the ledger migrations out to every tenant before deploying.** The package
asks each ledger database once whether it carries the optional trace and
accounting-change columns, and caches that answer per connection *and* database
name. A worker that serves several tenant databases through one connection name
therefore answers correctly per tenant — but a tenant still missing a migration
silently books without a trace until you run it.

### Tracing a failure back to Hub

A failed row carries `request_id` and `category`: the value Hub logged the
request under, and the provider-independent class of failure. Quote the
`request_id` in a support question and the Hub side of the story is one lookup
instead of a search by timestamp.

`add_trace_to_hub_documents_table` adds both to a ledger created before 0.20.0;
a fresh `create_hub_documents_table` already has them, and running both is safe.
The migration is optional — without it booking works exactly as before and no
trace is stored.

The same values reach your log without any of that: `HubException::context()` is
picked up by Laravel's exception handler, so every reported Hub failure carries
`hub_request_id` on its own.

### Who writes the message a user sees

Hub does, for anything Hub answered. Its messages name the relation or the
ledger account that is missing and say what to do about it — `"Grootboek-code
'8000' niet in de mirror — draai POST /v1/accounting/sync."` — which no line
shipped here could. `BookingOutcome` passes them through unchanged, so a new
error code reads correctly the day Hub deploys it: no SDK release, nothing for
you to update.

This package only writes copy for outcomes it decides alone — the bookkeeping
was unreachable, a booking is already running, the attachment failed to render.
Those ship in `en` and `nl`; `php artisan vendor:publish --tag=qopli-translations`
to reword them.

Publishing an `error.<code>` key takes a code back: where the key exists it wins
over Hub's message. Useful to soften one specific message for your users; do it
per code, not wholesale, or you freeze copy that Hub keeps improving.

## Usage

```php
use Qopli\SdkLaravel\Facades\Qopli;

$providers = Qopli::integrations()->list(); // data-driven
$init = Qopli::oauth()->init($providers[0]['key'], returnUrl: $url);

Qopli::accounts()->create('tenant-1', 'Acme B.V.'); // treat 409 as "already exists"
Qopli::connections()->delete($connectionId);

// Canonical accounting — Hub picks the partner adapter.
// Idempotency-Key is required on create (passed as $idempotencyKey). Derive it
// from the document's external_id so a retry presents the same key; a fresh
// uuid per call books the document twice.
Qopli::accounting()->validateDocument($payload);
Qopli::accounting()->createDocument($payload, idempotencyKey: $payload['external_id']);
Qopli::accounting()->capabilities();

// Collection reads are cursor-paginated and return an AccountingPage.
$page = Qopli::accounting()->documents(['type' => 'sales_invoice']);

foreach ($page->items as $document) {
    // …
}

while ($page->hasMore()) {
    $page = Qopli::accounting()->documents([
        'type' => 'sales_invoice',
        'cursor' => $page->nextCursor,
    ]);
}
```

## API surface

Prefer these from app code: `Facades\Qopli`, `Contracts\*`, `Resources\*`,
`Booking\*`, `Backlog\*`, `Webhooks\*`, `Events\*`, and `Testing\*` in your test
suite. `Http\*` is package-internal (BFF / Saloon).

| SDK | Hub |
|---|---|
| `Qopli::accounts()->create(...)` | `POST /v1/accounts` |
| `Qopli::accounts()->status($externalId)` | `GET /v1/account` (`integrations:manage`, `consumer:manage-accounts` or `accounts:deactivate`) |
| `Qopli::accounts()->deactivate($externalId)` | `POST /v1/account/deactivate` (`accounts:deactivate`) |
| `Qopli::accounts()->reactivate($externalId)` | `POST /v1/account/reactivate` (`accounts:deactivate`) |
| `Qopli::integrations()->list(...)` | `GET /v1/integrations` (show "Opnieuw koppelen" when `Integration::reconnectRequired($row)` is true; `status` then stays `disconnected`) |
| `Qopli::connectSessions()->create(...)` | `POST /v1/connect-sessions` (`provider:` opens the page at one provider; `capabilities: ['mail.send']` sends canonical capability keys, an unknown key throws `UnsupportedCapability`) |
| `Qopli::oauth()->init($provider, ...)` | `POST /v1/oauth/{provider}/init` |
| `Qopli::connections()->create($accountId, $provider)` | `POST /v1/connections` |
| `Qopli::connections()->get($id)` | `GET /v1/connections/{id}` |
| `Qopli::connections()->delete($id)` | `DELETE /v1/connections/{id}` |
| `Qopli::accounting()->validateDocument(...)` | `POST /v1/accounting/documents/validate` |
| `Qopli::accounting()->createDocument(..., $idempotencyKey)` | `POST /v1/accounting/documents` |
| `Qopli::accounting()->deleteDocument($externalId, $type)` | `DELETE /v1/accounting/documents/{external_id}` (`accounting:write`) |
| `Qopli::accounting()->documents(...)` | `GET /v1/accounting/documents` |
| `Qopli::accounting()->bankStatements(...)` | `GET /v1/accounting/bank-statements` |
| `Qopli::accounting()->openItems($externalIds)` | `GET /v1/accounting/open-items` (1 to 100 ids; payment terms for analysis, never a paid flag) |
| `Qopli::accounting()->ledgerAccounts(...)` | `GET /v1/accounting/ledger-accounts` |
| `Qopli::accounting()->taxCodes(...)` | `GET /v1/accounting/tax-codes` |
| `Qopli::accounting()->customers(...)` | `GET /v1/accounting/customers` |
| `Qopli::accounting()->suppliers(...)` | `GET /v1/accounting/suppliers` |
| `Qopli::accounting()->capabilities()` | `GET /v1/accounting/capabilities` |
| `Qopli::accounting()->referenceData()` | `GET /v1/accounting/reference-data` |
| `Qopli::accounting()->mapping()` / `updateMapping(...)` | `GET` / `PUT /v1/accounting/mapping` |
| `Qopli::accounting()->sync(...)` | `POST /v1/accounting/sync` |
| `Qopli::itheorie()->courses($page, $limit)` | `GET /v1/itheorie/courses` |
| `Qopli::itheorie()->course($id)` | `GET /v1/itheorie/courses/{course}` |
| `Qopli::itheorie()->createPurchase($payload, $idempotencyKey)` | `POST /v1/itheorie/purchases` |
| `Qopli::itheorie()->purchase($id)` | `GET /v1/itheorie/purchases/{purchase}` |
| `Qopli::itheorie()->student($accessCode)` | `GET /v1/itheorie/students/{accessCode}` |
| `Qopli::itheorie()->studentDetailed($accessCode)` | `GET /v1/itheorie/students/{accessCode}/detailed` |
| `Qopli::extraction()->putProfileVersion($key, $version, $schema, $instructions)` | `PUT /v1/extraction/profiles/{key}/versions/{version}` |
| `Qopli::extraction()->runText($profile, $version, $text, $idempotencyKey)` | `POST /v1/extraction/runs` |
| `Qopli::extraction()->runFile($profile, $version, $contents, $filename, $idempotencyKey)` | `POST /v1/extraction/runs` (multipart) |
| `Qopli::extraction()->getRun($runId)` | `GET /v1/extraction/runs/{run}` |
| `Qopli::mail()->send($message, $idempotencyKey)` | `POST /v1/mail/send` (`mail:write`; returns Hub's `202` body) |
| `Qopli::identity()->providers()` | `GET /v1/identity/providers` (`identity:read`) |
| `Qopli::identity()->startSession($provider, $returnUrl, $state)` | `POST /v1/identity/{provider}/sessions` |
| `Qopli::identity()->exchange($code)` | `POST /v1/identity/exchange` |

`$provider` is a free string (Hub discovery `key`) — no SDK allowlist.
Account context uses `X-Account-Id` / `account_external_id` from
`ResolvesAccountId` or an explicit argument.

`itheorie()` is the exception to that last line: it sends no account context at
all. Hub buys theory access codes under one reseller agreement of its own, so
there is no connection to scope a call to, and binding `ResolvesAccountId`
changes nothing about these six calls.

Two methods a reader may look for and not find. There is no `purchases()` list:
Hub deliberately exposes no list endpoint, because one reseller serves every
consumer and an unfiltered list would hand out other consumers' names, e-mail
addresses, phone numbers and auto-login links. Read your own purchases from your
own records. There is no `token()` either — Hub holds that credential now, which
is the whole point of routing through it.

`courses()` returns Hub's `{"links": ..., "data": [...]}` envelope rather than a
bare list, so paging information survives the call.

### A customer leaves

`Qopli::accounts()->deactivate($externalId)` disconnects every connection of the
account. Hub erases its data 90 days later. `reactivate()` before that moment
stops the erase. After it, the account starts empty. Either way the customer
connects again, because old connections do not come back.

Both calls need a PAT with `accounts:deactivate` (or `*`). That ability is in no
preset; ask Emeq for it.

Do these three things **before** you deactivate:

- Cancel running Mollie subscriptions with
  `DELETE /v1/account-subscriptions/{id}`. Hub does not cancel them. Afterwards
  your app no longer can, and Mollie keeps collecting.
- Fetch open extraction results. `getRun()` answers 403 afterwards.
- Wait for open bookings. The tokens are gone, so a queued booking may not run.

```php
$account = Qopli::accounts()->deactivate('tenant-1');
$account['status'];   // 'inactive'
$account['erase_at']; // '2027-04-10T08:30:00+00:00', the same when you call it again
```

All three calls return `external_id`, `status` (`active`, `inactive` or
`erased`), `deactivated_at`, `erase_at` and `erased_at`; a date can be `null`.
Hub sends no webhook after erasing, so read `status()` until it says `erased`.
Deactivating an erased account returns `erased`. The external id is always
explicit: these calls never fall back to `ResolvesAccountId`.

Every other call for that account throws `AuthorizationException` while it is
inactive or erased. Check `$e->error`, not only the class:

| HTTP | `error` | Meaning |
|---|---|---|
| 403 | `account_inactive` | This customer is inactive or erased. Do not retry, and do not reactivate on your own. |
| 403 | `consumer_inactive` | Your whole app is inactive. Contact Emeq. |
| 403 | `authorization_error` | The PAT lacks the ability. |
| 404 | `account_not_found` | Unknown account (`NotFoundException`). |

`Qopli::identity()` works per consumer and never returns `account_inactive`.
Your app itself refuses the login of an inactive customer.

### Document extraction

Hub reads data out of a document (a timesheet, say) according to a profile your
app supplies: a JSON Schema (draft 2020-12) of the output you want, plus
optional `instructions` in plain text. Hub knows nothing about timesheets or
invoices, so checking the content is your app's job.

Extraction needs no credentials from the customer. Switch it on per Account
with a plain connection; a second active one answers `409 connection_exists`:

```php
Qopli::connections()->create($accountId, 'extraction');
```

A profile version belongs to your Consumer, not to an Account, so it sends no
account header. A version is immutable: change the schema or instructions under
a new version number. Sending the same version again is safe and answers `200`
instead of `201`; a different schema under an existing version answers `409
profile_version_conflict`.

```php
Qopli::extraction()->putProfileVersion('timesheet', 1, [
    'type' => 'object',
    'properties' => [
        'employee' => ['type' => 'string'],
        'days' => ['type' => 'array', 'items' => ['type' => ['string', 'null']]],
    ],
    'required' => ['employee'],
], instructions: 'Dagcodes: ziek, vrij, A, AP.');
```

Allow `null` on every field that can be blank or unreadable on paper. Without
it the model guesses a value, or the run fails on schema validation.

Runs and the webhooks are Account-scoped and send `X-Account-Id`, from
`ResolvesAccountId` or an explicit `accountId:` argument.

A run answers `202` with `{run_id, status}` straight away. The SDK never
invents an `Idempotency-Key`; derive it from something stable on your side, so
a retry returns the same `run_id` instead of starting a second run:

```php
$run = Qopli::extraction()->runText('timesheet', 1, $pastedText, idempotencyKey: "timesheet-{$upload->id}");

$run = Qopli::extraction()->runFile(
    'timesheet',
    1,
    file_get_contents($path),
    'weekstaat.pdf',
    idempotencyKey: "timesheet-{$upload->id}",
);
```

`runFile()` accepts PDF, JPEG, PNG, XLSX and CSV, up to 10 MB and 5 PDF pages.
Hub decides the type from the content, not the extension.

Fetch a run with `getRun()`. It always returns `run_id`, `status` (`queued`,
`completed` or `failed`), `failure_reason`, `profile`, `version`, `readers` and
`billable_pages`. For 24 hours after a run completes it also carries `result`;
after that only status and metadata remain. A PDF, JPEG or PNG is read twice by
separate models and adds `pages` and `signals`: `differs` (`{pointer,
alternatives}` per cell where the readings disagree), `rows_only_in_second_read`,
and `review` (JSON Pointers into `result` that a person should check).
`readers` and `billable_pages` are `null` while the status is `queued`. A run of
another Account answers `404 run_not_found`. An existing run answers `404
connection_not_found` once the Account's extraction Connection is revoked. Both
throw `NotFoundException`; check `$e->error` to tell them apart. Fetching costs
nothing. If you missed a webhook, fetch the
run instead of starting a new one under a new key, which is a second paid run:

```php
$run = Qopli::extraction()->getRun($runId);
```

Hub sends a webhook when a run ends. It only reports that the run is done; fetch
the result with `getRun()` within 24 hours. Claim both events in your job:

```php
use Qopli\SdkLaravel\Webhooks\HubWebhookEnvelope;
use Qopli\SdkLaravel\Webhooks\HubWebhookEvent;
use Qopli\SdkLaravel\Webhooks\ProcessHubWebhookJob;

class ProcessHubWebhook extends ProcessHubWebhookJob
{
    protected function handles(): array
    {
        return [
            HubWebhookEvent::EXTRACTION_RUN_COMPLETED,
            HubWebhookEvent::EXTRACTION_RUN_FAILED,
        ];
    }

    protected function onEvent(HubWebhookEnvelope $envelope, ?string $eventId, ?string $requestId): void
    {
        // completed: Qopli::extraction()->getRun($envelope->data['run_id'], $envelope->accountId)
        // failed: $envelope->data['reason']
    }
}
```

`extraction.run.completed` carries `run_id`, `profile`, `version`, `readers`
and `billable_pages`, never the result. `extraction.run.failed` carries `run_id`,
`profile`, `version` and `reason`. Treat an unknown `reason` as a plain
failure; the list can grow. After a Hub worker restart a run's webhook can
arrive twice with the same event id, which the package's deduplication already
drops.

Every request carries `User-Agent: qopli-sdk-laravel/{version} php/{version}
laravel/{version}` and `X-Emeq-Sdk-Version`, so Hub can tell which consumers run
which release. `Support\SdkIdentity::version()` reads the same value from
Composer's installed manifest.

`HubConnector` reads `qopli.base_url`, `qopli.pat` and `qopli.timeout` when it sends,
not when the container built it. Config swapped per tenant at runtime therefore
takes effect on the next call — the connector stays a singleton, so a mock
client registered on it still intercepts everything.

## Errors

Failed Hub responses throw `Qopli\SdkLaravel\Exceptions\HubException` (or a subclass).
Envelope fields map to public properties: `error`, `category`, `requestId`, `status`.

| HTTP / category | Exception |
|---|---|
| 401 / `AUTHENTICATION_ERROR` | `AuthenticationException` |
| 403 / `AUTHORIZATION_ERROR` | `AuthorizationException` |
| 404 | `NotFoundException` |
| 422 / `VALIDATION_ERROR` | `ValidationException` |
| 429 | `RateLimitException` |
| 409 `purchase_in_flight` | `PurchaseInFlight` |
| 409 `document_delete_rejected` | `DocumentDeleteRejected` (`upstreamError`, `upstreamStatus`) |
| 422 `unsupported_capability` | `UnsupportedCapability` (`unsupportedCapabilities`, `allowedCapabilities`), a `ValidationException` |
| ≥ 500 | `ServerException` |
| Missing `QOPLI_*`, unresolvable account id, bad `return_path`, non-lockable cache store | `MissingConfigurationException` (503) |

Every SDK failure is a `HubException` — configuration mistakes included, so
`catch (HubException $e)` around SDK calls is sufficient.

Log `requestId` when present; it matches Hub `X-Request-Id` / envelope `request_id`.

`RateLimitException::$retryAfter` carries Hub's `Retry-After` in seconds, whether
Hub sent a number of seconds or an HTTP date. A date already in the past reads as
`0`, never as a negative wait.

### A purchase that costs money

`createPurchase()` buys a theory access code. It is billed and cannot be undone,
so the rules around it are stricter than anywhere else in this SDK.

The SDK never invents an `Idempotency-Key`. You pass one, and you derive it from
something stable on your side — an order id, not a timestamp. The same key always
returns the first purchase and never buys a second code, days later included.

`PurchaseInFlight` (409) means an earlier attempt with that key died without a
known outcome. **Do not retry it.** A code may already have been bought and
charged; someone has to look. It carries `retryable: false` and is deliberately
not a `ServerException`, so a generic retry policy leaves it alone.

A `ServerException` (502/504) is the opposite: the outcome is unknown, but
re-sending *the same key* is safe. It answers `PurchaseInFlight` instead of
buying twice. Sending a **fresh** key after such a failure is what buys a second
code, so never generate a new one on retry.

### Sending mail

`Qopli::mail()->send()` sends through the account's mail connection. The call names
no provider, so a new mail provider in Hub needs no change in your code or your
token. The PAT needs `mail:write` (or `*`). The `$message` array is
Hub's body as is: `provider` (optional), `to` (required), `cc`, `bcc`, `reply_to`, `from`, `subject`,
`body.content_type` (`html` or `text`), `body.content`, `save_to_sent_items` and
`attachments[]` with `name`, `content_type` and base64 `content`. `to`, `cc` and
`bcc` are lists of addresses. `reply_to` is a list where each item is an address
string or `['address' => ..., 'name' => ...]` with an optional name; leave it out
and replies go to the sender. A `202` returns
Hub's body: `status`, `request_id` and `provider`, the connection the mail went
through. The provider accepted the mail then; that does not prove delivery.

Leave `provider` out and Hub uses the account's only active mail connection.
With more than one, Hub answers `409 ambiguous_mail_provider`. Send `provider`
(a `key` from `Qopli::integrations()` with `mail.send` in its `capabilities`), or
let the user keep one mail connection on the Hub connect page. The SDK does not
keep the `providers` list Hub sends with that 409.

As with a purchase, you pass the `Idempotency-Key`, derived from your own message
id. Hub keeps it for 24 hours and replays the first answer for the same key.

| HTTP | `error` | Exception |
|---|---|---|
| 422 | `mailbox_not_enabled` | `ValidationException` |
| 403 | `send_as_denied` | `AuthorizationException` |
| 413 | `attachment_too_large` | `ValidationException` |
| 409 | `ambiguous_mail_provider`, `reconnect_required` | `HubException` |
| 429 | `upstream_rate_limited` | `RateLimitException` |
| 503 | `provider_disabled`, `upstream_error`, `upstream_timeout` | `ServerException` |

Branch on `$e->error`, not on the class: `mailbox_not_enabled`,
`attachment_too_large` and a field error on the body (`validation_error`) are all
a `ValidationException`. `reconnect_required` means the connection has to be made
again; re-sending does not help. On `upstream_rate_limited`, wait out
`$e->retryAfter` and send again with the same key. The SDK never retries a send
itself. After `upstream_error` or `upstream_timeout` the mail may already be out;
only re-send with the same key.

### Logging in through Hub

`Qopli::identity()` lets a user log in with a provider account. Hub proves who
the person is; your app decides whether they log in, register or are refused.
Hub creates no account, connection or user. The PAT needs `identity:read` (or
`*`). The calls send no account context, so binding `ResolvesAccountId` changes
nothing here. Make them from your backend only.

```php
use Illuminate\Support\Str;
use Qopli\SdkLaravel\Facades\Qopli;

// One login button per item: `name` is the label, `provider` the key.
$providers = Qopli::identity()->providers(); // [['provider' => 'microsoft', 'name' => 'Microsoft']]

// Start: redirect (302) the browser to authorize_url, never show it as a link.
$state = Str::random(64);
session(['identity_state' => $state]);
$session = Qopli::identity()->startSession('microsoft', 'https://app.example.nl/sso/return', $state);

return redirect()->away($session['authorize_url']);

// Return: compare state in constant time, pull it, then exchange the code once.
abort_unless(hash_equals((string) session()->pull('identity_state'), (string) $request->query('state')), 403);
$identity = Qopli::identity()->exchange($request->query('code'));
// provider, subject, tenant_id, email, email_verified, name, given_name, family_name
```

`return_url` must use https and `state` is at most 512 characters. The code
works once, for about 60 seconds, and only for the consumer that started the login.
The full flow and the login-CSRF rules are in Hub's integration guide, section
"Inloggen via de Hub".

| HTTP | `error` | Exception |
|---|---|---|
| 403 | `authorization_error` | `AuthorizationException` |
| 404 | `unknown_provider` | `NotFoundException` |
| 422 | `validation_error` | `ValidationException` |
| 400 | `invalid_identity_code` | `HubException` |
| 503 | `provider_disabled` | `ServerException` |

### What the BFF routes answer

The opt-in routes never pass a Hub auth status through to the browser. A Hub 401
means *your PAT* was rejected, not that the signed-in user lost their session —
answering 401 there would make a client log its user out over a server-side
credential problem.

| Hub answered | Route answers |
|---|---|
| 429 | `503` + `Retry-After` |
| 422 `unsupported_capability` | `422` |
| could not be reached (timeout, DNS, connection refused) | `502` |
| 2xx without JSON or without the expected fields | `502` `invalid_response` |
| anything else that failed | `502` |
| local configuration error | `503` |

The body keeps `message`, `error` and `request_id`, and adds `hub_status` with
what Hub actually said, so the original status stays available for debugging
without steering the client's auth handling. `hub_status` is `null` when Hub
was not reached or sent no usable answer.

## Pitfalls

- **PAT in the browser** — always call Hub from your Laravel backend via this SDK.
- **Account id from the client** — never trust `X-Account-Id` / `account_external_id` from the request; derive via `ResolvesAccountId`.
- **`Qopli::connections()` is PAT-scoped, not account-scoped** — Hub resolves `/v1/connections/{id}` against the Consumer behind your token and ignores account context, so `get()` / `delete()` reach every connection of every account you own. Verify ownership yourself; never forward a connection id straight from a request.
- **Connection ids are the `con_…` public id** — the value `integrations()->list()`, `oauth()->init()` and the `connection_revoked` webhook hand back. Hub's numeric key is internal; do not store it. (Hub only started accepting the public id here in August 2026 — older Hub deployments return a 500.)
- **`documents()` needs a `type`** — Hub rejects the collection read without it (`400 invalid_query`, category `VALIDATION_ERROR`, so the SDK raises `ValidationException`). Valid: `sales_invoice`, `purchase_invoice`, `income`, `expense`, `credit_note`.
- **Hardcoded providers** — render what `integrations()->list()` returns; no `if ($provider === 'exact')`.
- **Partner SDKs in the consumer** — do not require `emeq/exact-api` here; those are Hub-internal.
- **`return_url`** — snake_case on the wire; build the URL server-side from your host (open-redirect guard on the Hub).
- **Idempotency** — `createDocument` requires a key that survives a retry. Stable means *same document, same key*, not one key per process: `external_id` is the canonical document key and the intended source. A fresh `Str::uuid()` per call cancels the header out — the retry after a timeout gets a new key and books the same document a second time.
- **A validation finding's `blocking` field is optional — absent is not `false`.** Some `warning`-severity findings reject the booking anyway (Hub says so in their own `message`); `blocking` is the field meant to replace parsing that text. Read it via `Qopli\SdkLaravel\Resources\Finding::isBlocking($finding)`, which answers `null` — never a guessed `false` — when the key is missing (an undeployed or older Hub) or not a boolean. Never derive it from `severity` yourself.

## Testing your integration

`HubConnector` is a container singleton and a plain `Saloon\Http\Connector`, so
Saloon's global mock client intercepts every SDK call:

```php
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

beforeEach(function (): void {
    MockClient::global([
        '*/v1/integrations' => MockResponse::make([['key' => 'exact']], 200),
        '*/v1/accounting/documents' => MockResponse::make(['id' => 'doc_1'], 201),
    ]);
});

// global() is `??=` — a leaked client silently ignores the next test's mock data.
afterEach(fn () => MockClient::destroyGlobal());
```

- `Saloon::fake()` does **not** exist here — this package requires
  `saloonphp/saloon` only, not `saloonphp/laravel-plugin`.
- Key mocks on the URL, not on `Http\Request\*` classes: that namespace is
  package-internal.

### Canonical fixtures

Inventing accounting payloads makes a test green against a shape Hub never
sends. `Qopli\SdkLaravel\Testing\HubMock` ships responses captured from a live Hub
against a connected provider, redacted — the SDK's own tests read the same
files:

```php
use Qopli\SdkLaravel\Testing\HubMock;

MockClient::global(HubMock::accounting()); // every read plus sync, at once

// Or one endpoint, mixed with your own mocks:
MockClient::global([
    '*/v1/accounting/mapping' => HubMock::mapping(),
    '*/v1/accounting/documents/validate' => HubMock::validateDocument(valid: false),
    '*/v1/accounting/capabilities' => HubMock::unauthenticated(),
]);

// Booking shares its URL with the list read, so key it explicitly:
MockClient::global(['*/v1/accounting/documents' => HubMock::createDocument()]);

// The raw payload, to assert against or to build a variant from:
$mapping = HubMock::fixture('mapping')['mapping'];
```

iTheorie has its own map:

```php
MockClient::global(HubMock::itheorie()); // all five reads at once

// The conflict a purchase flow has to handle, on its own:
MockClient::global(['*/v1/itheorie/purchases*' => HubMock::itheoriePurchaseInFlight()]);
```

These five come from Hub's request stack driven with synthetic input rather
than from a live purchase: buying one costs money, and a real response carries
personal data and an auto-login link. Two shapes they settle, both easy to
hand-write wrong:

- A course `offer` carries bare floats — `"current_price": 9.7` — while a
  purchase `price` keeps the partner's object with a **string** amount:
  `{"amount": "9.70", "currency": "EUR"}`. They are not the same money shape.
- `access_code` and `expires_at` can both be `null` on a `200`. Render "valid
  until" only when it is filled.

`student()` and `studentDetailed()` answer the same shape, so one fixture serves
both; the detailed call only fills `progression` where the plain one leaves it
`null`.

What the captures show, and what a hand-written mock tends to get wrong:

- `validateDocument()` answers `200` either way — read `valid`, never the HTTP
  status. A clean document still returns findings: a matched relation comes back
  as `info`, so `findings === []` is not the success test.
- **Severity does not decide whether a finding refuses the booking; `blocking`
  does.** The captured `validate-findings.json` holds an `exact.vat_code.unmapped`
  of severity `warning` that blocks, next to an `exact.relation.new` of severity
  `info` that does not — the relation is created during the booking. `summary`
  counts them separately (`errors`, `warnings`, `infos`, `blocking`).
- `referenceData()` is grouped by kind — `{gl: [...], vat: [...], journal: [...]}`.
  Items carry no `kind` of their own, and `attrs` is `[]` when empty but an
  object when filled.
- `mapping()` is wrapped in `{mapping: …}`, and `vat_codes` holds composite keys
  like `reverse_charge:21` next to plain rates.
- A document read is a thin projection of the provider's record: `issue_date`,
  `party.name` and `lines` can all come back empty.
- `createDocument()` answers `201` with the provider's own identifiers —
  `external_ref` and `external_number`. Store them; they are how the booking is
  found back in the administration. A retry with the same `Idempotency-Key`
  returns a byte-identical body, so the document is booked once.
- `POST` and `GET` on `/accounting/documents` share a URL, and Saloon matches
  mocks on the URL alone. `HubMock::accounting()` maps it to the list read, so a
  test that books has to key that pattern itself.

Fixtures are a snapshot, not a contract — they go stale when Hub changes.
`tools/capture-fixtures.php` in this repository re-captures them; its write
cases sit behind `--allow-write` because they book for real.

**Re-capture before tagging a release.** Stale fixtures fail quietly: every test
stays green against a Hub that has moved on. That is how `sync()` shipped having
never worked — it surfaced only once real responses were captured. Alongside it,
refresh the route coverage in
[`docs/hub-api-coverage.md`](docs/hub-api-coverage.md) § Refreshing it.

Extraction has its own map too, with the connection create included:

```php
MockClient::global(HubMock::extraction());
```

Mail has its own map. `mailboxNotEnabled()` follows the `422`
envelope a mailbox without Exchange Online gets; its body is built from Hub's
error mapper, not captured from a live send:

```php
MockClient::global(HubMock::mail()); // send() answers 202

MockClient::global(['*/v1/mail/send' => HubMock::mailboxNotEnabled()]);
```

Identity has its own map. The bodies follow Hub's controller and integration
guide; they are not captured from a live login:

```php
MockClient::global(HubMock::identity()); // providers, startSession and exchange

MockClient::global(['*/v1/identity/exchange' => HubMock::invalidIdentityCode()]);
```

A departing customer has its own map. The bodies follow Hub's `/v1/account`
resource; they are not captured from a live account:

```php
MockClient::global(HubMock::accounts()); // status() active, deactivate() inactive, reactivate() active

MockClient::global(['*/v1/account' => HubMock::accountErased()]); // or accountInactive()
```

### Testing inbound webhooks

`Qopli\SdkLaravel\Testing\FakeHubWebhook` builds a signed envelope, so a consumer
test no longer hand-rolls `hash_hmac('sha256', $body, $secret)` next to an
invented payload array:

```php
use Qopli\SdkLaravel\Testing\FakeHubWebhook;

$fake = FakeHubWebhook::salesInvoiceChanged(accountId: '47');

$this->postJson(
    '/webhooks/qopli',
    json_decode($fake->body(), true),
    $fake->headers(config('qopli.webhook.secret')),
)->assertOk();
```

`event()` builds any canonical event; `connectionRevoked()` and
`salesInvoiceChanged()` are canned shortcuts for the two most-used ones.
`extractionRunCompleted()` and `extractionRunFailed()` build the two extraction
webhooks with the `data` shapes from Hub's contract.
`body()` is the exact raw JSON that gets signed — decode it yourself rather
than re-encoding, or the signature in `headers()` will not match what you
post. `data` on the canned factories is illustrative: this package does not
parse it, and Hub's real payload there is the provider's own webhook body,
passed through unchanged.

## AI prompt — wire this SDK into your Laravel app

A ready-to-paste prompt for your coding agent (Cursor, Claude Code, …) that
installs and configures the SDK against your tenant model:
[`docs/agent-prompt.md`](docs/agent-prompt.md).

## Growth model

| Change | Where |
|---|---|
| New partner | Hub only — SDK unchanged |
| New canonical `/v1` endpoint | This SDK (+ tag) |
| Partner HTTP/auth/DTOs | `emeq/<partner>-api` (Hub-internal) |

## Further reading

- [Hub API coverage](docs/hub-api-coverage.md) — which `/v1/*` endpoints this SDK
  wraps and which are still backlog, grouped by area
- [Architecture boundaries](https://github.com/yusufkaracaburun/emeq-hub/blob/master/docs/architecture-boundaries.md) — who owns what across Hub, this SDK and
  your app, and the test that decides it: who has to act when this changes?
- [Consumer onboarding](https://github.com/yusufkaracaburun/emeq-hub/blob/master/docs/consumer-onboarding.md) — Hub admin + consumer invariants (B1–B4)
- [Consumer integration guide](https://github.com/yusufkaracaburun/emeq-hub/blob/master/docs/consumer-integration-guide.md) — flows, payloads, accounting, webhooks, agent prompts
- Hub OpenAPI UI: `{QOPLI_BASE}/docs/api` — same spec committed as
  [`api.json`](https://github.com/yusufkaracaburun/emeq-hub/blob/master/api.json),
  so contract changes are visible as a diff. Request bodies are derived from Hub
  form requests and are reliable; response schemas are still thin for endpoints
  that proxy a provider body.

Contributing to this package: [`CONTEXT.md`](CONTEXT.md) for the domain language
and structural rules, [`docs/adr/`](docs/adr/) for the decisions behind them.

## Requirements

- PHP 8.3+
- Laravel 13

## Local development

```bash
composer install
composer test        # Pest on Orchestra Testbench
composer analyse     # Larastan
composer format      # Pint
```

Laravel Boost wiring, the `artisan` shim and the symlinked agent artefacts:
[`docs/local-development.md`](docs/local-development.md).
