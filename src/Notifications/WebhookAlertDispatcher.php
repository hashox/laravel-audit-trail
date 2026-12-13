<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Notifications;

use Hashox\AuditTrail\Contracts\AlertDispatcher;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * The default {@see AlertDispatcher} (webhook notifications,
 * Slack/Discord alerts). Bound to the contract by the provider and
 * resolved by Laravel's channel manager as a custom notification channel, so
 * it runs on the queue worker inside
 * {@see \Illuminate\Notifications\SendQueuedNotifications} — never inside the
 * audited business request.
 *
 * Three drivers, one transport. Laravel 12/13 ships no Slack channel and
 * Discord never had one, but all three of HTTP targets are
 * "POST a JSON body to a configured URL", so they share one implementation and
 * differ only in body shape:
 *
 * - `webhook` — the masked alert itself, plus a stable `type` discriminator;
 * - `slack`   — an incoming-webhook payload (`text`, optional `channel`);
 * - `discord` — a webhook message (`content`, optional `username`).
 *
 * `mail` is deliberately NOT handled here: it is routed to the framework's own
 * channel by {@see AuditAlertNotification::via()}, so a host keeps its usual
 * mailer, markdown theme and queue behavior.
 *
 * Credentials are read at delivery time, per channel name, from
 * `audit-trail.alerts.channels` — they are never on the notification and never
 * serialized into the queue payload or `failed_jobs` (a deliberate safeguard). The same
 * rule applies to reporting: every message this class produces names channels
 * and HTTP statuses only, never a URL, a header value or a response body.
 *
 * Failure semantics, deliberately bounded: the queue decision's
 * transient/permanent split classifies SQLSTATEs and has no HTTP analogue
 * worth guessing at, so every undelivered channel consumes the same bounded
 * `alerts.tries` budget with the `alerts.backoff` ladder, and
 * {@see AuditAlertNotification::failed()} emits the single terminal report.
 * Individual attempts are never reported ("no per-retry spam"), which is
 * what keeps a dead endpoint from becoming retry noise. All channels are
 * attempted before throwing, so one unreachable target cannot hide another
 * channel's real failure.
 *
 * @internal Concrete implementation, replaceable per the public-API decision. The Public
 * contract is {@see AlertDispatcher}.
 */
final class WebhookAlertDispatcher implements AlertDispatcher
{
    /**
     * Slack `text` and Discord `content` are hard-capped by those services
     * (Discord rejects anything over 2000 characters outright), so the summary
     * is trimmed to a conservative bound instead of letting the endpoint
     * decide. The webhook driver keeps the full payload — it is the same data
     * the JSON API already exposes.
     */
    private const SLACK_TEXT_LIMIT = 3500;

    private const DISCORD_CONTENT_LIMIT = 1900;

    /**
     * Default outbound timeout when neither the channel nor
     * `alerts.http_timeout` names one. Bounded so a hung endpoint cannot hold
     * a worker slot open indefinitely.
     */
    private const FALLBACK_TIMEOUT = 10;

    public function send(object $notifiable, AuditAlertNotification $notification): void
    {
        $channels = $notification->deliveryChannels();

        if ($channels === []) {
            // Nothing usable was configured; via() would not have named this
            // channel, so this is the defensive floor rather than a failure.
            return;
        }

        $failures = [];

        foreach ($channels as $name => $config) {
            $failure = $this->deliver($name, $config, $notification);

            if ($failure !== null) {
                $failures[] = $failure;
            }
        }

        if ($failures !== []) {
            // Throwing consumes the retry budget; the message is the only
            // thing a terminal report will ever see, so it stays credential-
            // free by construction (channel names + statuses/classes only).
            throw new RuntimeException(sprintf(
                'Audit alert delivery failed for channel(s): %s.',
                implode('; ', $failures),
            ));
        }
    }

    /**
     * POST one channel. Returns a secret-free failure description, or null on
     * a 2xx delivery.
     *
     * @param  array<string, mixed>  $config
     */
    private function deliver(string $name, array $config, AuditAlertNotification $notification): ?string
    {
        $url = (string) $config['url'];

        try {
            $response = $this->request($config)
                ->post($url, $this->body((string) $config['driver'], $config, $notification));
        } catch (Throwable $failure) {
            // Transport-level failure (DNS, refused connection, TLS, timeout).
            // The exception message can embed the URL, so only its class is
            // reported — the endpoint itself may carry a token in its query.
            return sprintf('%s [%s]', $name, $failure::class);
        }

        if ($response->successful()) {
            return null;
        }

        return sprintf('%s [HTTP %d]', $name, $response->status());
    }

    /**
     * Build the outbound request from the channel config alone: headers are
     * applied verbatim (they are the operator's own credentials, read here and
     * never stored or logged), JSON is the content type, and the timeout is
     * the per-channel override or the package default.
     *
     * @param  array<string, mixed>  $config
     */
    private function request(array $config): \Illuminate\Http\Client\PendingRequest
    {
        $headers = [];

        foreach ((array) ($config['headers'] ?? []) as $header => $value) {
            if (is_string($header) && $header !== '' && is_scalar($value)) {
                $headers[$header] = (string) $value;
            }
        }

        $timeout = $config['timeout'] ?? config('audit-trail.alerts.http_timeout', self::FALLBACK_TIMEOUT);
        $timeout = is_numeric($timeout) && (int) $timeout > 0 ? (int) $timeout : self::FALLBACK_TIMEOUT;

        return Http::asJson()
            ->acceptJson()
            ->timeout($timeout)
            ->withHeaders($headers);
    }

    /**
     * Driver-specific body. Every variant is built from the masked payload the
     * listener already sanitized, so no driver can widen the exposure.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function body(string $driver, array $config, AuditAlertNotification $notification): array
    {
        $alert = $notification->alert;
        $summary = $notification->summary();

        return match ($driver) {
            'slack' => array_filter([
                'text' => $this->truncate($summary, self::SLACK_TEXT_LIMIT),
                'channel' => $this->stringOption($config, 'channel'),
                'username' => $this->stringOption($config, 'username') ?? 'Audit Trail',
            ], static fn (mixed $value): bool => $value !== null),

            'discord' => array_filter([
                'content' => $this->truncate($summary, self::DISCORD_CONTENT_LIMIT),
                'username' => $this->stringOption($config, 'username'),
            ], static fn (mixed $value): bool => $value !== null),

            // webhook: the alert itself, with a stable discriminator so a
            // receiver can ignore anything it does not own.
            default => ['type' => AuditAlertNotification::PAYLOAD_TYPE, ...$alert],
        };
    }

    /**
     * A configured string option, or null when absent/blank (so `array_filter`
     * drops the key rather than sending an empty value the endpoint rejects).
     *
     * @param  array<string, mixed>  $config
     */
    private function stringOption(array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Trim to a service-imposed bound, marking the truncation so a reader
     * never mistakes a clipped summary for a complete one.
     */
    private function truncate(string $text, int $limit): string
    {
        if (strlen($text) <= $limit) {
            return $text;
        }

        return substr($text, 0, $limit - 1) . '…';
    }
}
