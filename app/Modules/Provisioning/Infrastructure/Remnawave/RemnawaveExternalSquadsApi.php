<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Infrastructure\Remnawave;

use InvalidArgumentException;
use UnexpectedValueException;

/** Remnawave 3.4.4 external squad transport; never authorize from this adapter. */
final readonly class RemnawaveExternalSquadsApi
{
    public function __construct(private RemnawaveApiClient $client) {}

    /** @return list<RemnawaveExternalSquadSnapshot> */
    public function all(): array
    {
        $response = $this->response($this->client->call('ExternalSquadController_getExternalSquads'));
        $rows = $response['externalSquads'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || ($response['total'] ?? null) !== count($rows)) {
            throw new UnexpectedValueException('Invalid external squad inventory.');
        }

        $squads = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new UnexpectedValueException('Invalid external squad inventory item.');
            }
            $squads[] = RemnawaveExternalSquadSnapshot::fromResponse($row);
        }

        return $squads;
    }

    public function byUuid(string $uuid): RemnawaveExternalSquadSnapshot
    {
        self::assertUuid($uuid);
        $squad = RemnawaveExternalSquadSnapshot::fromResponse($this->response(
            $this->client->call('ExternalSquadController_getExternalSquadByUuid', ['uuid' => $uuid]),
        ));
        if ($squad->uuid !== strtolower($uuid)) {
            throw new UnexpectedValueException('External squad identity mismatch.');
        }

        return $squad;
    }

    public function create(string $name): RemnawaveExternalSquadSnapshot
    {
        if (! preg_match('/\A[A-Za-z0-9_-]{2,30}\z/D', $name)) {
            throw new InvalidArgumentException('Invalid internal external squad name.');
        }

        return RemnawaveExternalSquadSnapshot::fromResponse($this->response(
            $this->client->call('ExternalSquadController_createExternalSquad', body: ['name' => $name]),
        ));
    }

    /** Preserve all remote header settings other than the two authorized keys. */
    public function updateBranding(RemnawaveExternalSquadSnapshot $current, ?string $title, ?string $supportUrl): RemnawaveExternalSquadSnapshot
    {
        [$add, $remove] = $current->brandingHeaders($title, $supportUrl);

        return RemnawaveExternalSquadSnapshot::fromResponse($this->response(
            $this->client->call('ExternalSquadController_updateExternalSquad', body: [
                'uuid' => $current->uuid,
                'responseHeadersAdd' => (object) $add,
                'responseHeadersRemove' => $remove,
            ]),
        ));
    }

    public static function assertUuid(string $uuid): void
    {
        if (! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/iD', $uuid)) {
            throw new InvalidArgumentException('Invalid external squad UUID.');
        }
    }

    /** @param array<mixed>|string|null $body
     * @return array<string, mixed>
     */
    private function response(array|string|null $body): array
    {
        if (! is_array($body) || ! is_array($body['response'] ?? null) || array_is_list($body['response'])) {
            throw new UnexpectedValueException('Invalid external squad response.');
        }

        return $body['response'];
    }
}
