<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Unit;

use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditPresenter;
use Hashox\AuditTrail\Support\SensitiveFieldPolicy;
use Hashox\AuditTrail\Support\ValueMasker;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests configurable sensitive-value masking
 * (masked_fields).
 *
 * Shape checks run directly against ValueMasker — the single masking
 * implementation every display surface now shares. End-to-end checks run
 * through the Audit model's sanitized presentation methods (list/detail/
 * diff/raw JSON), because the restore-side invariant ("masking
 * changes presentation only") is observable exactly there: the columns
 * keep the original values while every rendered surface shows masks.
 * The v1.1 restore consumer must read those columns, never display
 * output — asserted per the current state (no restore action ships in
 * v1.0; only governs routed actions).
 */
final class ValueMaskerTest extends TestCase
{
    /** Placeholder card-like secret used by every scenario — never real PAN data. */
    private const CARD = '4111111111111234';

    private static ?object $baseMigration = null;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // Audit table from the publishable stub (convention) plus a
        // fixture carrying masked/floor-shaped columns for the live capture
        // checks (in-file model per the convention).
        self::$baseMigration ??= (require __DIR__ . '/../../database/migrations/0001_01_01_000000_create_audit_logs_table.php');
        self::$baseMigration->up();

        // Idempotency guard: this is raw DDL outside the migrator, so Testbench
        // does not roll it back on teardown. On the CI `databases` matrix (real
        // MySQL/PostgreSQL) the table therefore survives into the next test method
        // and a second create would throw "already exists"; in-memory SQLite gets a
        // fresh DB per test so it never showed. Same hasTable guard the publishable
        // audit_logs migration uses -- and deliberately NOT dropIfExists, which would
        // reset the incrementing keys audit_logs rows are matched on.
        if (Schema::hasTable('mask_posts')) {
            return;
        }

        Schema::create('mask_posts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('email')->nullable();
            $table->string('card_number')->nullable();
            // floor name, to prove masking cannot undo exclusion-at-capture.
            $table->string('password')->nullable();
            $table->timestamps();
        });
    }

    // ------------------------------------------------------------------
    // Configured masked_fields produce the example shapes
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function fr31Shapes(): array
    {
        return [
            'email example' => ['alice@example.com', ValueMasker::EMAIL, 'a***@example.com'],
            'phone example' => ['+94771234567', ValueMasker::PHONE, '+94*******'],
            'card example (spaced input)' => ['4111 1111 1111 1234', ValueMasker::CARD, '**** **** **** 1234'],
            'card example (raw digits)' => [self::CARD, ValueMasker::CARD, '**** **** **** 1234'],
            'email keeps domain tail' => ['jane.doe@mail.corp.example', ValueMasker::EMAIL, 'j***@mail.corp.example'],
            'phone without plus' => ['0771234567', ValueMasker::PHONE, '07*******'],
        ];
    }

    #[DataProvider('fr31Shapes')]
    public function test_fr31_example_shapes(string $value, string $strategy, string $expected): void
    {
        self::assertSame($expected, ValueMasker::mask($value, $strategy));
    }

    public function test_strategy_is_selected_from_configuration_and_name_shape(): void
    {
        // A list entry masks by name and the strategy is auto-guessed from
        // the field name (never the value)...
        config()->set('audit-trail.masked_fields', ['email', 'card_number']);
        self::assertSame('email', SensitiveFieldPolicy::for()->maskStrategy('email'));
        self::assertSame('card', SensitiveFieldPolicy::for()->maskStrategy('card_number'));

        // ...while a per-name map entry overrides the guess
        // (`masked_fields` value = strategy keyword for that key name).
        config()->set('audit-trail.masked_fields', ['reference' => 'card']);
        self::assertSame('card', SensitiveFieldPolicy::for()->maskStrategy('reference'));

        // A name with no shape keyword falls back to the generic mask.
        config()->set('audit-trail.masked_fields', ['nickname']);
        self::assertSame(SensitiveFieldPolicy::MASK_DEFAULT, SensitiveFieldPolicy::for()->maskStrategy('nickname'));
    }

    // ------------------------------------------------------------------
    // Explicitly retained sensitive fields are masked by default
    // ------------------------------------------------------------------

    public function test_retained_hidden_field_reaches_display_only_masked(): void
    {
        // "Developer chooses to keep" = hidden from the default dashboard
        // but re-admitted through the override.
        config()->set('audit-trail.hidden_fields', ['passport_number']);
        config()->set('audit-trail.masked_fields', ['passport_number' => 'default']);

        $audit = $this->storedAudit();

        self::assertArrayNotHasKey('passport_number', $audit->displayNewValues(), 'Hidden by default.');

        $revealed = $audit->displayNewValues(allowHiddenOverride: true);
        self::assertSame(ValueMasker::mask('XY1234567', ValueMasker::DEFAULT_MASK), $revealed['passport_number']);
        self::assertStringNotContainsString('XY1234567', (string) json_encode($audit->rawJson(allowHiddenOverride: true)));
    }

    public function test_masked_wildcard_pattern_masks_every_matching_name(): void
    {
        // `*_number` masks each top-level name it matches; the nested
        // `profile.card` leaf is a different name and is deliberately not
        // masked unless configured (name-matching-at-depth).
        config()->set('audit-trail.masked_fields', ['*_number']);

        $audit = $this->storedAudit();

        $new = $audit->displayNewValues();

        self::assertSame('**** **** **** 1234', $new['card_number']);
        self::assertSame(str_repeat('*', ValueMasker::GENERIC_WIDTH), $new['passport_number'], 'Glob entries mask every matching name.');
        self::assertStringNotContainsString(self::CARD, (string) json_encode($new['card_number']));
        self::assertStringNotContainsString('XY1234567', (string) json_encode($new));
    }

    // ------------------------------------------------------------------
    // Null/bool/numeric/nested values keep their kind and structure
    // ------------------------------------------------------------------

    public function test_null_and_boolean_values_pass_through_unmasked(): void
    {
        self::assertNull(ValueMasker::mask(null, ValueMasker::EMAIL));
        self::assertTrue(ValueMasker::mask(true));
        self::assertFalse(ValueMasker::mask(false, ValueMasker::CARD));

        // Booleans are a semantic yes/no, never a readable secret;
        // the presenter still renders them through the localized labels.
        self::assertSame('Yes', AuditPresenter::format(ValueMasker::mask(true)));
        self::assertSame('No', AuditPresenter::format(ValueMasker::mask(false)));
        self::assertSame(AuditPresenter::format(null), AuditPresenter::format(ValueMasker::mask(null)));
    }

    public function test_numeric_values_mask_without_leaking_digits(): void
    {
        foreach ([1234, 4111111111111234, 12.5, 0] as $number) {
            $masked = ValueMasker::mask($number, ValueMasker::DEFAULT_MASK);

            self::assertSame(str_repeat('*', ValueMasker::GENERIC_WIDTH), $masked);
            self::assertStringNotContainsString((string) $number, (string) $masked);
        }
    }

    public function test_short_values_never_leak_through_a_too_short_mask(): void
    {
        // The length-derived mask returned e.g. '***' unchanged for
        // 1-2 character values. A fixed-width generic mask cannot.
        foreach (['a', 'ab', 'x', '7'] as $short) {
            $masked = ValueMasker::mask($short, ValueMasker::DEFAULT_MASK);

            self::assertSame(str_repeat('*', ValueMasker::GENERIC_WIDTH), $masked);
            self::assertStringNotContainsString($short, $masked);
        }

        // Shape strategies on degenerate short inputs degrade to the
        // generic/full mask instead of echoing the value.
        self::assertSame(str_repeat('*', ValueMasker::GENERIC_WIDTH), ValueMasker::mask('no-at-sign', ValueMasker::EMAIL));
        self::assertSame(str_repeat('*', ValueMasker::GENERIC_WIDTH) . '@x.io', ValueMasker::mask('a@x.io', ValueMasker::EMAIL));
        self::assertSame('+' . str_repeat('*', ValueMasker::GENERIC_WIDTH), ValueMasker::mask('+12', ValueMasker::PHONE));
        self::assertSame(str_repeat('*', ValueMasker::GENERIC_WIDTH), ValueMasker::mask('abc', ValueMasker::CARD));
    }

    public function test_nested_arrays_keep_shape_with_masked_leaves(): void
    {
        $masked = ValueMasker::mask([
            'holder' => 'Alice Doe',
            'pan' => self::CARD,
            'active' => true,
            'expiry' => null,
            'last4' => 1234,
            'tags' => ['one', 'two'],
        ], ValueMasker::CARD);

        // Strategy applies per leaf; a card-shaped string with digits keeps
        // the last four, a non-digit string degrades to the generic mask,
        // and null/bool keep their kind.
        self::assertSame(['************', '**** **** **** 1234', true, null, '************', ['************', '************']], array_values($masked));
        self::assertSame(['holder', 'pan', 'active', 'expiry', 'last4', 'tags'], array_keys($masked));
        self::assertStringNotContainsString(self::CARD, (string) json_encode($masked));
    }

    public function test_json_encoded_strings_stay_valid_json_with_masked_values(): void
    {
        $payload = '{"card":"' . self::CARD . '","holder":"Alice","token":"tok-999"}';

        $masked = ValueMasker::mask($payload, ValueMasker::CARD);

        self::assertIsString($masked);
        $decoded = json_decode((string) $masked, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('**** **** **** 1234', $decoded['card']);
        self::assertSame('************', $decoded['holder'], 'Every leaf masks; the shape survives.');
        self::assertStringNotContainsString(self::CARD, (string) $masked);
        self::assertStringNotContainsString('tok-999', (string) $masked);
    }

    // ------------------------------------------------------------------
    // List, detail, diff and raw JSON never reveal the original
    // ------------------------------------------------------------------

    public function test_every_presentation_surface_shows_only_masks(): void
    {
        config()->set('audit-trail.masked_fields', ['email', 'card', 'card_number', 'notes']);

        $audit = $this->storedAudit();

        // list (truncated values) / detail (value maps) / raw JSON viewer
        $list = AuditPresenter::truncate((string) $audit->displayNewValues()['email'], 40);
        $detail = AuditPresenter::valueMap($audit->displayNewValues());
        $rawJson = AuditPresenter::rawJsonViewer($audit->rawJson());

        // diff rows (shared component data source)
        $rows = array_column(AuditPresenter::diffRows($audit), null, 'field');

        $surfaces = [$list, $detail['email'], $detail['card_number'], $detail['notes'], $rawJson, $rows['email']['new'], $rows['card_number']['new']];

        foreach (['alice@example.test', self::CARD, 'long-notes-placeholder'] as $original) {
            foreach ($surfaces as $surface) {
                self::assertStringNotContainsString($original, (string) $surface, 'A masked original reached a presentation surface.');
            }
        }

        self::assertSame('a***@example.test', $detail['email']);
        self::assertSame('**** **** **** 1234', $detail['card_number']);
    }

    public function test_masked_composite_still_renders_through_the_json_viewer(): void
    {
        config()->set('audit-trail.masked_fields', ['profile']);

        $audit = $this->storedAudit();

        $profile = $audit->displayNewValues()['profile'];

        self::assertTrue(AuditPresenter::looksLikeJson($profile), 'Masking kept the nested structure JSON-shaped.');
        $rendered = AuditPresenter::format($profile);
        self::assertStringNotContainsString(self::CARD, $rendered);
        self::assertStringContainsString(str_repeat('*', ValueMasker::GENERIC_WIDTH), $rendered, 'Leaves masked with the parent strategy.');
        self::assertSame(['card', 'theme'], array_keys($profile), 'Structure (keys) survives masking.');
    }

    // ------------------------------------------------------------------
    // Excluded fields are excluded from storage, not masked after
    // ------------------------------------------------------------------

    public function test_configuring_a_floor_name_as_masked_does_not_store_it(): void
    {
        config()->set('audit-trail.masked_fields', ['password' => 'default']);

        $post = MaskPost::query()->create(['title' => 'Initial', 'password' => 'sup3rs3cr3t-placeholder']);
        $post->password = 'rotated-placeholder';
        $post->save();

        $latest = Audit::query()->where('auditable_type', MaskPost::class)->latest('id')->first();

        self::assertNotNull($latest, 'The updated event should still be recorded.');
        self::assertArrayNotHasKey('password', $latest->new_values, 'Excluded names are dropped at capture, never stored-then-masked.');
        self::assertArrayNotHasKey('password', $latest->displayNewValues(allowHiddenOverride: true));
    }

    // ------------------------------------------------------------------
    // Risk — masking is presentation-only; restore keeps original input
    // ------------------------------------------------------------------

    public function test_masking_changes_presentation_only_and_stored_values_stay_original(): void
    {
        config()->set('audit-trail.masked_fields', ['email' => 'email']);

        $post = MaskPost::query()->create(['title' => 'Initial', 'email' => 'alice@example.test']);
        $post->email = 'rotated@example.test';
        $post->save();

        $audit = Audit::query()->where('auditable_type', MaskPost::class)->latest('id')->first();
        self::assertNotNull($audit);

        // Display surfaces carry masks only...
        self::assertSame('r***@example.test', $audit->displayNewValues()['email']);

        // ...while the stored columns — the only input an authorized
        // restore may read — keep the original values intact.
        self::assertSame('rotated@example.test', $audit->new_values['email']);
        self::assertSame('a***@example.test', $audit->displayOldValues()['email'], 'Old value masked too, not dropped.');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * A stored-looking row (sanitized-capture shape) carrying every
     * fixture kind; hydrated through the only sanctioned path.
     *
     * @see SensitiveFieldPolicyTest::storedAudit() for the same pattern.
     */
    private function storedAudit(): Audit
    {
        return Audit::newFromEvent([
            'id' => 1,
            'auditable_type' => MaskPost::class,
            'auditable_id' => '1',
            'event' => 'updated',
            'old_values' => ['email' => 'old@example.test'],
            'new_values' => [
                'email' => 'alice@example.test',
                'card_number' => self::CARD,
                'passport_number' => 'XY1234567',
                'notes' => 'long-notes-placeholder',
                'profile' => ['card' => self::CARD, 'theme' => 'dark'],
            ],
            'changed_fields' => ['email', 'card_number', 'passport_number', 'notes', 'profile'],
        ]);
    }
}

/**
 * Trait-audited fixture (in-file per the convention) with
 * columns that exercise the masked list and the masking floor.
 */
class MaskPost extends Model
{
    use Auditable;

    /** @var string */
    protected $table = 'mask_posts';

    /** @var list<string> */
    protected $fillable = ['title', 'email', 'card_number', 'password'];
}
