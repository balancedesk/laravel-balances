<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** An actor whose primary key is a ULID, as in apps that use HasUlids on their User model. */
class UlidAdmin extends Model
{
    use HasUlids;

    protected $table = 'ulid_admins';

    protected $guarded = [];
}
