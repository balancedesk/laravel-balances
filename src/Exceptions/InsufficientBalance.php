<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

final class InsufficientBalance extends BalanceException
{
    public function __construct(string $message = 'The wallet does not have enough balance.')
    {
        parent::__construct($message);
    }
}
