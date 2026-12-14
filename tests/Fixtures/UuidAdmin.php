<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** An actor whose primary key is a UUID, as in apps that use HasUuids on their User model. */
class UuidAdmin extends Model
{
    use HasUuids;

    protected $table = 'uuid_admins';

    protected $guarded = [];
}
