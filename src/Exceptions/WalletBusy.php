<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

/** Another change to the same wallet held its lock for too long. Nothing was changed; retrying is safe. */
final class WalletBusy extends BalanceException
{
    public function __construct(string $message = 'Another change to this wallet is in progress. Try again in a moment.')
    {
        parent::__construct($message);
    }
}
