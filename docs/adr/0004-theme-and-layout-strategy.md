# ADR 0004 — Theme, Layout, Asset, and Dark-Mode Strategy

- **ID:** ADR-0004
- **Status:** Proposed
- **Date:** 2026-11-24
- **Ticket:** AT-004 (Release v1.0, Priority P0)
- **Prerequisites:** AT-001 / ADR-0001 (Accepted — COMP-4 Blade + Tailwind/Bootstrap
  themes, "no JS build tooling in CI" constraint, §5 embed-in-existing-layout note);
  AT-002 / ADR-0002 (Accepted — `audit-trail-views` publish tag, `<x-audit-trail::*>`
  component namespace, nested config-key convention, public/Internal surface rules —
  view *markup/classes* are Internal per its §6)
- **Source requirements:** src.txt §10.1–§10.10 (UI themes, layouts, responsiveness,
  accessibility, localization), §12.6 (pre-named `ui.*` config keys), §11.7 (layout
  integration surfaces), §22.1 (v1.0 MVP scope); read-only visual references
  `ui/ui-tailwind.html`, `ui/ui-boostrap.html`, `ui/logo.png`, `ui/logo-dark.png`
- **Companion document:** `docs/ui/theming.md` (authoritative theming reference)
- **Blocks:** dashboard view implementation, Blade component implementation,
  asset/dist scaffolding, `config/audit-trail.php` `ui.*` block
- **Amends (follow-up edit, outside this ticket's file list):**
  `docs/api/public-contracts.md` §5.2 references `audit-trail.theme`; canonical key
  is `ui.theme` (§12.6) — recorded in §9 below, same class of drift as ADR-0003 §8.

## Context

§10 requires four theme modes (`auto` / `tailwind` / `bootstrap` / `custom`, §10.1–
§10.2), three layout integration modes (§10.7), framework-specific theme contents
(§10.4–§10.5), publish-and-override custom theming (§10.6), responsiveness (§10.8),
accessibility floor (§10.9), and a translatable string list (§10.10). §12.6
pre-names the config keys: `ui.theme` (default `auto`), `ui.layout` (string|null),
`ui.dark_mode` (`auto|on|off`, default `auto`), `ui.publish_views` (bool, default
false), `ui.custom_view_namespace` (string|null). §22.1 puts both concrete themes in
the v1.0 MVP; "better theme publishing" is explicitly deferred to v1.1.

§10.3 itself concedes that "Laravel server-side cannot always detect frontend CSS
automatically" and prescribes the safe method: default to Tailwind, allow explicit
config, allow published view override — while honoring the user-facing requirement
that a Tailwind project gets Tailwind and a Bootstrap project gets Bootstrap.

The prototype files fix the visual language (all values below verified against
them, §8): palette `#FF9601` accent / `#31383E` ink with dark-mode tones
`#3B434B`/`#4A535B`/`#394046`; they load **framework CDNs** (Tailwind Play CDN +
Alpine 3 in one, Bootstrap 5.3.3 CSS/JS bundle in the other), FontAwesome 6.4.0 and
Google Fonts Inter — all prototyping conveniences a shipped package must not copy
(§10.4/§10.5 say "Tailwind *utility classes*", not "the Tailwind CDN"). They also
persist dark mode under the global key `audit-dark` and toggle the document root —
both unsafe in embedded hosts. Measured contrast: `#FF9601` on white is **2.18:1**,
failing WCAG AA for normal text, so the palette needs a documented accessibility
strategy, not blind copying (§7).

Nothing is decided about *how* a theme renders assets, how the three layouts share
markup contracts, or how dark mode behaves inside someone else's admin shell. All
three must be fixed before the first dashboard view is written.

## Decision

### 1. Theme resolution — explicit selection and safe auto fallback (AC1)

`ui.theme ∈ {auto, tailwind, bootstrap, custom}` (§10.2, §12.6). The resolved theme
selects a view namespace cascade used for **all** pages and components:

```
Hashox\AuditTrail\views\<theme>::<view>     // shipped theme
  → overridden by consumer published view at
resources/views/vendor/audit-trail/<view>  // §10.6 publish-and-override
```

**Resolution cascade for `auto`** (first match wins; evaluated at boot, cached per
process; the first deterministic hit *is* the answer — §10.3's "respect the project's
framework" is honored by rules 1–3, not by guessing):

1. **Developer install choice** — the published config's `ui.theme` value *is* the
   choice; choosing `tailwind`/`bootstrap`/`custom` here ends resolution. (Detection
   runs only while the value remains the shipped default `auto`.)
2. **`ui.custom_view_namespace` non-null** → `custom` (§12.6, §10.3 basis 3 "selected
   view namespace").
3. **Published views present** (`resource_path('views/vendor/audit-trail')` exists)
   → `custom` with the base theme the developer published from; recorded in
   `ui.theme`-shaped config comment at publish time (v1.0 keeps it config-file-only,
   §12.6 `ui.publish_views` — no DB settings yet, ADR-0002 §3).
4. **Frontend marker detection** (§10.3 basis 5, bounded — pure `file_exists` checks,
   no dependency on the host's build state):
   - Tailwind iff the host has **both** a Tailwind config file (`tailwind.config.js`
     | `.ts` | `.mjs` at project root or in any first-level `*` dir) **and** a
     Tailwind input CSS (`resources/css/*.css` containing `@tailwind` or
     `@import 'tailwindcss'`), or a root `package.json` whose `dependencies` /
     `devDependencies` contain `tailwindcss`.
   - Bootstrap iff a root `package.json` lists `bootstrap` in dependencies, or a
     `resources/sass/app.scss` (or `resources/scss/`, `resources/css/`) containing an
     `@import .../bootstrap` / `bootstrap/scss` line exists.
   - **Exactly one match → that theme** (satisfies §10.3's "If project uses X, audit
     UI should use X").
5. **Safe fallback: `tailwind`** — when nothing matched *or both* matched (mixed host;
   §10.3 "default to Tailwind"). ADR-0001 §5 already designates Tailwind the default
   theme, and contracts §5.2 calls it "(default)".

`custom` requires `ui.custom_view_namespace` **or** published views; if neither is
present, resolution falls back to `tailwind` and boot emits a one-time log warning
(fail-soft, not fail-fast: a missing custom namespace breaks nothing, it just renders
Tailwind until fixed). An *explicit* invalid `ui.theme` value (e.g. `bulma`) throws
`Hashox\AuditTrail\Exceptions\ConfigurationException` at boot — the spec's value set is
closed and silent coercion would lie about what is rendering.

### 2. Layout modes (AC2)

§10.7's three modes are all first-class and share one content contract:

| Mode | Trigger | Behavior |
| --- | --- | --- |
| **standalone** | `ui.layout = null` (default) | Package renders a full `<!doctype html>` page: own `<head>` (base + theme CSS, pre-paint dark-mode snippet §7), brand header, footer. No host layout required. |
| **embedded** | `ui.layout` = string view name | Package content is injected into the **host's** layout. Two supported shapes, in priority order: (a) consumer-created stub `resources/views/vendor/audit-trail/layout.blade.php` containing `@extends('host.layout') @section('audit-trail.content', ...)`-style wiring, i.e. the package's `layout` view is itself publishable and overridable (ADR-0002 §4 item 5, §10.6 "custom layout"); (b) if `ui.layout` names a component-style view, it receives the package content via slot/`@yield` per its own contract. The package NEVER assumes Blade `@hasSection` introspection of the host layout. |
| **component-only** | no config — always available | `<x-audit-trail::*>` components (contracts §5.2) plus three composite anonymous components `<x-audit-trail::index />`, `<x-audit-trail::detail />`, `<x-audit-trail::toolbar />` render the dashboard pieces inside any host view, with no package layout at all (§11.7 method 4). |

**Layout contract (binding on all three modes):** every package-rendered region is
wrapped in a single root element:

```html
<div class="audit-trail-root" data-at-theme="tailwind|bootstrap|custom"
     data-at-dark="auto|on|off" id="audit-trail">…</div>
```

The wrapper carries the theme/scope hooks (§5–§7); page content between modes is
identical except for the head/document chrome that only standalone emits. Menu
integration (§11.8, ADR-0002 §4 item 6) is layout-independent.

### 3. Asset delivery (AC3; risk "host asset pipelines purge package styles", "framework scripts conflict")

**Decision: ship self-contained, framework-agnostic compiled assets; never assume or
require any host frontend toolchain; never emit CDN references.**

Planned package structure (scaffolding ticket creates it; paths frozen here):

```
resources/dist/
  audit-trail-base.css      // tokens + all component styles; ZERO framework deps
  audit-trail-tailwind.css  // additive refinement when host Tailwind classes present
  audit-trail-bootstrap.css // additive refinement when host Bootstrap CSS present
  audit-trail.js            // ~4 KB vanilla ES2017, progressive enhancement
  icons.svg                 // inline-able SVG sprite (§4)
audit-trail-tailwind-preset.cjs  // OPTIONAL host-side Tailwind preset (§4.2)
```

- **Delivery vehicle:** files ship inside the package and are served from it
  (Laravel-V-style `vendor-package` route or `__DIR__`-based publish); additionally
  the `vendor:publish --tag=audit-trail-assets` tag copies them to
  `public/vendor/audit-trail/` so hosts can version/CDN them through their own
  pipeline. Config `ui.assets = 'auto' | 'package' | 'published'` (new key, §9) picks
  the source; `auto` prefers published-if-present. Standalone pages emit
  `<link href="{asset('audit-trail-base.css')}">` through the resolved source, so
  Vite versioning/CDN rewriting works when the host publishes.
- **`audit-trail-base.css` is mandatory and sufficient.** It defines all `--at-*`
  custom properties (§6/§7) scoped under `.audit-trail-root` and styles the package's
  own component classes (§5). It imports nothing and requires neither Tailwind nor
  Bootstrap — this is what makes custom themes (§10.6 "custom CSS") and mixed hosts
  work, and what survives any host purge pipeline (there are no framework utility
  classes to purge in the package's own file; the risk applies to *host-built* CSS,
  mitigated in §4.1).
- **No framework JS is shipped or required:** no Alpine, no `bootstrap.bundle.js`. The
  package's own `audit-trail.js` is vanilla and only enhances (drawer open/close,
  filter dropdown positioning, dark toggle wiring per §7); every page works with JS
  disabled (filters are GET forms, detail is a page not a modal — the prototypes'
  drawer is "modal/drawer, *optional*" §10.4, realized as a full page in v1.0 with an
  enhancement-grade drawer later). A host that already loads Bootstrap's JS gets no
  second copy from us — nothing to conflict (§11.7 mixed-host risk). ADR-0001 §3's CI
  note "themes are static CSS frameworks, no JS build tooling in CI" holds: shipped
  CSS is compiled **in the package repo at release time** and committed to `dist/`.
- **No CDN `<script>`/`<link>` ever ships in package views.** Prototype CDNs,
  FontAwesome and Google Fonts links are prototype scaffolding (§8 caveats).

### 4. Per-framework integration stories

1. **Tailwind hosts.** Default path: host does nothing; base CSS renders correctly
   regardless of the host's Tailwind build (no shared classes, no purge exposure).
   *Opt-in integration:* a published view override that uses the host's own utility
   classes — documented requirement: the host must add
   `vendor/hashox/laravel-audit-trail/resources/views/**` to its Tailwind `content`
   (or rely only on base CSS). The optional
   `audit-trail-tailwind-preset.cjs` exports the §6 tokens as theme colors (`ink`,
   `accent`, `night` — same names the prototype uses) and `darkMode: 'class'` with
   `darkModeSelector: '.audit-trail-root, [data-at-dark="on"], .dark'`-compatible
   scoping guidance; using the preset is *not* required for correct rendering.
2. **Bootstrap hosts.** Base CSS needs no Bootstrap. `audit-trail-bootstrap.css`
   refines against Bootstrap 5.3+ conventions and consumes/provides
   `data-bs-theme`-compatible tokens *within the package scope* (it maps our `--at-*`
   values onto `--bs-*` only on `.audit-trail-root` subtrees; the package never
   rewrites global `--bs-*` and never restyles host chrome). Bootstrap ≥ 5.3 is the
   assumed class vocabulary (`table-responsive`, badges, `data-bs-theme`); 5.0–5.2
   hosts render acceptably (base CSS carries component look) but are documented
   best-effort — a bounded decision, since §10.5 names no version.
3. **Custom themes (§10.6).** `ui.theme=custom` + `ui.custom_view_namespace` (or
   published views): custom Blade views, custom components, custom CSS, custom
   layout — all four bullets satisfied via the §1 cascade + §2 layout modes + §3
   asset independence. Custom views are *not* required to load any package CSS.

### 5. Accessibility and responsiveness commitments (§10.8–§10.9)

- Layout: max-width container (1400px per prototypes), sticky filter toolbar,
  desktop table/grid rows, **mobile card list** (both prototypes ship a
  `md:hidden` / `d-md-none` card variant — we mirror it), `overflow-x` wrappers on
  wide data, toolbar controls wrapping under search on small screens.
- Semantic tables (`<table>` with `<caption class="sr-only">`, `<th scope>`),
  `<label>`s for every filter input, keyboard-operable native controls (details/
  summary dropdown fallback, real `<a>`/`<button>`s), visible `:focus-visible` ring
  (accent, 3:1+ non-text against both surfaces — §7 table), `aria-label` on
  icon-only buttons, decorative icons `aria-hidden="true"`, `prefers-reduced-motion`
  disables the 300 ms transitions, `color-scheme` set per §7.
- Contrast rules in §7 table are *normative* for theme CSS review.

### 6. Brand palette — normative tokens (AC4)

Both prototypes agree on these exact values (verified §8); the package encodes them
once as `--at-*` custom properties on `.audit-trail-root`:

| Token | Light | Dark | Source |
| --- | --- | --- | --- |
| `--at-accent` | `#FF9601` | `#FF9601` | prototypes `--brand` / `accent.DEFAULT` |
| `--at-accent-hover` | `#E68700` | `#E68700` | `--brand-hover` / `accent.hover` |
| `--at-accent-ink` (AA text accent on light, derived — §7) | `#9A5B00` | `#FFB866` | derived, not in prototypes |
| `--at-ink` / page+surface | `#FFFFFF` page, ink `#31383E` | page/surface `#31383E` | `--ink` / `night.DEFAULT` |
| `--at-surface-2` / elevated | `#F8F9FA` | `#3B434B` | `--surface-2` / `night.elev` |
| `--at-line` | `#E5E7EB` | `#4A535B` | `--line` / `night.line` |
| `--at-hover` | `rgba(49,56,62,.04)` | hover `#394046` | `--hover` / `night.hover` |
| `--at-text` | `#31383E` | `#F1F3F5` | `--txt` |
| `--at-muted` | `#6C757B` | `#ADB5BD` | `--muted` |
| semantic created/updated/deleted | `#198754` / `#0DCAF0`-family `#0AA2C0` / `#DC3545` | `#75B798` / `#6EDFF6` / `#EA868F` | prototype `--green/--sky/--red` both modes |

Event-badge mapping (created=green, updated=sky, deleted=red, restored=orange-tint
per prototypes) is part of the token contract so all themes stay consistent.

### 7. Dark mode (AC1/AC4; §10.4/§10.5 "optional", §12.6 `ui.dark_mode`)

Tri-state, default `auto`. Dark mode is **scoped, script-minimal, and host-safe**:

| `ui.dark_mode` | Behavior |
| --- | --- |
| `off` | Light only. No toggle button, no media query, no snippet, nothing persisted. |
| `on` | Dark always: wrapper carries `data-at-dark="on"`; theme CSS applies dark tokens under `[data-at-dark="on"]`; `color-scheme: dark` on the wrapper only. |
| `auto` (default) | Follows OS live via `@media (prefers-color-scheme: dark)` **inside the package scope**; the runtime toggle button (when rendered) lets the user pin `light`/`dark`, persisted to `localStorage['audit-trail:dark-mode']` (`'light'|'dark'`) which overrides the media query for that browser; a `storage` event syncs tabs. `prefers-color-scheme` is the no-JS floor. |

- **Mechanism:** dark tokens are *not* a second stylesheet: `[data-at-dark="on"]`
  attribute selectors and the media-query block redefine the same `--at-*` custom
  properties. Tailwind theme CSS uses class-variant dark utilities consistent with
  `darkMode: 'class'` (matching the prototype config) *plus* the attribute hook —
  the snippet below sets both `dark` class and `data-at-dark` on the wrapper.
  Bootstrap theme CSS relies on our tokens + `data-at-dark` (mirroring `data-bs-theme`
  semantics, §4.2).
- **Pre-paint snippet (standalone only):** a ~5-line inline `<script>` in the
  package `<head>` reads localStorage + `matchMedia` and stamps
  `data-at-dark`/`dark` on `document.documentElement` **before first paint** (no
  FOUC — the prototypes' intent, line "Apply saved theme BEFORE paint"). Embedded
  mode has **no pre-paint guarantee and accepts a one-frame flash inside the
  package region only** — the package must not stamp or observe the host's
  `<html>` (would fight the host's own dark-mode script; risk "framework scripts
  conflict"). This is a recorded trade-off, §9.
- **Storage key is namespaced** (`audit-trail:dark-mode`), deliberately NOT the
  prototypes' global `'audit-dark'` (§8). Hosts that already own a dark-mode
  preference can wire their own state by handling the toggle's data attribute —
  documented in `docs/ui/theming.md`; v1.0 ships no `ui.dark_mode.storage_key`
  override (bounded minimal surface; one follow-up line if demand appears).

**Contrast policy (normative, measured with the WCAG relative-luminance formula):**

| Usage | Value | Ratio | Decision |
| --- | --- | --- | --- |
| Body text `#31383E` on white / `#F1F3F5` on `#31383E` | AA/AAA | 11.89:1 / 10.69:1 | pass, keep |
| Muted `#6C757B` on white / `#ADB5BD` on `#31383E` | | 4.75:1 / 5.73:1 | AA normal-text pass |
| **Accent `#FF9601` as text on white** | | **2.18:1 — fails AA** | forbidden for normal text; allowed only ≥ 18.66 px / bold ≥ 14 px (passes AA large-text 3:1) and as borders/icons (≥ 3:1 UI-component threshold) |
| Light-mode accent *text/links* | `--at-accent-ink #9A5B00` on white | 5.43:1 | **derived token, normative** for small accent-colored text; prototype's raw `text-accent` small text is not adopted |
| White text on accent fills | | 2.18–2.68:1 | forbidden; **button fill `#FF9601` carries ink `#31383E` text (5.45:1)**; hover `#E68700` keeps ink (4.43:1 ≈ AA pass, large/semibold labels ≥ 14 px bold required) |
| Accent `#FF9601` on dark `#31383E` / `#3B434B` | | 5.45:1 / 4.6:1 | AA pass — keep raw accent in dark mode |
| Semantic on dark (`#75B798`/`#6EDFF6`/`#EA868F`) | | 5.09 / 7.67 / 4.7:1 | AA pass |

### 8. Prototype read-only caveats (AC4; QA "demo records and inert buttons are not acceptance evidence")

`ui/*.html` are visual references **only**; nothing in them is a feature claim or an
implementation dependency. Recorded explicitly:

- **Demo records are fake.** Sample rows ("Product updated by alice…", user names,
  IPs, hash-looking ids) are filler; no schema, seed data, or fixture may derive
  from them. Real data comes only from §13.1 columns via the AT-pipeline features.
- **Buttons are inert.** Prototype Export/toggle/restore/drawer/sort controls have
  no behavior wired; feature acceptance follows the contracts (export = §12.8 gated
  `@export`; restore = v1.1 per §22.1/22.2; guest/permissions = §9/SEC gates) — never
  "the prototype had a button".
- **CDN + font links must not be copied:** Tailwind Play CDN, Alpine CDN, Bootstrap
  CDN, FontAwesome 6.4.0 CDN, Google Fonts Inter. Consequences: icons are inline SVG
  (sprite §3 or in-component), each with a config `icon` slot so hosts with their own
  icon set (incl. FontAwesome classes, if the host already loads it) can substitute;
  typography uses a system stack (`system-ui, -apple-system, 'Segoe UI', Roboto…`)
  that merely *prefers* `Inter` when the host already loads it — the package loads no
  webfont (§10 has no font requirement).
- `localStorage 'audit-dark'` and document-root toggling are prototype conveniences
  replaced by §7's scoped, namespaced design; `@apply` inside
  `type="text/tailwindcss"` is Play-CDN-only syntax and never ships.
- Logo assets `ui/logo.png`/`logo-dark.png` are theme-aware logo references; final
  brand logo packaging is a release-branding task, not a theming dependency.

### 9. Bounded decisions recorded (spec silence)

| Question | Decision | Reversibility |
| --- | --- | --- |
| §10.2 `ui_theme` flat name vs §12.6 nested `ui.theme` | **nested `ui.theme` wins** (ADR-0002 nested-config convention; same reconciliation class as ADR-0003 §8 `queue_logs`) | free until first publish; contracts-doc update listed in Consequences |
| contracts §5.2 `audit-trail.theme` key reference | drift — canonical is `ui.theme`; follow-up edits `docs/api/public-contracts.md` §5.2 (file outside this ticket) | doc-only |
| Auto detection inputs | deterministic cascade §1 (install choice > namespace config > published views > marker files > fallback tailwind); "both markers = mixed host" → tailwind rather than a split-theme Frankenstein UI | config override always wins; algorithm is Internal |
| Dark scope mechanism | wrapper attribute + media query inside `.audit-trail-root`; never stamp host `<html>` in embedded mode (§7) | additive `ui.dark_mode.storage_key`/host-sync event in a minor |
| Embedded FOUC | accepted one-frame flash inside package region (§7) | standalone snippet unaffected |
| Button text color | ink-on-accent (5.45:1) instead of prototype white-on-accent (2.18:1) | palette token change = minor, ADR revision required |
| `--at-accent-ink` derived tokens (`#9A5B00`/`#FFB866`) | added; prototypes lack an AA-compliant small-text accent | additive token |
| Bootstrap minor versions | assume 5.3+ vocabulary; 5.0–5.2 best-effort (§4.2) | minor-version claim updatable without ADR |
| New config keys `ui.assets` (`auto|package|published`, default `auto`) | added beyond §12.6 to make §3's delivery explicit; `ui.*` block becomes: `theme`, `layout`, `dark_mode`, `publish_views`, `custom_view_namespace`, `assets` | additive; published-asset path frozen at `public/vendor/audit-trail` |
| Drawer/modal | v1.0 detail = full page + optional-JS drawer enhancement only in standalone (§3, §10.4 "optional") | v1.1 refinement |
| Component-only composites | `::index`/`::detail`/`::toolbar` added to the §11.7-4 component set | additive minors; props Internal until views exist |

## Consequences

- **Positive:** hosts of any (or no) frontend stack get working, self-sufficient
  styles; purge pipelines cannot break what uses no shared utility classes; mixed
  hosts have zero framework-script surface; accessibility constraints are numeric and
  testable (§7 table) instead of "looks like the mockup"; the three layout modes map
  1:1 onto §10.7 with one wrapper contract; `auto` resolves deterministically instead
  of a heuristic cloud.
- **Negative / accepted:** package CSS duplicates some component styling the host
  framework already provides (size ≈ one small CSS file, chosen for independence);
  embedded dark-mode can flash one frame (§9); Tailwind-class published overrides
  shift purge responsibility to the host with a documented one-line content-path
  requirement (§4.1); detection is file-existence-based and can miss unconventional
  layouts — by design it degrades to the Tailwind fallback (§1 rule 5), which the
  spec itself prescribes.
- **Follow-ups (separate tickets):** scaffold `resources/dist/` + publish tag +
  `ui.*` config block; edit `docs/api/public-contracts.md` §5.2 key reference (drift
  §9); implement views/components per `docs/ui/theming.md`; release-time CSS build
  step (committed `dist/`, no CI JS tooling per ADR-0001 §3); logo packaging;
  v1.1 "better theme publishing" refinement hook (theme preset wizard).

## Verification log (for AT-004 QA)

- AC1 → §1 (explicit values, deterministic auto cascade, safe Tailwind fallback) +
  §7 (tri-state). ✔ documented
- AC2 → §2 table: standalone / embedded / component-only + wrapper contract;
  §4.3 custom-layout path. ✔ documented
- AC3 → §3 (self-contained dist assets, no framework/CDN assumptions, package-repo
  compile) + §4 per-stack integration + QA-1/2/3 tabletops below. ✔ documented
- AC4 → §6 (exact palette from prototypes) + §7 (dark modes, measured contrast) +
  §8 (read-only caveats recorded). ✔ documented
- §10.1–§10.10 → §1 (10.1–10.3), §4/§6 (10.4–10.5), §1+§4.3 (10.6), §2 (10.7),
  §5 (10.8–10.9), §5+theming doc §9 (10.10 localization: `audit-trail::messages.*`
  keys, all 15 required strings enumerated there — theme-independent). ✔
- §12.6 → §1, §2, §7, §9 (`ui.*` keys honored verbatim + one additive `ui.assets`). ✔
- §22.1 → both themes in scope; publishing kept minimal per v1.1 deferral. ✔
- **QA-1 Tailwind-only host (tabletop):** host with Tailwind v4 single-file CSS, no
  Bootstrap. Resolution → §1 rule 4 tailwind. Rendering uses base CSS only; host
  purge never sees package utility classes (none exist); preset uninstalled — page
  correct. ✔ scenario passes by construction; executable render test blocked until
  scaffolding.
- **QA-2 Bootstrap-only host (tabletop):** `resources/sass/app.scss` imports
  bootstrap 5.3.3. Resolution → bootstrap; `data-bs-theme` on host `<html>` is not
  read or written; our wrapper's `data-at-dark` governs package region only; no
  `bootstrap.bundle.js` second copy (§3 no framework JS) → no Popper/duplicate-plugin
  conflicts. ✔
- **QA-3 custom admin layout (tabletop):** stub published `layout.blade.php`
  `@extends('layouts.admin')`; component-only variant embeds `<x-audit-trail::index>`
  in a Filament-free Blade page. Both render under the wrapper contract; filters
  work with JS off (GET forms). ✔
- **QA-4 dark modes × widths (tabletop):** `auto` on OS-dark at 375 px → card list +
  dark tokens via media query, toggle pins light and persists
  `audit-trail:dark-mode`; `on` at 1440 px → dark regardless of OS; `off` → no toggle,
  no persisted read. Contrast assertions reduce to the §7 ratio table. ✔ documented;
  **pixel/axe rendering checks NOT run — repo has no code, views, browser harness,
  or CI yet; all QA above is document walkthrough.** No git/deploy/third-party
  actions performed.
- Prototype facts re-verified from files (not memory): palette literals (`Select-String`
  hits on both HTML heads), CDN URLs (5 distinct), `audit-dark` key, `darkMode:
  'class'`, Bootstrap bundle at line 357, mobile card variants (`md:hidden` line 255 /
  `d-md-none` line 451), 1400 px container, `@media(min-width:768px)` toolbar reflow;
  contrast ratios computed with WCAG formula (commands recorded in session).
- Sources: src.txt 1056–1188 (§10), 1259–1283 (§11.7–11.8), 1496–1521 (§12.6),
  2237–2257 (§22.1); ADR-0001 §3/§5; ADR-0002 §3–§6; ADR-0003 §8 (reconciliation
  precedent); docs/api/public-contracts.md §5.2; ui/ui-tailwind.html;
  ui/ui-boostrap.html.

## Addendum — 2026-12-12: owner override, Tailwind theme = prototype-parity standalone

The package owner directed (verbatim intent: "use same ui in ui/ui-tailwind.html … no
need in app option, show it separate window, use cdn link, ui is not connected current
project ui layouts, config and other old related areas should change"). This addendum
records where that decision amends this ADR; the sections above stay as the historical
rationale.

1. **§3/§4 (no CDN) — amended for the Tailwind theme only.** The Tailwind standalone
   document now ships the prototype's exact head: Tailwind Play CDN with the inline
   `tailwind.config` token set, FontAwesome 6.4.0 (pinned with the publisher's SRI
   hash), Google Fonts Inter, plus the package `audit-trail-base.css` (mtime-stamped
   URL) which still skins the at-* component pages (detail/diff/history/analytics).
   The Play CDN and Fonts payloads cannot carry SRI (dynamic content) — accepted
   residual risk, documented in `layouts/app.blade.php`. The Bootstrap theme keeps the
   original no-CDN contract.
2. **§2 (embedded mode) — retired for the Tailwind theme.** `ui.layout` is ignored by
   the Tailwind theme; its dashboard always renders as its own document ("separate
   window"), never inside a host layout, so host CSS (e.g. a consumer's Tailwind v4
   Vite pipeline) can never touch it. `ui.layout` remains honored by the Bootstrap
   theme; the config key is marked deprecated in `config/audit-trail.php`.
3. **§8 (nothing copied from the prototypes) — amended.** The prototypes are now the
   source of truth for the Tailwind theme's markup: header (brand logos shipped in
   `resources/dist/logo*.png`, served by the whitelisted asset route extended to
   `.png`), sticky blur toolbar pills, rounded-2xl card, uppercase micro table head,
   dot badges, mono chips, in-card footer strip and pager, md:hidden card variant,
   empty state. Dark mode follows the prototype mechanism (`darkMode:'class'` on
   `<html>`, pre-paint stamp) but keeps the package-owned storage key
   `audit-trail:dark-mode` (never the prototype's `audit-dark`).
4. **Floors that survive the override:** Alpine.js is NOT shipped — the prototype's
   dropdowns are `<details>/<summary>` and its filters are real form controls
   (transport amended by item 5), so §10.9 no-JS operation holds; the prototype's grid
   divs are a semantic `<table>` (caption/scope/aria-sort) wearing identical
   proportions; every value still flows through AuditPresenter + escaping (SEC-7) and
   the AT-013 schema seam; the detail drawer remains a link to the detail page (drawer
   is a later increment).
5. **Filter transport — amended (owner decision 2026-12-12, "in thie filter section
   without get method(becuase it going url i think not better) can we use other
   option").** The dashboard filter form no longer submits a GET to the index URL. It
   POSTs to `audit-trail.filters` (`POST <prefix>/filters`,
   `AuditLogController@storeFilters`), which validates the body with the same
   `AuditListRequest` vocabulary, persists the `AuditListRequest::STATE_KEYS` state
   (`AuditLogQuery::FILTER_KEYS` + `search`, `sort`, `per_page` — never `page`, so
   applying filters always restarts pagination) in the session under
   `audit-trail:list-state`, and redirects (PRG) to the clean index URL.
   - The address bar therefore never carries filter parameters, which was the owner's
     objection to the GET form.
   - Explicit GET query parameters on `index` still override the session state and sync
     back into it, so shared/bookmarked filtered links keep working. "Sent on the wire"
     is decided by `AuditListRequest::sentQueryKeys()`, never `$request->query()`,
     because `prepareForValidation()` merges the normalized defaults into the GET query
     bag and those injected defaults would otherwise shadow the session on every clean
     GET.
   - `at_action=clear` (the Clear controls) resets the state to `[]`;
     `at_clear_search=1` (the search field's x-mark, which submits the whole form)
     drops only the search term.
   - The no-JS path is the POST form plus its Apply submit button, so §10.9 still
     holds; CSRF rides the `web` group like the restore POST.
   - With `register_routes = false` the redirect degrades to the configured
     `dashboard.path`, the same fallback the theme views' `$url()` helpers apply.
   - **Exception — a guest under the PERM-5/SEC-6 read-only floor keeps the GET
     form.** `ValidateGuestAccess` answers every non-safe method with one generic
     403 while `dashboard.read_only_for_guest` is on, so a POST filter bar would be
     dead on arrival on a guest dashboard, and such a visitor may hold no written
     state at all (the session included). `AuditLogController::isReadOnlyGuest()`
     therefore selects the transport per visitor: a read-only guest gets
     `method="get"` aimed at the index URL, no CSRF token, `carry` hidden inputs for
     the parameters they arrived with that are not filters themselves (above all
     their own query-presented `access_token`, which a form submit would otherwise
     drop — submitting replaces the query string wholesale), Clear controls rendered
     as anchors, and `at_clear_search` honored by `index()` itself since there is no
     POST body to inspect. Only a value the client presented **in the query** is ever
     carried; a header-presented token is never reflected into markup, preserving the
     SEC-2 family safeguard. Guests with `read_only_for_guest = false` use the POST
     transport like anyone else.
   - Accepted trade-offs (owner-confirmed): every tab of one session shares one filter
     state, and the back button restores the previous *page*, not the previous filter
     state.
   - Pagination is untouched and verified: pager links are built by
     `withQueryString()`, which reads the container's `request()` — a resolved
     FormRequest never replaces that binding — so the defaults
     `AuditListRequest::prepareForValidation()` merges into the FormRequest's *own*
     query bag cannot leak into a pager link and be read back as a wire override that
     undoes the applied sort/page size. A clean URL keeps clean `?page=N` links.
   This item supersedes the "filters are GET forms" phrasing in §3 and the QA-3 note in
   the verification log; the frozen markup guards in
   `TailwindDashboardTest`/`BootstrapDashboardTest` and the route-inventory arrays in
   `ServiceProviderTest`/`AuditAccessControlTest`/`RestoreAuditTest`/
   `ConfigPublishingTest` were amended accordingly.
6. **Row-level rollback control — added (owner decision 2026-12-12, "please add
   rollback option button(do not use create or if delete is not soft delete no
   need)").** While `restore.enabled` is on, both themes offer rollback in two
   places: the detail page panel (`partials/restore-form.blade.php`, anchored
   `#at-restore`) and one control per eligible list row (desktop actions cell and
   mobile card alike, so §10.8 parity holds).
   - The panel has two shapes. An `updated` entry replays the version that entry
     captured, with the AT-036 per-field opt-out checkboxes. A `deleted` entry of a
     **soft-deleting** subject offers an *un-delete*: it clears the trash timestamp,
     rewrites no captured field value, and records a new `restored` entry. A
     `created` entry and a hard-deleting subject are offered nothing, ever.
   - The list control is a **link** to `{show}#at-restore`, not a second POST form
     and not a drawer trigger: SEC-4/REST-5 keeps exactly one confirm-phrase
     surface, the Bootstrap drawer's `fetch` would drop the fragment and the
     POST/redirect flow, and a safe-method link leaves the PERM-5 read-only guest
     floor untouched (a guest is denied the `restore` ability, so the branch never
     renders for them).
   - Eligibility is never restated in markup. The views call the write action's own
     probe `RestoreAuditVersion::rollbackableIds($rows)` — one narrow query per
     distinct **soft-deleting** subject type, selecting only the key and the trash
     column — and only after `restore.enabled`, the registered route and
     `AuditGate::permits('restore')` all pass, so a control is never offered for a
     rollback that would fail. The probe is deletion-only: it offers the list
     control for a still-trashed `deleted` row whose captured timestamp still
     matches, never for a `created` entry and never for an `updated` version (that
     shape stays with the detail panel's stricter pre-image gate, AT-024). The
     probe reads nothing at all while restore is off, and an unqueryable subject
     costs its rows the control, never the page its render.
   - The Tailwind glyph is `fa-clock-rotate-left`, deliberately not the toolbar
     Clear's `fa-rotate-left`: one undoes a recorded change, the other resets
     filters, and the AC6 guard keys on that icon.
   The AC6 "no inert Export/Restore control" guards in
   `TailwindDashboardTest`/`BootstrapDashboardTest` were extended (not weakened): they
   still assert that no Restore/Rollback label reaches a page while the switch is off,
   and the new section asserts the enabled behavior.
7. **`updated` rollback changed from replay to undo — amended (owner decision
   2026-12-12, "Undo = revert to previous values").** This supersedes the "an
   `updated` entry replays the version that entry captured" wording and the
   "the probe is deletion-only / an `updated` version stays with the detail
   panel" restriction in addendum item 6 (and the AT-023 restore-target
   decision recorded in ADR-0002 §4). An `updated` entry now **undoes** the
   change it captured: the write path reverts each restorable field to the
   entry's `old_values` (the pre-change state), offered only while the live row
   still holds the post-change baseline captured in `new_values`, and records a
   `restored` entry oriented the same way (`old_values` = the baseline being
   discarded, `new_values` = the values reverted to). A field is restorable only
   when present in BOTH sides of the entry and it survives the SEC-2 policy and
   the AT-036 include narrowing.
   - The list probe is no longer deletion-only: it reuses the write path's own
     `restorableFields()` and `undoBaselineMismatch()` predicates (single source of
     truth, so a doomed control cannot reappear — the item 6 lesson), offering an
     `updated` row only when the detail panel would render the same undo. A `created`
     entry and a hard-deleting subject are still offered nothing.
   - The affected-field preview on both `partials/restore-form.blade.php` now shows
     the value each field will be reverted **to** (from `displayOldValues()`), not the
     captured new value, and only lists fields present on both sides.
   - `lang/en/messages.php` restore copy was reworded to the undo framing
     (keys stable); `RestoreAuditTest`, `RestoreDashboardTest` and both dashboard
     list tests were re-synced to the undo fixtures. src.txt stays frozen; this
     amendment is recorded in code docblocks, tests and this ADR only.
