<?php

declare(strict_types=1);

namespace App\Modules\Sales\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Settings\OfficialChannelSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class OfficialChannelPosts
{
    public function __construct(private AssertCatalogManagementAccess $access) {}

    public function ready(): bool
    {
        return Schema::hasTable('official_channel_posts')
            && DB::table('migrations')->where('migration', '2026_12_21_000001_seed_official_channel_settings')->exists();
    }

    /** @return array{id:int,username:string}|null */
    public function current(): ?array
    {
        if (! $this->ready()) {
            return null;
        }

        $settings = app(OfficialChannelSettings::class);
        $settings->refresh();

        return self::publicChannel([...$settings->channel, 'type' => 'channel']);
    }

    /** Presentation-only visibility; a missing/unavailable setting must not break Sales navigation. */
    public function hasConfiguredChannel(): bool
    {
        try {
            return $this->current() !== null;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{id:int,username:string}|null */
    public static function publicChannel(mixed $chat): ?array
    {
        if (! is_array($chat) || ($chat['type'] ?? null) !== 'channel'
            || ! is_int($chat['id'] ?? null) || $chat['id'] >= 0
            || ! is_string($chat['username'] ?? null)
            || preg_match('/\A[a-zA-Z][a-zA-Z0-9_]{0,31}\z/D', $chat['username']) !== 1) {
            return null;
        }

        return ['id' => $chat['id'], 'username' => strtolower($chat['username'])];
    }

    /**
     * @param  array{id:int,username:string}|null  $previous
     * @param  array{id:int,username:string}|null  $next
     */
    public function configure(int $actorId, ?array $previous, ?array $next): void
    {
        $this->access->handle($actorId);

        Cache::lock('official-channel:settings', 10)->block(2, function () use ($actorId, $previous, $next): void {
            $this->access->handle($actorId);
            if (! $this->ready() || $this->current() !== $previous
                || ($next !== null && self::publicChannel([...$next, 'type' => 'channel']) !== $next)) {
                throw ValidationException::withMessages(['channel' => 'Channel settings unavailable or changed.']);
            }

            $settings = app(OfficialChannelSettings::class);
            $settings->refresh();
            $settings->channel = $next ?? [];
            $settings->save();
        });
    }

    /**
     * Verified Sales webhook only; no customer or administrator message is interpreted as a channel post.
     *
     * @return array{channel_id:int,message_id:int,newly_recorded:bool}|null Validated, persisted channel target.
     */
    public function record(mixed $post, int $updateId): ?array
    {
        if (! is_array($post)) {
            return null;
        }

        $channel = self::publicChannel($post['chat'] ?? null);
        if ($channel === null || $channel !== $this->current()) {
            return null;
        }

        $message = $post['message_id'] ?? null;
        $date = $post['date'] ?? null;
        $version = $post['edit_date'] ?? $date;
        if (! is_int($message) || $message <= 0 || ! is_int($date) || $date <= 0
            || ! is_int($version) || $version < $date) {
            return null;
        }

        $key = ['channel_id' => $channel['id'], 'message_id' => $message];
        $values = [
            'title' => self::title($post),
            'published_at' => $date,
            'version_at' => $version,
            'update_id' => $updateId,
        ];

        $newlyRecorded = DB::transaction(static function () use ($key, $values, $version, $updateId): bool {
            $inserted = DB::table('official_channel_posts')->insertOrIgnore([...$key, ...$values]) === 1;

            // Older or repeated deliveries cannot overwrite a newer edit. A live
            // observation supersedes a forwarded historical snapshot at equal time.
            DB::table('official_channel_posts')->where($key)
                ->where(function ($query) use ($version, $updateId): void {
                    $query->where('version_at', '<', $version)
                        ->orWhere(function ($same) use ($version, $updateId): void {
                            $same->where('version_at', $version)
                                ->where(fn ($revision) => $revision->whereNull('update_id')->orWhere('update_id', '<', $updateId));
                        });
                })->update($values);

            return $inserted;
        });

        return [...$key, 'newly_recorded' => $newlyRecorded];
    }

    /** Recheck a newly observed post before its optional one-shot markup edit. */
    public function isCurrentObservation(int $channelId, int $messageId, int $updateId, mixed $chat): bool
    {
        $channel = self::publicChannel($chat);

        return $channel !== null && $channel['id'] === $channelId && $channel === $this->current()
            && DB::table('official_channel_posts')->where('channel_id', $channelId)->where('message_id', $messageId)
                ->where('update_id', $updateId)->whereColumn('published_at', 'version_at')->exists();
    }

    /** A real Telegram forward identifies the source post; never overwrite live observations. */
    public function import(int $actorId, array $message): bool
    {
        $this->access->handle($actorId);
        $origin = $message['forward_origin'] ?? null;
        if (! is_array($origin) || ($origin['type'] ?? null) !== 'channel') {
            return false;
        }

        $channel = self::publicChannel($origin['chat'] ?? null);
        $id = $origin['message_id'] ?? null;
        $date = $origin['date'] ?? null;
        $title = self::title($message);

        if ($channel === null || $channel !== $this->current()
            || ! is_int($id) || $id <= 0 || ! is_int($date) || $date <= 0 || $title === null) {
            return false;
        }

        DB::table('official_channel_posts')->insertOrIgnore([
            'channel_id' => $channel['id'],
            'message_id' => $id,
            'title' => $title,
            'published_at' => $date,
            'version_at' => $date,
            'update_id' => null,
        ]);

        return DB::table('official_channel_posts')->where('channel_id', $channel['id'])
            ->where('message_id', $id)->whereNotNull('title')->exists();
    }

    /** @return list<array{title:string,published_at:int,url:string}> */
    public function latest(): array
    {
        return $this->snapshot()['items'];
    }

    /** @return array{channel_url:?string,items:list<array{title:string,published_at:int,url:string}>} */
    public function snapshot(): array
    {
        $channel = $this->current();
        if ($channel === null) {
            return ['channel_url' => null, 'items' => []];
        }

        // Derive the channel and post links from the same validated setting.
        $url = 'https://t.me/'.$channel['username'];
        $items = DB::table('official_channel_posts')->where('channel_id', $channel['id'])
            ->whereNotNull('title')->orderByDesc('published_at')->orderByDesc('message_id')->limit(10)
            ->get(['message_id', 'title', 'published_at'])
            ->map(static fn (object $post): array => [
                'title' => (string) $post->title,
                'published_at' => (int) $post->published_at,
                'url' => $url.'/'.$post->message_id,
            ])->values()->all();

        return ['channel_url' => $url, 'items' => $items];
    }

    private static function title(array $post): ?string
    {
        $text = $post['text'] ?? $post['caption'] ?? null;
        if (! is_string($text)) {
            return null;
        }

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim(preg_replace('/[\p{Z}\x00-\x1F\x7F]+/u', ' ', $line) ?? '');
            if ($line !== '') {
                return mb_strlen($line) > 120 ? mb_substr($line, 0, 119).'…' : $line;
            }
        }

        return null;
    }
}
