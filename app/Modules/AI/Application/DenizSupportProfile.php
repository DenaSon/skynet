<?php

declare(strict_types=1);

namespace App\Modules\AI\Application;

use App\Modules\Identity\Application\AssertBillingAccess;
use App\Settings\DenizSupportProfileSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Independent, bounded preferences for private Business support only. */
final readonly class DenizSupportProfile
{
    public const MAX_GUIDANCE_CHARS = 2500;

    public static function draftKey(int $actorId): string
    {
        return 'admin:deniz-profile:draft:'.$actorId;
    }

    public function __construct(private ModelCatalog $models, private AssertBillingAccess $access) {}

    /** @return array{model:string,guidance:string} */
    public function current(): array
    {
        $settings = app(DenizSupportProfileSettings::class);
        $settings->refresh();

        return ['model' => $settings->model, 'guidance' => $settings->guidance];
    }

    /**
     * @param  array{model:string,guidance:string}  $profile
     * @return array{model:string,guidance:string}
     */
    public function effective(array $profile): array
    {
        $this->validate($profile);

        return [
            'model' => $this->models->resolve($profile['model'] === '' ? null : $profile['model']),
            'guidance' => $profile['guidance'] === '' ? DenizKnowledge::defaultSupportGuidance() : $profile['guidance'],
        ];
    }

    /** @param  array{model:string,guidance:string}  $profile */
    public function validate(array $profile): void
    {
        $this->models->resolve($profile['model'] === '' ? null : $profile['model']);
        if (mb_strlen($profile['guidance']) > self::MAX_GUIDANCE_CHARS
            || ($profile['guidance'] !== '' && trim($profile['guidance']) === '')
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $profile['guidance']) !== 0) {
            throw ValidationException::withMessages(['guidance' => 'Invalid Deniz support guidance.']);
        }
    }

    /**
     * @param  array{model:string,guidance:string}  $previous
     * @param  array{model:string,guidance:string}  $next
     */
    public function save(int $actorId, array $previous, array $next): void
    {
        $this->access->reviewer($actorId);
        $this->validate($next);

        Cache::lock('admin:deniz-profile:write', 10)->block(2, function () use ($actorId, $previous, $next): void {
            $this->access->reviewer($actorId);
            if (! DB::table('migrations')->where('migration', '2026_12_19_210000_seed_deniz_support_profile')->exists()) {
                throw new RuntimeException('Deniz support settings migration is pending.');
            }

            $settings = app(DenizSupportProfileSettings::class);
            $settings->refresh();
            if (['model' => $settings->model, 'guidance' => $settings->guidance] !== $previous) {
                throw ValidationException::withMessages(['profile' => 'Deniz support settings changed.']);
            }

            $settings->model = $next['model'];
            $settings->guidance = $next['guidance'];
            $settings->save();
            Log::notice('Trusted root updated Deniz support profile.', [
                'actor_id' => $actorId,
                'model_changed' => $previous['model'] !== $next['model'],
                'guidance_changed' => $previous['guidance'] !== $next['guidance'],
            ]);
        });
    }
}
