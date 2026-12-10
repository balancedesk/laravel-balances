<?php

declare(strict_types=1);

use BalanceDesk\Balances\Exceptions\InsufficientBalance;
use BalanceDesk\Balances\Exceptions\WalletBusy;
use BalanceDesk\Balances\Facades\Balances;
use BalanceDesk\Balances\Support\LedgerCheck;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Support\Facades\DB;

/*
 * Runs on PostgreSQL or MySQL (see RealDatabaseTestCase). Forks real worker processes that
 * hit the same wallet at the same time. Each worker starts with the parent's bavix cache (a
 * stale balance) and its own DB connection, which is what two queue workers or two web
 * requests look like in production.
 */

/**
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

it('never overdraws when workers debit the same wallet at once', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 100, because());

    $results = race($wallet, 6, function (Wallet $wallet): array {
        $done = ['ok' => 0, 'refused' => 0, 'busy' => 0];
        for ($i = 0; $i < 5; $i++) {
            try {
                Balances::debit($wallet, 10, because('Redeemed in store'));
                $done['ok']++;
            } catch (InsufficientBalance) {
                $done['refused']++;
            } catch (WalletBusy) {
                $done['busy']++;
            }
        }

        return $done;
    });

    $errors = array_filter($results, fn (array $r): bool => isset($r['error']));
    expect($errors)->toBe([]);

    $debited = array_sum(array_column($results, 'ok'));

    expect($debited)->toBe(10)
        ->and(Balances::balanceOf(Wallet::query()->findOrFail($wallet->getKey())))->toBe('0')
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
});

it('loses no credits when workers credit the same wallet at once', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 100, because());

    $results = race($wallet, 6, function (Wallet $wallet): array {
        $done = ['ok' => 0, 'busy' => 0];
        for ($i = 0; $i < 20; $i++) {
            try {
                Balances::credit($wallet, 1, because('Order points'));
                $done['ok']++;
            } catch (WalletBusy) {
                $done['busy']++;
            }
        }

        return $done;
    });

    $errors = array_filter($results, fn (array $r): bool => isset($r['error']));
    expect($errors)->toBe([]);

    $credited = array_sum(array_column($results, 'ok'));

    expect(Balances::balanceOf(Wallet::query()->findOrFail($wallet->getKey())))->toBe((string) (100 + $credited))
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
});

it('does not deadlock when workers transfer in opposite directions at once', function (): void {
    $a = makeUser('Alice')->balanceWallet('points');
    $b = makeUser('Bob')->balanceWallet('points');
    Balances::credit($a, 1000, because());
    Balances::credit($b, 1000, because());

    $results = race($a, 6, function (Wallet $a) use ($b): array {
        $b = Wallet::query()->findOrFail($b->getKey());
        [$from, $to] = getmypid() % 2 === 0 ? [$a, $b] : [$b, $a];
        $done = ['ok' => 0, 'busy' => 0];
        for ($i = 0; $i < 15; $i++) {
            try {
                Balances::transfer($from, $to, 7, because('Merged duplicate accounts'));
                $done['ok']++;
            } catch (WalletBusy) {
                $done['busy']++;
            }
        }

        return $done;
    });

    $errors = array_filter($results, fn (array $r): bool => isset($r['error']));
    expect($errors)->toBe([]);

    $total = (int) Balances::balanceOf(Wallet::query()->findOrFail($a->getKey()))
        + (int) Balances::balanceOf(Wallet::query()->findOrFail($b->getKey()));

    expect($total)->toBe(2000)
        ->and(array_sum(array_column($results, 'ok')))->toBe(90)
        ->and(app(LedgerCheck::class)->drift())->toBe([]);
});
