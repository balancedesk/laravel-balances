<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Console;

use BalanceDesk\Balances\Support\LedgerCheck;
use Illuminate\Console\Command;

final class CheckLedgerCommand extends Command
{
    protected $signature = 'balances:check';

    protected $description = 'Check that every wallet balance matches the sum of its confirmed transactions';

    public function handle(LedgerCheck $check): int
    {
        if (config('wallet.lock.driver', 'array') === 'array' && ! app()->environment(['local', 'testing'])) {
            $this->components->warn(
                'bavix/laravel-wallet uses the per-process "array" lock driver. Balances is safe either way, '
                .'but direct $wallet->deposit()/withdraw() calls from several processes can overwrite each other. '
                .'Set WALLET_LOCK_DRIVER and WALLET_CACHE_DRIVER to redis (or another shared store).'
            );
        }

        $drifted = $check->drift();

        if ($drifted === []) {
            $this->components->info('Every wallet balance matches its ledger.');

            return self::SUCCESS;
        }

        $this->components->error(count($drifted).' wallet(s) do not match their ledger. Amounts are in minor units.');
        $this->table(['Wallet ID', 'UUID', 'Slug', 'Balance column', 'Ledger sum'], $drifted);
        $this->line('bavix can recalculate a wallet with $wallet->refreshBalance(); find the cause first.');

        return self::FAILURE;
    }
}
