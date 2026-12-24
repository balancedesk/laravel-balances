<?php

declare(strict_types=1);

use BalanceDesk\Balances\Exceptions\OperationNotAllowed;
use BalanceDesk\Balances\Facades\Balances;
use Bavix\Wallet\Internal\Service\LockServiceInterface;
use Illuminate\Support\Facades\DB;

/*
 * bavix takes a lock of its own before we lock the rows. Inside the caller's transaction it only
 * lets go of wallets that were registered with it, which happens after the row lock.
 */
it('lets go of a wallet when a call inside the caller\'s transaction fails before the row lock', function (bool $transfer): void {
    config()->set('wallet.lock.seconds', 5);
    $wallet = makeUser('Alice')->balanceWallet('points');
    $gone = makeUser('Bob')->balanceWallet('points');
    Balances::credit($wallet, 10, because());

    DB::transaction(function () use ($wallet, $gone, $transfer): void {
        DB::table('wallets')->where('id', $gone->getKey())->update(['deleted_at' => now()]);

        expect(fn () => $transfer
            ? Balances::transfer($wallet, $gone, 1, because())
            : Balances::credit($gone, 1, because()))->toThrow(OperationNotAllowed::class, 'no longer exists');

        DB::table('wallets')->where('id', $gone->getKey())->update(['deleted_at' => null]);
    });

    Balances::credit($gone, 2, because('Next request'));
    Balances::credit($wallet, 1, because('Next request'));

    expect(dbBalance($gone))->toBe('2')->and(dbBalance($wallet))->toBe('11');
})->with(['credit' => false, 'transfer' => true]);

it('keeps the wallet locked for an earlier operation of the caller when a later call is refused', function (): void {
    config()->set('wallet.lock.seconds', 5);
    $wallet = makeUser('Alice')->balanceWallet('points');
    $gone = makeUser('Bob')->balanceWallet('points');

    DB::transaction(function () use ($wallet, $gone): void {
        Balances::credit($wallet, 10, because());
        DB::table('wallets')->where('id', $gone->getKey())->update(['deleted_at' => now()]);
        expect(fn () => Balances::transfer($wallet, $gone, 1, because()))->toThrow(OperationNotAllowed::class);

        expect(app(LockServiceInterface::class)->isBlocked($wallet->uuid))->toBeTrue();
        Balances::credit($wallet, 5, because('Bonus'));
    });

    expect(dbBalance($wallet))->toBe('15');
});
