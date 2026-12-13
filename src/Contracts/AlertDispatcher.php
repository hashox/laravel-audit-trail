<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Contracts;

use Hashox\AuditTrail\Notifications\AuditAlertNotification;

/**
 * The alert-delivery seam (webhook notifications,
 * email/Slack/Discord alerts, v1.2).
 *
 * Shape rationale (a bounded decision): this is a **Laravel custom
 * notification channel**, not a bespoke transport interface. The contract is
 * named exactly like every channel Laravel resolves through
 * {@see \Illuminate\Notifications\ChannelManager} — `send($notifiable,
 * $notification)` — because {@see AuditAlertNotification::via()} returns
 * `AlertDispatcher::class` as one of its channel names. The provider
 * registers the interface name as a custom channel creator
 * (`Notification::extend()`), whose callback is
 * `container->make(AlertDispatcher::class)` — an explicit creator rather than
 * the manager's class-name fallback, because that fallback tests
 * `class_exists()` and an interface is not a class. The single container
 * binding installed by the provider is therefore simultaneously:
 *
 * - the swappable seam the public-API decision requires (a host rebinds the interface and
 * owns delivery entirely — `AuditStorage`/`UserResolver` precedent); and
 * - the reason webhook, Slack and Discord need no third-party channel package
 * (Laravel 12/13 ships no Slack channel, and Discord never had one), while
 * `mail` still rides the framework's own channel untouched.
 *
 * Implementations receive an **already-masked, already-tenant-safe** payload:
 * {@see \Hashox\AuditTrail\Listeners\AuditAlertListener} builds it through the
 * same `Audit` presentation methods the dashboard and the JSON API use, so a
 * channel can never widen the exposure. Channel *credentials* are NOT on
 * the notification — implementations re-read `audit-trail.alerts.channels`
 * by name at delivery time, so no URL, token or header is ever serialized into
 * a queue payload or lands in `failed_jobs` (a deliberate safeguard).
 *
 * Failure contract: an implementation that cannot deliver MUST throw. The
 * notification is queued, so throwing consumes the `alerts.tries` budget with
 * the `alerts.backoff` ladder and produces exactly one terminal report through
 * {@see AuditAlertNotification::failed()} — the queue decision's discipline
 * applied to delivery instead of storage. Swallowing a failure
 * silently is a contract violation: an alert that never arrived must be
 * observable.
 *
 * Public API per (`src/Contracts/*`); adding methods is additive,
 * removal is major-only (the public-API decision).
 */
interface AlertDispatcher
{
    /**
     * Deliver one masked alert to every configured non-mail channel the
     * notification carries.
     *
     * Called once per notification by the framework's channel manager — the
     * implementation owns the per-channel loop, so one dead endpoint is
     * reported together with the rest instead of silently aborting the batch.
     *
     * @param  object  $notifiable  the on-demand recipient the listener routed; meaningful to the `mail` channel only, never a source of audit data
     * @param  AuditAlertNotification  $notification  carries the masked payload and the channel NAMES to deliver to
     *
     * @throws \Throwable when at least one channel could not be delivered (message must carry channel names and status codes only, never URLs, headers or bodies)
     */
    public function send(object $notifiable, AuditAlertNotification $notification): void;
}
