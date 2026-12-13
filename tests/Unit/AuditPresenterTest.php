<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Unit;

use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditPresenter;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the shared localized value/diff presenter
 *
 *
 * Every required string has an English key, and the rendered
 * view contains no hardcoded English label.
 * Boolean/date/null/JSON/long-text render consistently (and generic
 * formatting never mislabels a numeric value as a boolean/date).
 * Added/removed/modified are distinguishable with old and new values.
 * HTML/JSON payloads are escaped and hidden/excluded fields never
 * reach any presentation path.
 * Shared markup carries semantic labels + the base CSS ships the
 * #FF9601/#31383E tokens and keyboard-focus styling.
 */
final class AuditPresenterTest extends TestCase
{
    /** Placeholder secret — never a real credential (execution safeguard). */
    private const SECRET = 'sup3rs3cr3t-placeholder';

    private const PACKAGE_ROOT = __DIR__ . '/../..';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Deterministic checks: write timezone UTC, display timezone
        // Asia/Colombo (+05:30) via the key.
        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('audit-trail.default_timezone', 'UTC');
        $app['config']->set('audit-trail.date_format', 'default');
    }

    // ------------------------------------------------------------------
    // Localization surface
    // ------------------------------------------------------------------

    /**
     * The 15 required strings of mapped to the key names frozen by
     * The theming decision/ theming.md — the scan the targeted QA asks.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function requiredLocalizationKeys(): array
    {
        return [
            'Audit Log' => ['audit_log', 'Audit Log'],
            'User' => ['user', 'User'],
            'Action' => ['action', 'Action'],
            'Model' => ['model', 'Model'],
            'Record' => ['record', 'Record'],
            'Old Value' => ['old_value', 'Old Value'],
            'New Value' => ['new_value', 'New Value'],
            'IP Address' => ['ip_address', 'IP Address'],
            'Date' => ['date', 'Date'],
            'Export' => ['export', 'Export'],
            'Restore' => ['restore', 'Restore'],
            'No records found' => ['no_records', 'No records found'],
            'Guest' => ['guest', 'Guest'],
            'System' => ['system', 'System'],
            'Unknown' => ['unknown', 'Unknown'],
        ];
    }

    #[DataProvider('requiredLocalizationKeys')]
    public function test_every_required_spec_string_is_translatable(string $key, string $english): void
    {
        $lang = (array) require self::PACKAGE_ROOT . '/lang/en/messages.php';

        self::assertArrayHasKey($key, $lang, "string '{$english}' has no audit-trail::messages.{$key} key.");
        self::assertSame($english, $lang[$key]);

        // Resolves through the registered package namespace, not just the file.
        self::assertSame($english, trans("audit-trail::messages.{$key}"));
    }

    public function test_presenter_labels_are_localized_and_diff_kinds_have_keys(): void
    {
        $lang = (array) require self::PACKAGE_ROOT . '/lang/en/messages.php';

        foreach (['yes', 'no', AuditPresenter::KIND_ADDED, AuditPresenter::KIND_REMOVED, AuditPresenter::KIND_MODIFIED] as $key) {
            self::assertArrayHasKey($key, $lang, "Presenter needs audit-trail::messages.{$key}.");
            self::assertNotSame("audit-trail::messages.{$key}", trans("audit-trail::messages.{$key}"), 'Unresolved key means the namespace is not registered.');
        }

        self::assertSame('Yes', AuditPresenter::format(true));
        self::assertSame('No', AuditPresenter::format(false));
        self::assertSame('Unknown', AuditPresenter::format(null));
    }

    // ------------------------------------------------------------------
    // Consistent value formatting
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function scalarValueFixtures(): array
    {
        return [
            'true' => [true, 'Yes'],
            'false' => [false, 'No'],
            'null' => [null, 'Unknown'],
            'empty string' => ['', 'Unknown'],
            // known risk: generic formatting must NOT mislabel numerics.
            'integer one stays numeric' => [1, '1'],
            'integer zero stays numeric' => [0, '0'],
            'string one stays numeric' => ['1', '1'],
            'string zero stays numeric' => ['0', '0'],
            'arbitrary integer' => [13, '13'],
            'float' => [1.5, '1.5'],
            'integral float' => [2.0, '2'],
            'plain text' => ['Draft', 'Draft'],
        ];
    }

    #[DataProvider('scalarValueFixtures')]
    public function test_scalars_format_consistently_without_type_confusion(mixed $value, string $expected): void
    {
        self::assertSame($expected, AuditPresenter::format($value));
    }

    public function test_boolean_cast_context_opts_string_booleans_in(): void
    {
        // `1 -> Yes` / `0 -> No` applies to a KNOWN boolean-cast
        // attribute only; without the hint the same values stay numeric.
        self::assertSame('Yes', AuditPresenter::format('1', booleanCast: true));
        self::assertSame('No', AuditPresenter::format('0', booleanCast: true));
        self::assertSame('Yes', AuditPresenter::format('true', booleanCast: true));
        self::assertSame('No', AuditPresenter::format('false', booleanCast: true));
        self::assertSame('13', AuditPresenter::format('13', booleanCast: true), 'Non-boolean-looking numerics never become Yes/No.');
    }

    public function test_dates_follow_the_configured_timezone_and_format(): void
    {
        config()->set('audit-trail.default_timezone', 'Asia/Colombo');

        self::assertSame('2026-11-24 16:00:00', AuditPresenter::format('2026-11-24 10:30:00'), 'Display timezone applied.');

        config()->set('audit-trail.default_timezone', 'UTC');
        config()->set('audit-trail.date_format', 'human');

        self::assertSame('24 November 2026 10:30', AuditPresenter::format('2026-11-24 10:30:00'));

        // DateTimeInterface values take the same pipeline as strings.
        self::assertSame(
            '24 November 2026 10:30',
            AuditPresenter::format(new \DateTimeImmutable('2026-11-24 10:30:00')),
        );

        // A date-only string is not padded with a fake midnight time.
        config()->set('audit-trail.date_format', 'date');
        self::assertSame('2026-11-24', AuditPresenter::format('2026-11-24'));

        config()->set('audit-trail.date_format', 'default');
        config()->set('audit-trail.default_timezone', 'UTC');
    }

    public function test_impossible_and_non_datetime_strings_are_never_reinterpreted(): void
    {
        // lesson: parsers roll 2026-02-30 over to March — the strict
        // calendar check keeps such a value as the plain text it is.
        self::assertSame('2026-02-30 05:00:00', AuditPresenter::format('2026-02-30 05:00:00'));
        self::assertSame('13', AuditPresenter::format('13'));
        self::assertSame('9', AuditPresenter::format('9'));
        self::assertSame('10:30', AuditPresenter::format('10:30'));
        self::assertSame('2026-13-01', AuditPresenter::format('2026-13-01'), 'Month 13 must not be parsed as a date.');
    }

    public function test_json_values_render_in_the_formatted_viewer(): void
    {
        $pretty = AuditPresenter::format(['url' => 'https://example.test/a/b', 'tags' => ['a', 'b']]);

        self::assertStringContainsString("\n", $pretty, 'Arrays become indented JSON, not Array/serialized noise.');
        self::assertStringContainsString('https://example.test/a/b', $pretty, 'Slashes in values stay readable (JSON_UNESCAPED_SLASHES).');
        self::assertSame($pretty, AuditPresenter::format('{"url":"https:\\/\\/example.test\\/a\\/b","tags":["a","b"]}'), 'A JSON string and its array form render identically.');

        self::assertTrue(AuditPresenter::looksLikeJsonValue(['a' => 1]));
        self::assertTrue(AuditPresenter::looksLikeJsonValue('{"a":1}'));
        self::assertFalse(AuditPresenter::looksLikeJsonValue('Draft'));
        self::assertFalse(AuditPresenter::looksLikeJsonValue(7));
    }

    public function test_long_text_is_truncated_for_lists_and_expandable_in_detail(): void
    {
        $long = str_repeat('Lorem ipsum dolor sit amet ', 20); // 540 chars

        self::assertTrue(AuditPresenter::isLongText($long), 'Long text is flagged for the expander.');
        self::assertFalse(AuditPresenter::isLongText('Draft'));
        self::assertFalse(AuditPresenter::isLongText('{"a":1}'), 'JSON goes to the viewer, not the text expander.');

        $truncated = AuditPresenter::truncate($long);

        // Clip length is capped at the documented limit (trailing whitespace
        // is dropped before the ellipsis, so the result can be shorter).
        self::assertLessThanOrEqual(AuditPresenter::LIST_TRUNCATE + 1, mb_strlen($truncated), 'List view clips at the documented length.');
        self::assertSame('…', mb_substr($truncated, -1), 'An ellipsis marks the elision.');
        self::assertStringStartsWith(mb_substr($long, 0, 100), $truncated, 'The clipped prefix is the original content.');
        self::assertSame($long, AuditPresenter::truncate($long, 1000), 'A larger budget keeps the full value.');

        // Multibyte safety: truncation never cuts inside a combining grapheme.
        self::assertSame('äëïöü', AuditPresenter::truncate('äëïöü', 5));
        self::assertSame('äëï…', AuditPresenter::truncate('äëïöü', 3));
    }

    // ------------------------------------------------------------------
    // Semantics
    // ------------------------------------------------------------------

    public function test_diff_rows_distinguish_added_removed_and_modified_with_both_values(): void
    {
        $audit = Audit::newFromEvent([
            'auditable_type' => 'App\\Models\\Article',
            'auditable_id' => '1',
            'event' => 'updated',
            'old_values' => ['title' => 'Old title', 'summary' => 'Gone', 'views' => 0],
            'new_values' => ['title' => 'New title', 'body' => 'Filled in', 'views' => 12],
            'changed_fields' => ['title', 'summary', 'body', 'views'],
        ]);

        $rows = AuditPresenter::diffRows($audit);
        $byField = array_column($rows, null, 'field');

        self::assertSame(['title', 'summary', 'body', 'views'], array_column($rows, 'field'));

        self::assertSame(AuditPresenter::KIND_MODIFIED, $byField['title']['kind']);
        self::assertSame('Old title', $byField['title']['old']);
        self::assertSame('New title', $byField['title']['new']);

        self::assertSame(AuditPresenter::KIND_ADDED, $byField['body']['kind'], 'Empty before, value now.');
        self::assertSame('Unknown', $byField['body']['old']);
        self::assertSame('Filled in', $byField['body']['new']);

        self::assertSame(AuditPresenter::KIND_REMOVED, $byField['summary']['kind'], 'Value before, empty now.');
        self::assertSame('Gone', $byField['summary']['old']);

        // The named risk again: a numeric 0 -> 12 change is `modified`, and
        // neither side is relabeled Yes/No.
        self::assertSame(AuditPresenter::KIND_MODIFIED, $byField['views']['kind']);
        self::assertSame('0', $byField['views']['old']);
        self::assertSame('12', $byField['views']['new']);

        // The localized kind label travels with the row so the view never
        // re-encodes the classification vocabulary.
        self::assertSame('Added', $byField['body']['kind_label']);
        self::assertSame('Removed', $byField['summary']['kind_label']);
        self::assertSame('Modified', $byField['title']['kind_label']);
    }

    public function test_create_and_delete_events_classify_whole_field_as_added_or_removed(): void
    {
        $created = Audit::newFromEvent([
            'auditable_type' => 'App\\Models\\Article',
            'auditable_id' => '2',
            'event' => 'created',
            'old_values' => [],
            'new_values' => ['title' => 'Brand new'],
            'changed_fields' => ['title'],
        ]);

        $deleted = Audit::newFromEvent([
            'auditable_type' => 'App\\Models\\Article',
            'auditable_id' => '3',
            'event' => 'deleted',
            'old_values' => ['title' => 'Was here'],
            'new_values' => [],
            'changed_fields' => ['title'],
        ]);

        self::assertSame(AuditPresenter::KIND_ADDED, AuditPresenter::diffRows($created)[0]['kind']);
        self::assertSame(AuditPresenter::KIND_REMOVED, AuditPresenter::diffRows($deleted)[0]['kind']);

        self::assertSame(AuditPresenter::KIND_ADDED, AuditPresenter::classify(null, 'x', 'created'));
        self::assertSame(AuditPresenter::KIND_REMOVED, AuditPresenter::classify('x', null, 'deleted'));
    }

    // ------------------------------------------------------------------
    // Escaping and the hidden-data floor
    // ------------------------------------------------------------------

    public function test_html_and_script_payloads_are_escaped_not_interpreted(): void
    {
        $payload = '<script>alert(1)</script>';

        self::assertSame($payload, AuditPresenter::format($payload), 'format() returns a plain string; escaping happens at the sink.');
        self::assertSame(
            '&lt;script&gt;alert(1)&lt;/script&gt;',
            AuditPresenter::escape($payload),
        );
        self::assertSame(
            '&quot;quoted&quot; &amp; &#039;apostrophe&#039;',
            AuditPresenter::escape('"quoted" & \'apostrophe\''),
            'ENT_QUOTES: attribute contexts are covered too.',
        );

        // JSON containing markup stays inert text in the viewer as well.
        $json = AuditPresenter::format(['snippet' => '<img src=x onerror=alert(1)>']);

        self::assertStringContainsString('<img', $json, 'Raw JSON text is data, not markup.');
        self::assertStringNotContainsString('<img src=x onerror=alert(1)>', AuditPresenter::escape($json), 'Escaped sink cannot produce a live tag.');
    }

    public function test_hidden_and_excluded_fields_never_reach_the_presenter_output(): void
    {
        config()->set('audit-trail.hidden_fields', ['date_of_birth']);

        $audit = Audit::newFromEvent([
            'auditable_type' => 'App\\Models\\Article',
            'auditable_id' => '4',
            'event' => 'updated',
            'old_values' => [
                'title' => 'Old',
                'password' => self::SECRET,
                'credit_card_number' => '4111111111111234',
                'date_of_birth' => '1990-01-01',
            ],
            'new_values' => [
                'title' => 'New',
                'password' => 'rotated-' . self::SECRET,
                'credit_card_number' => '5555555555554444',
                'date_of_birth' => '1991-02-02',
            ],
            'changed_fields' => ['title', 'password', 'credit_card_number', 'date_of_birth'],
        ]);

        $rendered = AuditPresenter::rawJsonViewer($audit->rawJson());

        // Default path: hidden and excluded names are absent entirely,
        // and their field names are gone from the diff row set.
        self::assertStringNotContainsString(self::SECRET, $rendered);
        self::assertStringNotContainsString('1990-01-01', $rendered);
        self::assertStringNotContainsString('4111111111111234', $rendered);
        self::assertSame(['title'], array_column(AuditPresenter::diffRows($audit), 'field'));

        // Override path: a hidden (non-floor) name may re-appear, but
        // masked — never raw — and the floor still stays out.
        $overrideRows = array_column(AuditPresenter::diffRows($audit, allowHiddenOverride: true), null, 'field');

        self::assertArrayNotHasKey('password', $overrideRows, 'The exclusion floor is non-removable.');
        self::assertArrayNotHasKey('credit_card_number', $overrideRows);
        self::assertArrayHasKey('date_of_birth', $overrideRows);
        self::assertStringNotContainsString('1990-01-01', $overrideRows['date_of_birth']['old'] . $overrideRows['date_of_birth']['new']);
        self::assertStringContainsString('*', $overrideRows['date_of_birth']['old'], 'Re-admitted hidden data is masked.');
    }

    // ------------------------------------------------------------------
    // Shared rendered markup, tokens and focus styling
    // ------------------------------------------------------------------

    public function test_diff_component_renders_the_presenter_output_with_escapes_and_semantic_labels(): void
    {
        $audit = Audit::newFromEvent([
            'id' => 9,
            'auditable_type' => 'App\\Models\\Article',
            'auditable_id' => '9',
            'event' => 'updated',
            'old_values' => [
                'title' => '<script>alert(1)</script>',
                'summary' => 'Gone',
                'body' => 'Short',
                'meta' => ['a' => 1],
            ],
            'new_values' => [
                'title' => 'New "title"',
                'slug' => 'new-title',
                'body' => str_repeat('z', 300),
                'meta' => ['a' => 2],
            ],
            'changed_fields' => ['title', 'summary', 'slug', 'body', 'meta'],
        ]);

        $html = view('audit-trail::components.diff', ['audit' => $audit])->render();

        // No live markup anywhere in the rendered payload.
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('&quot;', $html, 'Quotes in values are escaped.');

        // Semantic table anatomy, a caption that names the region and
        // per-column headers referenced by the responsive data-labels.
        self::assertStringContainsString('<table class="at-diff"', $html);
        self::assertStringContainsString('<caption>Field changes for audit log entry 9</caption>', $html);
        self::assertStringContainsString('<th scope="col">Old Value</th>', $html);
        self::assertStringContainsString('<th scope="col">New Value</th>', $html);
        self::assertStringContainsString('data-label="Old Value"', $html);

        // Kind classes plus text labels (color is never the
        // only channel) and both old and new values present.
        self::assertStringContainsString('class="at-diff-modified"', $html);
        self::assertStringContainsString('class="at-diff-added"', $html);
        self::assertStringContainsString('class="at-diff-removed"', $html);
        self::assertStringContainsString('at-diff-kind', $html);
        self::assertStringContainsString('at-sr-only', $html);
        self::assertStringContainsString('New &quot;title&quot;', $html);
        self::assertStringContainsString('<td class="at-diff-old" data-label="Old Value">', $html);
        self::assertStringContainsString('Change type: Added', $html, 'The kind is announced, not just colored.');

        // JSON value goes to the escaped <pre><code> viewer.
        self::assertStringContainsString('<pre class="at-diff-json"><code>', $html);

        // Expandable toggle is native, keyboard-operable details.
        self::assertStringContainsString('<details class="at-diff-long">', $html);
        self::assertStringContainsString('<summary>Show full value</summary>', $html);
        self::assertStringContainsString(str_repeat('z', 300), $html, 'Detail mode keeps the full value reachable.');
        self::assertStringContainsString('<div class="at-diff-long-full">' . str_repeat('z', 300) . '</div>', $html);
        self::assertSame(1, substr_count($html, '<details class="at-diff-long">'), 'Only the long side gets an expander (per-side flags).');

        // Empty-state string is NOT emitted when rows exist (clear
        // empty states; both paths resolve through the lang key).
        self::assertStringNotContainsString('No records found', $html);
    }

    public function test_rendered_matrix_covers_every_targeted_value_kind(): void
    {
        // Targeted QA scenario in one render: script, HTML, JSON, null,
        // boolean, date and long-text fixtures through the real component.
        $audit = Audit::newFromEvent([
            'id' => 12,
            'auditable_type' => 'App\\Models\\Article',
            'auditable_id' => '12',
            'event' => 'updated',
            'old_values' => [
                'script' => '<script>alert(1)</script>',
                'html' => '<a href="http://evil.test">click <b>me</b></a>',
                'settings' => '{"theme":"dark","levels":[1,2]}',
                'nickname' => null,
                'published' => true,
                'published_at' => '2026-11-24 10:30:00',
            ],
            'new_values' => [
                'script' => '<img src=x onerror=alert(1)>',
                'html' => '<p>safe</p>',
                'settings' => ['theme' => 'light', 'levels' => [1, 2, 3]],
                'nickname' => 'hana',
                'published' => false,
                'published_at' => '2026-11-25 08:00:00',
                'notes' => str_repeat('long note ', 40),
            ],
            'changed_fields' => ['script', 'html', 'settings', 'nickname', 'published', 'published_at', 'notes'],
        ]);

        $html = view('audit-trail::components.diff', ['audit' => $audit])->render();

        self::assertSame(7, substr_count($html, '<tr class="at-diff-'), 'Every fixture field renders exactly one row.');

        // Script/HTML payloads: escaped text only, zero live tags.
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringNotContainsString('<a href=', $html);
        self::assertStringNotContainsString('<p>safe</p>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('&lt;p&gt;safe&lt;/p&gt;', $html);

        // Boolean, null and date as localized text.
        self::assertSame(1, preg_match('/<td class="at-diff-old"[^>]*>\s*Yes\s/', $html), 'true renders as Yes.');
        self::assertSame(1, preg_match('/<td class="at-diff-new"[^>]*>\s*No\s/', $html), 'false renders as No.');
        self::assertStringContainsString('Unknown', $html, 'null renders the localized Unknown label.');
        self::assertStringContainsString('2026-11-24 10:30:00', $html, 'Dates render via the configured format/timezone.');
        self::assertStringContainsString('2026-11-25 08:00:00', $html);

        // JSON in the escaped pretty viewer, long text expandable.
        self::assertStringContainsString('<pre class="at-diff-json"><code>', $html);
        self::assertStringContainsString('&quot;theme&quot;: &quot;light&quot;', $html);
        self::assertStringContainsString('<details class="at-diff-long">', $html);
        self::assertStringContainsString(str_repeat('long note ', 40), $html, 'Detail mode keeps the full long text reachable.');
    }

    public function test_diff_component_renders_through_the_theme_independent_component_tag(): void
    {
        // theming.md: `<x-audit-trail::*>` is the contract both
        // themes and component-only hosts use; the list context (mode=table)
        // truncates instead of expanding.
        $audit = Audit::newFromEvent([
            'id' => 10,
            'auditable_type' => 'App\\Models\\Article',
            'auditable_id' => '10',
            'event' => 'updated',
            'old_values' => ['body' => str_repeat('x', 300)],
            'new_values' => ['body' => str_repeat('y', 300)],
            'changed_fields' => ['body'],
        ]);

        $html = Blade::render(
            '<x-audit-trail::diff :audit="$audit" mode="table" />',
            ['audit' => $audit],
        );

        self::assertStringContainsString('class="at-diff"', $html);
        self::assertStringContainsString(str_repeat('x', AuditPresenter::LIST_TRUNCATE) . '…', $html, 'List mode truncates long text.');
        self::assertStringNotContainsString(str_repeat('x', 300), $html);
        self::assertStringNotContainsString('<details class="at-diff-long">', $html, 'List mode defers expansion to detail.');
    }

    public function test_diff_component_shows_the_localized_empty_state(): void
    {
        $audit = Audit::newFromEvent([
            'id' => 11,
            'auditable_type' => 'App\\Models\\Article',
            'auditable_id' => '11',
            'event' => 'updated',
            'old_values' => [],
            'new_values' => [],
            'changed_fields' => [],
        ]);

        $html = view('audit-trail::components.diff', ['audit' => $audit])->render();

        // clear empty state, localized string.
        self::assertStringContainsString('No records found', $html);
        self::assertStringNotContainsString('<table', $html);
    }

    public function test_base_css_ships_brand_tokens_focus_styling_and_stays_scoped(): void
    {
        $css = (string) file_get_contents(self::PACKAGE_ROOT . '/resources/dist/audit-trail-base.css');

        self::assertStringContainsString('#FF9601', $css, 'Accent token present.');
        self::assertStringContainsString('#31383E', $css, 'Ink token present.');
        self::assertStringContainsString(':focus-visible', $css, 'Keyboard focus styling.');
        self::assertStringContainsString('--at-accent-ink: #9A5B00', $css, 'Small accent text uses the derived ink, not raw accent.');
        self::assertStringContainsString('--at-accent-ink: #FFB866', $css, 'Dark variant of the accent ink.');

        // The theming decision: every selector is wrapper-scoped — no global element
        // rules that could restyle the host application.
        foreach (explode("\n", $css) as $line) {
            $trimmed = trim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '*')
                || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '})')
                || str_starts_with($trimmed, '}') || str_starts_with($trimmed, '@media')
                || str_starts_with($trimmed, '@') || ! str_ends_with($trimmed, '{')) {
                continue;
            }

            self::assertStringContainsString('.audit-trail-root', $trimmed, "Unscoped selector shipped: {$trimmed}");
        }
    }
}
