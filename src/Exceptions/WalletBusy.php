<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

use Throwable;

/** Another change to the same wallet held its lock for too long. Nothing was changed; retrying is safe. */
final class WalletBusy extends BalanceException
{
    public function __construct(
        string $message = 'Another change to this wallet is in progress. Try again in a moment.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
