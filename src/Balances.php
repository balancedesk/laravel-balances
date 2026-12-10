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
use Bavix\Wallet\Models\Wallet;
use Bavix\Wallet\Services\AtomicServiceInterface;
use Bavix\Wallet\Services\BookkeeperServiceInterface;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DetectsConcurrencyErrors;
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

    public function __construct(
        private readonly AtomicServiceInterface $atomic,
        private readonly BookkeeperServiceInterface $bookkeeper,
        private readonly BalanceTypes $types,
        private readonly Dispatcher $events,
    ) {}

    public function credit(Wallet $wallet, string|int $amount, OperationContext $context): BalanceOperation
    {
        $type = $this->types->forWallet($wallet);
        $amount = Amount::positive($amount, $type->decimalPlaces);

        $expect = ['type' => OperationType::Credit, 'wallet_id' => $wallet->getKey(), 'amount' => $amount];

        return $this->guarded([$wallet], $context, $expect, function () use ($wallet, $type, $amount, $context): BalanceOperation {
            $this->assertNotFrozen($wallet);
            $this->assertWithinLimit($type, $amount, $context);

            $before = $this->balanceOf($wallet);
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

    public function debit(Wallet $wallet, string|int $amount, OperationContext $context): BalanceOperation
    {
        $type = $this->types->forWallet($wallet);
        $amount = Amount::positive($amount, $type->decimalPlaces);

        $expect = ['type' => OperationType::Debit, 'wallet_id' => $wallet->getKey(), 'amount' => Amount::negate($amount)];

        return $this->guarded([$wallet], $context, $expect, function () use ($wallet, $type, $amount, $context): BalanceOperation {
            $this->assertNotFrozen($wallet);
            $this->assertWithinLimit($type, $amount, $context);

            $before = $this->balanceOf($wallet);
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
    public function adjustTo(Wallet $wallet, string|int $target, OperationContext $context): BalanceOperation
    {
        $type = $this->types->forWallet($wallet);
        $target = Amount::target($target, $type->decimalPlaces, $type->allowNegative);

        $expect = ['type' => OperationType::Adjust, 'wallet_id' => $wallet->getKey(), 'balance_after' => $target];

        return $this->guarded([$wallet], $context, $expect, function () use ($wallet, $type, $target, $context): BalanceOperation {
            $this->assertNotFrozen($wallet);

            $before = $this->balanceOf($wallet);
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

    public function transfer(Wallet $from, Wallet $to, string|int $amount, OperationContext $context): BalanceOperation
    {
        if ($from->is($to)) {
            throw new OperationNotAllowed('Choose a different wallet to transfer to.');
        }

        if ($from->slug !== $to->slug || $from->decimal_places !== $to->decimal_places) {
            throw new OperationNotAllowed('Transfers must be between wallets of the same balance type.');
        }

        $type = $this->types->forWallet($from);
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

            $before = $this->balanceOf($from);
            $this->assertCanCover($type, $before, $amount);
            $toBefore = $this->balanceOf($to);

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
        $type = $this->types->forWallet($wallet);
        $amount = Amount::scale(Amount::negate($original->amount), $type->decimalPlaces);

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

                $before = $this->balanceOf($wallet);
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
        $type = $this->types->forWallet($wallet);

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

            $balance = $this->balanceOf($wallet);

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
        $type = $this->types->forWallet($wallet);

        $expect = ['type' => OperationType::Unfreeze, 'wallet_id' => $wallet->getKey()];

        return $this->guarded([$wallet], $context, $expect, function () use ($wallet, $type, $context): BalanceOperation {
            $deleted = WalletFreeze::query()->where('wallet_id', $wallet->getKey())->delete();

            if ($deleted === 0) {
                throw new OperationNotAllowed('This wallet is not frozen.');
            }

            $balance = $this->balanceOf($wallet);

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
     * Outside a transaction this reads the committed row, because bavix's cached figure can be
     * stale in long-running processes (queue workers, Octane). Inside a transaction it asks bavix,
     * which includes changes made earlier in the same transaction that are not written yet.
     */
    public function balanceOf(Wallet $wallet): string
    {
        if ($wallet->exists && $wallet->getConnection()->transactionLevel() === 0) {
            $minor = $wallet->newQueryWithoutScopes()->whereKey($wallet->getKey())->toBase()->value('balance');

            return Amount::fromMinor((string) ($minor ?? 0), $wallet->decimal_places);
        }

        return Amount::fromMinor((string) $wallet->balance, $wallet->decimal_places);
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

        try {
            return $this->atomic->blocks($wallets, function () use ($wallets, $context, $expect, $callback): BalanceOperation {
                $this->lockAndSync($wallets);

                return $this->findReplay($context, $expect) ?? $callback();
            });
        } catch (Throwable $exception) {
            $exception = $this->unwrap($exception);

            if ($exception instanceof LockTimeoutException
                || ($exception instanceof QueryException && $this->causedByConcurrencyError($exception))) {
                throw new WalletBusy;
            }

            if ($exception instanceof UniqueConstraintViolationException) {
                // A concurrent request with the same idempotency key committed first.
                if (($existing = $this->findReplay($context, $expect)) !== null) {
                    return $existing;
                }

                throw new OperationNotAllowed($conflictMessage);
            }

            throw $exception;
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
                || $previous instanceof QueryException)) {
            return $previous;
        }

        return $exception;
    }

    /** @param  array<string, mixed>  $expect */
    private function findReplay(OperationContext $context, array $expect): ?BalanceOperation
    {
        if ($context->idempotencyKey === null) {
            return null;
        }

        $existing = BalanceOperation::query()->where('idempotency_key', $context->idempotencyKey)->first();

        if ($existing === null) {
            return null;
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
        if ($this->isFrozen($wallet)) {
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
