<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

final class WalletFrozen extends BalanceException
{
    public function __construct(string $message = 'This wallet is frozen.')
    {
        parent::__construct($message);
    }
}
