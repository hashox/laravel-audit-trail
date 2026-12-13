<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Support;

use JsonSerializable;
use Stringable;
use Throwable;

/**
 * The single masking implementation for every masked value the package
 * shows (`masked_fields`).
 *
 * Before the mask shapes lived inside
 * {@see AuditValueSanitizer::mask()}; centralizing them here means list,
 * detail, diff, raw JSON, the hidden override and actor display
 * fields (via {@see \Hashox\AuditTrail\Resolvers\GuardUserResolver})
 * all render exactly the same `a***@example.com` / `+94*******` /
 * `**** **** **** 1234` shapes from one code path.
 *
 * Presentation-only invariant (known risk "masked output is mistakenly
 * used as restore input"): masking NEVER changes stored data. Rows keep
 * their original values in the columns, so an authorized restore consumer
 * (v1.1, permission-gated, not shipped in v1.0) reads the raw
 * columns through the in-package seams and can never receive a mask as
 * restore input. Masked output is also deliberately not invertible and
 * not format-preserving beyond the example shapes.
 *
 * Value-kind rules (fixes the gaps):
 * - `null` and `''` pass through unchanged — a fabricated mask would
 * claim a secret exists where none was stored, and the presenter
 * already renders both as the localized "Unknown";
 * - booleans pass through unchanged (structure and type preserved; the
 * presenter shows Yes/No);
 * - numbers mask to the fixed-width generic mask — digits ARE the value,
 * so keeping any of them would reveal it;
 * - strings mask by strategy; the generic mask is FIXED WIDTH so the
 * mask length does not leak value length and short values never leak
 * their content through a too-short mask (a known risk);
 * - arrays and objects keep their shape — every string/numeric leaf is
 * masked, non-string leaves recurse under the same rules ("nested
 * JSON without corrupting structure");
 * - JSON-shaped strings are decoded, masked key-by-key and re-encoded,
 * so a serialized payload stays valid JSON with masked values inside.
 *
 * Which name maps to which strategy is decided by
 * {@see SensitiveFieldPolicy::maskStrategy()} (configured per-name
 * keyword, else name-shape heuristic); this class only turns a value
 * into its masked shape and never consults configuration.
 *
 * @internal Implementation detail per the public-API decision (src/Support/*):
 * replaceable in any release. Consumers rely on the masked output
 * of the sanitizer/display surface, not on this class.
 */
final class ValueMasker
{
    /**
     * Strategy keywords — the values a `masked_fields` entry may map to
     * and the resolution target of {@see SensitiveFieldPolicy::maskStrategy()}.
     */
    public const EMAIL = 'email';
    public const PHONE = 'phone';
    public const CARD = 'card';
    public const DEFAULT_MASK = 'default';

    /**
     * Fixed width of the generic mask and of masked digits/tails. Bounded
     * decision: replaces the length-derived mask
     * (`min(12, len-1)`), which leaked value length and — for values of at
     * most two characters — literally returned the first character of the
     * secret. A constant width reveals nothing and matches
     * example shapes (`+94*******` also masks a fixed seven stars).
     */
    public const GENERIC_WIDTH = 12;

    /**
     * How many leading characters the email mask keeps visible
     * (`a***@example.com`). Local parts shorter than this get the
     * fully masked local part instead — one visible character of a
     * two-character local part would expose half the secret.
     */
    private const EMAIL_VISIBLE_PREFIX = 1;

    private const EMAIL_MASK = '***';
    private const PHONE_DIGITS = 2;
    private const PHONE_MASK = '*******';
    private const CARD_GROUPS = '**** **** **** ';
    private const CARD_LAST_DIGITS = 4;

    /**
     * Mask one value with a strategy keyword. Unknown keywords degrade to
     * the generic full mask (fail-toward-hidden, never raw passthrough).
     *
     * Types are preserved where preservation is safe: null, bool,
     * and the array/object shape recurse; everything a human could read a
     * secret out of becomes asterisks.
     */
    public static function mask(mixed $value, string $strategy = self::DEFAULT_MASK): mixed
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value,
            is_array($value) => self::maskStructure($value, $strategy),
            $value instanceof Stringable => self::maskString((string) $value, $strategy),
            is_object($value) => self::maskStructure(self::structureOf($value), $strategy),
            is_string($value) => self::maskString($value, $strategy),
            // Numbers mask to the fixed-width generic mask (digits ARE the
            // value); remaining types (resources and other unreadable
            // shapes) must not cast into a string that leaks something
            // ("Resource id #4").
            is_int($value) || is_float($value) => self::genericMask(),
            default => AuditValueSanitizer::PLACEHOLDER,
        };
    }

    /**
     * Mask every leaf of an array-shaped structure, keeping keys, nesting
     * and list order. The display walker hands flattened object
     * arrays here so a masked composite stays a readable composite.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function maskStructure(array $data, string $strategy = self::DEFAULT_MASK): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            $out[$key] = self::mask($value, $strategy);
        }

        return $out;
    }

    /**
     * Whether a value (after masking or before formatting) is a JSON-ish
     * structure the renderer should treat as JSON rather than plain text.
     * Exposed so {@see AuditPresenter} and the sanitizer share one shape
     * test instead of each keeping a private copy.
     */
    public static function looksLikeJson(mixed $value): bool
    {
        if (is_array($value) || $value instanceof JsonSerializable) {
            return true;
        }

        if (! is_string($value)) {
            return false;
        }

        return self::decodeJsonObject($value) !== null;
    }

    // ------------------------------------------------------------------
    // Strategy shapes
    // ------------------------------------------------------------------

    /**
     * example shape: a***@example.com — first character, fixed
     * mask, full domain. Domain-only addresses have no local part to
     * hide, so the generic mask applies rather than exposing `@` as the
     * entire secret.
     */
    private static function maskEmail(string $text): string
    {
        $at = strrpos($text, '@');

        if ($at === false || $at === 0) {
            return self::genericMask();
        }

        $local = substr($text, 0, $at);
        $domain = substr($text, $at);

        if (strlen($local) <= self::EMAIL_VISIBLE_PREFIX) {
            return str_repeat('*', self::GENERIC_WIDTH) . $domain;
        }

        return substr($local, 0, self::EMAIL_VISIBLE_PREFIX) . self::EMAIL_MASK . $domain;
    }

    /**
     * example shape: +94******* — leading `+` and the first subscriber
     * digits survive, the tail is a fixed mask so length is not leaked either.
     * A value without usable digits gets the generic mask.
     */
    private static function maskPhone(string $text): string
    {
        $plus = str_starts_with($text, '+') ? '+' : '';
        $digits = preg_replace('/\D+/', '', $text) ?? '';

        if (strlen($digits) <= self::PHONE_DIGITS) {
            return $plus . self::genericMask();
        }

        return $plus . substr($digits, 0, self::PHONE_DIGITS) . self::PHONE_MASK;
    }

    /**
     * example shape: **** **** **** 1234 — only the last four digits
     * survive, mirroring the universal card display convention. A value
     * without usable digits gets the generic mask rather than a dangling
     * " ****" tail that would itself be identifying.
     */
    private static function maskCard(string $text): string
    {
        $digits = preg_replace('/\D+/', '', $text) ?? '';

        if (strlen($digits) < self::CARD_LAST_DIGITS) {
            return self::genericMask();
        }

        return self::CARD_GROUPS . substr($digits, -self::CARD_LAST_DIGITS);
    }

    /**
     * Generic full mask for every other masked name: a fixed-width run of
     * asterisks that leaks neither content nor length (bounded
     * decision replacing the length-derived form).
     */
    private static function genericMask(): string
    {
        return str_repeat('*', self::GENERIC_WIDTH);
    }

    // ------------------------------------------------------------------
    // Kind handling
    // ------------------------------------------------------------------

    /**
     * Strings: strategy shapes; JSON-shaped strings recurse key-by-key and
     * re-encode so nested values are masked without corrupting the
     * payload. Unparseable or invalid-UTF-8 strings degrade to the
     * generic mask rather than surfacing raw bytes.
     */
    private static function maskString(string $text, string $strategy): string
    {
        if ($text === '') {
            return '';
        }

        $decoded = self::decodeJsonObject($text);

        if ($decoded !== null) {
            return self::encodeStructure($decoded, $strategy);
        }

        return match ($strategy) {
            self::EMAIL => self::maskEmail($text),
            self::PHONE => self::maskPhone($text),
            self::CARD => self::maskCard($text),
            default => self::genericMask(),
        };
    }

    /**
     * Flatten an object to a maskable array shape — the same reading rules
     * the sanitizer's walker uses, so JSON-serializable DTOs, date objects
     * and plain DTOs mask into valid structures ("objects").
     *
     * @return array<array-key, mixed>
     */
    private static function structureOf(object $value): array
    {
        if ($value instanceof JsonSerializable) {
            $data = $value->jsonSerialize();
        } else {
            $data = get_object_vars($value);
        }

        return is_array($data) ? $data : ['value' => $data];
    }

    /**
     * Decode a JSON object/array string, or null when the value is not
     * structurally JSON (plain text stays on the strategy path).
     *
     * @return array<array-key, mixed>|null
     */
    private static function decodeJsonObject(string $text): ?array
    {
        $trimmed = ltrim($text);

        if (! str_starts_with($trimmed, '{') && ! str_starts_with($trimmed, '[')) {
            return null;
        }

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Re-encode a masked JSON structure; on unencodable results (invalid
     * UTF-8 inside host data) degrade to the generic mask — the original
     * string would leak exactly what masking exists to hide.
     *
     * @param  array<array-key, mixed>  $decoded
     */
    private static function encodeStructure(array $decoded, string $strategy): string
    {
        try {
            return (string) json_encode(
                self::maskStructure($decoded, $strategy),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (Throwable) {
            return self::genericMask();
        }
    }
}
