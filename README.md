# BalanceDesk core (balancedesk/laravel-balances)

[![tests](https://github.com/balancedesk/laravel-balances/actions/workflows/tests.yml/badge.svg)](https://github.com/balancedesk/laravel-balances/actions/workflows/tests.yml)

Safe, audited balance changes for Laravel apps, on top of
[`bavix/laravel-wallet`](https://github.com/bavix/laravel-wallet). Points, store credit,
gift balances: any number of balance types per user, each with its own decimal places,
overdraft rule and per-operation limit.

Full documentation: [balancedesk.dev/docs](https://balancedesk.dev/docs/). The paid Filament admin
built on this core is [BalanceDesk for Filament](https://balancedesk.dev/).

What it adds over calling the wallet directly:

- **One service for every change**: `credit`, `debit`, `adjustTo`, `transfer`, `reverse`, `freeze`, `unfreeze`.
- **A reason on everything**: free text (min length) plus an optional reason code.
- **Append-only audit log** (`balance_operations`): who, why, amount, balance before and after, IP, the wallet transaction UUIDs it produced. Updating or deleting a row through Eloquent throws.
- **Idempotency keys**: a retried request returns the first result instead of posting twice. Reusing a key for a different request throws instead of silently returning the wrong row.
- **Freezes**: a frozen wallet refuses every change until it's unfrozen.
- **Limits**: a max amount per operation for each configured type, with an explicit bypass flag.
- **Row locks and one DB transaction per operation**: `SELECT ... FOR UPDATE` on every wallet involved, so two workers can't overdraw a wallet or lose each other's changes. The race tests in `tests/Concurrency` show it with forked workers on PostgreSQL and MySQL. Events fire after commit.
- **Deadlocks and lock timeouts** surface as `WalletBusy` ("try again"), never a raw database error.
- **A ledger check**: `php artisan balances:check` lists any wallet whose balance doesn't match the sum of its transactions.
- **No floats**: amounts are decimal strings handled with `brick/math`.

## Install

```bash
composer require balancedesk/laravel-balances
php artisan vendor:publish --tag=balances-config      # optional
php artisan migrate                                   # bavix + balances tables
```

Add the wallet interfaces and traits to your holder model:

```php
use Bavix\Wallet\Interfaces\Wallet;
use Bavix\Wallet\Traits\HasWallet;
use Bavix\Wallet\Traits\HasWallets;
use BalanceDesk\Balances\Concerns\HasBalances;

class User extends Authenticatable implements Wallet
{
    use HasBalances, HasWallet, HasWallets;
}
```

## Configure balance types

`config/balances.php`:

```php
'types' => [
    'points' => [
        'label' => 'Points',
        'slug' => 'points',
        'decimal_places' => 0,
        'allow_negative' => false,
        'max_single_operation' => '100000',
    ],
    'store_credit' => [
        'label' => 'Store credit',
        'slug' => 'store-credit',
        'decimal_places' => 2,
        'allow_negative' => false,
        'max_single_operation' => '500.00',
    ],
],
'reason_min_length' => 5,
'reason_codes' => ['goodwill' => 'Goodwill', 'order_issue' => 'Order issue', /* ... */],
```

## Use

```php
use BalanceDesk\Balances\Data\OperationContext;
use BalanceDesk\Balances\Facades\Balances;

$points = $user->balanceWallet('points');   // creates the wallet on first use

$context = OperationContext::because('Order #10423 points', 'promotion')
    ->by(auth()->user())
    ->fromIp(request()->ip());

// One idempotency key per distinct change. Retrying with the same key is safe.
Balances::credit($points, '120', $context->idempotent('order-10423-points'));
Balances::debit($points, '50', $context->idempotent('redeem-8812'));
Balances::adjustTo($points, '1000', $context);   // no key: every call posts
Balances::transfer($points, $other->balanceWallet('points'), '25', $context->idempotent('merge-4471'));
Balances::freeze($points, OperationContext::because('Chargeback opened', 'fraud'));

Balances::balanceOf($points);   // "1000"
```

Every call returns the `BalanceOperation` row it wrote. Failures throw a subclass of
`BalanceDesk\Balances\Exceptions\BalanceException` (`InsufficientBalance`, `WalletFrozen`,
`AmountExceedsLimit`, `InvalidAmount`, `ReasonRequired`, `OperationNotAllowed`,
`IdempotencyKeyReused`, `WalletBusy`, `UnknownBalanceType`) and change nothing. Every
message is safe to show to staff.

### Idempotency keys

- Keys are global, not per wallet. Prefix them by feature, e.g. `order-10423-points`, `refund-881-credit`.
- Retrying a call with the same key and the same request returns the first operation and changes nothing.
- The same key with a different wallet, type or amount throws `IdempotencyKeyReused`. This catches a key reused by mistake.
- `$context->idempotent(null)` clears a key carried over from an earlier context.

Listen for `BalanceDesk\Balances\Events\BalanceOperationRecorded` to notify customers or
sync elsewhere. It fires after the transaction commits.

## Concurrency and bavix settings

bavix/laravel-wallet keeps balances in a cache and writes the whole balance back on
commit. Out of the box its lock and cache drivers are `array`, so they live in one PHP
process only. Two workers calling `$wallet->withdraw()` at the same time can both pass
the balance check and overwrite each other.

`Balances` doesn't depend on those settings. Every operation takes a database row lock on
the wallets involved and reloads the balance from the locked row before deciding
anything. Parallel credits, debits, transfers and freezes through `Balances` are
serialized by the database.

Direct bavix calls elsewhere in your app don't get that protection. If you keep any, set a
shared store for bavix:

```dotenv
WALLET_LOCK_DRIVER=redis
WALLET_CACHE_DRIVER=redis
WALLET_LOCK_TTL=5        # bavix defaults to 1 second, which is short under load
```

Run `php artisan balances:check` (for example daily, from the scheduler) to catch any
wallet whose balance has drifted from its ledger. It exits non-zero when one has.

## Things to know

- Freezes, limits, the reason rule and the audit log are enforced by `Balances`. Code that calls bavix's `deposit()` or `withdraw()` directly skips all of them. Route every change through the service.
- `Balances::balanceOf()` reads the committed row when no transaction is open. Inside a transaction it includes changes made earlier in that transaction. Prefer it over `$wallet->balance`, which can be stale in queue workers and Octane.
- Keep the `wallets` table and the `balance_operations` table on the same database connection so they commit together.
- Use PostgreSQL or MySQL in production. SQLite is fine for tests but can't show real concurrency, and it returns decimals loosely.
- The audit log is append-only at the model level: `$operation->update()`, `save()` and `delete()` throw. Query-builder writes such as `BalanceOperation::query()->update()` or `DB::table('balance_operations')` skip model events, so they aren't blocked. To enforce it in the database too, run the app as a database user without `UPDATE` and `DELETE` on that table, or add a trigger.
- Limits come from the configured balance types. A wallet whose slug isn't a configured type, such as bavix's `default` wallet, has no per-operation limit. Add a type for every wallet slug you change through `Balances` if you want a ceiling on it.
- The actor can be any model with an integer, UUID or ULID key: `actor_id` is a string column, like `holder_id`, so it reads back as a string.
- If a holder model implements bavix's `Taxable` (transfer fees), transfer `balance_after` figures in the audit log won't include the fee. Fees aren't supported yet.

## PHPStan and Larastan

The package adds `balanceFreeze` and `balanceOperations` relations to bavix's `Wallet` model
at runtime. To let PHPStan see them, include the package's extension in your `phpstan.neon`:

```neon
includes:
    - vendor/balancedesk/laravel-balances/phpstan/extension.neon
```

Both packages are analysed with Larastan at level 6 in CI (`composer analyse`).

## Tests

```bash
composer install && vendor/bin/pest
```

The race tests fork worker processes that hit the same wallet at once, on PostgreSQL or
MySQL. They are skipped unless a database is configured (they need the `pcntl` and `posix`
extensions). CI runs them three times in a row on PostgreSQL 17 and MySQL 8.4, together with
the `Database` suite, which checks the schema against things SQLite doesn't enforce, such as
UUID and ULID actor keys. The workflow is in `.github/workflows/tests.yml`; runs are public on
the [Actions tab](https://github.com/balancedesk/laravel-balances/actions).

```bash
# PostgreSQL (the default driver)
BALANCES_DB_DATABASE=balances_test BALANCES_DB_USERNAME=postgres BALANCES_DB_PASSWORD=secret \
  vendor/bin/pest --testsuite=Concurrency,Database

# MySQL, for example in Docker:
# docker run -d -e MYSQL_ROOT_PASSWORD=secret -e MYSQL_DATABASE=balances_test -p 33306:3306 mysql:8.4
BALANCES_DB_DRIVER=mysql BALANCES_DB_PORT=33306 BALANCES_DB_DATABASE=balances_test \
  BALANCES_DB_USERNAME=root BALANCES_DB_PASSWORD=secret vendor/bin/pest --testsuite=Concurrency,Database
```

`BALANCES_DB_HOST` defaults to `127.0.0.1` and `BALANCES_DB_PORT` to the driver's usual port.

The database is wiped on each run. Use a throwaway one.

## Roadmap

1.0 has no points expiry yet. Points expiry (FIFO lots), bulk award from a CSV, and
four-eyes approval are planned for v1.5. Earn and redeem rules and tiers are planned
for v2. See [ROADMAP.md](https://github.com/balancedesk/laravel-balances/blob/main/ROADMAP.md).

## License

MIT
