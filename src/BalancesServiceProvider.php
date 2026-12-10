<?php

declare(strict_types=1);

namespace BalanceDesk\Balances;

use BalanceDesk\Balances\Console\CheckLedgerCommand;
use BalanceDesk\Balances\Models\BalanceOperation;
use BalanceDesk\Balances\Models\WalletFreeze;
use BalanceDesk\Balances\Support\BalanceTypes;
use BalanceDesk\Balances\Support\WalletModel;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Support\ServiceProvider;

final class BalancesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/balances.php', 'balances');

        $this->app->singleton(BalanceTypes::class);
        $this->app->singleton(Balances::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CheckLedgerCommand::class]);

            $this->publishes([
                __DIR__.'/../config/balances.php' => config_path('balances.php'),
            ], 'balances-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'balances-migrations');
        }

        if (config('balances.run_migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        $this->registerWalletRelations();
    }

    /**
     * bavix's Wallet model is not ours to edit, so add the relations we need at runtime.
     * Apps that swap in their own wallet model (wallet.wallet.model) get them too.
     */
    private function registerWalletRelations(): void
    {
        $walletModel = WalletModel::class();

        $walletModel::resolveRelationUsing(
            'balanceFreeze',
            fn (Wallet $wallet) => $wallet->hasOne(WalletFreeze::class, 'wallet_id'),
        );

        $walletModel::resolveRelationUsing(
            'balanceOperations',
            fn (Wallet $wallet) => $wallet->hasMany(BalanceOperation::class, 'wallet_id'),
        );
    }
}
