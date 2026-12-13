# Dashboard and Theming — hashox/laravel-audit-trail v1.0

- **Doc ID:** DOC-003
- **Status:** Accepted (with the v1.0 sign-off, `docs/releases/v1.0-sign-off.md`)
- **Date:** 2026-11-26
- **Ticket:** AT-019
- **Source requirements:** src.txt §21.4 (dashboard integration), §21.5 (theming), §11.1–§11.8, §10.1–§10.10, §22.1 (list/detail/diff, two themes)
- **Relationship to other docs:** `docs/ui/theming.md` (UI-001) is the theming *reference* written before the views existed; `docs/adr/0004-...md` is normative. This document is the **as-shipped** guide and takes precedence over UI-001 wherever the two disagree about what v1.0 contains — see §8 for the exact list of those disagreements, which were recorded as bounded follow-ups in the v1.0 sign-off.

## 1. Routes (standalone dashboard)

With the defaults (`enabled`, `dashboard.enabled`, `register_routes` all `true`)
the provider registers these routes at boot:

| Name | URI | Action | Authorization seam |
| --- | --- | --- | --- |
| `audit-trail.index` | `GET /audit-trail` | List page (DP-1) | `audit-trail.guest` + `audit-trail.authorize:view` |
| `audit-trail.filters` | `POST /audit-trail/filters` | Filter apply (PRG to the clean index URL) | same as `index` |
| `audit-trail.show` | `GET /audit-trail/{audit}` | Detail page (DP-2) | `audit-trail.guest` + `audit-trail.authorize:view_detail`, `{audit}` is `whereNumber` |
| `audit-trail.diff` | `GET /audit-trail/{audit}/diff` | Old/new diff page (DP-3) | same as `show` |
| `audit-trail.asset` | `GET /audit-trail/assets/{file}` | Serves the package's own CSS | intentionally public: no user data, `[A-Za-z0-9._-]+\.css` + `realpath()` containment, `text/css` + `nosniff` |

The table is the DP-1…DP-3 core; the always-on export/model-history/user-activity
routes are documented in their own guides. The one **switch-bound** route is
`audit-trail.restore` (`POST /audit-trail/{audit}/restore`), registered only while
`restore.enabled` is on at boot — it is the single write target of the
restore/rollback controls described below.

**Filter transport (owner decision 2026-12-12, ADR-0004 addendum item 5):** the filter
form POSTs to `audit-trail.filters` instead of re-submitting the index GET, so filter
parameters never appear in the address bar. `AuditLogController@storeFilters` validates
the body with the same `AuditListRequest` vocabulary, stores it in the session under
`audit-trail:list-state`, and redirects to the clean index URL; explicit GET query
parameters on `index` still override that session state (and sync back into it), so a
shared filtered link keeps working. The static `filters` segment cannot collide with the
`whereNumber` `{audit}` parameter route.

A guest under the read-only floor is the one exception: `read_only_for_guest` makes
every POST a generic 403 (`docs/security.md` §2), so such a visitor is served the
original `GET` form aimed at the list URL, with their own arrival parameters (notably
`access_token`) preserved as hidden inputs and the Clear controls rendered as links.
Nothing about the floor is relaxed to make the POST form work. Pagination is unaffected
in both cases: pager links carry only what the client actually sent, so a clean URL
keeps clean `?page=N` links and clicking through never undoes the applied sort or page
size.

Group attributes come from config: prefix `dashboard.path`, optional
`dashboard.domain`, middleware `dashboard.middleware` (default `['web','auth']`),
name prefix `route_name_prefix`. The access seam order is fixed: guest validation
**first**, then the per-action authorization check (AT-014).

Missing records 404 through implicit binding. No inert control ships on any page:
export got its real, permission-gated button in AT-026 (`docs/export.md`), and
restore/rollback ship theirs only while `restore.enabled` is on (AT-023 plus the
deletion rollback below), so a default install renders neither label. Model history
(`/model/{type}/{id}`, AT-027) registers unconditionally like the list and renders
in both themes, and user-activity has no route yet (§22.2). Asserted by
`AuditDashboardRoutesTest`/`ModelHistoryTest` and by the
"no inert control" assertions in `TailwindDashboardTest`/`BootstrapDashboardTest`.

**Restore and rollback controls (owner decision 2026-12-12, "Undo = revert to
previous values"; ADR-0004 addendum item 6, ADR-0002 §4).** While `restore.enabled`
is on, the detail page of both themes renders the restore panel
(`partials/restore-form.blade.php`, anchored `#at-restore`) in one of two shapes:

- an `updated` entry **undoes** the change it captured: it reverts each restorable
  field back to the value held in the entry's `old_values` (the pre-change state),
  with the AT-036 per-field opt-out checkboxes. It is offered only while the record
  still holds the post-change baseline captured in `new_values` — if it changed
  again since, the pre-image conflict check refuses the undo and nothing is
  overwritten;
- a `deleted` entry of a **soft-deleting** subject offers an *un-delete*: it clears
  the trash timestamp, rewrites no captured field value, and records a new
  `restored` entry. A `created` entry and a hard-deleting subject are never offered
  anything.

Both shapes record a single new `restored` entry carrying the revert. Every
restorable field must be present on both sides of the entry (`old_values` and
`new_values`), survive the SEC-2 sensitive-field policy and the AT-036 include
narrowing, and not be a key, timestamp or un-captured column.

The list page adds one `Rollback` control per eligible row, in the desktop actions
cell and the mobile card alike. It is a **link** to `{show}#at-restore` — not a
second POST form and not a drawer trigger — so SEC-4/REST-5 keeps exactly one
confirm-phrase surface and the PERM-5 read-only guest floor stays untouched.
Eligibility is never restated in markup: the views call the write action's own
probe, `RestoreAuditVersion::rollbackableIds($rows)` (an `@internal` read helper —
one narrow query per distinct subject type, selecting only the columns the undo
needs), and only after `restore.enabled`, the registered route and
`AuditGate::permits('restore')` all pass. The probe offers a still-trashed
`deleted` row and, for an `updated` entry, only the row whose live values still
match the captured post-change baseline — it reuses the write path's own
`restorableFields()` and `undoBaselineMismatch()` predicates, so list and detail can
never disagree about what is rollback-able. A control is therefore never offered for
a rollback that would fail.

## 2. Connecting the dashboard to an existing admin

Four supported integration methods (§11.7):

**2.1 Menu link.** `Hashox\AuditTrail\menu()` (also `app(DashboardIntegration::class)->menuItem($user)`)
returns a readonly `MenuItem { label, url, permission, icon }` or **null** when the
entry must not render (package/dashboard disabled, `register_routes = false`, or the
configured view ability registered and denied):

```blade
@php($item = \Hashox\AuditTrail\menu())
@if ($item)
    <a href="{{ $item->url }}">{{ $item->label }}</a>
@endif
```

```php
// Filament/Backpack-style arrays
->add(FilamentNavigation::make($item->label)->url($item->url)->icon($item->icon))
```

The URL and permission name follow your `dashboard.path` / `permissions.view`
configuration (verified by `test_menu_helper_follows_custom_prefix_and_permission_name`).

**2.2 Mount the package routes inside your own group.** Set
`register_routes = false` and include the package route file where you choose, or
set `dashboard.path` to a sub-path of your admin (e.g. `admin/audit-trail`) plus
your own `dashboard.middleware`.

**2.3 Reuse the controller actions on host routes.** `AuditLogController` is
Public for this purpose:

```php
Route::get('admin/activity', [AuditLogController::class, 'index'])
    ->middleware(['web', 'auth', 'audit-trail.guest', 'audit-trail.authorize:view']);

Route::get('admin/activity/{audit}', [AuditLogController::class, 'show'])
    ->middleware(['web', 'auth', 'audit-trail.authorize:view_detail'])->whereNumber('audit');
```

The two middleware aliases are registered unconditionally, so host routes get the
same access semantics as package routes. If you mount actions without them, you
have removed the authorization layer yourself — that is a host decision, not a
package default.

**2.4 JSON shape.** `AuditLogController::json(AuditListRequest $request)` returns
the interim paginated payload (`data` rows via `Audit::rawJson()` + `meta`). It is
**not routed** in v1.0; §12.9's `api.*` keys stay inert until the API ticket (v1.2).

## 3. List, detail and diff pages

**List (DP-1).** Sticky toolbar (search + filters + sort + per-page), result count
line, desktop table and mobile card list of the same rows, event badge, actor,
model/record, changed-field chips, IP, date, row actions to detail/diff,
server-rendered pagination, and a server-driven empty state with a *clear all
filters* reset.

**Detail (DP-2).** Event summary, user information, request information, changed
values, metadata, and the raw JSON viewer — all from the sanitized display methods.

**Diff (DP-3).** Standalone page with the record context and the field-level table:
field name, change class (**Added / Removed / Modified**, with a text marker, never
color alone), old value, new value.

The Bootstrap theme additionally renders an offcanvas diff drawer from server-side
markup plus ~35 lines of inline vanilla JS; without JS the triggers are ordinary
links to the full diff page, so nothing is unreachable.

## 4. Filters, search, sort, pagination

Both themes render their controls from one definition,
`AuditLogQuery::schema()`, so the UI never re-encodes query logic. The public
parameter vocabulary (§23.2 "filters/search/pagination work"):

| Parameter | Values | Notes |
| --- | --- | --- |
| `search` | string | Matches `user_name`, `user_email`, `auditable_type`, `auditable_id`, `ip_address`, `url`, `event`; `LIKE` metacharacters are escaped and matched literally. |
| `date_from`, `date_to` | `YYYY-MM-DD` | Inclusive, day-bounded; malformed or inverted ranges are rejected, not ignored. |
| `user_id`, `model`, `ip`, `url`, `field`, `guard` | scalar / class name | Non-numeric ids and non-allowlisted model/class shapes are rejected before reaching SQL. |
| `events[]` | `created`, `updated`, `deleted` | From `AuditLogQuery::FILTER_KEYS`. |
| `source` | `web`, `console`, `queue`, `api` | UI vocabulary is aliased onto stored values. |
| `sort` | `newest`, `oldest`, `user`, `model`, `event` | Allowlist only; an unknown key is rejected and every ordering gets a deterministic `id` tiebreaker, so raw SQL fragments never reach the query. |
| `page`, `per_page` | integers | Default `dashboard.items_per_page` (25); `per_page` capped at 100; out-of-range pages are clamped. |

## 5. Themes

### 5.1 What ships

```
resources/views/tailwind/    layouts/app, layouts/wrapper, index, show, diff
resources/views/bootstrap/   layouts/app, layouts/wrapper, index, show, diff
resources/views/components/  diff.blade.php            (<x-audit-trail::diff>)
resources/dist/              audit-trail-base.css
```

`ui.theme` selects the namespace; `bootstrap` joined with AT-018, so both entries in
`AuditLogController::THEMES = ['tailwind','bootstrap']` resolve. A theme without
views falls back to Tailwind rather than blanking the page (ADR-0004 §1 rule 5).

### 5.2 `auto` resolution (unchanged from UI-001 §2.2)

Explicit value → `ui.custom_view_namespace` set → published views exist →
project markers (`tailwind.config.*` / `tailwindcss` in `package.json`;
`bootstrap` dependency or SCSS import) → Tailwind fallback. Both themes need **no**
framework CSS or JS to be loaded: `audit-trail-base.css` is mandatory and
sufficient, and no CDN link is ever emitted (`TailwindDashboardTest::test_no_cdn_or_host_build_dependency_is_emitted`,
`BootstrapDashboardTest::test_no_cdn_or_framework_js_dependency`).

### 5.3 Layout modes

- **Standalone** (`ui.layout = null`, default): the package owns the whole
  document, including `<html lang>`, `viewport`, a `noindex, nofollow` robot meta
  (audit rows must not reach crawlers) and the pre-paint dark-mode snippet.
- **Embedded** (`ui.layout = 'your.view'`): your layout renders; the package emits
  only inside its wrapper and never stamps your `<html>` or your head. In the
  Bootstrap theme the dark-mode marker goes on the wrapper div in this mode.
- **Wrapper contract (both themes, both modes):**
  `<div class="audit-trail-root" data-at-theme="…" data-at-dark="…">` — the stable
  styling hook; CSS is scoped under it and never leaks to your app.

### 5.4 Dark mode

`ui.dark_mode` = `auto` | `on` | `off`. `auto` follows
`prefers-color-scheme` live and offers a toggle pinned to
`localStorage['audit-trail:dark-mode']` (namespaced — not the prototype's global
`audit-dark` key). `off` renders no toggle and writes nothing. Application happens
inside the wrapper via `data-at-dark` (+ a `dark` class companion for Tailwind
variants); in standalone mode the package also owns the root element it stamps.

## 6. Customizing the UI

```bash
php artisan audit-trail:publish --tag=views                 # both themes + lang
php artisan audit-trail:publish --tag=views --theme=tailwind # one theme only (AT-030)
php artisan audit-trail:publish --tag=assets                 # self-serve the CSS (AT-030)
# equivalent: php artisan vendor:publish --tag=audit-trail-views
```

Copies the theme trees **and** `lang/en/messages.php` to
`resources/views/vendor/audit-trail/` + `lang/vendor/audit-trail/`. Your copy wins
over the package cascade automatically; existing files are never silently
overwritten (`--force` to replace). `--theme=tailwind|bootstrap` (AT-030, §22.2
"better theme publishing") narrows the views copy to one theme's subtree plus the
shared `components/` and `lang/` files, so a Bootstrap host never receives the
Tailwind tree. Alternatively set `ui.theme = 'custom'` with
`ui.custom_view_namespace` and implement the view names yourself — you may load no
package CSS at all. The full publishing, override-resolution and upgrade workflow
lives in `docs/theming-and-publishing.md`.

Style overrides: the `--at-*` custom-property tokens (ink `#31383E`, accent
`#FF9601` / hover `#E68700`, light surfaces `#FFFFFF`/`#F8F9FA`, dark surfaces
`#31383E`/`#3B434B`) are the stable contract; markup and class names are Internal
per ADR-0002 §6 and may change in a minor.

**Assets (AT-030).** Four publish groups now exist
(`audit-trail-config`, `audit-trail-migrations`, `audit-trail-views`,
`audit-trail-assets`). The `audit-trail-assets` group that UI-001 §4.1/§8.1 named
is **registered**: `--tag=assets` copies `resources/dist/*` to
`public/vendor/audit-trail/`. With `ui.assets = auto|package` the CSS is streamed
by the `audit-trail.asset` route (works out of the box); with `ui.assets =
published` — or `auto` once the copy exists — the layout points at
`public/vendor/audit-trail/<file>.css`, which the tag now places there for you.
Only the theme-agnostic `audit-trail-base.css` ships in `resources/dist` (§8), so
the assets tag is not theme-selective.

## 7. Accessibility, responsiveness and localization (as evidenced)

- **Responsive:** base CSS carries `max-width: 767px` and `min-width: 768px`
  breakpoints plus `prefers-reduced-motion`; both themes render a table *and* a
  card list from the same rows (`test_list_renders_mobile_cards_with_bootstrap_card_classes`,
  Tailwind equivalent).
- **Accessibility:** native `<label>`-associated controls, landmark labels
  (`filters`, `pagination`, `diff_for`), text alternatives for icon-only links
  (`previous_page`, `next_page`, `page_number`, `toggle_theme`, `close`), focus
  styling in the base CSS, a keyboard-reachable control set and change class
  conveyed by text marker, not color only. Asserted by
  `test_every_control_is_native_labelled_and_keyboard_reachable` in both theme suites and
  `AuditPresenterTest::test_base_css_ships_brand_tokens_focus_styling_and_stays_scoped`.
- **Localization:** every visible string comes from
  `audit-trail::messages.*` — themes contain no hardcoded English; the §10.10
  required set is asserted key-by-key
  (`AuditPresenterTest::test_every_required_spec_string_is_translatable`), the
  document `lang` attribute follows the app locale, and dates follow
  `default_timezone` / `date_format`.
- **Safety:** HTML/script payloads are escaped in every sink (list cell, detail,
  diff, raw JSON, validation feedback); hidden and excluded names never reach a
  page (`test_html_payloads_are_escaped_in_every_sink`,
  `test_hidden_and_excluded_values_never_reach_a_page`, both themes). See `docs/security.md` §6.

## 8. Deviations from UI-001 / ADR-0004 as shipped in v1.0

Recorded so nobody reads the planning doc as an inventory. Each is a bounded
follow-up, not a defect in the shipped code:

| UI-001 / ADR-0004 statement | v1.0 reality |
| --- | --- |
| `vendor:publish --tag=audit-trail-assets` | **Registered by AT-030 (v1.1)** — copies `resources/dist/*` to `public/vendor/audit-trail/`; four groups now (§6). |
| Component list `toolbar`, `index`, `detail`, `event-badge`, `value-cell`, `menu-item` | Only `<x-audit-trail::diff>` ships; pages are rendered by the theme views. Hosts must not depend on the other names. |
| Files `audit-trail-tailwind.css`, `audit-trail-bootstrap.css`, `audit-trail.js`, `icons.svg`, `audit-trail-tailwind-preset.cjs` | Not present in `resources/dist`; only `audit-trail-base.css` ships and the layouts load exactly that one file. |
| "the package is not scaffolded yet" scope note, date 2026-11-24 | Superseded: the package is implemented and green; the note is stale wording, not a v1.0 limitation. |
