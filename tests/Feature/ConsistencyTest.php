<?php

declare(strict_types=1);

use BalanceDesk\Balances\Enums\OperationType;
use BalanceDesk\Balances\Exceptions\IdempotencyKeyReused;
use BalanceDesk\Balances\Exceptions\InsufficientBalance;
use BalanceDesk\Balances\Exceptions\WalletBusy;
use BalanceDesk\Balances\Facades\Balances;
use BalanceDesk\Balances\Models\BalanceOperation;
use BalanceDesk\Balances\Support\LedgerCheck;
use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Services\AtomicServiceInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * bavix caches balances per process by default and writes the absolute balance on commit.
 * These tests make this process hold a stale cached balance while "another process" has
 * changed the row, and check that Balances decides and writes from the database row.
 *
 * SQLite cannot show two real processes racing; the PostgreSQL CI job covers that.
 */

it('refuses an overdraft when this process has a stale, higher cached balance', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 100, because());          // this process now caches 100
    anotherProcessSetsBalance($wallet, 0);               // the customer spent it elsewhere

    expect(fn () => Balances::debit($wallet, 30, because('Redeemed in store')))
        ->toThrow(InsufficientBalance::class);

    expect(dbBalance($wallet))->toBe('0');
});

it('allows a debit when this process has a stale, lower cached balance', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    expect(Balances::balanceOf($wallet))->toBe('0');     // this process now caches 0
    anotherProcessSetsBalance($wallet, 100);

    $operation = Balances::debit($wallet, 30, because('Redeemed in store'));

    expect($operation->balance_before)->toBeAmount('100')
        ->and($operation->balance_after)->toBeAmount('70')
        ->and(dbBalance($wallet))->toBe('70');
});

it('sets an exact balance from the database row, not the cache', function (): void {
    $wallet = makeUser()->balanceWallet('store_credit');
    Balances::credit($wallet, '10.00', because());       // caches 1000 minor units
    anotherProcessSetsBalance($wallet, 4000);            // 40.00 in the database

    $operation = Balances::adjustTo($wallet, '25.00', because('Correction after audit'));

    expect($operation->amount)->toBeAmount('-15')
        ->and(dbBalance($wallet))->toBe('2500');
});

it('transfers from the database rows of both wallets', function (): void {
    $from = makeUser('Alice')->balanceWallet('points');
    $to = makeUser('Bob')->balanceWallet('points');
    Balances::credit($from, 10, because());
    Balances::credit($to, 10, because());
    anotherProcessSetsBalance($from, 500);
    anotherProcessSetsBalance($to, 7);

    Balances::transfer($from, $to, 200, because('Merged duplicate accounts'));

    expect(dbBalance($from))->toBe('300')
        ->and(dbBalance($to))->toBe('207');
});

it('works inside the caller\'s own database transaction', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    DB::transaction(function () use ($wallet): void {
        Balances::credit($wallet, 100, because('Order 1 points'));
        Balances::credit($wallet, 50, because('Order 2 points'));
        Balances::debit($wallet, 30, because('Redeemed in store'));

        expect(Balances::balanceOf($wallet))->toBe('120');
    });

    expect(dbBalance($wallet))->toBe('120')
        ->and(BalanceOperation::query()->count())->toBe(3);
});

it('leaves nothing behind when the caller\'s transaction rolls back, and keeps working', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because());

    try {
        DB::transaction(function () use ($wallet): void {
            Balances::credit($wallet, 100, because('Order that failed'));

            throw new RuntimeException('Payment declined');
        });
    } catch (RuntimeException) {
    }

    Balances::credit($wallet, 5, because());

    expect(dbBalance($wallet))->toBe('15')
        ->and(BalanceOperation::query()->count())->toBe(2);
});

it('refuses to replay an idempotency key for a different request', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    $other = makeUser()->balanceWallet('points');
    $context = because('Order 77 points')->idempotent('order-77-points');

    Balances::credit($wallet, 25, $context);

    expect(fn () => Balances::credit($wallet, 30, $context))->toThrow(IdempotencyKeyReused::class)
        ->and(fn () => Balances::credit($other, 25, $context))->toThrow(IdempotencyKeyReused::class)
        ->and(fn () => Balances::debit($wallet, 25, $context))->toThrow(IdempotencyKeyReused::class)
        ->and(Balances::balanceOf($wallet))->toBe('25')
        ->and(Balances::balanceOf($other))->toBe('0');
});

it('replays a reversal and an adjustment with the same key', function (): void {
    $wallet = makeUser()->balanceWallet('store_credit');
    $credit = Balances::credit($wallet, '15.00', because());

    $first = Balances::reverse($credit, because('Wrong customer')->idempotent('reverse-1'));
    $again = Balances::reverse($credit, because('Wrong customer')->idempotent('reverse-1'));

    $set = Balances::adjustTo($wallet, '3.5', because('Correction after audit')->idempotent('set-1'));
    $setAgain = Balances::adjustTo($wallet, '3.50', because('Correction after audit')->idempotent('set-1'));

    expect($again->is($first))->toBeTrue()
        ->and($setAgain->is($set))->toBeTrue()
        ->and(Balances::balanceOf($wallet))->toBe('3.50');
});

it('clears an idempotency key with idempotent(null)', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    $context = because('Order 10423 points')->idempotent('order-10423-points');

    Balances::credit($wallet, 120, $context);
    $debit = Balances::debit($wallet, 20, $context->idempotent(null));

    expect($debit->type)->toBe(OperationType::Debit)
        ->and($debit->idempotency_key)->toBeNull()
        ->and(Balances::balanceOf($wallet))->toBe('100');
});

it('reports wallets whose balance does not match their ledger', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 40, because());

    $this->artisan('balances:check')->assertSuccessful();

    DB::table('wallets')->where('id', $wallet->getKey())->update(['balance' => 45]);

    expect(app(LedgerCheck::class)->drift())->toHaveCount(1)
        ->and(app(LedgerCheck::class)->drift()[0])->toMatchArray(['balance' => '45', 'ledger' => '40']);
    $this->artisan('balances:check')->assertFailed();

    DB::table('wallets')->where('id', $wallet->getKey())->update(['balance' => 40]);
});

it('reports a database deadlock as WalletBusy, not a raw error', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    app()->instance(AtomicServiceInterface::class, new class implements AtomicServiceInterface
    {
        public function blocks(array $objects, callable $callback): mixed
        {
            throw new QueryException('pgsql', 'select 1', [], new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected'));
        }

        public function block(Wallet $object, callable $callback): mixed
        {
            return $this->blocks([$object], $callback);
        }
    });
    app()->forgetInstance(BalanceDesk\Balances\Balances::class);
    Balances::clearResolvedInstances();

    expect(fn () => Balances::credit($wallet, 5, because()))->toThrow(WalletBusy::class);
});
