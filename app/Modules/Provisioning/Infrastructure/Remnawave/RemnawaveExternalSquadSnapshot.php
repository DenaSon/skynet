<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Infrastructure\Remnawave;

use InvalidArgumentException;
use UnexpectedValueException;

final readonly class RemnawaveExternalSquadSnapshot
{
    /**
     * @param  array<string, string>  $headersAdd
     * @param  list<string>  $headersRemove
     */
    private function __construct(
        public string $uuid,
        public string $name,
        public array $headersAdd,
        public array $headersRemove,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromResponse(array $data): self
    {
        $uuid = $data['uuid'] ?? null;
        $name = $data['name'] ?? null;
        $add = $data['responseHeadersAdd'] ?? null;
        $remove = $data['responseHeadersRemove'] ?? null;
        if (! is_string($uuid) || ! is_string($name) || ! is_array($add)
            || ! is_array($remove) || ! array_is_list($remove)) {
            throw new UnexpectedValueException('Invalid external squad response contract.');
        }
        RemnawaveExternalSquadsApi::assertUuid($uuid);
        $headers = [];
        foreach ($add as $key => $value) {
            if (! is_string($key) || ! is_string($value) || array_key_exists(strtolower($key), $headers)) {
                throw new UnexpectedValueException('Invalid external squad headers.');
            }
            $headers[strtolower($key)] = $value;
        }
        $removed = [];
        foreach ($remove as $key) {
            if (! is_string($key)) {
                throw new UnexpectedValueException('Invalid external squad removal headers.');
            }
            $removed[] = strtolower($key);
        }

        return new self(strtolower($uuid), $name, $headers, $removed);
    }

    public static function validateBranding(?string $title, ?string $supportUrl): void
    {
        if ($title !== null && ($title === '' || ! mb_check_encoding($title, 'UTF-8')
            || mb_strlen($title) > 80 || trim($title) === ''
            || preg_match('/[\p{Cc}\p{Cf}]/u', str_replace(["\u{200C}", "\u{200D}"], '', $title)) !== 0)) {
            throw new InvalidArgumentException('Invalid subscription display name.');
        }
        if ($supportUrl !== null && (strlen($supportUrl) > 512
            || preg_match('/[\s\x00-\x1f\x7f{}]/', $supportUrl) !== 0
            || filter_var($supportUrl, FILTER_VALIDATE_URL) === false
            || parse_url($supportUrl, PHP_URL_SCHEME) !== 'https'
            || parse_url($supportUrl, PHP_URL_USER) !== null
            || parse_url($supportUrl, PHP_URL_PASS) !== null)) {
            throw new InvalidArgumentException('Invalid HTTPS support URL.');
        }
    }

    /** @return array{array<string, string>, list<string>} */
    public function brandingHeaders(?string $title, ?string $supportUrl): array
    {
        self::validateBranding($title, $supportUrl);
        $add = $this->headersAdd;
        unset($add['profile-title'], $add['support-url']);
        $remove = array_values(array_filter($this->headersRemove,
            static fn (string $key): bool => ! in_array($key, ['profile-title', 'support-url'], true)));

        if ($title !== null) {
            // The pinned provider's template engine emits this exact wire prefix.
            // Encode the literal first so provider template variables cannot run.
            $add['profile-title'] = 'base64:'.base64_encode($title);
        }
        if ($supportUrl !== null) {
            $add['support-url'] = $supportUrl;
        } else {
            // Never inherit a potentially branded global support URL.
            $remove[] = 'support-url';
        }
        ksort($add);
        sort($remove);

        return [$add, $remove];
    }

    public function matchesBranding(?string $title, ?string $supportUrl): bool
    {
        [$add, $remove] = $this->brandingHeaders($title, $supportUrl);
        $actualAdd = $this->headersAdd;
        $actualRemove = $this->headersRemove;
        ksort($actualAdd);
        sort($actualRemove);

        return $actualAdd === $add && $actualRemove === $remove;
    }
}
