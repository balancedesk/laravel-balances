<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Exceptions;

use RuntimeException;

/** Base class: every exception here carries a message that is safe to show an admin user. */
abstract class BalanceException extends RuntimeException {}
