<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Support;

use JsonSerializable;
use Stringable;
use Throwable;

/**
 * Applies a {@see SensitiveFieldPolicy} to every value that could reach
 * storage or a display surface, following the queue decision's payload
 * snapshot rule: stripping happens **before** enqueue/persist.
 *
 * Three pipelines, one recursive walker:
 * - {@see persist()} — old/new/changed sets handed to the manager before
 * they reach {@see \Hashox\AuditTrail\Contracts\AuditStorage}: excluded
 * names are removed at every nesting depth;
 * - {@see display()} — list/detail/diff/raw-JSON presentation of already
 * stored rows: hidden names are removed, masked names are masked;
 * - {@see displayWithHiddenMasked()} — the explicit hidden-field override
 * ("unless explicitly allowed"): a re-admitted hidden value is
 * rendered masked, never raw.
 *
 * Matching (exact + glob patterns, case-insensitive) is delegated to the
 * policy and applied at **every nesting depth** of arrays, objects and
 * JSON-encoded string values, so excluded data cannot hide inside nested
 * payloads or stringly-typed JSON columns (goal here): a JSON string
 * whose decoded content changed is re-encoded, everything else passes
 * through verbatim.
 *
 * Recursion is depth-bounded (defensive against cyclic/hostile payloads)
 * and inputs are never mutated in place — sanitized copies only.
 *
 * @internal Implementation detail per the public-API decision (src/Support/*):
 * replaceable in any release. Consumers rely on the manager
 * sanitizing and on the Audit model's presentation
 * methods, not on this class.
 */
final class AuditValueSanitizer
{
    /**
     * Replacement written for excluded/hidden keys found **nested** below
     * the top level. Top-level excluded keys are removed entirely (data
     * minimization); the placeholder keeps the nested shape readable
     * without exposing the value (allows either; the placeholder is
     * the fail-visible choice).
     */
    public const PLACEHOLDER = '[filtered:***]';

    /**
     * Nested-structure depth limit; deeper paths collapse to the placeholder.
     */
    private const MAX_DEPTH = 32;

    public function __construct(
        private readonly SensitiveFieldPolicy $policy,
    ) {}

    /**
     * Sanitize an old/new pair plus the changed-field list for persistence
     * (manager seam; the custom-event `metadata` payload uses metadata()).
     *
     * @param  array<array-key, mixed>|null  $old
     * @param  array<array-key, mixed>|null  $new
     * @return array{old: array<array-key, mixed>, new: array<array-key, mixed>, changed: list<string>}
     */
    public function persist(?array $old, ?array $new, ?array $changed = null): array
    {
        return [
            'old' => $this->strip($old ?? [], top: true),
            'new' => $this->strip($new ?? [], top: true),
            'changed' => $this->changedNames($changed ?? [], $old ?? [], $new ?? []),
        ];
    }

    /**
     * Sanitize a custom-event metadata array for persistence. `context.metadata`
     * gets the same rules as model value sets.
     *
     * @param  array<array-key, mixed>|null  $metadata
     * @return array<array-key, mixed>
     */
    public function metadata(?array $metadata): array
    {
        return $this->strip($metadata ?? [], top: true);
    }

    /**
     * Presentation pass for stored data (list, detail, diff, raw JSON): hidden
     * names are removed, masked names are masked, excluded
     * names (e.g. legacy rows written before their name entered the floor)
     * are treated exactly like hidden so they can never surface.
     *
     * @param  array<array-key, mixed>|null  $data
     * @return array<array-key, mixed>
     */
    public function display(?array $data): array
    {
        return $this->render($data ?? [], revealHidden: false);
    }

    /**
     * Explicit-override display pass: hidden names re-admitted by a
     * caller-owned, documented authorization step are rendered **masked**
     * via the policy strategy — this method can never emit a raw hidden
     * value. excluded names stay removed even under the override
     * (the floor is non-removable; owner decision "exclude floor wins").
     *
     * @param  array<array-key, mixed>|null  $data
     * @return array<array-key, mixed>
     */
    public function displayWithHiddenMasked(?array $data): array
    {
        return $this->render($data ?? [], revealHidden: true);
    }

    /**
     * The documented masking step: delegates a single value to
     * {@see ValueMasker::mask()} with a strategy keyword (`email`,
     * `phone`, `card`; anything else → generic fixed-width full mask).
     * Used for masked_fields and for hidden overrides
     * centralized the shapes themselves, this is the compatibility seam
     * the resolver layer ({@see \Hashox\AuditTrail\Resolvers\GuardUserResolver})
     * keeps calling for actor display fields.
     */
    public function mask(mixed $value, string $strategy): mixed
    {
        return ValueMasker::mask($value, $strategy);
    }

    // ------------------------------------------------------------------
    // Persistence pipeline
    // ------------------------------------------------------------------

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function strip(array $data, bool $top, int $depth = 0): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            $name = is_string($key) ? $key : null;

            if ($name !== null && ($this->policy->isExcluded($name) || $this->policy->isHidden($name))) {
                // Hidden ⊆ excluded by default and both block persistence,
                // so a blocked top-level key is dropped and a
                // nested one replaced by the placeholder.
                if (! $top) {
                    $out[$key] = self::PLACEHOLDER;
                }

                continue;
            }

            // include filter: names model attributes, so it applies at
            // the top level only; nested structures belong to an admitted
            // parent and get exclusion rules, not include rules.
            if ($top && $name !== null && ! $this->policy->isIncluded($name)) {
                continue;
            }

            $out[$key] = $this->stripValue($value, $depth);
        }

        return $out;
    }

    private function stripValue(mixed $value, int $depth): mixed
    {
        if ($depth >= self::MAX_DEPTH) {
            return self::PLACEHOLDER;
        }

        if (is_array($value)) {
            return $this->strip($value, top: false, depth: $depth + 1);
        }

        if (is_object($value)) {
            return $this->strip($this->objectToArray($value), top: false, depth: $depth + 1);
        }

        if (is_string($value)) {
            return $this->stripJsonString($value, $depth);
        }

        return $value;
    }

    /**
     * Decode a JSON-object/array string, sanitize it and re-encode only
     * when something was filtered; anything else passes through verbatim.
     */
    private function stripJsonString(string $value, int $depth): string
    {
        $decoded = $this->decodeJson($value);

        if ($decoded === null) {
            return $value;
        }

        $sanitized = $this->strip($decoded, top: false, depth: $depth + 1);

        if ($sanitized === $decoded) {
            return $value;
        }

        return (string) json_encode(
            $sanitized,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Effective changed-field names after sanitization: the caller-provided
     * list (or the union of old/new top-level keys when absent) filtered
     * through the same exclusion/include rules, so `changed_fields` cannot
     * name a field whose values were stripped.
     *
     * @param  list<string>  $changed
     * @param  array<array-key, mixed>  $old
     * @param  array<array-key, mixed>  $new
     * @return list<string>
     */
    private function changedNames(array $changed, array $old, array $new): array
    {
        $names = $changed !== []
            ? array_values(array_map(strval(...), $changed))
            : array_values(array_map(strval(...), array_keys($old + $new)));

        $survivors = [];

        foreach ($names as $name) {
            if ($this->policy->isExcluded($name)
                || $this->policy->isHidden($name)
                || ! $this->policy->isIncluded($name)) {
                continue;
            }

            $survivors[] = $name;
        }

        return array_values(array_unique($survivors));
    }

    // ------------------------------------------------------------------
    // Display pipeline
    // ------------------------------------------------------------------

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function render(array $data, bool $revealHidden): array
    {
        return $this->walk($data, top: true, revealHidden: $revealHidden);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function walk(array $data, bool $top, bool $revealHidden, int $depth = 0): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            $name = is_string($key) ? $key : null;

            if ($name !== null && $this->policy->isExcluded($name)) {
                // floor: never displayed, override or not.
                if (! $top) {
                    $out[$key] = self::PLACEHOLDER;
                }

                continue;
            }

            if ($name !== null && $this->policy->isHidden($name)) {
                if (! $revealHidden) {
                    // Default: absent from list/detail/diff/raw JSON.
                    if (! $top) {
                        $out[$key] = self::PLACEHOLDER;
                    }

                    continue;
                }

                // Override: present, but only through the documented
                // masking step — never the raw value (kinds: null and
                // bool pass through, structures keep their shape).
                $out[$key] = ValueMasker::mask($value, $this->policy->maskStrategy($name));

                continue;
            }

            if ($name !== null && $this->policy->isMasked($name)) {
                $out[$key] = ValueMasker::mask($value, $this->policy->maskStrategy($name));

                continue;
            }

            $out[$key] = $this->walkValue($value, $revealHidden, $depth);
        }

        return $out;
    }

    private function walkValue(mixed $value, bool $revealHidden, int $depth): mixed
    {
        if ($depth >= self::MAX_DEPTH) {
            return self::PLACEHOLDER;
        }

        if (is_array($value)) {
            return $this->walk($value, top: false, revealHidden: $revealHidden, depth: $depth + 1);
        }

        if (is_object($value)) {
            return $this->walk($this->objectToArray($value), top: false, revealHidden: $revealHidden, depth: $depth + 1);
        }

        if (is_string($value)) {
            $decoded = $this->decodeJson($value);

            if ($decoded === null) {
                return $value;
            }

            $walked = $this->walk($decoded, top: false, revealHidden: $revealHidden, depth: $depth + 1);

            return $walked === $decoded ? $value : (string) json_encode(
                $walked,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        }

        return $value;
    }

    // ------------------------------------------------------------------
    // Shared helpers
    // ------------------------------------------------------------------

    /**
     * Flatten an object leaf to a plain array for recursion: Eloquent casts
     * and accessors surface as JsonSerializable or DateTimeImmutable,
     * consumer DTOs as plain objects ("objects, casts").
     *
     * @return array<array-key, mixed>
     */
    private function objectToArray(object $value): array
    {
        if ($value instanceof JsonSerializable) {
            $data = $value->jsonSerialize();
        } elseif ($value instanceof Stringable) {
            return ['value' => (string) $value];
        } else {
            $data = get_object_vars($value);
        }

        return is_array($data) ? $data : ['value' => $data];
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function decodeJson(string $value): ?array
    {
        $trimmed = ltrim($value);

        if (! str_starts_with($trimmed, '{') && ! str_starts_with($trimmed, '[')) {
            return null;
        }

        try {
            $decoded = json_decode($trimmed, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
