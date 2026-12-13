<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Support;

use Hashox\AuditTrail\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * Resolved sensitive-field rule set for one model. Public API: the wildcard
 * `src/Support/*` export covers this class.
 *
 * A policy is an immutable snapshot built by {@see for()} from, in order:
 * - the default lists below — a **non-removable floor**: no
 * include list, per-model `except`/`only` option or trait override can
 * re-admit a default secret name into storage or display (owner decision
 * "exclude floor wins"; `masked_fields` entries that fall
 * inside the floor keep the stronger excluded/hidden outcome);
 * - the global keys `include_fields` / `exclude_fields` /
 * `hidden_fields` / `masked_fields`;
 * - the per-model `models.<class>.only` / `except` config options;
 * - the trait's {@see \Hashox\AuditTrail\Concerns\Auditable::auditableExcept()}
 * (additive minor: `auditableOnly()` narrows the include set the same way).
 *
 * Matching semantics (RISK: variants evade exclusion vs over-broad matching
 * removes legitimate data — owner decision: exact + patterns):
 * entries without a wildcard match a name case-insensitively and exactly;
 * entries containing `*` or `?` match the whole name as a glob
 * (`*token` catches `api_token`, `token_prefix`; bare `token` does not).
 * The same rules apply at **every nesting depth** of arrays, objects and
 * JSON-encoded string values, so excluded data cannot hide inside nested
 * payloads.
 *
 * Precedence, fixed and tested by SensitiveFieldPolicyTest:
 * 1. excluded ⇒ never persisted, whatever else is configured (floor first);
 * 2. non-empty include set ⇒ only its members are audited candidates;
 * 3. a name in both include and exclude resolves to excluded;
 * 4. hidden ⇒ never displayed; `masked_fields` applies to names that
 * are neither excluded nor hidden, and to hidden names that an explicit,
 * caller-owned override deliberately re-admits for display — the
 * re-admitted value is then *masked*, never raw (the mask shapes
 * themselves live in {@see ValueMasker}).
 *
 * @internal Implementation detail per the public-API decision (src/Support/*):
 * replaceable in any release. Consumers rely on the config keys and
 * the sanitization behavior of the manager/model, not on this class.
 */
final class SensitiveFieldPolicy
{
    /**
     * Compiled glob regexes, cached per policy instance.
     *
     * @var array<string, string>
     */
    private array $compiled = [];

    /**
     * default secret names — the persistence floor. Non-removable:
     * configuration may only extend this list, never shrink it.
     *
     * @var list<string>
     */
    public const DEFAULT_EXCLUDED = [
        'password',
        'password_hash',
        'remember_token',
        'api_token',
        'access_token',
        'refresh_token',
        'secret',
        'secret_key',
        'credit_card_number',
    ];

    /**
     * default hidden names — the display floor. Equal
     * list minus the generic `secret` token, so it stays a subset of
     * DEFAULT_EXCLUDED ("belt and braces" invariant, asserted by
     * tests even though exclusion already blocks persistence).
     *
     * @var list<string>
     */
    public const DEFAULT_HIDDEN = [
        'password',
        'password_hash',
        'remember_token',
        'api_token',
        'access_token',
        'refresh_token',
        'secret_key',
        'credit_card_number',
    ];

    /**
     * Masking keyword auto-selected for a configured masked field when no
     * per-name strategy applies ("values should be masked by default").
     */
    public const MASK_DEFAULT = ValueMasker::DEFAULT_MASK;

    /**
     * @param  list<string>  $excluded  effective excluded names/patterns (floor merged first)
     * @param  list<string>  $included  effective include set; empty = all non-excluded fields
     * @param  list<string>  $hidden    effective hidden names/patterns (display floor merged first)
     * @param list<string> $masked effective masked names/patterns
     * @param  array<string, string>  $maskStrategies  exact name => masking keyword
     */
    private function __construct(
        public readonly array $excluded,
        public readonly array $included,
        public readonly array $hidden,
        public readonly array $masked,
        public readonly array $maskStrategies = [],
    ) {}

    /**
     * Build the effective policy for a model class (or the global policy when
     * no model is given — custom events, dashboard display).
     *
     * Raw `config('audit-trail.*')` reads rather than AuditConfig on purpose:
     * the field lists are display/sanitization knobs with list semantics the
     * typed snapshot does not carry (only `exclude_fields` is there today),
     * and the config keys themselves are the public surface.
     */
    public static function for(?Model $model = null): self
    {
        $config = (array) config('audit-trail', []);

        $include = self::names($config['include_fields'] ?? []);
        $exclude = self::names($config['exclude_fields'] ?? []);
        $hidden = self::names($config['hidden_fields'] ?? []);
        $masked = self::names($config['masked_fields'] ?? []);
        $strategies = self::strategies($config['masked_fields'] ?? []);

        if ($model !== null) {
            // exceptFor() already merges global exclude_fields, the per-model
            // `except` config option and the trait's auditableExcept() with
            // the trait winning (semantics).
            $exclude = array_merge($exclude, AuditableRegistry::resolve()->exceptFor($model));

            // Dotted config() lookup covers both documented `models` shapes
            // (keyed map and plain list) without a second normalization pass;
            // class FQCNs contain no dots, so the path is unambiguous.
            $only = config('audit-trail.models.' . $model::class . '.only');
            $include = array_merge($include, self::names(is_array($only) ? $only : []));

            // Trait-side include narrowing (additive minor): same
            // trait-detection pattern as AuditableRegistry (instanceof never
            // matches traits).
            if (in_array(Auditable::class, class_uses_recursive($model::class), true)) {
                /** @var Model&Auditable $model */
                $include = array_merge($include, self::names($model->auditableOnly()));
            }
        }

        $exclude = array_merge(self::DEFAULT_EXCLUDED, self::names($exclude));
        $hidden = array_merge(self::DEFAULT_HIDDEN, self::names($hidden));

        return new self(
            excluded: array_values(array_unique($exclude)),
            included: array_values(array_unique($include)),
            hidden: array_values(array_unique($hidden)),
            // Precedence rule 4: masked never re-admits an excluded name for
            // persistence (the excluded check runs first in the sanitizer),
            // and a hidden name only reaches display through the override,
            // where the masked entry decides the masking shape instead of
            // hiding it outright.
            masked: array_values(array_unique($masked)),
            maskStrategies: $strategies,
        );
    }

    /**
     * Whether this name must never be persisted.
     */
    public function isExcluded(string $name): bool
    {
        return $this->matchesAny($name, $this->excluded);
    }

    /**
     * Whether this name passes the include filter. Exclusion is
     * evaluated first by every caller, so include can never re-admit a
     * floor name (precedence rule 3).
     */
    public function isIncluded(string $name): bool
    {
        return $this->included === [] || $this->matchesAny($name, $this->included);
    }

    /**
     * Whether this name must never be displayed raw.
     */
    public function isHidden(string $name): bool
    {
        return $this->matchesAny($name, $this->hidden);
    }

    /**
     * Whether this name is configured for masked display. Only
     * meaningful after the caller has cleared exclusion and hidden checks
     * (precedence rules 1/4) or owns the override — masked never
     * re-admits a floor name. Matching is the same exact + glob semantics
     * as every other list (lifted out of the sanitizer's private
     * copy so policy questions live on the policy).
     */
    public function isMasked(string $name): bool
    {
        return $this->matchesAny($name, $this->masked);
    }

    /**
     * Masking keyword for a name: the per-name strategy when configured
     * (`'masked_fields' => ['email' => 'email']`), else auto-selection by
     * name shape, else {@see self::MASK_DEFAULT}. Callers consult this only
     * for names that survived exclusion/hidden filtering — or only because
     * an explicit override re-admitted a hidden name. The returned
     * keyword is consumed by {@see ValueMasker::mask}.
     */
    public function maskStrategy(string $name): string
    {
        $configured = $this->maskStrategies[strtolower($name)] ?? null;

        if ($configured !== null && $configured !== self::MASK_DEFAULT) {
            return $configured;
        }

        return self::guessStrategy($name);
    }

    /**
     * Glob semantics with `*`/`?` over the whole name, case-insensitive;
     * entries without wildcards are exact matches (bounded decision: no
     * implicit substring matching — over-broad removal is the named risk).
     */
    public function matches(string $name, string $pattern): bool
    {
        if (! str_contains($pattern, '*') && ! str_contains($pattern, '?')) {
            return strcasecmp($name, $pattern) === 0;
        }

        $regex = $this->compile($pattern);

        return preg_match($regex, $name) === 1;
    }

    /**
     * @param  list<string>  $patterns
     */
    private function matchesAny(string $name, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($this->matches($name, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function compile(string $pattern): string
    {
        return $this->compiled[$pattern] ??= '/^'
            . str_replace(['\*', '\?'], ['.*', '.'], preg_quote($pattern, '/'))
            . '$/i';
    }

    /**
     * Auto-selection of a masking shape from the field-name heuristic
     * (examples: email/phone/card); never depends on the value.
     * Keywords resolve in {@see ValueMasker}; anything else is the
     * fixed-width generic mask.
     */
    private static function guessStrategy(string $name): string
    {
        $lower = strtolower($name);

        return match (true) {
            str_contains($lower, 'email') => ValueMasker::EMAIL,
            str_contains($lower, 'phone') || str_contains($lower, 'mobile') => ValueMasker::PHONE,
            str_contains($lower, 'card') => ValueMasker::CARD,
            default => self::MASK_DEFAULT,
        };
    }

    /**
     * Normalize a configured list of names, tolerating the map shape
     * (`['email' => 'email', 'card_number' => 'card']`) used to attach
     * per-name masking strategies.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function names(array $values): array
    {
        return array_values(array_filter(array_map(
            static fn (mixed $v): string => is_string($v) || is_int($v) ? trim((string) $v) : '',
            $values,
        ), static fn (string $v): bool => $v !== ''));
    }

    /**
     * String-keyed entries of a masked_fields config value become per-name
     * strategies (masked list shape: `['phone', 'email' => 'email']`).
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, string>
     */
    private static function strategies(array $values): array
    {
        $strategies = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && is_string($value) && $value !== '') {
                $strategies[strtolower(trim($key))] = strtolower(trim($value));
            }
        }

        return $strategies;
    }
}