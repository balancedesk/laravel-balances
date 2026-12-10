<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

final class ReasonRequired extends BalanceException
{
    public function __construct(string $message = 'A reason is required.')
    {
        parent::__construct($message);
    }
}
