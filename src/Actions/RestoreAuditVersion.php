<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Actions;

use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\SensitiveFieldPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Restores an existing audited record to the version one audit entry
 * captured.
 *
 * Restore target = the entry's captured pre-change values (`old_values`) — a
 * true *undo* of the change the entry recorded, so it returns the row to how it
 * looked before the edit and works even on the most recent update. The entry's
 * `new_values` are the post-change baseline the current row is verified against:
 * the undo proceeds only while the row still holds the state this entry
 * produced, so a later edit is a conflict, never a silent overwrite.
 * adds selected-field restore on top of the all-field
 * default: an optional `$only` list narrows the write to chosen captured fields,
 * and any name outside the approved restorable set is rejected rather than
 * written, so the selection can only ever shrink the write surface, never widen
 * it.
 *
 * Owner decision 2026-12-12 ("this not issue delete can not roll back update one
 * also", then "Undo = revert to previous values") AMENDS the original
 * "restore = replay new_values" semantics: replaying an entry's new_values could
 * never roll back the latest change, because once that change had been applied
 * the row already held its own new_values, so the pre-image never matched and
 * the most recent update — the one an operator most wants to undo — was always
 * refused.
 *
 * Safety model, in the order it runs (the two named risks are
 * "restore overwrites concurrent changes" and "unsafe model or field
 * resolution modifies unintended data"):
 *
 * 1. **Opt-in** — `audit-trail.restore.enabled` (default false) is re-checked
 * here *and* at route registration, so a stale route cache cannot keep a
 * disabled restore reachable. Authorization is NOT this class's
 * concern: the route group carries `audit-trail.authorize:restore`
 * and the controller re-checks the same seam for hosts that
 * mount the action themselves.
 * 2. **Safe subject resolution** — only a concrete Eloquent class that still
 * exists and still has a row is restored; morph aliases are honored
 * through Relation::getMorphedModel(). A missing record throws
 * ModelNotFoundException (HTTP 404), never a fabricated or partial write.
 * 3. **approved writable fields only** — the captured names are filtered
 * to real column-shaped names that are not the primary key, not
 * Eloquent-managed timestamp columns, and not excluded/hidden by the
 * sensitive-field policy, while respecting an `include_fields`
 * narrowing. Raw stored columns are read (masking is
 * presentation-only), so a masked field is restored with its original
 * value while an excluded or hidden one can never be written back.
 * Fields the entry never captured are deliberately left untouched: a
 * restore replays captured knowledge, it does not invent state.
 * 4. **Conflict detection** — before anything is written, every field that
 * would change is compared (through the same serializer that produced the
 * stored snapshot) against the entry's pre-change side. Any difference
 * means the record moved on since that version was captured, so the whole
 * restore is refused with a conflict-coded RuntimeException (HTTP 409) and
 * nothing is written. A field with no recorded pre-image is a conflict
 * too — fail closed rather than clobber an unverifiable value.
 * 5. **Atomic execution** — the locked re-read, the model write and the new
 * `restored` entry run inside one transaction on the subject's connection,
 * with `lockForUpdate()` so concurrent writers on MySQL/Postgres serialize
 * behind the check (SQLite ignores the hint; the field comparison above is
 * the driver-independent guard). The locked re-read returning no row (the
 * record was deleted mid-restore) throws ModelNotFoundException and the
 * transaction rolls back.
 * 6. **One self-describing event** — the restore is recorded through the
 * single write seam (`AuditManager::recordCustom`) as a
 * `restored` event carrying `metadata.restored_from` (the source entry's
 * id, event, timestamp and subject). The source's dashboard origin rides
 * in the new entry's `url`/`method` columns, which ResolveAuditContext
 * captures from the live dashboard request and which no caller can
 * override. Auditable subjects get their model-event capture
 * suspended for this single save, so the restore is one authoritative
 * event rather than a `restored` plus a duplicate `updated` row.
 *
 * **Deletion rollback (owner decision 2026-12-12, "please add rollback
 * option button(do not use create or if delete is not soft delete no
 * need)")** — a `deleted` entry rolls back the *deletion*, not a captured
 * field version: {@see self::undelete()} clears the trash timestamp of a row
 * that is still soft-deleted and records the same `restored` event. It runs
 * only while the subject class uses SoftDeletes and the row is still trashed,
 * so a permanently deleted row is refused (422) and an already recovered one
 * is a conflict (409) — nothing is ever re-created from a snapshot. `created`
 * entries stay refused: there is no prior state to roll back to, and
 * inventing one would be a fabrication rather than a restore.
 *
 * `failure.mode` still governs the audit write itself (the queue decision): in
 * `strict` a failed `restored` entry throws and rolls the model write back
 * with the transaction; in the default `report` mode the restore stays
 * committed and the failure is reported once — that mode is an explicit
 * package-wide decision, not something this seam may silently invert.
 *
 * @internal Implementation detail (src/Actions/*); the public
 * surface is the `audit-trail.restore.*` config keys, the
 * `audit-trail.restore` route/permission and the recorded
 * `restored` event shape.
 */
final class RestoreAuditVersion
{
    /** Real column names only — rejects anything mutator- or path-shaped. */
    private const COLUMN_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';

    /**
     * Memoized SoftDeletes opt-in per class. Trait use is immutable inside a
     * process, and the list page probes every visible row.
     *
     * @var array<string, bool>
     */
    private static array $softDeletable = [];

    /**
     * Domain outcome codes, carried on the thrown RuntimeException's code so
     * the controller can render a stable HTTP status without a bespoke
     * exception class living outside this feature's files (bounded decision —
     * `Illuminate\Database\Eloquent\OptimisticLockException` does not exist in
     * the supported Laravel range). 409 = a concurrent change conflicts; 422 =
     * the restore is disabled or the entry holds no restorable version.
     */
    public const HTTP_CONFLICT = 409;

    public const HTTP_REJECTED = 422;

    public function __construct(
        private readonly ?BuildAuditPayload $payloadBuilder = null,
    ) {}

    /**
     * @param  string|null  $comment  operator's reason, recorded in metadata only (never a secret)
     * @param list<string>|null $only selected-field restore: when non-null, only these captured fields are written and
     * each must already be restorable, else the whole restore is refused;
     * null keeps the all-field restore over every captured field.
     *
     * @throws ModelNotFoundException  the audited record no longer exists (HTTP 404)
     * @throws RuntimeException  restore disabled, non-restorable version,
     * unresolvable model, or an unrestorable/empty field selection (code
     * self::HTTP_REJECTED=422), or a concurrent change conflicts with the
     * version (code self::HTTP_CONFLICT=409)
     */
    public function handle(Audit $entry, ?string $comment = null, ?array $only = null): Model
    {
        if (! (bool) config('audit-trail.restore.enabled', false)) {
            throw new RuntimeException('Version restore is disabled (audit-trail.restore.enabled).', self::HTTP_REJECTED);
        }

        // A `deleted` entry describes a deletion, not a captured field
        // version, so it takes the un-delete path (owner decision 2026-12-12).
        // `created` and custom events fall through to the version guard below
        // and stay refused.
        if ($entry->event === 'deleted') {
            return $this->undelete($entry, $comment, $only);
        }

        $this->assertCapturedVersion($entry);

        $subject = $this->resolveSubject($entry);
        $policy = SensitiveFieldPolicy::for($subject);
        $fields = self::restorableFields($subject, $entry, $policy);

        if ($fields === []) {
            throw new RuntimeException(
                sprintf('Audit entry #%d captured no field this package may restore.', (int) $entry->id),
                self::HTTP_REJECTED
            );
        }

        // An explicit selection narrows the restore to
        // chosen captured fields. Fail closed — a requested name outside the
        // already-filtered restorable set (unknown, excluded, hidden, the key, a
        // timestamp, or simply never captured by this entry) rejects the whole
        // write, so a tampered field list can never widen the write surface
        // (known risk: client-supplied names bypass the allowlist).
        if ($only !== null) {
            $fields = $this->selectFields($only, $fields, $entry);
        }

        // The undo writes each field back to the value it held BEFORE the change
        // this entry recorded — the entry's captured pre-change (`old_values`)
        // side. The post-change (`new_values`) side is verified in apply().
        $target = array_intersect_key($entry->old_values, array_flip($fields));

        // One transaction (AC/atomicity): locked re-read + conflict check +
        // model write + the entry, so a failure at any step — a write
        // conflict, a failing model save, or a strict-mode audit-write failure
        // — rolls the whole restore back and leaves no partial state. In
        // queued mode recordCustom defers its enqueue to afterCommit
        // (the queue decision), so the entry only appears once the restore commits.
        return DB::connection($subject->getConnectionName())
            ->transaction(function () use ($subject, $entry, $target, $fields, $comment): Model {
                [$locked, $before] = $this->apply($subject, $entry, $target, $fields);

                $this->recordEvent($entry, $locked, $before, $target, $fields, $comment);

                return $locked;
            });
    }

    // ------------------------------------------------------------------
    // Resolution and gating
    // ------------------------------------------------------------------

    /**
     * Only an entry that actually recorded a field set with a
     * previous state describes a restorable *version*. `created` has no
     * pre-image and is rejected here rather than restoring a
     * half-known state — rolling a creation back would mean inventing a
     * prior record, which no audit entry can evidence. `deleted` carries no
     * post-image either, but it is a rollback of the deletion itself and is
     * dispatched to {@see self::undelete()} by {@see self::handle()} before
     * this guard is reached.
     */
    private function assertCapturedVersion(Audit $entry): void
    {
        if ($entry->event !== 'updated' || ! is_array($entry->new_values) || ! is_array($entry->old_values) || $entry->old_values === []) {
            throw new RuntimeException(
                sprintf('Audit entry #%d does not describe a restorable version.', (int) $entry->id),
                self::HTTP_REJECTED
            );
        }
    }

    /**
     * Safe model resolution (known risk "unsafe model or field resolution"):
     * stored class name, optionally through the host's morph map, that must be
     * an existing Eloquent subclass with a persisted row.
     */
    private function resolveSubject(Audit $entry): Model
    {
        $resolved = self::resolveSubjectClass((string) $entry->auditable_type);

        if ($resolved === null) {
            throw new RuntimeException(
                sprintf('The audited model for entry #%d can no longer be resolved; nothing was restored.', (int) $entry->id),
                self::HTTP_REJECTED
            );
        }

        $subject = new $resolved();

        if ($subject->newQuery()->find($entry->auditable_id) === null) {
            throw (new ModelNotFoundException())->setModel($resolved, [(string) $entry->auditable_id]);
        }

        return $subject;
    }

    /**
     * approved writable subset of the captured version: column-
     * shaped, neither the key nor a timestamp Eloquent owns, not excluded or
     * hidden by the policy, and inside an `include_fields` narrowing
     * when the host configured one.
     *
     * @param  array<string, mixed>|null  $captured
     * @return list<string>
     */
    private static function restorableFields(Model $subject, Audit $entry, SensitiveFieldPolicy $policy): array
    {
        $protected = [$subject->getKeyName(), (string) $subject->getCreatedAtColumn(), (string) $subject->getUpdatedAtColumn()];
        $fields = [];

        // The entry's own changed-field list is the primary candidate set;
        // without it, the model's declared fillable subset (never "everything
        // the row happens to hold") keeps the write surface host-approved.
        $candidates = $entry->changed_fields ?: $subject->getFillable();
        $old = (array) ($entry->old_values ?? []);
        $new = (array) ($entry->new_values ?? []);

        foreach ((array) $candidates as $field) {
            $field = (string) $field;

            // An undo needs both sides of a field: `old_values` is the value it
            // writes back, `new_values` the baseline it verifies the row still
            // holds before reverting. A field captured on only one side cannot
            // be undone honestly and is dropped, never guessed.
            if (
                ! preg_match(self::COLUMN_PATTERN, $field)
                || in_array($field, $protected, true)
                || ! array_key_exists($field, $old)
                || ! array_key_exists($field, $new)
                || $policy->isExcluded($field)
                || $policy->isHidden($field)
                || ! $policy->isIncluded($field)
            ) {
                continue;
            }

            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * Narrow the restorable whitelist to the caller's
     * explicit selection. Every requested name must already sit in the
     * approved restorable set computed by {@see self::restorableFields};
     * anything else — an unknown column, an excluded or hidden field, the key,
     * a timestamp, or a name this entry never captured — refuses the whole
     * restore rather than writing a forbidden column. Duplicate and
     * empty names (the form's guarantee-an-array placeholder) are ignored; an
     * effectively empty selection is refused too, so a restore always writes at
     * least one field or nothing.
     *
     * @param  array<array-key, mixed>  $only
     * @param  list<string>  $allowed
     * @return list<string>
     */
    private function selectFields(array $only, array $allowed, Audit $entry): array
    {
        $allowedSet = array_flip($allowed);
        $requested = [];

        foreach ($only as $name) {
            if (! is_string($name) && ! is_int($name)) {
                throw new RuntimeException(
                    sprintf('A submitted restore field for entry #%d is not a valid field name.', (int) $entry->id),
                    self::HTTP_REJECTED
                );
            }

            $name = (string) $name;

            if ($name === '' || isset($requested[$name])) {
                continue;
            }

            if (! isset($allowedSet[$name])) {
                throw new RuntimeException(
                    sprintf('Field [%s] is not restorable from audit entry #%d (unknown, excluded, hidden or non-writable).', $name, (int) $entry->id),
                    self::HTTP_REJECTED
                );
            }

            $requested[$name] = true;
        }

        if ($requested === []) {
            throw new RuntimeException(
                sprintf('No restorable field was selected for audit entry #%d.', (int) $entry->id),
                self::HTTP_REJECTED
            );
        }

        // Keep the whitelist order so the recorded changed-field list is
        // deterministic regardless of the order the client submitted names in.
        return array_values(array_filter($allowed, static fn (string $field): bool => isset($requested[$field])));
    }

    // ------------------------------------------------------------------
    // Execution
    // ------------------------------------------------------------------

    /**
     * Locked read, conflict check, write — one critical section.
     *
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $target
     * @return array{0: Model, 1: array<string, mixed>}  the written model plus
     * the pre-restore values of the fields actually replaced
     */
    private function apply(Model $subject, Audit $entry, array $target, array $fields): array
    {
        $locked = $subject->newQuery()->whereKey($entry->auditable_id)->lockForUpdate()->first();

        if ($locked === null) {
            throw (new ModelNotFoundException())->setModel($subject::class, [(string) $entry->auditable_id]);
        }

        $before = $this->currentValues($locked, $fields);
        $this->assertNoConflict($entry, $before, $fields);

        // Auditable subjects would otherwise log a second, content-duplicate
        // `updated` row alongside the `restored` event (observer path).
        if (method_exists($locked, 'disableAuditing')) {
            $locked->disableAuditing();
        }

        $locked->fill($target);

        if (! $locked->save()) {
            // Defensive: the locked re-read succeeded, so a zero affected-row
            // count here means the write was rejected — treat it as a conflict
            // so nothing is reported as restored.
            throw new RuntimeException(
                sprintf('The audited record [%s] could not be written; nothing was restored.', $subject::class),
                self::HTTP_CONFLICT
            );
        }

        return [$locked, $before];
    }

    /**
     * Field-level conflict detection: the row must still hold the state this
     * entry produced (its post-change `new_values`), otherwise someone edited
     * it again after that version and the undo would clobber that later edit.
     * Compared through the same serializer the snapshot was written with, so
     * cast/JSON shapes cannot drift apart. The predicate is shared with
     * {@see self::rollbackableIds()} so the list/detail probe can never
     * advertise an undo this guard would refuse.
     *
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $before
     */
    private function assertNoConflict(Audit $entry, array $before, array $fields): void
    {
        $mismatch = self::undoBaselineMismatch($entry, $fields, $before, $this->builder());

        if ($mismatch !== null) {
            throw new RuntimeException(
                sprintf('The record changed since entry #%d was captured (field [%s]); nothing was restored.', (int) $entry->id, $mismatch),
                self::HTTP_CONFLICT
            );
        }
    }

    /**
     * The undo baseline rule as a pure predicate, shared by the write path's
     * conflict guard and the availability probe. An undo may revert a field
     * only while the row still holds this entry's captured post-change value
     * for it. Returns the first field whose current serialized value no longer
     * matches that baseline — or that has no baseline at all — or null when
     * every field still matches, meaning the undo is conflict-free.
     *
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $current  raw current values keyed by field
     */
    private static function undoBaselineMismatch(Audit $entry, array $fields, array $current, BuildAuditPayload $serializer): ?string
    {
        $postChange = (array) $entry->new_values;
        $baseline = $serializer->serializeSet(array_intersect_key($postChange, array_flip($fields)));
        $now = $serializer->serializeSet($current);

        foreach ($fields as $field) {
            if (! array_key_exists($field, $postChange)) {
                return $field;
            }

            if (($baseline[$field] ?? null) !== ($now[$field] ?? null)) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Raw stored-side current values for the candidate fields (never the
     * display projection — keeps masking presentation-only).
     *
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function currentValues(Model $subject, array $fields): array
    {
        $attributes = $subject->getAttributes();
        $current = [];

        foreach ($fields as $field) {
            // Absent column and explicit null are different states for the
            // conflict check; the sanitizer placeholder marks "no value"
            // without inventing one.
            $current[$field] = array_key_exists($field, $attributes) ? $attributes[$field] : null;
        }

        return $current;
    }

    /**
     * The restore itself is a new audit entry on the same subject,
     * through the single write seam so actor, request context,
     * sanitization and failure semantics stay owned by the manager. The acting
     * user is resolved by the manager from the live dashboard request (the
     * restore only runs behind `auth`), so it is not smuggled in here.
     */
    private function recordEvent(
        Audit $entry,
        Model $subject,
        array $before,
        array $target,
        array $fields,
        ?string $comment,
    ): void {
        $old = array_intersect_key($this->builder()->serializeSet($before), array_flip($fields));
        $new = array_intersect_key($this->builder()->serializeSet($target), array_flip($fields));

        $metadata = $this->restoredFromMetadata($entry, $comment);

        $this->manager()->recordCustom('restored', $subject, $old, $new, [
            'old' => $old,
            'new' => $new,
            'metadata' => $metadata,
        ]);
    }

    // ------------------------------------------------------------------
    // Deletion rollback (owner decision 2026-12-12)
    // ------------------------------------------------------------------

    /**
     * Rolls back a deletion: clears the trash timestamp of the row a
     * `deleted` entry recorded and writes the same `restored` event.
     *
     * Deliberately *not* a re-creation from the captured snapshot. The row a
     * soft delete leaves behind is intact, so the only thing this entry can
     * honestly undo is the deletion flag; re-writing the captured
     * `old_values` over it would clobber whatever the row holds now without a
     * comparable pre-image to verify against. Hence the two guards:
     *
     * - the subject class must use SoftDeletes — a hard-deleted row is gone
     * and no snapshot may resurrect it (owner: "if delete is not soft
     * delete no need"), so it is refused, 422;
     * - the row must still be trashed, and still carry the trash timestamp
     * this entry captured when one was recorded. An already recovered row
     * (or one deleted again afterwards) is a conflict, 409, exactly like a
     * stale field version.
     *
     * @param  list<string>|null  $only  never meaningful here; a submitted
     * selection is refused rather than silently ignored
     *
     * @throws ModelNotFoundException  the row no longer exists at all (HTTP 404)
     * @throws RuntimeException  non-soft-deleting subject or unresolvable model
     * (422), or the row is not soft-deleted any more (409)
     */
    private function undelete(Audit $entry, ?string $comment, ?array $only): Model
    {
        // selected-field restore narrows a captured version. An
        // un-delete writes no captured field, so a submitted list is refused
        // instead of ignored — a client can never imply a wider write.
        if ($only !== null) {
            throw new RuntimeException(
                sprintf('Audit entry #%d records a deletion; no field selection can be restored from it.', (int) $entry->id),
                self::HTTP_REJECTED
            );
        }

        $class = self::resolveSubjectClass((string) $entry->auditable_type);

        if ($class === null) {
            throw new RuntimeException(
                sprintf('The audited model for entry #%d can no longer be resolved; nothing was rolled back.', (int) $entry->id),
                self::HTTP_REJECTED
            );
        }

        if (! self::usesSoftDeletes($class)) {
            throw new RuntimeException(
                sprintf('The audited model for entry #%d is not soft-deleting, so the deleted row cannot be rolled back.', (int) $entry->id),
                self::HTTP_REJECTED
            );
        }

        $subject = new $class();

        // Same atomicity contract as the version restore: locked re-read,
        // guards, the model write and the entry in one transaction.
        return DB::connection($subject->getConnectionName())
            ->transaction(function () use ($subject, $entry, $comment): Model {
                $column = (string) $subject->getDeletedAtColumn();

                // withTrashed(): the SoftDeletingScope would otherwise hide the
                // very row this rollback targets and report it missing.
                $locked = $subject->newQuery()
                    ->withTrashed()
                    ->whereKey($entry->auditable_id)
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    throw (new ModelNotFoundException())->setModel($subject::class, [(string) $entry->auditable_id]);
                }

                if (! method_exists($locked, 'trashed') || ! $locked->trashed()) {
                    throw new RuntimeException(
                        sprintf('The record for entry #%d is not soft-deleted any more; nothing was rolled back.', (int) $entry->id),
                        self::HTTP_CONFLICT
                    );
                }

                $before = $locked->getAttributes()[$column] ?? null;

                $this->assertUndeleteBaseline($entry, $column, $before);

                // restore() saves the row, which an Auditable subject would
                // otherwise also log as an `updated` entry alongside the
                // authoritative `restored` one.
                if (method_exists($locked, 'disableAuditing')) {
                    $locked->disableAuditing();
                }

                if ($locked->restore() !== true) {
                    throw new RuntimeException(
                        sprintf('The soft-deleted record [%s] could not be restored; nothing was rolled back.', $subject::class),
                        self::HTTP_CONFLICT
                    );
                }

                $this->recordUndeleteEvent($entry, $locked, $column, $before, $comment);

                return $locked;
            });
    }

    /**
     * Conflict guard for the un-delete: when the entry captured the trash
     * timestamp, the row must still hold that exact value. A different value
     * means the record was recovered and deleted again since, so this entry no
     * longer describes the row's current deletion.
     *
     * A host that excludes the trash column from capture leaves the
     * `trashed()` check as the only guard — which is still correct, because
     * the row *is* soft-deleted — rather than inventing a baseline.
     */
    private function assertUndeleteBaseline(Audit $entry, string $column, mixed $current): void
    {
        if (! self::capturedDeletionMatches($entry, $column, $current, $this->builder())) {
            throw new RuntimeException(
                sprintf('The record was deleted again after entry #%d was captured; nothing was rolled back.', (int) $entry->id),
                self::HTTP_CONFLICT
            );
        }
    }

    /**
     * The baseline rule itself, shared by the write path above and by
     * {@see self::rollbackableIds()} so an availability probe can never be
     * looser than the guard it advertises.
     *
     * Compared through the same serializer the snapshot was written with, so a
     * cast datetime and its stored string cannot drift apart.
     */
    private static function capturedDeletionMatches(Audit $entry, string $column, mixed $current, BuildAuditPayload $serializer): bool
    {
        $captured = (array) $entry->old_values;

        if (! array_key_exists($column, $captured)) {
            return true;
        }

        $baseline = $serializer->serializeSet([$column => $captured[$column]]);
        $now = $serializer->serializeSet([$column => $current]);

        return ($baseline[$column] ?? null) === ($now[$column] ?? null);
    }

    /**
     * for the un-delete: one `restored` entry whose diff is the trash
     * timestamp going away, through the single write seam like every other
     * restore.
     */
    private function recordUndeleteEvent(Audit $entry, Model $subject, string $column, mixed $before, ?string $comment): void
    {
        $old = $this->builder()->serializeSet([$column => $before]);
        $new = $this->builder()->serializeSet([$column => null]);

        $this->manager()->recordCustom('restored', $subject, $old, $new, [
            'old' => $old,
            'new' => $new,
            'metadata' => $this->restoredFromMetadata($entry, $comment),
        ]);
    }

    // ------------------------------------------------------------------
    // Shared resolution helpers
    // ------------------------------------------------------------------

    /**
     * provenance, identical for both rollback shapes so a `restored`
     * entry always names the entry it came from.
     *
     * @return array<string, mixed>
     */
    private function restoredFromMetadata(Audit $entry, ?string $comment): array
    {
        $metadata = [
            'restored_from' => [
                'id' => (int) $entry->id,
                'event' => (string) $entry->event,
                'captured_at' => $entry->created_at?->toIso8601String(),
                'subject_type' => (string) $entry->auditable_type,
                'subject_id' => (string) $entry->auditable_id,
            ],
        ];

        if ($comment !== null && $comment !== '') {
            $metadata['restored_from_comment'] = $comment;
        }

        return $metadata;
    }

    /**
     * Safe model resolution (known risk "unsafe model or field resolution"):
     * stored class name, optionally through the host's morph map, that must be
     * an existing Eloquent subclass.
     *
     * @return class-string<Model>|null
     */
    private static function resolveSubjectClass(string $type): ?string
    {
        $resolved = class_exists($type) ? $type : (Relation::getMorphedModel($type) ?? null);

        if (! is_string($resolved) || ! class_exists($resolved) || ! is_subclass_of($resolved, Model::class)) {
            return null;
        }

        return $resolved;
    }

    /**
     * SoftDeletes opt-in. `instanceof` never matches a trait, so detection
     * goes through class_uses_recursive (Laravel's own bootTraits approach)
     * and is memoized per class name.
     */
    private static function usesSoftDeletes(string $class): bool
    {
        return self::$softDeletable[$class] ??= in_array(SoftDeletes::class, class_uses_recursive($class), true);
    }

    /**
     * Read-only availability probe for BOTH rollback shapes, so the list rows
     * and the detail panel offer a rollback under exactly the rule this action
     * enforces at write time instead of each restating it. An entry is offered
     * only when every guard the write path runs before it writes already passes
     * here — never a doomed control, and never a hidden valid one.
     *
     * - `deleted` → an un-delete ({@see self::undelete()}): offered only while
     * the subject class uses SoftDeletes, the row still exists and is still
     * trashed, and — when the entry captured the trash timestamp — that
     * timestamp has not moved (a record recovered and deleted again is a 409,
     * so it is never advertised). A hard-deleting subject is never offered
     * (owner: "if delete is not soft delete no need").
     * - `updated` → an undo ({@see self::handle()}): offered only when
     * {@see self::restorableFields()} finds at least one field captured on
     * BOTH sides and, under the default scope (a trashed row is a 404 on the
     * write path, so it is not offered here either), the row still holds every
     * restorable field's captured post-change value — i.e.
     * {@see self::undoBaselineMismatch()} is null. The list and the panel both
     * call this one probe, which shares the write path's two exact predicates,
     * so neither can advertise an undo the other refuses. Because the baseline
     * must equal the row's current values, only the LATEST update to a record
     * is offered — the one an operator actually wants to undo.
     * - `created` and custom events are never offered (owner: "do not use
     * create" — there is no prior state to roll back to).
     *
     * Cost: one narrow query per distinct subject type on the page — a deleted
     * read selects the key + trash column, an updated read selects the key + the
     * union of restorable columns — and nothing at all for callers that gate on
     * `restore.enabled`, route registration and the AuditGate `restore` ability
     * first; authorization is not this probe's concern.
     *
     * @param  iterable<Audit>  $entries
     * @return array<int, true>  keyed by audit entry id
     */
    public static function rollbackableIds(iterable $entries): array
    {
        $offered = [];
        $deletions = [];
        $updates = [];

        foreach ($entries as $entry) {
            $event = (string) $entry->event;

            if ($event !== 'deleted' && $event !== 'updated') {
                continue;
            }

            $class = self::resolveSubjectClass((string) $entry->auditable_type);

            if ($class === null) {
                continue;
            }

            if ($event === 'deleted') {
                if (! self::usesSoftDeletes($class)) {
                    continue;
                }

                $deletions[$class][(string) $entry->auditable_id][] = $entry;

                continue;
            }

            // `updated`: decide with the write path's own field whitelist, then
            // carry the field list to the row read below so the baseline check
            // runs against exactly those columns. Nothing restorable → no offer.
            $subject = new $class();
            $fields = self::restorableFields($subject, $entry, SensitiveFieldPolicy::for($subject));

            if ($fields === []) {
                continue;
            }

            $updates[$class][(string) $entry->auditable_id][] = [$entry, $fields];
        }

        if ($deletions === [] && $updates === []) {
            return $offered;
        }

        $serializer = app(BuildAuditPayload::class);

        foreach ($deletions as $class => $bySubject) {
            $subject = new $class();
            $key = (string) $subject->getKeyName();
            $column = (string) $subject->getDeletedAtColumn();
            $ids = self::queryableIds($subject, array_keys($bySubject));

            if ($ids === []) {
                continue;
            }

            try {
                // withTrashed(): the SoftDeletingScope would otherwise hide the
                // very rows a deletion rollback targets.
                $rows = $subject->newQuery()
                    ->withTrashed()
                    ->whereIn($key, $ids)
                    ->get([$key, $column]);
            } catch (Throwable) {
                // Availability is a read-only presentation probe: a subject
                // whose table is missing, renamed or otherwise unqueryable
                // costs its rows the control, never the page its render.
                continue;
            }

            foreach ($rows as $row) {
                $current = $row->getAttributes()[$column] ?? null;

                // A cleared timestamp means the deletion was already undone;
                // rows the query did not return are gone entirely. Neither is
                // ever offered.
                if ($current === null) {
                    continue;
                }

                foreach ($bySubject[(string) $row->getKey()] ?? [] as $entry) {
                    if (self::capturedDeletionMatches($entry, $column, $current, $serializer)) {
                        $offered[(int) $entry->id] = true;
                    }
                }
            }
        }

        foreach ($updates as $class => $bySubject) {
            $subject = new $class();
            $key = (string) $subject->getKeyName();
            $ids = self::queryableIds($subject, array_keys($bySubject));

            if ($ids === []) {
                continue;
            }

            // Read the union of every candidate column for this subject type, so
            // one query answers all its entries (plus the key for mapping back).
            $columns = [$key => $key];

            foreach ($bySubject as $bucket) {
                foreach ($bucket as $pair) {
                    foreach ($pair[1] as $field) {
                        $columns[$field] = $field;
                    }
                }
            }

            try {
                // Default scope: undoing an update on a trashed row is a 404 on
                // the write path, so a soft-deleted row is not offered here.
                $rows = $subject->newQuery()
                    ->whereIn($key, $ids)
                    ->get(array_values($columns));
            } catch (Throwable) {
                continue;
            }

            foreach ($rows as $row) {
                $attributes = $row->getAttributes();

                foreach ($bySubject[(string) $row->getKey()] ?? [] as $pair) {
                    [$entry, $fields] = $pair;
                    $current = [];

                    foreach ($fields as $field) {
                        $current[$field] = $attributes[$field] ?? null;
                    }

                    if (self::undoBaselineMismatch($entry, $fields, $current, $serializer) === null) {
                        $offered[(int) $entry->id] = true;
                    }
                }
            }
        }

        return $offered;
    }

    /**
     * `auditable_id` is a polymorphic string, so an integer-keyed subject can be
     * handed a value its driver rejects outright (Postgres errors on
     * `bigint = 'article-1'` rather than coercing it the way SQLite/MySQL do).
     * Only ids the key type can express are queried; the rest could never
     * resolve to a row anyway. Shared by both probe branches.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function queryableIds(Model $subject, array $ids): array
    {
        if ($subject->getKeyType() !== 'int') {
            return array_values($ids);
        }

        return array_values(array_filter($ids, static fn (string $id): bool => preg_match('/^-?\d+$/', $id) === 1));
    }

    private function builder(): BuildAuditPayload
    {
        return $this->payloadBuilder ?? app(BuildAuditPayload::class);
    }

    private function manager(): AuditManager
    {
        // Resolved at call time, never injected: mirrors RecordCustomAudit and
        // keeps the AuditManager binding acyclic.
        return app(AuditManager::class);
    }
}
