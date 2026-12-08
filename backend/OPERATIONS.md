# LABOR_STATION — Production Operations & Release Gate

This runbook is part of the RSES PROMAX ULTIMATE release process. It describes required operator actions; it does not claim that a backup, restore drill, deployment, or production audit has already happened.

## 1. Production configuration gate

Before exposing the application:

- Set `APP_ENV=production`, `APP_DEBUG=false`, and a canonical public HTTPS root `APP_URL`. Production rejects HTTP, local/private/reserved IP hosts, credentials, paths, query strings, and fragments. The Laravel Host allowlist is derived from this canonical URL.
- If the API is behind a reverse proxy or TLS-terminating load balancer, set `TRUSTED_PROXIES` to exact proxy IPs or the smallest known CIDR ranges. Wildcards and proxy hostnames are rejected. Leave it empty only when requests reach the application directly and no forwarded headers should be trusted. Verify the provider's actual proxy source addresses before enabling it.
- Generate and protect a unique `APP_KEY` in the deployment secret manager. Never commit it or reuse the CI test key.
- Set `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, and a deliberate `SESSION_SAME_SITE` policy.
- Set `SANCTUM_STATEFUL_DOMAINS` to exact public DNS frontend hostnames (including non-default ports where relevant), with no IP literals or local development suffixes; set `CORS_ALLOWED_ORIGINS` to exact public HTTPS origins. Production rejects IP literals, localhost, `.local`, `.test`, credentials, paths, query strings, and fragments. Never use a wildcard with credentialed requests.
- Set `NEXT_PUBLIC_API_URL` to the HTTPS API origin. It is public configuration, not a secret.
- Use a dedicated database principal with only the privileges required by the application. The runtime principal must not own protected tables or have DDL, TRUNCATE, trigger-disable, or schema-owner privileges. Run schema migrations using a separate deployment principal where operationally possible.
- For PostgreSQL production, use TLS with certificate verification (`DB_SSLMODE=verify-full`) and a trusted CA. Do not expose the database listener publicly; restrict ingress to application and operations networks.
- Keep owner bootstrap credentials in a secret manager. Run the owner seeder only as a deliberate one-time operation; remove the bootstrap secret from the runtime environment afterward.
- Use `LOG_CHANNEL=stderr` for container log collection or `daily` with a defined retention period; production defaults to `stderr` and `LOG_LEVEL=info` unless explicitly overridden. Ship logs to access-controlled centralized storage. Never log passwords, bearer tokens, session cookies, OTPs, payment secrets, or full sensitive request bodies.

## 2. Initial database seeding

After migrations, seed only canonical RBAC records:

\`\`\`bash
php artisan db:seed --class=DatabaseSeeder --force
\`\`\`

Create the initial Owner only when the one-time bootstrap values are present in the deployment secret store:

\`\`\`bash
php artisan db:seed --class=OwnerSeeder --force
\`\`\`

The generic DatabaseSeeder creates no demo/test accounts. Do not use \`User::factory()\` or a shared/default password in production. Bootstrap the first Owner deliberately, then remove the bootstrap secret from the runtime environment. Optional catalog/category seeders contain business sample data and should be reviewed and run only for an intentionally empty initial catalog; they are not part of routine production reseeding.

## 3. PostgreSQL financial and stock constraint preflight

Before applying the financial/stock integrity migration to an existing database, run read-only checks and resolve every returned row through an approved reconciliation process. Do not silently rewrite financial or stock history.

```sql
-- Inventory values must be non-negative.
SELECT id, name, current_stock, minimum_stock
FROM ingredients
WHERE current_stock < 0 OR minimum_stock < 0;

-- Every stored catalog price must be positive.
SELECT id, product_id, sales_channel, price
FROM product_prices
WHERE price <= 0;

-- Transaction totals must reconcile.
SELECT id, invoice_number, subtotal, discount, total
FROM transactions
WHERE subtotal < 0
   OR discount < 0
   OR discount > subtotal
   OR total <> subtotal - discount;

-- Item subtotal must match unit price multiplied by quantity.
SELECT id, transaction_id, unit_price, quantity, subtotal
FROM transaction_items
WHERE unit_price <= 0
   OR quantity <= 0
   OR subtotal::numeric <> unit_price::numeric * quantity::numeric;

-- Transaction item types and preparation temperatures must be canonical.
SELECT id, transaction_id, item_type, temperature
FROM transaction_items
WHERE item_type NOT IN ('CATALOG', 'MANUAL')
   OR (temperature IS NOT NULL AND temperature NOT IN ('HOT', 'ICED'));

-- Canonical transaction lifecycle states and sales channels.
SELECT id, invoice_number, sales_channel, order_status, payment_status, payout_status
FROM transactions
WHERE sales_channel NOT IN ('OFFLINE', 'GRABFOOD')
   OR order_status NOT IN ('NEW', 'PREPARING', 'READY', 'COMPLETED', 'CANCELLED')
   OR payment_status NOT IN ('UNPAID', 'PAID', 'REFUNDED')
   OR (payout_status IS NOT NULL AND payout_status NOT IN ('PENDING', 'PAID_OUT'));

-- Canonical payment methods and product channel configuration.
SELECT id, transaction_id, method FROM payments
WHERE method NOT IN ('CASH', 'QRIS', 'TRANSFER', 'GRAB_PLATFORM');

-- Payment methods must match their transaction sales channel.
SELECT p.id, p.transaction_id, p.method, t.sales_channel
FROM payments AS p
JOIN transactions AS t ON t.id = p.transaction_id
WHERE (t.sales_channel = 'GRABFOOD' AND p.method <> 'GRAB_PLATFORM')
   OR (t.sales_channel = 'OFFLINE' AND p.method = 'GRAB_PLATFORM');

SELECT id, product_id, sales_channel FROM product_prices
WHERE sales_channel NOT IN ('OFFLINE', 'GRABFOOD');

SELECT id, name, offline_status, grabfood_status
FROM products
WHERE offline_status NOT IN ('AVAILABLE', 'UNAVAILABLE')
   OR grabfood_status NOT IN ('AVAILABLE', 'UNAVAILABLE');

-- Payment amounts must be positive; populated cash details must reconcile.
-- Legacy cash rows with both cash fields NULL are retained because their
-- original tender details may predate the cash-detail columns.
SELECT id, transaction_id, method, amount, cash_received, change_amount
FROM payments
WHERE amount <= 0
   OR ((cash_received IS NULL) <> (change_amount IS NULL))
   OR (
       cash_received IS NOT NULL
       AND (
           method <> 'CASH'
           OR cash_received < amount
           OR change_amount <> cash_received - amount
       )
   );

-- Expenses and refunds must be positive.
SELECT id, amount FROM expenses WHERE amount <= 0;
SELECT id, amount FROM refunds WHERE amount <= 0;

-- Stock movements must reconcile with the recorded before/after balances.
- PostgreSQL deferred constraints now require every stock balance update to match the latest append-only movement and every new movement to continue the previous ledger balance at transaction commit. This protects new writes; it does not silently repair historical inconsistencies.
SELECT id, ingredient_id, type, quantity, stock_before, stock_after
FROM stock_movements
WHERE stock_before < 0
   OR stock_after < 0
   OR NOT (
       (type = 'IN' AND quantity > 0 AND stock_after = stock_before + quantity)
       OR (type = 'OUT' AND quantity > 0 AND stock_after = stock_before - quantity)
       OR (type = 'ADJUSTMENT' AND quantity >= 0 AND stock_after = quantity)
   );

-- Run the read-only append-order reconciler as well; this verifies every
-- movement link and the persisted current_stock against the final ledger row.
-- Resolve every chain break, arithmetic error, and current-stock mismatch
-- through the approved inventory reconciliation process before deployment.
php artisan inventory:reconcile-stock-ledger


-- GrabFood payout fields must reconcile with the gross transaction total.
SELECT id, invoice_number, total, platform_deduction, net_payout
FROM transactions
WHERE (platform_deduction IS NULL) <> (net_payout IS NULL)
   OR (
       platform_deduction IS NOT NULL
       AND (
           platform_deduction < 0
           OR platform_deduction > total
           OR net_payout < 0
           OR net_payout <> total - platform_deduction
       )
   );
```

Save the reviewed result counts and reconciliation sign-off with the migration change record. The migration intentionally fails if existing rows violate a new constraint; repair must preserve financial/stock auditability and be approved before retrying.

## 3. Database backup procedure (PostgreSQL)


Use a dedicated backup identity and a protected destination. Do not place dumps in the web root or commit them to Git.

Example custom-format backup:

```bash
umask 077
pg_dump --format=custom --no-owner --no-acl \
  --host="$DB_HOST" --port="$DB_PORT" \
  --username="$BACKUP_DB_USERNAME" --dbname="$DB_DATABASE" \
  --file="labor_station_$(date -u +%Y%m%dT%H%M%SZ).dump"
```

Operational requirements:

1. Supply credentials through a protected PostgreSQL password file or secret manager; do not put passwords in command arguments.
2. Encrypt the backup at rest using the organization's managed encryption/KMS process before off-host storage.
3. Transfer it to a separate, access-controlled backup location. Restrict read access and enable immutable retention/versioning where supported.
4. Record backup timestamp, database identity, schema migration version, checksum, encryption key reference, and operator in the backup inventory. Do not put secrets in the inventory.
5. Define and approve RPO, RTO, retention, and deletion policy with the business owner; do not infer them from this template.

## 3. Restore drill (isolated environment only)

Never test restoration over the live production database.

```bash
createdb --host="$RESTORE_DB_HOST" --username="$RESTORE_DB_USERNAME" labor_station_restore_check
pg_restore --exit-on-error --no-owner --no-acl \
  --host="$RESTORE_DB_HOST" --username="$RESTORE_DB_USERNAME" \
  --dbname=labor_station_restore_check \
  "path/to/verified-backup.dump"
```

After restore:

- Verify expected tables, migration history, row counts for critical ledgers, and referential integrity.
- Verify transaction/payment/refund/stock-movement relationships and representative audit history.
- Run application smoke tests against the isolated restored database.
- Record elapsed restore time and any gaps; compare against approved RTO/RPO.
- Securely dispose of the isolated restore database and temporary backup copies after sign-off.

A successful `pg_dump` or `pg_restore` command alone is not proof of recoverability. A documented restore drill is required before release approval.

## 4. Release gate

Release is blocked until all applicable items are evidenced:

- [ ] CI is green on the exact candidate commit (backend tests on supported PHP versions, Composer audit, npm audit, lint, TypeScript, production build, and PostgreSQL integrity checks).
- [ ] Default and release branches are protected: require pull requests, require all relevant CI checks, dismiss stale approvals, require conversation resolution, and prohibit force-push/deletion for normal contributors.
- [ ] Any credential ever committed to the public repository or its Git history has been rotated at the provider, and affected sessions/tokens have been revoked. History cleanup, if required, is coordinated separately and is never treated as a substitute for credential rotation.
- [ ] Production configuration has been reviewed without exposing secrets.
- [ ] Database migrations have been rehearsed against a production-equivalent PostgreSQL version and a recent sanitized backup.
- [ ] Backup completion and a successful restore drill are evidenced.
- [ ] Owner/cashier authorization, object-level access, payment, refund, payout, and stock ledger regression tests pass. `php artisan inventory:reconcile-stock-ledger` reports no chain breaks, invalid movements, or current-balance mismatches; every untracked opening balance is reviewed and signed off.
- [ ] PostgreSQL audit-log append-only trigger, financial/stock check constraints, canonical-state constraints, and payment-channel consistency triggers are applied and verified with controlled mutation/rejection tests using the production application database role.
- [ ] HTTPS, exact Host allowlisting, trusted proxy source addresses and forwarded-header behavior, CORS, CSRF, secure cookies, HSTS, and database network restrictions are verified in the target environment.
- [ ] Centralized logs, alert routing, retention, access control, and incident ownership are configured.
- [ ] Rollback procedure and responsible operator are identified.
- [ ] No unresolved Critical or High security finding remains without a formally approved risk exception.

## 5. Current implementation notes

- CI currently validates migrations through the Laravel test suite using SQLite. This does not replace a PostgreSQL migration rehearsal.
- The application supports PostgreSQL configuration and defaults production PostgreSQL TLS to `require`; prefer explicit `verify-full` with the provider CA for hostname and certificate verification.
- The backup and restore commands above are operational instructions, not evidence that backups or restore drills have been executed.
- The repository history contains an earlier hardcoded Owner bootstrap password on the default branch. Treat it as compromised: rotate any matching credential, revoke affected sessions/tokens, and do not reuse it. The current engineering branch uses explicit one-time `OWNER_SEED_*` configuration, but that does not rewrite or remediate the default branch history by itself.
- Branch protection is a repository-level control and must be enabled by a repository administrator; a green workflow alone does not prevent direct pushes or force-pushes.
- No deployment is authorized by this document. Merge, production migration, and deployment require explicit release approval.
