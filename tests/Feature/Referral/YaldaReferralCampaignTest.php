<?php

declare(strict_types=1);

use App\Modules\Billing\Application\ViewWallet;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Onboarding\Application\JoinFromTelegram;
use App\Modules\Referral\Application\GetReferralInvite;
use App\Modules\Referral\Application\GrantReferralReward;
use App\Modules\Referral\Application\YaldaReferralCampaign;
use App\Modules\Referral\Application\YaldaReferralWindow;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\Support\ReferralRewardFixture as Fixture;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('referral', [
        'rewards_enabled' => true, 'reward_tomans' => 30000,
        'max_rewards_per_referrer' => 7, 'rewards_start_at' => '2026-10-26T00:00:00Z',
        'yalda_start_at' => '2026-12-21T12:00:00Z',
    ]);
    $this->travelTo(now()->setDate(2026, 12, 21)->setTime(12, 0));
    Http::preventStrayRequests();
    Queue::fake();
});

function yaldaInvite(User $referrer, ?string $date = null): User
{
    $invitee = Fixture::member();
    DB::table('referrals')->insert([
        'referrer_user_id' => $referrer->id,
        'invited_user_id' => $invitee->id,
        'created_at' => $date ?? now(),
    ]);

    return $invitee;
}

it('previews five new registrations without requiring any purchase and credits exactly once only on explicit approval', function (): void {
    $member = Fixture::member();
    $code = app(GetReferralInvite::class)->handle($member->id)->code;
    for ($i = 0; $i < 4; $i++) {
        app(JoinFromTelegram::class)->handle(991000 + $i, 'Yalda', $code);
    }
    $campaign = app(YaldaReferralCampaign::class);
    expect($campaign->progress($member->id))->toBe(['count' => 4, 'paid' => false])
        ->and($campaign->credit($member->id))->toBeFalse();
    app(JoinFromTelegram::class)->handle(991004, 'Yalda', $code);
    app(JoinFromTelegram::class)->handle(991004, 'Repeat', $code);
    expect(app(GetReferralInvite::class)->handle($member->id)->yaldaCount)->toBe(5)
        ->and(DB::table('sales_orders')->count())->toBe(0);
    $this->artisan('sales:referrals:yalda')->assertSuccessful();
    $this->artisan('sales:referrals:yalda', ['--apply' => true])->assertFailed();
    expect(DB::table('billing_journals')->count())->toBe(0);
    $this->artisan('sales:referrals:yalda', ['--apply' => true, '--max-winners' => '1'])->assertSuccessful();
    $this->artisan('sales:referrals:yalda', ['--apply' => true, '--max-winners' => '1'])->assertSuccessful();
    expect($campaign->credit($member->id))->toBeFalse()
        ->and(app(ViewWallet::class)->handle($member->id)->balanceRials)->toBe(1000000)
        ->and(app(GetReferralInvite::class)->handle($member->id)->earnedRials)->toBe(1000000)
        ->and(DB::table('referral_rewards')->count())->toBe(0)
        ->and(DB::table('billing_topups')->count())->toBe(0)
        ->and(DB::table('billing_journals')->where('kind', 'referral_reward')->count())->toBe(1)
        ->and((int) DB::table('billing_postings')->where('account_code', 'referral_expense')->sum('amount_rials'))->toBe(1000000);
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

it('counts only the exact 48 hour window and currently linked ordinary active members', function (): void {
    $referrer = Fixture::member();
    Role::findOrCreate('reseller', 'web');
    $this->travel(49)->hours();
    yaldaInvite($referrer, '2026-12-21 11:59:59');
    yaldaInvite($referrer, '2026-12-23 12:00:00');
    yaldaInvite($referrer, '2026-12-21 12:00:00');
    yaldaInvite($referrer, '2026-12-23 11:59:59');
    yaldaInvite($referrer, '2026-12-22 12:00:00')->forceFill(['is_active' => false])->save();
    yaldaInvite($referrer, '2026-12-22 12:00:00')->syncRoles(['reseller']);
    yaldaInvite($referrer, '2026-12-22 12:00:00')->telegramAccount()->delete();
    $campaign = app(YaldaReferralCampaign::class);
    expect($campaign->progress($referrer->id))->toBe(['count' => 2, 'paid' => false])
        ->and(app(GetReferralInvite::class)->handle($referrer->id)->yaldaActive)->toBeFalse();
    for ($i = 0; $i < 3; $i++) {
        yaldaInvite($referrer, '2026-12-22 12:00:00');
    }
    expect($campaign->credit($referrer->id))->toBeTrue();
    expect(app(ViewWallet::class)->handle($referrer->id)->balanceRials)->toBe(1000000);
});

it('replaces ordinary purchase rewards only for campaign registrations, including after expiry', function (): void {
    $referrer = Fixture::member();
    $old = yaldaInvite($referrer, '2026-12-21 11:59:59');
    $during = yaldaInvite($referrer);
    expect(app(GrantReferralReward::class)->handle(Fixture::order($old)))->toBeInt();
    $this->travel(49)->hours();
    $after = yaldaInvite($referrer);
    expect(app(GrantReferralReward::class)->handle(Fixture::order($during)))->toBeNull()
        ->and(app(GrantReferralReward::class)->handle(Fixture::order($after)))->toBeInt()
        ->and(DB::table('referral_rewards')->count())->toBe(2)
        ->and(app(ViewWallet::class)->handle($referrer->id)->balanceRials)->toBe(600000);
});

it('fails closed without configuration and does not pay more candidates than explicitly approved', function (): void {
    foreach ([Fixture::member(), Fixture::member()] as $member) {
        for ($i = 0; $i < 5; $i++) {
            yaldaInvite($member);
        }
    }
    $this->artisan('sales:referrals:yalda', ['--apply' => true, '--max-winners' => '1'])->assertFailed();
    expect(DB::table('billing_journals')->count())->toBe(0);
    config()->set('referral.yalda_start_at', 'invalid');
    expect(YaldaReferralWindow::configured())->toBeNull();
    $this->artisan('sales:referrals:yalda', ['--apply' => true, '--max-winners' => '2'])->assertFailed();
    expect(DB::table('billing_journals')->count())->toBe(0);
});


it('rolls back both sides if the Yalda ledger posting fails and allows a safe retry', function (): void {
    $member = Fixture::member();
    for ($i = 0; $i < 5; $i++) {
        yaldaInvite($member);
    }
    DB::unprepared("CREATE TRIGGER fail_yalda BEFORE INSERT ON billing_postings BEGIN SELECT RAISE(ABORT, 'fixture'); END");
    try {
        expect(fn () => app(YaldaReferralCampaign::class)->credit($member->id))->toThrow(QueryException::class);
        expect(DB::table('billing_journals')->count())->toBe(0)
            ->and(DB::table('billing_postings')->count())->toBe(0);
    } finally {
        DB::unprepared('DROP TRIGGER fail_yalda');
    }
    expect(app(YaldaReferralCampaign::class)->credit($member->id))->toBeTrue();
});
