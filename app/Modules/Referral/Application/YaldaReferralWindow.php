<?php

declare(strict_types=1);

namespace App\Modules\Referral\Application;

/** One fixed 48-hour Yalda 2026 promotion; no new campaign platform. */
final readonly class YaldaReferralWindow
{
    public const REQUIRED_INVITES = 5;

    private function __construct(public string $start, public string $end) {}

    public static function configured(): ?self
    {
        $raw = config('referral.yalda_start_at');
        $date = is_string($raw) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $raw, new \DateTimeZone('UTC')) : false;
        if ($date === false || $date->format('Y-m-d\TH:i:s\Z') !== $raw
            || $date->setTimezone(new \DateTimeZone('Asia/Tehran'))->format('Y-m-d') !== '2026-12-21') {
            return null;
        }

        return new self($date->format('Y-m-d H:i:s'), $date->modify('+48 hours')->format('Y-m-d H:i:s'));
    }

    public function active(): bool
    {
        return $this->contains(now()->utc()->format('Y-m-d H:i:s'));
    }

    public function started(): bool
    {
        return now()->utc()->format('Y-m-d H:i:s') >= $this->start;
    }

    public function contains(string $timestamp): bool
    {
        return $timestamp >= $this->start && $timestamp < $this->end;
    }
}
