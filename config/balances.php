<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Balance types
    |--------------------------------------------------------------------------
    |
    | Each type maps to one bavix/laravel-wallet wallet per holder, keyed by
    | slug. The array key ("store_credit") is the name you pass to
    | balanceWallet(), and it is saved on every audit row.
    |
    | decimal_places: points are usually whole numbers (0); store credit and
    |   cash-like wallets usually use 2. A wallet keeps the value it was
    |   created with, so choose it, and the slug, before you create wallets.
    | allow_negative: lets a debit, transfer, reversal or adjustment take the
    |   balance below zero.
    | max_single_operation: a ceiling on one credit, debit or transfer, and
    |   on the difference an adjustment makes. Reversals are exempt. A context
    |   built with bypassingLimits() may go above it; the Filament plugin does
    |   that for users who pass its "balances.override-limits" gate. Null
    |   means no limit.
    |
    */

    'types' => [
        'points' => [
            'label' => 'Points',
            'slug' => 'points',
            'decimal_places' => 0,
            'allow_negative' => false,
            'max_single_operation' => '100000',
        ],
        'store_credit' => [
            'label' => 'Store credit',
            'slug' => 'store-credit',
            'decimal_places' => 2,
            'allow_negative' => false,
            'max_single_operation' => '500.00',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Reasons
    |--------------------------------------------------------------------------
    |
    | Every operation needs a free-text reason of at least reason_min_length
    | characters. Reason codes are a reportable category on top of it. In the
    | API a code is optional, but a code that isn't listed here is refused.
    | The Filament plugin requires a code while this list has entries. Set it
    | to [] to turn codes off.
    |
    */

    'reason_min_length' => 5,

    'reason_codes' => [
        'goodwill' => 'Goodwill gesture',
        'order_issue' => 'Order issue',
        'promotion' => 'Promotion',
        'correction' => 'Correction of an error',
        'fraud' => 'Fraud or abuse',
        'other' => 'Other',
    ],

    /*
    |--------------------------------------------------------------------------
    | Tables
    |--------------------------------------------------------------------------
    |
    | The names of the two tables the package creates. Change them before you
    | run the migrations.
    |
    */

    'tables' => [
        'operations' => 'balance_operations',
        'freezes' => 'balance_freezes',
    ],

    /*
    |--------------------------------------------------------------------------
    | Migrations
    |--------------------------------------------------------------------------
    |
    | Set to false if you publish the migrations (--tag=balances-migrations)
    | and run them yourself. Otherwise both copies run and the second fails.
    |
    */

    'run_migrations' => true,

];
