<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Tests;

use BalanceDesk\Balances\BalancesServiceProvider;
use Bavix\Wallet\WalletServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /*
     * No RefreshDatabase on purpose. Each test boots a fresh app with a fresh in-memory SQLite
     * database and migrates it below, without wrapping the test in a transaction: bavix writes
     * wallets.balance when the outermost transaction commits, so a never-committed test
     * transaction would hide real behaviour (and bavix's exception wrapping).
     */

    protected function getPackageProviders($app): array
    {
        return [
            WalletServiceProvider::class,
            BalancesServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->timestamps();
        });

        $this->artisan('migrate')->run();
    }
}
