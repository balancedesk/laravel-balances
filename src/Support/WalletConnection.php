<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Support;

use Bavix\Wallet\Internal\Service\ConnectionServiceInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The connection bavix opens its transactions on, looked up each time.
 *
 * bavix's own service keeps the first connection it gets. After DB::purge(), which tenancy packages
 * call on every switch, the wallets are on a new one, and bavix would open its transaction and take
 * its locks on the old one.
 *
 * @internal
 */
final readonly class WalletConnection implements ConnectionServiceInterface
{
    public function __construct(private ConnectionResolverInterface $connections) {}

    public function get(): ConnectionInterface
    {
        /** @var string|null $name */
        $name = config('wallet.database.connection');

        return $this->connections->connection($name);
    }
}
