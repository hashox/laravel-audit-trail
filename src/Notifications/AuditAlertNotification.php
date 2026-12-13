<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Notifications;

use Hashox\AuditTrail\Contracts\AlertDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one queued delivery vehicle for every audit alert
 *
 *
 * Two design rules drive this class:
 *
 * 1. **It carries data, never credentials.** The constructor takes the
 * already-masked alert payload built by
 * {@see \Hashox\AuditTrail\Listeners\AuditAlertListener} plus the NAMES of
 * the channels to deliver to. Endpoint URLs, auth headers and mail
 * recipients for the webhook family are re-read from
 * `audit-trail.alerts.channels` at delivery time, because this object is
 * serialized into the queue payload and, on exhaustion, into
 * `failed_jobs` — neither may ever hold a token (a deliberate safeguard). Mail
 * recipients ride the framework's own on-demand notifiable, which is the
 * standard Laravel behavior for `Notification::route('mail', …)`.
 *
 * 2. **Delivery is always queued** (`ShouldQueue`), so `via()` resolving, the
 * outbound HTTP call and the mailer all happen on a worker.
 * {@see \Illuminate\Notifications\NotificationSender} splits one job per
 * channel, so a dead webhook endpoint retries on its own budget and can
 * neither delay nor duplicate the mail delivery.
 *
 * Retry/terminal-failure semantics mirror the queue decision for delivery
 * instead of storage: `$tries`/`$backoff`/`$timeout` are read from the config
 * snapshot taken at CAPTURE time (so a later config change cannot alter an
 * in-flight alert's contract), the worker consumes the budget, and
 * {@see self::failed} is the single terminal report. The report is
 * secret-free by construction — it names the channels and the failure class,
 * never the endpoint, the headers or the response body.
 *
 * `via()` returns the framework's own `mail` channel for mail-driver channels
 * and {@see AlertDispatcher::class} for the rest; the provider registers that
 * interface name as a custom channel creator resolving through the container,
 * so the interface doubles as the channel and one binding swap replaces all
 * HTTP delivery (the public-API decision).
 *
 * @internal Implementation detail per (src/Notifications/*). The
 * Public surface is the `audit-trail.alerts.*` config keys and the
 * {@see AlertDispatcher} contract, not this class.
 */
final class AuditAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Channel `driver` values delivered by {@see AlertDispatcher} (an HTTP
     * POST each, with a driver-specific body shape). Everything else — today
     * only `mail` — is routed to a framework channel by name.
     */
    public const HTTP_DRIVERS = ['webhook', 'slack', 'discord'];

    /**
     * Stable discriminator so a receiving system can tell an audit alert from
     * any other webhook it consumes.
     */
    public const PAYLOAD_TYPE = 'audit-trail.alert';

    /**
     * Retry-budget knobs read by {@see \Illuminate\Notifications\SendQueuedNotifications}.
     * `$afterCommit` is assigned in the constructor, never re-declared:
     * Illuminate\Bus\Queueable already declares it untyped and a typed
     * re-declaration is a fatal composition conflict (lesson).
     */
    public ?int $tries;

    public ?int $timeout;

    /**
     * Per-attempt backoff seconds; union-typed because Illuminate reads
     * `$notification->backoff` when it builds the job payload.
     */
    public int|array|null $backoff = null;

    /**
     * @param  array<string, mixed>  $alert  masked, tenant-safe payload (immutable)
     * @param  list<string>  $channels  configured `alerts.channels` NAMES to deliver to
     * @param  list<string>  $mailTo  mail recipients, resolved at capture time
     */
    public function __construct(
        public readonly array $alert,
        public readonly array $channels = [],
        public readonly array $mailTo = [],
        ?int $tries = null,
        int|array|null $backoff = null,
        ?int $timeout = null,
    ) {
        // The queue decision's row 3 applied to delivery: never enqueue an alert for a
        // business mutation that is still rolled back.
        $this->afterCommit = true;
        $this->tries = $tries;
        $this->backoff = $backoff;
        $this->timeout = $timeout;
    }

    /**
     * Channels to deliver through. Empty means "nothing configured survived"
     * and Laravel then skips the notification entirely — a rule pointing at a
     * missing or unusable channel name silently delivers nothing rather than
     * falling back to some default channel (fail-closed).
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $via = [];

        if ($this->mailRecipients() !== []) {
            $via[] = 'mail';
        }

        if ($this->deliveryChannels() !== []) {
            // Registered by the provider as a custom channel creator, so the
            // bound AlertDispatcher implementation owns webhook/Slack/Discord.
            $via[] = AlertDispatcher::class;
        }

        return $via;
    }

    /**
     * The configured channels this alert must POST, keyed by name. A channel
     * is dropped when it is unknown, has an unrecognized driver, or has no
     * usable `url` — never guessed.
     *
     * @return array<string, array<string, mixed>>
     */
    public function deliveryChannels(): array
    {
        $resolved = [];

        foreach ($this->configuredChannels() as $name => $config) {
            $driver = strtolower(trim((string) ($config['driver'] ?? '')));

            if (! in_array($driver, self::HTTP_DRIVERS, true)) {
                continue;
            }

            $url = $config['url'] ?? null;

            if (! is_string($url) || trim($url) === '' || ! $this->isHttpUrl(trim($url))) {
                continue;
            }

            $resolved[$name] = [...$config, 'driver' => $driver, 'url' => trim($url)];
        }

        return $resolved;
    }

    /**
     * Mail recipients across every mail-driver channel this alert targets.
     *
     * @return list<string>
     */
    public function mailRecipients(): array
    {
        $recipients = $this->mailTo;

        if ($recipients !== []) {
            return $recipients;
        }

        // Defensive re-read: an alert dispatched before this class carried the
        // resolved list still delivers to whoever the config names now.
        $resolved = [];

        foreach ($this->configuredChannels() as $config) {
            if (strtolower(trim((string) ($config['driver'] ?? ''))) !== 'mail') {
                continue;
            }

            foreach ((array) ($config['to'] ?? []) as $address) {
                if (is_string($address) && trim($address) !== '') {
                    $resolved[] = trim($address);
                }
            }
        }

        return array_values(array_unique($resolved));
    }

    /**
     * One-line human summary shared by the mail body, the Slack block and the
     * Discord message. Built from the masked payload only — field NAMES and
     * the event/subject identity, never a raw value.
     */
    public function summary(): string
    {
        $event = (string) ($this->alert['event'] ?? 'unknown');
        $type = (string) ($this->alert['auditable_type'] ?? 'unknown');
        $id = (string) ($this->alert['auditable_id'] ?? '');
        $fields = $this->alert['changed_fields'] ?? [];

        $summary = sprintf('[audit-trail] %s on %s%s', $event, $this->shortName($type), $id !== '' ? ' #' . $id : '');

        if (is_array($fields) && $fields !== []) {
            $summary .= ' (' . implode(', ', array_map(strval(...), array_slice($fields, 0, 10))) . ')';
        }

        return $summary;
    }

    /**
     * The framework mail representation ("email alerts"). Deliberately
     * a plain {@see MailMessage}: no package Blade template, so publishing
     * nothing is required and a host that publishes `vendor/notifications`
     * keeps full control of the look.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage())
            ->subject($this->mailSubject())
            ->greeting('Audit alert')
            ->line($this->summary());

        foreach ($this->mailLines() as $line) {
            $message->line($line);
        }

        return $message;
    }

    /**
     * Mail subject: the per-channel `subject` override when set, else the
     * summary. Not localized (a bounded decision): alert mail is an
     * operator-facing transport, not part of the published dashboard string
     * set, so it stays out of `audit-trail::messages.*`.
     */
    public function mailSubject(): string
    {
        foreach ($this->configuredChannels() as $config) {
            if (strtolower(trim((string) ($config['driver'] ?? ''))) !== 'mail') {
                continue;
            }

            $subject = $config['subject'] ?? null;

            if (is_string($subject) && trim($subject) !== '') {
                return trim($subject);
            }
        }

        return $this->summary();
    }

    /**
     * Terminal failure — exactly one report per lost alert, with the queue
     * decision applied to delivery. Invoked by
     * {@see \Illuminate\Notifications\SendQueuedNotifications::failed()}.
     *
     * Never throws (the "reporting itself must not throw" rule) and never
     * carries a URL, header, token or response body: only the channel names,
     * the failure class and the audit identity already present in the masked
     * payload.
     */
    public function failed(?Throwable $exception): void
    {
        try {
            $channel = config('audit-trail.logging.channel');
            $channel = is_string($channel) && $channel !== '' ? $channel : null;

            $message = sprintf(
                'Audit alert delivery failed permanently for event [%s] on [%s] via channel(s) [%s].',
                (string) ($this->alert['event'] ?? 'unknown'),
                (string) ($this->alert['auditable_type'] ?? 'unknown'),
                implode(', ', $this->channels) ?: 'none',
            );

            $context = [
                'reason' => $exception === null ? null : $exception::class,
                'entry_uuid' => $this->alert['entry_uuid'] ?? null,
                'audit_id' => $this->alert['audit_id'] ?? null,
                'tenant_id' => $this->alert['tenant_id'] ?? null,
            ];

            if ($channel !== null) {
                Log::channel($channel)->error($message, $context);

                return;
            }

            Log::error($message, $context);
        } catch (Throwable) {
            // Reporting is best-effort; the alert outcome is already decided.
        }
    }

    /**
     * Detail lines for the mail body — masked values only, because they come
     * straight from the payload the listener built through the `Audit`
     * presentation seam.
     *
     * @return list<string>
     */
    private function mailLines(): array
    {
        $lines = [];

        $actor = $this->alert['actor'] ?? null;

        if (is_array($actor)) {
            $label = (string) ($actor['name'] ?? $actor['email'] ?? $actor['id'] ?? '');
            $lines[] = $label !== '' ? 'Actor: ' . $label : 'Actor: unknown';
        }

        if (isset($this->alert['occurred_at'])) {
            $lines[] = 'When: ' . (string) $this->alert['occurred_at'];
        }

        if (isset($this->alert['tenant_id']) && $this->alert['tenant_id'] !== null) {
            $lines[] = 'Tenant: ' . (string) $this->alert['tenant_id'];
        }

        $diff = $this->alert['diff'] ?? null;

        if (is_array($diff)) {
            foreach ($diff as $field => $change) {
                if (! is_array($change)) {
                    continue;
                }

                $lines[] = sprintf(
                    '%s: %s → %s',
                    (string) $field,
                    $this->render($change['old'] ?? null),
                    $this->render($change['new'] ?? null),
                );
            }
        }

        return $lines;
    }

    /**
     * Scalar-safe rendering for a mail line: arrays/objects collapse to their
     * JSON shape, null renders as an explicit marker rather than an empty
     * string that would look like a value was removed.
     */
    private function render(mixed $value): string
    {
        if ($value === null) {
            return '(none)';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return $encoded === false ? '(unprintable)' : $encoded;
    }

    /**
     * The live `alerts.channels` map, restricted to the names this alert was
     * dispatched for. Read at delivery time on purpose: the endpoints are
     * secrets and must never have been serialized into the job.
     *
     * @return array<string, array<string, mixed>>
     */
    private function configuredChannels(): array
    {
        /** @var array<array-key, mixed> $configured */
        $configured = (array) config('audit-trail.alerts.channels', []);

        $wanted = $this->channels;
        $resolved = [];

        foreach ($configured as $name => $config) {
            $name = (string) $name;

            if ($wanted !== [] && ! in_array($name, $wanted, true)) {
                continue;
            }

            if (is_array($config)) {
                $resolved[$name] = $config;
            }
        }

        return $resolved;
    }

    /**
     * http/https only. A `file://` or `phar://` endpoint would turn an alert
     * into a local-file read on the worker, so anything else is treated as
     * unusable and the channel is skipped (SEC discipline).
     */
    private function isHttpUrl(string $url): bool
    {
        return str_starts_with($url, 'https://') || str_starts_with($url, 'http://');
    }

    /**
     * Bare class name for readability (`App\Models\Product` → `Product`);
     * morph aliases and non-class values pass through unchanged.
     */
    private function shortName(string $type): string
    {
        $position = strrpos($type, '\\');

        return $position === false ? $type : substr($type, $position + 1);
    }
}
