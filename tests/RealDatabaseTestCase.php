<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Runs against a real PostgreSQL or MySQL server so several processes can race on the same rows.
 * Skipped unless BALANCES_DB_DATABASE is set (the CI jobs and the README show how).
 *
 * BALANCES_DB_DRIVER is pgsql (default) or mysql. BALANCES_DB_HOST, _PORT, _USERNAME and
 * _PASSWORD default to a local server.
 */
abstract class RealDatabaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        if (! getenv('BALANCES_DB_DATABASE')) {
            $this->markTestSkipped('Set BALANCES_DB_DATABASE (and BALANCES_DB_DRIVER/HOST/PORT/USERNAME/PASSWORD) to run the race tests on a real database.');
        }

        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        $driver = getenv('BALANCES_DB_DRIVER') ?: 'pgsql';

        $connection = match ($driver) {
            'pgsql' => [
                'driver' => 'pgsql',
                'port' => getenv('BALANCES_DB_PORT') ?: '5432',
                'username' => getenv('BALANCES_DB_USERNAME') ?: 'postgres',
                'charset' => 'utf8',
                'search_path' => 'public',
                'sslmode' => 'prefer',
            ],
            'mysql' => [
                'driver' => 'mysql',
                'port' => getenv('BALANCES_DB_PORT') ?: '3306',
                'username' => getenv('BALANCES_DB_USERNAME') ?: 'root',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'strict' => true,
                'engine' => 'InnoDB',
            ],
            default => throw new \InvalidArgumentException("BALANCES_DB_DRIVER must be pgsql or mysql, got [{$driver}]."),
        };

        $app['config']->set('database.default', $driver);
        $app['config']->set("database.connections.{$driver}", $connection + [
            'host' => getenv('BALANCES_DB_HOST') ?: '127.0.0.1',
            'database' => getenv('BALANCES_DB_DATABASE'),
            'password' => getenv('BALANCES_DB_PASSWORD') ?: '',
            'prefix' => '',
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::dropAllTables();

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
