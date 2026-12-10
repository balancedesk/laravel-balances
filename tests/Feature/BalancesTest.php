<?php

declare(strict_types=1);

use BalanceDesk\Balances\Data\OperationContext;
use BalanceDesk\Balances\Enums\OperationType;
use BalanceDesk\Balances\Events\BalanceOperationRecorded;
use BalanceDesk\Balances\Exceptions\AmountExceedsLimit;
use BalanceDesk\Balances\Exceptions\InsufficientBalance;
use BalanceDesk\Balances\Exceptions\InvalidAmount;
use BalanceDesk\Balances\Exceptions\OperationNotAllowed;
use BalanceDesk\Balances\Exceptions\ReasonRequired;
use BalanceDesk\Balances\Exceptions\WalletFrozen;
use BalanceDesk\Balances\Facades\Balances;
use BalanceDesk\Balances\Models\BalanceOperation;
use BalanceDesk\Balances\Support\BalanceTypes;
use Illuminate\Support\Facades\Event;

it('creates a typed wallet on first use', function (): void {
    $user = makeUser();

    $points = $user->balanceWallet('points');
    $credit = $user->balanceWallet('store_credit');

    expect($points->slug)->toBe('points')
        ->and($points->decimal_places)->toBe(0)
        ->and($credit->slug)->toBe('store-credit')
        ->and($credit->decimal_places)->toBe(2)
        ->and($user->balanceWallet('points')->is($points))->toBeTrue();
});

it('credits a wallet and writes an audit row', function (): void {
    Event::fake([BalanceOperationRecorded::class]);
    $admin = makeUser('Admin');
    $wallet = makeUser()->balanceWallet('store_credit');

    $operation = Balances::credit($wallet, '12.5', because('Late delivery goodwill')->by($admin));

    expect(Balances::balanceOf($wallet->fresh()))->toBe('12.50')
        ->and($operation->type)->toBe(OperationType::Credit)
        ->and($operation->amount)->toBeAmount('12.5')
        ->and($operation->balance_before)->toBeAmount('0')
        ->and($operation->balance_after)->toBeAmount('12.5')
        ->and($operation->reason)->toBe('Late delivery goodwill')
        ->and($operation->actor_id)->toBe($admin->getKey())
        ->and($operation->transaction_uuids)->toHaveCount(1);

    $transaction = $wallet->walletTransactions()->sole();
    expect($transaction->meta['balance_operation'])->toBe($operation->uuid);

    Event::assertDispatched(BalanceOperationRecorded::class);
});

it('debits and refuses to overdraw', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 100, because());

    $operation = Balances::debit($wallet, 40, because('Redeemed in store'));

    expect($operation->amount)->toBeAmount('-40')
        ->and(Balances::balanceOf($wallet))->toBe('60');

    Balances::debit($wallet, 61, because());
})->throws(InsufficientBalance::class);

it('allows negative balances only when the type allows it', function (): void {
    config()->set('balances.types.points.allow_negative', true);
    app(BalanceTypes::class)->flush();
    $wallet = makeUser()->balanceWallet('points');

    Balances::debit($wallet, 10, because('Clawback of returned order'));

    expect(Balances::balanceOf($wallet))->toBe('-10');
});

it('adjusts to an exact balance and records the signed difference', function (): void {
    $wallet = makeUser()->balanceWallet('store_credit');
    Balances::credit($wallet, '50.00', because());

    $down = Balances::adjustTo($wallet, '20.25', because('Correction after audit'));
    $up = Balances::adjustTo($wallet, '30', because('Correction after audit'));

    expect($down->type)->toBe(OperationType::Adjust)
        ->and($down->amount)->toBeAmount('-29.75')
        ->and($up->amount)->toBeAmount('9.75')
        ->and(Balances::balanceOf($wallet))->toBe('30.00');
});

it('rejects an adjustment that changes nothing', function (): void {
    $wallet = makeUser()->balanceWallet('points');

    Balances::adjustTo($wallet, 0, because());
})->throws(OperationNotAllowed::class);

it('transfers between wallets of the same type', function (): void {
    $from = makeUser('Alice')->balanceWallet('points');
    $to = makeUser('Bob')->balanceWallet('points');
    Balances::credit($from, 500, because());

    $operation = Balances::transfer($from, $to, 120, because('Merged duplicate accounts'));

    expect(Balances::balanceOf($from))->toBe('380')
        ->and(Balances::balanceOf($to))->toBe('120')
        ->and($operation->counterparty_wallet_id)->toBe($to->getKey())
        ->and($operation->transaction_uuids)->toHaveCount(2)
        ->and($operation->meta['counterparty_balance_after'])->toBe('120');
});

it('refuses transfers across balance types', function (): void {
    $user = makeUser();

    Balances::transfer($user->balanceWallet('points'), $user->balanceWallet('store_credit'), 1, because());
})->throws(OperationNotAllowed::class);

it('blocks every change while frozen and logs freeze and unfreeze', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    Balances::credit($wallet, 10, because());

    Balances::freeze($wallet, because('Suspected account takeover'));

    expect(Balances::isFrozen($wallet))->toBeTrue()
        ->and(fn () => Balances::credit($wallet, 1, because()))->toThrow(WalletFrozen::class)
        ->and(fn () => Balances::debit($wallet, 1, because()))->toThrow(WalletFrozen::class);

    Balances::unfreeze($wallet, because('Customer verified identity'));
    Balances::debit($wallet, 1, because());

    expect(Balances::balanceOf($wallet))->toBe('9')
        ->and(BalanceOperation::query()->orderBy('id')->pluck('type')->map->value->all())
        ->toBe(['credit', 'freeze', 'unfreeze', 'debit']);
});

it('replays an idempotent request instead of posting twice', function (): void {
    $wallet = makeUser()->balanceWallet('points');
    $context = because('Double-clicked submit')->idempotent('form-abc-123');

    $first = Balances::credit($wallet, 25, $context);
    $second = Balances::credit($wallet, 25, $context);

    expect($second->is($first))->toBeTrue()
        ->and(Balances::balanceOf($wallet))->toBe('25')
        ->and(BalanceOperation::query()->count())->toBe(1);
});

it('reverses an operation exactly once', function (): void {
    $wallet = makeUser()->balanceWallet('store_credit');
    $credit = Balances::credit($wallet, '15.00', because('Wrong customer'));

    $reversal = Balances::reverse($credit, because('Credited the wrong customer'));

    expect($reversal->type)->toBe(OperationType::Reversal)
        ->and($reversal->reverses_operation_id)->toBe($credit->getKey())
        ->and($reversal->amount)->toBeAmount('-15')
        ->and(Balances::balanceOf($wallet))->toBe('0.00')
        ->and($credit->fresh()->isReversible())->toBeFalse();

    Balances::reverse($credit, because('Trying again'));
})->throws(OperationNotAllowed::class, 'already been reversed');

it('enforces the per-operation limit unless the context bypasses it', function (): void {
    $wallet = makeUser()->balanceWallet('store_credit');

    Balances::credit($wallet, '900.00', because('Large refund')->bypassingLimits());
    expect(Balances::balanceOf($wallet))->toBe('900.00');

    Balances::credit($wallet, '500.01', because('Large refund'));
})->throws(AmountExceedsLimit::class);

it('validates amounts and reasons', function (string|int $amount, string $reason, string $exception): void {
    $wallet = makeUser()->balanceWallet('store_credit');

    expect(fn () => Balances::credit($wallet, $amount, OperationContext::because($reason)))->toThrow($exception);
})->with([
    'zero' => [0, 'Valid reason', InvalidAmount::class],
    'negative' => ['-5', 'Valid reason', InvalidAmount::class],
    'too precise' => ['1.005', 'Valid reason', InvalidAmount::class],
    'not a number' => ['1e3', 'Valid reason', InvalidAmount::class],
    'short reason' => ['5', 'ok', ReasonRequired::class],
]);

it('keeps the audit log append-only', function (): void {
    $operation = Balances::credit(makeUser()->balanceWallet('points'), 5, because());

    expect(fn () => $operation->update(['reason' => 'edited']))->toThrow(LogicException::class)
        ->and(fn () => $operation->delete())->toThrow(LogicException::class);
});
