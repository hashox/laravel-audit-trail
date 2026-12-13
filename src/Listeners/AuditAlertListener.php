<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Listeners;

use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Notifications\AuditAlertNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Turns a captured audit entry into a queued alert (webhook
 * notifications, email/Slack/Discord alerts, v1.2).
 *
 * Registered by the provider as the string listener
 * `AuditAlertListener@handle` for the package's `audit-trail.recorded` event —
 * the same container-resolved pattern {@see CustomAuditListener} and the
 * observer use — and only while BOTH `audit-trail.enabled` and
 * `audit-trail.alerts.enabled` are on. With the shipped defaults no listener
 * exists at all, so a default install never even evaluates a rule.
 *
 * Deliberately **synchronous and cheap**. It runs inside the process that
 * captured the entry, and its only jobs are rule matching, payload masking and
 * handing a queued notification to the bus. All outbound I/O — the webhook
 * POST, the mailer — happens on a worker, so a slow or dead endpoint can
 * neither block nor roll back the audited business action. Everything
 * here is additionally wrapped so a listener error can never escape into the
 * host's write path; the same rule {@see CustomAuditListener} follows.
 *
 * Masking is done HERE, in the capturing process, and never on the worker:
 * the payload is built exclusively through the `Audit` presentation
 * methods the dashboard, the diff view and the JSON API use
 * (`changedFieldsView()`, `diffView()`), so excluded names are absent,
 * `hidden_fields` are absent and `masked_fields` arrive already masked —
 * byte-for-byte what an authorized viewer would see. Doing it before
 * queueing also means the mask strategy is resolved while the audited model
 * class is definitely loaded, and that no raw value is ever serialized into a
 * queue payload or `failed_jobs`.
 *
 * Tenant safety (the API-and-tenant decision) is structural, not a filter: this class
 * issues **zero** database queries. It reads only the one {@see Audit} it was
 * handed, so an alert can never carry another tenant's history, and an
 * optional per-rule `tenant` key lets a host scope a rule to specific tenants
 * (a null-tenant record never matches a tenant-restricted rule).
 *
 * @internal Implementation detail (src/Listeners/*). The Public
 * surface is the `audit-trail.alerts.*` config keys and the
 * {@see \Hashox\AuditTrail\Contracts\AlertDispatcher} contract.
 */
final class AuditAlertListener
{
    /**
     * The package event the write seam fires after an entry is handed to
     * storage. A string event (not a class) keeps the trigger a one-line,
     * dependency-free addition to the frozen write seam, and the payload is
     * the in-process {@see Audit} itself — never serialized, because the
     * masked array snapshot below is what travels to the worker, per the queue
     * decision's rule that jobs carry arrays, never models.
     */
    public const EVENT = 'audit-trail.recorded';

    /**
     * Handle one captured entry. Registered as a single-parameter string
     * listener, so Laravel passes the dispatched payload through directly.
     */
    public function handle(Audit $audit): void
    {
        // Re-checked at call time, not only at registration: a runtime flip to
        // false stops alerts immediately, and a stale listener registration
        // can never deliver while the switch is off.
        if (! (bool) config('audit-trail.alerts.enabled', false)) {
            return;
        }

        try {
            $channels = $this->matchingChannels($audit);

            if ($channels === []) {
                return;
            }

            $this->dispatch($audit, $channels);
        } catch (Throwable $failure) {
            // Alerting is strictly additive. A rule typo, an unbound
            // queue connection or a serialization problem is reported once and
            // swallowed — the audit entry is already committed and the business
            // mutation is never punished for an alert.
            $this->reportDispatchFailure($audit, $failure);
        }
    }

    /**
     * The union of channel names every matching rule points at, restricted to
     * channels that are actually configured. Order is preserved and duplicates
     * collapse, so a record matched by three rules produces one alert per
     * channel, never three.
     *
     * @return list<string>
     */
    private function matchingChannels(Audit $audit): array
    {
        /** @var array<array-key, mixed> $rules */
        $rules = (array) config('audit-trail.alerts.rules', []);

        /** @var array<array-key, mixed> $configured */
        $configured = (array) config('audit-trail.alerts.channels', []);

        $channels = [];

        foreach ($rules as $rule) {
            if (! is_array($rule) || ! $this->matches($rule, $audit)) {
                continue;
            }

            foreach ((array) ($rule['channels'] ?? []) as $name) {
                // A rule naming an unconfigured channel delivers nothing —
                // never "all channels" (fail-closed).
                if (is_string($name) && $name !== '' && isset($configured[$name])) {
                    $channels[$name] = true;
                }
            }
        }

        return array_keys($channels);
    }

    /**
     * Intersection semantics: every key a rule declares must match, and a key
     * the rule omits means "any". A completely empty rule therefore matches
     * every captured entry, which is the intended shape for "alert on anything,
     * to these channels".
     *
     * @param  array<string, mixed>  $rule
     */
    private function matches(array $rule, Audit $audit): bool
    {
        if (! $this->matchesList($rule['event'] ?? null, (string) $audit->event)) {
            return false;
        }

        if (! $this->matchesList($rule['model'] ?? null, (string) $audit->auditable_type)) {
            return false;
        }

        if (! $this->matchesList($rule['tenant'] ?? null, $audit->tenant_id)) {
            return false;
        }

        // Field matching uses the STORED changed-field names, not the visible
        // ones: deciding to alert is not an exposure, and a host must be able
        // to trigger on a field it keeps hidden from the dashboard.
        $fields = $rule['fields'] ?? null;

        if (is_array($fields) && $fields !== []) {
            $changed = array_map(strval(...), (array) $audit->changed_fields);
            $wanted = array_map(strval(...), array_values($fields));

            if (array_intersect($wanted, $changed) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * One rule constraint: absent, null, `''`, `'*'` or an empty list all mean
     * "any"; otherwise the record's value must appear in the list. Compared as
     * strings, matching how the values are stored (the tenant
     * case-sensitivity caveat — hosts must configure the value as stored).
     * A record value of null matches only an unrestricted constraint.
     */
    private function matchesList(mixed $constraint, int|string|null $value): bool
    {
        if ($constraint === null || $constraint === '' || $constraint === '*') {
            return true;
        }

        $allowed = is_array($constraint) ? $constraint : [$constraint];

        if ($allowed === [] || in_array('*', $allowed, true)) {
            return true;
        }

        if ($value === null) {
            return false;
        }

        $normalized = array_map(
            static fn (mixed $item): string => is_scalar($item) ? (string) $item : '',
            $allowed,
        );

        return in_array((string) $value, $normalized, true);
    }

    /**
     * Build the masked payload and hand it to the queued notification.
     *
     * @param  list<string>  $channels
     */
    private function dispatch(Audit $audit, array $channels): void
    {
        $notification = new AuditAlertNotification(
            alert: $this->payload($audit),
            channels: $channels,
            mailTo: $this->mailRecipients($channels),
            tries: $this->intOption('alerts.tries', 3, minimum: 1),
            backoff: $this->backoffOption(),
            timeout: $this->nullableIntOption('alerts.timeout'),
        );

        $queue = config('audit-trail.alerts.queue');
        $connection = config('audit-trail.alerts.connection');

        $notification
            ->onQueue(is_string($queue) && trim($queue) !== '' ? trim($queue) : null)
            ->onConnection(is_string($connection) && trim($connection) !== '' ? trim($connection) : null);

        // An on-demand notifiable is the framework's own recipient carrier; it
        // holds mail addresses only and is never a source of audit data. When
        // no mail channel matched, via() omits `mail` and the empty route list
        // is simply unused.
        Notification::route('mail', $notification->mailRecipients())->notify($notification);
    }

    /**
     * The alert payload — the SAME presentation the audit views and the JSON
     * API expose, and nothing more.
     *
     * `changedFieldsView()`/`diffView()` apply the exclusion floor, the hidden
     * floor and `masked_fields` masking; the actor display values were already
     * masked at capture time by the user resolver, so they are passed through
     * as stored. `url`/`ip_address`/`request_id` are present only when the
     * capture toggles allowed them, and the URL was already query-
     * redacted by RequestSource before it was stored.
     *
     * @return array<string, mixed>
     */
    private function payload(Audit $audit): array
    {
        $actor = array_filter([
            'id' => $audit->user_id,
            'type' => $audit->user_type,
            'name' => $audit->user_name,
            'email' => $audit->user_email,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $request = array_filter([
            'method' => $audit->method,
            'url' => $audit->url,
            'ip_address' => $audit->ip_address,
            'request_id' => $audit->request_id,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        return array_filter([
            'event' => (string) $audit->event,
            'auditable_type' => (string) $audit->auditable_type,
            'auditable_id' => (string) $audit->auditable_id,
            'audit_id' => $audit->getKey(),
            'entry_uuid' => $audit->getAttribute('entry_uuid'),
            // The record's OWN tenant, carried so a receiver can route or
            // discard by tenancy. Never resolved from the current request —
            // that would let a worker's context re-label someone else's entry.
            'tenant_id' => $audit->tenant_id,
            'occurred_at' => $audit->created_at?->toIso8601String(),
            'source' => $audit->source,
            'actor' => $actor === [] ? null : $actor,
            'request' => $request === [] ? null : $request,
            'changed_fields' => $audit->changedFieldsView(),
            'diff' => $audit->diffView(),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Recipients across the matched mail-driver channels. Resolved here, in the
     * capturing process, because the framework serializes the on-demand
     * notifiable's routes into the job — addresses are PII the audit row
     * already stores, never credentials, so this is the standard Laravel trade.
     * Webhook URLs and auth headers are deliberately NOT resolved here: the
     * dispatcher re-reads them by channel name at delivery time.
     *
     * @param  list<string>  $channels
     * @return list<string>
     */
    private function mailRecipients(array $channels): array
    {
        /** @var array<array-key, mixed> $configured */
        $configured = (array) config('audit-trail.alerts.channels', []);

        $recipients = [];

        foreach ($channels as $name) {
            $config = $configured[$name] ?? null;

            if (! is_array($config) || strtolower(trim((string) ($config['driver'] ?? ''))) !== 'mail') {
                continue;
            }

            foreach ((array) ($config['to'] ?? []) as $address) {
                if (is_string($address) && trim($address) !== '') {
                    $recipients[] = trim($address);
                }
            }
        }

        return array_values(array_unique($recipients));
    }

    /**
     * Capture-time retry budget, the figure the queue decision says to reuse:
     * read once here
     * so a config change between dispatch and delivery cannot alter an
     * in-flight alert's contract.
     */
    private function intOption(string $key, int $default, int $minimum = 0): ?int
    {
        $value = config('audit-trail.' . $key, $default);

        if (! is_numeric($value)) {
            return $default;
        }

        $value = (int) $value;

        return $value >= $minimum ? $value : $default;
    }

    private function nullableIntOption(string $key): ?int
    {
        $value = config('audit-trail.' . $key);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * The backoff ladder, accepting the same one-int-or-list shape as
     * `queue.backoff` and falling back to the shipped default so a
     * misconfiguration can never produce a zero-delay retry storm.
     *
     * @return list<int>
     */
    private function backoffOption(): array
    {
        $configured = config('audit-trail.alerts.backoff', [10, 60, 300]);

        $values = array_values(array_filter(
            array_map(
                static fn (mixed $value): int => is_numeric($value) ? (int) $value : 0,
                is_array($configured) ? $configured : [$configured],
            ),
            static fn (int $seconds): bool => $seconds > 0,
        ));

        return $values !== [] ? $values : [10, 60, 300];
    }

    /**
     * One secret-free report when the alert could not even be handed to the
     * queue (a worker-side failure is reported by
     * {@see AuditAlertNotification::failed()} instead, so the two never
     * overlap). Routes through the same `logging.channel` seam the queue decision
     * uses, and never throws.
     */
    private function reportDispatchFailure(Audit $audit, Throwable $failure): void
    {
        try {
            $channel = config('audit-trail.logging.channel');
            $channel = is_string($channel) && $channel !== '' ? $channel : null;

            $message = sprintf(
                'Audit alert dispatch failed for event [%s] on [%s].',
                (string) ($audit->event ?? 'unknown'),
                (string) ($audit->auditable_type ?? 'unknown'),
            );

            // Reason is the exception CLASS only: a ConnectionException or a
            // queue-driver message can embed the endpoint URL, and a URL may
            // carry a token in its query string (a deliberate safeguard).
            $context = [
                'reason' => $failure::class,
                'entry_uuid' => $audit->getAttribute('entry_uuid'),
                'audit_id' => $audit->getKey(),
                'tenant_id' => $audit->tenant_id,
            ];

            if ($channel !== null) {
                Log::channel($channel)->error($message, $context);

                return;
            }

            Log::error($message, $context);
        } catch (Throwable) {
            // Reporting is best-effort; the audit entry stands either way.
        }
    }
}
