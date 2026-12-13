{{--
    Bootstrap restore confirmation form + result states.
    Wires the RestoreAuditController into the
    detail page.

    Same contract as the Tailwind partial (single decision source, no drift):
    visibility requires the opt-in switch, a passing AuditGate
    restore seam (guests can never pass it while read_only_for_guest is on)
    and an entry this package can actually undo. Two rollback shapes
    share the panel and its single confirmation flow (owner decision
    2026-12-12, "please add rollback option button(do not use create or if
    delete is not soft delete no need)", then "Undo = revert to previous values"):
    `updated` undoes the change back to the entry's captured PRE-change values,
    offered only while the row still holds the entry's post-change baseline, while
    `deleted` rolls back the deletion itself — offered only while the subject
    uses SoftDeletes and the row is still trashed. Both shapes are decided by
    RestoreAuditVersion::rollbackableIds() so the panel, the list and the write
    path can never disagree, and `deleted` renders no field selection because an
    un-delete rewrites no captured value. `created` entries are never offered.
    With `register_routes = false` the panel degrades to context-only — no form,
    no guessed URI.

    Confirmation preview: the affected-field list mirrors the
    server-side column whitelist (protected key/timestamp columns,
    exclusions, hidden and include-narrowed names dropped, and only names the
    entry captured on both sides); values print through the old-side display
    projection — the value each field is undone to — so masked stays masked and
    hidden stays absent. The stale-version warning states the server-side conflict
    refusal instead of inviting an overwrite (a known risk).

    Selected-field restore: each whitelisted
    field is an opt-out Bootstrap form-check, so the operator restores the
    whole captured version by default or narrows to a selection. Only names the
    server would accept are rendered and the action re-validates the
    submitted list, so the checkboxes can only shrink the write set. No new
    hardcoded English: the group reuses restore_affected_fields and each
    option's label is the dynamic field name.

    Result states: flashed `audit_flash` codes and the redirect-borne
    `confirm`/`comment` validation errors render as Bootstrap alert
    vocabulary on top of the package .at-* classes — role=alert / role=status,
    translated, announced once.

    Submits: POST to the registered `audit-trail.restore` route with
    @csrf; no framework JS is required or referenced (the theming decision).
--}}
@php
    use Hashox\AuditTrail\Actions\RestoreAuditVersion;
    use Hashox\AuditTrail\Models\Audit;
    use Hashox\AuditTrail\Support\AuditGate;
    use Hashox\AuditTrail\Support\AuditPresenter;
    use Hashox\AuditTrail\Support\SensitiveFieldPolicy;
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Eloquent\Relations\Relation;
    use Illuminate\Support\Facades\Route;

    /** @var Audit $audit */
    $prefix = trim((string) config('audit-trail.route_name_prefix', 'audit-trail')) ?: 'audit-trail';
    $restoreRouteName = $prefix . '.restore';
    $phrase = (string) config('audit-trail.restore.confirm_phrase', 'RESTORE');

    $gate = app(AuditGate::class);
    $authorized = (bool) config('audit-trail.restore.enabled', false)
        && $gate->permits('restore', auth()->user());

    // Both rollback shapes are decided by the action's own read-only probe, so
    // the panel never offers what RestoreAuditVersion would refuse: an `updated`
    // entry whose row no longer holds the captured post-change baseline, a
    // deletion of a non-soft-deleting subject, a row already recovered or gone.
    // The probe shares the write path's restorableFields() and
    // undoBaselineMismatch()/capturedDeletionMatches() predicates, so the panel,
    // the list rows and the POST can never disagree about eligibility — no
    // doomed control is advertised and no valid one is hidden (owner decision
    // 2026-12-12, "Undo = revert to previous values").
    $rollbackIds = $authorized ? RestoreAuditVersion::rollbackableIds([$audit]) : [];
    $canRestore = isset($rollbackIds[(int) $audit->id]);
    $isRollbackDelete = $canRestore && $audit->event === 'deleted';

    // Degrade without a form: restorable version, but this install
    // registered no package restore route (the host owns the action URI).
    $columns = [];
    $showTriggerless = $canRestore && ! Route::has($restoreRouteName);
    $canRestore = $canRestore && Route::has($restoreRouteName);

    // Preview = the same approved whitelist the server enforces
    // (RestoreAuditVersion::restorableFields mirrored here for display only; the
    // action re-decides authoritatively at write time). An undo reverts each
    // field to its captured PRE-change value, so a name is listed only when the
    // entry captured it on BOTH sides and it is not a protected key/timestamp
    // column or a hidden/excluded name. Each value prints through AuditPresenter
    // from the old-side display projection — the value the field returns to — so
    // masked stays masked and hidden stays absent.
    $affected = [];

    if ($canRestore && ! $isRollbackDelete) {
        // Resolve the subject the way the action does (stored class name, else
        // the host morph map) so a morph-aliased subject the probe offered is
        // not hidden here by a bare class_exists() miss.
        $type = (string) $audit->auditable_type;
        $resolved = class_exists($type) ? $type : (Relation::getMorphedModel($type) ?? null);

        if (is_string($resolved) && class_exists($resolved) && is_subclass_of($resolved, Model::class)) {
            $subject = new $resolved();
            $columns = [$subject->getKeyName(), (string) $subject->getCreatedAtColumn(), (string) $subject->getUpdatedAtColumn()];
            $policy = SensitiveFieldPolicy::for($subject);
            // Same candidate source as restorableFields: the entry's own changed
            // set, falling back to the host-approved fillable subset.
            $candidates = (array) ($audit->changed_fields ?: $subject->getFillable());
        } else {
            $policy = SensitiveFieldPolicy::for(null);
            $candidates = (array) $audit->changed_fields;
        }

        $glob = static function (array $patterns, string $name): bool {
            foreach ($patterns as $pattern) {
                $regex = '/^' . str_replace(['*', '?'], ['.*', '.'], (string) $pattern) . '$/i';

                if (@preg_match($regex, $name) === 1) {
                    return true;
                }
            }

            return false;
        };
        $excluded = (array) config('audit-trail.exclude_fields', []);
        $hidden = (array) config('audit-trail.hidden_fields', []);
        $include = (array) config('audit-trail.include_fields', []);
        $displayOld = $audit->displayOldValues();

        foreach ($candidates as $candidate) {
            $name = (string) $candidate;

            if (
                preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name) !== 1
                || in_array($name, $columns, true)
                || ! array_key_exists($name, (array) $audit->old_values)
                || ! array_key_exists($name, (array) $audit->new_values)
                || $glob($excluded, $name) || $policy->isExcluded($name)
                || $glob($hidden, $name) || $policy->isHidden($name)
                || ($include !== [] && ! $glob($include, $name) && ! $policy->isIncluded($name))
            ) {
                continue;
            }

            $affected[] = [
                'name' => $name,
                // The preview shows the previous value the field is
                // undone to, taken from the old-side display projection.
                'value' => AuditPresenter::format($displayOld[$name] ?? null),
            ];
        }
    }

    // A version with nothing left to write would only ever be refused —
    // show no form, no dead preview list. The un-delete variant writes the
    // trash timestamp, never a field, so the empty preview does not apply.
    $canRestore = $canRestore && ($isRollbackDelete || $affected !== []);

    // One panel, two shapes: every string below comes from a key pair so the
    // themes stay free of hardcoded English and of inline conditionals.
    $headingKey = $isRollbackDelete ? 'rollback_delete' : 'restore_version';
    $introKey = $isRollbackDelete ? 'restore_deleted_intro' : 'restore_intro';
    $staleKey = $isRollbackDelete ? 'rollback_stale_warning' : 'restore_stale_warning';
    $submitLabel = $isRollbackDelete
        ? trans('audit-trail::messages.rollback_confirm_button', ['rollback' => trans('audit-trail::messages.rollback')])
        : trans('audit-trail::messages.restore_confirm_button', ['restore' => trans('audit-trail::messages.restore')]);

    $flashCode = session('audit_flash');
    $confirmErrors = $errors->getBag('default')->get('confirm');
    $commentErrors = $errors->getBag('default')->get('comment');

    // Each flashed machine code maps to its translation key; an unknown
    // code renders nothing rather than leaking raw text.
    $flashKeys = [
        'restore_ok' => 'restore_status_success',
        'restore_conflict' => 'restore_status_conflict',
        'restore_missing' => 'restore_status_missing',
        'restore_refused' => 'restore_status_refused',
    ];
    $flashMessage = isset($flashKeys[$flashCode])
        ? (string) trans('audit-trail::messages.' . $flashKeys[$flashCode])
        : null;

    // Same code surfaced as a validation error (redirect path) would double-
    // announce; the errors bag wins because it sits next to the input.
    if ($flashMessage !== null && $confirmErrors !== []) {
        $flashMessage = null;
    }

    // @error must not sit inside an attribute value (it would print verbatim),
    // so the describedby references are composed here instead.
    $confirmDescribedBy = 'at-restore-confirm-help' . ($confirmErrors !== [] ? ' at-restore-confirm-error' : '');
    $commentDescribedBy = 'at-restore-comment-help' . ($commentErrors !== [] ? ' at-restore-comment-error' : '');
    $confirmInvalid = $confirmErrors !== [] ? ' is-invalid' : '';
    $commentInvalid = $commentErrors !== [] ? ' is-invalid' : '';
@endphp

@if ($flashMessage !== null)
    {{-- Result state — one labelled live region, rendered whether or not
         the form is still offered: a refused/conflicting restore leaves no
         restorable baseline, yet the outcome must still be announced. --}}
    <div class="at-panel alert mb-4 {{ $flashCode === 'restore_ok' ? 'text-success' : 'text-danger' }}" role="{{ $flashCode === 'restore_ok' ? 'status' : 'alert' }}" aria-atomic="true">
        <p class="at-panel-body mb-0 small" data-at-flash="{{ $flashCode }}">{{ $flashMessage }}</p>
    </div>
@endif

@if ($canRestore || $showTriggerless)
    <section class="at-panel card mb-4" aria-labelledby="at-restore">
        <h2 class="at-panel-title card-header fw-semibold py-2" id="at-restore">{{ trans('audit-trail::messages.' . $headingKey) }}</h2>

        @if ($showTriggerless)
            <div class="at-panel-body card-body">
                <p class="at-muted mb-0 small">{{ trans('audit-trail::messages.' . $introKey, ['id' => $audit->id]) }}</p>
            </div>
        @else
            <form id="at-restore-form-{{ $audit->id }}" class="at-panel-body card-body" method="POST" action="{{ route($restoreRouteName, ['audit' => $audit->id]) }}">
                @csrf

                <p class="small mb-2">{{ trans('audit-trail::messages.' . $introKey, ['id' => $audit->id]) }}</p>

                @if ($isRollbackDelete)
                    {{-- No selection to preview: an un-delete rewrites no
                         captured field, so the scope statement replaces the
                         affected-field list instead of showing an empty one. --}}
                    <p class="at-muted small mb-3" data-at-state="undelete-scope">{{ trans('audit-trail::messages.restore_deleted_scope') }}</p>
                @else
                    {{-- The affected fields double as the
                         selection — an opt-out form-check per restorable field, so
                         the confirmation lists the exact fields and their captured
                         values before the phrase is typed. The hidden placeholder
                         guarantees an all-unchecked submit still posts `fields` as
                         an empty set the server refuses, never a silent all-field
                         restore. --}}
                    <h3 class="at-card-label text-uppercase fw-bold small mb-2" style="color:var(--at-muted,#6C757B);font-size:.7rem">{{ trans('audit-trail::messages.restore_affected_fields') }}</h3>

                    @if ($affected === [])
                        <p class="at-muted small" data-at-state="no-fields">{{ trans('audit-trail::messages.restore_no_fields') }}</p>
                    @else
                        <input type="hidden" name="fields[]" value="">
                        <ul class="at-value-list list-unstyled mb-2">
                            @foreach ($affected as $field)
                                <li class="at-value-item d-flex justify-content-between align-items-start py-1 px-2 rounded">
                                    <label class="at-value-key at-mono small fw-semibold d-flex align-items-center gap-2 mb-0">
                                        <input class="form-check-input mt-0" type="checkbox" name="fields[]" value="{{ $field['name'] }}" checked>
                                        <span>{{ $field['name'] }}</span>
                                    </label>
                                    <span class="small" style="word-break:break-word;min-width:0">{{ $field['value'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif

                {{-- Known risk: stale version data must not invite an overwrite. --}}
                <p class="at-muted small mb-3" data-at-state="stale-warning">{{ trans('audit-trail::messages.' . $staleKey) }}</p>

                <div class="mb-3">
                    <label class="at-label form-label small" for="at-restore-confirm">{{ trans('audit-trail::messages.restore_confirm_label') }}</label>
                    <input
                        class="at-input form-control form-control-sm{{ $confirmInvalid }}"
                        id="at-restore-confirm"
                        name="confirm"
                        type="text"
                        autocomplete="off"
                        required
                        aria-describedby="{{ $confirmDescribedBy }}"
                    >
                    <div class="at-muted form-text small" id="at-restore-confirm-help">{{ trans('audit-trail::messages.restore_confirm_help', ['phrase' => $phrase]) }}</div>

                    @error('confirm')
                        <div class="invalid-feedback" id="at-restore-confirm-error" data-at-state="invalid">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label class="at-label form-label small" for="at-restore-comment">{{ trans('audit-trail::messages.restore_comment_label') }}</label>
                    <textarea
                        class="at-input form-control form-control-sm{{ $commentInvalid }}"
                        id="at-restore-comment"
                        name="comment"
                        rows="2"
                        maxlength="500"
                        aria-describedby="{{ $commentDescribedBy }}"
                    ></textarea>
                    <div class="at-muted form-text small" id="at-restore-comment-help">{{ trans('audit-trail::messages.restore_comment_hint') }}</div>

                    @error('comment')
                        <div class="invalid-feedback" id="at-restore-comment-error">{{ $message }}</div>
                    @enderror
                </div>

                <button class="at-btn at-btn-primary btn btn-sm btn-outline-danger" type="submit" form="at-restore-form-{{ $audit->id }}">
                    {{ $submitLabel }}
                </button>
            </form>
        @endif
    </section>
@endif
