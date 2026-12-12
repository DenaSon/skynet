<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Identity\Application\AuthorizeSubscriptionViewer;
use App\Modules\Identity\Application\ResolveSalesBuyer;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveUserSnapshot;
use App\Support\CriticalOperationLog;
use Closure;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** Shared reseller revocation. No remote ID or credentials accepted from a request. */
final readonly class ManageResellerSubscriptionRevoke
{
    public function __construct(
        private AuthorizeSubscriptionViewer $viewers,
        private ResolveSalesBuyer $buyers,
        private RemnawaveSubscriptionLifecycle $lifecycle,
        private GetSubscriptionLink $links,
    ) {}

    public function enabled(): bool
    {
        return config('telegram.sales.enabled') === true
            && config('telegram.sales.revoke_enabled') === true
            && config('services.remnawave.writes_enabled') === true;
    }

    public function liveEnabled(): bool
    {
        return config('denagate_live.enabled') === true
            && config('denagate_live.revoke_enabled') === true
            && config('services.remnawave.writes_enabled') === true;
    }

    /** Called only after the existing link action verified live usability. */
    public function canOffer(SubscriptionViewer $viewer, int $orderId): bool
    {
        try {
            $this->linked($this->actor($viewer), $orderId);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Read-only eligibility and nonsecret version fence for the confirmation screen. */
    public function authorizeChange(SubscriptionViewer $viewer, int $orderId, ?string $displayedLinkHash = null): string
    {
        $actorId = $this->actor($viewer);
        $binding = $this->linked($actorId, $orderId);
        $before = $this->read($orderId, $binding);
        if ($this->actor($viewer) !== $actorId || $this->linked($actorId, $orderId) != $binding) {
            throw new AuthorizationException;
        }

        if ($displayedLinkHash !== null && ! hash_equals($displayedLinkHash, hash('sha256', $before->subscriptionUrl))) {
            throw ValidationException::withMessages(['subscription' => 'Displayed connection has changed.']);
        }

        return $this->version($binding, $before);
    }

    /** @return 'not_started'|'processing'|'review'|'completed'|'superseded' */
    public function status(SubscriptionViewer $viewer, int $orderId, string $key): string
    {
        $actorId = $this->actor($viewer);
        $this->assertKey($actorId, $orderId, $key, $viewer->channel === 'web' ? 'live' : 'sales');
        $binding = $this->linked($actorId, $orderId, true);
        $state = DB::table('provisioning_operations')
            ->where('subscription_id', $binding->id)->where('idempotency_key', $key)
            ->where('actor_user_id', $actorId)->where('kind', 'revoke')->value('state');

        if ($state === null) {
            return 'not_started';
        }
        if ($binding->last_operation_key !== $key) {
            return 'superseded';
        }

        return match (true) {
            $state === 'completed' && $binding->state === 'active' => 'completed',
            $state === 'reserved' && $binding->state === 'reserved' => 'processing',
            default => 'review',
        };
    }

    /** Caller must consume its one-use private Sales confirmation before invoking this action. */
    public function change(SubscriptionViewer $viewer, int $orderId, string $key, ?string $expectedVersion = null): void
    {
        if ($viewer->channel !== 'telegram') {
            throw new AuthorizationException;
        }

        $this->changeAuthorized(fn (): int => $this->actor($viewer), 'sales', $orderId, $key, $expectedVersion);
    }

    /** Internal queue entry only, after server-side consumption of a verified Live session confirmation. */
    public function changeForLive(int $actorId, int $orderId, string $key, string $expectedVersion): void
    {
        $this->changeAuthorized(function () use ($actorId): int {
            if (! $this->liveEnabled() || ! $this->buyers->isReseller($actorId)) {
                throw new AuthorizationException;
            }

            return $actorId;
        }, 'live', $orderId, $key, $expectedVersion);
    }

    /** @param Closure():int $resolveActor */
    private function changeAuthorized(Closure $resolveActor, string $source, int $orderId, string $key, ?string $expectedVersion): void
    {
        $actorId = $resolveActor();
        $this->assertKey($actorId, $orderId, $key, $source);
        $binding = $this->linked($actorId, $orderId);
        if (DB::table('provisioning_operations')->where('idempotency_key', $key)->exists()) {
            throw ValidationException::withMessages(['subscription' => 'Revocation request already used.']);
        }

        $before = $this->read($orderId, $binding);
        if ($expectedVersion !== null && ! hash_equals($expectedVersion, $this->version($binding, $before))) {
            throw ValidationException::withMessages(['subscription' => 'Revocation confirmation is stale.']);
        }
        $authorize = function () use ($resolveActor, $actorId, $orderId, $binding): void {
            if ($resolveActor() !== $actorId || $this->linked($actorId, $orderId) != $binding) {
                throw new AuthorizationException;
            }
        };
        $authorize();

        try {
            $this->lifecycle->revoke('sales-order:'.$orderId, $key, $actorId, $before, (string) $binding->last_operation_key, $authorize);
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() === 'Remnawave revoke outcome is uncertain; reconciliation required.') {
                CriticalOperationLog::failure('subscription_revoke', 'provider_update', [
                    'user_id' => $actorId, 'order_id' => $orderId,
                ], $exception);
            }

            throw $exception;
        }
    }

    /** Return the fresh link only for the current completed operation and still-authorized reseller. */
    public function result(SubscriptionViewer $viewer, int $orderId, string $key): SubscriptionConnectionDetails
    {
        $actorId = $this->actor($viewer);
        $this->assertKey($actorId, $orderId, $key, $viewer->channel === 'web' ? 'live' : 'sales');
        $binding = $this->completedBinding($actorId, $orderId, $key);
        $link = $this->links->handle($viewer, $orderId);
        if (hash_equals($binding->previous_link_hash, hash('sha256', $link->subscriptionUrl))) {
            throw new RuntimeException('Revocation result no longer verified.');
        }
        if ($this->actor($viewer) !== $actorId || $this->completedBinding($actorId, $orderId, $key) != $binding) {
            throw new AuthorizationException;
        }

        return $link;
    }

    /**
     * Internal operator-only GET reconciliation, not a Bot/UI entry point.
     * Caller must explicitly verify absence of external credential changes.
     */
    public function reconcile(int $operatorId, int $orderId, string $key): void
    {
        $authorize = static function () use ($operatorId): void {
            app(AssertCatalogManagementAccess::class)->handle($operatorId);
        };
        $authorize();
        if ($orderId < 1 || ! preg_match('/\A(?:sales|live):revoke:'.preg_quote((string) $orderId, '/').':[1-9][0-9]*:[a-f0-9]{32}\z/D', $key)) {
            throw ValidationException::withMessages(['subscription' => 'Invalid revocation review.']);
        }
        $this->lifecycle->reconcileRevoke('sales-order:'.$orderId, $key, $authorize);
    }

    private function actor(SubscriptionViewer $viewer): int
    {
        if (($viewer->channel === 'telegram' && ! $this->enabled())
            || ($viewer->channel === 'web' && ! $this->liveEnabled())
            || ! in_array($viewer->channel, ['telegram', 'web'], true)) {
            throw new AuthorizationException;
        }
        $id = $this->viewers->userId($viewer);
        if (($viewer->channel === 'web' && session()->get('denagate_live.user_id') !== $id)
            || ! $this->buyers->isReseller($id)) {
            throw new AuthorizationException;
        }

        return $id;
    }

    private function assertKey(int $actorId, int $orderId, string $key, string $source): void
    {
        if ($orderId < 1 || ! in_array($source, ['sales', 'live'], true)
            || ! preg_match('/\A'.preg_quote($source, '/').':revoke:'.preg_quote((string) $orderId, '/').':'.preg_quote((string) $actorId, '/').':[a-f0-9]{32}\z/D', $key)) {
            throw ValidationException::withMessages(['subscription' => 'Invalid revocation request.']);
        }
    }

    private function version(object $binding, RemnawaveUserSnapshot $remote): string
    {
        return hash('sha256', json_encode([
            $binding->id, $binding->remote_user_id, $binding->last_operation_key,
            $remote->shortUuid, $remote->subscriptionUrl,
        ], JSON_THROW_ON_ERROR));
    }

    private function read(int $orderId, object $binding): RemnawaveUserSnapshot
    {
        try {
            $remote = $this->lifecycle->subscription('sales-order:'.$orderId);
            if ($remote->id !== (int) $binding->remote_user_id || $remote->status !== 'ACTIVE'
                || new DateTimeImmutable($remote->expireAt) <= new DateTimeImmutable('now')
                || ($remote->trafficLimitBytes > 0 && $remote->usedTrafficBytes >= $remote->trafficLimitBytes)) {
                throw new RuntimeException('Subscription is not usable.');
            }

            return $remote;
        } catch (Throwable) {
            throw ValidationException::withMessages(['subscription' => 'Subscription is not eligible for revocation.']);
        }
    }

    private function linked(int $actorId, int $orderId, bool $includePending = false): object
    {
        $row = DB::table('sales_orders as orders')
            ->join('sales_fulfillment_outbox as intent', 'intent.sales_order_id', '=', 'orders.id')
            ->join('provisioning_order_links as links', 'links.sales_order_id', '=', 'orders.id')
            ->join('provisioning_subscriptions as sub', 'sub.id', '=', 'links.provisioning_subscription_id')
            ->where('orders.id', $orderId)
            ->where('orders.buyer_user_id', $actorId)
            ->where('orders.status', 'fulfilled')
            ->whereNotNull('orders.plan_id')
            ->where('intent.state', 'completed')
            ->where('sub.reference', 'sales-order:'.$orderId)
            ->whereIn('sub.state', $includePending ? ['active', 'reserved', 'needs_review'] : ['active'])
            ->whereNotNull('sub.remote_user_id')
            ->select('sub.id', 'sub.remote_user_id', 'sub.last_operation_key', 'sub.state')
            ->first();
        if ($row === null) {
            throw new AuthorizationException;
        }

        return $row;
    }

    private function completedBinding(int $actorId, int $orderId, string $key): object
    {
        $binding = $this->linked($actorId, $orderId);
        $payload = DB::table('provisioning_operations')
            ->where('subscription_id', $binding->id)->where('idempotency_key', $key)
            ->where('actor_user_id', $actorId)->where('kind', 'revoke')->where('state', 'completed')
            ->value('expected_payload');
        $expected = is_string($payload) ? json_decode($payload, true) : null;
        $oldLink = is_array($expected) ? ($expected['previous_link_hash'] ?? null) : null;
        if ($binding->last_operation_key !== $key || ! is_string($oldLink) || preg_match('/\A[a-f0-9]{64}\z/D', $oldLink) !== 1) {
            throw ValidationException::withMessages(['subscription' => 'Revocation result unavailable.']);
        }
        $binding->previous_link_hash = $oldLink;

        return $binding;
    }
}
