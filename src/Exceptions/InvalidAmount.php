<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

final class InvalidAmount extends BalanceException
{
    public function __construct(string $message = 'The amount is not valid.')
    {
        parent::__construct($message);
    }
}
