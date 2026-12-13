# Custom Audit Events & Manual Actions — hashox/laravel-audit-trail v1.1

Implements **FR-6** ("developers can register custom audit events"), **§18.17**
("developers can manually log custom actions") and **§22.2** for ticket
**AT-020**. A custom record is *not* a second logging pipeline: it flows through
the exact v1.0 actor/request-context resolution (AT-011), sensitive-field
sanitization (AT-010), §13.1 column mapping (AT-012) and ADR-0003
failure/queue semantics. Only the AT-009 model-registration gate is bypassed,
because a manual action may reference any model whether or not that model is
audited for lifecycle events.

## 1. Two entry points

| Path | Public surface | Use it when |
| --- | --- | --- |
| Manual action | `AuditManager::logCustom()` | Code wants to record a named action imperatively (e.g. a controller exports a report). |
| Registered event | the `audit-trail.custom_events` config map + a `ProvidesAuditPayload` event class | The action is already modelled as an application event dispatched elsewhere. |

Both land in the same write seam (`AuditManager::recordCustom()` →
`Actions\RecordCustomAudit` validation → the shared `log()` body).

### 1.1 Manual action

```php
use Hashox\AuditTrail\Contracts\AuditManager;

$audit = app(AuditManager::class)->logCustom(
    'billing.invoice-exported',          // §13.1 `event` value
    [
        'old'      => ['status' => 'open'],
        'new'      => ['status' => 'exported'],
        'metadata' => ['batch' => ['id' => 7, 'driver' => 'csv']],
    ],
    $invoice,                            // persisted Eloquent model (see §4)
);
```

`old`, `new` and `metadata` travel as context keys alongside the §2.1 set
(`ip`, `url`, `source`, …). Anything the caller does not pass is resolved from
the ambient request/console/queue context exactly as a lifecycle event would.

### 1.2 Registered event

Map an event class to the audit name it should record under:

```php
// config/audit-trail.php
'custom_events' => [
    \App\Events\TeamMemberInvited::class => 'team.member-invited',
],
```

For the record to be schema-valid the event must declare its subject, so give
it the optional `ProvidesAuditPayload` contract:

```php
use Hashox\AuditTrail\Contracts\ProvidesAuditPayload;
use Illuminate\Database\Eloquent\Model;

final class TeamMemberInvited implements ProvidesAuditPayload
{
    public function __construct(public Model $team, public string $inviteToken) {}

    // Used only when the class is dispatched without a configured name.
    public function auditEventName(): string
    {
        return 'team.member-invited';
    }

    /**
     * @return array{subject?: Model|null, old?: array, new?: array,
     *               metadata?: array, context?: array}
     */
    public function auditPayload(): array
    {
        // NOTE: $this->inviteToken is deliberately NOT declared — the package
        // never reflects into event properties, so an undeclared value can
        // never reach storage (§7, ticket RISK: custom payloads leak secrets).
        return [
            'subject'  => $this->team,
            'new'      => ['role' => 'viewer'],
            'metadata' => ['channel' => 'email'],
        ];
    }
}
```

The service provider registers a container-resolved `CustomAuditListener@handle`
per `custom_events` entry at boot (skipped while the package is disabled). A
changed map takes effect on the next boot (`config:clear`-style redeploy),
mirroring the `models` registration rule.

## 2. Recorded columns

A custom record is written with the §13.1 subject, `event` name, `old_values`,
`new_values`, `changed_fields` and `metadata`, exactly like a lifecycle row. The
one behavioral difference is `changed_fields`: for lifecycle rows it is an
`updated`-only concept (FR-10), but a custom row stores the changed names of
whatever `old`/`new` sides the caller declared (see `BuildAuditPayload`,
`custom: true`).

## 3. Names

`event` is the 255-char §13.1 column. `RecordCustomAudit` accepts a name that
is non-empty, at most 255 characters and free of whitespace and control
characters (`/^[^\s\p{C}][^\s\p{C}]{0,254}$/u`). Namespacing as
`module.action` is a **documented convention** against cross-module collisions
(ticket RISK), not an enforced prefix — the spec (§18.17) is silent on a
hierarchy. The value configured in `custom_events` is the recorded name; the
event's own `auditEventName()` is used only when a class is dispatched with no
configured name.

## 4. Subject rule (bounded decision)

§13.1 marks **`auditable_type` and `auditable_id` Required: yes**, and the
publishable migration (AT-008, frozen per ADR-0002 §5) enforces both as
`NOT NULL`. Every §18.17 example ("user exported report", "user changed theme")
also has a concrete model subject. Consequently a custom record must reference a
**persisted Eloquent model** (non-null key):

- `logCustom()` with a null, class-name-string or unsaved model subject throws
  `InvalidArgumentException` before persistence;
- a registered event that does not implement `ProvidesAuditPayload` (and so
  cannot declare a subject) is **skipped** by the listener — the package never
  fabricates a subject id.

This keeps AT-020 from silently violating a frozen schema contract. Loosening
the columns to nullable would require a package-owned additive migration and
owner sign-off under ADR-0002 §5, which is out of this ticket's scope. If
future tickets need subject-less markers, that is the place to decide it.

## 5. Validation and failure semantics

Split by who can act on the error (mirrors `RecordCustomAudit`):

- **Caller programming error** — an invalid name, a non-array `old`/`new`/
  `metadata`, or a subject that is not a persisted model — throws
  `InvalidArgumentException` **before** any build, queue or persist attempt. No
  row is written, nothing is queued, no failure is reported. This is the
  behavior of the manual `logCustom()` path.
- **Registered-event path** — the same `InvalidArgumentException` is *swallowed*
  inside `CustomAuditListener` so a host programming error can never break the
  host's own `event()` dispatch loop. The manual path is where the same mistake
  surfaces loudly.
- **Storage failure** — handled entirely by `PersistAuditEvent` under the
  ADR-0003 `report`/`strict` modes; a custom write is no different from a
  lifecycle write (a dropped/renamed table fails closed in `strict`).
- **Queue mode** (`audit-trail.queue.enabled`) — a custom write dispatches
  exactly like the lifecycle path (AT-021, `docs/operations/queue-logging.md`):
  the sanitized snapshot rides `Jobs\StoreAuditLog` and `logCustom()` returns
  `null`; nothing is persisted inline.
- **Disabled package** (`audit-trail.enabled`) — after validation passes, the
  shared `log()` body records nothing and returns `null`.

## 6. Delivery semantics

**At-least-once per dispatch**: each `event($instance)` call produces one
record, including re-dispatching the *same* instance twice (two rows). Instance
identity is not a dedupe key. Since AT-021 the queued path additionally
deduplicates *delivery* retries via the capture-time `entry_uuid` key
(ADR-0003 §3.3); the synchronous path has no idempotency window to dedupe
against and never needs one — the write either happened or was reported.

## 7. Secrets and safety

- Custom payloads pass through the AT-010 `AuditValueSanitizer` at every nesting
  depth: SEC-2 default secret names (`password`, `api_token`, `access_token`,
  `secret`, …) are removed at the top level and replaced with
  `[filtered:***]` when nested, including inside JSON-encoded string values.
  Note the floor matches specific names — a bare `token` is **not** excluded
  (the `*token` glob covers `api_token`/`access_token` but not the bare word),
  so name sensitive metadata accordingly or add it to `exclude_fields`.
- The package never reflects into host event properties; only what
  `auditPayload()` declares is considered, and even declared secrets are then
  stripped by the sanitizer.
- Actor/request context is resolved through the shared AT-011 seam; guest/console
  actors get the configured `metadata.actor_label` (FR-16), never a fabricated
  user. Because of that, the stored `metadata` may contain keys beyond those the
  caller declared.
- Reading custom rows uses the same dashboard authorization (AT-014) as any
  other audit log; nothing here widens access.

## 8. Non-goals

- No public REST/API surface for custom events beyond the manager seam.
- No per-event batching of queued custom writes (shared with the lifecycle
  path's deferred FR-34 batch optimization; see `docs/operations/queue-logging.md` §7).
- No schema change to allow subject-less markers (see §4).
