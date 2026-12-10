<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \BalanceDesk\Balances\Models\BalanceOperation credit(\Bavix\Wallet\Models\Wallet $wallet, string|int $amount, \BalanceDesk\Balances\Data\OperationContext $context)
 * @method static \BalanceDesk\Balances\Models\BalanceOperation debit(\Bavix\Wallet\Models\Wallet $wallet, string|int $amount, \BalanceDesk\Balances\Data\OperationContext $context)
 * @method static \BalanceDesk\Balances\Models\BalanceOperation adjustTo(\Bavix\Wallet\Models\Wallet $wallet, string|int $target, \BalanceDesk\Balances\Data\OperationContext $context)
 * @method static \BalanceDesk\Balances\Models\BalanceOperation transfer(\Bavix\Wallet\Models\Wallet $from, \Bavix\Wallet\Models\Wallet $to, string|int $amount, \BalanceDesk\Balances\Data\OperationContext $context)
 * @method static \BalanceDesk\Balances\Models\BalanceOperation reverse(\BalanceDesk\Balances\Models\BalanceOperation $original, \BalanceDesk\Balances\Data\OperationContext $context)
 * @method static \BalanceDesk\Balances\Models\BalanceOperation freeze(\Bavix\Wallet\Models\Wallet $wallet, \BalanceDesk\Balances\Data\OperationContext $context)
 * @method static \BalanceDesk\Balances\Models\BalanceOperation unfreeze(\Bavix\Wallet\Models\Wallet $wallet, \BalanceDesk\Balances\Data\OperationContext $context)
 * @method static bool isFrozen(\Bavix\Wallet\Models\Wallet $wallet)
 * @method static string balanceOf(\Bavix\Wallet\Models\Wallet $wallet)
 *
 * @see \BalanceDesk\Balances\Balances
 */
final class Balances extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \BalanceDesk\Balances\Balances::class;
    }
}
