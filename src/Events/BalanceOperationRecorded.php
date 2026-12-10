<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Events;

use BalanceDesk\Balances\Models\BalanceOperation;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Fired once the operation's database transaction has committed. Hook notifications or webhooks here. */
final class BalanceOperationRecorded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly BalanceOperation $operation) {}
}
