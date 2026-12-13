# Theming & Publishing Guide — hashox/laravel-audit-trail

- **Doc ID:** DOC-006
- **Status:** Accepted
- **Date:** 2026-11-29
- **Ticket:** AT-030 (Release v1.1, Priority P1) — §22.2 "better theme publishing"
- **Source requirements:** src.txt DX-3 (publish views), §10.6 (custom theme),
  §12.6 (`ui.*` keys), §22.2 (v1.1 scope)
- **Relationship to other docs:** `docs/adr/0004-theme-and-layout-strategy.md`
  (ADR-0004) is normative for theme/layout/asset/dark-mode strategy;
  `docs/ui/theming.md` (UI-001) is the pre-implementation theming reference;
  `docs/dashboard-and-theming.md` (DOC-003) is the as-shipped dashboard guide.
  **This document is the authoritative publishing, override-resolution and
  upgrade/republish workflow.** Where UI-001 §4.1/§8.1 described the
  `audit-trail-assets` tag as planned, AT-030 ships it; DOC-003 §6/§8 record the
  same supersession.

Nothing here adds a requirement beyond ADR-0004; it turns the frozen decisions
into commands and guarantees you can rely on.

---

## 1. The four publish groups

`audit-trail:publish` is a bounded wrapper over `vendor:publish` that **never
silently overwrites** (PC-001 §5.4). Short aliases and full group names are both
accepted, in any combination:

| Short tag | Full group | Source → destination |
| --- | --- | --- |
| `config` | `audit-trail-config` | `config/audit-trail.php` → `config/audit-trail.php` |
| `migrations` | `audit-trail-migrations` | `database/migrations/*` → `database/migrations/` |
| `views` | `audit-trail-views` | `resources/views/**` → `resources/views/vendor/audit-trail/` **and** `lang/**` → `lang/vendor/audit-trail/` |
| `assets` | `audit-trail-assets` | `resources/dist/*` → `public/vendor/audit-trail/` |

```bash
php artisan audit-trail:publish --tag=views          # both themes + lang
php artisan audit-trail:publish --tag=assets         # self-serve the CSS
php artisan audit-trail:publish --all                # every group
php artisan vendor:publish --tag=audit-trail-assets  # framework equivalent
```

Options:

- `--theme=tailwind|bootstrap` — publish **only** that theme's view subtree
  (§2). Views group only; an unknown value aborts with the valid list.
- `--force` — overwrite existing destination files (§5). Without it, every
  existing file is reported `SKIPPED` and left untouched.
- `--all` — every group. `--theme` still narrows the views group.

---

## 2. Theme-selective view publishing (AC1)

The package ships two complete themes plus theme-agnostic shared files:

```
resources/views/
  tailwind/   layouts/{app,wrapper}, index, show, diff, model-history,
              timeline, user-activity, partials/restore-form
  bootstrap/  (same set)
  components/ diff.blade.php, export-form.blade.php   ← shared, theme-agnostic
lang/en/messages.php                                   ← shared, theme-agnostic
```

`--theme=<name>` keeps the selected theme's subtree **and** the shared
`components/` + `lang/` files, and drops the other theme:

```bash
php artisan audit-trail:publish --tag=views --theme=bootstrap
# → resources/views/vendor/audit-trail/bootstrap/**      (published)
# → resources/views/vendor/audit-trail/components/**      (published, shared)
# → lang/vendor/audit-trail/en/messages.php               (published, shared)
#   resources/views/vendor/audit-trail/tailwind/**        NOT created
```

Omitting `--theme` publishes **both** theme trees — identical to
`vendor:publish --tag=audit-trail-views`. Selecting a theme is purely a
convenience to keep your tree free of markup you will never render; it does not
change which theme the dashboard uses (that is `ui.theme`, §3).

**Assets are theme-agnostic.** Only `audit-trail-base.css` ships in
`resources/dist` (DOC-003 §8); it fully styles both themes' `.at-*` component
classes, so `--theme` never filters the `assets` group and there is no per-theme
stylesheet to publish.

---

## 3. Override resolution — how each customization is picked up (AC2)

Every override below is resolved by the package at render time; you never edit
package core (`vendor/hashox/laravel-audit-trail/**`).

### 3.1 Published Blade views (namespace override)

`loadViewsFrom()` registers the published directory
`resources/views/vendor/audit-trail/` **ahead of** the package
`resources/views/`, so a published file wins automatically for the
`audit-trail::` namespace:

```
audit-trail::tailwind.index
  → resources/views/vendor/audit-trail/tailwind/index.blade.php  (your copy, if published)
  → vendor/…/resources/views/tailwind/index.blade.php            (package fallback)
```

Publish, edit your copy, done — no config change. The published directory must
exist **before the application boots** for the framework to register the hint
(the normal case: you publish once, then deploy).

### 3.2 Custom view namespace (`ui.theme = custom`)

Set both keys in `config/audit-trail.php`:

```php
'ui' => [
    'theme' => 'custom',
    'custom_view_namespace' => 'my-audit-ui',
],
```

The dashboard then renders `my-audit-ui::index`, `my-audit-ui::show`,
`my-audit-ui::diff` (and `my-audit-ui::model-history`, `my-audit-ui::timeline`,
`my-audit-ui::user-activity`)
from a namespace **you** register in your own service provider. A custom
namespace that ships only some of those views keeps working: each missing view
soft-falls-back to the shipped Tailwind one (ADR-0004 §1 rule 5), so adding
`timeline` (AT-034) to an existing custom theme is optional, not required:

```php
// app/Providers/AppServiceProvider.php
$this->app['view']->addNamespace('my-audit-ui', resource_path('views/audit'));
```

You may load **no** package CSS at all — your views, your layout, your icons.
Fail-soft: if `my-audit-ui::index` does not resolve, the page degrades to the
shipped Tailwind theme rather than throwing (ADR-0004 §1 rule 5), so a
half-finished custom namespace never blanks the dashboard.

### 3.3 Layout override (embedded mode)

`ui.layout` names a Blade view you own; the package renders its region inside it
and never stamps your `<html>` or `<head>` (ADR-0004 §2, DOC-003 §5.3):

```php
'ui' => ['layout' => 'layouts.admin'],   // null = standalone full page
```

Your layout yields the package region:

```blade
{{-- resources/views/layouts/admin.blade.php --}}
<main>@yield('audit-trail.content')</main>
```

An unresolvable `ui.layout` degrades to standalone rather than breaking the page.

### 3.4 Component override

`<x-audit-trail::diff>` (and `<x-audit-trail::export-form>`) resolve from the
`audit-trail::` namespace like any view, so publishing `components/` and editing
your copy overrides them. Component **names and props are the stable contract**
across themes and upgrades (ADR-0002 §4 item 5); their internal markup is not.

### 3.5 CSS / token override

Two supported levels:

1. **Token override without publishing (recommended).** The `--at-*` custom
   properties are the stable styling contract. Redefine them on the wrapper in
   your own stylesheet — no package file is touched:

   ```css
   .audit-trail-root { --at-accent: #2563EB; --at-ink: #0F172A; }
   ```

2. **Self-served stylesheet.** Publish the assets and point config at them:

   ```bash
   php artisan audit-trail:publish --tag=assets   # → public/vendor/audit-trail/audit-trail-base.css
   ```
   ```php
   'ui' => ['assets' => 'published'],   // or 'auto' — published copy wins when present
   ```

   With `published` (or `auto` once the file exists) the layout links
   `asset('vendor/audit-trail/audit-trail-base.css')`; with `package`/`auto` and
   no published copy it streams the file through the package `audit-trail.asset`
   route. Edit the published CSS to change tokens; it is now your file (§5).

Package selectors are scoped under `.audit-trail-root`, so your global styles may
still cascade onto bare elements inside it; UI-001 §8.3 gives the reset recipe.
The package never emits unscoped selectors, so it cannot restyle your app.

---

## 4. Published overrides render real data (AC4)

A published or custom-namespaced view receives exactly the same server data as
the package view — the override changes markup, never the pipeline:

- **List** (`index`): validated filters/search/sort/pagination through the
  `AuditLogQuery` seam plus `AuditLogQuery::schema()` for the control vocabulary.
- **Detail** (`show`): the sanitized `Audit` record (`rawJson()` / display
  methods); hidden and SEC-2-excluded fields never reach the page.
- **Diff** (`diff`): per-field old/new pairs restricted to visible changed
  fields, via the shared `<x-audit-trail::diff>` component.

Because authorization, masking and exclusion all happen **before** the view
renders, an override cannot accidentally expose data the package withholds. Keep
using `{{ }}` escaping and the `AuditPresenter` helpers in your overrides to
preserve the SEC-7 guarantees.

---

## 5. Upgrade & republish — preserving host customizations (AC3, AC5)

### 5.1 The no-silent-overwrite guarantee

Republishing **without `--force`** never replaces an existing file. Each collision
is reported `SKIPPED` and your customization survives:

```bash
php artisan audit-trail:publish --tag=views --theme=tailwind
# File [resources/views/vendor/audit-trail/tailwind/index.blade.php] already exists  SKIPPED
# No files were published (nothing new or --force not given).
```

This is the safe upgrade path: after `composer update`, re-run the publish
command and only genuinely **new** package files land; everything you edited is
left alone.

### 5.2 When you do use `--force`

`--force` overwrites existing destination files. Use it only to reset a file you
want back to the package default — it will discard your edits in that file. There
is no merge. Recommended workflow for taking a package view update while keeping
your changes:

1. `composer update hashox/laravel-audit-trail`.
2. Republish **without** `--force` into a scratch consumer (or a temp Laravel
   app) to obtain the new package defaults.
3. Diff the scratch copy against your customized files; port the changes you
   want by hand.
4. Never blanket-`--force` a tree you have customized.

### 5.3 What is stable across a minor upgrade

Rely on these; they will not break in a minor release:

- `<x-audit-trail::*>` component **names and props**
- the wrapper contract `div.audit-trail-root[data-at-theme][data-at-dark]`
- the `--at-*` CSS **token names**
- the route names (`audit-trail.index|filters|show|diff|export|model-history|
  user-activity|asset`) and the Public controller/action surface
- the `audit-trail::messages.*` translation keys
- the publish group/tag names and the `--theme`/`--force`/`--all` options

Treat as Internal (may change in a minor, ADR-0002 §6): theme view **markup and
class names**, the base CSS internals, and controller/Support class internals.
If you published views, a minor may restyle the package copy — your published
copy keeps rendering, but re-check the diff (§5.2) if you want the new markup.

### 5.4 Quick reference

| Goal | Command / config |
| --- | --- |
| Publish one theme's views | `audit-trail:publish --tag=views --theme=bootstrap` |
| Publish assets to self-serve CSS | `audit-trail:publish --tag=assets` + `ui.assets = 'published'` |
| Override a single view | publish `views`, edit `resources/views/vendor/audit-trail/<theme>/<view>.blade.php` |
| Fully custom UI | `ui.theme = 'custom'` + `ui.custom_view_namespace` |
| Embed in admin layout | `ui.layout = 'layouts.admin'` |
| Re-theme colors | redefine `--at-*` on `.audit-trail-root` in your CSS |
| Safe upgrade | `composer update`, then republish **without** `--force` |

---

## 6. Acceptance-criteria map (AT-030)

| AC | Where satisfied |
| --- | --- |
| 1 — publish Tailwind or Bootstrap views + relevant assets | §1, §2 (`--theme`, `--tag=assets`) |
| 2 — custom namespace, layout, component, CSS overrides resolve | §3.1–§3.5 |
| 3 — no overwrite without explicit force | §5.1 (SKIPPED unless `--force`) |
| 4 — published overrides render real list/detail/diff data | §4 |
| 5 — upgrade/republish preserves host customizations | §5.1–§5.3 |

Automated evidence: `tests/Feature/EnhancedPublishingTest.php`.
