<?php

declare(strict_types=1);

use BalanceDesk\Balances\Support\WalletModel;
use Bavix\Wallet\Models\Wallet;

it('uses the wallet model bavix is configured with', function (): void {
    expect(WalletModel::class())->toBe(Wallet::class);

    $custom = new class extends Wallet {};
    config(['wallet.wallet.model' => $custom::class]);

    expect(WalletModel::class())->toBe($custom::class);

    config(['wallet.wallet.model' => Wallet::class]);
});

it('refuses a configured wallet model that is not a bavix wallet', function (): void {
    config(['wallet.wallet.model' => stdClass::class]);

    expect(fn () => WalletModel::class())
        ->toThrow(LogicException::class, 'wallet.wallet.model must be a subclass of '.Wallet::class);

    // The ledger drift check after each test reads the wallet model too.
    config(['wallet.wallet.model' => Wallet::class]);
});
