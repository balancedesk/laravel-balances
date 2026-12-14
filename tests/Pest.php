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
