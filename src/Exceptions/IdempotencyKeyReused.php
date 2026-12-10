<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

/** The idempotency key was already used for a different operation (another wallet, type or amount). */
final class IdempotencyKeyReused extends BalanceException
{
    public function __construct(string $message = 'This idempotency key was already used for a different operation.')
    {
        parent::__construct($message);
    }
}
