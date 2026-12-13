{{--
    Shared field-level diff component.

    Theme-agnostic markup per theming.md: resolved as
    <x-audit-trail::diff> from resources/views/components (registered via
    loadViewsFrom in the service provider); both themes and custom
    namespaces render the same semantics and `at-*` classes, refined (never
    required) by resources/dist/audit-trail-base.css.

    Props:
      - audit             Hashox\AuditTrail\Models\Audit (required)
      - mode              'table' (list context: truncates long text) |
                          'detail' (expandable)
      - showHiddenMasked  explicit hidden override, MASKED only — the
                          caller owns the documented authorization step;
                          the floor is non-removable either way.

    Safety: rows come exclusively from AuditPresenter::diffRows() →
    Audit::diffView() (hidden/excluded values are removed upstream and can
    never reach this markup — /); every value prints through {{ }}
    escaping on plain presenter strings. All labels come from the
    frozen audit-trail::messages.* namespace — no hardcoded
    English. Added/removed/modified are distinguishable by text label,
    glyph and hue (not color alone) and every interactive element
    (<summary>) is natively keyboard-focusable with the :focus-visible
    ring from the base CSS (#FF9601, ≥3:1 non-text).
--}}
@php
    use Hashox\AuditTrail\Support\AuditPresenter;

    $mode = $mode ?? 'detail';
    $showHiddenMasked = $showHiddenMasked ?? false;

    // Standalone-render fallback (Testbench renders the raw view without a
    // component frame); inside <x-audit-trail::diff> Blade provides this.
    $attributes ??= new \Illuminate\View\ComponentAttributeBag([]);

    $rows = AuditPresenter::diffRows($audit, $showHiddenMasked);
@endphp

<div class="at-diff-scroll">
    @if ($rows === [])
        <p class="at-diff-empty">{{ trans('audit-trail::messages.no_records') }}</p>
    @else
        <table class="at-diff" {{ $attributes->except(['audit', 'mode', 'showHiddenMasked'])->merge(['data-audit-id' => (string) $audit->id]) }}>
            <caption>{{ trans('audit-trail::messages.diff_for', ['id' => (string) $audit->id]) }}</caption>
            <thead>
                <tr>
                    <th scope="col">{{ trans('audit-trail::messages.field') }}</th>
                    <th scope="col">{{ trans('audit-trail::messages.change') }}</th>
                    <th scope="col">{{ trans('audit-trail::messages.old_value') }}</th>
                    <th scope="col">{{ trans('audit-trail::messages.new_value') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    @php
                        $oldIsJson = AuditPresenter::looksLikeJsonValue($row['raw_old']);
                        $newIsJson = AuditPresenter::looksLikeJsonValue($row['raw_new']);
                        // A long plain-text value always shows the
                        // clipped preview; only the detail context exposes the
                        // full text through the expander.
                        $preview = static fn (string $text): string => AuditPresenter::truncate($text);
                    @endphp
                    <tr class="at-diff-{{ $row['kind'] }}">
                        <td class="at-diff-field" data-label="{{ trans('audit-trail::messages.field') }}">{{ $row['field'] }}</td>
                        <td data-label="{{ trans('audit-trail::messages.change') }}">
                            <span class="at-diff-kind">{{ $row['kind_label'] }}</span>
                            <span class="at-sr-only">
                                {{ trans('audit-trail::messages.change_kind') }}: {{ $row['kind_label'] }}
                            </span>
                        </td>
                        <td class="at-diff-old" data-label="{{ trans('audit-trail::messages.old_value') }}">
                            @if ($oldIsJson)
                                {{-- Pretty JSON is always the full value --}}
                                <pre class="at-diff-json"><code>{{ $row['old'] }}</code></pre>
                            @else
                                {{ $preview($row['old']) }}
                            @endif

                            @if ($row['is_long_old'] && $mode === 'detail' && ! $oldIsJson)
                                {{-- Expandable long text; <details> is
                                     keyboard-operable with no JavaScript --}}
                                <details class="at-diff-long">
                                    <summary>{{ trans('audit-trail::messages.show_full_value') }}</summary>
                                    <div class="at-diff-long-full">{{ $row['old'] }}</div>
                                </details>
                            @endif
                        </td>
                        <td class="at-diff-new" data-label="{{ trans('audit-trail::messages.new_value') }}">
                            @if ($newIsJson)
                                <pre class="at-diff-json"><code>{{ $row['new'] }}</code></pre>
                            @else
                                {{ $preview($row['new']) }}
                            @endif

                            @if ($row['is_long_new'] && $mode === 'detail' && ! $newIsJson)
                                <details class="at-diff-long">
                                    <summary>{{ trans('audit-trail::messages.show_full_value') }}</summary>
                                    <div class="at-diff-long-full">{{ $row['new'] }}</div>
                                </details>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
