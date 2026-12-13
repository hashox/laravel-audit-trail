<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Support;

use DateTimeInterface;
use Hashox\AuditTrail\Models\Audit;
use JsonSerializable;
use Stringable;
use Throwable;

/**
 * Shared, theme-independent value and diff presenter: both themes' Blade components call
 * these statics, so boolean/date/null/JSON/long-text formatting and the
 * added/removed/modified classification exist exactly once.
 *
 * Data-source contract (floor): the diff and values entry
 * points consume ONLY the {@see Audit} model's sanitized presentation
 * methods (`diffView`/`changedFieldsView`/`rawJson` —), so
 * hidden and excluded fields are already removed and `masked_fields`
 * values are already masked before this class sees
 * a value; nothing here ever reads raw columns. Formatting single values
 * is pure and works on any already-sanitized input.
 *
 * Output contract: every method returns PLAIN display strings (never
 * pre-escaped HTML) — views must render them through `{{ }}`/`e()`
 * (HTML/JSON payloads are escaped by the consuming Blade, and
 * {@see self::escape()} is the documented sink for attribute contexts).
 * All user-visible words come through the `audit-trail::messages.*`
 * namespace (theming.md) so every theme localizes
 * identically.
 *
 * @internal Implementation detail per the public-API decision (src/Support/*):
 * replaceable in any release. Consumers rely on the rendered
 * behavior (formatted values, diff rows) and the Audit model's
 * display methods, not on this class.
 */
final class AuditPresenter
{
    /**
     * Field had no value before, has one now.
     */
    public const KIND_ADDED = 'added';

    /**
     * Field had a value before, has none now.
     */
    public const KIND_REMOVED = 'removed';

    /**
     * Field has both an old and a new value and they differ.
     */
    public const KIND_MODIFIED = 'modified';

    /**
     * "long text values truncated in list view": list context clips
     * plain text at this length; detail context renders the full expandable
     * value.
     */
    public const LIST_TRUNCATE = 120;

    /**
     * @var array<string, string> date_format keyword => translated
     * format pattern ('default' is the
     * package's built-in readable display format)
     */
    private const DATE_PRESETS = [
        'default' => 'Y-m-d H:i:s',
        'date' => 'Y-m-d',
        'datetime' => 'Y-m-d H:i:s',
        'human' => 'j F Y H:i',
    ];

    /**
     * Strict shape test for stringly datetimes. A bare number, a 1–2 digit
     * "day" or a time-like string is deliberately NOT matched — mislabeling
     * numeric values as dates is the named risk (e.g. `13` stays
     * `13`). Only full ISO-8601 datetimes and `Y-m-d` dates qualify.
     */
    private const DATETIME_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})([ T]\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?([+-]\d{2}:?\d{2}|Z)?)?$/';

    // ------------------------------------------------------------------
    // Single-value formatting
    // ------------------------------------------------------------------

    /**
     * Format one sanitized value for display.
     *
     * Recognized kinds: boolean `true`/`false` → Yes/No (only real
     * PHP booleans; `'1'`/`1` stay numeric strings so generic formatting can
     * never mislabel a number as a boolean). A string value from a known
     * boolean-cast model attribute may opt in via `$booleanCast`.
     * `null`/`''` → the localized `Unknown` label ("null
     * values shown clearly").
     * ISO datetime/date strings and `DateTimeInterface` values are converted
     * to `audit-trail.default_timezone` (app fallback) and formatted with
     * `audit-trail.date_format` in the app locale; JSON-looking
     * strings/arrays/objects become pretty-printed JSON (the formatted viewer);
     * anything else is returned as its string form.
     *
     * The return value is a PLAIN string — escape at the output sink.
     */
    public static function format(mixed $value, bool $booleanCast = false): string
    {
        if ($value === null) {
            return self::trans('unknown');
        }

        if (is_bool($value)) {
            return self::formatBoolean($value);
        }

        if ($value instanceof DateTimeInterface) {
            return self::formatDateTime($value);
        }

        if (is_array($value) || $value instanceof JsonSerializable) {
            return self::formatJson($value);
        }

        if (is_string($value)) {
            if ($booleanCast && ($value === '1' || $value === '0' || $value === 'true' || $value === 'false')) {
                return self::formatBoolean($value === '1' || $value === 'true');
            }

            $text = $value;
        } elseif (is_object($value)) {
            // Unknown object shapes (DTOs left by the sanitizer) go through
            // the JSON viewer rather than a `__toString` that could smuggle
            // markup into an unescaped context.
            return self::formatJson($value);
        } elseif (is_float($value)) {
            // Integral floats render without trailing `.0` noise (2.0 -> "2");
            // real fractions keep PHP's cast form, and non-finite/inflated
            // values are excluded from the int shortcut so nothing is
            // silently truncated.
            $text = $value === floor($value) && is_finite($value) && abs($value) < 1e15
                ? (string) (int) $value
                : (string) $value;
        } else {
            $text = (string) $value;
        }

        if ($text === '') {
            return self::trans('unknown');
        }

        if (self::isDateString($text)) {
            return self::formatDateTime($text);
        }

        if (self::looksLikeJson($text)) {
            return self::formatJson($text);
        }

        return $text;
    }

    /**
     * helper exposed for presenters/tests: real booleans only.
     */
    public static function formatBoolean(bool $value): string
    {
        return self::trans($value ? 'yes' : 'no');
    }

    /**
     * Truncate plain text for list context; multibyte-safe, appends
     * a Unicode ellipsis when content was removed.
     */
    public static function truncate(string $text, int $limit = self::LIST_TRUNCATE): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $limit)) . '…';
    }

    /**
     * Whether a formatted value needs the expandable long-text treatment
     * the view wraps it in `<details>` when this is true.
     */
    public static function isLongText(mixed $value): bool
    {
        return is_string($value) && ! self::looksLikeJson($value) && mb_strlen($value) > self::LIST_TRUNCATE;
    }

    // ------------------------------------------------------------------
    // Diff rows
    // ------------------------------------------------------------------

    /**
     * Presentation rows for one audit event's diff: consumes the sanitized
     * {@see Audit::diffView()} (hidden/excluded fields already stripped —
     * floor can never reach this path) and classifies each visible
     * changed field into:
     *
     * ```
     * ['field' => string, 'kind' => added|removed|modified,
     * 'kind_label' => string, 'old' => string, 'new' => string,
     * 'raw_old' => mixed, 'raw_new' => mixed,
     * 'is_long_old' => bool, 'is_long_new' => bool]
     * ```
     *
     * Old/new are {@see self::format()}'ed plain strings; `raw_old`/`raw_new`
     * carry the pre-format sanitized values so the view can pick the JSON
     * viewer via {@see self::looksLikeJsonValue()}; `is_long_old`/`is_long_new`
     * flag each side separately for the expandable renderer, so a
     * long new value never drags a short old value into an expander.
     * Create events
     * (empty old set) classify every field as added, delete events as
     * removed — matching how the capture seam writes them.
     *
     * @return list<array{field: string, kind: string, kind_label: string, old: string, new: string, raw_old: mixed, raw_new: mixed, is_long_old: bool, is_long_new: bool}>
     */
    public static function diffRows(Audit $audit, bool $allowHiddenOverride = false): array
    {
        $rows = [];

        foreach ($audit->diffView($allowHiddenOverride) as $field => $pair) {
            $old = $pair['old'] ?? null;
            $new = $pair['new'] ?? null;
            $kind = self::classify($old, $new, $audit->event);

            $rows[] = [
                'field' => (string) $field,
                'kind' => $kind,
                'kind_label' => self::trans($kind),
                'old' => self::format($old),
                'new' => self::format($new),
                'raw_old' => $old,
                'raw_new' => $new,
                'is_long_old' => self::isLongText($old),
                'is_long_new' => self::isLongText($new),
            ];
        }

        return $rows;
    }

    /**
     * Whether a raw (already-sanitized) value should render through the
     * formatted-JSON viewer: exposed so the diff component can
     * pick `<pre><code>` markup instead of an inline cell. Accepts the
     * pre-format shape — arrays/objects and JSON-looking strings — never
     * the formatted output, so the caller decides on the stored value.
     */
    public static function looksLikeJsonValue(mixed $value): bool
    {
        return self::looksLikeJson($value);
    }

    /**
     * classification, exposed for tests and the
     * values-card consumer: "empty" means null or the empty
     * string/array — a field that had a value and now has none is removed,
     * one that had none and now has a value is added, otherwise modified.
     */
    public static function classify(mixed $old, mixed $new, ?string $event = null): string
    {
        if ($event === 'created') {
            return self::KIND_ADDED;
        }

        if ($event === 'deleted') {
            return self::KIND_REMOVED;
        }

        $oldEmpty = self::isEmpty($old);
        $newEmpty = self::isEmpty($new);

        return match (true) {
            $oldEmpty && ! $newEmpty => self::KIND_ADDED,
            ! $oldEmpty && $newEmpty => self::KIND_REMOVED,
            default => self::KIND_MODIFIED,
        };
    }

    // ------------------------------------------------------------------
    // Values card / raw JSON viewer
    // ------------------------------------------------------------------

    /**
     * `['label' => formatted]` map for the old/new values cards:
     * only changed, visible fields are included (highlight is the
     * view's job on top of {@see self::diffRows()} kinds).
     *
     * @return array<string, string>
     */
    public static function valueMap(?array $values): array
    {
        $out = [];

        foreach ($values ?? [] as $key => $value) {
            $out[(string) $key] = self::format($value);
        }

        return $out;
    }

    /**
     * raw-data viewer: pretty-printed JSON for a sanitized row
     * (typically `Audit::rawJson()`). The result is a plain string — the
     * view MUST render it escaped inside `<pre><code>` (HTML stored
     * in JSON values stays inert text).
     */
    public static function rawJsonViewer(array $payload): string
    {
        try {
            return (string) json_encode(
                $payload,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (Throwable) {
            // Unencodable structures (invalid UTF-8 in host data) degrade to
            // the generic placeholder rather than throwing inside a view.
            return AuditValueSanitizer::PLACEHOLDER;
        }
    }

    /**
     * The documented escaping sink for attribute contexts and
     * non-Blade renderers; Blade views use `{{ }}`, which applies the same
     * flags. `ENT_SUBSTITUTE` keeps invalid UTF-8 from blanking the whole
     * string.
     */
    public static function escape(mixed $value): string
    {
        return htmlspecialchars(
            (string) (self::isStringifiable($value) ? $value : self::format($value)),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8',
        );
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    private static function isStringifiable(mixed $value): bool
    {
        return is_scalar($value) || $value instanceof Stringable;
    }

    /**
     * Strict calendar check behind DATETIME_PATTERN: rejects rolled-over
     * dates like 2026-02-30 (lesson — parser calls silently accept
     * impossible days) so they stay plain text instead of becoming a fake
     * date.
     */
    private static function isDateString(string $text): bool
    {
        if (preg_match(self::DATETIME_PATTERN, $text, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /**
     * Whether a value is JSON-shaped (object/array) for rendering purposes
     * — exposed so masked composite values (`masked_fields` names
     * whose sanitized output stays a JSON structure or JSON string)
     * are recognized by views and the sanitizer with one shared test.
     * Strict: only decodable object/array shapes qualify — a bare number
     * or quoted scalar is not "JSON" for display purposes.
     */
    public static function looksLikeJson(mixed $value): bool
    {
        if (is_array($value) || $value instanceof JsonSerializable) {
            return true;
        }

        if (! is_string($value)) {
            return false;
        }

        $trimmed = ltrim($value);

        if (! str_starts_with($trimmed, '{') && ! str_starts_with($trimmed, '[')) {
            return false;
        }

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return false;
        }

        return is_array($decoded);
    }

    /**
     * Application timezone + locale formatting. Values are stored
     * in the app write timezone; we convert to `default_timezone` when set
     * and format with the `date_format` keyword (or a raw pattern when the
     * config carries one). Unparseable strings fall back to verbatim text,
     * never a fabricated date.
     */
    private static function formatDateTime(string|DateTimeInterface $value): string
    {
        try {
            $date = $value instanceof DateTimeInterface
                ? \Illuminate\Support\Carbon::instance($value)
                : \Illuminate\Support\Carbon::parse($value);
        } catch (Throwable) {
            return $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
        }

        $timezone = config('audit-trail.default_timezone') ?? config('app.timezone', 'UTC');
        $date = $date->timezone((string) $timezone);

        $format = (string) config('audit-trail.date_format', 'default');
        $pattern = self::DATE_PRESETS[$format] ?? $format;

        // translatedFormat falls back to the raw pattern when no locale
        // translation files exist, keeping this dependency-free (of
        // harness: package ships no lang vendor files).
        return $date->translatedFormat($pattern);
    }

    /**
     * JSON strings, arrays and JSON-serializable values
     * render as an indented viewer. Invalid UTF-8 or unencodable inputs
     * degrade to the string form rather than throwing in a view.
     */
    private static function formatJson(array|string|object $value): string
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return $value;
            }
        }

        try {
            return (string) json_encode(
                $value,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (Throwable) {
            return is_string($value) ? $value : AuditValueSanitizer::PLACEHOLDER;
        }
    }

    private static function trans(string $key): string
    {
        return (string) trans('audit-trail::messages.' . $key);
    }
}
