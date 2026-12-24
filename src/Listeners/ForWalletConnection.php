<?php

declare(strict_types=1);

namespace BalanceDesk\Balances\Listeners;

use Bavix\Wallet\Internal\Service\ConnectionServiceInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEvent;

/**
 * Passes a transaction event on to one of bavix's listeners only when it is about the wallets'
 * connection.
 *
 * bavix listens to the transactions of every connection, then looks at the transaction level of
 * its own. While a wallet change waits for the caller's commit, a transaction on any other
 * connection would look like the start or the end of that one: bavix would drop the change, or
 * write it early and count it a second time. The connections themselves are compared, because
 * Laravel gives "mysql::read" and "mysql::write" the same name as "mysql".
 *
 * @internal
 */
final readonly class ForWalletConnection
{
    /** @param  callable(): void  $listener */
    public function __construct(
        private mixed $listener,
        private ConnectionServiceInterface $connections,
    ) {}

    public function __invoke(ConnectionEvent $event): void
    {
        $wallets = $this->connections->get();

        if ($wallets instanceof Connection && $wallets !== $event->connection) {
            return;
        }

        ($this->listener)();
    }
}
