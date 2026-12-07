# Changelog

All notable changes to the hosted·ai WHMCS module are documented in this file.

This project follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Security
- **Login button could sign a client in as another hosted·ai user.** `ajax.php` sent the client's current WHMCS email to `/create-otl`, which issues a token for any existing user with that email. A client could set their WHMCS profile email to another platform user's address and sign in as that user. The module now stores the hosted·ai email at provisioning (`mod_hostdaiteam_details.hai_email`) and signs in through the team-scoped `/login-link` (platform 3.0+), which accepts only active members of the service's team. On platforms without `/login-link`, `/create-otl` is used only after the module confirms that the email is an active member of the team. Services created before this release bind on their first login, and only to the one active team member who was created together with the team (invited within 10 s of the team's creation) and whose email matches the client's. If there is no such member, or the service was moved to another client, login is refused until an admin sets `hai_email` and `uid` in `mod_hostdaiteam_details`.
- **Ordering with someone else's email linked their existing hosted·ai account.** `POST /team` silently adds an existing platform user with the member email as an active team_admin, so a client who registered in WHMCS with another person's email got a sign-in as that person. `CreateAccount` now links an existing account only when the client has proven they own the email: another of their services is already bound to it, or the account owner's WHMCS login email is verified. Otherwise the new team is suspended and deleted, and provisioning fails with a clear message. **Upgrade step:** enable WHMCS email verification (General Settings → Security) so existing hosted·ai users can buy through WHMCS.
- WHMCS sub-users need the "Perform Single Sign-On" (`productsso`) permission to use the Login button. Before this, any user on the client account could sign in as the account owner's hosted·ai user.
- `ajax.php` now requires the session CSRF token. The fallback login URL comes from the product config instead of the request.
- `curlCall()` no longer follows redirects. curl re-sent the `x-api-key` header to the redirect target, including another host or plain http.
- Login tokens and password fields are masked in the WHMCS module log.
- `error.tpl` and the `manage.tpl` attributes are escaped. The client-area error page shows generic text instead of the exception message.

- **Crons refuse to run as root.** `hostedai_cron.php` and `hostedai_hourly_cron.php` exit with an error when started as root: they load WHMCS code that the web user can modify, so a root cron turned any WHMCS compromise into root. **Upgrade step:** run both crons as the WHMCS site user (see README, "Cron jobs"); `HOSTEDAI_ALLOW_ROOT=1` overrides this, but do not use it in production.
- Cron locks live in the cron user's home (`~/.hostedai-locks/`) or `HOSTEDAI_LOCK_DIR`, never in the shared `/tmp`, and the lock directory must be a private (0700) directory owned by the cron user, otherwise the cron aborts. Another local user can no longer pre-create it to stop billing. The monthly cron now takes its own lock, so overlapping runs (a Plesk task and a system cron) cannot raise duplicate invoices.
- `deploy.sh` now really backs up the files it replaces (it reported every file as "new" when the docroot was not readable without sudo) and sets their owner to the WHMCS site user.

### Fixed
- **A failed suspend left the team running and unbilled.** Both crons set `suspended_reason` and logged "Suspended" even when `ModuleSuspend` failed. For prepaid services, `balance_zero` then stopped hourly billing while the team kept running, and the suspend was never retried. Both crons now record a suspend or terminate only after it succeeds; a failure is logged and retried on the next run. The `InvoicePaid` hook keeps `balance_zero` when `ModuleUnsuspend` fails, so the next payment retries.

## [3.0.0] - 2026-12-04

> Module release for platform **3.0 (Dione)**: the module version now tracks the platform major/minor again. WHMCS 2.4.4 cannot suspend teams on Dione (see Fixed), so Dione panels need this release. `HOSTEDAI_MODULE_VERSION` was still `2.4.3` after the 2.4.4 release; it now reads `3.0.0`.

### Fixed
- **Suspend works again on platform 3.0 (Dione)** — `Helper::suspendHostedaiTeam()`, `unsuspendHostedaiTeam()` and `terminateHostedaiTeam()` passed `''` as the request data. `curlCall()` json-encodes any non-empty-looking value (`count((array) '')` is 1), so these calls sent the body `""` — a JSON string, not an empty body. Platform 2.5 ignored it; the Dione user API parses the suspend body and refuses `""` with HTTP 400 code `12530014`, so a team was never suspended (non-payment, zero wallet balance) and unsuspend then failed with "team is already active". The three calls now pass `null`, which sends an empty body. Verified on the sandbox against a Dione panel: the module test suite went from 72 passed / 6 failed to 77 passed / 1 failed (the remaining failure is an unrelated expired test token), the same result as against platform 2.5.

## [2.4.4] - 2026-08-10

### Fixed
- **Team members list no longer silently empties out** — `Helper::getTeamMembers()` requested `page=1`, the old 1-based first page. The platform's team-members pagination is now 0-based (page=0 is first); `page=1` still returns HTTP 200 but with `members: null` for any team with itemsPerPage (50) or fewer members, so the client-area member table went blank with no error. Switched to `page=0`, which returns the first page under both the old and new pagination scheme.

## [2.4.3] - 2026-07-11

### Fixed
- **Prepaid: suspend when the wallet can no longer cover an hour** — previously a prepaid service with an insufficient wallet was **never suspended** and ran for free while unpayable invoices piled up hourly. WHMCS `ApplyCredit` is all-or-nothing, so a full hourly charge against a short balance failed entirely: the balance never reached the min-balance floor and the `balance ≤ min` suspend never fired. Now `Helper::createAndPayHourlyInvoice()` checks the balance first and returns `insufficient` (creating no invoice) when it can't cover the hour, and the hourly cron suspends on that signal (prepaid has no day-based grace). It also reports the real payment outcome instead of logging a "Deducted" success when `ApplyCredit` actually failed.

### Changed
- **Clearer product config labels** — mode-specific Module Settings fields are now prefixed with their mode so it's obvious in the WHMCS UI which billing mode they apply to: `[Monthly] Suspension Days` / `[Monthly] Termination Days` and `[Prepaid] Min Wallet Balance` / `[Prepaid] Initial Wallet Credit` / `[Prepaid] Initial Credit Mode` / `[Prepaid] Auto Top-Up Threshold` / `[Prepaid] Auto Top-Up Amount`. Descriptions spell out that the day-based fields are monthly-only and prepaid suspends by wallet balance. (Display text only — config-option positions and stored values are unchanged.)

## [2.4.2] - 2026-07-11

> Module-only patch on top of platform **2.4.1** (ariel_1) — no API/platform change; the third digit tracks module iterations under SemVer.

### Documentation
- Documented the **WHMCS 9.0 / PHP 8.2+ requirement**. WHMCS 9.0 dropped PHP 8.1, so a cron left on PHP 8.1 fails silently with `cannot be run by the ionCube Loader … PHP 8.1` and stops billing. Updated the Administrator Guide requirements (WHMCS 8.x–9.x; PHP 8.2/8.3/8.4 on 9.0; ionCube Loader must be enabled for the **CLI** SAPI, not just the web server), added a "use the right PHP binary" note with a verify command (`php -r 'require ".../init.php"; echo "OK";'`) to the cron-setup step, and added a troubleshooting entry for the ionCube error. README cron example carries the same note. Sourced from the official [WHMCS 9.0 system requirements](https://docs.whmcs.com/9-0/installation-guide/system-requirements/).

## [2.4.1] - 2026-07-10

### Added
- **Prepaid wallet billing mode** — per-product `Billing Mode` (`monthly` or `prepaid`). In prepaid, hourly usage is deducted from the client's WHMCS credit balance (the wallet) via an auto-paid micro-invoice.
- **Wallet funding at signup** — `Initial Wallet Credit` on provisioning: `grant` seeds the wallet for free (trials/demos), or `invoice` raises an Add Funds invoice the client pays to activate.
- **Auto top-up** — when the wallet drops below a configurable threshold, an Add Funds top-up invoice is raised automatically (deduped per client).
- **Low-balance email alerts** — warn the client when the wallet nears the minimum threshold, at most once per 24 h (auto-creates the email template).
- **Auto-suspend / auto-unsuspend** — the service is suspended when the wallet reaches the minimum balance and automatically unsuspended when a payment brings it back above the threshold (`InvoicePaid` hook).
- **Wallet & Billing admin tab** — live wallet balance, thresholds and timestamps in the WHMCS service view, plus switching billing mode without touching the database.
- **Client-area wallet widget** — prepaid clients see balance, minimum, low-balance and suspension status in the portal.
- **Currency-mismatch warning** — both crons log a warning when the hosted·ai API bills in a different currency than the client's WHMCS currency (WHMCS has no per-invoice currency, so amounts follow the client — the client's currency must match the pricing policy).
- Deploy/rollback scripts (`deploy/deploy.sh`, `deploy/rollback.sh`) with server-side backups.

### Changed
- Added inline help text to the product's Module Settings options, and marked "No. of Suspension/Termination Days" as monthly-mode-only.

### Security
- Crons are now CLI-only: `hostedai_cron.php` and `hostedai_hourly_cron.php` reject any non-CLI (HTTP) invocation with 403 before bootstrapping. Previously they were executable over an unauthenticated HTTP GET, allowing anyone to trigger billing/suspension.
- OTL login endpoint (`lib/ajax.php`) now enforces authentication and service ownership and derives the client email server-side instead of trusting the request body (fixes an IDOR).
- Escaped API-sourced values in the client area (`manage.tpl`: team member email/role/status, resource-type keys/values) and the admin service tab (`$used`/`$aval`) to prevent stored XSS from hosted·ai team data.
- Sanitized module logging (no API token / PII in logs) and enforced SSL certificate verification on API calls.
- Hardened the hourly cron lock: it now lives in a private per-install `0700` directory instead of a predictable world-writable `/tmp` path (which a local user could squat to silently stall billing), and a lock-open failure now exits with an error instead of masquerading as "already running".

### Fixed
- **Per-instance compute is now billed in full — Resources + Services + PCI — instead of Resources only.** Both crons previously billed the API's per-instance `total_cost`, which the live API confirms is **Resources-only**: it omits the service-policy (Service) fee and PCI/GPU-card cost, so every instance was under-billed by its Service/PCI amount (verified: `total_cost` 18.30 vs. the platform's actual per-instance charge 26.43 = Resources 18.30 + Services 8.13). The crons now bill the full per-instance breakdown (`Helper::sumInstanceResourceCost`), which reconciles exactly with the platform's per-instance `total_billing` and the user-panel figure.
- **Hourly billing is now aligned to the clock hour, and no longer over-bills by one minute.** Two problems, one fix: (1) the billing API counts the requested window inclusive of both endpoints — a nominal *W*-minute window is billed as *W+1* minutes — so the old full 3600 s window billed 61 minutes and over-charged ~1.67 %/hour (e.g. €26.43 where the user panel shows €26.00 for the same hour); (2) the window was *rolling* (`now−3600 … now`), tied to when the cron happened to fire, so an invoice line never matched a user-panel per-hour cell and scheduler jitter could drop or double-bill boundary minutes. The cron now bills the **previous complete UTC clock hour** as `HH:00 … HH:59` (end = start + 3540 s, so the inclusive count lands on exactly 60 minutes) and skips via an **hour-keyed idempotency guard** (`last_billed_at >= billedHourKey`) instead of the old time-since window — so each clock hour is billed exactly once regardless of when or how often the scheduler runs, and the invoice line equals the panel's heat-map cell to the cent. Verified live: the aligned window returns 26.0000 for the previous full hour (a 3600 s span would return 26.4333).
- Prepaid hourly billing now charges **shared storage, GPUaaS-pool and team-level (team_metrics) usage**, not just per-instance compute — previously those accrued on the platform but were never billed in prepaid mode. The hourly invoice is now **itemized** — a separate line per cost category (compute / shared storage / GPUaaS pool / team resource usage).
- Overdue automation no longer terminates (deletes) a team when "No. of Termination Days" is blank. Day-counts are now validated as numbers; a blank value skips the service instead of coercing to an always-true comparison.
- Overdue termination now only applies to a service that is already suspended — an Active overdue service is suspended first, then terminated on a later run (never destroyed in one step).
- Added an idempotency guard to the monthly cron: a service already invoiced in the current month is skipped, preventing duplicate invoices on a re-run.
- VM / KVM instances are no longer billed at $0 — the API omits per-instance `total_cost` for VM-nature instances, so both crons compute the amount from `Helper::sumInstanceResourceCost()` (Resources + Services + PCI across intervals, excluding the roll-up `total_cost`) for every instance, pod or VM alike.
- Per-instance itemized invoice descriptions — both crons now list the full cost breakdown per instance (data-driven from `Helper::instanceCostBreakdown()`): each `Resources` category (CPU, RAM, GPU, vRAM, TFlops, disk, public IP, …) plus a `Service` line (service-policy fee) and a `PCI (GPU card)` line when present, reconciling with the billed amount.
- Shared-storage costs are now invoiced: the cron descends into the `intervals` structure to read cost/hours (previously read at the wrong level, so shared storage was never billed).
- Product upgrade/downgrade (ChangePackage) no longer reports a false error when a policy is unchanged (the resource endpoint returns 400 "already linked" for a no-op), and now surfaces the real API message on genuine failure.
- ChangePackage now propagates all five policies (pricing, resource, service, instance-type, image) instead of only pricing + resource, so an upgrade to a product with different policies actually applies them.
- Prepaid: a service already suspended for zero balance is no longer billed each hour (avoids lingering unpayable invoices); the balance check still runs.
- GPUaaS-pool invoice description reads the correctly-spaced `"Subscription Rate"` / `"Ephemeral Storage"` keys (were showing $0.00; the billed total was already correct).
- Billing windows are built in UTC (`gmdate`/`gmmktime`) to match the `timezone=UTC` API parameter, fixing over/under-billing when the WHMCS server is not on UTC.
- CreateAccount is now atomic — the upstream hosted·ai team is rolled back if the local WHMCS writes fail, avoiding an orphaned team.
- Each cron binds to the service's own hosted·ai server (multi-cluster) instead of falling back to the first enabled server, which billed against the wrong cluster.
- Team-level GPUaaS consumption (`team_metrics`) is now billed in the monthly cron (sourced from the detailed team-billing endpoint).
- Admin billing-mode switch reads `billing_mode_switch` from `$_REQUEST` so the Wallet & Billing tab save works.
- Raised curl timeout to 30 s for slower write operations; unified Helper return values and stopped fabricating API responses (success is determined by the HTTP code); deduped a redundant API call; fixed TestConnection undefined variables; removed a dead CDN script.

## [2.4.0] - 2026-06-16

### Changed
- Adapted team creation payload to ariel API: policy IDs now nested under `general` object with `has_general_policies: true` flag (breaking change in `POST /api/team`)

## [2.2.0] - 2025-03-12

### Changed
- Adapted module to updated hosted·ai API format (datetime format, timezone, response structure)
- Adapted billing endpoints to titan API changes
- Removed Role dropdown from product settings (now set automatically)

### Fixed
- OTL login button path in client area
- Pre-onboard for new users so OTL login works immediately
- Team name uniqueness by appending service ID
- Helper fallback was selecting disabled servers
- curlCall parameter order in billing/update methods
- Cron billing adapted to new API resource structure

## [2.1.0] - 2025-02-XX

### Added
- One Time Login (OTL) support for seamless user authentication
- Server group support for multi-server environments

### Fixed
- AJAX endpoint WHMCS initialization issue
- Removed unnecessary 100MB.bin file

## [2.0.0] - 2025-01-XX

### Added
- Shared storage and ephemeral storage billing
- GPUaaS pool cost tracking and invoicing
- Multi-currency support for WHMCS invoices
- Hours:minutes formatting for billing time displays

### Fixed
- PCI device invoice amount calculation
- Resource overview alignment in WHMCS admin area
- Login URL concatenation in templates
- PHP syntax error in hostedai_cron.php

### Security
- Disabled debug mode and sanitized logging for production

## [1.1.0] - 2024-XX-XX

### Added
- Pricing policy and resource policy updates on product upgrade/downgrade
- API token hidden in service edit view

### Fixed
- Test connection functionality
- Resource limit display (was showing unlimited despite policy restrictions)

## [1.0.0] - 2024-XX-XX

### Added
- Initial release
- Team provisioning (create, suspend, unsuspend, terminate)
- Server connection and API token authentication
- Product configuration with pricing, service, image, resource, and instance type policies
- Client area with resource overview and login link
- Admin area with resource usage display
- Basic billing cron for usage-based invoicing
