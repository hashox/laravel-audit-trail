<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Controllers;

use DateTimeInterface;
use Hashox\AuditTrail\Http\Requests\AuditListRequest;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Support\AuditPresenter;
use Hashox\AuditTrail\Support\AuditTypeResolver;
use Hashox\AuditTrail\Support\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;

/**
 * Model record history page (`/model/{type}/{id}`,
 * `audit-trail.model-history`, v1.1).
 *
 * "All audit entries for one model record" — e.g. every change to
 * `App\Models\Product` #45 — rendered in the resolved theme through the same
 * query seam, pagination, detail and diff contracts the global list
 * uses. It is the record-scoped sibling of
 * {@see AuditLogController::index()} and shares its theme/layout cascade via
 * {@see RendersThemedAuditViews} (the theming decision), so both pages resolve the
 * theme, the custom namespace, the embedded host layout and dark mode
 * identically — one dashboard, one theme.
 *
 * Authorization is enforced before a row is read: the route carries
 * `audit-trail.authorize:view` and {@see AuditListRequest}
 * re-checks login + the `view` gate, exactly as the list page does. A host
 * that mounts this action itself must attach the same alias —
 * it is public for that reuse.
 *
 * Safe type resolution (known risk "arbitrary model class resolution"): the
 * `{type}` segment resolves to a concrete class ONLY through the same path
 * {@see \Hashox\AuditTrail\Actions\RestoreAuditVersion} uses — a real
 * `class_exists()` name or a registered morph alias — and then it must be an
 * Eloquent model this package actually audits (the config `models` map, the
 * {@see Auditable} trait, or an attached observer). Anything else — a
 * non-existent class, a non-model, or a model that is not audited — aborts with
 * one generic 404 that never echoes the supplied name or the reason. All
 * three rejection paths return the identical empty 404, so the page is not a
 * class-existence oracle and leaks no FQCN (a deliberate rule).
 *
 * Record scoping (known risk "history queries scan unrelated records"): the
 * resolved FQCN + `{id}` are ANDed onto the builder through
 * {@see AuditLogQuery::forRecord()}, matching how
 * {@see \Hashox\AuditTrail\Actions\BuildAuditPayload} stores `auditable_type`
 * (the concrete `$model::class`, not a morph alias). One record's history can
 * therefore never widen to another record's or another type's rows.
 *
 * A record that is audited but has no entries yet — including one that has
 * since been deleted, whose history this page still preserves — renders the
 * empty state rather than a 404: the goal of the page is "show the history",
 * and an empty history is a valid answer. Existence of the underlying row is
 * deliberately NOT required (a bounded decision — the record scope, not row
 * existence, is what that goal asks for; requiring the row would hide the
 * history of a deleted record).
 *
 * Timeline (v1.2): the same authorized route answers an
 * opt-in chronological timeline when it is asked for `?view=timeline`. This is
 * a *view mode of the model-history route*, not a second surface — it reuses
 * the identical `{type}` resolution, `forRecord()` scope, `AuditListRequest`
 * login + `view` gate, tenant predicate and pagination, so the timeline can
 * never be broader than the table it alternates. Only the ordering
 * and the rendering differ: {@see AuditLogQuery::chronological()} pins the
 * `created_at` axis (a non-date list sort such as `user` degrades to
 * newest-first rather than breaking chronology) and the page's entries are
 * bucketed into day groups by {@see self::timelineDays()}.
 *
 * Compare (v1.2): the same authorized route also answers a
 * two-version comparison when asked for `?view=compare&from=X&to=Y`. It is a
 * third *view mode*, not a second surface — same `{type}` allow-list,
 * `forRecord()` scope, login + `view` gate and tenant predicate — with two
 * deliberate additions: a `view_detail` gate re-check (a comparison reveals
 * per-field values, so it must never be a wider door than the diff page) and a
 * single record+tenant-scoped load of BOTH selected ids, so a cross-record or
 * cross-tenant id is simply absent (404) rather than trusted. See
 * {@see self::compare()} for the full contract and the comparison semantic.
 *
 * @internal Concrete controller (src/Http/Controllers/*);
 * Public for method-3 host reuse, but the observable surface
 * is the `audit-trail.model-history` route and its rendered page,
 * not this class.
 */
final class ModelHistoryController
{
    /**
     * The theme / layout render cascade the theming decision defines, shared with
     * {@see AuditLogController} (see {@see RendersThemedAuditViews} for why a
     * `final` controller shares it as a trait rather than a base class).
     */
    use RendersThemedAuditViews;

    /**
     * The opt-in timeline view mode, selected by the
     * `?view=timeline` query parameter on the model-history route. The whole
     * vocabulary is this one word: anything else — an absent parameter, another
     * string, or an array (`?view[]=timeline`) — is the default table view, so
     * the parameter can never select a view the package does not ship and can
     * never be echoed back.
     */
    private const VIEW_TIMELINE = 'timeline';

    /**
     * The default (table) view mode name handed to the views for the switch
     * control's `aria-current` state.
     */
    private const VIEW_TABLE = 'table';

    /**
     * The opt-in two-version comparison view mode, selected by
     * `?view=compare` on the model-history route. Same one-word discipline as
     * {@see self::VIEW_TIMELINE}: strict equality, never echoed back, and an
     * array (`?view[]=compare`) or any other value falls through to the table.
     */
    private const VIEW_COMPARE = 'compare';

    /**
     * Day-heading pattern for the timeline's date groups. Bounded decision:
     * `audit-trail.date_format` is a *timestamp* format (every
     * {@see AuditPresenter} preset carries a time part), so a whole-day heading
     * uses this fixed pattern through `translatedFormat()` — localized by the
     * app locale like every other package date — while each entry inside the
     * group keeps the configured {@see AuditPresenter::format()} timestamp.
     */
    private const DAY_LABEL_FORMAT = 'D, j M Y';

    /**
     * Record history (`/model/{type}/{id}`): the record's
     * audit entries, validated/filtered/sorted/paginated through the shared
     * seam and scoped to the exact resolved type + id. With
     * `?view=timeline` the same scoped, paginated entries
     * render as a chronological day-grouped timeline instead of a table.
     */
    public function modelHistory(AuditListRequest $request, string $type, string $id): View
    {
        try {
            $class = AuditTypeResolver::resolveAuditableType($type);
        } catch (ModelNotFoundException) {
            // One generic 404 that never echoes the supplied name or the
            // reason — the same rejection the API surface maps. The
            // timeline mode is resolved *after* this, so it adds no second
            // resolution path and no way to reach a row the table cannot.
            abort(404);
        }

        // Two-version comparison short-circuits before the
        // table/timeline pagination: it loads exactly the two selected entries
        // (see compare()). Resolved *after* the {type} allow-list, so it adds no
        // second class-resolution path and no way to reach a row the table cannot.
        if ($request->input('view') === self::VIEW_COMPARE) {
            return $this->compare($request, $class, $id);
        }

        // Strict equality against the frozen one-word vocabulary: an array or
        // any other value simply is not the timeline (never a view-name oracle,
        // never echoed back, never a 500).
        $timeline = $request->input('view') === self::VIEW_TIMELINE;

        // Scope first, then paginate: forRecord() ANDs the type+id onto the
        // same builder search/filters/sort already compose, so the
        // count and the page are both record-bounded — and so is the timeline.
        $query = $request->auditQuery()->forRecord($class, $id);

        // The timeline direction is derived from the same validated `sort`
        // parameter: only its two chronological keys survive, a non-date list
        // ordering degrades to newest-first so the axis stays a time axis.
        $direction = self::timelineDirection((string) $request->validated('sort'));

        if ($timeline) {
            $query->chronological($direction);
        }

        $page = $query->paginate((int) $request->validated('page'));

        $base = class_basename($class);

        $data = [
            'title' => (string) trans('audit-trail::messages.model_history'),
            'heading' => (string) trans('audit-trail::messages.model_history_heading', [
                'model' => $base,
                'id' => $id,
            ]),
            'modelBase' => $base,
            'recordType' => $class,
            'recordId' => $id,
            'paginator' => $page,
            'schema' => AuditLogQuery::schema(),
            'filters' => $request->filters() + [
                'search' => $request->input('search'),
            ],
            'sort' => (string) ($request->input('sort') ?? 'newest'),
            'perPage' => (int) $page->perPage(),
            'viewMode' => $timeline ? self::VIEW_TIMELINE : self::VIEW_TABLE,
        ];

        if (! $timeline) {
            return $this->render('model-history', $data, $request->all());
        }

        $data['title'] = (string) trans('audit-trail::messages.timeline');
        // The timeline's direction control renders the *effective* ordering, so
        // a `sort=user` the timeline cannot honor is never shown as selected.
        $data['sort'] = $direction;
        $data['directions'] = AuditLogQuery::TIMELINE_DIRECTIONS;
        $data['days'] = self::timelineDays($page);

        return $this->render('timeline', $data, $request->all());
    }

    /**
     * Map the validated `sort` value onto the timeline's two-value
     * direction vocabulary ({@see AuditLogQuery::TIMELINE_DIRECTIONS}). Leniency
     * lives here, not in the query seam: `user`/`model`/`event` are legitimate
     * list orderings with no chronological meaning, so the timeline answers them
     * with its own default instead of rejecting the viewer's switch.
     */
    private static function timelineDirection(string $sort): string
    {
        return in_array($sort, AuditLogQuery::TIMELINE_DIRECTIONS, true) ? $sort : 'newest';
    }

    /**
     * Bucket ONE PAGE of already-chronological entries into day groups
     * ("2026-11-21 10:30 … / 2026-11-20 14:10 …"), computed
     * once here so both themes render identical groups and identical headings
     * instead of each re-deriving the calendar.
     *
     * Timezone (known risk "timezone ordering appears incorrect"): the day a
     * timestamp belongs to is computed in the SAME display timezone
     * {@see AuditPresenter::format()} renders the entry times in
     * (`audit-trail.default_timezone`, falling back to `app.timezone`), so a
     * heading can never contradict the times listed under it — a 00:30 UTC
     * event displayed as 19:30 the previous evening groups with that evening,
     * not with the UTC day. Group order is the query's own order: a timezone
     * shift is monotonic, so it never reorders rows and the groups stay
     * chronological in both directions.
     *
     * Deliberately page-scoped, not history-scoped (known risk "timeline
     * queries load excessive history"): a day that spans a page boundary
     * renders one heading per page rather than loading the whole history to
     * merge them — bounds win over an unbroken heading.
     *
     * Each entry is handed to the views as `['audit' => Audit, 'time' => string]`
     * where `time` is the ISO-8601 timestamp in that same display timezone, so
     * a `<time datetime>` attribute can never disagree with the visible
     * {@see AuditPresenter::format()} text next to it (and no theme re-derives
     * the timezone rule). `time` is empty for an undated row.
     *
     * @return list<array{date: string, label: string, entries: list<array{audit: Audit, time: string}>}>
     */
    private static function timelineDays(LengthAwarePaginator $page): array
    {
        $timezone = self::displayTimezone();
        $days = [];

        foreach ($page->items() as $audit) {
            if (! $audit instanceof Audit) {
                continue;
            }

            // `created_at` is nullable in the frozen schema: an undated row
            // keeps its own localized Unknown group rather than disappearing
            // from a timeline that is meant to show the record's whole recorded
            // history (it still renders, still links to detail/diff —).
            $at = $audit->created_at instanceof DateTimeInterface
                ? Carbon::instance($audit->created_at)->setTimezone($timezone)
                : null;

            $key = $at?->format('Y-m-d') ?? '';

            if (! isset($days[$key])) {
                $days[$key] = [
                    'date' => $key,
                    'label' => $at?->translatedFormat(self::DAY_LABEL_FORMAT)
                        ?? (string) trans('audit-trail::messages.unknown'),
                    'entries' => [],
                ];
            }

            $days[$key]['entries'][] = [
                'audit' => $audit,
                'time' => $at?->format('c') ?? '',
            ];
        }

        return array_values($days);
    }

    /**
     * The display timezone shared with {@see AuditPresenter::format()} — the
     * same `audit-trail.default_timezone` → `app.timezone` fallback, so the day
     * a timeline group names and the times it lists are always the same clock.
     */
    private static function displayTimezone(): string
    {
        $configured = config('audit-trail.default_timezone');

        return is_string($configured) && $configured !== ''
            ? $configured
            : (string) config('app.timezone', 'UTC');
    }

    /**
     * Two-version comparison ("user can select two audit entries
     * and compare them", v1.2).
     *
     * A THIRD view mode of the model-history route (`?view=compare&from=X&to=Y`),
     * not a second surface: it reuses the identical `{type}` allow-list already
     * resolved by {@see self::modelHistory}, the seam's
     * {@see AuditLogQuery::forRecord()} type+id scope, the
     * {@see AuditListRequest} login + `view` gate and the composed tenant
     * predicate, so a comparison can never be broader than the table it
     * alternates with.
     *
     * Detail-level authorization (goal: "comparison cannot become an alternate
     * data-exposure path"): the route carries only the `view` ability, but a
     * comparison reveals per-field old/new VALUES exactly like the
     * `/{audit}/diff` page, which is gated by `view_detail`. This mode re-checks
     * {@see AuditGate::permits()} for `view_detail` before reading a value, so a
     * viewer allowed the list/history but not entry detail cannot reach values
     * through the comparison door.
     *
     * (same auditable type + record id) and the known risk "one selected
     * entry bypasses tenant checks" are closed STRUCTURALLY, not by trusting the
     * two ids: both entries are loaded through ONE query already constrained by
     * forRecord(type,id) AND the tenant predicate, then matched by id. An id
     * that is missing, belongs to another record, or belongs to another tenant
     * is simply absent from that set → 404 (never a 403 existence oracle,
     * The API-and-tenant decision). A supplied-but-malformed id is 404 too; an absent
     * selection is the 200 picker prompt, not an error.
     *
     * Comparison semantic (bounded decision — states the capability, not
     * the algorithm): each selected entry is a VERSION = the state it captured,
     * i.e. its sanitized post-values ({@see Audit::displayNewValues()}), falling
     * back to its pre-values for a deleted entry (empty new set).
     * The earlier-captured version is the base ("old") side and the later the
     * target ("new") side, oriented by created_at (id tiebreak), so
     * added/removed/modified read as a forward transition regardless of pick
     * order. Rows are built with the SAME presenter the diff page uses —
     * {@see AuditPresenter::classify()}/{@see AuditPresenter::format()}/
     * {@see AuditPresenter::isLongText()} over already-sanitized values — so
     * masking, hidden-field removal, localization, boolean/date/JSON formatting
     * and long-value expansion are IDENTICAL to the normal diff view
     * and never bypass the floor.
     *
     * Because entries store the changed subset by default (config
     * `store_full_snapshot = false`), a field one version captured and the other
     * did not is classified against the empty side on the values actually
     * recorded; hosts wanting complete per-version state enable that config. The
     * rendered note and the two labeled version cards state which versions are
     * compared and that intermediate entries are not shown as separate steps
     * (known risk "non-adjacent versions mistaken for a direct transition").
     */
    private function compare(AuditListRequest $request, string $class, string $id): View
    {
        // Detail-level gate (see docblock): a comparison exposes values, not
        // just the row list the `view` ability on this route already allows.
        abort_unless(app(AuditGate::class)->permits('view_detail', $request->user()), 403);

        // The API-and-tenant decision: a null-scope caller on an isolated deployment fails
        // closed here too — the same guard show()/diff()/restore carry. The
        // FormRequest already asserted this; re-asserted for defense in depth.
        $tenants = app(TenantContext::class);
        $tenants->assertReadableScope();

        $fromRaw = $request->input('from');
        $toRaw = $request->input('to');
        $fromId = self::entryId($fromRaw);
        $toId = self::entryId($toRaw);

        // A supplied-but-unparseable id is an invalid selection → 404; an
        // absent one is simply "not chosen yet" and falls through to the picker.
        if ((self::supplied($fromRaw) && $fromId === null)
            || (self::supplied($toRaw) && $toId === null)) {
            abort(404);
        }

        $base = class_basename($class);

        // The picker lists the record's most recent versions (bounded by the
        // frozen page ceiling) through the SAME record + tenant scope, so
        // an out-of-scope entry is never offered as an option.
        $optionsQuery = (new AuditLogQuery())->forRecord($class, $id);
        $tenants->scope($optionsQuery);
        $versions = self::versionOptions(
            $optionsQuery->chronological('newest')->toBase()->limit(AuditLogQuery::MAX_PER_PAGE)->get()
        );

        $data = [
            'title' => (string) trans('audit-trail::messages.compare'),
            'heading' => (string) trans('audit-trail::messages.model_history_heading', [
                'model' => $base,
                'id' => $id,
            ]),
            'modelBase' => $base,
            'recordType' => $class,
            'recordId' => $id,
            'versions' => $versions,
            'fromId' => $fromId,
            'toId' => $toId,
            'viewMode' => self::VIEW_COMPARE,
        ];

        // Not both chosen yet → the 200 picker prompt: never a 404 for simply
        // landing on the mode, and never a one-sided comparison.
        if ($fromId === null || $toId === null) {
            $data['older'] = null;
            $data['newer'] = null;
            $data['rows'] = [];
            $data['prompt'] = true;

            return $this->render('compare', $data, $request->all());
        }

        // Load BOTH through one record + tenant scoped query (+ the "one
        // entry bypasses tenant" risk): a missing, cross-record or cross-tenant
        // id is simply absent from this set.
        $selectionQuery = (new AuditLogQuery())->forRecord($class, $id);
        $tenants->scope($selectionQuery);
        $selected = $selectionQuery->toBase()
            ->whereIn('id', [$fromId, $toId])
            ->get()
            ->keyBy(static fn (Audit $audit): int => (int) $audit->id);

        $fromEntry = $selected->get($fromId);
        $toEntry = $selected->get($toId);

        if (! $fromEntry instanceof Audit || ! $toEntry instanceof Audit) {
            // Invalid / missing / cross-record / cross-tenant selection.
            abort(404);
        }

        [$older, $newer] = self::orient($fromEntry, $toEntry);

        $data['older'] = $older;
        $data['newer'] = $newer;
        $data['rows'] = self::compareRows($older, $newer);
        $data['prompt'] = false;

        return $this->render('compare', $data, $request->all());
    }

    /**
     * Parse a selection id: a positive integer in the unsigned big-int
     * shape (mirrors {@see AuditLogQuery}'s user-id pattern), else null. The raw
     * value is only ever used as a bound integer, never as SQL.
     */
    private static function entryId(mixed $raw): ?int
    {
        if (! is_scalar($raw)) {
            return null;
        }

        $text = trim((string) $raw);

        if (preg_match('/^\d{1,20}$/', $text) !== 1) {
            return null;
        }

        $id = (int) $text;

        return $id > 0 ? $id : null;
    }

    /**
     * Whether a non-empty value was supplied for a selection parameter, so an
     * unparseable one is an *invalid* selection (404) while an absent one is
     * just "not chosen yet" (the picker prompt).
     */
    private static function supplied(mixed $raw): bool
    {
        return is_scalar($raw) && trim((string) $raw) !== '';
    }

    /**
     * Picker options from the record's bounded, in-scope entries: each is
     * `['id' => int, 'label' => string]`, labeled once here so both themes render
     * identical options (parity, mirroring {@see self::timelineDays()}).
     *
     * @param  iterable<mixed>  $entries
     * @return list<array{id: int, label: string}>
     */
    private static function versionOptions(iterable $entries): array
    {
        $options = [];

        foreach ($entries as $audit) {
            if (! $audit instanceof Audit) {
                continue;
            }

            $options[] = [
                'id' => (int) $audit->id,
                'label' => self::versionLabel($audit),
            ];
        }

        return $options;
    }

    /**
     * One picker label: `#id · Event · localized time`. The event uses the
     * frozen vocabulary when known and the stored name otherwise (a
     * custom event is data); the time is {@see AuditPresenter::format()} so it
     * matches every other rendered timestamp, degrading to the
     * localized Unknown for an undated row (created_at is nullable).
     */
    private static function versionLabel(Audit $audit): string
    {
        $known = ['created', 'updated', 'deleted', 'restored'];
        $event = $audit->event;

        $eventLabel = in_array($event, $known, true)
            ? (string) trans('audit-trail::messages.' . $event)
            : ($event !== null && $event !== ''
                ? (string) $event
                : (string) trans('audit-trail::messages.unknown'));

        $time = $audit->created_at instanceof DateTimeInterface
            ? AuditPresenter::format($audit->created_at)
            : (string) trans('audit-trail::messages.unknown');

        return '#' . $audit->id . ' · ' . $eventLabel . ' · ' . $time;
    }

    /**
     * Order the two selected entries so the earlier-captured one is the base
     * ("old") side: created_at ascending, id as the deterministic tiebreak for
     * same-second or undated rows (mirrors {@see AuditLogQuery}'s tiebreaker).
     *
     * @return array{0: Audit, 1: Audit}
     */
    private static function orient(Audit $a, Audit $b): array
    {
        return self::compareChronologically($a, $b) <= 0 ? [$a, $b] : [$b, $a];
    }

    private static function compareChronologically(Audit $a, Audit $b): int
    {
        $at = $a->created_at instanceof DateTimeInterface ? $a->created_at->getTimestamp() : null;
        $bt = $b->created_at instanceof DateTimeInterface ? $b->created_at->getTimestamp() : null;

        if ($at !== null && $bt !== null && $at !== $bt) {
            return $at <=> $bt;
        }

        return ((int) $a->id) <=> ((int) $b->id);
    }

    /**
     * Field-by-field comparison rows between two versions, in the SAME shape
     * {@see AuditPresenter::diffRows()} returns so both themes reuse the diff
     * markup verbatim. Fields whose captured value is identical on
     * both sides are omitted (only real differences render); each
     * remaining field is classified with the shared presenter
     * and both sides formatted with
     * {@see AuditPresenter::format} over already-sanitized
     * values, so masking/hidden/localization/long-text behave exactly as on the
     * diff page. No event is passed to classify(): a cross-version comparison is
     * not one lifecycle event, so added/removed come from the empty-side rule.
     *
     * @return list<array{field: string, kind: string, kind_label: string, old: string, new: string, raw_old: mixed, raw_new: mixed, is_long_old: bool, is_long_new: bool}>
     */
    private static function compareRows(Audit $older, Audit $newer): array
    {
        $oldState = self::versionState($older);
        $newState = self::versionState($newer);

        $rows = [];

        foreach (array_unique([...array_keys($oldState), ...array_keys($newState)]) as $field) {
            $oldRaw = $oldState[$field] ?? null;
            $newRaw = $newState[$field] ?? null;

            if (self::valuesEqual($oldRaw, $newRaw)) {
                continue;
            }

            $kind = AuditPresenter::classify($oldRaw, $newRaw);

            $rows[] = [
                'field' => $field,
                'kind' => $kind,
                'kind_label' => (string) trans('audit-trail::messages.' . $kind),
                'old' => AuditPresenter::format($oldRaw),
                'new' => AuditPresenter::format($newRaw),
                'raw_old' => $oldRaw,
                'raw_new' => $newRaw,
                'is_long_old' => AuditPresenter::isLongText($oldRaw),
                'is_long_new' => AuditPresenter::isLongText($newRaw),
            ];
        }

        return $rows;
    }

    /**
     * The state one entry captures as a VERSION: its sanitized post-values, or —
     * for a deleted entry, whose new set is empty by — its sanitized
     * pre-values (the last known state). Keys are normalized to strings; hidden
     * and excluded fields are already removed by the Audit display methods
     * (floor), so this never widens exposure.
     *
     * @return array<string, mixed>
     */
    private static function versionState(Audit $audit): array
    {
        $new = $audit->displayNewValues();
        $state = $new !== [] ? $new : $audit->displayOldValues();

        $out = [];

        foreach ($state as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * Whether two sanitized captured values are the same for comparison
     * purposes: strict identity, or both "empty" in the presenter's sense
     * (null/''/[] — they render identically as Unknown), or structurally equal
     * JSON-safe arrays. Mirrors {@see AuditPresenter}'s empty rule so an
     * unchanged field never renders as a difference.
     */
    private static function valuesEqual(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }

        $aEmpty = $a === null || $a === '' || $a === [];
        $bEmpty = $b === null || $b === '' || $b === [];

        if ($aEmpty && $bEmpty) {
            return true;
        }

        if (is_array($a) && is_array($b)) {
            return self::stableEncode($a) === self::stableEncode($b);
        }

        return false;
    }

    /**
     * Structural equality helper for sanitized JSON-safe arrays; an unencodable
     * structure (invalid UTF-8 in host data) degrades to a serialized form so
     * the comparison still returns a stable answer instead of throwing.
     */
    private static function stableEncode(array $value): string
    {
        try {
            return (string) json_encode($value, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return serialize($value);
        }
    }
}
