{{--
    Shared audit-annotations component (comments, tags,
     component-only rendering for a custom dashboard).

    Theme-agnostic markup per theming.md: resolved as
    <x-audit-trail::audit.annotations> from resources/views/components/audit
    (registered via loadViewsFrom in the service provider). It carries only
    `at-*` classes — refined, never required, by resources/dist/audit-trail-base.css
    — so BOTH themes and a custom namespace render the same semantics with no
    framework-specific markup (the diff.blade.php precedent).

    Props:
      - comments  iterable of comments; each item may be an array or object
                  carrying `body`, optional `user_name` and `created_at`
                  (the shape Api\AuditAnnotationController::listComments
                  returns). Default: [].
      - tags      iterable of tags; each item may be a plain string or an
                  array/object carrying a `tag` key (the shape
                  Api\AuditAnnotationController::listTags returns). Default: [].

    Safety: every value prints through {{ }} escaping, so a comment body
    or tag submitted as HTML/script is rendered as inert text, never as markup.
    The component performs NO authorization of its own — it is a pure
    presentation surface fed by an already tenant-gated, permission-checked
    controller seam; a host embedding it in a custom dashboard owns the query
    and must reuse the same AuditGate/TenantContext verdicts. All labels come
    from the frozen audit-trail::messages.* namespace — no hardcoded
    English. The annotation region is a labelled <section> landmark and every
    comment is a semantic <article>.
--}}
@php
    $comments = $comments ?? [];
    $tags = $tags ?? [];

    // Standalone-render fallback (Testbench renders the raw view without a
    // component frame); inside <x-audit-trail::audit.annotations> Blade
    // provides this.
    $attributes ??= new \Illuminate\View\ComponentAttributeBag([]);

    // Normalize a comment item (array|object) to the three displayed fields.
    $commentField = static function (mixed $comment, string $key): ?string {
        $value = is_array($comment)
            ? ($comment[$key] ?? null)
            : (is_object($comment) ? ($comment->{$key} ?? null) : null);

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    };

    // Normalize a tag item (string|array|object) to its tag value.
    $tagValue = static function (mixed $tag): ?string {
        if (is_string($tag)) {
            return $tag !== '' ? $tag : null;
        }

        $value = is_array($tag)
            ? ($tag['tag'] ?? null)
            : (is_object($tag) ? ($tag->tag ?? null) : null);

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    };

    $tagList = [];
    foreach ($tags as $tag) {
        $value = $tagValue($tag);
        if ($value !== null) {
            $tagList[] = $value;
        }
    }
@endphp

<section class="at-annotations" {{ $attributes->except(['comments', 'tags'])->merge(['aria-labelledby' => 'at-annotations-heading']) }}>
    <h2 class="at-annotations-heading" id="at-annotations-heading">{{ trans('audit-trail::messages.annotations') }}</h2>

    {{-- Tags --}}
    <div class="at-annotations-tags">
        <h3 class="at-annotations-subheading">{{ trans('audit-trail::messages.tags') }}</h3>
        @if ($tagList === [])
            <p class="at-annotations-empty">{{ trans('audit-trail::messages.no_tags') }}</p>
        @else
            <ul class="at-tag-list">
                @foreach ($tagList as $tag)
                    {{-- The raw stored tag value, escaped by {{ }} --}}
                    <li class="at-badge at-tag">{{ $tag }}</li>
                @endforeach
            </ul>
        @endif
    </div>

    {{-- Comments --}}
    <div class="at-annotations-comments">
        <h3 class="at-annotations-subheading">{{ trans('audit-trail::messages.comments') }}</h3>
        @if (count($comments) === 0)
            <p class="at-annotations-empty">{{ trans('audit-trail::messages.no_comments') }}</p>
        @else
            @foreach ($comments as $comment)
                @php
                    $body = $commentField($comment, 'body');
                    $author = $commentField($comment, 'user_name') ?? trans('audit-trail::messages.unknown');
                    $date = $commentField($comment, 'created_at') ?? trans('audit-trail::messages.unknown');
                @endphp
                <article class="at-comment">
                    {{-- The raw stored body, escaped by {{ }} — submitted
                         HTML/script renders as inert text, never as markup --}}
                    <p class="at-comment-body">{{ $body }}</p>
                    <footer class="at-comment-meta">
                        <span class="at-comment-author">{{ $author }}</span>
                        <time class="at-comment-time" datetime="{{ $date }}">{{ trans('audit-trail::messages.comment_by', ['user' => $author, 'date' => $date]) }}</time>
                    </footer>
                </article>
            @endforeach
        @endif
    </div>
</section>
