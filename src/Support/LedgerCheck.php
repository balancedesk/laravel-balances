<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Support;

use Bavix\Wallet\Models\Transaction;
use Bavix\Wallet\Models\Wallet;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;

/**
 * Finds wallets whose cached balance column no longer matches their ledger
 * (the sum of confirmed transactions, which is how bavix defines the true balance).
 *
 * Drift means something wrote to a wallet without a safe lock, for example direct
 * bavix calls from several processes with the default per-process lock driver.
 */
final class LedgerCheck
{
    /**
     * @param  list<int|string>|null  $walletIds  null checks every wallet
     * @return list<array{wallet_id: int|string, uuid: string, slug: string, balance: string, ledger: string}>
     */
    public function drift(?array $walletIds = null, int $chunkSize = 500): array
    {
        /** @var class-string<Wallet> $walletModel */
        $walletModel = WalletModel::class();
        /** @var class-string<Transaction> $transactionModel */
        $transactionModel = config('wallet.transaction.model', Transaction::class);

        $drifted = [];

        $walletModel::query()
            ->when($walletIds !== null, fn ($query) => $query->whereKey($walletIds))
            ->select(['id', 'uuid', 'slug', 'balance'])
            ->chunkById($chunkSize, function (Collection $wallets) use ($transactionModel, &$drifted): void {
                $sums = $transactionModel::query()
                    ->whereIn('wallet_id', $wallets->modelKeys())
                    ->where('confirmed', true)
                    ->groupBy('wallet_id')
                    ->selectRaw('wallet_id, SUM(amount) as total')
                    ->pluck('total', 'wallet_id');

                foreach ($wallets as $wallet) {
                    $balance = BigDecimal::of((string) $wallet->getRawOriginal('balance', 0));
                    $ledger = BigDecimal::of((string) ($sums[$wallet->getKey()] ?? 0));

                    if (! $balance->isEqualTo($ledger)) {
                        // The two queries above can straddle someone else's commit, so look again in one.
                        [$balance, $ledger] = $this->atOneMoment($wallet, $transactionModel);
                    }

                    if (! $balance->isEqualTo($ledger)) {
                        $drifted[] = [
                            'wallet_id' => $wallet->getKey(),
                            'uuid' => (string) $wallet->uuid,
                            'slug' => (string) $wallet->slug,
                            'balance' => (string) $balance,
                            'ledger' => (string) $ledger,
                        ];
                    }
                }
            });

        return $drifted;
    }

    /**
     * Balance and ledger from a single statement, which reads one consistent state.
     *
     * @param  class-string<Transaction>  $transactionModel
     * @return array{BigDecimal, BigDecimal}
     */
    private function atOneMoment(Wallet $wallet, string $transactionModel): array
    {
        $row = $wallet->newQuery()
            ->whereKey($wallet->getKey())
            ->select('balance')
            ->selectSub(
                $transactionModel::query()
                    ->whereColumn('wallet_id', $wallet->getQualifiedKeyName())
                    ->where('confirmed', true)
                    ->selectRaw('COALESCE(SUM(amount), 0)'),
                'ledger',
            )
            ->toBase()
            ->first();

        return [BigDecimal::of((string) ($row->balance ?? 0)), BigDecimal::of((string) ($row->ledger ?? 0))];
    }
}
