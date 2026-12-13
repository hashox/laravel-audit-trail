<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Package UI strings — English (audit-trail::messages.*)
|--------------------------------------------------------------------------
|
| Namespace and key names are frozen by theming.md: themes
| contain NO hardcoded English, every label below is reached through
| trans('audit-trail::messages.<key>') from AuditPresenter or a Blade
| view. Registered by the service provider with loadTranslationsFrom();
| publishable with the `audit-trail-views` tag.
|
| The first 15 keys are exactly the required-translation list in
| spec order (Audit Log … Unknown). Everything after them is the bounded
| addition set the presenter and diff component need
| rendering and accessible labels: value kinds, diff classes, and
| screen-reader text. Hosts overriding any key publish this file.
 */

return [

    // ---- required translations, in the documented order ----

    // Type: string | The dashboard/entity name.
    'audit_log' => 'Audit Log',
    // Type: string | Header subtitle under the dashboard title (prototype
    // parity: the owner's ui/ prototypes carry this exact line).
    'page_subtitle' => 'Every create, update & delete tracked',
    // Type: string | Actor column/card label.
    'user' => 'User',
    // Type: string | Event column/card label.
    'action' => 'Action',
    // Type: string | Auditable class column/card label.
    'model' => 'Model',
    // Type: string | Auditable key column/card label.
    'record' => 'Record',
    // Type: string | Previous value column header.
    'old_value' => 'Old Value',
    // Type: string | Current value column header.
    'new_value' => 'New Value',
    // Type: string | Request IP column/card label.
    'ip_address' => 'IP Address',
    // Type: string | Timestamp column/card label.
    'date' => 'Date',
    // Type: string | Timestamp column header on the prototype-parity list
    // table (relative/absolute stack replaces the plain "Date" column).
    'when' => 'When',
    // Type: string | Actor column header on the prototype-parity list table
    // (owner-approved amendment: desktop column set follows ui/ mock).
    'actor' => 'Actor',
    // Type: string | Stacked source + IP column header (prototype parity).
    'source_ip' => 'Source & IP',
    // Type: string | aria-label of the toolbar refresh link (prototype parity).
    'refresh' => 'Refresh',
    // Type: string | Export action label (v1.1 feature, key ships
    // now so themes never hardcode it).
    'export' => 'Export',
    // Type: string | Restore action label (v1.1 feature).
    'restore' => 'Restore',
    // Type: string | Empty state.
    'no_records' => 'No records found',
    // Type: string | Unauthenticated actor label.
    'guest' => 'Guest',
    // Type: string | Console/system-originated actor label.
    'system' => 'System',
    // Type: string | Unknown/unresolvable value label; the presenter renders
    // null and empty values as this (removed side).
    'unknown' => 'Unknown',

    // ---- Presenter/diff addition set ----

    // Type: string | Boolean true display.
    'yes' => 'Yes',
    // Type: string | Boolean false display.
    'no' => 'No',
    // Type: string | Field went from empty to a value.
    'added' => 'Added',
    // Type: string | Field went from a value to empty.
    'removed' => 'Removed',
    // Type: string | Field changed between two non-empty values.
    'modified' => 'Modified',
    // Type: string | Field-name column header.
    'field' => 'Field',
    // Type: string | Change-class column header.
    'change' => 'Change',
    // Type: string | Diff region landmark label.
    'diff_for' => 'Field changes for audit log entry :id',
    // Type: string | Visually-hidden marker announced with each diff row
    // kind so added/removed/modified is not color-only.
    'change_kind' => 'Change type',
    // Type: string | Expandable long-text toggle label (a
    // keyboard-friendly control).
    'show_full_value' => 'Show full value',
    // Type: string | Raw JSON viewer toggle label.
    'view_json' => 'View JSON',

    // ---- Dashboard view addition set ----
    // ---- Same rule as above: every label a theme
    // ---- renders comes from this file, never from literal markup. ----

    // Type: string | Page title / document heading.
    'dashboard_title' => 'Audit Trail — Activity Log',
    // Type: string | Toolbar search control label.
    'search' => 'Search',
    // Type: string | Search placeholder listing the coverage columns.
    'search_placeholder' => 'Search user, model, record, IP, URL, event…',
    // Type: string | Filter region landmark label.
    'filters' => 'Filters',
    // Type: string | Filter form accessible name.
    'filter_form' => 'Filter audit log entries',
    // Type: string | Apply filters submit label.
    'apply' => 'Apply',
    // Type: string | Clear every filter/search/sort parameter (empty state).
    'clear_filters' => 'Clear all filters',
    // Type: string | Toolbar reset link label (prototype parity 2026-12-12).
    'clear' => 'Clear',
    // Type: string | Accessible name of the search field's x-mark reset.
    'clear_search' => 'Clear search',
    // Type: string | Disclosure toggle revealing the long-tail filters.
    'more_filters' => 'More filters',
    // Type: string | Sort control label.
    'sort' => 'Sort',
    // Type: string | Sort pill label (prototype parity 2026-12-12).
    'sort_by' => 'Sort by',
    // Type: string | option newest first.
    'sort_newest' => 'Newest first',
    // Type: string | option oldest first.
    'sort_oldest' => 'Oldest first',
    // Type: string | option by user.
    'sort_user' => 'User',
    // Type: string | option by model.
    'sort_model' => 'Model',
    // Type: string | option by event type.
    'sort_event' => 'Event type',
    // Type: string | Page-size control label (items_per_page).
    'per_page' => 'Per page',
    // Type: string | date range start.
    'from_date' => 'From date',
    // Type: string | date range end.
    'to_date' => 'To date',
    // Type: string | event-type filter label.
    'event' => 'Event',
    // Type: string | "no filter" option.
    'all' => 'All',
    // Type: string | source filter label.
    'source' => 'Source',
    // Type: string | guard filter label.
    'guard' => 'Guard',
    // Type: string | Request URL column/card label.
    'url' => 'URL',
    // Type: string | Row-action column label ("quick actions").
    'actions' => 'Actions',
    // Type: string | Actor email row label.
    'email' => 'Email',
    // Type: string | Actor class row label.
    'user_type' => 'User Type',
    // Type: string | Changed-field chip column label.
    'changed_fields' => 'Changed fields',
    // Type: string | More-changed-fields overflow chip (:count is a number).
    'changed_fields_more' => '+:count more',
    // Type: string | Identifier column label.
    'id' => 'ID',
    // Type: string | Event name `created` (DIFF kind, vocabulary).
    'created' => 'Created',
    // Type: string | Event name `updated`.
    'updated' => 'Updated',
    // Type: string | Event name `deleted`.
    'deleted' => 'Deleted',
    // Type: string | Event name `restored` (soft deletes).
    'restored' => 'Restored',
    // Type: string | List row action to the detail page.
    'view_detail' => 'View details',
    // Type: string | List row action / tab label to the diff page.
    'diff' => 'Diff',
    // Type: string | Return link to the list page.
    'back_to_list' => 'Back to audit log',
    // Type: string | event summary card heading.
    'event_summary' => 'Event summary',
    // Type: string | user card heading.
    'user_information' => 'User information',
    // Type: string | request card heading.
    'request_information' => 'Request information',
    // Type: string | values card heading.
    'values' => 'Values',
    // Type: string | Metadata card heading.
    'metadata' => 'Metadata',
    // Type: string | raw viewer heading.
    'raw_json' => 'Raw JSON',
    // Type: string | HTTP method row label.
    'http_method' => 'HTTP Method',
    // Type: string | user agent row label.
    'user_agent' => 'User Agent',
    // Type: string | request id row label.
    'request_id' => 'Request ID',
    // Type: string | Pagination landmark label.
    'pagination' => 'Pagination',
    // Type: string | Result count line (:from/:to/:total are numbers).
    'showing_entries' => 'Showing :from to :to of :total entries',
    // Type: string | Previous-page link (text for icon-only control).
    'previous_page' => 'Previous',
    // Type: string | Next-page link (text for icon-only control).
    'next_page' => 'Next',
    // Type: string | Numbered page link accessible name (:page is a number).
    'page_number' => 'Page :page',
    // Type: string | empty-state hint.
    'empty_hint' => 'Try adjusting your search or filters.',
    // Type: string | Dark-mode toggle accessible name (the theming decision).
    'toggle_theme' => 'Toggle dark mode',
    // Type: string | Offcanvas drawer close button accessible name (a
    // keyboard-friendly control).
    'close' => 'Close',

    // ---- Restore control addition set ----
    // ---- The owner deferred flash localization here — the restore
    // ---- form, its confirmation copy and every outcome state are rendered
    // ---- from these keys, so themes contain no hardcoded English. ----

    // Type: string | Detail-page restore panel heading.
    'restore_version' => 'Restore version',
    // Type: string | Explains what the undo reverts and how it is recorded
    // (target + entry, shown before confirmation; owner decision
    // 2026-12-12 "Undo = revert to previous values").
    'restore_intro' => 'This undoes the change captured by audit entry #:id, writing the record back to the values it held before the change, and records a new restored entry.',
    // Type: string | Label for the field list shown before confirmation.
    'restore_affected_fields' => 'Fields that will be reverted to their previous values',
    // Type: string | Warning when the entry lists no field this package may restore.
    'restore_no_fields' => 'No restorable field is available for this entry.',
    // Type: string | Staleness warning (known risk: unintended overwrite of newer edits). Field names never leak; the server-side conflict check is authoritative.
    'restore_stale_warning' => 'This undo runs only while the record still holds the change this entry captured; if it changed again since, the undo is refused and nothing is overwritten.',
    // Type: string | Confirmation phrase input label.
    'restore_confirm_label' => 'Confirmation phrase',
    // Type: string | Instruction naming the exact configured phrase; :phrase is the audit-trail.restore.confirm_phrase value.
    'restore_confirm_help' => 'Type :phrase exactly to confirm. This action changes the record and cannot be undone from this page.',
    // Type: string | Optional comment input label, stored in entry metadata only.
    'restore_comment_label' => 'Comment (optional)',
    // Type: string | Comment input accessible hint (max length mirrors the controller validation).
    'restore_comment_hint' => 'Reason for the restore, recorded with the new audit entry.',
    // Type: string | Submit button label; rides the frozen 'restore' action label (confirmation).
    'restore_confirm_button' => ':restore this version',
    // Type: string | Success flash state (the undo records a new entry).
    'restore_status_success' => 'Change undone: the record was reverted to the values it held before this change, and a new restored entry was recorded.',
    // Type: string | Validation failure state for a missing/mismatched phrase.
    'restore_status_invalid' => 'The confirmation phrase does not match. Type the exact phrase required to restore this version.',
    // Type: string | Conflict state (concurrent change refused).
    'restore_status_conflict' => 'The record changed again since this entry was captured, so the undo was refused. Nothing was overwritten.',
    // Type: string | Missing-record state (HTTP 404 outcome).
    'restore_status_missing' => 'The audited record no longer exists; nothing was restored.',
    // Type: string | Generic refusal state (feature disabled, non-restorable entry, unresolvable model). Deliberately vague — no config or ability detail is echoed (a deliberate rule).
    'restore_status_refused' => 'This version could not be restored; nothing was changed.',

    // ---- Deletion rollback set (owner decision 2026-12-12, "please add
    // ---- rollback option button(do not use create or if delete is not soft
    // ---- delete no need)"). A `deleted` entry rolls back the deletion, not
    // ---- a captured field version, so it needs its own copy; the phrase
    // ---- input, comment and every outcome state above are reused unchanged
    // ---- (confirmation is one flow, not two). ----

    // Type: string | List-row control label; links to the detail page's rollback panel, which holds the single confirmation flow.
    'rollback' => 'Rollback',
    // Type: string | Detail-page panel heading for the un-delete variant.
    'rollback_delete' => 'Rollback delete',
    // Type: string | Explains what an un-delete applies and how it is recorded (entry).
    'restore_deleted_intro' => 'This un-deletes the record that audit entry #:id recorded as deleted, and records a new restored entry.',
    // Type: string | Scope statement: an un-delete never rewrites field values, so the operator is not led to expect a version rollback.
    'restore_deleted_scope' => 'The record returns with the values it holds now; no captured field value is rewritten by an un-delete.',
    // Type: string | Staleness warning for the un-delete variant (mirrors restore_stale_warning; the server-side conflict check stays authoritative).
    'rollback_stale_warning' => 'If the record was already recovered, or deleted again since this entry was captured, the rollback is refused and nothing is changed.',
    // Type: string | Submit button label; rides the 'rollback' label above (confirmation).
    'rollback_confirm_button' => ':rollback this deletion',

    // ---- Export control addition set ----
    // ---- The list-page export form and its states render from these
    // ---- keys, so themes contain no hardcoded English. The action label
    // ---- itself rides the frozen 'export' key above. ----

    // Type: string | Export form accessible name.
    'export_form' => 'Export audit log entries',
    // Type: string | Format picker label (only the enabled CSV/JSON options render).
    'export_format' => 'Format',
    // Type: string | Empty state: the current filter matches nothing, so no export is offered.
    'export_empty' => 'Nothing to export: no entries match the current filters.',

    // ---- Model history addition set (the `/model/{type}/{id}` route) ----
    // ---- The record-scoped history page renders its heading, resolved
    // ---- type line and empty state from these keys, so neither theme hardcodes
    // ---- English. :model is the class basename and :id the record key — both
    // ---- already safe, because the controller 404s an unresolved or non-audited
    // ---- type before these are ever reached. ----

    // Type: string | Page title / breadcrumb label for one record's history.
    'model_history' => 'Model history',
    // Type: string | Record-history heading (:model = class basename, :id = record key).
    'model_history_heading' => 'History for :model #:id',
    // Type: string | Label for the resolved audited-type line shown under the heading.
    'model_history_type' => 'Audited type',
    // Type: string | Record-scoped empty state: the type is audited but this
    // record has no entries yet — including a record that has since been deleted.
    'model_history_empty' => 'No audit history has been recorded for this record yet.',

    // ---- User activity addition set (the
    // ---- `/user/{id}/audit-activity` concept). The actor-scoped
    // ---- activity page renders its heading, identity line and empty state
    // ---- from these keys, so neither theme hardcodes English. :user is the
    // ---- cached display name of the identity's most recent entry (still
    // ---- usable after the user is deleted) or `#id` when no cached name
    // ---- exists; the controller resolves the type before these are reached,
    // ---- so an unknown identity never reaches them. ----

    // Type: string | Page title / breadcrumb label for one actor's activity.
    'user_activity' => 'User activity',
    // Type: string | Actor-activity heading (:user = cached display name or #id).
    'user_activity_heading' => 'Activity for :user',
    // Type: string | Label for the resolved actor-type line shown under the heading.
    'user_activity_type' => 'Actor type',
    // Type: string | Label for the optional guard narrowing shown under the heading.
    'user_activity_guard' => 'Guard',
    // Type: string | Actor-scoped empty state: this identity has no entries (or none
    // match the search) — including an identity whose user has since been deleted.
    'user_activity_empty' => 'No audit activity has been recorded for this user yet.',

    // ---- Timeline addition set (timeline view, v1.2). The
    // ---- opt-in chronological view of one record's history renders from these
    // ---- keys, so neither theme hardcodes English. The record heading reuses
    // ---- 'model_history_heading' above — the timeline is a view mode of the
    // ---- model-history route, not a second page — and the direction control
    // ---- reuses 'sort' with the frozen 'sort_newest'/'sort_oldest' options.

    // Type: string | Page title / breadcrumb label for the chronological view.
    'timeline' => 'Timeline',
    // Type: string | View-mode switch group label (announced, visually hidden).
    'view_mode' => 'View',
    // Type: string | Switch option back to the tabular history (default).
    'view_table' => 'Table view',
    // Type: string | Switch option into the chronological timeline.
    'view_timeline' => 'Timeline view',
    // Type: string | Day-group entry count (:count is the number of entries that day).
    'timeline_day_count' => ':count entry|:count entries',
    // Type: string | Timeline empty state: the record has no entries to place on the
    // timeline (or none match the search) — same 200 empty state as the table view.
    'timeline_empty' => 'No timeline entries have been recorded for this record yet.',

    // ---- Version comparison addition set (compare two versions,
    // ----, v1.2). The two-version comparison view mode
    // ---- of the model-history route (`?view=compare`) renders from these keys,
    // ---- so neither theme hardcodes English. The record heading reuses
    // ---- 'model_history_heading' above and the version labels reuse the frozen
    // ---- event vocabulary ('created'/'updated'/'deleted'/'restored') plus
    // ---- 'unknown'; the diff table reuses 'field'/'change'/'old_value'/
    // ---- 'new_value'/'change_kind'/'show_full_value' so the comparison matches
    // ---- the normal diff view exactly.

    // Type: string | Page title / breadcrumb label for the comparison view.
    'compare' => 'Compare versions',
    // Type: string | Switch option into the two-version comparison.
    'view_compare' => 'Compare view',
    // Type: string | Version-picker panel heading.
    'compare_picker' => 'Select two versions',
    // Type: string | Label for the first version select.
    'compare_first' => 'First version',
    // Type: string | Label for the second version select.
    'compare_second' => 'Second version',
    // Type: string | Version-picker submit button.
    'compare_submit' => 'Compare',
    // Type: string | Prompt shown before two versions are chosen (200, not an error).
    'compare_select_prompt' => 'Choose two versions of this record to compare the values each one captured.',
    // Type: string | State when the record has fewer than two versions to compare.
    'compare_few_versions' => 'This record does not have two versions to compare yet.',
    // Type: string | Result state when the two selected versions are identical.
    'compare_no_difference' => 'The two selected versions have no visible differences.',
    // Type: string | Clarifies the comparison scope (known risk: non-adjacent
    // versions mistaken for a direct transition).
    'compare_note' => 'The comparison reflects the values each selected version captured. Changes made by entries between them are included in the result, not listed as separate steps.',
    // Type: string | Label for the earlier ("old") side of the comparison.
    'compare_base' => 'Base version',
    // Type: string | Label for the later ("new") side of the comparison.
    'compare_target' => 'Target version',
    // Type: string | Comparison result table panel heading.
    'compare_differences' => 'Field differences',
    // Type: string | Accessible caption for the comparison table (:from/:to are version numbers).
    'compare_caption' => 'Field differences from version :from to version :to',

    // ---- Analytics addition set (widgets, bulk change
    // ---- detection, anomaly rules, v2.0). The optional,
    // ---- disabled-by-default analytics page renders from these keys, so
    // ---- neither theme hardcodes English. The explanation sentences are the
    // ---- "explainable" contract: they state the plain counter rule and
    // ---- its exact parameters, and deliberately claim no SIEM, no real-time
    // ---- streaming and no machine learning (out-of-scope). Widget column
    // ---- headers reuse 'user'/'email'/'model'/'date'/'event'/'ip_address'
    // ---- above; only the aggregate counter label is new.

    // Type: string | Aggregate counter column header shared by the analytics widgets.
    'count' => 'Count',
    // Type: string | Page title / breadcrumb label for the analytics page.
    'analytics' => 'Analytics',
    // Type: string | Resolved analysis window line (:from/:to are Y-m-d dates).
    'analytics_window' => 'Analysis window: :from to :to',
    // Type: string | Accessible label for the bounded-window GET toolbar form.
    'analytics_window_form' => 'Choose the analysis window',
    // Type: string | Whole-page empty state: the window holds no entries at all.
    'analytics_empty' => 'No audit activity has been recorded in the selected window.',
    // Type: string | Widget heading: most active users.
    'analytics_active_users' => 'Most active users',
    // Type: string | Widget heading: most changed models.
    'analytics_changed_models' => 'Most changed models',
    // Type: string | Widget heading: changes per calendar day.
    'analytics_changes_per_day' => 'Changes per day',
    // Type: string | Widget heading: failed events (configurable name patterns).
    'analytics_failed_events' => 'Failed events',
    // Type: string | Widget heading: top IP addresses.
    'analytics_top_ips' => 'Top IP addresses',
    // Type: string | Per-widget empty line: the window holds no rows for this widget.
    'analytics_widget_empty' => 'No entries in the selected window.',
    // Type: string | Failed-events total line (:count is the matched entry total).
    'analytics_failed_total' => ':count matching entries in the selected window.',
    // Type: string | Signals panel heading.
    'analytics_signals' => 'Anomaly signals',
    // Type: string | Signals panel state while every anomaly rule is disabled (default).
    'analytics_no_signals' => 'No anomaly rules are enabled. Enable them in the audit-trail analytics configuration.',
    // Type: string | Explicit "nothing matched" line for an ENABLED rule with zero hits,
    // so an enabled rule is never invisible.
    'analytics_signal_none' => 'Nothing matched this rule in the selected window.',
    // Type: string | Accessible caption for the bounded sample-rows table of a signal.
    'analytics_signal_samples' => 'Sample matched entries',
    // Type: string | Rule label: unusual IP address.
    'anomaly_unusual_ip' => 'Unusual IP address',
    // Type: string | Explanation for unusual IP (:days = configured lookback_days).
    'anomaly_unusual_ip_explanation' => 'Entries from IP addresses the same user was not seen using during the previous :days days.',
    // Type: string | Rule label: unusual time of activity.
    'anomaly_unusual_time' => 'Unusual time of activity',
    // Type: string | Explanation for unusual time (:from/:to = configured quiet-hours HH:MM).
    'anomaly_unusual_time_explanation' => 'Entries recorded between :from and :to, the configured quiet hours.',
    // Type: string | Rule label: unusual change volume (+ bulk changes).
    'anomaly_unusual_volume' => 'Unusual change volume',
    // Type: string | Explanation for unusual volume (:threshold = configured minimum entries).
    'anomaly_unusual_volume_explanation' => 'Users with at least :threshold entries inside the selected window.',
    // Type: string | Rule label: unusual behavior.
    'anomaly_unusual_behavior' => 'Unusual behavior',
    // Type: string | Explanation for unusual behavior (:days = configured lookback_days).
    'anomaly_unusual_behavior_explanation' => 'Entries where a user performed an event on a model they were not seen performing it on during the previous :days days.',

    // ---- Annotations addition set (audit comments,
    // ---- audit tags, v2.0). The theme-neutral
    // ---- <x-audit-trail::audit.annotations> component renders from these keys
    // ---- so neither theme hardcodes English (theming.md). Author
    // ---- attribution reuses 'unknown' above when a comment carries no resolved
    // ---- display name; the timestamp is printed verbatim from the record.

    // Type: string | Landmark heading for the whole annotation region.
    'annotations' => 'Annotations',
    // Type: string | Comments sub-panel heading.
    'comments' => 'Comments',
    // Type: string | Tags sub-panel heading.
    'tags' => 'Tags',
    // Type: string | Comments empty state.
    'no_comments' => 'No comments have been added to this entry yet.',
    // Type: string | Tags empty state.
    'no_tags' => 'No tags have been attached to this entry yet.',
    // Type: string | Comment author + timestamp attribution line (:user is the
    // resolved display name or 'unknown', :date the created_at value).
    'comment_by' => 'Added by :user on :date',
];
