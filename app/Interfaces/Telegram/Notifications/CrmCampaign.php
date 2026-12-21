<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Notifications;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Identity\Application\ReadCrmDirectory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class CrmCampaign
{
    public const EVENT = 'CrmCampaign';

    public const RATE = 5;

    public function __construct(private AssertCatalogManagementAccess $access) {}

    /** @param  array<int,int>  $contacts */
    public function start(int $actor, string $key, string $audience, string $text, string $action, array $contacts, string $color = 'auto'): int
    {
        $this->access->handle($actor);
        if (! config('telegram_notifications.enabled') || ! config('telegram.sales.enabled')
            || config('queue.default') === 'sync') {
            throw ValidationException::withMessages(['campaignPreview' => 'ارسال گروهی در حال حاضر فعال نیست.']);
        }
        if ($contacts === [] || count($contacts) > ReadCrmDirectory::EXPORT_LIMIT
            || ! in_array($audience, ['filtered', 'all', 'resellers'], true) || trim($text) === '' || mb_strlen($text) > 4096) {
            throw ValidationException::withMessages(['campaignPreview' => 'پیام یا فهرست گیرندگان معتبر نیست.']);
        }

        CampaignMessage::button($action, $color);
        $message = 'v2:'.Crypt::encryptString(json_encode([$text, $action, $color], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $key, $audience, $message, $action, $contacts): int {
            // Serialize simultaneous confirmations, including different tabs of the same operator.
            DB::table('users')->where('id', $actor)->lockForUpdate()->first();
            $existing = DB::table('crm_campaigns')->where('actor_id', $actor)->where('request_key', $key)->value('id');
            if ($existing !== null) {
                return (int) $existing;
            }
            $latest = $this->latest($actor);
            if ($latest !== null && $latest['pending'] > 0 && ! $latest['stopped']) {
                throw ValidationException::withMessages(['campaignPreview' => 'ارسال قبلی هنوز در جریان است.']);
            }

            $now = now();
            $id = (int) DB::table('crm_campaigns')->insertGetId([
                'actor_id' => $actor, 'request_key' => $key, 'audience' => $audience,
                'message' => $message, 'buy' => $action === 'buy_service', 'recipients' => count($contacts),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $rows = [];
            foreach ($contacts as $user => $chat) {
                $rows[] = [
                    'event_key' => self::key($id, $user, $chat),
                    'event_type' => self::EVENT, 'recipient_user_id' => $user,
                    'bot_key' => 'sales', 'state' => 'pending',
                    'available_at' => $now->copy()->addSeconds(intdiv(count($rows), self::RATE)),
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, 100) as $batch) {
                DB::table('telegram_notification_deliveries')->insert($batch);
            }
            DB::afterCommit(static function () use ($id): void {
                try {
                    QueueCrmCampaignBatch::dispatch($id);
                } catch (Throwable) {
                    Log::warning('CRM campaign enqueue interrupted; scheduled recovery retained.', ['campaign_id' => $id]);
                }
            });

            return $id;
        }, 3);
    }

    public function stop(int $actor, int $id): void
    {
        $this->access->handle($actor);
        DB::transaction(function () use ($actor, $id): void {
            $campaign = DB::table('crm_campaigns')->where('actor_id', $actor)->where('id', $id)->lockForUpdate()->first();
            if ($campaign === null) {
                throw new AuthorizationException;
            }
            $cancelled = $this->deliveries($id)->whereIn('state', ['pending', 'processing'])
                ->update(['state' => 'cancelled', 'leased_until' => null, 'updated_at' => now()]);
            if ($cancelled > 0 || $this->deliveries($id)->where('state', 'sending')->exists()) {
                DB::table('crm_campaigns')->where('id', $id)->whereNull('stopped_at')
                    ->update(['stopped_at' => now(), 'updated_at' => now()]);
            }
        }, 3);
    }

    /** @return array{id:int,total:int,pending:int,sent:int,blocked:int,unknown:int,failed:int,cancelled:int,stopped:bool}|null */
    public function latest(int $actor): ?array
    {
        $this->access->handle($actor);
        $campaign = DB::table('crm_campaigns')->where('actor_id', $actor)->latest('id')->first();
        if ($campaign === null) {
            return null;
        }
        $counts = ['pending' => 0, 'sent' => 0, 'blocked' => 0, 'unknown' => 0, 'failed' => 0, 'cancelled' => 0];
        $rows = $this->deliveries((int) $campaign->id)->selectRaw('state, last_failure, count(*) as amount')
            ->groupBy('state', 'last_failure')->get();
        foreach ($rows as $row) {
            $category = match (true) {
                $row->state === 'sent' => 'sent',
                $row->state === 'cancelled' => 'cancelled',
                in_array($row->state, ['pending', 'processing', 'sending'], true) => 'pending',
                $row->last_failure === 'blocked' => 'blocked',
                $row->last_failure === 'delivery_uncertain' => 'unknown',
                default => 'failed',
            };
            $counts[$category] += (int) $row->amount;
        }

        return [...$counts, 'id' => (int) $campaign->id, 'total' => (int) $campaign->recipients, 'stopped' => $campaign->stopped_at !== null];
    }

    /** @return array{string,array|null} */
    public function message(object $row, int $chat): array
    {
        $id = (int) (explode(':', $row->event_key)[1] ?? 0);
        $user = (int) $row->recipient_user_id;
        if ($row->bot_key !== 'sales' || ! hash_equals(self::key($id, $user, $chat), $row->event_key)) {
            throw new NotificationUnavailable('invalid_recipient');
        }
        $campaign = DB::table('crm_campaigns')->where('id', $id)->first();
        if ($campaign === null || $campaign->stopped_at !== null) {
            throw new NotificationUnavailable('campaign_stopped');
        }
        try {
            $directory = app(ReadCrmDirectory::class);
            $actor = (int) $campaign->actor_id;
            $allowed = (in_array($campaign->audience, ['filtered', 'all'], true) && $directory->commercialAccounts($actor, false)->where('users.id', $user)->where('users.is_active', true)->exists())
                || (in_array($campaign->audience, ['resellers', 'all'], true) && $directory->commercialAccounts($actor, true)->where('users.id', $user)->where('users.is_active', true)->exists());
        } catch (AuthorizationException) {
            throw new NotificationUnavailable('not_authorized');
        }
        if (! $allowed) {
            throw new NotificationUnavailable('invalid_recipient');
        }

        if (! str_starts_with($campaign->message, 'v2:')) {
            return [Crypt::decryptString($campaign->message), CampaignMessage::button($campaign->buy ? 'buy_service' : 'none', 'auto')];
        }

        [$text, $action, $color] = json_decode(Crypt::decryptString(substr($campaign->message, 3)), true, flags: JSON_THROW_ON_ERROR);

        return [$text, CampaignMessage::button($action, $color)];
    }

    private function deliveries(int $id): Builder
    {
        return DB::table('telegram_notification_deliveries')->where('event_type', self::EVENT)
            ->where('event_key', 'like', "campaign:{$id}:%");
    }

    private static function key(int $id, int $user, int $chat): string
    {
        return "campaign:{$id}:{$user}:".hash_hmac('sha256', "{$id}:{$user}:{$chat}", (string) config('app.key'));
    }
}
