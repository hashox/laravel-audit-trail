# Theming Guide — hashox/laravel-audit-trail

- **Doc ID:** UI-001
- **Status:** Proposed (with ADR-0004)
- **Date:** 2026-11-24
- **Ticket:** AT-004
- **Audience:** package consumers (host-app developers) and dashboard-implementation
  tickets. Normative decisions live in `docs/adr/0004-theme-and-layout-strategy.md`
  (cited as ADR-0004 §n); this document turns them into usage contracts and examples.
  Nothing here adds a requirement beyond ADR-0004.
- **Scope note:** the package is not scaffolded yet; file names/keys below are the
  frozen planned surface. `ui/` prototype HTML files remain read-only references —
  see §10 for what must *not* be copied from them.

## 1. Quick start (Tailwind or Bootstrap host, zero asset setup)

1. `composer require hashox/laravel-audit-trail`
2. Leave `ui.theme = 'auto'` — auto-detection picks your framework (§2.2) — or set
   `tailwind` / `bootstrap` explicitly.
3. Done. The dashboard loads its own compiled CSS/JS from the package (§4); you did
   not install, configure, or expose a frontend build for it, and the package loaded
   no framework code into your app.

Standalone page is the default (`ui.layout = null`). To embed, see §3.2.

## 2. Theme configuration

### 2.1 Keys (config `audit-trail.php`, `ui.*` block — verbatim §12.6 names + one addition)

| Key | Values | Default | Effect |
| --- | --- | --- | --- |
| `ui.theme` | `auto` \| `tailwind` \| `bootstrap` \| `custom` | `auto` | which view-namespace cascade renders (§2.2) |
| `ui.layout` | `null` \| view name | `null` | `null` = standalone page; view name = embed via that layout (§3.2) |
| `ui.dark_mode` | `auto` \| `on` \| `off` | `auto` | §6 |
| `ui.publish_views` | bool | `false` | informational flag used by the publish wizard docs; publishing is done via the `audit-trail-views` tag (ADR-0002 §1) |
| `ui.custom_view_namespace` | `string` \| `null` | `null` | registered namespace for custom Blade views (§2.2 rule 2, §8) |
| `ui.assets` | `auto` \| `package` \| `published` | `auto` | asset source resolution (§4.1; ADR-0004 §9 — the only added key) |

An invalid `ui.theme` value throws `ConfigurationException` at boot — it never
silently falls back (only `auto` resolves with fallbacks).

### 2.2 How `auto` resolves (ADR-0004 §1)

First match wins, evaluated at boot, cached per process:

1. **Explicit choice** — any value other than `auto` ends resolution. Your install
   decision *is* the config value.
2. **`ui.custom_view_namespace` set** → `custom`.
3. **Published package views exist** (`resources/views/vendor/audit-trail/`) →
   `custom`, based on the theme you published.
4. **Project markers:** Tailwind iff a `tailwind.config.*` + `@tailwind` CSS input
   (or a `tailwindcss` entry in root `package.json`) is present; Bootstrap iff a
   `bootstrap` dependency in root `package.json` or a `bootstrap` SCSS import under
   `resources/` is present. Exactly one → that theme — *your project uses Tailwind,
   the audit UI uses Tailwind; same for Bootstrap* (§10.3 requirement).
5. **Fallback `tailwind`** — nothing matched or both matched (mixed host). This is
   the spec's prescribed safe default (§10.3), not a guess about your app.

Detection reads only file existence/config in your project root — it never parses
build output and never fails the boot when markers are unconventional; worst case
is the Tailwind fallback, always overridable by rule 1.

### 2.3 Component namespace across themes

`<x-audit-trail::*>` component names and props are identical in every theme
(ADR-0002 §4 item 5, contracts §5.2); switching themes never breaks usages.

## 3. Layout modes (ADR-0004 §2, §10.7)

### 3.1 Standalone (default)

The package serves a complete page at your configured route prefix (`/audit-trail`
by default, §11.2 configurable) with its own `<head>`: base CSS, optional theme
CSS, pre-paint dark-mode snippet (§6.4), vanilla JS, system-font typography (§10).
Nothing to wire; this mode suits tools/apps without an admin shell.

### 3.2 Embedded in your admin layout

Set `ui.layout` to a Blade view you own or publish. Two supported shapes:

```blade
{{-- resources/views/vendor/audit-trail/layout.blade.php (publish first) --}}
@extends('layouts.admin')

@section('content')
    {{-- package page content renders here, wrapped in .audit-trail-root --}}
    @yield('audit-trail.content')
@endsection
```

or, if your layout yields a section by a custom name, package views emit into it via
that section. The package **never** inspects, modifies, or stamps your layout, your
`<html>` element, your global CSS variables, or your document head in this mode; it
only renders inside its wrapper (§3.4). If your admin shell uses a component layout
(Filament-style), prefer §3.3 instead — v1.0 does not integrate Livewire/Filament
(ADR-0001 §5).

Sidebar links: use the menu helper data (`MenuItem {label, url, permission, icon}`,
contracts §5.3) or `<x-audit-trail::menu-item />`; renders only when the viewer
permission passes.

### 3.3 Component-only (custom dashboard)

Render pieces anywhere in your own views — no package layout, routes, or assets
required (base CSS optional if you style the components yourself):

```blade
<x-audit-trail::toolbar :events="$events" />   {{-- filter bar --}}
<x-audit-trail::index :audits="$audits" />     {{-- list + pagination --}}
<x-audit-trail::detail :audit="$audit" />      {{-- detail card + diff --}}
<x-audit-trail::diff old="..." new="..." />    {{-- field-level diff --}}
<x-audit-trail::event-badge event="updated" />
<x-audit-trail::value-cell :value="$v" :masked="$m" />
```

Backend data comes from the package controllers (§11.7 method 3) or the JSON API
when enabled (§12.9, default off).

### 3.4 The wrapper contract (all modes)

```html
<div class="audit-trail-root" data-at-theme="tailwind" data-at-dark="auto" id="audit-trail">…</div>
```

- Theme CSS scopes everything under `.audit-trail-root` — no global selectors, no
  host restyling, no host style bleed beyond ordinary framework cascade on shared
  element styles (mitigated by component classes; override recipe §8.3).
- `data-at-theme` / `data-at-dark` are the hooks for theme and dark mode (§6).

## 4. Assets (ADR-0004 §3)

### 4.1 Sources and delivery

| Source (`ui.assets`) | What happens |
| --- | --- |
| `package` (and the `auto` default when nothing is published) | CSS/JS served directly from the package — zero host setup |
| `published` | `vendor:publish --tag=audit-trail-assets` copies `resources/dist/*` to `public/vendor/audit-trail/`; you serve them through your own pipeline (versioning, CDN, SRI) |
| `auto` (default) | published copy wins if present, else package |

Never: CDN links, framework CSS/JS dependencies, host bundler requirements. The
package ships **compiled** static files; there is no JS build step in host or CI
(ADR-0001 §3). `audit-trail.js` (~4 KB vanilla) is progressive enhancement only —
every page functionally works without it (filters are plain form controls; detail is a
page). Since the owner decision of 2026-12-12 the filter form is a `POST` to
`audit-trail.filters` that redirects back to the clean list URL rather than a `GET` that
puts the filters in the address bar — see ADR-0004 addendum item 5. The no-JS path is
the POST form plus its Apply submit button.

### 4.2 Files

| File | Requires framework? | Purpose |
| --- | --- | --- |
| `audit-trail-base.css` | **no** | tokens (`--at-*`) + all component styles; mandatory & sufficient |
| `audit-trail-tailwind.css` | no (refines when Tailwind present) | utility-consistent polish for Tailwind hosts |
| `audit-trail-bootstrap.css` | no (Bootstrap 5.3+ vocabulary) | same for Bootstrap hosts; maps tokens onto `--bs-*` **within package scope only** |
| `audit-trail.js` | no | drawer, dropdown positioning, dark toggle (§6) |
| `icons.svg` | no | inline SVG sprite (§10) |
| `audit-trail-tailwind-preset.cjs` | opt-in | exports brand colors for your own Tailwind build (§5.1) — not required for rendering |

## 5. Framework-specific notes

### 5.1 Tailwind hosts

- Default: do nothing; base CSS renders.
- If you publish package views and switch markup to **your** utility classes, add to
  your Tailwind content config:
  `'./resources/views/vendor/audit-trail/**/*.blade.php'` (published views are yours,
  so they live in your purge path already — this line matters only if you keep
  referencing package `resources/views` directly).
- Optional preset (`audit-trail-tailwind-preset.cjs`) provides the exact tokens:
  `ink:#31383E`, `accent:#FF9601`/`accent.hover:#E68700`,
  `night:#31383E / elev:#3B434B / line:#4A535B / hover:#394046`, `darkMode:'class'`.
- **Risk reminder (ADR-0004 §3):** a host pipeline that purges *package* classes
  breaks nothing in the default setup, because base CSS is a static file outside any
  purge input.

### 5.2 Bootstrap hosts

- 5.3+ assumed for dark-mode token mapping (`data-bs-theme` semantics mirrored on
  our own `data-at-dark`); 5.0–5.2 renders via base CSS, best-effort.
- Your `bootstrap.bundle.js` stays the only framework JS — the package loads none.

### 5.3 Mixed hosts (both frameworks)

Auto resolves to Tailwind (§2.2 rule 5); base CSS guarantees correct rendering even
if neither framework loads. Choose explicitly with `ui.theme` if you disagree.

## 6. Dark mode (ADR-0004 §7)

### 6.1 Modes

| `ui.dark_mode` | Behavior |
| --- | --- |
| `off` | Light only; no toggle rendered; nothing read/written to storage |
| `on` | Dark, always (package region), regardless of OS |
| `auto` | OS `prefers-color-scheme` live; a toggle button pins light/dark per browser |

### 6.2 Toggle state

Pinned choice persists to `localStorage['audit-trail:dark-mode'] = 'light'|'dark'`
(namespaced key — *not* the prototype's global `'audit-dark'`) and syncs across tabs
via the `storage` event. Clearing it returns to OS-following. The key is owned by
the package; your app's own theme switch should keep its own key. If you want one
switch for both, listen to the toggle (`data-at-*` attributes are stable hooks) —
recipe in §8.4; v1.0 provides no built-in host-sync config key (ADR-0004 §9).

### 6.3 Scope rule

Dark mode is applied **inside `.audit-trail-root`** via `data-at-dark` (and a `dark`
class companion for Tailwind class-variant markup). In embedded/component modes the
package never stamps your `<html>` — your dark mode (or light mode) keeps the rest of
the page; in standalone mode the pre-paint snippet (§6.4) stamps the root element it
owns.

### 6.4 Flash behavior

Standalone: an ~5-line inline snippet in `<head>` applies the stored/OS state before
first paint — no flash. Embedded: styles apply when the package region renders; a
one-frame flash *inside that region* is the accepted trade-off (ADR-0004 §9). If it
matters to you, load `audit-trail-base.css` + a tiny inline script in your own head
setting a cookie or class the wrapper reads — documented options, not requirements.

## 7. Palette and contrast rules (normative, ADR-0004 §6–§7)

Tokens: light surfaces `#FFFFFF`/`#F8F9FA`, dark surfaces `#31383E`/`#3B434B`
(lines `#4A535B`, hover `#394046`); brand accent `#FF9601` (hover `#E68700`); ink
`#31383E`. Event semantics: created green, updated sky, deleted red, restored
orange-tint — same mapping in every theme.

Rules that theme CSS review enforces (ratios measured per ADR-0004 §7):

- `#FF9601` is **not** used for normal-size text on white (2.18:1). Small accent
  text uses `--at-accent-ink` (`#9A5B00` light / `#FFB866` dark, ≥ 5.4:1). Raw
  accent as text appears only at ≥ 18.66 px / bold ≥ 14 px, or on dark surfaces.
- Accent-filled buttons carry **ink** labels (5.45:1) — not white (2.18:1).
- Focus rings, icons, borders in accent meet the 3:1 non-text threshold on both
  surfaces.
- Dark mode never redefines the brand hues; it swaps surface/text token values only.

## 8. Custom themes (ADR-0004 §1 rule 2/3, §4.3, §10.6)

### 8.1 Publish and override

```bash
php artisan vendor:publish --tag=audit-trail-views   # Blade views + layout stub
php artisan vendor:publish --tag=audit-trail-assets  # optional, for self-serving CSS/JS
```

Edit anything under `resources/views/vendor/audit-trail/`; your copy wins over the
package cascade (§2.2 rule 3). `ui.publish_views` documents that you've taken
ownership. Upgrade safety: view *markup/classes* are Internal (ADR-0002 §6) — a
minor can restyle; the component names/props, wrapper attributes (§3.4), `--at-*`
token names, and route/controller surfaces are the stable contract you may rely on.

### 8.2 Custom namespace without publishing

Set `ui.theme = 'custom'` + `ui.custom_view_namespace = 'my-audit-ui'`; implement the
view names the docs enumerate (index/detail/toolbar/layout + the §3.3 components you
use). You may load **no** package CSS at all — your CSS, your layout, your icons.

### 8.3 Overriding style bleed (either direction)

Package selectors are scoped to `.audit-trail-root`, so your global element styles
may still cascade onto bare `<table>`/`<a>` inside it. Reset recipe for hostile hosts:

```css
.audit-trail-root table { /* your resets here */ }
```

and the reverse: package never emits unscoped selectors, so it cannot restyle you.

### 8.4 Syncing with a host dark-mode switch

React to your own switch by setting the wrapper attribute — the package CSS honors
`[data-at-dark="on"]` and JS observes it:

```js
hostThemeObserver.subscribe(v =>
  document.querySelector('.audit-trail-root')
          ?.setAttribute('data-at-dark', v === 'dark' ? 'on' : 'off'));
```

## 9. Localization (§10.10)

All UI strings are `lang/` keys under the `audit-trail::messages.*` namespace,
publishable with the views tag; themes contain **no** hardcoded English. Required
keys (the 15 strings §10.10 enumerates, plus drawer/aria labels):

`Audit Log`, `User`, `Action`, `Model`, `Record`, `Old Value`, `New Value`,
`IP Address`, `Date`, `Export`, `Restore`, `No records found`, `Guest`, `System`,
`Unknown` → keys `audit-trail::messages.audit_log`, `.user`, `.action`, `.model`,
`.record`, `.old_value`, `.new_value`, `.ip_address`, `.date`, `.export`, `.restore`,
`.no_records`, `.guest`, `.system`, `.unknown`.

Formatting respects `audit-trail.date_format` / `default_timezone` (§12.1) — theme
independent. `Restore` label renders only where the feature gate allows it (v1.1
feature, §10 caveat below).

## 10. Prototype caveats — read-only references (ADR-0004 §8)

`ui/ui-tailwind.html` and `ui/ui-boostrap.html` guided layout, palette, responsive
behavior, and accessibility intent. They are **not** specs for behavior:

- sample records/actors/IPs in both files are demo filler — never acceptance
  evidence, fixtures, or schema input;
- Export/toggle/restore/drawer/sort buttons there are inert — real behavior follows
  contracts & gates (export §12.8; restore is **v1.1** per §22.2, absent from the
  v1.0 MVP list §22.1);
- their CDN links (Tailwind Play, Alpine, Bootstrap bundle, FontAwesome, Google
  Fonts Inter) and global `localStorage('audit-dark')` root toggling are prototyping
  conveniences the package must not copy (§4, §6.2);
- icons ship as inline SVG (sprite or inlined); typography is a system stack that
  prefers `Inter` only if the host already loads it; `icon` props/slots on
  components allow host icon-set substitution;
- what we *did* adopt: two-column sticky-toolbar + list layout, 1400 px container,
  card list below `md`, badge/row/column anatomy, the §7 token values, dark tone set,
  pre-paint-no-flash intent (scoped per §6.3).

Implementation tickets (dashboard views, components) close the loop: any visual
claim must be backed by a render test of the *package* views at mobile/desktop
widths in both light/dark — a prototype screenshot never counts.
