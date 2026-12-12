<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Notifications;

use App\Modules\Trial\Application\EndFreeTrial;
use App\Modules\Trial\Application\ReadFreeTrial;
use App\Support\CriticalOperationLog;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Same GET-only scan pattern as paid alerts; only permanent trial claims qualify. */
final readonly class TrialEndMonitor
{
    public function __construct(
        private EndFreeTrial $trials,
        private ReadFreeTrial $reads,
        private TrialWarningNotifications $warnings,
    ) {}

    public function scan(): int
    {
        // New trial admission may be disabled while active trials still
        // require expiry and low-traffic monitoring.
        if (config('telegram_notifications.enabled') !== true
            || config('telegram.sales.enabled') !== true) {
            return 0;
        }
        $ended = 0;
        DB::table('trial_claims as trial')
            ->join('users as owner', 'owner.id', '=', 'trial.user_id')
            // Contact reachability controls warnings, not provider-verified completion.
            ->leftJoin('telegram_bot_contacts as contact', function (JoinClause $join): void {
                $join->on('contact.user_id', '=', 'trial.user_id')
                    ->on('contact.chat_id', '=', 'trial.telegram_user_id')
                    ->where('contact.bot_key', 'sales')->where('contact.delivery_status', 'reachable');
            })
            ->where('trial.state', 'active')->where('owner.is_active', true)
            ->select('trial.id', 'trial.user_id', 'trial.telegram_user_id', 'contact.id as reachable_contact_id')
            ->chunkById(40, function ($rows) use (&$ended): void {
                foreach ($rows as $row) {
                    try {
                        $live = $this->reads->monitorStatus((int) $row->user_id, (int) $row->telegram_user_id);
                        if (! $live->ended()) {
                            if ($row->reachable_contact_id !== null) {
                                $this->warnings->record((int) $row->user_id, $live);
                            }
                        } elseif ($this->trials->handle((int) $row->user_id, (int) $row->telegram_user_id)) {
                            $ended++;
                        }
                    } catch (Throwable $exception) {
                        // An unavailable/mismatched provider or revoked owner is unknown,
                        // never a terminal state. The next scheduled scan can recover.
                        CriticalOperationLog::failure('trial_monitoring', 'provider_read', [
                            'trial_id' => (int) $row->id, 'user_id' => (int) $row->user_id,
                        ], $exception);
                    }
                }
            }, 'trial.id', 'id');

        return $ended;
    }
}
