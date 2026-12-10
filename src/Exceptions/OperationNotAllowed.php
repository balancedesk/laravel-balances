<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

final class OperationNotAllowed extends BalanceException
{
    public function __construct(string $message = 'This operation is not allowed.')
    {
        parent::__construct($message);
    }
}
