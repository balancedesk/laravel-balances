<?php

declare(strict_types=1);

use BalanceDesk\Balances\Data\OperationContext;
use BalanceDesk\Balances\Support\Amount;
use BalanceDesk\Balances\Support\LedgerCheck;
use BalanceDesk\Balances\Tests\Fixtures\User;
use BalanceDesk\Balances\Tests\RealDatabaseTestCase;
use BalanceDesk\Balances\Tests\TestCase;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(TestCase::class)
    // Every test must leave each wallet's balance column equal to its ledger.
    ->afterEach(fn () => expect(app(LedgerCheck::class)->drift())->toBe([]))
    ->in('Feature');

uses(RealDatabaseTestCase::class)->in('Concurrency', 'Database');

// How a rollback behaves differs per database, so these run on whichever one is configured, else SQLite.
uses(getenv('BALANCES_DB_DATABASE') ? RealDatabaseTestCase::class : TestCase::class)
    ->afterEach(fn () => expect(app(LedgerCheck::class)->drift())->toBe([]))
    ->in('Transactions');

function makeUser(string $name = 'Customer'): User
{
    return User::query()->create([
        'name' => $name,
        'email' => strtolower(str_replace(' ', '.', $name)).'.'.uniqid().'@example.test',
    ]);
}

function because(string $reason = 'Support ticket 1234'): OperationContext
{
    return OperationContext::because($reason);
}

expect()->extend('toBeAmount', function (string $expected) {
    expect(Amount::compare((string) $this->value, $expected))
        ->toBe(0, "Expected amount {$expected}, got {$this->value}");

    return $this;
});

/**
 * Simulate a change committed by another PHP process: written straight to the database,
 * so this process's bavix balance cache is not told about it.
 */
function anotherProcessSetsBalance(Wallet $wallet, int $minorBalance): void
{
    $current = (int) DB::table('wallets')->where('id', $wallet->getKey())->value('balance');
    $delta = $minorBalance - $current;

    DB::table('transactions')->insert([
        'payable_type' => $wallet->holder_type,
        'payable_id' => $wallet->holder_id,
        'wallet_id' => $wallet->getKey(),
        'type' => $delta >= 0 ? 'deposit' : 'withdraw',
        'amount' => $delta,
        'confirmed' => true,
        'uuid' => (string) Str::uuid(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('wallets')->where('id', $wallet->getKey())->update(['balance' => $minorBalance]);
}

function dbBalance(Wallet $wallet): string
{
    return (string) DB::table('wallets')->where('id', $wallet->getKey())->value('balance');
}

/**
 * Fork worker processes that all start $work on the same wallet at once (see RaceTest).
 *
 * @param  Closure(Wallet): array<string, int>  $work
 * @return list<array<string, int>>
 */
function race(Wallet $wallet, int $workers, Closure $work): array
{
    $dir = sys_get_temp_dir().'/balances-race-'.uniqid();
    mkdir($dir);
    DB::disconnect();

    $pids = [];
    for ($i = 0; $i < $workers; $i++) {
        $pid = pcntl_fork();

        if ($pid === 0) {
            $result = ['error' => 1];
            try {
                DB::reconnect();
                $result = $work(Wallet::query()->findOrFail($wallet->getKey()));
            } catch (Throwable $e) {
                $result = ['error' => 1, 'message' => $e::class.': '.$e->getMessage()];
            } finally {
                file_put_contents("{$dir}/{$i}.json", json_encode($result));
                // Skip PHPUnit's shutdown handlers in the child.
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        $pids[] = $pid;
    }

    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    DB::reconnect();

    $results = [];
    foreach (glob("{$dir}/*.json") as $file) {
        $results[] = json_decode((string) file_get_contents($file), true);
        unlink($file);
    }
    rmdir($dir);

    expect($results)->toHaveCount($workers);

    return $results;
}
