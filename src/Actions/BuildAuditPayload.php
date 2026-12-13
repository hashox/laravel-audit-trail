<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Actions;

use DateTimeInterface;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\AuditValueSanitizer;
use Hashox\AuditTrail\Support\SensitiveFieldPolicy;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use JsonSerializable;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Turns one raw lifecycle event into a column-ready, sanitized audit payload
 * (sanitization belongs inside the
 * manager, so callers may pass raw diffs).
 *
 * Responsibilities, in the order they run:
 * 1. **Snapshot selection** (`store_full_snapshot`): the changed
 * subset by default, the full pre/post attribute sets read back off the
 * live model when configured — `changed_fields` always keeps the changed
 * names either way.
 * 2. **Value serialization**: every stored value is
 * reduced to JSON-safe data — scalars stay themselves (null keeps meaning
 * "null", booleans stay booleans), date-times become `'Y-m-d H:i:s'` strings
 * like the business columns they mirror, enums use their backing value,
 * objects/DTOs/collections become nested arrays, and strings that are
 * themselves JSON documents are decoded so a `json` cast round-trips
 * nested rather than double-encoded. The `Audit` model's `array` cast does
 * the single encode on write; nothing un-representable reaches the column.
 * 3. **Sensitive-field policy**: the sanitizer
 * runs over the serialized sets and the changed-field list, so a secret is
 * stripped before it could ever reach storage or a queue payload
 * (the queue decision — stripping happens before enqueue).
 * 4. **Context mapping**: actor and request keys are
 * projected onto the columns with the column-length floors applied
 * (same limits {@see \Hashox\AuditTrail\Support\RequestSource} uses), and
 * caller/process metadata goes through the sanitizer's metadata pass.
 *
 * The output is a `forceFill`-ready attribute array for
 * {@see \Hashox\AuditTrail\Models\Audit::newFromEvent()} — no ids, no
 * timestamps, no storage decisions (those belong to the manager and
 * {@see PersistAuditEvent}).
 *
 * @internal Implementation detail (src/Actions/*); the public
 * surface is the `AuditManager::log` argument list
 * columns this produces.
 */
final class BuildAuditPayload
{
    /**
     * column-length floors for the context strings. A caller-supplied
     * log() context bypasses RequestSource's own truncation, so the project
     * limit is enforced here before the insert (fail-safe truncation, never a
     * driver-level QueryException).
     */
    private const MAX_LENGTHS = [
        'ip_address' => 45,
        'method' => 10,
        'url' => 199,
        'user_agent' => 2000,
        'request_id' => 255,
        'guard' => 255,
        'source' => 25,
        'user_type' => 255,
        'user_name' => 255,
        'user_email' => 255,
    ];

    /**
     * Date-time storage format — the column value Laravel itself writes
     * for timestamps, so audits and business rows compare equal in queries.
     */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param  string  $event  created | updated | deleted | custom name
     * @param  array<string, mixed>  $old  raw pre-change attribute values
     * @param  array<string, mixed>  $new  raw post-change attribute values
     * @param  array<string, mixed>  $context  caller-supplied context keys
     * @param  bool  $custom  custom-write mode: the changed-list rule is
     * lifecycle-specific, so a custom record stores the
     * changed names of whatever old/new sides the caller
     * declared instead of null
     * @return array<string, mixed> column => value
     */
    public function build(
        string $event,
        AuditConfig $config,
        Model|string|null $subject,
        array $old,
        array $new,
        array $context,
        bool $custom = false,
    ): array {
        $model = $subject instanceof Model ? $subject : null;
        $policy = SensitiveFieldPolicy::for($model);
        $sanitizer = new AuditValueSanitizer($policy);

        [$oldSet, $newSet, $changed] = $this->selectSnapshots($event, $config, $model, $old, $new, $custom);

        $sanitized = $sanitizer->persist(
            $this->serializeSet($oldSet),
            $this->serializeSet($newSet),
            $changed,
        );

        $metadata = $sanitizer->metadata($this->metadataFor($context));

        return [
            'event' => $event,
            'auditable_type' => $model !== null ? $model::class : (is_string($subject) ? $subject : null),
            'auditable_id' => $this->auditableId($model),
            // JSON columns hold the value sets as built: empty
            // old set for created and empty new set for deleted are
            // stored as `[]`, so "no side for this event" reads as an empty
            // set rather than as "nothing was captured".
            'old_values' => $sanitized['old'],
            'new_values' => $sanitized['new'],
            // The changed-field list is an update concept for
            // lifecycle rows; a custom row (defined record) keeps
            // the names its declared old/new sides actually changed.
            'changed_fields' => $custom
                ? $sanitized['changed']
                : ($event === 'updated' ? $sanitized['changed'] : null),
            ...$this->actorColumns($context, $config),
            ...$this->contextColumns($context),
            'metadata' => $metadata !== [] ? $metadata : null,
        ];
    }

    // ------------------------------------------------------------------
    // 1. Snapshot selection (store_full_snapshot)
    // ------------------------------------------------------------------

    /**
     * Default path: the event site already hands the changed subset (the
     * observer's dirty-tracking knowledge). Full-snapshot path: re-read the
     * complete raw attribute sets from the live model — at capture time
     * `getAttributes()` is the post-change state and `getRawOriginal()` the
     * pre-change one, because Eloquent fires `updated` before syncOriginal()
     * — and derive the changed names from them, so `changed_fields` stays
     * accurate either way.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: list<string>}
     */
    private function selectSnapshots(string $event, AuditConfig $config, ?Model $model, array $old, array $new, bool $custom = false): array
    {
        $changed = $this->changedNames($event, $old, $new, $custom);

        if (! $config->storeFullSnapshot || $model === null) {
            return [$old, $new, $changed];
        }

        if ($custom) {
            // subjects are not dirty-tracked in the audit sense — the
            // caller-declared sides ARE the snapshot; only re-diff the names.
            return [$old, $new, $this->diffNames($old, $new)];
        }

        if ($event === 'updated') {
            $rawOld = $model->getRawOriginal();
            $rawNew = $model->getAttributes();

            return [$rawOld, $rawNew, $this->diffNames($rawOld, $rawNew)];
        }

        if ($event === 'created') {
            // A creation has no old side, even in snapshot mode.
            return [[], $model->getAttributes(), $changed];
        }

        // deleted: the pre-deletion full state, no new-value side at all.
        return [$model->getAttributes(), [], []];
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return list<string>
     */
    private function changedNames(string $event, array $old, array $new, bool $custom = false): array
    {
        // Only updates carry a changed-field list — custom writes
        // always do, over whatever sides the caller declared.
        if (! $custom && $event !== 'updated') {
            return [];
        }

        return array_values(array_unique([...array_map(strval(...), array_keys($old)), ...array_map(strval(...), array_keys($new))]));
    }

    /**
     * Changed names recomputed from a full snapshot pair: the union of keys
     * whose scalarized values differ (added and removed columns count).
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return list<string>
     */
    private function diffNames(array $old, array $new): array
    {
        $names = [];

        foreach (array_unique([...array_map(strval(...), array_keys($old)), ...array_map(strval(...), array_keys($new))]) as $name) {
            $before = $this->scalarize($old[$name] ?? null);
            $after = $this->scalarize($new[$name] ?? null);

            if ($before !== $after) {
                $names[] = $name;
            }
        }

        return $names;
    }

    // ------------------------------------------------------------------
    // 2. Value serialization
    // ------------------------------------------------------------------

    /**
     * Value serialization for one stored set.
     *
     * Public within the package: the restore seam compares a freshly
     * read row against a stored snapshot, which is only sound if both sides go
     * through the identical representation pass — reusing this instead of a
     * second serializer keeps that guarantee (actions are internal by design).
     *
     * @param  array<string, mixed>  $values
     * @return array<array-key, mixed>
     */
    public function serializeSet(array $values): array
    {
        $out = [];

        foreach ($values as $key => $value) {
            $out[is_int($key) ? $key : (string) $key] = $this->toColumnValue($value);
        }

        return $out;
    }

    /**
     * One stored value: scalars stay themselves,
     * strings that *are* a JSON document (a `json` cast read raw from the
     * column) are decoded so the value round-trips as nested JSON instead of
     * double-encoded text, and structures are reduced recursively. The Audit
     * model's `array` cast performs the single json_encode on write, so the
     * round-trip is identical on every supported driver.
     *
     * Anything that cannot be represented degrades to the sanitizer's
     * placeholder: an entry that says "value not representable" beats a
     * dropped audit event, and no exception may escape into the business
     * mutation (that would contradict the queue decision's fail-open).
     */
    private function toColumnValue(mixed $value): mixed
    {
        if (is_string($value)) {
            $decoded = $this->decodeJson($value);

            return $decoded ?? $value;
        }

        try {
            return $this->scalarize($value);
        } catch (Throwable) {
            return AuditValueSanitizer::PLACEHOLDER;
        }
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function decodeJson(string $value): ?array
    {
        if (! str_starts_with(ltrim($value), '{') && ! str_starts_with(ltrim($value), '[')) {
            return null;
        }

        try {
            $decoded = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * One value => scalar / nested array. Casts surface here as Carbon,
     * Enum, Collection, DTO or plain objects; the observer hands raw values,
     * manual callers may hand anything.
     */
    private function scalarize(mixed $value, int $depth = 0): mixed
    {
        if ($depth >= 32) {
            return AuditValueSanitizer::PLACEHOLDER;
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(self::DATETIME_FORMAT);
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $key => $item) {
                $out[is_int($key) ? $key : (string) $key] = $this->scalarize($item, $depth + 1);
            }

            return $out;
        }

        if ($value instanceof JsonSerializable) {
            return $this->scalarize($value->jsonSerialize(), $depth + 1);
        }

        if ($value instanceof Throwable) {
            // Exception-ish DTOs: class + message only, never traces or
            // previous-exception payloads (safeguard on message data).
            return ['class' => $value::class, 'message' => $value->getMessage()];
        }

        if (is_object($value)) {
            return $this->scalarize(get_object_vars($value), $depth + 1);
        }

        // Resources and anything else not representable.
        return AuditValueSanitizer::PLACEHOLDER;
    }

    // ------------------------------------------------------------------
    // 4. Actor / request-context mapping
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     */
    private function metadataFor(array $context): ?array
    {
        $metadata = $context['metadata'] ?? null;

        return is_array($metadata) ? $metadata : null;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function actorColumns(array $context, AuditConfig $config): array
    {
        $user = $context['user'] ?? null;

        // No actor of any kind when user tracking is disabled — the
        // resolver already honors the toggle, this guards caller overrides.
        if (! is_array($user) || ! $config->userEnabled || ($user['id'] ?? null) === null) {
            return ['user_id' => null, 'user_type' => null, 'user_name' => null, 'user_email' => null];
        }

        return [
            'user_id' => is_int($user['id']) || is_string($user['id']) ? $user['id'] : $this->scalarize($user['id']),
            'user_type' => isset($user['type']) ? (string) $user['type'] : null,
            // optional display fields: present only when resolved.
            'user_name' => isset($user['name']) ? (string) $user['name'] : null,
            'user_email' => isset($user['email']) ? (string) $user['email'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function contextColumns(array $context): array
    {
        $columns = [
            'ip_address' => $context['ip'] ?? null,
            'user_agent' => $context['user_agent'] ?? null,
            'url' => $context['url'] ?? null,
            'method' => $context['method'] ?? null,
            'source' => $context['source'] ?? null,
            'request_id' => $context['request_id'] ?? null,
            'guard' => $context['guard'] ?? null,
            'tenant_id' => $context['tenant_id'] ?? null,
        ];

        foreach ($columns as $column => $value) {
            if ($value === null) {
                continue;
            }

            $text = is_string($value) ? $value : (string) $this->scalarize($value);
            $limit = self::MAX_LENGTHS[$column] ?? 255;

            if (strlen($text) > $limit) {
                $text = $column === 'user_agent'
                    ? substr($text, 0, $limit)
                    : substr($text, 0, $limit - 1) . '…';
            }

            $columns[$column] = $text;
        }

        return $columns;
    }

    private function auditableId(?Model $model): ?string
    {
        $key = $model?->getKey();

        // makes auditable_id required: model lifecycle events always
        // have a key, and the public custom paths funnel through
        // RecordCustomAudit, which rejects an un-persisted subject before it
        // reaches here. A null return is therefore only reachable via a
        // direct recordCustom() misuse (the NOT NULL column rejects it).
        return $key === null ? null : (string) $key;
    }
}
