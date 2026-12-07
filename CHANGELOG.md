# Changelog

All notable changes to the hosted·ai WHMCS module are documented in this file.

This project follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [3.0.1] - 2026-12-07

> Security hardening release. It is the outcome of an internal
> security review of the module (December 2026). It tightens how client single sign-on
> identifies the hosted·ai user, how billing reacts to platform errors, and how the
> crons run on the server. **Three upgrade steps** are required; see
> [Upgrading to this release](docs/ADMINISTRATOR_GUIDE.md#upgrading-to-this-release).

### Security
- **Single sign-on is bound to the provisioned identity.** The client-area Login button
  now signs in the hosted·ai user that was linked to the service at provisioning, and
  stays in the scope of that service's team (`POST /login-link`, platform 3.0+).
  Previously it followed the client's WHMCS profile email, which clients can edit.
  - On platforms before 3.0, `/create-otl` is used only after the module confirms that
    the user is an active member of the team.
  - Existing services are linked on their first Login click, to the team member who
    was created together with the team, when that member's email matches the client's.
- **Linking existing hosted·ai accounts requires proof of ownership.** When the client's
  email already belongs to a hosted·ai account, provisioning links it only if the
  client's WHMCS email is verified, or the same account is already linked to another of
  their services. Otherwise provisioning stops with a clear message and the new team is
  removed. A failed removal is retried by the hourly cron.
- **Sub-users and services moving between clients.** WHMCS sub-users need the *Perform
  Single Sign-On* permission to use Login. A service moved to another client must have
  its hosted·ai identity re-assigned by an admin before Login works.
- **Login endpoint hardening.** The endpoint requires the session CSRF token, and the
  fallback login URL comes from the product configuration.
- **Safer API calls and logs.**
  - API requests no longer follow HTTP redirects, so the API key is only sent to the
    configured host.
  - Login tokens and passwords are masked in the WHMCS module log.
  - Client-area templates escape all dynamic values, and error pages show a generic
    message.
- **Least-privilege crons.** Both crons now run as a non-root account and refuse to
  start as root. Their locks live in a private directory of the cron user (`0700`),
  never in the shared `/tmp`. The monthly cron also takes a lock, so overlapping
  schedules cannot raise duplicate invoices.

### Fixed
- **Suspend and terminate failures are retried.** If the platform rejected a suspend or
  terminate, the crons previously recorded it as done. For prepaid services this could
  pause hourly billing while the team kept running. Both crons now record the action
  only after the platform confirms it, and retry on the next run. The `InvoicePaid` hook
  keeps the service flagged when unsuspend fails, so the next payment retries.
- **`deploy.sh` takes real backups and sets the right owner.** It now backs up every file
  it replaces. Deployed files get the owner of the WHMCS code (`init.php`), never a
  web-server account.

### Upgrade notes
1. Run both crons as a **non-root** account that can read WHMCS, normally the WHMCS site
   user. From the root crontab, use `runuser -u <cron-user> -- php …`. Started as root,
   the crons exit with `refusing to run as root`.
2. Turn on **Email Verification** in WHMCS (General Settings → Security).
3. Make sure the module, cron and hook files belong to the site user, not `www-data`
   (`deploy.sh` does this), and remove the old lock directory: `rm -rf /tmp/hostedai-*`.

Recommended:
- Give *Perform Single Sign-On* to the sub-users who should use Login.
- Restrict the module's API key to the WHMCS server IP.

The module creates its new tables and columns automatically (`mod_hostedai_identity`,
`mod_hostedai_cleanup`, `mod_hostdaiteam_details.hai_email`). No manual migration is
needed, and downgrading leaves them unused.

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
