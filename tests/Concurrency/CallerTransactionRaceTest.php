<?php

declare(strict_types=1);

use BalanceDesk\Balances\Events\BalanceOperationRecorded;
use BalanceDesk\Balances\Exceptions\BalanceException;
use BalanceDesk\Balances\Exceptions\WalletBusy;
use BalanceDesk\Balances\Exceptions\WalletFrozen;
use BalanceDesk\Balances\Facades\Balances;
use BalanceDesk\Balances\Models\BalanceOperation;
use BalanceDesk\Balances\Support\LedgerCheck;
use BalanceDesk\Balances\Tests\Fixtures\User;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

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

/**
 * Another process that locks $theirs and then waits for $ours. It has changed more rows than the
 * test's transaction, so MySQL ends the test's one when that asks for $theirs.
 */
function aDeadlockWith(Wallet $ours, Wallet $theirs): Closure
{
    [$here, $there] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    DB::disconnect();

    if (pcntl_fork() === 0) {
        fgets($there);
        try {
            DB::reconnect();
            DB::beginTransaction();
            for ($i = 0; $i < 50; $i++) {
                makeUser("Rival {$i}");
            }
            DB::table('wallets')->where('id', $theirs->getKey())->lockForUpdate()->first();
            fwrite($there, "locked\n");
            DB::table('wallets')->where('id', $ours->getKey())->lockForUpdate()->first();
            DB::rollBack();
        } finally {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    DB::reconnect();

    return function () use ($here): void {
        fwrite($here, "go\n");
        expect(trim((string) fgets($here)))->toBe('locked');
        usleep(300_000); // until it waits for our wallet
    };
}

/** Another process that keeps the wallet's row locked for a few seconds once the returned closure has run. */
function holdsLockOn(Wallet $wallet): Closure
{
    [$here, $there] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    DB::disconnect();

    if (pcntl_fork() === 0) {
        fgets($there);
        try {
            DB::reconnect();
            DB::beginTransaction();
            DB::table('wallets')->where('id', $wallet->getKey())->lockForUpdate()->first();
            fwrite($there, "locked\n");
            sleep(3);
            DB::rollBack();
        } finally {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    DB::reconnect();

    return function () use ($here): void {
        fwrite($here, "go\n");
        expect(trim((string) fgets($here)))->toBe('locked');
    };
}

it('drops what MySQL undid when the caller carries on after a deadlock', function (bool $nested, bool $carryOn): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Only MySQL ends the whole transaction because of a deadlock.');
    }

    $a = makeUser('Alice')->balanceWallet('points');
    $b = makeUser('Bob')->balanceWallet('points');
    $deadlock = aDeadlockWith($a, $b);
    $announced = 0;
    Event::listen(function (BalanceOperationRecorded $event) use (&$announced): void {
        $announced++;
    });

    // The README says not to do this. The commit fails, but the balance must not keep the credits.
    expect(fn () => DB::transaction(function () use ($a, $b, $deadlock, $nested, $carryOn): void {
        Balances::credit($a, 10, because('Before'));
        $deadlock();

        expect(fn () => $nested
            ? DB::transaction(function () use ($a, $b): void {
                Balances::credit($a, 5, because('Before, nested'));
                Balances::credit($b, 1, because('Deadlocks'));
            })
            : Balances::credit($b, 1, because('Deadlocks')))->toThrow(DeadlockException::class);

        if ($carryOn) {
            expect(fn () => Balances::credit($a, 7, because('After')))->toThrow(DeadlockException::class);
        }
    }))->toThrow(PDOException::class, 'There is no active transaction');

    expect(dbBalance($a))->toBe('0')
        ->and($announced)->toBe(0)
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
})->with(['in the outer transaction' => false, 'in a nested transaction' => true])
    ->with(['commits' => false, 'changes more' => true]);

it('keeps what another process committed when the caller carries on after a deadlock', function (bool $nested): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Only MySQL ends the whole transaction because of a deadlock.');
    }

    $a = makeUser('Alice')->balanceWallet('points');
    $b = makeUser('Bob')->balanceWallet('points');
    $id = $a->getKey();
    $creditMeanwhile = anotherProcess(fn () => Balances::credit(Wallet::query()->findOrFail($id), 100, because('Meanwhile')));
    $deadlock = aDeadlockWith($a, $b);

    // A batch that catches the exception of each item. No lock is left to hold the other process back.
    expect(fn () => DB::transaction(function () use ($a, $b, $creditMeanwhile, $deadlock, $nested): void {
        Balances::credit($a, 10, because('Before'));
        $deadlock();
        expect(fn () => Balances::credit($b, 1, because('Deadlocks')))->toThrow(DeadlockException::class);

        $after = fn () => Balances::credit($a, 7, because('After'));
        expect($nested ? fn () => DB::transaction($after) : $after)->toThrow(DeadlockException::class);

        $creditMeanwhile();
    }))->toThrow(PDOException::class, 'There is no active transaction');

    expect(dbBalance($a))->toBe('100')
        ->and(DB::transactionLevel())->toBe(0)
        ->and(app(LedgerCheck::class)->drift())->toBe([]);

    // The next transaction is a sound one.
    DB::transaction(fn () => Balances::credit($a, 3, because('Next request')));

    expect(dbBalance($a))->toBe('103')
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
})->with(['in the outer transaction' => false, 'in a nested transaction' => true]);

it('lets DB::transaction() run again after a deadlock', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Only MySQL ends the whole transaction because of a deadlock.');
    }

    $a = makeUser('Alice')->balanceWallet('points');
    $b = makeUser('Bob')->balanceWallet('points');
    $deadlock = aDeadlockWith($a, $b);
    $attempts = 0;

    DB::transaction(function () use ($a, $b, $deadlock, &$attempts): void {
        Balances::credit($a, 10, because('Before'));

        if (++$attempts === 1) {
            $deadlock();
        }

        Balances::credit($b, 1, because('Deadlocks once'));
    }, attempts: 3);

    expect($attempts)->toBe(2)
        ->and(dbBalance($a))->toBe('10')
        ->and(dbBalance($b))->toBe('1')
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
});

it('runs the whole transaction again when a call after a caught deadlock is refused', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Only MySQL ends the whole transaction because of a deadlock.');
    }

    $a = makeUser('Alice')->balanceWallet('points');
    $b = makeUser('Bob')->balanceWallet('points');
    $deadlock = aDeadlockWith($a, $b);
    $attempts = 0;

    DB::transaction(function () use ($a, $b, $deadlock, &$attempts): void {
        Balances::credit($a, 10, because('Before'));

        if (++$attempts === 1) {
            $deadlock();
            expect(fn () => Balances::credit($b, 1, because('Deadlocks')))->toThrow(DeadlockException::class);
        }

        Balances::credit($a, 7, because('After'));
    }, attempts: 2);

    expect($attempts)->toBe(2)
        ->and(dbBalance($a))->toBe('17')
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
});

it('keeps the balance equal to the ledger when a schema change commits the caller\'s transaction', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Only MySQL commits a transaction because of a schema change.');
    }

    $wallet = makeUser()->balanceWallet('points');

    // The first credit is final from here on. Refusing the second one would make bavix forget the first.
    expect(fn () => DB::transaction(function () use ($wallet): void {
        Balances::credit($wallet, 10, because('Before'));
        Schema::create('unrelated', fn (Blueprint $table) => $table->id());
        Balances::credit($wallet, 7, because('After'));
    }))->toThrow(PDOException::class, 'There is no active transaction');

    expect(dbBalance($wallet))->toBe('17')
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
});

it('drops what MySQL undid when it ends the whole transaction over a lock timeout', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Only MySQL has innodb_rollback_on_timeout.');
    }

    $a = makeUser('Alice')->balanceWallet('points');
    $b = makeUser('Bob')->balanceWallet('points');
    $onTimeout = (bool) DB::scalar('select @@innodb_rollback_on_timeout');
    $lock = holdsLockOn($b);
    DB::statement('set session innodb_lock_wait_timeout = 1');
    $lock();

    $transaction = fn () => DB::transaction(function () use ($a, $b, $onTimeout): void {
        Balances::credit($a, 10, because('Before'));

        expect(fn () => Balances::credit($b, 1, because('Waits too long')))
            ->toThrow($onTimeout ? DeadlockException::class : WalletBusy::class);
    });

    // By default a timeout undoes only the statement, and the caller may carry on.
    $onTimeout
        ? expect($transaction)->toThrow(PDOException::class, 'There is no active transaction')
        : $transaction();

    expect(dbBalance($a))->toBe($onTimeout ? '0' : '10')
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
});

it('finds the first wallet of a customer that another request created after the caller\'s transaction began', function (): void {
    $user = makeUser();
    $id = $user->getKey();
    $creditFirst = anotherProcess(fn () => Balances::credit(User::query()->findOrFail($id)->balanceWallet('points'), 5, because('Other request')));

    DB::transaction(function () use ($user, $creditFirst): void {
        DB::table('users')->count(); // starts the snapshot

        $creditFirst();

        expect(Balances::credit($user->balanceWallet('points'), 10, because('Order points'))->balance_after)->toBeAmount('15');
    });

    expect(DB::table('wallets')->where('holder_id', $id)->pluck('balance')->map(strval(...))->all())->toBe(['15'])
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
});

it('keeps working after the wallets\' connection is purged, as tenancy packages do', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because());

    DB::purge();
    $wallet = Wallet::query()->findOrFail($wallet->getKey());

    expect(Balances::credit($wallet, 5, because('After the purge'))->balance_after)->toBeAmount('15');
    DB::transaction(fn () => Balances::credit($wallet, 1, because('In a transaction')));
    $wallet->deposit(1);

    expect(dbBalance($wallet))->toBe('17')
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
});

it('keeps what a schema change made final when a later call times out', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Only MySQL commits a transaction because of a schema change.');
    }

    $a = makeUser('Alice')->balanceWallet('points');
    $b = makeUser('Bob')->balanceWallet('points');
    $lock = holdsLockOn($b);
    DB::statement('set session innodb_lock_wait_timeout = 1');

    expect(fn () => DB::transaction(function () use ($a, $b, $lock): void {
        Balances::credit($a, 10, because('Before'));
        Schema::create('unrelated', fn (Blueprint $table) => $table->id());
        $lock();
        expect(fn () => Balances::credit($b, 1, because('Waits too long')))->toThrow(WalletBusy::class);
    }))->toThrow(PDOException::class, 'There is no active transaction');

    expect(dbBalance($a))->toBe('10')
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
});
