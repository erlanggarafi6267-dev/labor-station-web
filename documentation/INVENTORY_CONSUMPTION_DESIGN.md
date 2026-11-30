# LABOR_STATION — Inventory Consumption and Refund Restoration Design

Status: **Design / release blocker — not implemented**

This document records the agreed inventory lifecycle and the repository gaps found during the database-integrity audit. It does not claim that recipe consumption or refund restoration currently works.

## 1. Agreed business rules

- Ingredient consumption is recorded only when a transaction is both `COMPLETED` and `PAID`.
- Recipe/ingredient usage is entered manually by an Owner when completing an eligible paid order. Do not assume a universal recipe master exists.
- HOT and ICED variants may have different ingredient usage; the actual selected temperature and the Owner-entered usage must be preserved in the transaction snapshot.
- Manual transaction items and catalog products without a recipe/usage entry do not change ingredient stock.
- Ingredient quantities used for a sale must be snapshotted. Later edits to products, ingredients, or recipes must never change the historical consumption record.
- A successful OFFLINE full refund restores the exact ingredient quantities recorded for that transaction. It must not recalculate from current recipe data.
- GRABFOOD refunds remain outside this application flow.
- Refund restoration must be atomic and idempotent. A repeated request must never restore stock twice.
- Refund does not rewrite the order lifecycle: a completed order remains `COMPLETED`; payment state becomes `REFUNDED`.

## 2. Current repository findings

The current branch has no recipe/consumption schema or API:
- No recipe or transaction ingredient-usage migration exists.
- No recipe/usage model or Owner workflow exists.
- `OrderStatusController` changes order state but does not record ingredient consumption.
- `PaymentController` records payment but does not connect a completed-and-paid order to stock consumption.
- `RefundController` writes `stock_restored: false` to the audit metadata and creates no stock `IN` movement.
- `RefundSecurityTest` explicitly asserts that a successful refund leaves `stock_movements` empty.

The current inventory movement endpoint correctly locks an ingredient row, calculates stock in integer milli-units, checks bounds, updates current stock, and creates a movement in one database transaction. However, this generic movement ledger is not yet linked to sales/refunds.

**Release impact:** inventory quantities and refund reversals do not yet satisfy the agreed business lifecycle. Do not release inventory deduction/refund restoration as a completed feature until this design is implemented and verified.

## 3. Proposed relational model

Keep `stock_movements` as the append-only movement ledger. Add transaction-linked snapshot records rather than deriving historical usage from mutable product data.

### `transaction_inventory_consumptions` (one header per transaction)

- `id`
- `transaction_id` FK, **unique**
- `recorded_by` FK to users (Owner who confirmed usage)
- `recorded_at`
- timestamps

Create this header even when the Owner confirms that there are no recipe-backed items to consume. The unique transaction key is the idempotency boundary and records that the inventory decision was explicitly completed.

### `transaction_ingredient_usages` (immutable usage snapshots)

- `id`
- `consumption_id` FK
- `transaction_item_id` FK
- `ingredient_id` FK
- `quantity` DECIMAL(14,3), strictly greater than zero
- `unit_snapshot` (unit at the time of consumption)
- `stock_movement_id` FK, unique
- timestamps

Add a unique key on (`transaction_item_id`, `ingredient_id`) unless the UX explicitly supports multiple distinct usage lines for the same ingredient on one item. The snapshot must store the exact ingredient quantity used for each transaction item; manual items and items without usage lines have no rows.

### `transaction_inventory_restorations` (one header per refunded transaction)

- `id`
- `transaction_id` FK, **unique**
- `refund_id` FK, **unique**
- `restored_by` FK to users
- `restored_at`
- timestamps

### `transaction_ingredient_restorations` (restore snapshots)

- `id`
- `restoration_id` FK
- `usage_id` FK, **unique**
- `stock_movement_id` FK, **unique**
- `quantity` and `unit_snapshot` copied from the original usage
- timestamps

The unique keys on transaction, usage, refund, and movement make duplicate restoration impossible at the relational layer as well as in application logic.

Extend `stock_movements` with nullable source references for the transaction usage/restoration record, plus a unique idempotency key or equivalent unique source tuple. Preserve existing manual IN/OUT/ADJUSTMENT history. Do not overload free-text `reason` as an idempotency mechanism.

## 4. Required atomic workflows

### Owner records usage for a completed, paid order

1. Authenticate and recheck the persisted Owner role inside the write transaction while holding the actor row lock.
2. Lock the transaction row.
3. Require `order_status = COMPLETED`, `payment_status = PAID`, and `sales_channel = OFFLINE` (unless a separate approved GrabFood stock policy is defined).
4. Reject an existing consumption header; never silently overwrite historical usage.
5. Validate submitted transaction-item IDs belong to this transaction. Reject manual items and items with no configured usage.
6. Validate ingredient IDs, units, positive decimal precision, and available stock.
7. Lock all affected ingredient rows in ascending ID order to reduce deadlock risk.
8. Calculate every resulting balance before writing anything; reject the whole operation if any ingredient would go below zero or exceed DECIMAL(14,3).
9. Create the header, immutable usage snapshots, matching OUT movements, and update ingredient balances in the same database transaction.
10. Write an audit log with actor, transaction, usage snapshot IDs, and movement IDs. Do not put credentials or unnecessary personal data in metadata.

### OFFLINE full refund

1. Authenticate and recheck refund permission inside the write transaction; preserve the existing actor-then-transaction lock order.
2. Lock the transaction and require a valid PAID OFFLINE transaction and matching original payment.
3. Create the full refund and require the existing unique transaction refund key.
4. If a consumption header exists, lock all referenced ingredients in ascending ID order.
5. Restore exactly the recorded usage quantities, not current recipes or current product settings.
6. Create one IN movement per original usage and one restoration snapshot per usage. Never restore twice.
7. Create the restoration header, set payment state to `REFUNDED`, and write the refund audit log in the same transaction.
8. If stock restoration fails, roll back the refund, payment-state change, movements, and audit record together.
9. If no consumption header exists because the order had no recipe-backed items, still record the restoration decision/header so retries remain idempotent; restored quantity is zero.

A completed order stays `COMPLETED`. Do not reopen or cancel it as a side effect of refunding.

## 5. Database integrity and concurrency invariants

- Foreign keys use deliberate delete behavior: historical transaction, usage, refund, and movement records must not cascade away when a user, ingredient, or product is deleted. Use restrictive deletes or soft deletion where history must remain.
- Unique constraints enforce one consumption decision per transaction, one refund per transaction, one restoration per transaction/refund, and one restoration per original usage.
- Decimal stock math uses integer milli-units in application code; never use binary floating-point arithmetic for stock totals.
- Stock writes lock ingredient rows and update the balance and ledger in one transaction.
- Transaction state, payment state, consumption, refund, restoration, and audit writes must commit or roll back together.
- Do not accept actor IDs, Owner identity, stock-before, stock-after, unit price, or computed totals from the client as authoritative values.
- Keep the existing single-business/single-tenant model explicit. Multi-outlet support requires a separate ownership and query-scoping design.

## 6. Required regression tests

- Owner can record usage only for COMPLETED + PAID OFFLINE transactions.
- Staff/non-Owner cannot submit or overwrite usage, even if route middleware is bypassed.
- UNPAID, non-completed, cancelled, and GrabFood orders cannot enter this flow.
- Usage item IDs must belong to the target transaction; manual and recipe-less items do not consume stock.
- HOT/ICED usage snapshots preserve the selected transaction item and exact quantities.
- Insufficient stock, invalid precision, negative/zero usage, overflow, or missing ingredient rolls back every write.
- Two concurrent consumption attempts produce one consumption header and one set of OUT movements.
- Refund restores exact historical quantities after the product/recipe/ingredient unit has changed.
- Refund with no consumption header records a zero-restoration decision without creating stock movements.
- Repeated/concurrent refunds or restoration attempts never create duplicate IN movements.
- A failure during restoration rolls back refund, transaction payment state, stock balance, movements, snapshots, and audit log.
- A refund leaves order status COMPLETED and payment status REFUNDED.
- Original payment remains immutable and linked to the refund.

## 7. Migration and release sequence

1. Implement the snapshot and restoration tables plus stock-movement source linkage.
2. Implement the Owner usage-entry endpoint and UI with server-side authorization and transaction ownership checks.
3. Integrate usage consumption into the completed-and-paid lifecycle without double-triggering when state changes are retried.
4. Integrate idempotent OFFLINE refund restoration.
5. Add the regression suite above, including concurrency tests on the production database engine (SQLite tests alone do not prove row-lock behavior).
6. Backfill only from trustworthy historical records. Never infer old usage from today's recipe or product configuration.
7. Release only after all Critical/High findings are closed and the production DB, backup/restore, and monitoring checks are evidenced.

