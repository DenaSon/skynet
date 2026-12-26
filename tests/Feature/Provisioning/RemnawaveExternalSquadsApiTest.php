<?php

use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveApiClient;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveExternalSquadsApi;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveExternalSquadSnapshot;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const WL_SQUAD_UUID = '550e8400-e29b-41d4-a716-446655440001';

function wlSquadApi(): RemnawaveExternalSquadsApi
{
    return new RemnawaveExternalSquadsApi(new RemnawaveApiClient('https://panel.example.test', 'fake-token'));
}

/** @return array<string, mixed> */
function wlSquadFixture(): array
{
    return [
        'uuid' => WL_SQUAD_UUID,
        'name' => 'denagate-wl-1',
        'responseHeadersAdd' => ['profile-title' => 'old', 'support-url' => 'https://old.example.test', 'profile-update-interval' => '12'],
        'responseHeadersRemove' => ['announce'],
    ];
}

it('reads, creates and updates only the two approved external squad headers', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'https://panel.example.test/api/external-squads/*' => Http::response(['response' => wlSquadFixture()]),
        'https://panel.example.test/api/external-squads' => Http::response(['response' => wlSquadFixture()]),
    ]);

    $api = wlSquadApi();
    $current = $api->byUuid(WL_SQUAD_UUID);
    $api->create('denagate-wl-1');
    $api->updateBranding($current, 'نام نماینده', null);

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->data() === ['name' => 'denagate-wl-1']);
    Http::assertSent(function (Request $request): bool {
        if ($request->method() !== 'PATCH') {
            return false;
        }

        $payload = json_decode($request->body(), false, 512, JSON_THROW_ON_ERROR);

        return $payload->uuid === WL_SQUAD_UUID
            && is_object($payload->responseHeadersAdd)
            && (array) $payload->responseHeadersAdd === [
                'profile-title' => 'base64:'.base64_encode('نام نماینده'),
                'profile-update-interval' => '12',
            ]
            && $payload->responseHeadersRemove === ['announce', 'support-url']
            && count((array) $payload) === 3;
    });
});

it('inherits the global title but does not inherit branded support when reset', function (): void {
    $squad = RemnawaveExternalSquadSnapshot::fromResponse(wlSquadFixture());
    expect($squad->brandingHeaders(null, null))->toBe([
        ['profile-update-interval' => '12'],
        ['announce', 'support-url'],
    ])->and($squad->brandingHeaders(null, 'https://support.example.test'))->toBe([
        ['profile-update-interval' => '12', 'support-url' => 'https://support.example.test'],
        ['announce'],
    ]);
});

it('rejects unsafe branding before any provider update', function (): void {
    Http::fake();
    $squad = RemnawaveExternalSquadSnapshot::fromResponse(wlSquadFixture());

    expect(fn () => wlSquadApi()->updateBranding($squad, "bad\nname", null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => wlSquadApi()->updateBranding($squad, 'name', 'http://example.test'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => wlSquadApi()->updateBranding($squad, 'name', 'https://user:pass@example.test'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => wlSquadApi()->updateBranding($squad, 'name', 'https://example.test/{{SUBSCRIPTION_URL}}'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});
