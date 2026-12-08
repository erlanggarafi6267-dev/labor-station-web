# Inventory Flow — LABOR_STATION

## 1. Stock movement model

The inventory balance is stored on `ingredients.current_stock` using `DECIMAL(14,3)`. Every balance change must be performed through the inventory movement endpoint; ingredient update requests do not accept a stock balance.

Supported movement types:

| Type | Meaning | Quantity interpretation |
|---|---|---|
| `IN` | Stock received | Amount added |
| `OUT` | Stock issued or consumed | Amount removed |
| `ADJUSTMENT` | Physical stock count correction | Final counted balance |

All calculations use integer thousandths in the application to avoid floating-point drift. The database precision ceiling is 99,999,999,999.999.

## 2. Movement endpoint

```http
POST /api/inventory/{ingredient_id}/movements
Idempotency-Key: 123e4567-e89b-42d3-a456-426614174000
Content-Type: application/json
```

Request body:

```json
{
  "type": "IN",
  "quantity": "2.500",
  "reason": "Purchase delivery reference"
}
```

The request requires an authenticated user with `inventory.stock.manage` and a UUID idempotency key.

## 3. Atomic write and retry behavior

Within one database transaction, the server:

1. Reserves the idempotency key for the authenticated user.
2. Locks the ingredient row.
3. Verifies the ingredient is active and validates the resulting stock balance.
4. Updates `ingredients.current_stock`.
5. Creates the `stock_movements` ledger row.
6. Creates the central `RECORD_STOCK_MOVEMENT` audit event.
7. Links the idempotency record to the created movement.

If any write fails, the entire operation rolls back.

The unique constraint on `(user_id, idempotency_key)` prevents duplicate stock mutations on retries. Reusing a key with the same user, ingredient, and validated payload replays the original movement with HTTP 201 and `Idempotency-Replayed: true`. Reusing it with a different ingredient or payload returns HTTP 409 with `IDEMPOTENCY_KEY_PAYLOAD_MISMATCH`. The first successful request returns `Idempotency-Replayed: false`.

The frontend retains the key for the same pending form payload in the browser session so a retry after a lost response cannot add or subtract stock twice. Changing the ingredient or movement payload generates a different key.

## 4. Audit and history

The stock movement ledger records:

- Ingredient and authenticated actor
- Movement type and quantity
- Stock before and after
- Reason and movement timestamp

The central audit log records the same movement identity and before/after stock values. Both records are committed atomically with the ingredient balance update. Replayed requests do not create another ledger row or audit event.

## 5. Operational notes

- A stock adjustment quantity is the final physical count, not the difference.
- Inactive ingredients cannot receive stock movements.
- Stock cannot be reduced below zero.
- The server rejects a result above the database decimal capacity.
- Idempotency records currently have no automatic expiry. Define a retention policy before adding cleanup.
- Database integration tests cover SQLite and PostgreSQL. They do not replace production concurrency/load testing.
