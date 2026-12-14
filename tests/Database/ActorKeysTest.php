<?php

declare(strict_types=1);

use BalanceDesk\Balances\Facades\Balances;
use BalanceDesk\Balances\Models\BalanceOperation;
use BalanceDesk\Balances\Tests\Fixtures\UlidAdmin;
use BalanceDesk\Balances\Tests\Fixtures\UuidAdmin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The actor can be any model, so its key can be an integer, a UUID or a ULID. SQLite stores
 * anything in any column, so these run on a real PostgreSQL or MySQL server, where a string
 * key in an integer column fails the insert.
 */
beforeEach(function (): void {
    Schema::create('uuid_admins', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->timestamps();
    });

    Schema::create('ulid_admins', function (Blueprint $table): void {
        $table->ulid('id')->primary();
        $table->string('name');
        $table->timestamps();
    });
});

dataset('actors', [
    'integer key' => fn (): Model => makeUser('Admin'),
    'UUID key' => fn (): Model => UuidAdmin::query()->create(['name' => 'Admin']),
    'ULID key' => fn (): Model => UlidAdmin::query()->create(['name' => 'Admin']),
]);

it('records operations and freezes by an actor with any key type', function (Model $actor): void {
    $wallet = makeUser()->balanceWallet('store_credit');

    $credit = Balances::credit($wallet, '10', because()->by($actor));
    $freeze = Balances::freeze($wallet->fresh(), because('Chargeback under review')->by($actor));

    foreach ([$credit, $freeze] as $operation) {
        $stored = BalanceOperation::query()->with('actor')->findOrFail($operation->getKey());

        expect((string) $stored->actor_id)->toBe((string) $actor->getKey())
            ->and($stored->actor?->is($actor))->toBeTrue();
    }

    expect(BalanceOperation::query()->whereMorphedTo('actor', $actor)->count())->toBe(2)
        ->and(DB::table(config('balances.tables.freezes', 'balance_freezes'))->value('actor_id'))
        ->toEqual($actor->getKey());
})->with('actors');
