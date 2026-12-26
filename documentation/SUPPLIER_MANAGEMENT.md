# Supplier Management

## Scope

Supplier Management menyediakan direktori pemasok terdaftar dan menghubungkannya dengan penerimaan stok. Penerimaan lama tetap kompatibel: pemasok dapat dicatat sebagai nama manual, sedangkan pemasok terdaftar memakai `supplier_id` dan snapshot nama.

## Supplier Fields

- Name (required, max 150)
- Contact person (optional, max 150)
- Phone (optional, E.164)
- Email (optional, normalized to lowercase)
- Address (optional)
- Internal notes (optional)
- Active/inactive status
- Creator and timestamps

Email and phone have unique database constraints when supplied. Supplier records are deactivated instead of deleted so receiving history and foreign-key references remain intact.

## Permissions

| Permission | Capability |
|---|---|
| `supplier.view` | List, search, lookup active suppliers, and view operational details |
| `supplier.manage` | Create, update, activate/deactivate; does not implicitly grant read access |

Internal address and notes are returned only to users with `supplier.manage`. Read-only supplier viewers receive contact fields and receipt counts, not internal notes/address. Owner access follows server-side Owner policy.

All write operations reload and lock the authenticated user, verify the persisted permission, lock the supplier row for changes, and write an audit event in the same database transaction. Frontend permission checks are only for presentation; API authorization remains authoritative.

## API

All endpoints require Sanctum authentication.

| Method | Endpoint | Permission | Description |
|---|---|---|---|
| GET | `/suppliers` | `supplier.view` | Paginated search and status filter |
| GET | `/suppliers/lookup` | `supplier.view` | Active supplier ID/name options only |
| GET | `/suppliers/{id}` | `supplier.view` | Supplier detail with role-appropriate fields |
| POST | `/suppliers` | `supplier.manage` | Create supplier |
| PUT | `/suppliers/{id}` | `supplier.manage` | Partial update of supplier profile |
| PATCH | `/suppliers/{id}/status` | `supplier.manage` | Activate/deactivate supplier |

## Stock Receipt Integration

- `POST /inventory/receipts` accepts either `supplier_id` or a manual `supplier_name`, not both.
- When `supplier_id` is supplied, the backend locks and checks the supplier is active, then uses the canonical supplier name from the database. Client-supplied supplier names cannot override it.
- The receipt stores `supplier_id` and a supplier-name snapshot. Renaming a supplier later does not rewrite historical receipts.
- Invoice numbers are unique per registered supplier ID. Manual suppliers retain normalized-name invoice uniqueness for backward compatibility.
- Inactive suppliers cannot be used for new receiving records.
- Supplier records are not deleted through the API; deactivation preserves references and history.

## Audit Events

- `CREATE_SUPPLIER`
- `UPDATE_SUPPLIER`
- `ACTIVATE_SUPPLIER`
- `DEACTIVATE_SUPPLIER`

Audit metadata records changed field names or status, not submitted contact/address values.

## Regression Coverage

Tests cover CRUD authorization, explicit separation of read and manage permissions, email and phone uniqueness, email normalization, active-only lookup, internal field privacy, stock receipt linkage, canonical supplier names, and rejection of inactive suppliers.
