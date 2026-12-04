# LABOR_STATION — Inventory Consumption and Refund Restoration Design

Status: **Implemented in the hardening branch; CI and production-database concurrency verification are release gates**

The branch now contains the schema, Owner completion API, history-page workflow, atomic stock deduction, and OFFLINE refund restoration described below. The exact verified branch head passes the full suite on both SQLite and PostgreSQL 16. PostgreSQL-only integration tests use two independent database connections to verify row-lock blocking, committed-state visibility, payment uniqueness, and unique refund/consumption/restoration headers. These verify database locking and relational idempotency guards, not two simultaneous HTTP requests through the full application. Production API-level race/idempotency tests and deployment verification remain required.

## 1. Agreed business rules

- Ingredient consumption is recorded by the Owner only for a transaction that is `READY` and `PAID`; the same atomic operation records the usage snapshots and changes the order status to `COMPLETED`.
- Product recipe templates are optional and configured by Owner per catalog product and temperature variant. During completion, the template may prefill suggestions, but Owner must review and confirm actual quantities. Products without templates retain the manual entry and zero-usage workflows.
- HOT and ICED variants may have different ingredient usage; the actual selected temperature and the Owner-entered usage must be preserved in the transaction snapshot.
- Manual transaction items and catalog products without a recipe/usage entry do not change ingredient stock. An Owner can still enter actual use manually for a product that has no recipe template.
- Ingredient quantities used for a sale must be snapshotted. Later edits to products, ingredients, or recipes must never change the historical consumption record.
- An ingredient unit cannot be changed after stock, minimum-stock threshold, or movement history is configured. Create a new ingredient when the unit of measure must change; this prevents historical quantities and future refund restoration from being interpreted in a different unit.
- A successful OFFLINE full refund restores the exact ingredient quantities recorded for that transaction. It must not recalculate from current recipe data.
- GRABFOOD refunds remain outside this application flow.
- Refund restoration must be atomic and idempotent. A repeated request must never restore stock twice.
- Refund does not rewrite the order lifecycle: a completed order remains `COMPLETED`; payment state becomes `REFUNDED`.

## 2. Current implementation

The branch implements the following:

- Four migrations create `transaction_inventory_consumptions`, `transaction_ingredient_usages`, `transaction_inventory_restorations`, and `transaction_ingredient_restorations`.
- Usage rows preserve transaction item name, HOT/ICED temperature, ingredient ID, decimal quantity, unit snapshot, and the corresponding stock movement.
- `POST /api/transactions/{id}/complete` is Owner-only. It rechecks the persisted Owner role inside the write transaction, requires READY + PAID and a matching payment, and records actual usage entered by Owner.
- Product recipe templates are maintained through Owner-only API/UI and are keyed by product, ingredient, and temperature variant. Product recipes may be absent; their absence never blocks sales or manual consumption capture.
- The Owner history-page workflow loads active ingredients, prefills editable usage drafts from matching recipe variants, supports manual changes and multiple ingredient lines per catalog item, and permits explicit zero-usage confirmation.
- GET /transactions/{id}/inventory-suggestions multiplies recipe quantity per unit by transaction item quantity using integer milli-units. It is read-only and creates no stock movement, snapshot, audit event, or order status change.
- Recipe changes affect future suggestions only. Existing transaction usage snapshots remain immutable and refund restoration continues to use recorded snapshots rather than current recipe data.
- Inventory update rejects unit changes once a non-zero stock balance, minimum-stock threshold, or stock movement history exists; name changes remain allowed and do not rewrite item/usage snapshots.
- Manual transaction items cannot be linked to ingredient usage. Catalog items without entered usage do not change ingredient stock.
- Generic `PATCH /api/transactions/{id}/status` cannot set COMPLETED, preventing a bypass of the inventory workflow.
- Completion locks transaction items and ingredients, locks ingredients in ascending ID order, calculates in integer milli-units, writes OUT movements and immutable snapshots, updates balances, changes order status, and writes audit log in one database transaction.
- OFFLINE refund restores the exact recorded usage quantities and unit snapshots, writes IN movements and restoration records, and changes payment status to REFUNDED in the same transaction. The completed order status remains unchanged.
- Refund records a restoration header even when no consumption header or usage rows exist; zero restoration is therefore explicit and retry-safe.
- Database unique constraints enforce one consumption decision per transaction, one restoration per transaction/refund, and one restoration per usage snapshot.

The existing stock movement ledger is linked through unique foreign keys on usage/restoration snapshot rows. No polymorphic source fields or free-text idempotency scheme are used.

**Release impact:** the application workflow is implemented in this branch, but production release remains blocked until simultaneous API-level race/idempotency tests pass against the production database engine and the UI is verified against the deployed API configuration. CI verifies PostgreSQL row-lock behavior using two independent connections, but does not yet prove two concurrent HTTP requests through the full application.

## 3. Implemented relational model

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

A unique key on (`transaction_item_id`, `ingredient_id`) prevents duplicate ingredient rows for the same transaction item. Item name and temperature are copied into the usage snapshot. The snapshot must store the exact ingredient quantity used for each transaction item; manual items and items without usage lines have no rows.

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

Each usage/restoration snapshot has a unique foreign key to its stock movement. This preserves the existing stock movement schema and keeps manual IN/OUT/ADJUSTMENT history intact.

## 4. Required atomic workflows

### Owner completes a READY, paid order and records usage

1. Authenticate and recheck the persisted Owner role inside the write transaction while holding the actor row lock.
2. Lock the transaction row.
3. Require `order_status = READY`, `payment_status = PAID`, and an original payment whose amount equals the transaction total. The current workflow records consumption for completed paid orders across supported sales channels; refunds remain OFFLINE-only.
4. Reject an existing consumption header; never silently overwrite historical usage. An empty `usages` array creates a zero-usage header and records the Owner's explicit decision.
5. Validate submitted transaction-item IDs belong to this transaction. Reject manual items and items with no configured usage.
6. Validate ingredient IDs, units, positive decimal precision, and available stock.
7. Lock all affected ingredient rows in ascending ID order to reduce deadlock risk.
8. Calculate every resulting balance before writing anything; reject the whole operation if any ingredient would go below zero or exceed DECIMAL(14,3).
9. Create the header, immutable usage snapshots (including item name and temperature), matching OUT movements, update ingredient balances, and set order status to COMPLETED in the same database transaction.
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

- Owner can record usage only for READY + PAID transactions; the atomic operation transitions the order to COMPLETED. Inventory completion is supported for eligible paid orders on both sales channels.
- Staff/non-Owner cannot submit or overwrite usage, even if route middleware is bypassed.
- UNPAID, non-completed, cancelled, and GrabFood orders cannot enter this flow.
- Usage item IDs must belong to the target transaction; manual and recipe-less items do not consume stock.
- HOT/ICED usage snapshots preserve the selected transaction item and exact quantities.
- Insufficient stock, invalid precision, negative/zero usage, overflow, or missing ingredient rolls back every write.
- The unique consumption-header constraint rejects a second inventory decision for the same transaction; simultaneous HTTP completion requests still require staging verification.
- Refund restores exact historical quantities after the product/recipe/ingredient unit has changed.
- Refund with no consumption header records a zero-restoration decision without creating stock movements.
- Unique refund/restoration keys reject duplicate transaction refunds, restoration headers, and restoration rows. Simultaneous HTTP refund requests still require staging verification.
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

## Immutable sale-time recipe snapshots

When a catalog transaction is created, the backend snapshots the selected recipe variant into the transaction item. The snapshot contains the ingredient ID and name, temperature key, quantity per product unit, and unit at sale time.

- Inventory suggestions are calculated only from this immutable transaction snapshot, never from the latest live recipe.
- Recipe changes therefore affect future sales but cannot rewrite historical transactions.
- A sale is rejected if a selected recipe contains an inactive ingredient, an invalid quantity, or a unit snapshot that no longer matches the ingredient.
- Completion revalidates every snapshot ingredient under row locks. A unit change or inactive ingredient blocks completion, including attempts to confirm zero usage.
- Legacy transactions without a sale-time recipe snapshot do not receive suggestions from current recipes. The Owner must record actual usage manually or explicitly confirm zero usage.

## Completion and legacy ledger boundary

New transactions are completed only through the Owner-only inventory completion endpoint. That endpoint atomically records the consumption header, immutable usage rows, stock movements, ingredient balances, audit event, and COMPLETED status.

The legacy transaction stock-usage endpoint remains available for historical completed transactions, but it rejects transactions that already have a new inventory-consumption record. The new completion endpoint likewise rejects transactions with a legacy stock-usage record. Mixed ledger states are blocked for manual reconciliation.

Refund restoration follows the ledger that consumed the stock. New inventory usage restoration validates the original OUT movement, transaction link, quantity, and unit snapshot before creating an IN movement linked to the refund and original movement. A changed ingredient unit blocks refund finalization rather than restoring an amount in an ambiguous unit.
## Inventory valuation and cost of goods sold

Inventory valuation uses a moving weighted-average cost basis per ingredient and its current unit.

- average_unit_cost is nullable. A null value means opening stock has no verified cost basis; it is not treated as zero-cost stock.
- The Owner may establish or reconcile the opening cost basis through the Owner-only inventory cost endpoint. A nonblank reason is mandatory and the before/after cost basis is written to the audit log. This action never changes the stock quantity.
- New stock receipts update the weighted average using the previous valued stock and the incoming receipt quantity and unit price. If opening stock is unvalued and still exists, the receipt does not invent a cost basis for the combined balance; the Owner must reconcile it.
- Ingredient units cannot be changed after stock or related history exists. Unit conversion requires a separate controlled reconciliation; changing a unit label must never reinterpret historical quantities.

All money calculations use integer cents and stock quantities use integer milli-units. Floating-point arithmetic is not used for weighted-average cost, line cost, inventory value, or COGS snapshots. Database and application limits are checked before writes; overflow aborts the surrounding transaction.

At inventory completion, each usage row snapshots the average unit cost and calculated line cost in cents. Those snapshots are immutable historical COGS evidence and do not change when future receipts or cost-basis reconciliations update the current average.

Refund restoration validates the original usage snapshot and source OUT movement, then restores the quantity at the original COGS snapshot and recalculates the remaining weighted average. Invalid, negative, partial, or mismatched snapshots block refund finalization for reconciliation.

## Cost-data access boundary

- Ingredient model serialization hides average_unit_cost by default.
- Current inventory valuation and cost-basis mutation are Owner-only, with server-side role verification.
- Recipe HPP estimates and inventory completion cost suggestions are Owner-only.
- Purchase-order costs are returned only to Owner, purchasing managers, and approvers.
- Receipt costs are returned only to Owner and users with stock-management permission; ordinary inventory viewers receive quantity and movement details without price fields.
- UI role checks are presentation only. API authorization and response allowlists remain authoritative.
