<?php

declare(strict_types=1);

use BalanceDesk\Balances\Exceptions\IdempotencyKeyReused;
use BalanceDesk\Balances\Exceptions\InvalidAmount;
use BalanceDesk\Balances\Exceptions\InvalidIdempotencyKey;
use BalanceDesk\Balances\Exceptions\OperationNotAllowed;
use BalanceDesk\Balances\Facades\Balances;
use BalanceDesk\Balances\Models\BalanceOperation;
use BalanceDesk\Balances\Support\BalanceTypes;
use BalanceDesk\Balances\Support\LedgerCheck;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

function changeDecimalPlaces(string $type, int $places): void
{
    config(["balances.types.{$type}.decimal_places" => $places]);
    app(BalanceTypes::class)->flush();
}

it('uses the wallet\'s own decimal places when the configured type changed later', function (): void {
    $wallet = makeUser()->balanceWallet('points'); // created with 0 places
    changeDecimalPlaces('points', 2);

    expect(fn () => Balances::credit($wallet, '10.50', because()))->toThrow(InvalidAmount::class);

    Balances::credit($wallet, '10', because());

    expect(dbBalance($wallet))->toBe('10')->and(Balances::balanceOf($wallet))->toBe('10');
});

it('keeps working on wallets with more decimal places than the type now has', function (): void {
    changeDecimalPlaces('points', 2);
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, '10.50', because());
    changeDecimalPlaces('points', 0);

    Balances::debit($wallet, '0.25', because());

    expect(Balances::balanceOf($wallet))->toBe('10.25');
});

it('refuses wallets with more decimal places than the audit log keeps', function (): void {
    changeDecimalPlaces('points', 10);
    $wallet = makeUser()->balanceWallet('points');

    expect(fn () => Balances::credit($wallet, '0.0000000123', because()))
        ->toThrow(OperationNotAllowed::class, '8 decimal places');

    expect(dbBalance($wallet))->toBe('0');
});

it('refuses amounts too large to store', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    expect(fn () => Balances::credit($wallet, str_repeat('9', 21), because()))->toThrow(InvalidAmount::class, 'too large')
        ->and(fn () => Balances::adjustTo($wallet, str_repeat('9', 21), because()))->toThrow(InvalidAmount::class, 'too large');
});

it('never drops the decimals of a float', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    expect(fn () => Balances::credit($wallet, 12.5, because()))->toThrow(InvalidAmount::class, 'as a string, like');
    expect(dbBalance($wallet))->toBe('0');
});

it('refuses idempotency keys that cannot identify a request', function (string $key): void {
    $wallet = makeUser()->balanceWallet('points');

    expect(fn () => Balances::credit($wallet, 5, because()->idempotent($key)))->toThrow(InvalidIdempotencyKey::class);
})->with(['empty' => '', 'spaces' => '  ', 'longer than the column' => str_repeat('k', 192)]);

it('does not treat a key that differs only in letter case as a replay', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because()->idempotent('evt_1AbC'));

    // What MySQL's case-insensitive collations return for the lookup of "evt_1aBc".
    BalanceOperation::addGlobalScope('mysql', function ($query): void {
        foreach ($query->getQuery()->wheres as $i => $where) {
            if (($where['column'] ?? null) === 'idempotency_key') {
                $query->getQuery()->wheres[$i] = ['type' => 'raw', 'sql' => 'lower(idempotency_key) = lower(?)', 'boolean' => 'and'];
            }
        }
    });

    try {
        expect(fn () => Balances::credit($wallet, 10, because()->idempotent('evt_1aBc')))->toThrow(IdempotencyKeyReused::class);
    } finally {
        BalanceOperation::clearBootedModels();
    }
});

it('reads the current balance inside a transaction', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 100, because());
    anotherProcessSetsBalance($wallet, 40);

    DB::transaction(function () use ($wallet): void {
        expect(Balances::balanceOf($wallet))->toBe('40');
        Balances::credit($wallet, 5, because());
        expect(Balances::balanceOf($wallet))->toBe('45');
    });
});

it('explains that a deleted wallet has to be restored', function (): void {
    $user = makeUser();
    $user->balanceWallet('points')->delete();

    expect(fn () => $user->fresh()->balanceWallet('points'))->toThrow(OperationNotAllowed::class, 'deleted');
});

it('does not report drift for a wallet that changed while it was being checked', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because());
    $changed = false;

    // Another process credits the wallet between the balances query and the ledger query.
    DB::listen(function (QueryExecuted $query) use ($wallet, &$changed): void {
        if (! $changed && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "wallets"')) {
            $changed = true;
            anotherProcessSetsBalance($wallet, 25);
        }
    });

    expect(app(LedgerCheck::class)->drift())->toBe([])->and($changed)->toBeTrue();
});

it('still reports real drift', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because());
    DB::table('wallets')->where('id', $wallet->getKey())->update(['balance' => 99]);

    expect(app(LedgerCheck::class)->drift())->toHaveCount(1)
        ->and(app(LedgerCheck::class)->drift()[0])->toMatchArray(['balance' => '99', 'ledger' => '10']);

    DB::table('wallets')->where('id', $wallet->getKey())->update(['balance' => 10]);
});

it('refuses to reverse an operation that the wallet can no longer express', function (): void {
    $wallet = makeUser()->balanceWallet('store_credit');
    $credit = Balances::credit($wallet, '10.50', because());
    DB::table('wallets')->where('id', $wallet->getKey())->update(['decimal_places' => 0]);

    expect(fn () => Balances::reverse($credit, because('Credited by mistake')))
        ->toThrow(OperationNotAllowed::class, 'cannot be reversed exactly');
});
