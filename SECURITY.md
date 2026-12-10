# Security and Production Release Gate

This document records the controls that are implemented in the repository and the deployment controls that must be verified by the operator. A green CI run is not, by itself, proof that a production deployment is secure.

## Implemented application controls

- Laravel session authentication through Sanctum with CSRF protection and session regeneration at login.
- Server-side role and permission checks on protected API routes and sensitive controller operations.
- `/api/me` returns only the authenticated user's effective permission slugs for UI visibility. Frontend permission state is never trusted by the API; protected endpoints re-check role/permission server-side, including positive inventory opening balances.
- Credentialed CORS with an explicit origin list from `CORS_ALLOWED_ORIGINS`, restricted HTTP methods, and the headers required by the SPA (including `X-XSRF-TOKEN` and `Idempotency-Key`).
- Response security headers on Laravel responses and Next.js responses.
- Next.js baseline CSP, clickjacking protection, MIME sniffing protection, referrer policy, permissions policy, and HSTS.
- Composer and npm dependency advisory checks in CI.
- GitHub Actions pinned to immutable commit SHAs; checkout credentials are not persisted.
- Backend tests, PostgreSQL integration tests, frontend lint/type-check/build, and a production-server response-header smoke test.

## Required production environment

Set and verify these values through the deployment secret manager, not committed files:

- `APP_ENV=production`
- `APP_DEBUG=false`
- A unique, securely generated `APP_KEY`; never reuse a key across environments.
- `SESSION_SECURE_COOKIE=true`
- `SESSION_HTTP_ONLY=true`
- `SESSION_ENCRYPT=true`
- `SESSION_SAME_SITE=lax` for same-site SPA/API deployments. If the architecture is genuinely cross-site, review the CSRF and cookie design before changing this.
- `CORS_ALLOWED_ORIGINS` must contain only the exact trusted frontend origins, including scheme and port where applicable.
- `SANCTUM_STATEFUL_DOMAINS` must contain only the exact SPA hostnames (and ports where applicable).
- `NEXT_PUBLIC_API_URL` must use HTTPS and point to the intended production API origin.
- Database credentials must belong to a dedicated application user with only the privileges required by the application. Do not deploy with a database superuser.
- Owner bootstrap credentials must be unique, supplied only at first provisioning, and removed from deployment configuration after the owner is created.

The Laravel production startup guard fails closed when any of the following is misconfigured: `APP_DEBUG`, a missing or cipher-incompatible `APP_KEY`, non-HTTPS `APP_URL`, insecure/unencrypted/non-HTTP-only session cookies, unsupported `SameSite=None`, wildcard/non-HTTPS CORS origins, or local development hosts in `SANCTUM_STATEFUL_DOMAINS`. An empty CORS origin list remains valid for an intentionally same-origin reverse-proxy deployment. For cross-subdomain SPA deployments, each distinct `SANCTUM_STATEFUL_DOMAINS` origin must exactly match an HTTPS CORS origin and `SESSION_DOMAIN` must cover both API and SPA hosts. Same-origin deployments may keep CORS origins empty and use a host-only session cookie.

Do not set `SESSION_DOMAIN` to a broad parent domain unless the frontend and API intentionally share that cookie scope. Prefer host-only cookies where the deployment topology permits.

## Edge, TLS, and proxy requirements

- Terminate TLS at a trusted ingress/load balancer and redirect HTTP to HTTPS.
- Enable HSTS at the trusted HTTPS edge for both frontend and API. Add `includeSubDomains` or `preload` only after every covered hostname is confirmed HTTPS-capable.
- Configure Laravel trusted proxies to the actual ingress addresses only. Never trust arbitrary client-supplied `X-Forwarded-*` headers.
- Restrict direct public access to application containers and database ports; expose only the intended ingress.
- Keep TLS certificates automated and monitor expiry.
- Verify the production response headers from the public hostname after deployment; the CI smoke test verifies the Next.js build locally, not the external ingress.

## Toolchain lifecycle follow-up

The current frontend lockfile still resolves `eslint@9.39.5`. The official ESLint support policy marks the v9 line End of Life from 6 August 2026; `npm audit` does not report unsupported release lines as vulnerability advisories. Upgrade the project to a supported ESLint v10 release and regenerate `frontend/package-lock.json` with npm, then rerun lint, type-check, production build, and CI before treating this maintenance item as closed. The installed `eslint-config-next@16.4.6` peer range accepts ESLint 10, but the complete lockfile must be resolved and verified rather than hand-edited.

Reference: https://eslint.org/version-support/

## CSP limitations and follow-up

The current static-compatible CSP permits `'unsafe-inline'` for scripts and styles to preserve the existing statically rendered/partial-prefetching application behavior. This is a baseline policy, not a strict nonce-based CSP. A strict nonce policy requires dynamic rendering and a documented performance/cache trade-off; do not switch to it without validating every route and deployment mode. Review browser console violations and the actual production resource origins before tightening or adding third-party sources.

## Data protection and operations

- Back up the database and verify restoration regularly; encrypt backups and restrict access.
- Set a documented retention period for authentication and audit logs. Avoid putting passwords, session IDs, access tokens, or CSRF tokens in logs.
- Restrict audit-log access to Owner accounts and protect log exports.
- Alert on repeated login failures, authorization denials, unusual payout/expense changes, database errors, and dependency/security-gate failures.
- Keep production debug pages and verbose error output disabled.
- Run migrations and seeders through a controlled release process; never run the owner bootstrap seeder with a reusable default password.
- Review dependency updates and regenerate lockfiles through CI; do not use unbounded dependency updates in production.

## Known frontend coverage gaps

The current Next.js route tree includes the owner dashboard, transactions, transaction history, inventory, and audit activity. Dedicated management pages for products, expenses, and detailed reports are not present. Their unavailable routes have been removed from the sidebars so the UI no longer sends users to 404 pages. Do not describe those management screens as implemented until end-to-end pages and permission-aware workflows exist.

## Release blockers

1. **Expense retention policy is unresolved.** The current DELETE endpoint writes an audit snapshot and then hard-deletes the expense row. That can remove the expense from historical dashboard totals and operational reports. Do not release financial reporting until the owner/accounting policy explicitly chooses hard deletion, voiding, or retained soft deletion and the API, UI, reports, and tests are aligned.
2. **Deployment controls are not verified from this repository.** TLS termination, trusted-proxy ranges, production secrets, database grants, backup restoration, monitoring, and public-edge headers must be checked in the actual hosting environment.
3. **CSP is baseline rather than strict.** Review the inline-script allowance and production resource inventory before treating CSP as a strict XSS control.
4. **Repository branch protection is not verified.** Confirm that the default branch requires the relevant CI checks, reviewed changes, and restricted direct pushes before merging or releasing. The GitHub connection used for this audit could not read the branch-protection settings.

## CI release gate

A release candidate must have all required CI jobs passing on the exact candidate commit, no unresolved Critical/High dependency advisories, no unmitigated Critical/High security findings, and documented acceptance for any residual risk. A Draft PR is not a release approval.
