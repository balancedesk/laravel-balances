<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

final class AmountExceedsLimit extends BalanceException
{
    public function __construct(string $message = 'The amount is above the limit for one operation.')
    {
        parent::__construct($message);
    }
}
