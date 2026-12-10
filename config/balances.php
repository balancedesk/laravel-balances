<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Balance types
    |--------------------------------------------------------------------------
    |
    | Each type maps to one bavix/laravel-wallet wallet per holder, keyed by
    | slug. Points are usually whole numbers (0 decimal places); store credit
    | and cash-like wallets usually use 2.
    |
    | allow_negative: lets a debit take the balance below zero (forceWithdraw).
    | max_single_operation: a hard ceiling on one credit, debit, adjustment or
    |   transfer. Actors who pass the "balances.override-limits" gate may go
    |   above it. Null means no limit.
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
    | Every manual operation needs a free-text reason. Reason codes are an
    | optional, reportable category on top of it.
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
    | Set to false if you publish the migrations and run them yourself.
    |
    */

    'run_migrations' => true,

];
