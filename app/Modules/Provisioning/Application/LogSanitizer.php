<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Support\CriticalOperationLog;

/** Never export raw context, payloads, SQL or stack arguments to Telegram. */
final class LogSanitizer
{
    public static function message(string $message): string
    {
        $message = mb_scrub($message, 'UTF-8');
        // Drop structured context rather than attempting to enumerate its keys.
        $message = preg_split('/[{\[]/', $message, 2)[0] ?? '';
        if (preg_match('/\b(?:password|passwd|secret|token|authorization|cookie|credential|api[_ -]?key|private[_ -]?key|subscription[_ -]?(?:url|link)|connection[_ -]?string|bearer|basic|sqlstate|bindings|payload|request[_ -]?body|response[_ -]?body)\b/i', $message) !== 0) {
            return '[sensitive message omitted]';
        }

        $message = preg_replace('~[a-z][a-z0-9+.-]*://[^\s<>"\x27]+~i', '[url omitted]', $message) ?? '';
        $message = preg_replace('/\b(?:\d{5,}:[A-Za-z0-9_-]{20,}|[A-Za-z0-9_-]{24,}|[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,})\b/', '[value omitted]', $message) ?? '';
        $message = preg_replace('/[[:cntrl:]]/u', ' ', $message) ?? '';

        return mb_substr(trim($message), 0, 900);
    }

    /**
     * Only the exact internal event and known context values are projected.
     * Never pass unknown keys, arbitrary exception messages or JSON through.
     *
     * @return array{message:string,detail:string,error_id:?string}|null
     */
    public static function operation(string $line): ?array
    {
        if (preg_match('/\Adenagate\.operation\.([a-z0-9_]+) (\{.*\})(?: \[\])?\s*\z/D', $line, $match) !== 1
            || ! isset(CriticalOperationLog::EVENTS[$match[1]])) {
            return null;
        }
        $context = json_decode($match[2], true);
        if (! is_array($context)) {
            return null;
        }

        $rows = self::operationRows($context);
        $parts = [];
        foreach ($rows as $label => $value) {
            $parts[] = $label.': '.$value;
        }

        return ['message' => CriticalOperationLog::EVENTS[$match[1]], 'detail' => implode("\n", $parts), 'error_id' => self::errorId($context['error_id'] ?? null)];
    }

    public static function errorId(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\AERR-[A-F0-9]{16}\z/D', $value) === 1 ? $value : null;
    }

    /**
     * @param  array<string,mixed>  $context
     * @return array<string,string>
     */
    public static function operationRows(array $context, bool $includeDiagnostics = true): array
    {
        $parts = [];
        foreach ([
            'order_id' => 'سفارش', 'user_id' => 'کاربر', 'topup_id' => 'شارژ',
            'claim_id' => 'رسید', 'trial_id' => 'سرویس آزمایشی',
            'operation_id' => 'عملیات', 'server_id' => 'سرور', 'purchase_id' => 'خرید سرور', 'child_id' => 'عملیات وابسته',
        ] as $key => $label) {
            if (is_int($context[$key] ?? null) && $context[$key] > 0) {
                $parts[$label] = '#'.$context[$key];
            }
        }
        $target = $context['target_id'] ?? null;
        if (is_string($target) && CriticalOperationLog::validTarget($target)) {
            $parts['شناسه مقصد'] = $target;
        }
        $status = $context['http_status'] ?? null;
        if (is_int($status) && $status >= 400 && $status <= 599) {
            $parts['کد پاسخ'] = (string) $status;
        }
        $stage = $context['stage'] ?? null;
        if (is_string($stage) && isset(CriticalOperationLog::STAGES[$stage])) {
            $parts['مرحله'] = CriticalOperationLog::STAGES[$stage];
        }
        $reason = $context['reason_code'] ?? null;
        if (is_string($reason) && isset(CriticalOperationLog::REASONS[$reason])) {
            $parts['علت'] = CriticalOperationLog::REASONS[$reason];
        }

        if ($includeDiagnostics) {
            $curlCode = $context['curl_errno'] ?? null;
            $transport = $context['transport_error'] ?? null;
            if ($reason === 'provider_connection') {
                if (is_int($curlCode) && isset(CriticalOperationLog::TRIAL_CONNECTION_ERRORS[$curlCode])
                    && CriticalOperationLog::TRIAL_CONNECTION_ERRORS[$curlCode] === $transport) {
                    $parts['نوع اختلال ارتباط'] = match ($curlCode) {
                        6 => 'خطای نام دامنه (DNS)',
                        7 => 'عدم برقراری اتصال',
                        28 => 'اتمام زمان انتظار',
                        35 => 'خطای ارتباط امن (TLS)',
                        56 => 'خطا در دریافت اطلاعات',
                        60 => 'خطای اعتبارسنجی گواهی',
                        default => 'نامشخص',
                    };
                    $parts['کد خطای ارتباط'] = (string) $curlCode;
                } elseif ($transport === 'unknown') {
                    $parts['نوع اختلال ارتباط'] = 'نامشخص';
                }
            }
            $checkpoint = $context['checkpoint'] ?? null;
            if (is_string($checkpoint) && in_array($checkpoint, CriticalOperationLog::ROTATION_CHECKPOINTS, true)) {
                $parts['وضعیت دقیق عملیات'] = $checkpoint;
            }
            $diagnostic = $context['diagnostic'] ?? null;
            if (is_string($diagnostic) && in_array($diagnostic, CriticalOperationLog::INFRASTRUCTURE_DETAILS, true)) {
                $parts['جزئیات علت'] = $diagnostic;
            }
            $type = $context['exception_type'] ?? null;
            if (is_string($type) && CriticalOperationLog::validExceptionClass($type)) {
                $parts['نوع استثنا'] = $type;
            }
            $location = $context['exception_location'] ?? null;
            if (is_string($location) && CriticalOperationLog::validExceptionLocation($location)) {
                $parts['محل خطا'] = $location;
            }
        }

        $errorId = self::errorId($context['error_id'] ?? null);
        if ($errorId !== null) {
            $parts['شناسه خطا'] = $errorId;
        }

        return $parts;
    }

    /** Keep only ordinary PHP stack frame names, never arguments or raw continuation lines. */
    public static function frames(string $record): string
    {
        preg_match_all('/^#\d+ (?:[A-Za-z0-9_\/.\\\\-]+(?:\(\d+\))?: )?([A-Za-z0-9_\\\\:>\-]+)\(/m', $record, $matches);

        return implode("\n", array_slice($matches[1], 0, 12));
    }
}
