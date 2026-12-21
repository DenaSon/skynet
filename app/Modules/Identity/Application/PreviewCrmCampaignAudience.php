<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use Illuminate\Validation\ValidationException;

final readonly class PreviewCrmCampaignAudience
{
    public function __construct(private ReadCrmDirectory $directory) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{total:int,eligible:int,inactive:int,unreachable:int,fingerprint:string,contacts:array<int,int>}
     */
    public function handle(int $actorId, array $filters, bool $all = false, bool $resellersOnly = false): array
    {
        if ($all || $resellersOnly) {
            $query = $this->directory->commercialAccounts($actorId, $resellersOnly);
            if (! $resellersOnly) {
                $query->union($this->directory->commercialAccounts($actorId, true));
            }
            $rows = $query->limit(ReadCrmDirectory::EXPORT_LIMIT + 1)->get()->all();
            if (count($rows) > ReadCrmDirectory::EXPORT_LIMIT) {
                throw ValidationException::withMessages(['export' => 'بیش از ۲۰۰۰ حساب وجود دارد. از نتایج فیلترشده استفاده کنید.']);
            }
        } else {
            $rows = $this->directory->exportRows($actorId, 'customers', $filters)->items();
        }
        $active = [];
        $inactive = 0;
        foreach ($rows as $row) {
            if ($row->is_active) {
                $active[] = (int) $row->id;
            } else {
                $inactive++;
            }
        }

        $reachable = $active === [] ? [] : ReadCrmInteractions::currentContactQuery()
            ->whereIntegerInRaw('telegram_bot_contacts.user_id', $active)
            ->where('telegram_bot_contacts.delivery_status', 'reachable')
            ->orderBy('telegram_bot_contacts.user_id')
            ->pluck('telegram_bot_contacts.chat_id', 'telegram_bot_contacts.user_id')->unique()->all();

        return [
            'total' => count($rows),
            'contacts' => $reachable,
            'eligible' => count($reachable),
            'inactive' => $inactive,
            'unreachable' => count($active) - count($reachable),
            'fingerprint' => hash('sha256', serialize($reachable)),
        ];
    }
}
