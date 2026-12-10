<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Support;

use Bavix\Wallet\Models\Wallet;
use LogicException;

/** The wallet model bavix is configured with (`wallet.wallet.model`). */
final class WalletModel
{
    /** @return class-string<Wallet> */
    public static function class(): string
    {
        $class = config('wallet.wallet.model', Wallet::class);

        if (! is_string($class) || ! is_a($class, Wallet::class, true)) {
            throw new LogicException('wallet.wallet.model must be a subclass of '.Wallet::class.'.');
        }

        return $class;
    }
}
