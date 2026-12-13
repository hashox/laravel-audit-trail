# Retention & Privacy Erasure (AT-029, v1.1)

Covers FR-35 (log retention), PRIV-3 (right to erasure), PRIV-4 (configurable
retention), PERF-5 (pruning) and the §12.7 `retention.*` keys. Read alongside
`docs/configuration.md` §8 (key defaults) and `docs/security.md` §5/§7 and its
PRIV-1…PRIV-4 section (privacy floors and ownership).

> **The package is a tool, not a compliance guarantee.** Data-protection law
> (GDPR, CCPA/CPRA, LGPD and local equivalents) imposes obligations on *you*,
> the application owner/controller. This feature helps you act on audit-log
> data; it does not decide your lawful basis, your retention period, your
> data-subject workflow, or your obligations for the many copies of personal
> data that live outside this table. See [§6](#6-your-responsibility-as-the-application-owner-priv-2).

## 1. What shipped

| Claim | Status |
| --- | --- |
| Configurable retention window + automatic pruning | **Implemented** — `audit-trail:prune` command + a `retention.enabled`-gated schedule. |
| Retention **off** by default | **Implemented** — `retention.enabled = false`, so a fresh install prunes nothing automatically. |
| Per-model "keep forever" exemptions | **Implemented** — `retention.keep_forever_models`. |
| Right-to-erasure: delete or anonymize a user's audit rows | **Implemented** — `audit-trail:anonymize {user} {--delete}` through the `AuditStorage` privacy seam. |
| Erasing personal data everywhere it lives (user tables, backups, search indexes, logs, exports) | **Not implemented — and never will be by this package.** Those stores are yours to handle (§6). |
| A per-*model* retention window (different day counts per model) | **Not implemented.** FR-35 lists "retention per model" as an option; v1.1 ships one global window plus the all-or-nothing `keep_forever_models` exemption. A graduated per-model day count is a bounded follow-up (§7). |

## 2. Retention configuration (§12.7)

```php
// config/audit-trail.php — shipped defaults
'retention' => [
    'enabled' => false,          // gates the AUTOMATIC SCHEDULE only (see §4)
    'days' => 90,                // delete logs older than this many days
    'keep_forever_models' => [], // exact auditable_type values never pruned
    'schedule' => 'daily',       // hourly|daily|weekly|monthly|null
],
```

| Key | Type | Default | Effect |
| --- | --- | --- | --- |
| `retention.enabled` | boolean | `false` | Registers the scheduled prune (§4). Does **not** gate a manual run (§3). |
| `retention.days` | integer | `90` | Rows with `created_at` strictly older than *now − days* are prunable. |
| `retention.keep_forever_models` | array | `[]` | Exact `auditable_type` strings (FQCN, or your morph alias) whose rows are never pruned. |
| `retention.schedule` | string\|null | `'daily'` | Cadence keyword. `null`, `''` or an unknown word registers **no** schedule (manual-only). |

## 3. Pruning behavior — `audit-trail:prune`

```bash
php artisan audit-trail:prune                 # prune using retention.days (prompts first)
php artisan audit-trail:prune --days=30       # one-off custom window (FR-35)
php artisan audit-trail:prune --force         # no prompt — the unattended/scheduler form
```

Guarantees, all covered by `tests/Feature/AuditRetentionPrivacyTest.php`:

- **Strict cutoff.** A row is deleted only when `created_at < now − days`. A row
  exactly *at* the cutoff is inside the window and survives; a row one minute
  older is pruned. `created_at IS NULL` never matches the comparison, so such
  rows are left alone.
- **`--days` wins over config** and must be a positive integer. `0`, negatives
  and non-numeric values are rejected with a non-zero exit and delete nothing —
  a bad window can never silently wipe the table.
- **`keep_forever_models` is honored** by excluding those `auditable_type`
  values from the delete, so protected rows survive any cutoff.
- **Chunked deletes (PERF-5).** Rows are removed in id-ordered batches of 1000,
  so a large backlog cannot become one unbounded statement that locks the table.
- **Manual runs are always allowed**, even while `retention.enabled = false`
  (bounded decision, §4). The switch owns the *automatic* schedule only; an app
  that keeps retention off can still prune on demand as a data-minimization step
  (PRIV-1).
- **Irreversible, so it confirms.** An interactive run prompts before deleting.
  `--force` (or a non-interactive/`--no-interaction` run that cannot answer)
  resolves the prompt safely: `--force` proceeds, an unanswered prompt aborts
  with "Pruning aborted" and deletes nothing. An unattended job therefore can
  never delete unconfirmed.
- **No secrets in output.** The command prints only aggregate counts and the
  cutoff timestamp — never row contents, names, emails or IP addresses.

## 4. The automatic schedule (`retention.enabled`)

When `retention.enabled = true`, the service provider registers exactly one
scheduled `audit-trail:prune --force` event at boot, on the cadence named by
`retention.schedule`:

| `retention.schedule` | Cadence |
| --- | --- |
| `hourly` / `daily` / `weekly` / `monthly` | The matching framework frequency (`daily` is the default). |
| `null`, `''`, or anything else | **No schedule** — the package never guesses a cadence for an irreversible job. Run `audit-trail:prune` manually. |

Notes:

- The scheduled run passes `--force` because the scheduler is non-interactive;
  enabling retention in config *is* the operator's confirmation. It also runs
  `withoutOverlapping()`, so a slow prune never stacks a second one.
- Registration is **boot-time only** and **gated on `retention.enabled`**
  (AC3): with the shipped default (`false`) no scheduled event exists at all,
  and flipping the key at runtime after boot does not retroactively add one —
  the same invariant the dashboard route layer enforces. Changing retention
  config takes effect on the next boot (or `schedule:clear`-style redeploy).
- The schedule rides your application's normal `schedule:run` cron entry — this
  package does not install its own crontab.

## 5. Right to erasure — `audit-trail:anonymize`

PRIV-3 offers two outcomes for one actor identity, both routed through the
bound `AuditStorage` driver (`deleteByUser` / `anonymizeByUser`), so a custom
driver's privacy semantics apply:

```bash
# Default: keep the rows, remove the identity ("keep logs but remove user identity")
php artisan audit-trail:anonymize 42 --user-type="App\Models\User" --force

# Hard delete every audit row for that identity
php artisan audit-trail:anonymize 42 --user-type="App\Models\User" --delete --force
```

| Mode | Effect on matching rows |
| --- | --- |
| **anonymize** (default) | `user_id` and `user_type` set to `NULL`; cached `user_name`/`user_email` replaced with the fixed `[anonymized]` placeholder. The event data (`event`, `auditable_*`, value/JSON columns, timestamps) is untouched, so the log stays useful for integrity while the actor is no longer identifiable from these columns. |
| **`--delete`** | Rows are hard-deleted. Irreversible. |

Guarantees:

- **Scoped to one identity.** Erasure matches `user_id`, optionally narrowed by
  `--user-type`. Because the same numeric id can belong to different user models
  (multi-guard apps), **pass `--user-type`** unless your ids are globally unique
  — omitting it erases across *all* user types sharing that id. Rows with a
  `NULL` `user_id` (guest/system events) are never matched by an id and are left
  untouched; anonymized placeholders are only written to rows that actually
  matched.
- **Unrelated rows are preserved.** Other users' rows, and the target user's
  rows when you scope by a type they don't match, are not changed (AC4).
- **Confirmed like pruning.** `--force` proceeds; an unattended/unanswered run
  aborts and changes nothing.
- **No secrets or personal data in output.** Only the affected row count and the
  numeric id are printed — never the name or email being erased.

> `anonymize` removes the actor *reference* stored on audit rows. It does not
> scrub a user's personal data that may appear inside audited **value** columns
> (`old_values` / `new_values` / `metadata`) of rows whose *subject* was that
> user. Those are the recorded state of your domain models, not actor identity;
> whether they must also be erased is a legal determination that is yours to
> make (§6). Sensitive field *names* are already kept out of stored values by
> the SEC-2 exclusion floor at capture time.

## 6. Your responsibility as the application owner (PRIV-2)

This package stores an audit trail you asked it to store. Under GDPR and
similar regimes **you are the data controller** and remain responsible for:

1. **Lawful basis & transparency.** Auditing personal data needs a lawful basis
   and, typically, disclosure in your privacy notice. Decide this before you
   enable capture — not after a data-subject request arrives.
2. **Choosing a retention period.** `retention.days` is a default, not legal
   advice. Set it from your own retention schedule and any sector rules
   (financial, health, etc.). Retention ships **disabled** so nothing is deleted
   until you deliberately choose a window.
3. **Honoring erasure/DSAR end-to-end.** `audit-trail:anonymize` covers *this
   table only*. A real erasure request usually also spans your user tables,
   soft-deleted rows, queue payloads, **backups and replicas**, search indexes,
   analytics, third-party processors, and any **exports** already downloaded
   (`docs/export.md`). Those copies are outside this package's reach; you must
   handle them (including backup-rotation and "erase on restore" policies).
4. **Deciding delete vs anonymize.** Deletion is irreversible and may conflict
   with a legal hold or an integrity/tamper-evidence requirement (SEC-8);
   anonymization keeps the event history while removing the actor. Choose per
   your obligations, and prefer `--user-type` scoping to avoid over-erasure.
5. **Authorization & audit of the erasure itself.** These are console commands
   intended for trusted operators; there is no dashboard permission gate on
   them. Restrict who can run them (server access, deploy pipeline, secrets),
   and record the action in your own change log — a privacy operation should
   itself be accountable.

## 7. Bounded follow-ups (not in v1.1)

- **Per-model retention windows** (FR-35 "retention per model"): today one
  global `days` plus the binary `keep_forever_models` exemption. A
  `{Model::class => days}` map is a natural, additive next step.
- **Value-column scrubbing on erasure:** optionally redacting a subject user's
  personal data inside `old_values`/`new_values`/`metadata`, distinct from the
  actor-identity erasure shipped here.
- **A `--dry-run` / count-only mode** for prune and anonymize, to preview
  impact before an irreversible run.

## 8. Testing

`tests/Feature/AuditRetentionPrivacyTest.php` (SQLite locally; the CI DB matrix
exercises MySQL/MariaDB/PostgreSQL) covers: shipped defaults; the strictly-older
cutoff (rows before / at / after); `--days` override; `keep_forever_models`
protection; invalid-window rejection; unattended (no `--force`) aborts; the
schedule registering only when retention is enabled (plus the daily/weekly
mapping and the null/unknown fail-safe); and both erasure modes with
user-type scoping and unrelated-row preservation.

Run it with:

```bash
vendor/bin/phpunit --filter AuditRetentionPrivacyTest
```
