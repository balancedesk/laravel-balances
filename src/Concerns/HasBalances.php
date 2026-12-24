<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Concerns;

use BalanceDesk\Balances\Exceptions\OperationNotAllowed;
use BalanceDesk\Balances\Support\BalanceTypes;
use Bavix\Wallet\Models\Wallet;
use Bavix\Wallet\Traits\HasWallets;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Add to a holder model that already uses bavix's HasWallet + HasWallets traits.
 *
 *     class User extends Authenticatable implements Wallet
 *     {
 *         use HasWallet, HasWallets, HasBalances;
 *     }
 *
 * @mixin HasWallets
 */
trait HasBalances
{
    /** Get (or lazily create) this holder's wallet for a configured balance type, e.g. "points". */
    public function balanceWallet(string $type): Wallet
    {
        $balanceType = app(BalanceTypes::class)->get($type);

        $wallet = $this->getWallet($balanceType->slug);

        if ($wallet !== null) {
            return $wallet;
        }

        try {
            // A savepoint, so that on PostgreSQL a lost race does not abort the caller's transaction.
            return $this->wallets()->getConnection()->transaction(fn (): Wallet => $this->createWallet([
                'name' => $balanceType->label,
                'slug' => $balanceType->slug,
                'decimal_places' => $balanceType->decimalPlaces,
                'meta' => ['balance_type' => $balanceType->key],
            ]));
        } catch (UniqueConstraintViolationException) {
            // Another request created it first (unique holder + slug index).
            // That index also counts a soft-deleted wallet, which getWallet() doesn't return.
            // Inside the caller's transaction a plain read can miss that wallet (MySQL REPEATABLE READ);
            // a locking read can't.
            $existing = $this->wallets()
                ->withTrashed()
                ->where('slug', $balanceType->slug)
                ->when($this->wallets()->getConnection()->transactionLevel() > 0, fn (Builder $query) => $query->sharedLock())
                ->firstOrFail();

            if ($existing->trashed()) {
                throw new OperationNotAllowed("This customer's {$balanceType->label} wallet was deleted. Restore it to use it again.");
            }

            return $existing;
        }
    }
}
