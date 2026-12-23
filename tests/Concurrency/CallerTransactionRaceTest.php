<?php

declare(strict_types=1);

use BalanceDesk\Balances\Exceptions\BalanceException;
use BalanceDesk\Balances\Exceptions\WalletFrozen;
use BalanceDesk\Balances\Facades\Balances;
use BalanceDesk\Balances\Models\BalanceOperation;
use BalanceDesk\Balances\Support\LedgerCheck;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Support\Facades\DB;

/*
 * Operations inside the application's own DB::transaction(), against other processes. On MySQL
 * (REPEATABLE READ) such a transaction keeps reading its first snapshot, so a plain read misses
 * what another process committed while this one waited for the wallet's lock.
 */

/**
 * Start another process now, before the test opens its transaction, so the two share no
 * connection. The returned closure lets it run $work and waits until it has committed.
 */
function anotherProcess(Closure $work): Closure
{
    [$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    DB::disconnect();
    $pid = pcntl_fork();

    if ($pid === 0) {
        fgets($theirs);
        try {
            DB::reconnect();
            $work();
            fwrite($theirs, "done\n");
        } catch (Throwable $e) {
            fwrite($theirs, str_replace("\n", ' ', $e::class.': '.$e->getMessage())."\n");
        } finally {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    DB::reconnect();

    return function () use ($ours, $pid): void {
        fwrite($ours, "go\n");
        $result = trim((string) fgets($ours));
        pcntl_waitpid($pid, $status);

        expect($result)->toBe('done');
    };
}

it('posts one credit when workers use the same key inside their own transactions', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    $results = race($wallet, 6, function (Wallet $wallet): array {
        $done = ['returned' => 0, 'refused' => 0];
        DB::transaction(function () use ($wallet, &$done): void {
            try {
                Balances::credit($wallet, 25, because('Order 77 points')->idempotent('order-77-points'));
                $done['returned']++;
            } catch (BalanceException) {
                $done['refused']++;
            }
        });

        return $done;
    });

    expect(array_filter($results, fn (array $r): bool => isset($r['error'])))->toBe([])
        ->and(array_sum(array_column($results, 'returned')))->toBe(6)
        ->and(dbBalance($wallet))->toBe('25')
        ->and(BalanceOperation::query()->count())->toBe(1)
        ->and(DB::table('transactions')->count())->toBe(1);
});

it('reverses an operation once when workers race inside their own transactions', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 500, because('Earlier balance'));
    $id = Balances::credit($wallet, 100, because('Credited by mistake'))->getKey();

    $results = race($wallet, 6, function () use ($id): array {
        $done = ['returned' => 0, 'refused' => 0];
        DB::transaction(function () use ($id, &$done): void {
            $original = BalanceOperation::query()->findOrFail($id);
            try {
                Balances::reverse($original, because('Credited by mistake'));
                $done['returned']++;
            } catch (BalanceException) {
                $done['refused']++;
            }
        });

        return $done;
    });

    expect(array_filter($results, fn (array $r): bool => isset($r['error'])))->toBe([])
        ->and(array_sum(array_column($results, 'returned')))->toBe(1)
        ->and(dbBalance($wallet))->toBe('500')
        ->and(DB::table('transactions')->count())->toBe(3)
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
});

it('refuses a debit when another process froze the wallet after the caller\'s transaction began', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 100, because());
    $id = $wallet->getKey();
    $freeze = anotherProcess(fn () => Balances::freeze(Wallet::query()->findOrFail($id), because('Chargeback')));

    DB::transaction(function () use ($wallet, $freeze): void {
        DB::table('users')->count(); // starts the snapshot

        $freeze();

        expect(fn () => Balances::debit($wallet, 30, because('Redeemed')))->toThrow(WalletFrozen::class);
    });

    expect(dbBalance($wallet))->toBe('100');
});

it('keeps the caller\'s other operations when one fails after its entry was written', function (bool $commit): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 100, because());
    $id = $wallet->getKey();
    $creditFirst = anotherProcess(fn () => Balances::credit(Wallet::query()->findOrFail($id), 25, because()->idempotent('order-77')));

    try {
        DB::transaction(function () use ($wallet, $creditFirst, $commit): void {
            DB::table('users')->count(); // starts the snapshot

            // Another process posts the key this transaction is about to use, on the same wallet.
            $creditFirst();

            Balances::credit($wallet, 7, because('Before'));
            $replay = Balances::credit($wallet, 25, because()->idempotent('order-77'));
            Balances::credit($wallet, 3, because('After'));

            expect($replay->balance_after)->toBeAmount('125');

            if (! $commit) {
                throw new RuntimeException('The caller changed its mind');
            }
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('The caller changed its mind');
    }

    expect(dbBalance($wallet))->toBe($commit ? '135' : '125')
        ->and(app(LedgerCheck::class)->drift())->toBe([]);

    Balances::credit($wallet, 5, because('Next request'));

    expect(dbBalance($wallet))->toBe($commit ? '140' : '130')
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
})->with(['commits' => true, 'rolls back' => false]);
