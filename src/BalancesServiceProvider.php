<?php

declare(strict_types=1);

namespace BalanceDesk\Balances;

use BalanceDesk\Balances\Console\CheckLedgerCommand;
use BalanceDesk\Balances\Listeners\ForWalletConnection;
use BalanceDesk\Balances\Models\BalanceOperation;
use BalanceDesk\Balances\Models\WalletFreeze;
use BalanceDesk\Balances\Support\BalanceTypes;
use BalanceDesk\Balances\Support\WalletConnection;
use BalanceDesk\Balances\Support\WalletModel;
use Bavix\Wallet\Internal\Listeners\TransactionBeginningListener;
use Bavix\Wallet\Internal\Listeners\TransactionCommittedListener;
use Bavix\Wallet\Internal\Listeners\TransactionCommittingListener;
use Bavix\Wallet\Internal\Listeners\TransactionRolledBackListener;
use Bavix\Wallet\Internal\Service\ConnectionService;
use Bavix\Wallet\Internal\Service\ConnectionServiceInterface;
use Bavix\Wallet\Models\Wallet;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\ServiceProvider;

final class BalancesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/balances.php', 'balances');

        $this->app->singleton(BalanceTypes::class);
        $this->app->singleton(Balances::class);

        $this->keepBavixOnTheCurrentConnection();
        $this->limitBavixToItsOwnConnection();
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

    /** An app's own connection service (wallet.internal.connection) is left alone. */
    private function keepBavixOnTheCurrentConnection(): void
    {
        $this->app->extend(
            ConnectionServiceInterface::class,
            fn (ConnectionServiceInterface $service, Application $app): ConnectionServiceInterface => $service instanceof ConnectionService
                ? new WalletConnection($app->make(ConnectionResolverInterface::class))
                : $service,
        );
    }

    /** bavix registers these listeners by class name, so the container builds them for each event. */
    private function limitBavixToItsOwnConnection(): void
    {
        $listeners = [
            TransactionBeginningListener::class,
            TransactionCommittingListener::class,
            TransactionCommittedListener::class,
            TransactionRolledBackListener::class,
        ];

        foreach ($listeners as $listener) {
            $this->app->extend($listener, fn (callable $listener, Application $app): ForWalletConnection => new ForWalletConnection(
                $listener,
                $app->make(ConnectionServiceInterface::class),
            ));
        }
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
