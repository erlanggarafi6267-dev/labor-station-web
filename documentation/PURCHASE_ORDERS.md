# Purchase Orders

## Purpose

Purchase Orders (PO) provide a controlled purchasing workflow between supplier planning and stock receiving. A PO is a financial and quantity commitment; creating or approving it does not increase inventory. Inventory changes only when a stock receipt is posted.

## Workflow

```text
DRAFT -> APPROVED -> PARTIALLY_RECEIVED -> RECEIVED
  |         |                |
  +---------+----------------+-> CANCELLED
```

- `DRAFT`: created and editable by users with `purchase_order.manage`.
- `APPROVED`: approved by a user with `purchase_order.approve`; becomes eligible for stock receiving.
- `PARTIALLY_RECEIVED`: one or more lines have been received, but at least one line still has a remaining quantity.
- `RECEIVED`: every purchase order line has been received in full.
- `CANCELLED`: no further receipt is permitted. Any quantities already received remain in inventory and history.

A draft can be updated only before approval. Approved and received documents are immutable except for receipt progress and cancellation of remaining quantities.

## Permissions

| Permission | Capability |
|---|---|
| `purchase_order.view` | List, search, view details, and read safe supplier/ingredient lookups |
| `purchase_order.manage` | Create/update drafts and cancel eligible orders; implicitly includes read |
| `purchase_order.approve` | Approve draft orders; implicitly includes read |

Approval is separate from draft management. Possessing manage does not grant approval. The backend reloads and locks the authenticated user before writes and verifies persisted permissions. Frontend checks only control visibility.

## Data and Calculation Rules

- PO number is generated server-side and is not client-controlled.
- Creation requires a UUID idempotency key bound to the creating user. Reusing the key with the same normalized payload by that same user returns the same document; payload changes or replay by another user are rejected with HTTP 409.
- Supplier ID and supplier-name snapshot are stored. Renaming a supplier later does not rewrite historical PO documents.
- Ingredient name and unit are stored as snapshots.
- Quantity is a positive decimal with up to 3 decimal places.
- Unit cost is Rupiah with up to 2 decimal places.
- Line totals and subtotal are calculated server-side using integer arithmetic to avoid floating-point money errors.
- Duplicate ingredient lines in one PO are rejected.
- Inactive suppliers and ingredients cannot be used for new POs.
- PO creation/approval does not mutate stock.

## Receiving Integration

Use `POST /inventory/receipts` with:

```json
{
  "idempotency_key": "a valid UUID",
  "purchase_order_id": 123,
  "supplier_invoice_number": "INV-2026-001",
  "received_at": "2026-12-03T09:00:00+07:00",
  "items": [
    {
      "purchase_order_item_id": 456,
      "quantity": "4.000"
    }
  ]
}
```

The backend:
1. Locks the purchase order and its lines.
2. Requires status `APPROVED` or `PARTIALLY_RECEIVED`.
3. Verifies every item belongs to that PO.
4. Rejects quantities greater than the remaining ordered quantity.
5. Derives supplier, ingredient, and unit cost from server-side snapshots. Client-supplied supplier name, ingredient ID, and unit cost are rejected in PO mode.
6. Locks ingredients and updates stock, stock movement, receipt, receipt items, received quantities, PO status, and audit events in one database transaction.
7. Changes status to `PARTIALLY_RECEIVED` or `RECEIVED` based on all PO line balances.

Multiple receipts are allowed for an approved PO. Each receipt has its own idempotency key and supplier invoice uniqueness rules. Cancelling a partially received PO preserves previous receipts and blocks further receiving. A supplier deactivated after PO approval may still be received against that already-approved PO; the historical supplier snapshot remains authoritative.

## Audit Events

- `CREATE_PURCHASE_ORDER`
- `UPDATE_PURCHASE_ORDER`
- `APPROVE_PURCHASE_ORDER`
- `CANCEL_PURCHASE_ORDER`
- `RECEIVE_PURCHASE_ORDER_STOCK`

Audit metadata records document IDs, status transitions, item counts, and totals, not supplier contact details.

## Regression Coverage

Tests cover idempotent creation, payload mismatch, draft-only updates, approval permission separation, inactive supplier/ingredient rejection, cancellation, partial and final receiving, over-receipt prevention, cross-order item reference rejection, price/supplier tampering, and preservation of legacy manual receipt idempotency.
