<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Enums;

enum OperationType: string
{
    case Credit = 'credit';
    case Debit = 'debit';
    case Adjust = 'adjust';
    case Transfer = 'transfer';
    case Reversal = 'reversal';
    case Freeze = 'freeze';
    case Unfreeze = 'unfreeze';

    public function label(): string
    {
        return match ($this) {
            self::Credit => 'Credit',
            self::Debit => 'Debit',
            self::Adjust => 'Adjustment',
            self::Transfer => 'Transfer',
            self::Reversal => 'Reversal',
            self::Freeze => 'Freeze',
            self::Unfreeze => 'Unfreeze',
        };
    }

    /** Operations that move money and so can be undone with a reversal. */
    public function isReversible(): bool
    {
        return in_array($this, [self::Credit, self::Debit, self::Adjust], true);
    }
}
