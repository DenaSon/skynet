<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;

/** Bounded, read-only snapshot of the configured single Laravel log. */
final readonly class SystemLogReader
{
    private const MAX_BYTES = 524288;

    private const MAX_ENTRIES = 200;

    private const HEADER = '/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] [A-Za-z0-9_.-]+\.(DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY):[ \t]*/m';

    public function __construct(private AssertCatalogManagementAccess $access) {}

    /** @return array{state:string,truncated:bool,entries:list<array{id:string,time:string,level:string,message:string,detail:string}>} */
    public function handle(int $actorId): array
    {
        $this->access->handle($actorId);
        $path = config('logging.channels.single.path');
        if (! is_string($path) || ! is_file($path) || ! is_readable($path)) {
            return ['state' => 'unavailable', 'truncated' => false, 'entries' => []];
        }

        $file = @fopen($path, 'rb');
        if ($file === false) {
            return ['state' => 'unavailable', 'truncated' => false, 'entries' => []];
        }

        try {
            $stat = fstat($file);
            if ($stat === false) {
                return ['state' => 'unavailable', 'truncated' => false, 'entries' => []];
            }

            $size = max(0, $stat['size']);
            $start = max(0, $size - self::MAX_BYTES);
            if (fseek($file, $start) !== 0) {
                return ['state' => 'unavailable', 'truncated' => false, 'entries' => []];
            }

            $tail = $size === 0 ? '' : stream_get_contents($file, min($size, self::MAX_BYTES));
            if ($tail === false) {
                return ['state' => 'unavailable', 'truncated' => false, 'entries' => []];
            }
        } finally {
            fclose($file);
        }

        // A tail can start in a secret-bearing continuation or end mid-write.
        if ($start > 0) {
            $newline = strpos($tail, "\n");
            $tail = $newline === false ? '' : substr($tail, $newline + 1);
        }
        if ($tail !== '' && ! str_ends_with($tail, "\n")) {
            $newline = strrpos($tail, "\n");
            $tail = $newline === false ? '' : substr($tail, 0, $newline + 1);
        }

        preg_match_all(self::HEADER, $tail, $headers, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $count = count($headers);
        $entries = [];
        for ($i = $count - 1; $i >= max(0, $count - self::MAX_ENTRIES); $i--) {
            $header = $headers[$i];
            $offset = $header[0][1] + strlen($header[0][0]);
            $end = $headers[$i + 1][0][1] ?? strlen($tail);
            $record = substr($tail, $offset, $end - $offset);
            $first = explode("\n", $record, 2)[0];
            $operation = LogSanitizer::operation($first);
            $message = $operation['message'] ?? LogSanitizer::message($first);
            $frames = $operation['detail'] ?? LogSanitizer::frames($record);
            $entries[] = [
                'id' => $operation['error_id'] ?? substr(hash('sha256', $header[0][0].$record), 0, 20),
                'time' => $header[1][0],
                'level' => $header[2][0],
                'message' => $message === '' ? '[details omitted]' : $message,
                'detail' => mb_substr($frames, 0, 1200),
            ];
        }

        return ['state' => 'ok', 'truncated' => $start > 0 || $count > self::MAX_ENTRIES, 'entries' => $entries];
    }
}
