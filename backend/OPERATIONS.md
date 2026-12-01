# LABOR_STATION — Production Operations & Release Gate

This runbook is part of the RSES PROMAX ULTIMATE release process. It describes required operator actions; it does not claim that a backup, restore drill, deployment, or production audit has already happened.

## 1. Production configuration gate

Before exposing the application:

- Set `APP_ENV=production`, `APP_DEBUG=false`, and a canonical HTTPS `APP_URL`.
- Generate and protect a unique `APP_KEY` in the deployment secret manager. Never commit it or reuse the CI test key.
- Set `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, and a deliberate `SESSION_SAME_SITE` policy.
- Set `SANCTUM_STATEFUL_DOMAINS` to the exact frontend hostnames (including non-default ports where relevant), with no localhost/loopback entries; set `CORS_ALLOWED_ORIGINS` to the exact HTTPS origins. The application rejects local development origins and stateful hosts in production. Never use a wildcard with credentialed requests.
- Set `NEXT_PUBLIC_API_URL` to the HTTPS API origin. It is public configuration, not a secret.
- Use a dedicated database principal with only the privileges required by the application. Run schema migrations using a separate deployment principal where operationally possible.
- For PostgreSQL production, use TLS with certificate verification (`DB_SSLMODE=verify-full`) and a trusted CA. Do not expose the database listener publicly; restrict ingress to application and operations networks.
- Keep owner bootstrap credentials in a secret manager. Run the owner seeder only as a deliberate one-time operation; remove the bootstrap secret from the runtime environment afterward.
- Use `LOG_CHANNEL=stderr` for container log collection or `daily` with a defined retention period; production defaults to `stderr` and `LOG_LEVEL=info` unless explicitly overridden. Ship logs to access-controlled centralized storage. Never log passwords, bearer tokens, session cookies, OTPs, payment secrets, or full sensitive request bodies.

## 2. Database backup procedure (PostgreSQL)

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

- [ ] CI is green on the exact candidate commit (backend tests, Composer audit, npm audit, lint, TypeScript, production build).
- [ ] Production configuration has been reviewed without exposing secrets.
- [ ] Database migrations have been rehearsed against a production-equivalent PostgreSQL version and a recent sanitized backup.
- [ ] Backup completion and a successful restore drill are evidenced.
- [ ] Owner/cashier authorization, object-level access, payment, refund, payout, and stock ledger regression tests pass.
- [ ] PostgreSQL audit-log append-only trigger and financial/stock check-constraint migrations are applied and verified with controlled UPDATE/DELETE, invalid-stock, and inconsistent-payout rejection tests using the production application database role.
- [ ] HTTPS, trusted proxy behavior, CORS, CSRF, secure cookies, HSTS, and database network restrictions are verified in the target environment.
- [ ] Centralized logs, alert routing, retention, access control, and incident ownership are configured.
- [ ] Rollback procedure and responsible operator are identified.
- [ ] No unresolved Critical or High security finding remains without a formally approved risk exception.

## 5. Current implementation notes

- CI currently validates migrations through the Laravel test suite using SQLite. This does not replace a PostgreSQL migration rehearsal.
- The application supports PostgreSQL configuration and defaults production PostgreSQL TLS to `require`; prefer explicit `verify-full` with the provider CA for hostname and certificate verification.
- The backup and restore commands above are operational instructions, not evidence that backups or restore drills have been executed.
- No deployment is authorized by this document. Merge, production migration, and deployment require explicit release approval.
