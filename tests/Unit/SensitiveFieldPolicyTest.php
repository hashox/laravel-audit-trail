<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Unit;

use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditValueSanitizer;
use Hashox\AuditTrail\Support\SensitiveFieldPolicy;
use Hashox\AuditTrail\Tests\TestCase;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use JsonSerializable;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests sensitive-field exclusion and hidden-data
 * policy.
 *
 * Persistence-side checks run through the sanitizer seam the manager will
 * consume (AuditManagerImpl::log still throws until the
 * capture path lands, so "inspect database rows" is evidenced on the
 * exact array that reaches storage, not on live inserts). Display-side
 * checks run through the Audit model presentation methods the dashboard
 * and AuditResource must render through.
 */
final class SensitiveFieldPolicyTest extends TestCase
{
    /** Placeholder secret used by every scenario — never a real credential. */
    private const SECRET = 'sup3rs3cr3t-placeholder';

    // ------------------------------------------------------------------
    // Defaults never reach persisted values
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function sec2FieldNames(): array
    {
        return [
            'password' => ['password'],
            'password_hash' => ['password_hash'],
            'remember_token' => ['remember_token'],
            'api_token' => ['api_token'],
            'access_token' => ['access_token'],
            'refresh_token' => ['refresh_token'],
            'secret' => ['secret'],
            'secret_key' => ['secret_key'],
            'credit_card_number' => ['credit_card_number'],
        ];
    }

    #[DataProvider('sec2FieldNames')]
    public function test_sec2_default_name_is_excluded_from_every_persisted_value_set(string $field): void
    {
        $sanitizer = $this->sanitizer();

        $result = $sanitizer->persist(
            [$field => self::SECRET, 'name' => 'Alice'],
            [$field => 'changed-' . self::SECRET, 'email' => 'alice@example.test'],
            [$field, 'name', 'email'],
        );

        $payload = json_encode([$result['old'], $result['new'], $result['changed'], $sanitizer->metadata([
            'note' => 'ctx',
            $field => self::SECRET,
        ])], JSON_THROW_ON_ERROR);

        self::assertArrayNotHasKey($field, $result['old'], "name [{$field}] survived in old values.");
        self::assertArrayNotHasKey($field, $result['new'], "name [{$field}] survived in new values.");
        self::assertNotContains($field, $result['changed'], "name [{$field}] survived in changed fields.");
        self::assertStringNotContainsString(self::SECRET, $payload, "Secret value leaked for [{$field}].");
    }

    public function test_shipped_defaults_carry_the_full_sec2_and_fr30_lists(): void
    {
        self::assertSame(SensitiveFieldPolicy::DEFAULT_EXCLUDED, config('audit-trail.exclude_fields'));
        self::assertSame(SensitiveFieldPolicy::DEFAULT_HIDDEN, config('audit-trail.hidden_fields'));

        // Belt and braces invariant from: the display floor is a
        // subset of the persistence floor.
        self::assertEmpty(array_diff(SensitiveFieldPolicy::DEFAULT_HIDDEN, SensitiveFieldPolicy::DEFAULT_EXCLUDED));
    }

    // ------------------------------------------------------------------
    // Include/exclude precedence is explicit
    // ------------------------------------------------------------------

    public function test_include_list_restricts_persisted_fields(): void
    {
        config()->set('audit-trail.include_fields', ['name', 'email']);

        $result = $this->sanitizer()->persist(
            ['name' => 'A', 'nickname' => 'Al', 'email' => 'a@example.test'],
            ['name' => 'B', 'nickname' => 'Be', 'email' => 'b@example.test'],
        );

        self::assertSame(['name', 'email'], array_keys($result['new']));
        self::assertArrayNotHasKey('nickname', $result['old']);
        self::assertSame(['name', 'email'], $result['changed']);
    }

    public function test_exclude_wins_over_include_for_the_same_name(): void
    {
        config()->set('audit-trail.include_fields', ['nickname', 'phone']);
        config()->set('audit-trail.exclude_fields', ['phone']);

        $result = $this->sanitizer()->persist(
            null,
            ['nickname' => 'Al', 'phone' => '+94771234567'],
            ['nickname', 'phone'],
        );

        self::assertSame(['nickname'], array_keys($result['new']));
        self::assertSame(['nickname'], $result['changed']);
    }

    public function test_sec2_floor_cannot_be_removed_by_configuration(): void
    {
        // Hostile/accidental config: shrink the list and include a secret.
        config()->set('audit-trail.exclude_fields', ['nickname']);
        config()->set('audit-trail.include_fields', ['password', 'name']);

        $result = $this->sanitizer()->persist(
            ['password' => self::SECRET, 'name' => 'A'],
            ['password' => 'other-' . self::SECRET, 'name' => 'B'],
            ['password', 'name'],
        );

        self::assertArrayNotHasKey('password', $result['new']);
        self::assertArrayNotHasKey('password', $result['old']);
        self::assertNotContains('password', $result['changed']);
        self::assertSame(['name'], array_keys($result['new']));
    }

    public function test_per_model_and_trait_exclusions_are_merged_over_the_floor(): void
    {
        $model = new PolicyArticle();
        $model->exists = true;

        config()->set('audit-trail.models', [
            PolicyArticle::class => ['except' => ['nickname'], 'only' => ['title', 'nickname', 'password']],
        ]);

        $result = $this->sanitizer($model)->persist(
            null,
            // include lists title/nickname/password; except adds nickname,
            // trait adds body, floor adds password → only title survives.
            ['title' => 'T', 'nickname' => 'N', 'body' => 'B', 'password' => self::SECRET],
            ['title', 'nickname', 'body', 'password'],
        );

        self::assertSame(['title'], array_keys($result['new']));
        self::assertSame(['title'], $result['changed']);
    }

    // ------------------------------------------------------------------
    // Matching semantics (RISK: variants evade / over-broad removal)
    // ------------------------------------------------------------------

    public function test_matching_is_case_insensitive_exact_and_bounded(): void
    {
        $result = $this->sanitizer()->persist(
            null,
            ['Password' => self::SECRET, 'PASSWORD_HASH' => self::SECRET, 'password_hint' => 'pet'],
        );

        // Exact names match case-insensitively; unrelated lookalikes do NOT
        // (bounded decision: no implicit substring matching).
        self::assertSame(['password_hint' => 'pet'], $result['new']);
    }

    public function test_wildcard_patterns_extend_the_floor_for_name_variants(): void
    {
        // '*token' is a whole-name suffix glob: it catches every *ending* in
        // token but not names merely containing it (no over-broad removal).
        config()->set('audit-trail.exclude_fields', ['*token']);

        $result = $this->sanitizer()->persist(
            null,
            ['api_token' => self::SECRET, 'csrf_token' => self::SECRET, 'token_count' => 9, 'name' => 'A'],
        );

        self::assertSame(['token_count' => 9, 'name' => 'A'], $result['new']);
    }

    public function test_bare_token_does_not_substring_match_variants(): void
    {
        // Regression guard for the earlier default list, which was
        // ambiguous about variants: exact semantics keep legitimate audit
        // data (named risk: over-broad removal).
        $policy = SensitiveFieldPolicy::for();

        self::assertTrue($policy->isExcluded('secret'));
        self::assertFalse($policy->isExcluded('secretary_name'));
        self::assertFalse($policy->isExcluded('token_balance'));
    }

    // ------------------------------------------------------------------
    // Nested arrays, objects, casts and JSON strings
    // ------------------------------------------------------------------

    public function test_nested_arrays_are_sanitized_at_every_depth(): void
    {
        $result = $this->sanitizer()->persist(
            null,
            [
                'profile' => [
                    'name' => 'Alice',
                    'password' => self::SECRET,
                    'settings' => ['theme' => 'dark', 'api_token' => self::SECRET],
                ],
            ],
        );

        $json = json_encode($result['new'], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::SECRET, $json);
        self::assertSame('[filtered:***]', $result['new']['profile']['password']);
        self::assertSame('Alice', $result['new']['profile']['name']);
        self::assertSame('dark', $result['new']['profile']['settings']['theme']);
    }

    public function test_objects_and_casts_receive_the_same_rules(): void
    {
        $result = $this->sanitizer()->persist(
            null,
            [
                'dto' => new PayloadDto(),
                'published_at' => new DateTimeImmutable('2026-11-24 10:00:00'),
            ],
        );

        $json = json_encode($result['new'], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::SECRET, $json);
        self::assertSame('[filtered:***]', $result['new']['dto']['refresh_token']);
        self::assertSame('visible', $result['new']['dto']['status']);
        self::assertIsArray($result['new']['published_at'], 'Object leaves are flattened to sanitized arrays for the json columns.');
    }

    public function test_json_encoded_string_values_are_sanitized_and_reencoded(): void
    {
        $raw = '{"api_token":"' . self::SECRET . '","locale":"si_LK"}';

        $result = $this->sanitizer()->persist(null, ['settings_json' => $raw]);

        $sanitized = (string) $result['new']['settings_json'];
        $decoded = json_decode($sanitized, true, flags: JSON_THROW_ON_ERROR);

        // The secret VALUE is gone (nested placeholder keeps the shape,
        // fail-visible), so nothing recoverable survives in the column.
        self::assertStringNotContainsString(self::SECRET, $sanitized);
        self::assertSame('[filtered:***]', $decoded['api_token']);
        self::assertSame('si_LK', $decoded['locale']);

        // Untouched JSON strings pass through verbatim (no reformat churn).
        $clean = '{"locale":"en_US","theme":"dark"}';
        $result = $this->sanitizer()->persist(null, ['settings_json' => $clean]);
        self::assertSame($clean, $result['new']['settings_json']);
    }

    public function test_custom_event_metadata_is_sanitized_recursively(): void
    {
        $metadata = $this->sanitizer()->metadata([
            'reason' => 'manual review',
            'payload' => ['user' => ['email' => 'a@example.test', 'password' => self::SECRET]],
            'credit_card_number' => '4111111111111111',
        ]);

        self::assertSame('manual review', $metadata['reason']);
        self::assertArrayNotHasKey('credit_card_number', $metadata);
        self::assertStringNotContainsString(
            self::SECRET,
            json_encode($metadata, JSON_THROW_ON_ERROR),
        );
        self::assertSame('[filtered:***]', $metadata['payload']['user']['password']);
    }

    // ------------------------------------------------------------------
    // Hidden fields absent from every display surface
    // ------------------------------------------------------------------

    public function test_hidden_fields_are_absent_from_list_detail_diff_and_raw_json(): void
    {
        $audit = $this->storedAudit();

        // list/detail value sets
        self::assertArrayNotHasKey('password', $audit->displayOldValues());
        self::assertArrayNotHasKey('password', $audit->displayNewValues());
        self::assertStringNotContainsString(
            self::SECRET,
            (string) json_encode([
                $audit->displayOldValues(),
                $audit->displayNewValues(),
                $audit->displayMetadata(),
            ], JSON_THROW_ON_ERROR),
            'No hidden value may surface on any display payload  — also covers HTML escaping inputs.',
        );

        // diff surface: hidden names dropped, legitimate names retained
        $diff = $audit->diffView();
        self::assertArrayNotHasKey('password', $diff);
        self::assertArrayHasKey('name', $diff);
        self::assertNotContains('password', $audit->changedFieldsView());
        self::assertContains('name', $audit->changedFieldsView());

        // raw JSON surface (detail "view JSON" / API resource payload)
        $rawJson = (string) json_encode($audit->rawJson(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::SECRET, $rawJson);
        self::assertArrayNotHasKey('password', $audit->rawJson()['new_values']);
    }

    public function test_display_masks_masked_fields_and_hides_hidden_nested_values(): void
    {
        config()->set('audit-trail.masked_fields', ['email' => 'email', 'phone' => 'phone']);

        $audit = $this->storedAudit();

        $new = $audit->displayNewValues();
        self::assertSame('a***@example.test', $new['email']);
        self::assertSame('+94*******', $new['phone']);
        self::assertSame('[filtered:***]', $new['profile']['api_token'], 'Nested hidden values never display raw.');
    }

    // ------------------------------------------------------------------
    // Explicit override masks, never exposes raw
    // ------------------------------------------------------------------

    public function test_hidden_override_reveals_masked_values_only(): void
    {
        // A hidden-but-persisted field (the "unless explicitly
        // allowed" case): stored by the app, hidden from the dashboard by
        // default, and only ever re-admitted MASKED, never raw.
        config()->set('audit-trail.hidden_fields', ['date_of_birth']);
        config()->set('audit-trail.masked_fields', ['date_of_birth' => 'default']);

        $audit = Audit::newFromEvent([
            'auditable_type' => PolicyArticle::class,
            'auditable_id' => '1',
            'event' => 'updated',
            'new_values' => ['name' => 'New', 'date_of_birth' => '1990-01-01'],
            'changed_fields' => ['name', 'date_of_birth'],
        ]);

        // Default display: hidden field absent.
        self::assertArrayNotHasKey('date_of_birth', $audit->displayNewValues());

        // Explicit override: present, but masked — never the raw value.
        $new = $audit->displayNewValues(allowHiddenOverride: true);
        self::assertArrayHasKey('date_of_birth', $new);
        self::assertNotSame('1990-01-01', $new['date_of_birth']);
        self::assertMatchesRegularExpression('/^\*{4,13}$/', $new['date_of_birth']);
        self::assertStringNotContainsString('1990-01-01', (string) json_encode($audit->rawJson(allowHiddenOverride: true)));
    }

    public function test_sec2_excluded_names_never_surface_even_under_the_override(): void
    {
        // `secret` is in the persistence floor but not
        // hidden list — a legacy row may hold it, and even the explicit
        // override must not display it (exclude floor wins
        // masking path; owner decision "exclude floor wins").
        $audit = Audit::newFromEvent([
            'auditable_type' => PolicyArticle::class,
            'auditable_id' => '1',
            'event' => 'updated',
            'new_values' => ['secret' => self::SECRET, 'secret_key' => self::SECRET, 'title' => 'T'],
            'changed_fields' => ['secret', 'secret_key', 'title'],
        ]);

        $new = $audit->displayNewValues(allowHiddenOverride: true);

        self::assertArrayNotHasKey('secret', $new);
        self::assertArrayNotHasKey('secret_key', $new);
        self::assertSame(['title' => 'T'], $new);
        self::assertSame(['title'], $audit->changedFieldsView(allowHiddenOverride: true));
    }

    public function test_override_masking_honours_configured_strategies(): void
    {
        // A card-shaped hidden field revealed through the override uses the
        // card mask, not the generic mask.
        config()->set('audit-trail.hidden_fields', ['membership_card']);
        config()->set('audit-trail.masked_fields', ['membership_card' => 'card']);

        $policy = SensitiveFieldPolicy::for();
        $sanitizer = new AuditValueSanitizer($policy);

        $revealed = $sanitizer->displayWithHiddenMasked(['membership_card' => '4111 1111 1111 1234']);

        self::assertSame('**** **** **** 1234', $revealed['membership_card'], 'example shape via the override.');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function sanitizer(?Model $model = null): AuditValueSanitizer
    {
        return new AuditValueSanitizer(SensitiveFieldPolicy::for($model));
    }

    /**
     * A stored-looking row assembled through the only sanctioned hydration
     * path, with values as they would exist if the floor had not stripped
     * them (simulates rows written before a name joined the floor).
     */
    private function storedAudit(): Audit
    {
        return Audit::newFromEvent([
            'auditable_type' => PolicyArticle::class,
            'auditable_id' => '1',
            'event' => 'updated',
            'old_values' => ['name' => 'Old', 'password' => self::SECRET],
            'new_values' => [
                'name' => 'New',
                'password' => 'rotated-' . self::SECRET,
                'email' => 'alice@example.test',
                'phone' => '+94771234567',
                'profile' => ['api_token' => self::SECRET, 'bio' => 'hi'],
            ],
            'changed_fields' => ['name', 'password', 'email', 'phone', 'profile'],
            'metadata' => ['ip_note' => 'ok', 'remember_token' => self::SECRET],
        ]);
    }
}

/**
 * Fixture: trait-based exclusions/includes (declared in-file per the
 * precedent to stay within the file budget).
 */
class PolicyArticle extends Model
{
    use Auditable;

    protected $table = 'policy_articles';

    public function auditableExcept(): array
    {
        return ['body'];
    }
}

/**
 * Fixture: JsonSerializable DTO with a hidden member ("objects").
 * Uses the same placeholder literal as the test — never a real credential.
 */
class PayloadDto implements JsonSerializable
{
    public function jsonSerialize(): array
    {
        return [
            'status' => 'visible',
            'refresh_token' => 'sup3rs3cr3t-placeholder',
        ];
    }
}
