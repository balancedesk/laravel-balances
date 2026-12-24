<?php

declare(strict_types=1);

use BalanceDesk\Balances\Facades\Balances;
use Illuminate\Support\Facades\DB;

/*
 * Transactions on a second database connection while one with a Balances call is open. bavix
 * listens for the transactions of every connection but looks at the level of its own, so it took
 * the start or end of the other one for that of the wallet's.
 */
beforeEach(function (): void {
    config()->set('database.connections.other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
});

function otherTransaction(?Closure $work = null, bool $commit = true): void
{
    DB::connection('other')->beginTransaction();
    $work?->__invoke();
    $commit ? DB::connection('other')->commit() : DB::connection('other')->rollBack();
}

it('keeps a change when another connection runs a transaction after it', function (bool $commit): void {
    $wallet = makeUser()->balanceWallet('points');

    DB::transaction(function () use ($wallet, $commit): void {
        Balances::credit($wallet, 10, because());
        otherTransaction(commit: $commit);
        expect(Balances::balanceOf($wallet))->toBe('10');

        expect(Balances::credit($wallet, 5, because('Bonus'))->balance_after)->toBeAmount('15');
        otherTransaction(commit: $commit);
    });

    expect(dbBalance($wallet))->toBe('15');
})->with(['commits' => true, 'rolls back' => false]);

it('counts a change once when it is made inside another connection\'s transaction', function (bool $commit): void {
    $wallet = makeUser()->balanceWallet('points');

    DB::transaction(function () use ($wallet, $commit): void {
        // The wallet's own transaction decides, whatever becomes of the other one.
        otherTransaction(fn () => Balances::credit($wallet, 10, because()), $commit);
        expect(Balances::credit($wallet, 5, because('Bonus'))->balance_after)->toBeAmount('15');
    });

    expect(dbBalance($wallet))->toBe('15');
})->with(['commits' => true, 'rolls back' => false]);

it('tells a nested rollback on one connection from that on another', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    DB::transaction(function () use ($wallet): void {
        otherTransaction(function () use ($wallet): void {
            Balances::credit($wallet, 10, because());
            otherTransaction(fn () => Balances::credit($wallet, 5, because('Bonus')), commit: false);

            DB::beginTransaction();
            otherTransaction(fn () => Balances::credit($wallet, 100, because('Undone')));
            DB::rollBack();
        }, commit: false);
    });

    expect(dbBalance($wallet))->toBe('15');
});

it('keeps a change of its own when the caller\'s transaction is on another connection', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    otherTransaction(function () use ($wallet): void {
        Balances::credit($wallet, 10, because());
        expect(dbBalance($wallet))->toBe('10');
        otherTransaction(fn () => Balances::credit($wallet, 5, because('Bonus')), commit: false);
    }, commit: false);

    expect(dbBalance($wallet))->toBe('15');
});

it('keeps a direct bavix change when another connection runs a transaction after it', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    DB::transaction(function () use ($wallet): void {
        $wallet->deposit(10);
        otherTransaction();
    });

    expect(dbBalance($wallet))->toBe('10');
});

it('keeps a change when a second connection of the same name runs a transaction', function (bool $commit): void {
    $wallet = makeUser()->balanceWallet('points');

    // Laravel gives "mysql::write" its own connection and transactions, but names it "mysql" too.
    $second = DB::connection(DB::getDefaultConnection().'::write');
    expect($second)->not->toBe(DB::connection())
        ->and($second->getName())->toBe(DB::connection()->getName());

    DB::transaction(function () use ($wallet, $second, $commit): void {
        Balances::credit($wallet, 10, because());
        $second->beginTransaction();
        $commit ? $second->commit() : $second->rollBack();
        expect(Balances::balanceOf($wallet))->toBe('10');
    });

    expect(dbBalance($wallet))->toBe('10');
})->with(['commits' => true, 'rolls back' => false]);
