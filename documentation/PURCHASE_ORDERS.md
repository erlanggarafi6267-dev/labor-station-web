# Purchase Order Management

## Scope

Purchase Orders manage planned purchases from registered suppliers and connect approved purchase orders to one or more stock receipts. Receiving may be partial; stock is increased only when a stock receipt is committed.

## Lifecycle

`DRAFT -> APPROVED -> PARTIALLY_RECEIVED -> RECEIVED`

A DRAFT may be edited. Only an approver with the dedicated permission may approve it. DRAFT, APPROVED, and PARTIALLY_RECEIVED orders may be cancelled; prior receipts and received quantities remain immutable. CANCELLED and RECEIVED orders cannot receive additional stock.

## Permissions

| Permission | Capability |
|---|---|
| `purchase_order.view` | List, search, view details, and retrieve active supplier/ingredient lookups |
| `purchase_order.manage` | Create/update drafts and cancel eligible orders |
| `purchase_order.approve` | Approve a DRAFT order |
| `inventory.stock.manage` | Receive stock against an approved purchase order |

`purchase_order.manage` and `purchase_order.approve` include read access to the orders required for those workflows, but neither grants the other action. PO-linked receiving requires both `inventory.stock.manage` and `purchase_order.view`; manual stock receipts require `inventory.stock.manage`. Backend routes and controller transactions verify persisted user permissions; frontend checks are presentation only.

## Integrity Controls

- Purchase order creation uses an idempotency UUID and canonical request hash. Reusing a key with a different payload returns HTTP 409.
- Supplier and ingredient records are reloaded and locked before creation or update. Inactive suppliers and ingredients cannot be ordered.
- Item names and units are immutable snapshots.
- Quantities use fixed 3-decimal integer-milli arithmetic; monetary values use integer cents before persistence.
- Approval records the approver and timestamp.
- Receipt requests identify a purchase order and its item IDs. The server derives supplier identity, ingredient, and unit cost from locked purchase order records; client overrides are rejected.
- Receipt quantities cannot exceed the remaining ordered quantity. The purchase order row and item rows are locked so concurrent receiving attempts serialize.
- PO-linked receiving is rejected before foreign-ID validation unless the operator has explicit purchase order read access. The server also blocks receiving when an ingredient's live unit no longer matches the PO's immutable unit snapshot.
- Partial receipts update received quantities and order status atomically with stock ledger movements, ingredient balances, receipt rows, and audit events.
- Receipt idempotency also uses a canonical request hash; mismatched payload replay returns HTTP 409.
- Cancelling a partially received order preserves historical receipts and quantities but prevents further receiving.
- PostgreSQL constraints enforce valid status, quantity, and cost ranges.

## API

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| GET | `/purchase-orders/lookups` | `purchase_order.view` | Active suppliers and ingredients |
| GET | `/purchase-orders` | `purchase_order.view` | Search/filter/paginate |
| GET | `/purchase-orders/{id}` | `purchase_order.view` | Order detail |
| POST | `/purchase-orders` | `purchase_order.manage` | Create DRAFT |
| PUT | `/purchase-orders/{id}` | `purchase_order.manage` | Update DRAFT |
| PATCH | `/purchase-orders/{id}/approve` | `purchase_order.approve` | Approve DRAFT |
| PATCH | `/purchase-orders/{id}/cancel` | `purchase_order.manage` | Cancel eligible order |
| POST | `/inventory/receipts` | `inventory.stock.manage` | Receive against PO or manual supplier |

## Regression Coverage

Feature tests cover draft creation and update, idempotency replay/conflict, independent view/manage/approve permissions, inactive supplier/ingredient rejection, approval, cancellation, partial/final receiving, over-receiving, cross-order item references, client price/supplier tampering, and preservation of received history.
