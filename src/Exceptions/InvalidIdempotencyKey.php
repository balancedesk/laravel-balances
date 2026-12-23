<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

/** The idempotency key is empty or too long to store. */
final class InvalidIdempotencyKey extends BalanceException {}
