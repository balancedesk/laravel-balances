<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

final class UnknownBalanceType extends BalanceException
{
    public function __construct(string $message = 'Unknown balance type.')
    {
        parent::__construct($message);
    }
}
