<?php

declare(strict_types=1);

namespace BalanceDesk\Balances;

use BalanceDesk\Balances\Data\OperationContext;
use BalanceDesk\Balances\Enums\OperationType;
use BalanceDesk\Balances\Events\BalanceOperationRecorded;
use BalanceDesk\Balances\Exceptions\AmountExceedsLimit;
use BalanceDesk\Balances\Exceptions\BalanceException;
use BalanceDesk\Balances\Exceptions\IdempotencyKeyReused;
use BalanceDesk\Balances\Exceptions\InsufficientBalance;
use BalanceDesk\Balances\Exceptions\OperationNotAllowed;
use BalanceDesk\Balances\Exceptions\WalletBusy;
use BalanceDesk\Balances\Exceptions\WalletFrozen;
use BalanceDesk\Balances\Models\BalanceOperation;
use BalanceDesk\Balances\Models\WalletFreeze;
use BalanceDesk\Balances\Support\Amount;
use BalanceDesk\Balances\Support\BalanceType;
use BalanceDesk\Balances\Support\BalanceTypes;
use Bavix\Wallet\Internal\Exceptions\TransactionFailedException;
use Bavix\Wallet\Internal\Service\LockServiceInterface;
use Bavix\Wallet\Models\Wallet;
use Bavix\Wallet\Services\AtomicServiceInterface;
use Bavix\Wallet\Services\BookkeeperServiceInterface;
use Bavix\Wallet\Services\RegulatorServiceInterface;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Throwable;

/**
 * The one entry point for changing a balance with an audit trail.
 *
 * Every method:
 *  - validates the amount against the balance type (no float maths, no silent rounding),
 *  - requires a reason (OperationContext),
 *  - runs inside one DB transaction with a row lock (SELECT ... FOR UPDATE) on every wallet involved,
 *    and resyncs bavix's balance cache from the locked row so decisions never use a stale balance,
 *  - is idempotent when the context carries an idempotency key (a replay of the same request returns
 *    the first result; the same key with a different wallet, type or amount throws IdempotencyKeyReused),
 *  - writes one append-only BalanceOperation row and fires BalanceOperationRecorded after commit.
 *
 * Calling $user->deposit() directly still works but skips all of the above (and freezes). Unless
 * bavix is configured with a shared lock and cache driver (wallet.lock.driver / wallet.cache.driver,
 * e.g. redis), such direct calls can also overwrite balances written by this service.
 */
final class Balances
{
    use DetectsConcurrencyErrors;

    /** How many of the callers' transactions a deadlock ended, to tell whether a change from before it is still pending. */
    private int $endedTransactions = 0;

    /** Whether the caller may still be carrying on in a transaction that a deadlock ended. */
    private bool $afterDeadlock = false;

    public function __construct(
        private readonly AtomicServiceInterface $atomic,
        private readonly BookkeeperServiceInterface $bookkeeper,
        private readonly RegulatorServiceInterface $regulator,
        private readonly BalanceTypes $types,
        private readonly Dispatcher $events,
        private readonly LockServiceInterface $locks,
    ) {}

    public function credit(Wallet $wallet, string|int|float $amount, OperationContext $context): BalanceOperation
    {
        $type = $this->typeOf($wallet);
        $amount = Amount::positive($amount, $type->decimalPlaces);

        $expect = ['type' => OperationType::Credit, 'wallet_id' => $wallet->getKey(), 'amount' => $amount];

        return $this->guarded([$wallet], $context, $expect, function () use ($wallet, $type, $amount, $context): BalanceOperation {
            $this->assertNotFrozen($wallet);
            $this->assertWithinLimit($type, $amount, $context);

            $before = $this->lockedBalance($wallet);
            $uuid = (string) Str::uuid();
            $transaction = $wallet->depositFloat($amount, $this->transactionMeta($uuid, $context));

            return $this->record(
                uuid: $uuid,
                type: OperationType::Credit,
                wallet: $wallet,
                balanceType: $type,
                amount: $amount,
                before: $before,
                after: Amount::add($before, $amount, $type->decimalPlaces),
                context: $context,
                transactionUuids: [$transaction->uuid],
            );
        });
    }

    public function debit(Wallet $wallet, string|int|float $amount, OperationContext $context): BalanceOperation
    {
        $type = $this->typeOf($wallet);
        $amount = Amount::positive($amount, $type->decimalPlaces);

        $expect = ['type' => OperationType::Debit, 'wallet_id' => $wallet->getKey(), 'amount' => Amount::negate($amount)];

        return $this->guarded([$wallet], $context, $expect, function () use ($wallet, $type, $amount, $context): BalanceOperation {
            $this->assertNotFrozen($wallet);
            $this->assertWithinLimit($type, $amount, $context);

            $before = $this->lockedBalance($wallet);
            $this->assertCanCover($type, $before, $amount);

            $uuid = (string) Str::uuid();
            // We checked the balance ourselves (respecting allow_negative), so force past bavix's own check.
            $transaction = $wallet->forceWithdrawFloat($amount, $this->transactionMeta($uuid, $context));

            return $this->record(
                uuid: $uuid,
                type: OperationType::Debit,
                wallet: $wallet,
                balanceType: $type,
                amount: Amount::negate($amount),
                before: $before,
                after: Amount::sub($before, $amount, $type->decimalPlaces),
                context: $context,
                transactionUuids: [$transaction->uuid],
            );
        });
    }

    /** Set the balance to an exact figure, e.g. after a support investigation. Records the signed difference. */
    public function adjustTo(Wallet $wallet, string|int|float $target, OperationContext $context): BalanceOperation
    {
        $type = $this->typeOf($wallet);
        $target = Amount::target($target, $type->decimalPlaces, $type->allowNegative);

        $expect = ['type' => OperationType::Adjust, 'wallet_id' => $wallet->getKey(), 'balance_after' => $target];

        return $this->guarded([$wallet], $context, $expect, function () use ($wallet, $type, $target, $context): BalanceOperation {
            $this->assertNotFrozen($wallet);

            $before = $this->lockedBalance($wallet);
            $delta = Amount::sub($target, $before, $type->decimalPlaces);

            if (Amount::isZero($delta)) {
                throw new OperationNotAllowed('The balance is already at that amount.');
            }

            $this->assertWithinLimit($type, Amount::abs($delta), $context);

            $uuid = (string) Str::uuid();
            $meta = $this->transactionMeta($uuid, $context);

            $transaction = Amount::isNegative($delta)
                ? $wallet->forceWithdrawFloat(Amount::abs($delta), $meta)
                : $wallet->depositFloat($delta, $meta);

            return $this->record(
                uuid: $uuid,
                type: OperationType::Adjust,
                wallet: $wallet,
                balanceType: $type,
                amount: $delta,
                before: $before,
                after: $target,
                context: $context,
                transactionUuids: [$transaction->uuid],
            );
        });
    }

    public function transfer(Wallet $from, Wallet $to, string|int|float $amount, OperationContext $context): BalanceOperation
    {
        if ($from->is($to)) {
            throw new OperationNotAllowed('Choose a different wallet to transfer to.');
        }

        if ($from->slug !== $to->slug || $from->decimal_places !== $to->decimal_places) {
            throw new OperationNotAllowed('Transfers must be between wallets of the same balance type.');
        }

        $type = $this->typeOf($from);
        $amount = Amount::positive($amount, $type->decimalPlaces);

        $expect = [
            'type' => OperationType::Transfer,
            'wallet_id' => $from->getKey(),
            'counterparty_wallet_id' => $to->getKey(),
            'amount' => Amount::negate($amount),
        ];

        return $this->guarded([$from, $to], $context, $expect, function () use ($from, $to, $type, $amount, $context): BalanceOperation {
            $this->assertNotFrozen($from);
            $this->assertNotFrozen($to);
            $this->assertWithinLimit($type, $amount, $context);

            $before = $this->lockedBalance($from);
            $this->assertCanCover($type, $before, $amount);
            $toBefore = $this->lockedBalance($to);

            $uuid = (string) Str::uuid();
            $transfer = $from->forceTransferFloat($to, $amount, $this->transactionMeta($uuid, $context));

            return $this->record(
                uuid: $uuid,
                type: OperationType::Transfer,
                wallet: $from,
                balanceType: $type,
                amount: Amount::negate($amount),
                before: $before,
                after: Amount::sub($before, $amount, $type->decimalPlaces),
                context: $context->withMeta([
                    'counterparty_balance_before' => $toBefore,
                    'counterparty_balance_after' => Amount::add($toBefore, $amount, $type->decimalPlaces),
                    'transfer_uuid' => $transfer->uuid,
                ]),
                transactionUuids: [$transfer->withdraw->uuid, $transfer->deposit->uuid],
                counterparty: $to,
            );
        });
    }

    /** Undo a credit, debit or adjustment with an equal and opposite entry. Each operation can be reversed once. */
    public function reverse(BalanceOperation $original, OperationContext $context): BalanceOperation
    {
        if (! $original->type->isReversible()) {
            throw new OperationNotAllowed("A {$original->type->label()} cannot be reversed here.");
        }

        /** @var Wallet $wallet */
        $wallet = $original->wallet()->firstOrFail();
        $type = $this->typeOf($wallet);

        try {
            $amount = Amount::scale(Amount::negate($original->amount), $type->decimalPlaces);
        } catch (RoundingNecessaryException) {
            throw new OperationNotAllowed("This operation was made with more than the {$type->decimalPlaces} decimal places its wallet has now, so it cannot be reversed exactly.");
        }

        $expect = ['type' => OperationType::Reversal, 'reverses_operation_id' => $original->getKey()];

        return $this->guarded(
            [$wallet],
            $context,
            $expect,
            function () use ($wallet, $type, $amount, $original, $context): BalanceOperation {
                if ($original->reversedBy()->exists()) {
                    throw new OperationNotAllowed('This operation has already been reversed.');
                }

                $this->assertNotFrozen($wallet);

                $before = $this->lockedBalance($wallet);
                $uuid = (string) Str::uuid();
                $meta = $this->transactionMeta($uuid, $context);

                if (Amount::isNegative($amount)) {
                    $this->assertCanCover($type, $before, Amount::abs($amount));
                    $transaction = $wallet->forceWithdrawFloat(Amount::abs($amount), $meta);
                } else {
                    $transaction = $wallet->depositFloat($amount, $meta);
                }

                return $this->record(
                    uuid: $uuid,
                    type: OperationType::Reversal,
                    wallet: $wallet,
                    balanceType: $type,
                    amount: $amount,
                    before: $before,
                    after: Amount::add($before, $amount, $type->decimalPlaces),
                    context: $context,
                    transactionUuids: [$transaction->uuid],
                    reverses: $original,
                );
            },
            // The unique index on reverses_operation_id lets only one of two racing reversals through.
            conflictMessage: 'This operation has already been reversed.',
        );
    }

    /** Block every balance change on this wallet (through this package) until it is unfrozen. */
    public function freeze(Wallet $wallet, OperationContext $context): BalanceOperation
    {
        $type = $this->typeOf($wallet);

        $expect = ['type' => OperationType::Freeze, 'wallet_id' => $wallet->getKey()];

        return $this->guarded([$wallet], $context, $expect, function () use ($wallet, $type, $context): BalanceOperation {
            if ($this->isFrozen($wallet)) {
                throw new OperationNotAllowed('This wallet is already frozen.');
            }

            WalletFreeze::query()->create([
                'wallet_id' => $wallet->getKey(),
                'reason' => $context->reason,
                'actor_type' => $context->actor?->getMorphClass(),
                'actor_id' => $context->actor?->getKey(),
            ]);

            $balance = $this->lockedBalance($wallet);

            return $this->record(
                uuid: (string) Str::uuid(),
                type: OperationType::Freeze,
                wallet: $wallet,
                balanceType: $type,
                amount: '0',
                before: $balance,
                after: $balance,
                context: $context,
            );
        }, conflictMessage: 'This wallet is already frozen.');
    }

    public function unfreeze(Wallet $wallet, OperationContext $context): BalanceOperation
    {
        $type = $this->typeOf($wallet);

        $expect = ['type' => OperationType::Unfreeze, 'wallet_id' => $wallet->getKey()];

        return $this->guarded([$wallet], $context, $expect, function () use ($wallet, $type, $context): BalanceOperation {
            $deleted = WalletFreeze::query()->where('wallet_id', $wallet->getKey())->delete();

            if ($deleted === 0) {
                throw new OperationNotAllowed('This wallet is not frozen.');
            }

            $balance = $this->lockedBalance($wallet);

            return $this->record(
                uuid: (string) Str::uuid(),
                type: OperationType::Unfreeze,
                wallet: $wallet,
                balanceType: $type,
                amount: '0',
                before: $balance,
                after: $balance,
                context: $context,
            );
        });
    }

    public function isFrozen(Wallet $wallet): bool
    {
        return WalletFreeze::query()->where('wallet_id', $wallet->getKey())->exists();
    }

    /**
     * Current balance as a decimal string at the wallet's precision, e.g. "12.50".
     *
     * This reads the row, because bavix's cached figure can be stale in long-running processes
     * (queue workers, Octane). The exception is a wallet with changes earlier in the caller's
     * transaction: bavix writes those to the row on commit, so until then it has the right figure.
     */
    public function balanceOf(Wallet $wallet): string
    {
        $pending = $wallet->getConnection()->transactionLevel() > 0
            && ! BigDecimal::of($this->regulator->diff($wallet))->isZero();

        if ($pending || ! $wallet->exists) {
            return $this->lockedBalance($wallet);
        }

        $minor = $wallet->newQueryWithoutScopes()->whereKey($wallet->getKey())->toBase()->value('balance');

        return Amount::fromMinor((string) ($minor ?? 0), $wallet->decimal_places);
    }

    /** The balance bavix works from. Only current for a wallet that lockAndSync() has just locked. */
    private function lockedBalance(Wallet $wallet): string
    {
        return Amount::fromMinor((string) $wallet->balance, $wallet->decimal_places);
    }

    private function typeOf(Wallet $wallet): BalanceType
    {
        // More places than the audit table keeps would be rounded there, and a reversal
        // or a replay would then work from the rounded amount.
        if ($wallet->decimal_places > Amount::MAX_DECIMAL_PLACES) {
            throw new OperationNotAllowed(
                "This wallet uses {$wallet->decimal_places} decimal places. At most ".Amount::MAX_DECIMAL_PLACES.' decimal places are supported.'
            );
        }

        return $this->types->forWallet($wallet);
    }

    /**
     * @param  list<Wallet>  $wallets
     * @param  array<string, mixed>  $expect  attributes a replayed operation must match
     * @param  Closure(): BalanceOperation  $callback
     */
    private function guarded(
        array $wallets,
        OperationContext $context,
        array $expect,
        Closure $callback,
        string $conflictMessage = 'Another change to this wallet happened at the same time. Refresh and try again.',
    ): BalanceOperation {
        $context->assertValid();

        if (($existing = $this->findReplay($context, $expect)) !== null) {
            return $existing;
        }

        // Lock in primary-key order (here for bavix's cache locks, and in lockAndSync's
        // ORDER BY ... FOR UPDATE for the rows) so two opposite transfers cannot deadlock.
        usort($wallets, fn (Wallet $a, Wallet $b): int => $a->getKey() <=> $b->getKey());

        // Inside the caller's own transaction bavix neither opens nor rolls back one of its own.
        $nested = $wallets[0]->getConnection()->transactionLevel() > 0;

        $this->assertNotAfterDeadlock($wallets[0]);

        // Not so after a schema change on MySQL, which commits it. What it changed is final then.
        $callersIsOpen = $nested && $wallets[0]->getConnection()->getPdo()->inTransaction();

        $free = array_filter(array_column($wallets, 'uuid'), fn (string $uuid): bool => ! $this->locks->isBlocked($uuid));
        $hasLocks = false;
        $registered = false;

        $operation = function () use ($wallets, $context, $expect, $callback, &$hasLocks, &$registered): BalanceOperation {
            $hasLocks = true;
            $this->lockAndSync($wallets);
            $registered = true;

            return $this->findReplay($context, $expect) ?? $callback();
        };

        try {
            return $this->atomic->blocks(
                $wallets,
                $nested ? fn (): BalanceOperation => $this->inSavepoint($wallets, $operation) : $operation,
            );
        } catch (Throwable $exception) {
            $exception = $this->unwrap($exception);

            // bavix lets go of registered wallets when the caller's transaction ends. It would keep
            // the locks this call took on others until they time out, and refuse the next request.
            if ($nested && $hasLocks && ! $registered) {
                $this->locks->releases($free);
            }

            if ($callersIsOpen && $this->endedCallersTransaction($exception, $wallets[0]->getConnection())) {
                // Nothing of that transaction is left, so bavix must not write its changes either if
                // the caller catches this and commits.
                $this->regulator->purge();
                $this->endedTransactions++;
                $this->afterDeadlock = true;

                throw $exception;
            }

            if ($exception instanceof LockTimeoutException
                || $exception instanceof DeadlockException
                || ($exception instanceof QueryException && $this->causedByConcurrencyError($exception))) {
                throw new WalletBusy(previous: $exception);
            }

            if ($exception instanceof UniqueConstraintViolationException) {
                // A concurrent request with the same idempotency key committed first.
                if (($existing = $this->findReplay($context, $expect, latest: $nested)) !== null) {
                    return $existing;
                }

                throw new OperationNotAllowed($conflictMessage);
            }

            throw $exception;
        }
    }

    /**
     * Run an operation inside the caller's open transaction so that, if it fails, nothing of it
     * stays there. bavix writes its ledger entry before our audit row, so a failure in between
     * would otherwise leave the money moved when the caller catches the exception and commits.
     *
     * The savepoint undoes the rows. bavix also holds each wallet's pending change in memory until
     * the outermost commit, so what the operation added there is taken back: now if it fails, or
     * later if the caller rolls back a nested transaction around it and commits the outer one.
     *
     * @param  list<Wallet>  $wallets
     * @param  Closure(): BalanceOperation  $operation
     */
    private function inSavepoint(array $wallets, Closure $operation): BalanceOperation
    {
        $connection = $wallets[0]->getConnection();

        return $connection->transaction(function () use ($connection, $wallets, $operation): BalanceOperation {
            $before = $this->pendingChanges($wallets);

            try {
                $result = $operation();
                $added = $this->pendingChanges($wallets, since: $before);
                $ended = $this->endedTransactions;
                $callersLevel = $connection->transactionLevel() - 1;

                // Laravel runs this when this savepoint, or any transaction of the caller around it,
                // is rolled back. It isn't the TransactionRolledBack event, because Laravel doesn't
                // fire that for a nested transaction that ends in a deadlock or a lock timeout.
                // It needs Laravel 13.21, the first to run this for a savepoint that already ended;
                // composer.json asks for a later one.
                $connection->afterRollBack(function () use ($connection, $wallets, $added, $ended, $callersLevel): void {
                    // Laravel goes by the connection's name, so a rollback on another connection of the
                    // same name ("mysql::write") runs this too. That one leaves our level as it was.
                    if ($connection->transactionLevel() < $callersLevel && $ended === $this->endedTransactions) {
                        $this->takeBack($wallets, $added);
                    }
                });

                return $result;
            } catch (Throwable $exception) {
                $this->takeBack($wallets, $this->pendingChanges($wallets, since: $before));

                throw $exception;
            }
        });
    }

    /**
     * What bavix will add to each wallet's row on commit, in the wallet's smallest unit.
     *
     * @param  list<Wallet>  $wallets
     * @param  list<BigDecimal>|null  $since  subtract these earlier figures
     * @return list<BigDecimal>
     */
    private function pendingChanges(array $wallets, ?array $since = null): array
    {
        return array_map(
            fn (Wallet $wallet, ?BigDecimal $earlier): BigDecimal => BigDecimal::of($this->regulator->diff($wallet))->minus($earlier ?? 0),
            $wallets,
            $since ?? [],
        );
    }

    /**
     * @param  list<Wallet>  $wallets
     * @param  list<BigDecimal>  $changes
     */
    private function takeBack(array $wallets, array $changes): void
    {
        foreach ($wallets as $index => $wallet) {
            if (! $changes[$index]->isZero()) {
                $this->regulator->decrease($wallet, (string) $changes[$index]);
            }
        }
    }

    /**
     * MySQL answers a deadlock by rolling back the whole transaction, the caller's work included. With
     * innodb_rollback_on_timeout it does the same when a lock wait times out. "Nothing was changed"
     * would be untrue, so the caller gets Laravel's DeadlockException, which DB::transaction() also
     * needs to see to run its remaining attempts.
     */
    private function endedCallersTransaction(Throwable $exception, Connection $connection): bool
    {
        if (! $exception instanceof DeadlockException || ! $connection instanceof MySqlConnection) {
            return false;
        }

        // PDO only learns that the transaction is over from the next statement that works. Without
        // one, the caller's commit would also seem to succeed and announce what MySQL undid.
        $connection->scalar('select 1', useReadPdo: false);

        return ! $connection->getPdo()->inTransaction();
    }

    /**
     * Refuse a call in a transaction that a deadlock has already ended, when the caller caught that
     * exception and carried on. Laravel still counts the transaction as open, but every statement now
     * commits at once and a row lock holds nobody back, so the call could overwrite another
     * process's change.
     *
     * It has to be an exception Laravel knows as a concurrency error: for any other one, a nested
     * DB::transaction() fails to roll back to its savepoint, which is gone, and the outer one then
     * ends as if it had been committed.
     *
     * A transaction that a schema change committed isn't refused. What bavix still has to write
     * belongs to ledger entries that are final by then, and it would drop that on a rollback.
     */
    private function assertNotAfterDeadlock(Wallet $wallet): void
    {
        $connection = $wallet->getConnection();

        $this->afterDeadlock = $this->afterDeadlock
            && $connection->transactionLevel() > 0
            && ! $connection->getPdo()->inTransaction();

        if ($this->afterDeadlock) {
            throw new DeadlockException('A deadlock has already ended this transaction. Nothing was changed. Run the whole transaction again.', 40001);
        }
    }

    /**
     * Take a database row lock on every wallet, then make bavix work from the locked row.
     *
     * bavix keeps balances in a cache (per process with its default "array" driver) and writes the
     * absolute balance back on commit. Without this, a worker that read a balance earlier could
     * approve a debit against a stale figure and overwrite a change another process committed.
     * bavix's atomic fork reads the balance lazily, so syncing here (before any balance read inside
     * the block) means every decision and bavix's final write both start from the locked row.
     *
     * @param  list<Wallet>  $wallets  sorted by primary key
     */
    private function lockAndSync(array $wallets): void
    {
        $first = $wallets[0];

        // bavix opens no transaction when it believes this process already holds the wallet, which
        // a refused bavix call inside an earlier transaction can leave behind for a few seconds.
        // Nothing would be locked or written back then, so refuse instead.
        if ($first->getConnection()->transactionLevel() === 0) {
            throw new WalletBusy;
        }

        $rows = $first->newQuery()
            ->whereKey(array_map(fn (Wallet $wallet): mixed => $wallet->getKey(), $wallets))
            ->orderBy($first->getKeyName())
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (Wallet $row): string => (string) $row->getKey());

        foreach ($wallets as $wallet) {
            $row = $rows->get((string) $wallet->getKey())
                ?? throw new OperationNotAllowed('This wallet no longer exists.');

            $balance = (string) $row->getRawOriginal('balance', 0);

            $wallet->setAttribute('balance', $balance);
            $wallet->syncOriginalAttribute('balance');
            $this->bookkeeper->sync($wallet, $balance);
        }

        // Register every wallet with bavix (a change of zero), so it lets go of them when the
        // transaction ends even if the operation is refused. This has to follow all the syncs:
        // it reads the balances, which must already be the locked ones.
        foreach ($wallets as $wallet) {
            $this->regulator->increase($wallet, 0);
        }
    }

    /**
     * bavix wraps anything thrown inside its DB transaction in TransactionFailedException
     * (unless a transaction was already open). Surface our own exceptions, unique-key
     * violations, lock timeouts and database errors so callers can catch them by type.
     */
    private function unwrap(Throwable $exception): Throwable
    {
        $previous = $exception->getPrevious();

        if ($exception instanceof TransactionFailedException
            && ($previous instanceof BalanceException
                || $previous instanceof UniqueConstraintViolationException
                || $previous instanceof LockTimeoutException
                || $previous instanceof DeadlockException
                || $previous instanceof QueryException)) {
            return $previous;
        }

        return $exception;
    }

    /**
     * @param  array<string, mixed>  $expect
     * @param  bool  $latest  read past the caller's snapshot (MySQL REPEATABLE READ), which only a locking read does
     */
    private function findReplay(OperationContext $context, array $expect, bool $latest = false): ?BalanceOperation
    {
        if ($context->idempotencyKey === null) {
            return null;
        }

        $existing = BalanceOperation::query()
            ->where('idempotency_key', $context->idempotencyKey)
            ->when($latest, fn (Builder $query) => $query->sharedLock())
            ->first();

        if ($existing === null) {
            return null;
        }

        // MySQL's default collations ignore letter case, so the lookup can find someone else's key.
        if ($existing->idempotency_key !== $context->idempotencyKey) {
            throw new IdempotencyKeyReused("The idempotency key [{$context->idempotencyKey}] differs only in letter case or trailing spaces from one that is already used (#{$existing->getKey()}).");
        }

        foreach ($expect as $attribute => $value) {
            $actual = $existing->getAttribute($attribute);

            $same = match (true) {
                $value instanceof OperationType => $actual === $value,
                in_array($attribute, ['amount', 'balance_after'], true) => $actual !== null && Amount::compare((string) $actual, (string) $value) === 0,
                default => (string) $actual === (string) $value,
            };

            if (! $same) {
                throw new IdempotencyKeyReused("The idempotency key [{$context->idempotencyKey}] was already used for a different operation (#{$existing->getKey()}).");
            }
        }

        return $existing;
    }

    private function assertNotFrozen(Wallet $wallet): void
    {
        // Inside the caller's transaction a plain read can miss a freeze committed since it began
        // (MySQL REPEATABLE READ); a locking read can't. In our own, the first read follows the lock.
        $frozen = WalletFreeze::query()
            ->where('wallet_id', $wallet->getKey())
            ->when($wallet->getConnection()->transactionLevel() > 1, fn (Builder $query) => $query->sharedLock())
            ->exists();

        if ($frozen) {
            throw new WalletFrozen;
        }
    }

    private function assertWithinLimit(BalanceType $type, string $amount, OperationContext $context): void
    {
        if ($type->maxSingleOperation === null || $context->bypassLimits) {
            return;
        }

        if (Amount::compare($amount, $type->maxSingleOperation) > 0) {
            throw new AmountExceedsLimit("The most you can move in one {$type->label} operation is {$type->maxSingleOperation}.");
        }
    }

    private function assertCanCover(BalanceType $type, string $balance, string $amount): void
    {
        if (! $type->allowNegative && Amount::compare($balance, $amount) < 0) {
            throw new InsufficientBalance("The balance is {$balance}, which is less than {$amount}.");
        }
    }

    /** @return array<string, mixed> */
    private function transactionMeta(string $operationUuid, OperationContext $context): array
    {
        return [
            'balance_operation' => $operationUuid,
            'reason' => $context->reason,
            'reason_code' => $context->reasonCode,
        ];
    }

    /** @param  list<string>  $transactionUuids */
    private function record(
        string $uuid,
        OperationType $type,
        Wallet $wallet,
        BalanceType $balanceType,
        string $amount,
        ?string $before,
        ?string $after,
        OperationContext $context,
        array $transactionUuids = [],
        ?Wallet $counterparty = null,
        ?BalanceOperation $reverses = null,
    ): BalanceOperation {
        $operation = BalanceOperation::query()->create([
            'uuid' => $uuid,
            'idempotency_key' => $context->idempotencyKey,
            'type' => $type,
            'balance_type' => $balanceType->key,
            'wallet_id' => $wallet->getKey(),
            'counterparty_wallet_id' => $counterparty?->getKey(),
            'holder_type' => $wallet->holder_type,
            'holder_id' => (string) $wallet->holder_id,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
            'reason' => trim($context->reason),
            'reason_code' => $context->reasonCode,
            'actor_type' => $context->actor?->getMorphClass(),
            'actor_id' => $context->actor?->getKey(),
            'transaction_uuids' => $transactionUuids,
            'reverses_operation_id' => $reverses?->getKey(),
            'meta' => $context->meta === [] ? null : $context->meta,
            'ip_address' => $context->ipAddress,
        ]);

        $this->events->dispatch(new BalanceOperationRecorded($operation));

        return $operation;
    }
}
