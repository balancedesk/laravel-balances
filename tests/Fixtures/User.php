<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Tests\Fixtures;

use BalanceDesk\Balances\Concerns\HasBalances;
use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Traits\HasWallet;
use Bavix\Wallet\Traits\HasWallets;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable implements Wallet
{
    use HasBalances;
    use HasWallet;
    use HasWallets;

    protected $table = 'users';

    protected $guarded = [];
}
