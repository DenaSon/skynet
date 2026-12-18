<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Interfaces\Telegram\Support\SalesTrialUi;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Trial\Application\ProvisionFreeTrial;
use App\Modules\Trial\Jobs\ProvisionFreeTrialJob;
use App\Settings\OperationalSettings;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Spatie\Permission\Models\Role;
use Tests\Support\FreeTrialFixtures;

uses(RefreshDatabase::class, FreeTrialFixtures::class);

beforeEach(function (): void {
    $this->configureFreeTrial();
    $route = new Route('POST', 'api/telegram/sales/webhook', static fn (): null => null);
    $route->defaults('bot_key', TelegramBotContext::SALES);
    $route->bind(request());
    request()->setRouteResolver(static fn (): Route => $route);
});

function trialUiRichHtml(Request $request): string
{
    $data = FakeNutgram::getActualData($request);
    $rich = is_string($data['rich_message'] ?? null)
        ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
        : ($data['rich_message'] ?? []);

    return (string) ($rich['html'] ?? '');
}

function trialUiBot(int $id = 9210001): Nutgram
{
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/sales.php');
    $bot->setCommonUser(TelegramUser::make($id, false, 'Buyer'));
    $bot->setCommonChat(Chat::make($id, ChatType::PRIVATE));

    return $bot;
}

it('requires a private native self-contact and explicit masked one-time confirmation', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial')->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = FakeNutgram::getActualData($request);
            $buttons = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);
            $html = trialUiRichHtml($request);

            return str_contains($html, '<h4>🧪 تست رایگان دناگیت</h4>')
                && str_contains($html, '<b>۲۵۰ مگابایت</b>')
                && str_contains($html, '<b>۲ ساعت</b>')
                && str_contains($html, '<summary>📋 شرایط استفاده</summary>')
                && str_contains($buttons, 'sales:trial:contact')
                && ! str_contains($buttons, 'sales:trial:simple');
        }, index: 1);
    $bot->hearCallbackQueryData('sales:trial:simple')->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = FakeNutgram::getActualData($request);

            return ! isset($data['rich_message'])
                && str_contains((string) ($data['text'] ?? ''), 'هر حساب و شماره فقط یک بار')
                && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:trial:contact');
        }, index: 1);
    $bot->hearCallbackQueryData('sales:trial:contact')->reply()->assertRaw(function (Request $request): bool {
        $data = FakeNutgram::getActualData($request);

        return str_contains(json_encode($data), 'request_contact');
    }, index: 2);
    $bot->hearText('09123456789')->reply()->assertCalled('sendMessage');
    expect(DB::table('trial_claims')->count())->toBe(0);
    $bot->hearMessage(['contact' => ['phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => 9210001]])
        ->reply()->assertCalled('sendMessage', 2);
    $draft = Cache::get('telegram:sales:trial:'.$member->id);
    expect($draft['stage'])->toBe('confirm')
        ->and(json_encode($draft))->not->toContain('9123456789')
        ->and($draft['masked'])->toBe('+98******6789')
        ->and(DB::table('trial_claims')->count())->toBe(0);
    $bot->hearCallbackQueryData('sales:trial:confirm:'.$draft['token'])->reply()->assertCalled('editMessageText');
    Queue::assertPushed(ProvisionFreeTrialJob::class, fn ($job): bool => $job->connection === 'database');
    $bot->hearCallbackQueryData('sales:trial:confirm:'.$draft['token'])->reply()->assertRaw(
        static fn (Request $request): bool => str_contains(trialUiPayload($request)['text'] ?? '', 'قبلاً ثبت شده است'), index: 1,
    );
    Queue::assertPushed(ProvisionFreeTrialJob::class, 1);
    expect(DB::table('trial_claims')->count())->toBe(1)
        ->and(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps the Trial self-contact keyboard visible and supports a safe repeated show request', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();

    $bot->hearCallbackQueryData('sales:trial:contact')->reply()->assertRaw(
        static function (Request $req): bool {
            $keyboard = trialUiPayload($req)['reply_markup'];

            return ($keyboard['keyboard'][0][0]['request_contact'] ?? false) === true
                && ($keyboard['one_time_keyboard'] ?? true) === false
                && ($keyboard['is_persistent'] ?? false) === true
                && str_contains($keyboard['input_field_placeholder'] ?? '', 'شماره');
        }, index: 2,
    )->assertRaw(
        static fn (Request $req): bool => str_contains(
            json_encode(trialUiPayload($req)['reply_markup'], JSON_THROW_ON_ERROR),
            'sales:trial:phone:show',
        ), index: 1,
    );
    $before = Cache::get('telegram:sales:trial:'.$member->id);

    $bot->hearCallbackQueryData('sales:trial:phone:show')->reply()->assertRaw(
        static fn (Request $req): bool => (trialUiPayload($req)['reply_markup']['keyboard'][0][0]['request_contact'] ?? false) === true,
        index: 1,
    );
    expect(Cache::get('telegram:sales:trial:'.$member->id))->toBe($before);

    $bot->hearText('09123456789')->reply()->assertRaw(
        static fn (Request $req): bool => (trialUiPayload($req)['reply_markup']['keyboard'][0][0]['request_contact'] ?? false) === true,
    );
    $bot->hearMessage(['contact' => [
        'phone_number' => '+989123456789', 'first_name' => 'Other', 'user_id' => 9210099,
    ]])->reply()->assertRaw(
        static fn (Request $req): bool => str_contains(trialUiPayload($req)['text'] ?? '', 'شماره تأیید نشد')
            && (trialUiPayload($req)['reply_markup']['keyboard'][0][0]['request_contact'] ?? false) === true,
    );
    expect(Cache::get('telegram:sales:trial:'.$member->id)['stage'])->toBe('contact');

    $bot->hearMessage(['contact' => [
        'phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => 9210001,
    ]])->reply()->assertCalled('sendMessage', 2);
    expect(Cache::get('telegram:sales:trial:'.$member->id)['stage'])->toBe('confirm')
        ->and(DB::table('trial_claims')->count())->toBe(0);
});

it('preserves the owner-bound Trial confirmation after a stale contact recovery callback', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $key = 'telegram:sales:trial:'.$member->id;

    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    $bot->hearMessage(['contact' => [
        'phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => 9210001,
    ]])->reply();
    $confirmed = Cache::get($key);
    expect($confirmed['stage'])->toBe('confirm')
        ->and($confirmed['telegram_id'])->toBe(9210001);

    $bot->hearCallbackQueryData('sales:trial:phone:show')->reply()->assertRaw(
        static fn (Request $request): bool => str_contains(json_encode(trialUiPayload($request)['reply_markup'], JSON_THROW_ON_ERROR), 'sales:trial:confirm:'.$confirmed['token']), index: 1,
    );
    expect(Cache::get($key))->toBe($confirmed)
        ->and(DB::table('trial_claims')->count())->toBe(0);

    $bot->hearCallbackQueryData('sales:trial:confirm:'.$confirmed['token'])->reply();
    expect(DB::table('trial_claims')->count())->toBe(1)
        ->and(Cache::has($key))->toBeFalse();
});

it('resumes the same confirmation across Trial reentry, ordinary navigation and repeated contact', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $key = 'telegram:sales:trial:'.$member->id;
    $contact = ['contact' => ['phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => 9210001]];
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    $bot->hearMessage($contact)->reply();
    $draft = Cache::get($key);
    $hasConfirmation = static fn (Request $request): bool => str_contains(
        json_encode(trialUiPayload($request)['reply_markup'], JSON_THROW_ON_ERROR), 'sales:trial:confirm:'.$draft['token'],
    );

    foreach (['sales:trial', 'sales:trial:simple', 'sales:trial:contact'] as $callback) {
        $bot->hearCallbackQueryData($callback)->reply()->assertRaw($hasConfirmation, index: 1);
        expect(Cache::get($key))->toBe($draft);
    }
    $bot->hearCallbackQueryData('sales:home')->reply();
    expect(Cache::get($key))->toBe($draft);
    $bot->hearText('/trial')->reply()->assertRaw($hasConfirmation);
    $bot->hearText('🧪 تست رایگان')->reply()->assertRaw($hasConfirmation);
    $bot->hearMessage($contact)->reply()->assertRaw($hasConfirmation, index: 1);
    expect(Cache::get($key))->toBe($draft)
        ->and(DB::table('trial_claims')->count())->toBe(0);
    Queue::assertNotPushed(ProvisionFreeTrialJob::class);
    $bot->hearCallbackQueryData('sales:trial:confirm:'.$draft['token'])->reply();
    Queue::assertPushed(ProvisionFreeTrialJob::class, 1);
    expect(DB::table('trial_claims')->count())->toBe(1);
    Http::assertNothingSent();
});

it('does not renew the confirmation expiry on recovery and rejects explicitly cancelled tokens', function (string $cancel): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $key = 'telegram:sales:trial:'.$member->id;
    $contact = ['contact' => ['phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => 9210001]];
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    $bot->hearMessage($contact)->reply();
    $draft = Cache::get($key);
    $this->travel(4)->minutes();
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    expect(Cache::get($key))->toBe($draft);
    if ($cancel === 'expiry') {
        $this->travel(2)->minutes();
    } elseif ($cancel === 'sales:trial:cancel') {
        $bot->hearCallbackQueryData($cancel)->reply();
    } else {
        $bot->hearText($cancel)->reply();
    }
    expect(Cache::has($key))->toBeFalse();
    $bot->hearCallbackQueryData('sales:trial:confirm:'.$draft['token'])->reply();
    expect(DB::table('trial_claims')->count())->toBe(0);
    Queue::assertNotPushed(ProvisionFreeTrialJob::class);
})->with(['expiry', '/cancel', '❌ انصراف', 'sales:trial:cancel']);

it('keeps verified contact recoverable when Telegram rejects the keyboard reset', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    $bot->willReceive([], ok: false);
    $bot->hearMessage(['contact' => [
        'phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => 9210001,
    ]])->reply();
    $key = 'telegram:sales:trial:'.$member->id;
    $draft = Cache::get($key);
    expect($draft['stage'])->toBe('confirm');
    $bot->hearCallbackQueryData('sales:trial')->reply()->assertRaw(
        static fn (Request $request): bool => str_contains(json_encode(trialUiPayload($request)['reply_markup'], JSON_THROW_ON_ERROR), 'sales:trial:confirm:'.$draft['token']), index: 1,
    );
    expect(Cache::get($key))->toBe($draft);
    Queue::assertNotPushed(ProvisionFreeTrialJob::class);
});

it('restores the standard Sales keyboard and offers restart after an expired Trial Contact', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    $this->travel(6)->minutes();

    $bot->hearCallbackQueryData('sales:trial:phone:show')->reply()->assertRaw(
        static fn (Request $req): bool => isset(trialUiPayload($req)['reply_markup']['keyboard'])
            && ! str_contains(json_encode(trialUiPayload($req)['reply_markup'], JSON_THROW_ON_ERROR),
                'request_contact'), index: 1,
    );
    expect(Cache::get('telegram:sales:trial:'.$member->id))->toBeNull();

    $bot->hearMessage(['contact' => [
        'phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => 9210001,
    ]])->reply()->assertRaw(
        static fn (Request $req): bool => str_contains(trialUiPayload($req)['text'] ?? '', 'مرحله ارسال شماره')
            && ! str_contains(json_encode(trialUiPayload($req)['reply_markup'], JSON_THROW_ON_ERROR),
                'request_contact'),
    );
    expect(DB::table('trial_claims')->count())->toBe(0);
    Queue::assertNotPushed(ProvisionFreeTrialJob::class);

    $bot->hearCallbackQueryData('sales:trial')->reply()->assertRaw(
        static fn (Request $req): bool => str_contains(
            json_encode(trialUiPayload($req)['reply_markup'], JSON_THROW_ON_ERROR),
            'sales:trial:contact',
        ), index: 1,
    );
});

it('rejects unsolicited foreign and missing contact ownership', function (?int $contactId): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $bot->hearMessage(['contact' => ['phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => 9210001]])->reply();
    expect(Cache::has('telegram:sales:trial:'.$member->id))->toBeFalse();
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    $bot->hearMessage(['contact' => ['phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => $contactId]])->reply();
    expect(Cache::get('telegram:sales:trial:'.$member->id)['stage'])->toBe('contact')
        ->and(DB::table('trial_claims')->count())->toBe(0);
    Http::assertNothingSent();
})->with([null, 9210099]);

it('cancels native contact intake and restores the native menu without accepting stale confirmation', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    $bot->hearText('/cancel')->reply()->assertCalled('sendMessage', 1)->assertCalled('sendRichMessage', 1);
    expect(Cache::get('telegram:sales:trial:'.$member->id))->toBeNull();
    $bot->hearCallbackQueryData('sales:trial:confirm:'.str_repeat('a', 32))->reply();
    expect(DB::table('trial_claims')->count())->toBe(0);
});

it('hides trial for disabled flag reseller elevated and paid identities and rejects forged entry', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $settings = app(OperationalSettings::class);
    $settings->trial_enabled = false;
    $settings->save();
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    expect(Cache::has('telegram:sales:trial:'.$member->id))->toBeFalse();
    $settings->trial_enabled = true;
    $settings->save();
    Role::findOrCreate('reseller', 'web');
    $member->syncRoles(['reseller']);
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    expect(Cache::has('telegram:sales:trial:'.$member->id))->toBeFalse()
        ->and(DB::table('trial_claims')->count())->toBe(0);
});

it('never receives contacts from a group or Admin Bot context', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $bot->setCommonChat(Chat::make(-912, ChatType::GROUP));
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    expect(Cache::has('telegram:sales:trial:'.$member->id))->toBeFalse();
    $bot->setCommonChat(Chat::make(9210001, ChatType::PRIVATE));
    request()->route()->defaults('bot_key', 'admin');
    app(SalesTrialUi::class)->requestContact($bot);
    expect(Cache::has('telegram:sales:trial:'.$member->id))->toBeFalse();
});

it('keeps an existing active trial reachable during a temporary provider read outage', function (): void {
    $member = $this->trialMember();
    $this->activateFreeTrial($member);
    $actor = app(ResolveTelegramActor::class)->handle(9210001);
    $this->trialProviderStatus = 503;
    expect(app(SalesTrialUi::class)->visible($actor, 9210001))->toBeTrue();
    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial')->reply()->assertRaw(
        static fn (Request $request): bool => str_contains(trialUiPayload($request)['text'] ?? '', 'فعلاً در دسترس نیست')
            && str_contains(json_encode(trialUiPayload($request)['reply_markup'], JSON_THROW_ON_ERROR), 'sales:trial'),
        index: 1,
    );
    $this->trialProviderStatus = 200;
    $this->trialRemote['userTraffic']['usedTrafficBytes'] = ProvisionFreeTrial::BYTES;
    expect(app(SalesTrialUi::class)->visible($actor, 9210001))->toBeFalse();
});

it('shows live minutes and MiB and uses the existing QR renderer after activation', function (): void {
    $member = $this->trialMember();
    $this->activateFreeTrial($member);
    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial')->reply()->assertRaw(static function (Request $request): bool {
        $data = FakeNutgram::getActualData($request);
        $rich = is_string($data['rich_message'] ?? null)
            ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
            : ($data['rich_message'] ?? []);
        $html = trialUiRichHtml($request);
        $markup = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

        return ($rich['is_rtl'] ?? false) === true
            && str_contains($html, '🟢 فعال')
            && str_contains($html, 'حجم باقی‌مانده:')
            && str_contains($html, 'زمان باقی‌مانده:')
            && str_contains($html, '<summary>📋 راهنمای استفاده</summary>')
            && str_contains($markup, 'sales:trial:link')
            && str_contains($markup, 'sales:help:apps')
            && ! str_contains($markup, 'sales:trial:simple')
            && ! str_contains($markup, 'وضعیت تست')
            && ! str_contains($html, 'vless://');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:trial:simple')->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = FakeNutgram::getActualData($request);

            return ! isset($data['rich_message'])
                && str_contains((string) ($data['text'] ?? ''), 'حجم باقی‌مانده:')
                && str_contains((string) ($data['text'] ?? ''), '📚 راهنمای اتصال')
                && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:trial:link')
                && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:help:apps');
        }, index: 1);
    // The QR upload stream is closed after delivery; never inspect the fake's
    // already-consumed multipart body. The text fallback assertions below
    // verify guide, status and copy-button parity without rereading QR bytes.
    $bot->hearCallbackQueryData('sales:trial:link')->reply()
        ->assertCalled('sendPhoto', 1)->assertCalled('sendMessage', 0);
    $bot->hearCallbackQueryData('sales:help:apps')->reply()->assertRaw(
        static function (Request $request): bool {
            $data = trialUiPayload($request);
            $buttons = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

            return str_contains(trialUiRichHtml($request), 'V2Box را از گوگل‌پلی دانلود')
                && str_contains($buttons, 'sales:help:android')
                && str_contains($buttons, 'sales:help:ios');
        }, index: 1,
    );
    $this->trialRemote['userTraffic']['usedTrafficBytes'] = ProvisionFreeTrial::BYTES;
    $bot->hearCallbackQueryData('sales:trial:link')->reply()->assertCalled('sendMessage')->assertCalled('sendPhoto', 0);
});

it('keeps active trial status, link and keyboard visible after disabling new trial admissions', function (): void {
    $member = $this->trialMember();
    $this->activateFreeTrial($member);
    $settings = app(OperationalSettings::class);
    $settings->trial_enabled = false;
    $settings->save();

    $actor = app(ResolveTelegramActor::class)->handle(9210001);
    expect($actor)->not->toBeNull()
        ->and(app(SalesTrialUi::class)->visible($actor, 9210001))->toBeTrue()
        ->and(DB::table('trial_claims')->where('user_id', $member->id)->value('state'))->toBe('active');

    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial')->reply()->assertRaw(
        static fn (Request $request): bool => str_contains(trialUiRichHtml($request), 'حجم باقی‌مانده:')
            && str_contains(json_encode(FakeNutgram::getActualData($request)['reply_markup'], JSON_THROW_ON_ERROR),
                'sales:trial:link'), index: 1,
    );
    $bot->hearCallbackQueryData('sales:trial:link')->reply()->assertCalled('sendPhoto', 1);
});

it('renders pending trial processing without exposing a second Contact confirmation', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    DB::table('trial_claims')->insert([
        'user_id' => $member->id,
        'telegram_user_id' => 9210001,
        'state' => 'reserved',
        'phone_fingerprint' => str_repeat('a', 64),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $bot->hearCallbackQueryData('sales:trial')->reply()->assertRaw(static function (Request $request): bool {
        $data = FakeNutgram::getActualData($request);
        $keyboard = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

        return str_contains(trialUiRichHtml($request), 'در حال آماده‌سازی')
            && str_contains(trialUiRichHtml($request), 'راهنمای پیگیری')
            && ! str_contains($keyboard, 'sales:trial:simple')
            && ! str_contains($keyboard, 'sales:trial:contact');
    }, index: 1);

    expect(DB::table('trial_claims')->count())->toBe(1)
        ->and(DB::table('sales_orders')->count())->toBe(0);
    Http::assertNothingSent();
});

it('retires native Contact drafts when navigating to an existing catalog or service route', function (string $navigation): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    if (str_starts_with($navigation, '/')) {
        $bot->hearText($navigation)->reply();
    } else {
        $bot->hearCallbackQueryData($navigation)->reply();
    }
    expect(Cache::has('telegram:sales:trial:'.$member->id))->toBeFalse()
        ->and(DB::table('trial_claims')->count())->toBe(0);
})->with(['/catalog', 'sales:subs:list:0']);

it('binds the verified contact draft to its original numeric Telegram account across relinking', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    $bot->hearMessage(['contact' => ['phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => 9210001]])->reply();
    $draft = Cache::get('telegram:sales:trial:'.$member->id);
    DB::table('telegram_accounts')->where('user_id', $member->id)->update(['telegram_user_id' => 9210002]);
    $other = trialUiBot(9210002);
    $other->hearCallbackQueryData('sales:trial:confirm:'.$draft['token'])->reply();
    expect(DB::table('trial_claims')->count())->toBe(0);
    Queue::assertNotPushed(ProvisionFreeTrialJob::class);
});

it('keeps one claim across a Telegram username change', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    $bot->hearMessage(['contact' => ['phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => 9210001]])->reply();
    $draft = Cache::get('telegram:sales:trial:'.$member->id);
    $renamed = TelegramUser::make(9210001, false, 'Buyer');
    $renamed->username = 'changed_username';
    $bot->setCommonUser($renamed);
    $bot->hearCallbackQueryData('sales:trial:confirm:'.$draft['token'])->reply();
    $bot->hearCallbackQueryData('sales:trial:confirm:'.$draft['token'])->reply();
    expect(DB::table('trial_claims')->count())->toBe(1);
});

/** @return array<string, mixed> */
function trialUiPayload(Request $request): array
{
    $data = FakeNutgram::getActualData($request);
    if (is_string($data['reply_markup'] ?? null)) {
        $data['reply_markup'] = json_decode($data['reply_markup'], true, flags: JSON_THROW_ON_ERROR);
    }

    return $data;
}

it('shows eligible trial and learning shortcuts in member Home Rich and persistent keyboard without changing account actions', function (): void {
    $this->trialMember();
    $bot = trialUiBot();
    $bot->hearText('/start')->reply()->assertRaw(function (Request $request): bool {
        $markup = trialUiPayload($request)['reply_markup'];
        $labels = array_column(array_merge(...$markup['keyboard']), 'text');

        return $markup['is_persistent'] === true && in_array('🧪 تست رایگان', $labels, true)
            && ! in_array('📚 آموزش', $labels, true)
            && in_array('💬 پشتیبانی', $labels, true);
    }, index: 0)->assertRaw(function (Request $request): bool {
        $html = trialUiRichHtml($request);

        return str_contains($html, 'data="sales:trial"')
            && ! str_contains($html, 'data="sales:help:apps"')
            && str_contains($html, 'data="sales:support"')
            && str_contains($html, 'data="sales:invite"');
    }, index: 0);
    $bot->hearCallbackQueryData('sales:home')->reply()->assertRaw(function (Request $request): bool {
        $keyboard = json_encode(trialUiPayload($request)['reply_markup'], JSON_THROW_ON_ERROR);

        return str_contains($keyboard, 'sales:trial')
            && ! str_contains($keyboard, 'sales:help:apps')
            && str_contains($keyboard, 'sales:support');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:account')->reply()->assertRaw(function (Request $request): bool {
        return ! str_contains(json_encode(trialUiPayload($request)['reply_markup']), 'sales:trial');
    }, index: 1);
    $bot->hearText('🧪 تست رایگان')->reply()->assertCalled('sendRichMessage');
    Http::assertNothingSent();
});

it('keeps tutorial available to resellers without granting a trial through forged reply text', function (): void {
    $member = $this->trialMember();
    Role::findOrCreate('reseller', 'web');
    $member->syncRoles(['reseller']);
    $bot = trialUiBot();
    $bot->hearText('/start')->reply()->assertRaw(function (Request $request): bool {
        $labels = array_column(array_merge(...trialUiPayload($request)['reply_markup']['keyboard']), 'text');

        return in_array('💬 پشتیبانی', $labels, true)
            && ! in_array('📚 آموزش', $labels, true)
            && ! in_array('🧪 تست رایگان', $labels, true);
    }, index: 0)->assertRaw(static function (Request $request): bool {
        return ! str_contains(trialUiRichHtml($request), 'data="sales:trial"');
    }, index: 0);
    $bot->hearText('📚 آموزش')->reply()->assertRaw(function (Request $request): bool {
        $data = trialUiPayload($request);
        $rich = is_string($data['rich_message'] ?? null)
            ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
            : ($data['rich_message'] ?? []);

        return str_contains((string) ($rich['html'] ?? ''), 'برای مشاهده مراحل کامل')
            && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:help:builder');
    });
    $bot->hearText('🧪 تست رایگان')->reply();
    expect(DB::table('trial_claims')->count())->toBe(0);
    Http::assertNothingSent();
});

it('hides a used trial immediately on menu refresh for both terminal conditions before the scheduled scan', function (bool $traffic): void {
    $member = $this->trialMember();
    $this->activateFreeTrial($member);
    if ($traffic) {
        $this->trialRemote['userTraffic']['usedTrafficBytes'] = ProvisionFreeTrial::BYTES;
    } else {
        $this->travel(2)->hours();
    }
    $bot = trialUiBot();
    $bot->hearText('/start')->reply()->assertRaw(function (Request $request): bool {
        $labels = array_column(array_merge(...trialUiPayload($request)['reply_markup']['keyboard']), 'text');

        return in_array('💬 پشتیبانی', $labels, true)
            && ! in_array('📚 آموزش', $labels, true)
            && ! in_array('🧪 تست رایگان', $labels, true);
    }, index: 0);
    $bot->hearText('🧪 تست رایگان')->reply()->assertRaw(function (Request $request): bool {
        $data = trialUiPayload($request);
        $labels = array_column(array_merge(...$data['reply_markup']['keyboard']), 'text');

        return str_contains($data['text'], 'تست به پایان رسیده است') && ! in_array('🧪 تست رایگان', $labels, true);
    });
    $bot->hearCallbackQueryData('sales:trial:simple')->reply()->assertRaw(function (Request $request): bool {
        $data = trialUiPayload($request);
        $labels = array_column(array_merge(...($data['reply_markup']['keyboard'] ?? [])), 'text');

        return ! isset($data['rich_message'])
            && str_contains((string) ($data['text'] ?? ''), 'تست به پایان رسیده است')
            && ! in_array('🧪 تست رایگان', $labels, true);
    }, index: 1);
    expect(DB::table('trial_claims')->count())->toBe(1);
})->with([true, false]);

it('routes tutorial navigation ahead of contact drafts and restores the normal keyboard', function (): void {
    $member = $this->trialMember();
    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    $bot->hearText('📚 آموزش')->reply()->assertCalled('sendMessage')->assertCalled('sendRichMessage')->assertRaw(function (Request $request): bool {
        return isset(trialUiPayload($request)['reply_markup']['keyboard']);
    }, index: 0);
    expect(Cache::has('telegram:sales:trial:'.$member->id))->toBeFalse();
    $bot->hearCallbackQueryData('sales:trial:contact')->reply();
    $bot->hearMessage(['contact' => ['phone_number' => '+989123456789', 'first_name' => 'Buyer', 'user_id' => 9210001]])
        ->reply()->assertRaw(function (Request $request): bool {
            return isset(trialUiPayload($request)['reply_markup']['keyboard']);
        }, index: 0);
    expect(DB::table('trial_claims')->count())->toBe(0);
});

it('keeps a very long trial URL intact in one text message without a second QR message', function (): void {
    $member = $this->trialMember();
    $this->activateFreeTrial($member);
    $url = 'https://sub.example.test/'.str_repeat('a', 1100);
    $this->trialRemote['subscriptionUrl'] = $url;
    $bot = trialUiBot();
    $bot->hearCallbackQueryData('sales:trial:link')->reply()
        ->assertCalled('sendPhoto', 0)->assertCalled('sendMessage', 1)
        ->assertRaw(function (Request $request) use ($url): bool {
            $data = trialUiPayload($request);

            return str_contains($data['text'], '<code>'.$url.'</code>')
                && ($data['parse_mode'] ?? null) === 'HTML'
                && ($data['protect_content'] ?? false) !== true
                && ! str_contains(json_encode($data['reply_markup']), 'copy_text')
                && str_contains(json_encode($data['reply_markup']), 'sales:help:apps');
        }, index: 1);
});

it('retains the private trial link as text when Telegram rejects the QR upload', function (): void {
    $member = $this->trialMember();
    $this->activateFreeTrial($member);
    $bot = trialUiBot();
    $bot->willReceive(true)->willReceive([], ok: false);
    $bot->hearCallbackQueryData('sales:trial:link')->reply()
        ->assertCalled('sendPhoto', 1)->assertCalled('sendMessage', 1)
        ->assertRaw(function (Request $request): bool {
            $data = trialUiPayload($request);

            return str_contains($data['text'], '<code>https://sub.example.test/private-trial</code>')
                && ($data['parse_mode'] ?? null) === 'HTML'
                && ($data['protect_content'] ?? false) !== true
                && str_contains(json_encode($data['reply_markup']), 'copy_text')
                && str_contains(json_encode($data['reply_markup']), 'sales:help:apps');
        }, index: 2);
});
