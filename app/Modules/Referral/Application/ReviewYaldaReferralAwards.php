<?php

declare(strict_types=1);

namespace App\Modules\Referral\Application;

use App\Modules\Billing\Application\CreditReferralReward;
use App\Modules\Identity\Application\AssertBillingAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/** Trusted operator approval of only the candidates actually displayed. */
final readonly class ReviewYaldaReferralAwards
{
    private const PAGE_SIZE = 10;

    public function __construct(private AssertBillingAccess $access, private YaldaReferralCampaign $campaign) {}

    /** @return array{rows:array<int,int>,total:int,page:int,pages:int,token:?string,amount_tomans:int} */
    public function preview(int $operatorId, int $page): array
    {
        $this->access->reviewer($operatorId);
        $window = $this->window();
        $candidates = $this->campaign->candidates($window);
        $total = count($candidates);
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = max(1, min($page, $pages));
        $rows = array_slice($candidates, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE, true);
        $token = $rows === [] ? null : bin2hex(random_bytes(12));
        $key = $this->key($operatorId);

        Cache::lock($key.':lock', 15)->block(2, static function () use ($key, $token, $rows, $window): void {
            Cache::forget($key);
            if ($token !== null) {
                Cache::put($key, ['token' => $token, 'ids' => array_keys($rows), 'start' => $window->start], now()->addMinutes(5));
            }
        });

        return [
            'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages,
            'token' => $token, 'amount_tomans' => intdiv(CreditReferralReward::YALDA_AMOUNT_RIALS, 10),
        ];
    }

    /** @return array{credited:int,skipped:int} */
    public function apply(int $operatorId, string $token): array
    {
        $this->access->reviewer($operatorId);
        $window = $this->window();
        $key = $this->key($operatorId);
        $ids = Cache::lock($key.':lock', 15)->block(2, static function () use ($key, $token, $window): array {
            $draft = Cache::get($key);
            if (! is_array($draft) || ($draft['start'] ?? null) !== $window->start
                || preg_match('/\\A[a-f0-9]{24}\\z/D', $token) !== 1
                || ! hash_equals((string) ($draft['token'] ?? ''), $token)) {
                throw ValidationException::withMessages(['yalda' => 'Invalid or expired award confirmation.']);
            }
            Cache::forget($key);

            return $draft['ids'];
        });

        $credited = 0;
        foreach ($ids as $id) {
            $this->access->reviewer($operatorId);
            if ($this->campaign->credit($id)) {
                $credited++;
            }
        }

        return ['credited' => $credited, 'skipped' => count($ids) - $credited];
    }

    private function window(): YaldaReferralWindow
    {
        $window = YaldaReferralWindow::configured();
        if ($window === null || ! $window->started()) {
            throw ValidationException::withMessages(['yalda' => 'The Yalda campaign has not started.']);
        }

        return $window;
    }

    private function key(int $operatorId): string
    {
        return 'referral:yalda:review:'.$operatorId;
    }
}
