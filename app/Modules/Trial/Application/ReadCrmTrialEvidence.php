<?php

declare(strict_types=1);

namespace App\Modules\Trial\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class ReadCrmTrialEvidence
{
    public const array STATES = ['reserved', 'provisioning', 'active', 'ended', 'failed', 'needs_review'];

    public function __construct(private AssertCatalogManagementAccess $access) {}

    /** @return array{claimed:bool,state:string,activatedAt:?string,endedAt:?string,endReason:?string} */
    public function handle(int $actorId, int $subjectId): array
    {
        $this->access->handle($actorId);

        return $this->present(DB::table('trial_claims')->where('user_id', $subjectId)->first(['state', 'activated_at', 'ended_at', 'end_reason']));
    }

    /**
     * @param  list<int>  $subjectIds
     * @return array<int, array{claimed:bool,state:string,activatedAt:?string,endedAt:?string,endReason:?string}>
     */
    public function forUsers(int $actorId, array $subjectIds): array
    {
        $this->access->handle($actorId);
        $subjectIds = array_values(array_unique(array_filter(array_map('intval', $subjectIds), static fn (int $id): bool => $id > 0)));
        if ($subjectIds === []) {
            return [];
        }

        $rows = DB::table('trial_claims')->whereIn('user_id', $subjectIds)
            ->get(['user_id', 'state', 'activated_at', 'ended_at', 'end_reason'])->keyBy('user_id');
        $result = [];
        foreach ($subjectIds as $subjectId) {
            $result[$subjectId] = $this->present($rows->get($subjectId));
        }

        return $result;
    }

    /** Recorded activation evidence only; not usage or live service status. */
    public function activationsBetween(int $actorId, Carbon $from, Carbon $until): Builder
    {
        $this->access->handle($actorId);

        return DB::table('trial_claims')->where('activated_at', '>=', $from)->where('activated_at', '<', $until)
            ->select('user_id', 'activated_at');
    }

    /** @return array{claimed:bool,state:string,activatedAt:?string,endedAt:?string,endReason:?string} */
    private function present(?object $row): array
    {
        $endedAt = isset($row->ended_at) ? (string) $row->ended_at : null;
        $endReason = $row?->end_reason;

        return [
            'claimed' => $row !== null,
            'state' => $row === null ? 'none' : (in_array($row->state, self::STATES, true) ? (string) $row->state : 'unknown'),
            'activatedAt' => isset($row->activated_at) ? (string) $row->activated_at : null,
            'endedAt' => $endedAt,
            'endReason' => $endedAt === null
                ? null
                : (in_array($endReason, ['traffic', 'time'], true) ? (string) $endReason : 'unknown'),
        ];
    }
}
