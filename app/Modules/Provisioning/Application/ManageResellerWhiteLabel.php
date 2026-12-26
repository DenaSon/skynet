<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AuthorizeSubscriptionViewer;
use App\Modules\Identity\Application\ResolveSalesBuyer;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveApiClientFactory;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveExternalSquadsApi;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveExternalSquadSnapshot;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Shared reseller branding foundation. An uncertain write is never replayed.
 * Only the authenticated, currently active reseller may manage their own squad.
 */
final readonly class ManageResellerWhiteLabel
{
    private const TABLE = 'provisioning_reseller_external_squads';

    public function __construct(
        private AuthorizeSubscriptionViewer $viewers,
        private ResolveSalesBuyer $buyers,
        private RemnawaveApiClientFactory $factory,
        private RemnawaveSubscriptionLifecycle $lifecycle,
    ) {}

    /** @return array{title: ?string, supportUrl: ?string, state: string} */
    public function read(SubscriptionViewer $viewer): array
    {
        $actor = $this->actor($viewer);
        $row = DB::table(self::TABLE)->where('reseller_user_id', $actor)->first();

        return [
            'title' => $row->title ?? null,
            'supportUrl' => $row->support_url ?? null,
            'state' => $row->state ?? 'unconfigured',
        ];
    }

    /** @param array{title: ?string, supportUrl: ?string, state: string} $settings */
    public static function version(array $settings): string
    {
        return hash('sha256', json_encode([$settings['title'], $settings['supportUrl'], $settings['state']], JSON_THROW_ON_ERROR));
    }

    public function validateBranding(?string $title, ?string $supportUrl): void
    {
        RemnawaveExternalSquadSnapshot::validateBranding($title, $supportUrl);
    }

    public function save(SubscriptionViewer $viewer, ?string $title, ?string $supportUrl): void
    {
        if ($viewer->channel !== 'web') {
            throw new AuthorizationException;
        }
        $this->saveAuthorized($viewer, $this->actor($viewer, true), $title, $supportUrl, null);
    }

    public function saveForTelegram(int $telegramId, int $actor, ?string $title, ?string $supportUrl, string $version): void
    {
        $viewer = SubscriptionViewer::telegram($telegramId);
        $this->assertActor($viewer, $actor);
        $this->saveAuthorized($viewer, $actor, $title, $supportUrl, $version);
    }

    private function saveAuthorized(SubscriptionViewer $viewer, int $actor, ?string $title, ?string $supportUrl, ?string $version): void
    {
        $title = $title === '' ? null : $title;
        $supportUrl = $supportUrl === '' ? null : $supportUrl;
        RemnawaveExternalSquadSnapshot::validateBranding($title, $supportUrl);
        $api = $this->api($viewer->channel === 'telegram' ? 8 : null);
        $reservation = (string) Str::uuid();
        $row = DB::transaction(function () use ($actor, $reservation, $title, $supportUrl, $version): object {
            $inserted = DB::table(self::TABLE)->insertOrIgnore([
                'reseller_user_id' => $actor,
                // Random namespace, stored once; cannot collide with a user-selected name.
                'remote_name' => 'dg-wl-'.bin2hex(random_bytes(12)),
                'state' => 'ready',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $row = DB::table(self::TABLE)->where('reseller_user_id', $actor)->lockForUpdate()->first();
            if ($row === null || $row->state !== 'ready') {
                throw new RuntimeException('White-label operation already pending or requires review.');
            }
            if ($version !== null && ! hash_equals($version, self::version([
                'title' => $row->title, 'supportUrl' => $row->support_url,
                'state' => $inserted === 1 ? 'unconfigured' : $row->state,
            ]))) {
                throw new RuntimeException('White-label confirmation is stale.');
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'state' => 'reserved',
                'reservation' => $reservation,
                'pending_title' => $title,
                'pending_support_url' => $supportUrl,
                'expected_headers_hash' => null,
                'updated_at' => now(),
            ]);

            return $row;
        });

        try {
            if ($row->remote_uuid === null) {
                foreach ($api->all() as $existing) {
                    if ($existing->name === $row->remote_name) {
                        throw new RuntimeException('Reserved external squad name already exists.');
                    }
                }
                $this->assertActor($viewer, $actor);
                $this->transition($actor, $reservation, 'reserved', ['state' => 'creating']);
                $created = $api->create($row->remote_name);
                $current = $api->byUuid($created->uuid);
                $this->assertName($current, $row->remote_name);
                $this->assertActor($viewer, $actor);
                $this->transition($actor, $reservation, 'creating', [
                    'remote_uuid' => $current->uuid,
                    'state' => 'reserved',
                ]);
            } else {
                $current = $api->byUuid($row->remote_uuid);
                $this->assertName($current, $row->remote_name);
            }

            $this->assertActor($viewer, $actor);
            if ($current->matchesBranding($title, $supportUrl)) {
                $this->complete($actor, $reservation, 'reserved', $title, $supportUrl);

                return;
            }

            [$add, $remove] = $current->brandingHeaders($title, $supportUrl);
            $expected = $this->headerHash($add, $remove);
            $this->transition($actor, $reservation, 'reserved', [
                'state' => 'updating',
                'expected_headers_hash' => $expected,
            ]);
            $this->assertActor($viewer, $actor);
            $api->updateBranding($current, $title, $supportUrl);
            $verified = $api->byUuid($current->uuid);
            $this->assertName($verified, $row->remote_name);
            if ($this->headerHash($verified->headersAdd, $verified->headersRemove) !== $expected) {
                throw new RuntimeException('External squad update not verified.');
            }
            $this->assertActor($viewer, $actor);
            $this->complete($actor, $reservation, 'updating', $title, $supportUrl);
        } catch (Throwable) {
            // Keep the reservation and expected proof; never issue a second POST/PATCH.
            DB::table(self::TABLE)->where('reseller_user_id', $actor)->where('reservation', $reservation)
                ->whereIn('state', ['reserved', 'creating', 'updating'])
                ->update(['state' => 'needs_review', 'updated_at' => now()]);
            throw new RuntimeException('White-label result requires verification.');
        }
    }

    /**
     * GET-only review of an ambiguous update. An ambiguous create without a
     * verified UUID is intentionally left blocked for an operator.
     */
    public function reconcile(SubscriptionViewer $viewer): void
    {
        $actor = $this->actor($viewer, true);
        $row = DB::table(self::TABLE)->where('reseller_user_id', $actor)->first();
        if ($row === null || $row->state !== 'needs_review' || ! is_string($row->remote_uuid)
            || ! is_string($row->reservation) || ! is_string($row->expected_headers_hash)) {
            throw new RuntimeException('White-label operation requires operator review.');
        }
        try {
            $verified = $this->api()->byUuid($row->remote_uuid);
            $this->assertName($verified, $row->remote_name);
            if (! hash_equals($row->expected_headers_hash, $this->headerHash($verified->headersAdd, $verified->headersRemove))) {
                throw new RuntimeException('External squad update not verified.');
            }
            $this->assertActor($viewer, $actor);
            $this->complete($actor, $row->reservation, 'needs_review', $row->pending_title, $row->pending_support_url);
        } catch (Throwable) {
            throw new RuntimeException('White-label result requires verification.');
        }
    }

    /**
     * Internal paid-order CREATE only. Immutable buyer category and owner come
     * from the claimed order, never current roles or a UI-supplied UUID.
     * Branding is optional: normal fulfillment continues unbranded if it
     * cannot verify the mapping. Recovery must preserve the original intent.
     */
    public function externalSquadForPaidOrder(object $order, ?string $requiredUuid = null): ?string
    {
        if ($order->status !== 'paid' || $order->buyer_category !== 'reseller') {
            if ($requiredUuid !== null) {
                throw new RuntimeException('Original external squad does not belong to a reseller purchase.');
            }

            return null;
        }

        try {
            $row = DB::table(self::TABLE)->where('reseller_user_id', $order->buyer_user_id)->first();
            if ($requiredUuid === null && ($row === null || ($row->title === null && $row->support_url === null
                && $row->state === 'ready'))) {
                return null;
            }

            if ($row === null || $row->state !== 'ready' || ! is_string($row->remote_uuid)
                || ($requiredUuid !== null && $row->remote_uuid !== $requiredUuid)) {
                throw new RuntimeException('External squad mapping is not ready.');
            }

            $remote = $this->api(5)->byUuid($row->remote_uuid);
            $this->assertName($remote, $row->remote_name);
            if (! $remote->matchesBranding($row->title, $row->support_url)
                || ! DB::table(self::TABLE)->where('id', $row->id)
                    ->where('reseller_user_id', $order->buyer_user_id)->where('state', 'ready')
                    ->where('remote_uuid', $row->remote_uuid)->where('remote_name', $row->remote_name)
                    ->where('title', $row->title)->where('support_url', $row->support_url)->exists()) {
                throw new RuntimeException('External squad mapping changed or branding differs.');
            }

            return $remote->uuid;
        } catch (Throwable) {
            if ($requiredUuid !== null) {
                throw new RuntimeException('Original external squad cannot be verified for recovery.');
            }
            // No provider exception, credentials, URL or untrusted data in logs.
            try {
                Log::warning('denagate.white_label.assignment_skipped', ['order_id' => (int) $order->id]);
            } catch (Throwable) {
                // Optional branding diagnostics must not interrupt paid delivery.
            }

            return null;
        }
    }

    /**
     * Read-only single-service eligibility for the later assignment phase.
     * Never infer reseller ownership from current role or overwrite an unrelated squad.
     */
    public function assertAssignmentEligible(SubscriptionViewer $viewer, int $orderId): void
    {
        $actor = $this->actor($viewer);
        $row = DB::table(self::TABLE)->where('reseller_user_id', $actor)->where('state', 'ready')->first();
        $remoteId = $this->ownedRemoteId($actor, $orderId);
        if ($row === null || ! is_string($row->remote_uuid) || $remoteId === null) {
            throw new AuthorizationException;
        }
        try {
            $this->assertName($this->api()->byUuid($row->remote_uuid), $row->remote_name);
            $remote = $this->lifecycle->subscription('sales-order:'.$orderId);
        } catch (Throwable) {
            throw new RuntimeException('External squad membership unavailable.');
        }

        if ($remote->id !== $remoteId || ! $remote->externalSquadKnown
            || ($remote->externalSquadUuid !== null && $remote->externalSquadUuid !== $row->remote_uuid)
            || $this->actor($viewer) !== $actor || $this->ownedRemoteId($actor, $orderId) !== $remoteId
            || ! DB::table(self::TABLE)->where('reseller_user_id', $actor)->where('state', 'ready')->where('remote_uuid', $row->remote_uuid)->exists()) {
            throw new AuthorizationException;
        }
    }

    private function ownedRemoteId(int $actor, int $orderId): ?int
    {
        if ($orderId < 1) {
            return null;
        }
        $id = DB::table('sales_orders as orders')
            ->join('sales_fulfillment_outbox as intent', 'intent.sales_order_id', '=', 'orders.id')
            ->join('provisioning_order_links as links', 'links.sales_order_id', '=', 'orders.id')
            ->join('provisioning_subscriptions as sub', 'sub.id', '=', 'links.provisioning_subscription_id')
            ->where('orders.id', $orderId)
            ->where('orders.buyer_user_id', $actor)
            ->where('orders.buyer_category', 'reseller')
            ->where('orders.status', 'fulfilled')
            ->where('intent.state', 'completed')
            ->where('sub.reference', 'sales-order:'.$orderId)
            ->where('sub.state', 'active')
            ->whereNotNull('sub.remote_user_id')
            ->value('sub.remote_user_id');

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    private function actor(SubscriptionViewer $viewer, bool $write = false): int
    {
        if (! in_array($viewer->channel, ['web', 'telegram'], true)
            || ($viewer->channel === 'web' && config('denagate_live.enabled') !== true)
            || ($viewer->channel === 'telegram' && config('telegram.sales.enabled') !== true)
            || ($write && config('services.remnawave.writes_enabled') !== true)) {
            throw new AuthorizationException;
        }
        $actor = $this->viewers->userId($viewer);
        if (($viewer->channel === 'web' && session()->get('denagate_live.user_id') !== $actor)
            || ! $this->buyers->isReseller($actor)) {
            throw new AuthorizationException;
        }

        return $actor;
    }

    private function assertActor(SubscriptionViewer $viewer, int $actor): void
    {
        if ($this->actor($viewer, true) !== $actor) {
            throw new AuthorizationException;
        }
    }

    private function assertName(RemnawaveExternalSquadSnapshot $remote, string $name): void
    {
        if ($remote->name !== $name) {
            throw new RuntimeException('External squad identity mismatch.');
        }
    }

    /** @param array<string, mixed> $values */
    private function transition(int $actor, string $reservation, string $from, array $values): void
    {
        if (DB::table(self::TABLE)->where('reseller_user_id', $actor)->where('reservation', $reservation)
            ->where('state', $from)->update([...$values, 'updated_at' => now()]) !== 1) {
            throw new RuntimeException('White-label reservation changed.');
        }
    }

    private function complete(int $actor, string $reservation, string $from, ?string $title, ?string $supportUrl): void
    {
        $this->transition($actor, $reservation, $from, [
            'state' => 'ready',
            'title' => $title,
            'support_url' => $supportUrl,
            'pending_title' => null,
            'pending_support_url' => null,
            'expected_headers_hash' => null,
            'reservation' => null,
        ]);
    }

    /**
     * @param  array<string, string>  $add
     * @param  list<string>  $remove
     */
    private function headerHash(array $add, array $remove): string
    {
        ksort($add);
        sort($remove);

        return hash('sha256', json_encode([$add, $remove], JSON_THROW_ON_ERROR));
    }

    private function api(?int $timeoutCap = null): RemnawaveExternalSquadsApi
    {
        return new RemnawaveExternalSquadsApi($this->factory->make($timeoutCap));
    }
}
