<?php

declare(strict_types=1);

use BalanceDesk\Balances\Events\BalanceOperationRecorded;
use BalanceDesk\Balances\Exceptions\InsufficientBalance;
use BalanceDesk\Balances\Facades\Balances;
use BalanceDesk\Balances\Models\BalanceOperation;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * A nested transaction of the caller that is rolled back while the outer one is committed. The
 * database undoes the rows, but bavix keeps each wallet's change in memory until the outermost
 * commit, so the change has to be taken back there too.
 */

/** Run $work in a nested transaction that is rolled back. */
function rolledBack(Closure $work): void
{
    try {
        DB::transaction(function () use ($work): void {
            $work();

            throw new RuntimeException('Rolled back by the caller');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Rolled back by the caller');
    }
}

it('forgets an operation in a nested transaction that was rolled back', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    DB::transaction(function () use ($wallet): void {
        Balances::credit($wallet, 10, because());

        rolledBack(function () use ($wallet): void {
            Balances::credit($wallet, 5, because('Bonus'));
            expect(Balances::balanceOf($wallet))->toBe('15');
        });

        expect(Balances::balanceOf($wallet))->toBe('10');
    });

    expect(dbBalance($wallet))->toBe('10')
        ->and(BalanceOperation::query()->count())->toBe(1);

    Balances::credit($wallet, 1, because('Next request'));

    expect(dbBalance($wallet))->toBe('11');
});

it('forgets the only operation of a transaction when its nested transaction was rolled back', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 100, because());

    DB::transaction(fn () => rolledBack(fn () => Balances::debit($wallet, 30, because('Redeemed'))));

    expect(dbBalance($wallet))->toBe('100');
});

it('works from the right balance after a nested rollback', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because());

    DB::transaction(function () use ($wallet): void {
        rolledBack(fn () => Balances::credit($wallet, 50, because('Bonus')));

        expect(fn () => Balances::debit($wallet, 20, because('Redeemed')))->toThrow(InsufficientBalance::class);

        $operation = Balances::debit($wallet, 4, because('Redeemed'));

        expect($operation->balance_before)->toBeAmount('10')
            ->and($operation->balance_after)->toBeAmount('6');
    });

    expect(dbBalance($wallet))->toBe('6');
});

it('undoes the levels inside a rolled-back one, also those already committed', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    DB::transaction(function () use ($wallet): void {
        Balances::credit($wallet, 1, because('Level one'));

        rolledBack(function () use ($wallet): void {
            Balances::credit($wallet, 10, because('Level two'));
            DB::transaction(function () use ($wallet): void {
                Balances::credit($wallet, 100, because('Level three'));
                DB::transaction(fn () => Balances::credit($wallet, 1000, because('Level four')));
                rolledBack(fn () => Balances::credit($wallet, 10000, because('Level four, undone')));
            });
            expect(Balances::balanceOf($wallet))->toBe('1111');
        });

        DB::transaction(function () use ($wallet): void {
            Balances::credit($wallet, 2, because('Level two again'));
            rolledBack(fn () => Balances::debit($wallet, 3, because('Level three, undone')));
        });

        expect(Balances::balanceOf($wallet))->toBe('3');
    });

    expect(dbBalance($wallet))->toBe('3');
});

it('follows manual transactions, also when they roll back several levels at once', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    DB::beginTransaction();
    Balances::credit($wallet, 1, because('Level one'));
    DB::beginTransaction();
    Balances::credit($wallet, 10, because('Level two'));
    DB::beginTransaction();
    Balances::credit($wallet, 100, because('Level three'));
    DB::beginTransaction();
    Balances::credit($wallet, 1000, because('Level four'));
    DB::commit();
    DB::rollBack(toLevel: 1);

    expect(Balances::balanceOf($wallet))->toBe('1');

    DB::beginTransaction();
    Balances::credit($wallet, 20, because('Level two again'));
    DB::commit();
    DB::commit();

    expect(dbBalance($wallet))->toBe('21');
});

it('takes back both sides of a transfer, a reversal and an adjustment', function (): void {
    $from = makeUser('Alice')->balanceWallet('points');
    $to = makeUser('Bob')->balanceWallet('points');
    $credit = Balances::credit($from, 100, because());
    Balances::credit($to, 10, because());

    DB::transaction(function () use ($from, $to, $credit): void {
        Balances::transfer($from, $to, 5, because('Merge'));
        rolledBack(fn () => Balances::transfer($from, $to, 40, because('Merge')));
        rolledBack(fn () => Balances::transfer($to, $from, 15, because('Merge')));
        rolledBack(fn () => Balances::adjustTo($from, 3, because('Set balance')));
        rolledBack(function () use ($from, $credit): void {
            Balances::credit($from, 50, because('Bonus'));
            Balances::reverse($credit, because('Wrong customer'));
        });
        Balances::credit($to, 1, because('Bonus'));
    });

    expect(dbBalance($from))->toBe('95')->and(dbBalance($to))->toBe('16');
});

it('takes back an operation when the nested transaction ended because of a lock', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    DB::transaction(function () use ($wallet): void {
        Balances::credit($wallet, 10, because());

        // Laravel rolls this back without firing TransactionRolledBack.
        expect(fn () => DB::transaction(function () use ($wallet): void {
            Balances::credit($wallet, 5, because('Bonus'));

            throw new QueryException('testing', 'update orders', [], new PDOException('Lock wait timeout exceeded; try restarting transaction'));
        }))->toThrow(DeadlockException::class);
    });

    expect(dbBalance($wallet))->toBe('10');
});

it('frees the idempotency key and the event of a rolled-back operation', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    $announced = [];
    Event::listen(function (BalanceOperationRecorded $event) use (&$announced): void {
        $announced[] = $event->operation->reason;
    });

    DB::transaction(function () use ($wallet): void {
        rolledBack(fn () => Balances::credit($wallet, 10, because('First try')->idempotent('order-1')));
        Balances::credit($wallet, 10, because('Second try')->idempotent('order-1'));
    });

    expect(dbBalance($wallet))->toBe('10')->and($announced)->toBe(['Second try']);
});

it('leaves nothing behind when the outermost transaction is rolled back too', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 7, because());

    rolledBack(function () use ($wallet): void {
        Balances::credit($wallet, 10, because());
        DB::transaction(fn () => Balances::credit($wallet, 20, because()));
        rolledBack(fn () => Balances::credit($wallet, 5, because('Bonus')));
    });

    expect(Balances::balanceOf($wallet))->toBe('7')
        ->and((string) $wallet->balance)->toBe('7')
        ->and(dbBalance($wallet))->toBe('7');

    $wallet->deposit(1);

    expect(dbBalance($wallet))->toBe('8');
});

it('leaves nothing behind when the outermost commit fails', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 7, because());
    $fail = true;
    Event::listen(function (TransactionCommitting $event) use (&$fail): void {
        if ($fail) {
            throw new RuntimeException('The commit failed');
        }
    });

    // Laravel forgets the transaction then, but doesn't fire TransactionRolledBack.
    expect(fn () => DB::transaction(function () use ($wallet): void {
        Balances::credit($wallet, 10, because());
        DB::transaction(fn () => Balances::credit($wallet, 20, because()));
    }))->toThrow(RuntimeException::class, 'The commit failed');
    DB::connection()->getPdo()->rollBack();
    $fail = false;

    expect(Balances::balanceOf($wallet))->toBe('7')
        ->and(dbBalance($wallet))->toBe('7');

    DB::transaction(fn () => Balances::credit($wallet, 1, because('Next request')));

    expect(dbBalance($wallet))->toBe('8');
});

it('is not confused by event fakes', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Event::fake();

    DB::transaction(function () use ($wallet): void {
        Balances::credit($wallet, 10, because());
        rolledBack(fn () => Balances::credit($wallet, 5, because('Bonus')));
    });

    expect(dbBalance($wallet))->toBe('10');
});

it('reads the right balance in a test that wraps everything in a transaction', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because());

    // What Laravel's DatabaseTransactions and RefreshDatabase do.
    $connection = DB::connection();
    $manager = new DatabaseTransactionsManager([null]);
    app()->instance('db.transactions', $manager);
    $connection->setTransactionManager($manager);
    $events = $connection->getEventDispatcher();
    $connection->unsetEventDispatcher();
    $connection->beginTransaction();
    $connection->setEventDispatcher($events);

    Balances::credit($wallet, 5, because('Not in a transaction of the app'));
    rolledBack(fn () => Balances::credit($wallet, 50, because('Bonus')));
    expect(Balances::balanceOf($wallet))->toBe('15');

    DB::transaction(function () use ($wallet): void {
        Balances::credit($wallet, 1, because());
        rolledBack(fn () => Balances::credit($wallet, 50, because('Bonus')));
    });
    expect(Balances::balanceOf($wallet))->toBe('16');

    $connection->unsetEventDispatcher();
    $connection->rollBack();
    $connection->setEventDispatcher($events);
});

it('keeps nothing in memory after the transaction', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    for ($i = 0; $i < 3; $i++) {
        DB::transaction(function () use ($wallet): void {
            Balances::credit($wallet, 10, because());
            rolledBack(fn () => Balances::credit($wallet, 5, because('Bonus')));
        });
    }

    $manager = app('db.transactions');

    expect(dbBalance($wallet))->toBe('30')
        ->and($manager->getPendingTransactions())->toBeEmpty()
        ->and($manager->getCommittedTransactions())->toBeEmpty();
});
