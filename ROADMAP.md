# BalanceDesk roadmap

1.0 ships the safe-change engine and the support console: credit, debit, set balance,
transfer, freeze, reverse, an append-only audit log, CSV export, bulk credit, and
row-locked operations proven under parallel load.

The dates are targets, not promises. Order follows what buyers ask for.

## v1.5: points that behave like points (target: Q2 2027)

- **Points expiry.** Points expire N days after they were earned, oldest first (FIFO lots). This adds a `balance_lots` table filled on credit and drained on debit, a `balances:expire` scheduled command, and an "Expiring soon" column and filter in the console. Reversals and transfers carry their lots with them.
- **Bulk award from a CSV upload.** Upload rows of customer and amount, preview the total, then run as a queued batch with one idempotency key per row and a downloadable results file.
- **Four-eyes approval.** Adjustments over a per-type threshold wait for a second staff member to approve them, with the request and the approval both in the audit log.
- **Expiry notices.** An event before points expire, so apps can email customers.

## v2.0: loyalty rules (target: H2 2027)

- **Earn and redeem rules.** For example, "1 point per $1 spent" and "100 points = $1 off", configured in the console and applied by the core.
- **Tiers.** Bronze, silver and gold from lifetime points, with tier changes recorded in the audit log.
- **Frozen means frozen everywhere.** An optional bavix decorator that refuses direct `$wallet->deposit()` and `withdraw()` calls on frozen wallets, not only calls through `Balances`.
- **Audit log retention.** A pruning command for GDPR requests, as a documented and logged exception to append-only.

## Under consideration

- Multi-currency store credit with exchange records
- A customer-facing balance history component for your own frontend
- Webhooks for balance changes, signed and retried

Have a request? Email support or open an issue on the public core repo.
