<?php

declare(strict_types=1);

namespace App\Modules\Trial\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use Illuminate\Support\Facades\DB;

final readonly class ReadCrmTrialEvidence
{
    public const array STATES = ['reserved', 'provisioning', 'active', 'ended', 'failed', 'needs_review'];

    public function __construct(private AssertCatalogManagementAccess $access) {}

    /** @return array{claimed:bool,state:string,activatedAt:?string,endedAt:?string,endReason:?string} */
    public function handle(int $actorId, int $subjectId): array
    {
        $this->access->handle($actorId);
        $row = DB::table('trial_claims')->where('user_id', $subjectId)->first(['state', 'activated_at', 'ended_at', 'end_reason']);

        return [
            'claimed' => $row !== null,
            'state' => $row === null ? 'none' : (in_array($row->state, self::STATES, true) ? (string) $row->state : 'unknown'),
            'activatedAt' => isset($row->activated_at) ? (string) $row->activated_at : null,
            'endedAt' => isset($row->ended_at) ? (string) $row->ended_at : null,
            'endReason' => isset($row->ended_at) ? (in_array($row->end_reason, ['traffic', 'time'], true) ? (string) $row->end_reason : 'unknown') : null,
        ];
    }
}
