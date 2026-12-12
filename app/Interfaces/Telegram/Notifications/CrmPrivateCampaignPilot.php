<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Notifications;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Identity\Application\ReadCrmInteractions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final readonly class CrmPrivateCampaignPilot
{
    public const OWNER_ID = 1;

    public const EVENT = 'CrmPrivateCampaignPilot';

    public const MESSAGE = 'دناگیت: این یک پیام آزمایشی خصوصی از CRM است. هیچ کمپینی برای مشتری‌ها ارسال نشده است.';

    public function __construct(private AssertCatalogManagementAccess $access) {}

    public function enqueue(int $actorId, string $requestId, string $text, string $action, string $color = 'auto'): int
    {
        $this->assertOwner($actorId);
        CampaignMessage::button($action, $color);
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 4096
            || ! preg_match('/^[a-zA-Z0-9]{32}$/D', $requestId)) {
            throw new NotificationUnavailable('invalid_preview');
        }
        if (config('telegram_notifications.enabled') !== true || config('telegram.sales.enabled') !== true) {
            throw new NotificationUnavailable('sales_disabled');
        }

        $chat = (int) ReadCrmInteractions::currentContactQuery()
            ->where('telegram_bot_contacts.user_id', self::OWNER_ID)
            ->where('telegram_bot_contacts.delivery_status', 'reachable')
            ->value('telegram_bot_contacts.chat_id');
        if ($chat < 1) {
            throw new NotificationUnavailable('not_started');
        }

        $key = self::eventKey($chat, $requestId);

        return DB::transaction(function () use ($key, $text, $action, $color): int {
            $inserted = DB::table('telegram_notification_deliveries')->insertOrIgnore([
                'event_key' => $key,
                'event_type' => self::EVENT,
                'recipient_user_id' => self::OWNER_ID,
                'bot_key' => 'sales',
                'state' => 'pending',
                'available_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $id = (int) DB::table('telegram_notification_deliveries')->where('event_key', $key)->value('id');
            if ($id < 1) {
                throw new NotificationUnavailable('preview_unavailable');
            }
            if ($inserted === 1) {
                $payload = Crypt::encryptString(json_encode([$key, $text, $action, $color], JSON_THROW_ON_ERROR));
                if (! Cache::put($key, $payload, 900)) {
                    throw new NotificationUnavailable('preview_unavailable');
                }
                DB::afterCommit(static function () use ($id): void {
                    DispatchTelegramNotification::dispatch($id);
                });
            }

            return $id;
        });
    }

    /** @return array{string, array|null} */
    public function message(int $recipient, string $bot, int $privateChat, string $eventKey): array
    {
        $requestId = explode(':', $eventKey)[5] ?? '';
        if ($bot !== 'sales' || $privateChat < 1 || ! hash_equals(self::eventKey($privateChat, $requestId), $eventKey)) {
            throw new NotificationUnavailable('invalid_recipient');
        }
        try {
            $this->assertOwner($recipient);
        } catch (AuthorizationException) {
            throw new NotificationUnavailable('not_authorized');
        }

        // Preserve only the original fixed-message jobs created before rollout.
        if ($requestId === '') {
            return [self::MESSAGE, null];
        }

        $payload = Cache::get($eventKey);
        if (! is_string($payload)) {
            throw new NotificationUnavailable('preview_expired');
        }
        $payload = json_decode(Crypt::decryptString($payload), true, flags: JSON_THROW_ON_ERROR);
        [$key, $text, $action] = $payload;
        if ($key !== $eventKey) {
            throw new NotificationUnavailable('invalid_preview');
        }

        return [$text, CampaignMessage::button($action, $payload[3] ?? 'auto')];
    }

    public function status(int $actorId, int $id): ?object
    {
        $this->assertOwner($actorId);

        return DB::table('telegram_notification_deliveries')
            ->where('id', $id)->where('recipient_user_id', self::OWNER_ID)
            ->where('event_type', self::EVENT)->where('bot_key', 'sales')
            ->first(['state', 'last_failure', 'created_at']);
    }

    private function assertOwner(int $actor): void
    {
        if ($actor !== self::OWNER_ID) {
            throw new AuthorizationException;
        }
        $this->access->handle($actor);
    }

    private static function eventKey(int $chat, string $requestId): string
    {
        $suffix = $requestId === '' ? '' : ':'.$requestId;

        return 'crm:private-pilot:account:1:'.hash_hmac('sha256', $chat.$suffix, (string) config('app.key')).$suffix;
    }
}
