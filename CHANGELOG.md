# Changelog

All notable changes to `balancedesk/laravel-balances` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the
package uses [Semantic Versioning](https://semver.org/).

## 1.2.0 - 2026-12-23

This release fixes five more ways to end up with a wrong balance when `Balances` is called inside a
transaction of your own. No migration is needed.

After updating, run `php artisan balances:check` once. It lists any wallet whose balance doesn't match its ledger.

### Fixed

- Rolling back a nested transaction and then committing the outer one no longer leaves the nested operations in the wallet's balance. This was the known limit of 1.1.0. It works for `DB::transaction()` and for `beginTransaction()` and `rollBack()`, at any depth, but not for savepoints you roll back with raw SQL.
- A transaction on another database connection, opened while a transaction with a `Balances` call was still open, could make the wallet's balance lose that call's change or count it twice. The same fix covers direct bavix calls. It also covers a second connection with the same name, such as `mysql::write`, unless you then roll back a nested transaction around the call: Laravel keeps track of transactions by connection name, and that connection's commit makes it forget ours.
- When MySQL ended a caller's transaction because of a deadlock in a `Balances` call, and the caller caught the exception and committed, the balance kept changes that MySQL had undone.
- After such a deadlock, later `Balances` calls in the same transaction ran without a row lock and could overwrite another process's change. They now throw `DeadlockException` too, so `DB::transaction()` can run the whole transaction again if you allow more than one attempt.
- The same happened when a lock wait timed out on a MySQL server with `innodb_rollback_on_timeout` on, which ends the whole transaction too. The call threw `WalletBusy`, which says that nothing was changed. It now throws `DeadlockException`.
- `balanceWallet()` inside your own transaction threw `ModelNotFoundException` on MySQL when another request had just created the customer's first wallet.
- After `DB::purge()`, which tenancy packages call on every switch, all `Balances` calls outside a transaction threw `WalletBusy` until the process ended.
- A call refused before it had locked the wallet's row, inside your own transaction, kept the wallet busy for the next request until `WALLET_LOCK_TTL` ran out.
- `reverse()` throws `OperationNotAllowed`, and not an exception of the maths library, for a wallet whose decimal places were lowered by hand.

### Changed

- `composer.json` asks for Laravel 13.33 or newer, which the nested rollback fix relies on. Older versions could not be installed before either, because they don't allow the `brick/math` 1.0 this package needs.
- The README explains what happens when you roll back only part of a transaction, that bavix's own events can announce entries that were rolled back, and that a transaction working on one wallet for more than a few seconds can throw `WalletBusy`.

## 1.1.0 - 2026-12-22

This release fixes two ways to end up with a wrong balance when `Balances` is called inside a
transaction of your own. Update if your app does that. No migration is needed.

### Upgrading

Some calls that went through before are now refused, because their result was wrong:

- A float with decimals, such as `12.5`, throws `InvalidAmount`. The facade used to cut it to `12`. Pass a string.
- A wallet with more than 8 decimal places throws `OperationNotAllowed`. The audit log rounded its amounts, so a reversal could post the wrong amount.
- An amount with more decimal places than the wallet itself has throws `InvalidAmount`, also when the wallet's type in the config allows more. The wallet used to round it.
- An empty idempotency key, or one longer than 191 characters, throws `InvalidIdempotencyKey`.
- On MySQL, a key that differs from an earlier one only in upper and lower case throws `IdempotencyKeyReused`. It used to return the earlier operation.
- Inside your own transaction on MySQL, a deadlock throws Laravel's `DeadlockException` instead of `WalletBusy`, so `DB::transaction($callback, attempts: 3)` can retry it.

On MySQL, `freeze()` now waits until other open transactions that called `Balances` have ended, because those transactions check for freezes with a lock.

One limit remains, as before: don't roll back a nested transaction or savepoint of your own that contains a `Balances` call and then commit the outer one. The wallet's balance would keep the change. See [Inside your own transaction](https://github.com/balancedesk/laravel-balances#inside-your-own-transaction).

After updating, run `php artisan balances:check` once. It lists any wallet whose balance doesn't match its ledger.

### Fixed

- After an operation was refused inside a caller's transaction, the next operation on that wallet could be recorded without changing the balance.
- On MySQL, operations inside a caller's transaction could act on old data: the same idempotency key could post more than once, an operation could be reversed twice, and a wallet frozen a moment earlier could still be debited.
- An operation refused inside a caller's transaction no longer affects the caller's other operations.
- A wallet whose decimal places differ from its type's is checked against its own, instead of being rounded.
- `balances:check` compares a wallet again before reporting it, so a change made while it runs is no longer reported as drift.
- `balanceWallet()` says that the wallet was deleted, instead of throwing `ModelNotFoundException`.
- Amounts too large to store throw `InvalidAmount` instead of a database error.

### Added

- `WalletBusy` carries the database's exception as `getPrevious()`.
- Race tests for operations inside a caller's transaction, on PostgreSQL and MySQL. CI also runs on PHP 8.5.

### Changed

- The README explains how to use `Balances` inside your own transaction, and which index to add on PostgreSQL for `balances:check`.

## 1.0.2 - 2026-12-13

### Fixed

- Apps whose user model has a UUID or ULID key can now record an actor. `actor_type` and `actor_id` on `balance_operations` and `balance_freezes` are strings, like `holder_id`, where before `actor_id` was a big integer and the insert failed on PostgreSQL and MySQL. `actor_id` now reads back as a string.

  If you ran the 1.0.0 or 1.0.1 migrations, change the column in a migration of your own:

  ```php
  foreach (['balance_operations', 'balance_freezes'] as $name) {
      Schema::table($name, fn (Blueprint $table) => $table->string('actor_id', 64)->nullable()->change());
  }
  ```

### Added

- CI in this repository: the test suite on PHP 8.3 and 8.4, the race tests three times on PostgreSQL 17 and MySQL 8.4, Pint and Larastan. Runs are public on the Actions tab.
- A `Database` test suite that runs on PostgreSQL and MySQL, for schema problems SQLite can't catch.
- `SECURITY.md` and `.gitignore`.

### Changed

- The README is exact about what the audit log blocks: updating or deleting a row through Eloquent throws, but query-builder writes skip model events. It also notes that wallets whose slug isn't a configured balance type have no per-operation limit.

## 1.0.1 - 2026-12-09

### Changed

- `composer.json` lists the homepage, issue tracker and source repository. No code changes.

## 1.0.0 - 2026-12-09

First release.

### Added

- `Balances` service for every balance change: `credit`, `debit`, `adjustTo` (set an exact balance), `transfer` (same balance type), `reverse` (once per operation), `freeze` and `unfreeze`.
- `OperationContext`: a required reason (minimum length configurable), an optional reason code, actor, IP address, metadata, idempotency key and a limit-bypass flag.
- Append-only audit log (`balance_operations`): type, amount, balance before and after, reason, actor, IP and the wallet transaction UUIDs each operation produced. Updates and deletes throw.
- Idempotency keys: a retried request returns the first result. Reusing a key for a different request throws `IdempotencyKeyReused`.
- Freezes: a frozen wallet refuses every change until it is unfrozen.
- Balance types in config, each with decimal places, an optional maximum per operation and a negative-balance rule.
- Row locks (`SELECT ... FOR UPDATE`, in id order) and one database transaction per operation. Race tests with forked workers on PostgreSQL and MySQL 8.4 show no overdraft, no lost credits and no deadlock between opposite transfers.
- Deadlocks and lock timeouts surface as `WalletBusy`. Racing reversals and freezes surface as `OperationNotAllowed`.
- `HasBalances` trait with `balanceWallet($type)`, safe to call from parallel requests.
- `BalanceOperationRecorded` event, fired after commit.
- `php artisan balances:check` reports any wallet whose balance does not match the sum of its transactions.
- `phpstan/extension.neon` declaring the relations the package adds to bavix's `Wallet` model.
- Amounts are decimal strings end to end (`brick/math`), never floats.
- Larastan level 6 and Pint in CI.
