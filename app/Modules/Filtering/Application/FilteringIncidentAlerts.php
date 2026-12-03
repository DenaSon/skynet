<?php

declare(strict_types=1);

namespace App\Modules\Filtering\Application;

use App\Interfaces\Telegram\Notifications\DispatchTelegramNotification;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Application\SuperAdminTrust;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final readonly class FilteringIncidentAlerts
{
    private const ONLINE_REPEAT_COOLDOWN_MINUTES = 30;

    private const MAX_RECENT_INCIDENTS = 16;

    private const REJECTED_RETRY_MINUTES = 5;

    private const SAFE_REJECTION_REASONS = ['not_authorized', 'missing_credentials', 'source_unavailable', 'filtering_group_not_configured', 'filtering_group_rejected'];

    public function __construct(
        private SuperAdminTrust $trust,
        private ResolveTelegramActor $actors,
    ) {}

    /**
     * Called inside the same SQL transaction as an incident transition.
     * Existing notification deliveries handle retries and leases. This method
     * makes no HTTP request and never sends directly from the monitor.
     */
    public function sync(int $incidentId, string $sourceModule, bool $regionalConfirmed = false): void
    {
        $nodeAlerts = config('filtering.node_monitor_enabled', false) === true
            && config('filtering.node_alerts_enabled', false) === true;
        $regionalAlerts = config('filtering.regional_monitor_enabled', false) === true
            && config('filtering.regional_alerts_enabled', false) === true;
        if (config('telegram_notifications.enabled', false) !== true
            || (! $nodeAlerts && ! $regionalAlerts)
            || ! in_array($sourceModule, ['node', 'regional'], true)) {
            return;
        }

        $incident = DB::table('filtering_incidents')->where('id', $incidentId)
            ->lockForUpdate()->first();
        if ($incident === null || FilteringFoundation::isAdministrativeClosure($incident->affected_modules)) {
            return;
        }

        // Recovery closes the shared incident and may be observed by either
        // scanner. For openings/escalations only the currently enabled source
        // can initiate an alert, and regional probes need two valid rounds.
        $resolved = $incident->state === 'resolved';
        if (! $resolved && (
            ($sourceModule === 'node' && ! $nodeAlerts)
            || ($sourceModule === 'regional' && (! $regionalAlerts || ! $regionalConfirmed))
        )) {
            return;
        }

        $modules = json_decode((string) $incident->affected_modules, true);
        $sourceState = is_array($modules) && is_array($modules[$sourceModule] ?? null)
            ? ($modules[$sourceModule]['state'] ?? null) : null;
        if (! $resolved && ! in_array($sourceState, ['suspicious', 'disrupted'], true)) {
            return;
        }

        $groupChatId = FilteringGroupDestination::chatId();
        if ($groupChatId === null) {
            if ($incident->last_notified_at === null && $incident->opened_at >= now()->subMinutes(3)->toDateTimeString()) {
                Log::warning('Filtering notification group not configured', ['incident_id' => $incidentId]);
            }

            return; // No private-chat fallback.
        }

        // The group outbox, not the legacy queued incident marker, is the
        // delivery authority. Never re-arm a potentially delivered opening.
        $groupOpening = FilteringGroupDestination::eventKey($incidentId, 'open', $groupChatId);
        $opening = DB::table('telegram_notification_deliveries')
            ->where('event_key', $groupOpening)->where('event_type', 'FilteringOpened')->first();
        $openingLive = $opening !== null && in_array($opening->state, ['pending', 'processing', 'sending', 'sent'], true);
        $retryOpening = ! $resolved && $opening !== null && $opening->state === 'unavailable'
            && in_array($opening->last_failure, self::SAFE_REJECTION_REASONS, true)
            && (int) $opening->attempts < (int) config('telegram_notifications.max_attempts', 5)
            && $opening->updated_at <= now()->subMinutes(self::REJECTED_RETRY_MINUTES)->toDateTimeString();

        $kind = null;
        $type = null;
        if (! $resolved && ($opening === null || $retryOpening)) {
            $kind = 'open';
            $type = 'FilteringOpened';
        } elseif ($resolved && $openingLive) {
            $kind = 'recover';
            $type = 'FilteringRecovered';
        } elseif (! $resolved && $openingLive && $sourceState === 'disrupted'
            && (FilteringIncidentNotice::eventState($incident, $opening)
                ?? ($opening->state === 'sent' ? $incident->last_notified_state : null)) === 'suspicious') {
            $kind = 'escalate';
            $type = 'FilteringEscalated';
        }
        if ($kind === null) {
            return;
        }
        $key = FilteringGroupDestination::eventKey($incidentId, $kind, $groupChatId);
        if (! $retryOpening && $kind !== 'open'
            && DB::table('telegram_notification_deliveries')->where('event_key', $key)->exists()) {
            return;
        }

        // Send low-activity warnings at any hour, subject only to repeat-alert cooldown.
        if ($kind === 'open' && $sourceModule === 'node' && $this->deferOnlineOnlyOpening($incident)) {
            return;
        }

        // The existing delivery table requires a real user FK. Use one
        // currently authorized root as the delivery sponsor, never as the
        // destination. Group notices are one-per-event, not one-per-root.
        $recipientUserId = null;
        foreach ($this->trust->allowedTelegramIds() as $telegramId) {
            $actor = $this->actors->handle((int) $telegramId);
            if ($actor !== null && $actor->canManageRoles()) {
                $recipientUserId = $actor->userId;
                break;
            }
        }
        if ($recipientUserId === null) {
            if ($incident->opened_at >= now()->subMinutes(3)->toDateTimeString() || $resolved) {
                Log::warning('Filtering notification sponsor unavailable', ['incident_id' => $incidentId, 'event_type' => $type]);
            }

            return;
        }

        $values = [
            'recipient_user_id' => $recipientUserId,
            'bot_key' => 'admin',
            'state' => 'pending',
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if ($retryOpening) {
            // A known rejection did not deliver the message. Refresh the
            // event-time evidence and sponsor on the same unique intent.
            $inserted = DB::table('telegram_notification_deliveries')
                ->where('id', $opening->id)->where('state', 'unavailable')
                ->where('last_failure', $opening->last_failure)
                ->update([...$values, 'last_failure' => null, 'leased_until' => null]);
        } else {
            $inserted = DB::table('telegram_notification_deliveries')->insertOrIgnore([
                ...$values, 'event_key' => $key, 'event_type' => $type,
            ]);
        }
        if ($inserted === 1) {
            $deliveryId = (int) DB::table('telegram_notification_deliveries')
                ->where('event_key', $key)->value('id');
            DB::afterCommit(static function () use ($deliveryId): void {
                try {
                    DispatchTelegramNotification::dispatch($deliveryId);
                } catch (\Throwable $error) {
                    // The durable outbox remains pending for the existing
                    // minute dispatcher even if the immediate enqueue fails.
                    Log::warning('Filtering notification enqueue failed', [
                        'delivery_id' => $deliveryId, 'exception_type' => class_basename($error),
                    ]);
                }
            });
        }
    }

    /**
     * Suppress only recently delivered repeat online-zero openings.
     * Independent traffic/regional evidence can still notify this incident.
     */
    private function deferOnlineOnlyOpening(object $incident): bool
    {
        $modules = json_decode((string) $incident->affected_modules, true);
        if (! is_array($modules)) {
            return false;
        }
        $causes = $modules['node']['causes'] ?? null;
        if ($causes !== ['online_zero']) {
            return false;
        }

        return $this->recentOnlineOnlyOpeningExists($incident);
    }

    private function recentOnlineOnlyOpeningExists(object $incident): bool
    {
        $groupChatId = FilteringGroupDestination::chatId();
        if ($groupChatId === null) {
            return false;
        }

        $recent = DB::table('filtering_incidents')
            ->where('node_uuid', $incident->node_uuid)
            ->where('id', '!=', $incident->id)
            ->where('opened_at', '>=', now()->subMinutes(self::ONLINE_REPEAT_COOLDOWN_MINUTES))
            ->orderByDesc('opened_at')->limit(self::MAX_RECENT_INCIDENTS)
            ->get(['id', 'opened_at']);

        foreach ($recent as $previous) {
            // A queued, failed or unavailable intent is not proof that an
            // administrator received the opening. Do not hide a new alert.
            if (! DB::table('telegram_notification_deliveries')
                ->where('event_type', 'FilteringOpened')
                ->where('event_key', FilteringGroupDestination::eventKey((int) $previous->id, 'open', $groupChatId))
                ->where('state', 'sent')->exists()) {
                continue;
            }

            // The incident's modules are cleared upon resolution; its opening
            // Node check is the durable evidence of what triggered that alert.
            $check = DB::table('filtering_checks')
                ->where('node_uuid', $incident->node_uuid)
                ->where('module', 'node')
                ->where('observed_at', '<=', $previous->opened_at)
                ->orderByDesc('observed_at')->first(['evidence']);
            $evidence = $check === null ? null : json_decode((string) $check->evidence, true);
            if (is_array($evidence) && ($evidence['causes'] ?? null) === ['online_zero']) {
                return true;
            }
        }

        return false;
    }
}
