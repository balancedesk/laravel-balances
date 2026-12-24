# BalanceDesk core (balancedesk/laravel-balances)

[![tests](https://github.com/balancedesk/laravel-balances/actions/workflows/tests.yml/badge.svg)](https://github.com/balancedesk/laravel-balances/actions/workflows/tests.yml)

Safe balance changes with an audit log for Laravel apps, on top of
[`bavix/laravel-wallet`](https://github.com/bavix/laravel-wallet). Points, store credit,
gift balances: any number of balance types per user, each with its own decimal places,
overdraft rule and per-operation limit.

Works with bavix/laravel-wallet 12 and Laravel 13.33 or newer. It isn't a loyalty engine: points don't expire,
and there are no earn or redeem rules yet.

Full documentation: [balancedesk.dev/docs](https://balancedesk.dev/docs/).

[![A customer's wallet in BalanceDesk for Filament, with its balance and every change](https://balancedesk.dev/assets/img/wallet-1440.webp)](https://balancedesk.dev/)

*The optional, paid admin console built on this package:
[BalanceDesk for Filament](https://balancedesk.dev/).*

What it adds over calling the wallet directly:

- **One service for every change**: `credit`, `debit`, `adjustTo`, `transfer`, `reverse`, `freeze`, `unfreeze`.
- **A reason on everything**: free text with a minimum length, plus an optional reason code.
- **Append-only audit log** (`balance_operations`): who, why, amount, balance before and after, IP, the wallet transaction UUIDs it produced. Updating or deleting a row through its Eloquent model throws.
- **Idempotency keys**: a retried request returns the first result instead of posting twice. Reusing a key for a different request throws instead of silently returning the wrong row.
- **Freezes**: a frozen wallet refuses every change until it's unfrozen.
- **Limits**: a max amount per operation for each configured type, with an explicit bypass flag.
- **Row locks and one DB transaction per operation**: `SELECT ... FOR UPDATE` on every wallet involved, so two workers can't overdraw a wallet or lose each other's changes. The race tests in `tests/Concurrency` show it with forked workers on PostgreSQL and MySQL. Events fire after commit.
- **Deadlocks and lock timeouts** surface as `WalletBusy` ("try again"). Inside a transaction of your own, a MySQL deadlock is passed on so that Laravel can retry the whole transaction.
- **A ledger check**: `php artisan balances:check` lists any wallet whose balance doesn't match the sum of its transactions.
- **No floats**: amounts are decimal strings handled with `brick/math`.

### Which problem, which method

| You need to | Use |
| --- | --- |
| Find wallets whose balance doesn't match their transactions | `php artisan balances:check` |
| Stop two requests from spending the same balance | `Balances::debit()`, which locks the wallet's row first |
| Read the current balance in a queue worker or Octane | `Balances::balanceOf($wallet)` |
| Reset a balance to an exact amount | `Balances::adjustTo()`, which records the difference |
| Undo a wrong credit or debit | `Balances::reverse()` |
| Retry a webhook without crediting twice | An idempotency key on the call |

If only your own code changes balances and you don't need reasons, limits or an audit log, calling
bavix directly is simpler. Set up a shared lock store for it, as described in
[Concurrency and bavix settings](https://github.com/balancedesk/laravel-balances#concurrency-and-bavix-settings).

## Install

Requires PHP 8.3 or newer and Laravel 13.33 or newer. Composer installs `bavix/laravel-wallet` 12 with it.

```bash
composer require balancedesk/laravel-balances
php artisan vendor:publish --tag=balances-config      # optional
php artisan migrate                                   # bavix + balances tables
```

`migrate` creates bavix's wallet tables and this package's two tables, `balance_operations`
and `balance_freezes`.

Add the wallet interface and traits to your holder model, the model that owns balances:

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

`HasBalances` adds `balanceWallet()`, which returns the holder's wallet for a balance type and
creates it on first use.

To change the migrations, publish them with
`php artisan vendor:publish --tag=balances-migrations` and set `run_migrations` to `false` in
`config/balances.php`. If you leave it `true`, `migrate` runs the package's copies as well as
yours and fails because the tables already exist.

## Configure balance types

Publish the config file (`php artisan vendor:publish --tag=balances-config`) and edit
`config/balances.php`. It starts with two types and six reason codes:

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
'reason_codes' => [
    'goodwill' => 'Goodwill gesture',
    'order_issue' => 'Order issue',
    'promotion' => 'Promotion',
    'correction' => 'Correction of an error',
    'fraud' => 'Fraud or abuse',
    'other' => 'Other',
],
```

Each type takes these keys:

| Key | Default | What it sets |
| --- | --- | --- |
| `label` | The array key | The name staff see. Wallets created for the type are named after it. |
| `slug` | The array key | The slug of the bavix wallet. Each holder has one wallet per slug. |
| `decimal_places` | `2` | How many decimal places an amount may have, at most 8. An amount with more is refused, never rounded. |
| `allow_negative` | `false` | Whether a debit, transfer, reversal or `adjustTo` may take the balance below zero. |
| `max_single_operation` | `null` (no limit) | The most one credit, debit or transfer may move. For `adjustTo` it applies to the difference. Reversals aren't limited. |

The array key (`store_credit`) is the type's name in your code. Pass it to `balanceWallet()`; it
is also saved as `balance_type` on every audit row. The slug (`store-credit`) only names the
bavix wallet.

Choose a type's `slug` and `decimal_places` before you create wallets for it, and don't change
them afterwards. A wallet keeps the values it was created with. A wallet whose slug no longer
matches a type is treated as an unconfigured wallet. A wallet whose decimal places differ from
its type's keeps its own: amounts are checked against the wallet. A wallet with more than 8
decimal places is refused, because the audit log can't store its amounts exactly.

**Reasons.** Every operation needs a reason of at least `reason_min_length` characters, not
counting spaces at either end. `reason_codes` maps each code to its label. In the API a code is
optional, but a code that isn't in the list is refused with `ReasonRequired`. Set `reason_codes`
to `[]` to turn codes off: the API then accepts any code, and the Filament plugin hides its
reason-code field. While the list has entries, the plugin requires one on every action.

The file has two more settings. `tables` names the two tables the package creates; change it
before you run the migrations. `run_migrations` is explained in the
[install steps](https://github.com/balancedesk/laravel-balances#install).

## Use

```php
use BalanceDesk\Balances\Data\OperationContext;
use BalanceDesk\Balances\Facades\Balances;

$points = $user->balanceWallet('points');     // creates the wallet on first use
$friend = $other->balanceWallet('points');    // $other is another holder

$context = OperationContext::because('Order #10423 points', 'promotion')
    ->by(auth()->user())
    ->fromIp(request()->ip());

// One idempotency key per distinct change. Retrying with the same key is safe.
Balances::credit($points, '120', $context->idempotent('order-10423-points'));     // balance: 120
Balances::debit($points, '50', $context->idempotent('redeem-8812'));              // 70
Balances::adjustTo($points, '1000', $context);                                    // 1000, recorded as +930
Balances::transfer($points, $friend, '25', $context->idempotent('merge-4471'));   // 975

Balances::balanceOf($points);   // "975"

Balances::freeze($points, OperationContext::because('Chargeback opened', 'fraud'));
Balances::isFrozen($points);    // true
Balances::unfreeze($points, OperationContext::because('Chargeback resolved', 'fraud'));

// No key: calling this twice credits twice.
$credit = Balances::credit($points, '10', $context);
Balances::reverse($credit, OperationContext::because('Credited the wrong customer', 'correction'));
```

`$user` and `$other` are two of your holder models.

**Pass amounts as strings.** A whole number may be an integer. A float with decimals, such as
`12.5`, throws `InvalidAmount`, because floats can't hold most amounts exactly. An amount must be
a plain number greater than zero, with at most 20 digits before the decimal point and no more
decimal places than the wallet has. Anything else throws `InvalidAmount`; nothing is rounded.

### Inside your own transaction

You can call `Balances` inside a `DB::transaction()` of your own, for example to save an order and
credit its points together. Everything is committed or rolled back as one.

You can also roll back only part of it. When a nested `DB::transaction()` is rolled back and the outer
one is committed, the `Balances` calls inside the nested one are undone and the others are kept. Use
Laravel's own methods for this (`DB::transaction()`, `DB::beginTransaction()`, `DB::rollBack()`). bavix
keeps each change in memory until the outer commit, so the wallet's balance would still change if you
roll back to a savepoint with raw SQL, or if the nested transaction calls bavix directly.

If an operation is refused, only that operation is undone. You can catch the exception and carry on.

A lock is different. When another process holds the wallet too long, the call throws `WalletBusy`.
When MySQL ends your whole transaction because of a deadlock, it throws Laravel's
`DeadlockException` instead, because everything you did in that transaction is gone. The same goes
for a lock timeout on a server with `innodb_rollback_on_timeout` on. In both
cases, retry the whole transaction rather than carrying on inside it. If you catch the
`DeadlockException` and carry on, every later `Balances` call that would change something in that
transaction throws it again. For deadlocks, Laravel retries for you if you allow more than one attempt:

```php
DB::transaction(function () use ($order, $points, $context) {
    $order->save();
    Balances::credit($points, '120', $context->idempotent("order-{$order->id}-points"));
}, attempts: 3);
```

Retry the whole transaction after a deadlock in a query of your own, too. `Balances` can't see that
one, so it doesn't refuse later calls. If you catch it and carry on, the wallet's balance can keep
changes that MySQL has already undone.

Keep these transactions short. On MySQL, `Balances::freeze()` waits until other open transactions
that called `Balances` have ended. Calling `freeze()` in your own transaction after another
`Balances` call can deadlock with others doing the same, so allow more than one attempt there too.

A transaction that keeps changing the same wallet for more than a few seconds, such as thousands of
payouts from one wallet, throws `WalletBusy`, and nothing of it is saved unless you catch that and
commit. The cause is bavix's own lock, which lasts one second by default. Split the work into
several transactions, or set `WALLET_LOCK_TTL` to more seconds than the whole transaction takes.

### The context

`OperationContext::because($reason, $reasonCode)` starts a context. The reason code is
optional. Each method below returns a new context and leaves the original unchanged, so one
context can be reused across calls.

| Method | What it records or does |
| --- | --- |
| `by($model)` | Who made the change. Leave it out for a change made by the system. |
| `fromIp($ip)` | The IP address of the request. |
| `idempotent($key)` | The idempotency key. See below. |
| `withMeta([...])` | Your own data, saved as JSON in the row's `meta` column. |
| `bypassingLimits()` | Lets this call go over the type's `max_single_operation`. |

The service doesn't check who may call `bypassingLimits()`. Check that yourself first. The
Filament plugin sets it for users who pass its `balances.override-limits` gate.

### What comes back

Every call except `isFrozen()` and `balanceOf()` returns the `BalanceOperation` row it wrote.
Its `amount` is signed: negative whenever the operation lowers the wallet's balance, such as a
debit or the sending side of a transfer, and zero for a freeze or an unfreeze.
`amount`, `balance_before` and `balance_after` are decimal strings with eight decimal places,
such as `"120.00000000"`. `balanceOf()` returns the balance at the wallet's own precision,
such as `"975"` or `"12.50"`.

A transfer moves balance between two wallets of the same balance type. It is recorded once, on
the sending wallet, with the receiving wallet as `counterparty_wallet_id`.

`reverse()` posts an equal and opposite entry on the same wallet and links it to the original.
A credit, a debit or an adjustment can be reversed, once each. A transfer, a freeze, an unfreeze
or a reversal can't. A reversal that takes balance away, such as reversing a credit, needs
enough balance to cover it, unless the type allows a negative balance.

### Errors

When the service refuses a request, it throws a subclass of
`BalanceDesk\Balances\Exceptions\BalanceException` and changes nothing. Every message is safe
to show to staff.

| Exception | Thrown when |
| --- | --- |
| `InvalidAmount` | The amount isn't a plain number greater than zero, it is a float with decimals, it is too large, or it has too many decimal places. `adjustTo` also accepts zero, and a negative target when the type allows a negative balance. |
| `ReasonRequired` | The reason is shorter than `reason_min_length`, or the reason code isn't in `reason_codes`. |
| `InsufficientBalance` | A debit, transfer or reversal would take the balance below zero and the type doesn't allow that. |
| `AmountExceedsLimit` | The amount is over the type's `max_single_operation` and the context doesn't bypass limits. |
| `WalletFrozen` | The wallet is frozen. For a transfer, either wallet. |
| `OperationNotAllowed` | The request can't be carried out as asked. For example: a transfer to the same wallet or to another balance type, setting a balance to what it already is, reversing something that can't be reversed or already was, freezing a frozen wallet, or unfreezing one that isn't frozen. `balanceWallet()` also throws it when the holder's wallet was deleted. |
| `IdempotencyKeyReused` | The idempotency key was already used for a different operation. |
| `InvalidIdempotencyKey` | The idempotency key is empty or longer than 191 characters. |
| `WalletBusy` | A deadlock or lock timeout. Nothing was changed, so try again. The database's own exception is its `getPrevious()`. See [Inside your own transaction](https://github.com/balancedesk/laravel-balances#inside-your-own-transaction) if you have one open. |
| `UnknownBalanceType` | `balanceWallet()` was given a type that isn't in `config/balances.php`. |

### Idempotency keys

- Keys are global, not per wallet. Prefix them by feature, e.g. `order-10423-points`, `refund-881-credit`.
- A key has 1 to 191 characters, the length of its database column.
- Don't use two keys that differ only in upper and lower case. MySQL treats them as the same key by default, and the second one throws `IdempotencyKeyReused`.
- Retrying a call with the same key and the same request returns the first operation and changes nothing. It doesn't fire the event again.
- The same key with a different operation, wallet or amount throws `IdempotencyKeyReused`. For `adjustTo` the target balance is compared, and for `reverse` the operation being reversed. This catches a key reused by mistake.
- `$context->idempotent(null)` clears a key carried over from an earlier context.

### Events

Listen for `BalanceDesk\Balances\Events\BalanceOperationRecorded` to notify customers or
sync elsewhere. It fires after the transaction commits, including a transaction of your own
that the call ran inside.

```php
use BalanceDesk\Balances\Events\BalanceOperationRecorded;
use Illuminate\Support\Facades\Event;

Event::listen(function (BalanceOperationRecorded $event) {
    $operation = $event->operation;   // the BalanceOperation that was committed
});
```

Don't use bavix's own events for this. When you roll back a nested transaction and commit the outer
one, bavix's `TransactionCreatedEvent` still announces the entries that were rolled back.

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

Run `php artisan balances:check` regularly to catch any wallet whose balance has drifted from
its ledger. It lists those wallets and exits non-zero when it finds one. For example, daily
from the scheduler in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('balances:check')->daily();
```

On PostgreSQL, add an index if you have many wallets. bavix's migrations don't create one there, and
the check and the plugin's Transactions tab both look transactions up by wallet. With 2 million
transactions, the check took more than a minute without it:

```sql
CREATE INDEX CONCURRENTLY transactions_wallet_id_index ON transactions (wallet_id);
```

Use your own table name if you renamed it in bavix's config. MySQL already has this index.

Outside the `local` and `testing` environments, the command also prints a warning while
bavix's lock driver is `array`. The warning is about direct bavix calls. `Balances` is safe
either way.

## Things to know

- Freezes, limits, the reason rule and the audit log are enforced by `Balances`. Code that calls bavix's `deposit()` or `withdraw()` directly skips all of them. Route every change through the service.
- `Balances::balanceOf()` reads the committed row when no transaction is open. Inside a transaction it includes changes made earlier in that transaction. Prefer it over `$wallet->balance`, which can be stale in queue workers and Octane.
- This package's tables use your app's default database connection. Keep the `wallets` table on it too, so a balance and its audit entry commit together.
- In your own tests, `balances:check` can report a mismatch that isn't real when the test uses Laravel's `RefreshDatabase`. That trait wraps each test in a transaction that never commits, and bavix writes the wallet's balance on commit. Use `DatabaseMigrations` for tests that run the check or read the `wallets.balance` column.
- Use PostgreSQL or MySQL in production. SQLite is fine for tests but can't show real concurrency, and it returns decimals loosely.
- The audit log is append-only at the model level: `$operation->update()`, `save()` and `delete()` throw. Query-builder writes such as `BalanceOperation::query()->update()` or `DB::table('balance_operations')` skip model events, so they aren't blocked. To enforce it in the database too, run the app as a database user without `UPDATE` and `DELETE` on that table, or add a trigger.
- Limits come from the configured balance types. A wallet whose slug isn't a configured type, such as bavix's `default` wallet, has no per-operation limit. Add a type for every wallet slug you change through `Balances` if you want a ceiling on it.
- The actor can be any model with an integer, UUID or ULID key: `actor_id` is a string column, like `holder_id`, so it reads back as a string.
- Transfer fees aren't supported. bavix's `Taxable` on a holder model has no effect on a transfer made through `Balances`. If you replace bavix's wallet model (`wallet.wallet.model`) with one that implements `Taxable`, bavix takes its fee from the sending wallet, and the transfer's `balance_after` in the audit log doesn't include it.

## PHPStan and Larastan

The package adds `balanceFreeze` and `balanceOperations` relations to bavix's `Wallet` model
at runtime. To let PHPStan see them, include the package's extension in your `phpstan.neon`:

```neon
includes:
    - vendor/balancedesk/laravel-balances/phpstan/extension.neon
```

Both packages are analysed with Larastan at level 6 in CI (`composer analyse`).

## Tests

The tests aren't part of the Composer download. Run them from a clone of
[the repository](https://github.com/balancedesk/laravel-balances):

```bash
composer install && vendor/bin/pest
```

The race tests fork worker processes that hit the same wallet at once, on PostgreSQL or
MySQL. They are skipped unless a database is configured (they need the `pcntl` and `posix`
extensions). CI runs them three times in a row on PostgreSQL 17 and MySQL 8.4, together with
the `Database` suite, which checks the schema against things SQLite doesn't enforce, such as
UUID and ULID actor keys. The `Transactions` suite, about rollbacks inside a caller's transaction,
runs on the configured database, or on SQLite without one. The workflow is in
`.github/workflows/tests.yml`; runs are public on the [Actions tab](https://github.com/balancedesk/laravel-balances/actions).

```bash
# PostgreSQL (the default driver)
BALANCES_DB_DATABASE=balances_test BALANCES_DB_USERNAME=postgres BALANCES_DB_PASSWORD=secret \
  vendor/bin/pest --testsuite=Concurrency,Database,Transactions

# MySQL, for example in Docker:
# docker run -d -e MYSQL_ROOT_PASSWORD=secret -e MYSQL_DATABASE=balances_test -p 33306:3306 mysql:8.4
BALANCES_DB_DRIVER=mysql BALANCES_DB_PORT=33306 BALANCES_DB_DATABASE=balances_test \
  BALANCES_DB_USERNAME=root BALANCES_DB_PASSWORD=secret vendor/bin/pest --testsuite=Concurrency,Database,Transactions
```

`BALANCES_DB_HOST` defaults to `127.0.0.1` and `BALANCES_DB_PORT` to the driver's usual port.

The database is wiped on each run. Use a throwaway one.

## Roadmap

There is no points expiry yet. Points expiry (FIFO lots) and four-eyes approval are planned for
v1.5. Earn and redeem rules and tiers are planned
for v2. See [ROADMAP.md](https://github.com/balancedesk/laravel-balances/blob/main/ROADMAP.md).

## License

MIT
