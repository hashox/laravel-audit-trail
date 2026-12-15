# ADR 0001 — PHP, Laravel, and Database Support Matrix

- **ID:** ADR-0001
- **Status:** Accepted
- **Date:** 2026-11-24
- **Amended:** 2026-12-15 (Laravel 11 was added as best-effort and withdrawn the same day after CI evidence — see §1.1)
- **Ticket:** AT-001 (Release v1.0, Priority P0)
- **Source requirements:** src.txt §17 (COMP-1, COMP-2, COMP-3, COMP-4), §20 (TEST-1–TEST-4)
- **Supersedes / blocks:** blocks package scaffolding (`composer.json` `require` block and CI workflow)

## Context

The specification (§17) states compatibility targets qualitatively: "latest stable
Laravel and reasonably recent supported versions" (COMP-1), a *recommendation* of
"PHP 8.2 or newer" (COMP-2), and "common Laravel databases" MySQL, MariaDB,
PostgreSQL, SQLite with "JSON column support required for full features" (COMP-3).
COMP-4 scopes the frontend to Blade views with Tailwind/Bootstrap themes.

Before scaffolding the package we must resolve these into exact, testable
constraints. Package versions are commitments: once published, dropping support is
a breaking change for consumers, and claiming support for untested combinations is
worse than claiming nothing. All version facts below were verified on 2026-11-24
against laravel.com release notes and the endoflife.date Laravel/PHP trackers.

## Decision

### 1. Supported framework and runtime versions

| Component | Decision | Composer constraint (at scaffolding) |
| --- | --- | --- |
| Laravel | **Laravel 13** (latest stable, 13.43.0) and **Laravel 12** (previous major) | `"laravel/framework": "^12.0 \|\| ^13.0"` |
| PHP | **PHP 8.3, 8.4, 8.5** — the intersection of what both supported Laravel majors run on and what Laravel 13 permits | `"php": "^8.3"` |

#### 1.1 Laravel pairing (COMP-1)

| Laravel | Released | Bug fixes until | Security fixes until | Package support |
| --- | --- | --- | --- | --- |
| 13 | 17 Mar 2026 | 30 Sep 2027 | 17 Mar 2028 | **Supported — primary**, fully tested |
| 12 | 24 Feb 2025 | 13 Aug 2026 (ended) | 24 Feb 2027 | **Supported — secondary**, tested per §3 CI matrix; best-effort while under Laravel security fixes |
| 11 | 12 Mar 2024 | ended 03 Sep 2025 | ended 12 Mar 2026 | **Unsupported** (EOL) — see the withdrawal note below |
| ≤ 10 | — | — | — | **Unsupported** (EOL) |

**Bounded decision (COMP-1 "previous actively supported version *if possible*"):**
Laravel 12 left active bug-fix support on 13 Aug 2026 and is now in security-fixes-only
phase until 24 Feb 2027. We include it because it remains under security support and
is still widely deployed, but it is carried as best-effort: a feature that cannot work
on Laravel 12 without significant accommodation will be documented as Laravel 13+ only.
Laravel 12 support drops at the first package release after 24 Feb 2027.

Laravel 11 reached full EOL on 12 Mar 2026. It was added as best-effort on 2026-12-15
(owner request) and **withdrawn the same day**: the v1.1.0 CI run showed the `laravel/framework`
^11 releases are all blocked by unpatched security advisories (so the dependency cannot even be
installed by a current Composer), and a forced Laravel 11.57.2 + Testbench 9 run of the full suite
produced 1 error and 4 failures in the capture failure-semantics area (`AuditCaptureTest`):
strict mode did not abort the business mutation, the configured logging channel received no report,
and report mode produced the wrong row/event counts. Per §4, a version is only claimed when its CI
row is green, so Laravel 11 is unsupported until those semantics are made framework-portable.

#### 1.2 PHP pairing (COMP-2)

| PHP | Status (Nov 2026) | Package position |
| --- | --- | --- |
| 8.3 | Security-only until 31 Dec 2027 | **Supported minimum**; required floor for Laravel 13 |
| 8.4 | Active support until 31 Dec 2028 | **Supported — recommended** |
| 8.5 | Active support until 31 Dec 2029 | **Supported — recommended** |
| 8.6 | Released 19 Nov 2026; not yet listed by Laravel 13 as supported | **Not claimed.** CI adds it once verified green (see §4 policy); Laravel 13 currently declares 8.3–8.5 |
| 8.2 | Security support **ends 31 Dec 2026** | **Unsupported** |

**Bounded decision (deviation from COMP-2's "PHP 8.2 or newer" recommendation):**
COMP-2 is a *recommendation*, not a hard floor. We set the minimum to **8.3** because
(a) the primary target Laravel 13 requires ≥ 8.3, (b) PHP 8.2 reaches end-of-life on
31 Dec 2026 — at or before the expected v1.0 release window — and (c) supporting 8.2
would force CI onto an EOL runtime we must not advertise as supported. Consumers on
PHP 8.2 + Laravel 12 are directed to any older compatible tooling and to upgrade;
this deviation is recorded here rather than silently applied.

#### 1.3 Explicitly unsupported combinations

- Laravel 13 + PHP 8.2 (impossible — framework requires ≥ 8.3).
- PHP 8.6 and any PHP below 8.3 (untested / EOL respectively) — unsupported until
  the §4 policy promotes them.
- Laravel 11 and older.
- SQL Server, Oracle, MongoDB — outside COMP-3's declared database set for v1.0.
- Any combination not present in the §3 CI matrix is **untested**, and documentation
  must describe it as such — never as "supported".

### 2. Supported databases and JSON features (COMP-3)

The `audits` table stores changed attributes as JSON (`old_values`, `new_values`) and
the dashboard filters over them. Laravel schema builder `->json()` maps as follows:

| Driver | Minimum supported version | JSON storage | JSON query features used | Notes / behavior differences |
| --- | --- | --- | --- | --- |
| MySQL | 8.0 (5.7 is framework-eligible but upstream EOL since Oct 2023 → not supported) | Native `JSON` type | `JSON_EXTRACT` / `->` / `->>` operators | Full feature set; 8.0 default collation and binary JSON assumed |
| MariaDB | 10.3 (Laravel floor); CI targets 11.4 LTS | `LONGTEXT` + `JSON_VALID` check (alias, not a native type until 11.7+) | `JSON_EXTRACT`, `JSON_UNQUOTE`, generated columns | **Key divergence:** no native storage; key ordering, comparison semantics, and error messages differ from MySQL. Filters must go through Laravel's JSON path grammar, never driver-specific SQL |
| PostgreSQL | 13; CI targets 16 and latest supported major | `jsonb` (via Laravel `->json()`) | `->`, `->>`, `@>` containment, GIN-indexable | Richest JSON operators; `jsonb` normalizes key order — diff display must not rely on storage order |
| SQLite | 3.26.0 (Laravel floor) with the **JSON1 extension compiled in** (default in PHP's bundled PDO SQLite) | `TEXT` holding JSON | `json_extract`, `->`, `->>` (JSON1) | Full feature set available, but concurrent-write behavior differs; intended for dev/testing tier, supported for small production installs |

- **Feature tier:** all four drivers support the full v1.0 feature set (capture,
  diff, filter by model/user/date, detail view). Driver-specific optimizations
  (e.g., PostgreSQL GIN indexes on `jsonb`, MySQL functional indexes) are consumer
  concerns; the package ships portable migrations using Laravel's JSON path grammar.
- **Degraded tier (documented, not supported):** any driver or build lacking JSON
  column support (e.g., SQLite without JSON1, MariaDB < 10.3) cannot run filtering
  over `old_values`/`new_values`; installation must be documented to fail fast with a
  clear message rather than degrade silently.

### 3. CI coverage matrix

Proposed GitHub Actions matrix (to be created with scaffolding; **nothing in this
table may be documented as "supported" until its job is green**):

| Job axis | Versions |
| --- | --- |
| Laravel × PHP | 13 × {8.3, 8.4, 8.5}; 12 × {8.3} |
| Database (default `postgres:16` service + matrix over) | MySQL 8.0, MySQL 8.4, MariaDB 11.4, PostgreSQL 13, PostgreSQL 16, SQLite (runner-bundled, JSON1 asserted) |
| Full cross-product | Laravel 13 × PHP 8.3 × all 6 DBs |
| Reduced coverage | remaining PHP/Laravel pairings run MySQL 8.4 + SQLite + PostgreSQL 16 only |
| Frontend (COMP-4) | Blade render tests for both shipped themes (Tailwind, Bootstrap) on the primary pairing (Laravel 13 × PHP 8.4 × SQLite); no JS build tooling in CI — themes are static CSS frameworks |

Notes:
- TEST-1/TEST-2/TEST-4 (unit, feature, security suites from §20) run in **every** DB
  job; TEST-3 (UI) runs in the reduced set above.
- Dependency resolution uses lowest and latest Composer versions (`--prefer-lowest`)
  on the two corners (L12 × PHP 8.3, L13 × PHP 8.5) to catch constraint drift.
- PHP 8.6: a non-blocking (allow-failure) job may be added immediately to gather
  evidence; it becomes required coverage per §4.

### 4. Compatibility-update policy

1. **Laravel major adoption:** when a new Laravel major ships (annually, ~Q1),
   support is added within **8 weeks** of its stable release, as a minor package
   release. The oldest supported Laravel major drops at the first package release
   **after** that major's security-support end date.
2. **PHP adoption:** a new PHP major enters CI as a required job once the newest
   Laravel major's docs list it as supported.
3. **PHP removal:** a PHP version is dropped (constraint raised) at the first
   package release after its official EOL date. Raising the PHP minimum is a
   **minor** release (aligned with Laravel's own library policy), always stated in
   release notes; never silently via a patch.
4. **Database versions:** minimums track "versions still under upstream support *and*
   listed by the supported Laravel majors". Adding/removing a DB version needs no
   matrix-change ADR revision beyond a PR updating §2/§3 tables plus a CI run —
   but *dropping an entire driver* requires a new ADR.
5. **Version drift defense:** this ADR's dated tables are reviewed at every minor
   release and at each Laravel/PHP EOL date change; the CI matrix is the single
   source of truth for what README/docs may call "supported".

### 5. Frontend compatibility (COMP-4)

- Dashboard is server-rendered **Blade** with publishable **Tailwind** and
  **Bootstrap** themes (matching the `ui/` reference mockups, which remain
  read-only references). No JavaScript framework runtime; works inside existing
  admin layouts via a swappable layout extending the consumer's own layout.
- **Livewire/Filament integration is explicitly out of scope for v1.0** ("future"
  per COMP-4) and must not appear in any support claim.

## Consequences

- **Positive:** every publishable "supported" claim maps 1:1 to a CI job; the
  8.2 deviation from COMP-2 is justified, dated, and reversible by facts, not drift;
  Laravel 12's security-only tail is honored without promising indefinite support.
- **Negative / accepted:** a slice of the install base on PHP 8.2 is excluded —
  mitigated by the EOL timing argument and the explicit note in §1.2; maintaining
  six DB jobs slows CI — mitigated by the reduced-coverage tier in §3.
- **Follow-ups (separate tickets, not this ADR):** create `composer.json`, the CI
  workflow, and the fail-fast JSON-support installer check that §2 requires;
  document the matrix in README once jobs exist and pass.

## Verification log (for AT-001 QA)

- COMP-1 → §1.1 (exact versions + latest/previous evaluation). ✔ documented
- COMP-2 → §1.2 (8.2+ recommendation recorded; bounded deviation to 8.3). ✔ documented
- COMP-3 → §2 (JSON features + min versions per driver) and §3 (test coverage). ✔ documented
- COMP-4 → §1.3 scope note and §5. ✔ documented
- §20 → §3 maps TEST-1–4 onto CI jobs. ✔ documented
- Sources checked 2026-11-24: laravel.com/framework/docs/releases (13.x),
  endoflife.date/laravel (updated 2026-11-18), php.net supported-versions.
- QA not executable at this time: the "fresh consumer installation" tabletop per
  supported pairing and CI matrix execution require package scaffolding, which is
  blocked until this ADR is accepted.
