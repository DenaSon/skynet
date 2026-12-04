<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Notifications;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Identity\Application\ReadCrmInteractions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class CrmPrivateCampaignPilot
{
    public const OWNER_ID = 1;

    public const EVENT = 'CrmPrivateCampaignPilot';

    public const MESSAGE = 'دناگیت: این یک پیام آزمایشی خصوصی از CRM است. هیچ کمپینی برای مشتری‌ها ارسال نشده است.';

    public function __construct(private AssertCatalogManagementAccess $access) {}

    /** @return 'pending'|'existing' */
    public function enqueue(int $actorId): string
    {
        $this->assertOwner($actorId);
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

        $key = self::eventKey($chat);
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
        if ($inserted !== 1) {
            return 'existing';
        }

        $id = (int) DB::table('telegram_notification_deliveries')->where('event_key', $key)->value('id');
        DB::afterCommit(static function () use ($id): void {
            DispatchTelegramNotification::dispatch($id);
        });

        return 'pending';
    }

    public function assertBoundDelivery(int $recipient, string $bot, int $privateChat, string $eventKey): void
    {
        if ($bot !== 'sales' || $privateChat < 1 || ! hash_equals(self::eventKey($privateChat), $eventKey)) {
            throw new NotificationUnavailable('invalid_recipient');
        }
        try {
            $this->assertOwner($recipient);
        } catch (AuthorizationException) {
            throw new NotificationUnavailable('not_authorized');
        }
    }

    private function assertOwner(int $actor): void
    {
        if ($actor !== self::OWNER_ID) {
            throw new AuthorizationException;
        }
        $this->access->handle($actor);
    }

    private static function eventKey(int $chat): string
    {
        return 'crm:private-pilot:account:1:'.hash_hmac('sha256', (string) $chat, (string) config('app.key'));
    }
}
