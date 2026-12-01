# LABOR_STATION — User Acceptance Test (UAT) & Release Evidence

Status: **Test plan prepared; execution must be recorded against a deployed staging environment.**

This checklist is an operator-run acceptance plan. A checked item requires an actual test run and recorded evidence; CI success alone does not mark a manual POS workflow as accepted.

## 1. Test environment and evidence

- [ ] Use an isolated staging environment, never production customer or financial data.
- [ ] Record frontend build/commit and backend commit SHA.
- [ ] Confirm database engine/version matches the intended production engine (PostgreSQL 16 for the current CI target).
- [ ] Use synthetic users for Owner, Cashier, and any kitchen/order-status role.
- [ ] Use synthetic products, ingredients, payments, and transactions.
- [ ] Confirm mail, payment-provider, GrabFood, and external integrations are sandboxed or disabled.
- [ ] Capture request/response status, invoice IDs, stock balances, movement IDs, audit-log IDs, and screenshots with secrets/customer data redacted.
- [ ] Record tester, timestamp, browser/device, result, and defect reference for every failed step.

## 2. Authentication, session, and permissions

### UAT-AUTH-01 — Login and session lifecycle
1. Open the POS frontend over HTTPS.
2. Obtain the CSRF cookie and log in as the synthetic Cashier.
3. Verify the authenticated dashboard and current-user identity load.
4. Log out, then attempt to open a protected dashboard URL and call `/api/me`.
5. Log in again and verify a new session is established.

Expected:
- CSRF bootstrap and login succeed for the configured frontend origin.
- The session identifier rotates on login.
- Logout invalidates the session; protected API access returns 401 afterward.
- No session cookie or token is exposed in application UI, logs, or error messages.

### UAT-AUTH-02 — Role and permission boundaries
1. As Cashier, open permitted POS, transaction, and order workflows.
2. Attempt Owner-only inventory completion and GrabFood payout.
3. Attempt an API action for which the Cashier has no permission.
4. Repeat with Owner and verify only explicitly Owner-authorized workflows become available.

Expected:
- UI visibility is not treated as authorization; server returns 403 for forbidden operations.
- A role or permission change takes effect on the next authorized request according to the server-side permission check.
- No forbidden write, audit event, payment, payout, or stock movement is created.

### UAT-AUTH-03 — Object access and identity spoofing
1. Create a transaction while authenticated as Cashier A.
2. As a user without transaction-view permission, request the transaction detail by ID.
3. Submit a transaction payload containing another `user_id`.
4. Inspect the persisted creator and API response.

Expected:
- Unauthorized object access is denied.
- Creator identity is derived from the authenticated server-side user, never the submitted `user_id`.
- Internal model fields and unrelated user attributes are not returned.

## 3. Offline POS workflow

### UAT-POS-01 — Catalog item and price integrity
1. As Cashier, select OFFLINE sales channel.
2. Add an active catalog product and choose quantity.
3. For a temperature-enabled drink, select HOT or ICED.
4. Attempt to alter the displayed price in the browser request before submission.
5. Submit and open the saved receipt.

Expected:
- The backend uses the active OFFLINE product price from the database.
- Client-submitted price changes do not affect the saved total.
- HOT/ICED is stored on the transaction item; it does not silently change price.
- Receipt item name, temperature, quantity, unit price, subtotal, and total match the saved transaction snapshot.

### UAT-POS-02 — Manual item
1. Add a manual food/snack item with name, quantity, and price.
2. Attempt to attach a catalog product ID or temperature to the manual item.
3. Submit and inspect the receipt and inventory.

Expected:
- Backend-calculated manual item subtotal/total is correct.
- Manual item remains distinguishable from catalog item.
- Manual item does not create recipe consumption or ingredient stock movement.

### UAT-POS-03 — Payment and duplicate submission
1. Create a positive-total OFFLINE transaction.
2. Pay with CASH using exact amount; repeat with excess cash and verify change.
3. Create another transaction and pay with QRIS or TRANSFER.
4. Try to submit payment again for an already-paid transaction.
5. Try a cash amount below the total and a non-cash request containing `cash_received`.

Expected:
- Cash received, amount due, and change are correct.
- Non-cash payment has no cash tender/change fields.
- Payment amount is derived from persisted transaction total, not client input.
- Duplicate payment is rejected; exactly one payment and one payment audit event remain.
- Invalid payment attempts leave transaction and payment records unchanged.

## 4. Kitchen and order lifecycle

### UAT-ORDER-01 — Valid status transitions
1. Create a NEW transaction.
2. Move it to PREPARING, then READY using an authorized role.
3. Attempt NEW directly to READY, PREPARING directly to COMPLETED, and CANCELLED back to PREPARING.
4. Attempt to cancel a paid order.

Expected:
- Only allowed state-machine transitions succeed.
- Generic status update cannot set COMPLETED.
- A paid transaction cannot be cancelled.
- Invalid transitions do not write a status-change audit event.

## 5. Owner inventory completion

### UAT-STOCK-01 — Actual ingredient consumption
1. Prepare a catalog product transaction with one or more transaction items.
2. Mark it PAID and READY.
3. As Owner, open the transaction history/completion workflow.
4. Enter actual ingredient quantities for each eligible catalog item; include HOT/ICED-specific quantities where applicable.
5. Submit completion and inspect stock balances, OUT movements, usage snapshots, and order status.

Expected:
- Only Owner can complete inventory consumption.
- The transaction must be READY + PAID and have a matching original payment.
- Ingredient balances decrease by exactly the submitted quantities.
- Usage snapshots preserve transaction item name, temperature, ingredient, quantity, unit, and movement reference.
- The order becomes COMPLETED in the same atomic operation.
- Audit event and inventory writes are committed together.

### UAT-STOCK-02 — Zero usage, invalid usage, and rollback
1. Complete a READY + PAID transaction with an explicit empty usage list.
2. Try zero/negative quantity, duplicate item/ingredient pair, manual item reference, and item ID from another transaction.
3. Try usage greater than available stock.
4. Retry completion after a successful completion.

Expected:
- Empty usage records an explicit zero-consumption decision and no OUT movement.
- Invalid usage and insufficient stock reject the entire operation.
- Failed operations do not change stock, create snapshots, or complete the order.
- Repeated completion is rejected and cannot deduct stock twice.

### UAT-STOCK-04 — Optional product recipe and temperature-specific suggestions
1. As Owner, configure a recipe for a catalog drink with HOT and ICED options. Use the same ingredient in both variants with different quantities.
2. Configure a recipe for a product without temperature options using the ALL variant.
3. Try a temperature key that does not belong to the product, a duplicate ingredient/temperature row, an inactive ingredient, and a quantity with more than 3 decimal places.
4. Confirm that saving, changing, or clearing a recipe does not change ingredient balances or create stock movements.
5. Create a READY + PAID transaction with multiple quantities of a recipe-enabled product and open the Owner completion workflow.
6. Verify the selected HOT/ICED variant is used and the per-unit recipe quantity is multiplied by the transaction item quantity.
7. Change a suggested amount, remove a suggestion, add a manual ingredient line, and confirm actual consumption. Repeat with a product that has no recipe and confirm manual entry or zero usage.

Expected:
- Only Owner can read/write recipes, including when route middleware is bypassed; the controller rechecks the persisted Owner role while holding the actor row lock.
- Recipe rows are unique per product, ingredient, and temperature key; variant keys must match product configuration.
- Only active ingredients and positive decimal quantities with at most 3 fractional digits can be configured.
- Recipe CRUD is audit logged and does not change inventory balances.
- Suggestions are read-only and use quantity_per_unit multiplied by transaction item quantity without floating-point arithmetic.
- Suggestions remain editable drafts; no stock is deducted until Owner submits completion.
- Completion revalidates transaction ownership, ingredient status, stock balance, and actual quantities on the server.
- Products without recipe templates remain valid and preserve manual/zero-usage workflows.
- Changing a recipe after a completed transaction never rewrites usage snapshots or refund restoration quantities.

### UAT-STOCK-03 — Supplier stock receipt and purchase cost
1. Sign in as a user with `inventory.view` and `inventory.stock.manage`.
2. Record a receiving document with a supplier name, supplier invoice number, received timestamp, and at least two distinct ingredients.
3. Verify the unit cost, line total, document total, ingredient stock balances, stock movement IN references, and audit event.
4. Submit the same supplier invoice again with different letter casing in the supplier name.
5. Resubmit an identical payload with the same idempotency key when no supplier invoice is available; verify the original receipt is returned and stock is not increased twice. Reuse that key with a changed quantity and verify HTTP 409.
6. Repeat with an inactive ingredient, duplicate ingredient line, quantity precision above 3 decimals, and a receipt that would exceed the DECIMAL(14,3) stock capacity.

Expected:
- The server derives the actor from the authenticated session and rechecks `inventory.stock.manage` under a user row lock.
- The backend recalculates monetary totals using integer minor units; browser-supplied totals or stock-before/after values are never trusted.
- Supplier invoice duplicates are rejected even when supplier-name casing differs.
- Identical retries are idempotent; key reuse with a changed payload returns HTTP 409.
- Receipt header, item snapshots, stock IN movements, ingredient balances, and audit log commit atomically.
- Invalid or over-capacity receipts leave no receipt, item, movement, audit, or partial stock write.
- Receipt details expose only allowlisted fields and preserve the name/unit/price snapshot at the time of purchase.

## 6. Refund and restoration

### UAT-REFUND-01 — Valid OFFLINE full refund
1. Create and pay an OFFLINE transaction.
2. Complete inventory consumption if applicable.
3. Record the stock balance and original usage snapshots.
4. As a user with refund permission, issue a full refund with a meaningful reason.
5. Inspect original payment, refund, restoration header, IN movements, usage restoration snapshots, and audit log.

Expected:
- Only a PAID OFFLINE transaction with a matching original payment can be refunded.
- Original payment evidence remains unchanged.
- Payment state becomes REFUNDED; order lifecycle remains unchanged (COMPLETED stays COMPLETED).
- Restored quantities exactly match immutable usage snapshots, not current product/recipe settings.
- Refund, stock restoration, payment-state update, and audit log commit atomically.

### UAT-REFUND-02 — Invalid and repeated refund
1. Attempt refund for unpaid and GRABFOOD transactions.
2. Attempt refund without a reason, with a mismatched original payment amount, and twice for the same transaction.
3. Attempt a restoration that would exceed the database stock capacity.

Expected:
- Invalid cases are rejected without partial writes.
- A transaction can be refunded only once.
- Failed restoration rolls back refund, payment status, stock movements, and audit event.
- Zero-consumption refund still records an explicit restoration decision and cannot be repeated.

## 7. GrabFood workflow

### UAT-GRAB-01 — Platform payment and payout
1. Create a GRABFOOD transaction.
2. Attempt to pay it with CASH/QRIS; verify rejection.
3. Record a valid GRAB_PLATFORM payment using the intended platform evidence workflow.
4. As Owner, record platform deduction and payout received.
5. Try payout with mismatched payment amount/method, deduction greater than total, and a duplicate payout.

Expected:
- GRABFOOD requires GRAB_PLATFORM payment evidence.
- Payout requires a matching transaction payment and Owner authorization.
- Net payout is calculated server-side; client cannot manipulate it.
- Payout is recorded once and audit metadata contains no credentials or unnecessary payment references.

## 8. Expenses, reports, and audit trail

### UAT-REPORT-01 — Expense CRUD and ownership
1. As a user with expense permissions, create an expense with category, date, amount, and optional notes.
2. Update it and verify list/detail results.
3. Attempt create/update/delete without the relevant permission.
4. Inspect API response for user/category payload fields.

Expected:
- Server validates amount, category, date, and permission.
- Unauthorized requests do not mutate records.
- Responses contain only allowlisted fields; no email or internal model attributes are exposed.
- Audit trail identifies the authenticated actor.

### UAT-REPORT-02 — Financial report reconciliation
1. Create representative OFFLINE and GRABFOOD sales.
2. Include paid, refunded, payout, and expense events on known dates.
3. Generate Owner report for a bounded date range.
4. Compare totals with transaction, payment, refund, payout, and expense source records.

Expected:
- Payment, refund, payout, and expense totals use their event timestamps, not unrelated transaction creation dates.
- OFFLINE and GRABFOOD totals are separated correctly.
- Refund and platform deduction are not double-counted as gross sales.
- Report range limit is enforced and report is Owner-only.

### UAT-AUDIT-01 — Audit evidence
1. Perform a transaction creation, payment, order status change, inventory completion, refund, and payout.
2. Open the audit activity view as an authorized Owner.
3. Inspect metadata and attempt access as a user without audit permission.

Expected:
- Each required event has the correct authenticated actor, entity, action, and timestamp.
- Sensitive credentials, tokens, cookies, and unnecessary personal data are absent.
- Unauthorized audit access is denied; audit history cannot be altered through ordinary user workflows.

## 9. Concurrency and idempotency acceptance

Run only on an isolated PostgreSQL staging database with synthetic records. Use two independent authenticated clients and synchronize requests so they reach the server at the same time.

- [ ] Submit two payment requests simultaneously for the same UNPAID transaction. Exactly one must succeed; exactly one payment row and one payment audit event may exist.
- [ ] Submit two refund requests simultaneously for the same PAID OFFLINE transaction. Exactly one must succeed; exactly one refund and one restoration header may exist.
- [ ] Submit two Owner completion requests simultaneously for the same READY + PAID transaction. Exactly one may create consumption; stock must be deducted once.
- [ ] Submit two transactions consuming the same ingredient simultaneously. Both must serialize correctly; final stock must equal initial stock minus both valid usages, or one request must fail cleanly if stock is insufficient.
- [ ] Submit a refund concurrently with another operation that changes the same transaction or ingredient. Verify lock ordering, final state, and absence of partial writes/deadlocks.
- [ ] Repeat each race test several times and preserve redacted request IDs, database row counts, stock balances, and server logs.

**Acceptance:** no duplicate financial or inventory event, no negative/overflow stock, no lost update, no partial commit, and no unhandled 500 response. Database lock primitive tests in CI are not a substitute for these simultaneous HTTP request tests.

## 10. Final sign-off

| Gate | Result | Evidence / defect |
|---|---|---|
| Authentication and permission | Not run | |
| Offline POS and payment | Not run | |
| Kitchen order lifecycle | Not run | |
| Owner inventory completion | Not run | |
| Product recipe configuration and suggestions | Not run | |
| Supplier stock receipt and cost snapshots | Not run | |
| Refund and stock restoration | Not run | |
| GrabFood payout | Not run | |
| Expenses and reports | Not run | |
| Audit trail | Not run | |
| HTTP concurrency and idempotency | Not run | |
| Browser/device responsiveness and accessibility | Not run | |
| Production deployment configuration | Not run | |
| Backup restore and monitoring | Not run | |

Release approval requires the responsible Owner/operator and engineering reviewer to sign off after staging execution. Any Critical/High finding, failed financial reconciliation, duplicate financial event, stock inconsistency, or unresolved data exposure blocks release.
