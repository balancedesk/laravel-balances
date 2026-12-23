<?php

declare(strict_types=1);

use BalanceDesk\Balances\Exceptions\InsufficientBalance;
use BalanceDesk\Balances\Exceptions\WalletBusy;
use BalanceDesk\Balances\Exceptions\WalletFrozen;
use BalanceDesk\Balances\Facades\Balances;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Operations called inside the application's own DB::transaction(). bavix remembers, per PHP
 * process, that it holds a wallet's lock until that transaction ends. If a refused operation
 * leaves the memory behind, the next operation runs without a transaction and its balance is lost.
 */
it('keeps the next operation after one is refused inside the caller\'s transaction', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because());

    DB::transaction(function () use ($wallet): void {
        expect(fn () => Balances::debit($wallet, 50, because('Redeem attempt')))->toThrow(InsufficientBalance::class);
    });

    $operation = Balances::credit($wallet, 5, because('Next request'));

    expect($operation->balance_after)->toBeAmount('15')
        ->and(dbBalance($wallet))->toBe('15');
});

it('keeps the next operation after a refusal rolls back the caller\'s transaction', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because());

    expect(fn () => DB::transaction(fn () => Balances::debit($wallet, 50, because('Redeem attempt'))))
        ->toThrow(InsufficientBalance::class);

    Balances::credit($wallet, 5, because('Next request'));

    expect(dbBalance($wallet))->toBe('15');
});

it('keeps the next operation after a frozen wallet is refused inside the caller\'s transaction', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because());
    Balances::freeze($wallet, because('Chargeback under review'));

    expect(fn () => DB::transaction(fn () => Balances::credit($wallet, 5, because('Order points'))))
        ->toThrow(WalletFrozen::class);

    Balances::unfreeze($wallet, because('Chargeback resolved'));
    Balances::credit($wallet, 5, because('Order points again'));

    expect(dbBalance($wallet))->toBe('15');
});

it('keeps the next operation after a replay inside the caller\'s transaction', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because()->idempotent('order-1'));

    DB::transaction(fn () => Balances::credit($wallet, 10, because()->idempotent('order-1')));
    Balances::credit($wallet, 5, because('Next request'));

    expect(dbBalance($wallet))->toBe('15');
});

it('keeps both balances after a transfer is refused inside the caller\'s transaction', function (): void {
    $from = makeUser('Alice')->balanceWallet('points');
    $to = makeUser('Bob')->balanceWallet('points');
    Balances::credit($from, 10, because());
    Balances::credit($to, 3, because());

    DB::transaction(function () use ($from, $to): void {
        expect(fn () => Balances::transfer($from, $to, 50, because('Merge')))->toThrow(InsufficientBalance::class);
    });

    Balances::credit($from, 5, because('Next request'));
    Balances::credit($to, 5, because('Next request'));

    expect(dbBalance($from))->toBe('15')->and(dbBalance($to))->toBe('8');
});

/** Make the next wallet lock fail with a database error, once. */
function failNextWalletLock(string $message): void
{
    $failed = false;

    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$failed, $message): void {
        if (! $failed && DB::transactionLevel() > 0 && str_contains($sql, 'from "wallets" where "wallets"."id" in')) {
            $failed = true;

            throw new QueryException('testing', $sql, $bindings, new PDOException($message));
        }
    });
}

it('lets DB::transaction() retry after MySQL rolled the caller\'s transaction back', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    failNextWalletLock('Deadlock found when trying to get lock; try restarting transaction');
    $attempts = 0;

    DB::transaction(function () use ($wallet, &$attempts): void {
        $attempts++;
        Balances::credit($wallet, 10, because());
    }, attempts: 3);

    expect($attempts)->toBe(2)->and(dbBalance($wallet))->toBe('10');
});

it('reports a busy wallet with its cause when the caller\'s transaction is still usable', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    failNextWalletLock('Lock wait timeout exceeded; try restarting transaction');

    DB::transaction(function () use ($wallet): void {
        try {
            Balances::credit($wallet, 10, because());
            $this->fail('Expected WalletBusy');
        } catch (WalletBusy $busy) {
            expect($busy->getPrevious()?->getMessage())->toContain('Lock wait timeout');
        }

        Balances::credit($wallet, 5, because('Second try'));
    });

    expect(dbBalance($wallet))->toBe('5');
});
