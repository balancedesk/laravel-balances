# Changelog

All notable changes to `balancedesk/laravel-balances` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the
package uses [Semantic Versioning](https://semver.org/).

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
