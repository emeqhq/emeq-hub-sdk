<?php

declare(strict_types=1);

namespace Qopli\SdkLaravel\Booking;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Qopli\SdkLaravel\Contracts\ResolvesAccountId;
use Qopli\SdkLaravel\Exceptions\BookingAlreadyInProgress;
use Qopli\SdkLaravel\Exceptions\BookingTemporarilyUnavailable;
use Qopli\SdkLaravel\Exceptions\HubException;
use Qopli\SdkLaravel\Exceptions\MissingConfigurationException;
use Qopli\SdkLaravel\Qopli;
use Qopli\SdkLaravel\Support\HubLocks;
use Qopli\SdkLaravel\Webhooks\HubWebhookAction;
use Throwable;

class DocumentBooker
{
    protected const TRANSIENT_ERRORS = ['idempotency_request_in_progress', 'document_sync_in_progress'];

    protected const PRE_SEND_ERRORS = ['provider_disabled'];

    protected const MANUAL_CHECKS = ['document_already_posted', 'idempotency_key_reuse'];

    protected const REJECTIONS = ['upstream_rejected', 'mapping_failed'];

    protected const REJECTED_CATEGORIES = ['CONFLICT', 'PROVIDER_ERROR'];

    private const MESSAGE_LENGTH = 2000;

    private const COLUMN_LENGTH = 255;

    public function __construct(
        protected readonly Qopli $hub,
        protected readonly ResolvesAccountId $account,
    ) {}

    /**
     * @param  array<string, mixed>  $document  canonical Hub document, carrying `type` and `external_id`
     * @param  (Closure(): list<array<string, mixed>>)|null  $attachments  rendered lazily, inside the ledger's
     *                                                                     error handling: a renderer that throws
     *                                                                     records `attachment_render_failed`
     *                                                                     instead of losing the attempt
     *
     * @throws BookingTemporarilyUnavailable when Hub turned the attempt away before sending it; it is
     *                                       recorded as {@see HubDocument::STATUS_UNAVAILABLE}
     *                                       so the backlog can tell it apart from never tried,
     *                                       and the caller should retry
     * @throws MissingConfigurationException
     */
    public function book(array $document, ?Closure $attachments = null): HubDocument
    {
        $externalId = $this->externalId($document);
        $this->documentType($document);

        $result = $this->lock($externalId)
            ->get(fn (): HubDocument => $this->attemptBooking($document, $externalId, $attachments));

        if (! $result instanceof HubDocument) {
            throw new BookingAlreadyInProgress(
                "Another booking attempt for {$externalId} is already in progress."
            );
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  (Closure(): list<array<string, mixed>>)|null  $attachments
     */
    protected function attemptBooking(
        array $document,
        string $externalId,
        ?Closure $attachments,
    ): HubDocument {
        $record = HubDocument::forBooking($externalId, $this->account->accountId());

        if ($record->exists && $record->status === HubDocument::STATUS_POSTED && ! $record->wasDeletedFromAccounting()) {
            return $record;
        }

        if ($record->party_external_id !== null) {
            $party = $this->party($document);
            $party['external_id'] = $record->party_external_id;
            $document['party'] = $party;
        }

        if ($attachments !== null) {
            try {
                $rendered = $attachments();
            } catch (Throwable $e) {
                report($e);

                return $this->store($record, $document, [
                    'status' => HubDocument::STATUS_FAILED,
                    'error' => 'attachment_render_failed',
                    'error_message' => $e->getMessage(),
                    'request_id' => null,
                    'category' => null,
                ]);
            }

            if ($rendered !== []) {
                $document['attachments'] = $rendered;
            }
        }

        try {
            $result = $this->hub->accounting()->createDocument($document, $this->idempotencyKey($record, $externalId));
        } catch (HubException $e) {
            $trace = $this->traceOf($e);

            if ($this->wasNotSent($e)) {
                $this->store($record, $document, ['status' => HubDocument::STATUS_UNAVAILABLE, ...$trace]);

                throw new BookingTemporarilyUnavailable($e->getMessage(), $e->retryAfter, $e);
            }

            $answerLost = $this->lostTheAnswer($e);

            if (! $answerLost && $this->decidesNothing($e)) {
                throw new BookingAlreadyInProgress($e->getMessage(), $e->retryAfter, $e);
            }

            $status = match (true) {
                $answerLost, in_array($e->error, static::MANUAL_CHECKS, true) => HubDocument::STATUS_UNKNOWN,
                $this->isRejection($e) => HubDocument::STATUS_REJECTED,
                default => HubDocument::STATUS_FAILED,
            };

            if ($answerLost || $status === HubDocument::STATUS_FAILED) {
                report($e);
            }

            return $this->store($record, $document, ['status' => $status, ...$trace]);
        } catch (Throwable $e) {
            report($e);

            return $this->store($record, $document, [
                'status' => HubDocument::STATUS_UNKNOWN,
                'error' => 'connection_interrupted',
                'error_message' => $e->getMessage(),
                'request_id' => null,
                'category' => null,
            ]);
        }

        $record = $this->store($record, $document, [
            'status' => HubDocument::STATUS_POSTED,
            'external_ref' => $result['external_ref'] ?? null,
            'external_number' => $result['external_number'] ?? null,
            'booked_at' => Carbon::now(),
            'error' => null,
            'error_message' => null,
            'request_id' => null,
            'category' => null,
            ...HubDocument::clearedAccountingChange(),
        ]);

        if ($record->external_ref === ($result['external_ref'] ?? null)) {
            $record->warnings = self::parseWarnings($result['warnings'] ?? null);
        }

        return $record;
    }

    /** @return list<array<string, mixed>> */
    private static function parseWarnings(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $warnings = [];

        foreach ($value as $warning) {
            if (! is_array($warning) || ! is_string($warning['code'] ?? null) || ! is_string($warning['message'] ?? null)) {
                continue;
            }

            $context = $warning['context'] ?? [];

            $warnings[] = [
                'code' => $warning['code'],
                'message' => $warning['message'],
                'context' => is_array($context) ? $context : [],
            ];
        }

        return $warnings;
    }

    protected function wasNotSent(HubException $e): bool
    {
        return $e->status === 429
            || ($e->status >= 500 && in_array($e->error, static::PRE_SEND_ERRORS, true));
    }

    protected function lostTheAnswer(HubException $e): bool
    {
        return ! $e instanceof MissingConfigurationException
            && ($e->status === 408 || $e->status >= 500);
    }

    /** @return array<string, string|null> */
    private function traceOf(HubException $e): array
    {
        $trace = [
            'error' => $e->error,
            'error_message' => $e->getMessage(),
            'request_id' => $e->requestId,
            'category' => $e->category,
        ];

        $isEnveloped = $e->error !== 'hub_error' && preg_match('/^[a-z0-9_]+$/D', $e->error) === 1;

        if ($isEnveloped || ! ($e->status === 429 || $this->lostTheAnswer($e))) {
            return $trace;
        }

        return [
            'error' => 'hub_error',
            'error_message' => BookingMessages::line($e->status === 429 ? 'rate_limited' : 'error.unknown'),
            ...array_map(
                static fn (?string $value): ?string => preg_match('/^[\w.:-]+$/D', $value ?? '') === 1 ? $value : null,
                ['request_id' => $e->requestId, 'category' => $e->category],
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $outcome
     * @return array<string, mixed>
     */
    private static function storable(array $outcome): array
    {
        foreach (['error', 'error_message', ...HubDocument::TRACE_COLUMNS] as $column) {
            if (is_string($outcome[$column] ?? null)) {
                $outcome[$column] = mb_substr(
                    str_replace("\0", '', mb_scrub($outcome[$column], 'UTF-8')),
                    0,
                    $column === 'error_message' ? self::MESSAGE_LENGTH : self::COLUMN_LENGTH,
                    'UTF-8',
                );
            }
        }

        return $outcome;
    }

    protected function decidesNothing(HubException $e): bool
    {
        return $e->retryable ?? in_array($e->error, static::TRANSIENT_ERRORS, true);
    }

    protected function isRejection(HubException $e): bool
    {
        if (in_array($e->error, static::REJECTIONS, true)) {
            return true;
        }

        return $e->retryable !== null && in_array($e->category, static::REJECTED_CATEGORIES, true);
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $outcome
     */
    protected function store(HubDocument $record, array $document, array $outcome): HubDocument
    {
        $outcome = self::storable(HubDocument::withoutMissingTrace($outcome));

        $dirty = $record->getDirty();
        $apply = fn (): HubDocument => $this->apply($record, $dirty, $document, $outcome);

        $status = $outcome['status'] ?? null;
        $renderFailed = ($outcome['error'] ?? null) === 'attachment_render_failed';
        $keeps = [
            HubDocument::STATUS_POSTED,
            $renderFailed || $status === HubDocument::STATUS_UNAVAILABLE ? HubDocument::STATUS_UNKNOWN : null,
        ];

        try {
            if ($record->exists) {
                $this->overwrite($record, $record->newQueryWithoutScopes()->whereKey($record->getKey()), $keeps, $apply);
            }

            if (! $record->exists) {
                $apply()->save();
            } elseif ($renderFailed && $record->status === HubDocument::STATUS_UNKNOWN) {
                $record->fill($outcome)->syncOriginal();
            }
        } catch (UniqueConstraintViolationException $e) {
            if ($record->exists && ! $record->isDirty(['account_id', 'type', 'external_id'])) {
                throw $e;
            }

            return $this->mergeWithWinner($record);
        }

        return $record;
    }

    /**
     * @param  array<string, mixed>  $dirty
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $outcome
     */
    private function apply(HubDocument $record, array $dirty, array $document, array $outcome): HubDocument
    {
        $record->setRawAttributes([...$record->getAttributes(), ...$dirty])->fill($outcome);

        $partyExternalId = $this->party($document)['external_id'] ?? null;
        $record->party_external_id ??= is_scalar($partyExternalId) ? (string) $partyExternalId : null;

        $record->account_id = $this->account->accountId();
        $record->type = $this->documentType($document);
        $record->external_id = $this->externalId($document);

        return $record;
    }

    /**
     * @param  Builder<HubDocument>  $row
     * @param  list<string|null>  $keeps  statuses the outcome may not replace
     * @param  Closure(): HubDocument  $apply
     */
    private function overwrite(HubDocument $target, Builder $row, array $keeps, Closure $apply): void
    {
        $base = $target->getRawOriginal();
        $target->setRawAttributes($base, true)->syncChanges();
        $written = false;
        $failures = [];

        $attempt = function () use ($target, $row, $keeps, $apply, $base, &$written, &$failures): void {
            $written = $written || $target->wasChanged();

            $current = $row->clone()->lockForUpdate()->first();
            $target->exists = $current !== null;
            $target->setRawAttributes($current?->getAttributes() ?? Arr::except($base, ['id', 'created_at', 'updated_at']), true);

            if ($current === null || (in_array($target->status, $keeps, true) && ! $this->resendsDeletion($base, $target))) {
                return;
            }

            try {
                $written ? $apply()->saveQuietly() : $apply()->save();
            } catch (Throwable $e) {
                $failures = [...$failures, ...($target->wasChanged() ? [$e] : [])];

                throw $e;
            }
        };

        try {
            $target->getConnection()->transaction($attempt, 3);
        } catch (Throwable $e) {
            if (! ($written || $target->wasChanged()) || $e instanceof DeadlockException) {
                throw $e;
            }

            $failures[] = $e;

            try {
                $target->getConnection()->transaction($attempt, 3);
            } catch (Throwable $second) {
                report($second);
                $target->syncOriginal();
            }
        }

        if ($failures !== []) {
            throw $failures[0];
        }
    }

    /** @param  array<string, mixed>  $loaded */
    private function resendsDeletion(array $loaded, HubDocument $current): bool
    {
        $entry = $loaded['external_ref'] ?? null;

        return $current->status === HubDocument::STATUS_POSTED
            && AccountingChangeRecorder::marksChanges()
            && ($loaded['status'] ?? null) === HubDocument::STATUS_POSTED
            && ($loaded['accounting_change_action'] ?? null) === HubWebhookAction::DELETED->value
            && is_string($entry) && $entry !== ''
            && $current->external_ref === $entry;
    }

    protected function mergeWithWinner(HubDocument $mine): HubDocument
    {
        $row = HubDocument::query()
            ->where('account_id', $mine->account_id)
            ->where('type', $mine->type)
            ->where('external_id', $mine->external_id);

        $posted = $mine->status === HubDocument::STATUS_POSTED;

        if (! $posted && $mine->status !== HubDocument::STATUS_UNKNOWN) {
            return $row->lockForUpdate()->firstOrFail();
        }

        $columns = ['status', 'error', 'error_message', ...HubDocument::TRACE_COLUMNS];

        if ($posted) {
            array_push($columns, 'external_ref', 'external_number', 'booked_at', ...HubDocument::CHANGE_COLUMNS);
        }

        $outcome = Arr::only($mine->getAttributes(), $columns);

        $winner = $mine->newInstance([], true);

        $this->overwrite(
            $winner,
            $row,
            [HubDocument::STATUS_POSTED, $posted ? null : HubDocument::STATUS_UNKNOWN],
            fn (): HubDocument => $winner->setRawAttributes([...$winner->getAttributes(), ...$outcome]),
        );

        return $winner->exists ? $winner : throw (new ModelNotFoundException)->setModel(HubDocument::class);
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    protected function party(array $document): array
    {
        $party = $document['party'] ?? null;

        return is_array($party) ? $party : [];
    }

    /** @param  array<string, mixed>  $document */
    protected function documentType(array $document): string
    {
        $type = $document['type'] ?? null;

        if (! is_scalar($type) || (string) $type === '') {
            throw new InvalidArgumentException('A canonical document needs a non-empty type; it is half of the ledger key.');
        }

        return (string) $type;
    }

    /** @param  array<string, mixed>  $document */
    protected function externalId(array $document): string
    {
        $externalId = $document['external_id'] ?? null;

        if (! is_scalar($externalId) || (string) $externalId === '') {
            throw new InvalidArgumentException('A canonical document needs a non-empty external_id; it is the ledger key and the idempotency key.');
        }

        return (string) $externalId;
    }

    /**
     * A document the bookkeeping deleted travels under a key of its own, or Hub
     * replays the answer it gave the first send and nothing reaches the
     * bookkeeping. The key is derived from the deletion, so a retry of the same
     * re-send still carries the key that first attempt used.
     */
    protected function idempotencyKey(HubDocument $record, string $externalId): string
    {
        if (! $record->wasDeletedFromAccounting()) {
            return $externalId;
        }

        $deletion = $record->accounting_change_event_id
            ?? (string) $record->accounting_changed_at?->getTimestamp();

        return $deletion === '' ? $externalId : $externalId.':'.$deletion;
    }

    protected function lock(string $externalId): Lock
    {
        return HubLocks::bookingStore()->lock($this->lockKey($externalId), $this->lockSeconds());
    }

    protected function lockSeconds(): int
    {
        return HubLocks::bookingSeconds();
    }

    protected function lockKey(string $externalId): string
    {
        return sprintf('hub-document-booking:%s:%s', $this->account->accountId(), $externalId);
    }
}
