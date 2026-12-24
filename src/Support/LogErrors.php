<?php

declare(strict_types=1);

namespace Monitoring\Support;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Extracts recent crashes, errors, warnings and monitoring incidents from server logs, crash reports and samples.
 *
 * @phpstan-type Event array{
 *     id: string,
 *     severity: 'crash'|'error'|'warning',
 *     source: 'crash-report'|'log'|'console'|'monitor'|'alert',
 *     label: string,
 *     message: string,
 *     at: string|null,
 *     count: int,
 *     details: list<string>,
 * }
 * @phpstan-type FileEntry array{name: string, size: int, file: bool, symlink: bool, modified: string|null}
 * @phpstan-type SampleRow array{t: int, state: int, cpu: float, memory: int, disk: int}
 * @phpstan-type Limits array{cpu: int, memory: int, disk: int}
 */
final class LogErrors
{
    public const int MAX_LOG_TAIL_BYTES = 131_072;

    public const int MAX_CRASH_HEAD_BYTES = 32_768;

    public const int MAX_LOG_FILE_BYTES = 2_097_152;

    public const int MAX_CRASH_FILE_BYTES = 262_144;

    private const int MAX_DETAIL_LINES = 12;

    private const int MAX_LINE_LENGTH = 300;

    private const array LOG_CANDIDATES = [
        'latest.log',
        'server.log',
        'error.log',
        'console.log',
        'output.log',
        'proxy.log',
        'crash.log',
    ];

    private const array SEVERITY_RANK = [
        'crash' => 3,
        'error' => 2,
        'warning' => 1,
    ];

    /** Keeps the trailing bytes of a log, dropping any partial first line and stripping ANSI codes. */
    public static function tail(string $content, int $maxBytes = self::MAX_LOG_TAIL_BYTES): string
    {
        if (mb_strlen($content, '8bit') > $maxBytes) {
            $content = mb_substr($content, -$maxBytes, null, '8bit');
            $newline = mb_strpos($content, "\n", 0, '8bit');

            if ($newline !== false) {
                $content = mb_substr($content, $newline + 1, null, '8bit');
            }
        }

        return self::cleanText($content);
    }

    /**
     * Parses recent crash, error and warning entries from a log file or live console output.
     *
     * @param  'log'|'console'  $source
     * @return list<Event> Newest first.
     */
    public static function fromLog(
        string $content,
        string $source,
        string $label,
        ?string $referenceTime = null,
        string $timezone = 'UTC',
        int $limit = 30,
    ): array {
        $text = self::tail($content);

        if (mb_trim($text) === '') {
            return [];
        }

        $zone = self::timezone($timezone);
        $reference = self::parseDateTime($referenceTime, $zone);
        $lines = preg_split('/\n/', $text) ?: [];

        $entries = [];
        $current = null;
        $inTraceback = false;
        $expectPanicReason = false;

        foreach ($lines as $rawLine) {
            $trimmed = mb_trim($rawLine);

            if ($trimmed === '' || preg_match('/^[-=_]{6,}$/', $trimmed) === 1) {
                if ($current !== null && ! $inTraceback) {
                    $entries[] = $current;
                    $current = null;
                    $expectPanicReason = false;
                }

                continue;
            }

            $parsed = self::parseLine($rawLine, $reference, $zone);

            if ($current !== null && ($expectPanicReason || self::isContinuation($rawLine, $parsed, $inTraceback))) {
                $detailLine = self::clip($parsed['timestamp'] !== null ? $parsed['body'] : $trimmed);

                if ($detailLine !== '' && count($current['details']) < self::MAX_DETAIL_LINES) {
                    $current['details'][] = $detailLine;
                }

                if ($expectPanicReason && $parsed['timestamp'] === null && $parsed['level'] === null) {
                    $current['message'] = self::clip("{$current['message']} {$detailLine}");
                    $expectPanicReason = false;

                    continue;
                }

                $expectPanicReason = false;

                if (self::matchesCrash($detailLine)) {
                    $current['severity'] = 'crash';
                }

                if ($inTraceback && self::isTracebackTerminal($trimmed)) {
                    $current['message'] = self::clip($trimmed);
                    $entries[] = $current;
                    $current = null;
                    $inTraceback = false;

                    continue;
                }

                if (self::isGenericHeader($current['message']) && self::looksLikeExceptionLine($detailLine)) {
                    $current['message'] = self::clip("{$current['message']} — {$detailLine}");
                }

                continue;
            }

            if ($current !== null) {
                $entries[] = $current;
                $current = null;
                $inTraceback = false;
                $expectPanicReason = false;
            }

            $classified = self::classify($parsed['level'], $parsed['body']);

            if ($classified === null) {
                continue;
            }

            $message = self::clip($classified['message']);

            if ($message === '') {
                continue;
            }

            $current = [
                'id' => '',
                'severity' => $classified['severity'],
                'source' => $source,
                'label' => $label,
                'message' => $message,
                'at' => $parsed['timestamp'],
                'count' => 1,
                'details' => [],
            ];
            $inTraceback = str_starts_with($message, 'Traceback (most recent call last):');
            $expectPanicReason = preg_match('/panicked at .+:\s*$/i', $message) === 1;
        }

        if ($current !== null) {
            $entries[] = $current;
        }

        return self::collapseAndLimit($entries, $limit);
    }

    /**
     * Parses a Minecraft crash report, JVM hs_err log, or generic crash file.
     *
     * @return Event
     */
    public static function fromCrashReport(
        string $label,
        string $content,
        ?string $modifiedAt = null,
        string $timezone = 'UTC',
    ): array {
        $head = mb_strlen($content, '8bit') > self::MAX_CRASH_HEAD_BYTES
            ? mb_substr($content, 0, self::MAX_CRASH_HEAD_BYTES, '8bit')
            : $content;
        $text = self::cleanText($head);
        $zone = self::timezone($timezone);

        if (str_contains($text, 'Minecraft Crash Report')) {
            return self::parseMinecraftCrash($label, $text, $modifiedAt, $zone);
        }

        if (str_contains($text, 'A fatal error has been detected by the Java Runtime Environment')) {
            return self::parseJvmCrash($label, $text, $modifiedAt, $zone);
        }

        $lines = array_values(array_filter(array_map('mb_trim', preg_split('/\n/', $text) ?: []), static fn (string $line): bool => $line !== ''));
        $message = $lines[0] ?? "Crash report: {$label}";
        $details = array_map(self::clip(...), array_slice($lines, 1, self::MAX_DETAIL_LINES));
        $at = self::parseDateTime($modifiedAt, $zone)?->format(DATE_ATOM);

        return [
            'id' => self::eventId('crash-report', $label, $message, $at),
            'severity' => 'crash',
            'source' => 'crash-report',
            'label' => $label,
            'message' => self::clip($message),
            'at' => $at,
            'count' => 1,
            'details' => $details,
        ];
    }

    /**
     * Detects running -> offline and running -> unreachable transitions in chronological samples.
     *
     * @param  list<SampleRow>  $samples  Oldest first.
     * @param  Limits  $limits
     * @return list<Event> Newest first.
     */
    public static function transitions(array $samples, array $limits, int $limit = 10): array
    {
        $events = [];
        $previous = null;

        foreach ($samples as $sample) {
            if ($previous !== null && $previous['state'] === State::RUNNING) {
                $at = DateTimeImmutable::createFromTimestamp($sample['t'])->format(DATE_ATOM);

                if ($sample['state'] === State::OFFLINE) {
                    $memPercent = $limits['memory'] > 0 ? round($previous['memory'] / $limits['memory'] * 100, 1) : null;
                    $possibleOom = $memPercent !== null && $memPercent >= 95.0;
                    $message = $possibleOom
                        ? sprintf('Server stopped while memory was at %.1f%% (possible OOM)', $memPercent)
                        : 'Server went offline unexpectedly (running → offline)';

                    $memText = $limits['memory'] > 0
                        ? sprintf('%d / %d MiB (%.1f%%)', $previous['memory'], $limits['memory'], $memPercent)
                        : "{$previous['memory']} MiB";
                    $details = [
                        sprintf('Last running sample: CPU %.1f%%, Memory %s, Disk %d MiB.', $previous['cpu'], $memText, $previous['disk']),
                    ];

                    $events[] = [
                        'id' => self::eventId('monitor', 'transition', $message, $at),
                        'severity' => $possibleOom ? 'crash' : 'warning',
                        'source' => 'monitor',
                        'label' => 'Monitor',
                        'message' => $message,
                        'at' => $at,
                        'count' => 1,
                        'details' => $details,
                    ];
                } elseif ($sample['state'] === State::UNREACHABLE) {
                    $message = 'Node became unreachable while server was running';
                    $events[] = [
                        'id' => self::eventId('monitor', 'unreachable', $message, $at),
                        'severity' => 'error',
                        'source' => 'monitor',
                        'label' => 'Monitor',
                        'message' => $message,
                        'at' => $at,
                        'count' => 1,
                        'details' => [],
                    ];
                }
            }

            $previous = $sample;
        }

        return array_slice(array_reverse($events), 0, max(1, $limit));
    }

    /**
     * Formats a recorded monitoring alert as a live incident event.
     *
     * @return Event
     */
    public static function fromAlert(
        int $id,
        string $metric,
        string $description,
        float $value,
        float $peak,
        string $startedAt,
        ?string $endedAt,
    ): array {
        $hasPercent = in_array($metric, ['cpu', 'memory', 'disk'], true);
        $message = $hasPercent
            ? sprintf('%s (peak %.1f%%)', $description, $peak)
            : $description;

        $severity = match (true) {
            $metric === 'offline' => 'crash',
            $endedAt === null => 'error',
            default => 'warning',
        };

        $details = [];

        if ($endedAt === null) {
            $details[] = $hasPercent
                ? sprintf('Status: open · current %.1f%%, peak %.1f%%.', $value, $peak)
                : 'Status: open.';
        } else {
            $details[] = $hasPercent
                ? sprintf('Status: cleared · peak %.1f%%.', $peak)
                : 'Status: cleared.';
        }

        return [
            'id' => "alert:{$id}",
            'severity' => $severity,
            'source' => 'alert',
            'label' => 'Alert',
            'message' => $message,
            'at' => $startedAt,
            'count' => 1,
            'details' => $details,
        ];
    }

    /**
     * Picks the newest readable crash report files from a directory listing.
     *
     * @param  list<FileEntry>  $entries
     * @return list<FileEntry>
     */
    public static function pickCrashReports(array $entries, int $limit = 3, int $maxBytes = 262_144): array
    {
        $files = array_values(array_filter($entries, static function (array $entry) use ($maxBytes): bool {
            if (! $entry['file'] || $entry['symlink'] || $entry['size'] <= 0 || $entry['size'] > $maxBytes) {
                return false;
            }

            $lower = mb_strtolower($entry['name']);

            return str_ends_with($lower, '.txt') || str_ends_with($lower, '.log');
        }));

        usort($files, static fn (array $a, array $b): int => strcmp((string) $b['modified'], (string) $a['modified']) ?: strcmp($b['name'], $a['name']));

        return array_slice($files, 0, max(1, $limit));
    }

    /**
     * Picks the newest readable JVM hs_err crash files from a root listing.
     *
     * @param  list<FileEntry>  $entries
     * @return list<FileEntry>
     */
    public static function pickJvmCrashLogs(array $entries, int $limit = 2, int $maxBytes = 262_144): array
    {
        $files = array_values(array_filter($entries, static function (array $entry) use ($maxBytes): bool {
            if (! $entry['file'] || $entry['symlink'] || $entry['size'] <= 0 || $entry['size'] > $maxBytes) {
                return false;
            }

            $lower = mb_strtolower($entry['name']);

            return str_starts_with($lower, 'hs_err_pid') && str_ends_with($lower, '.log');
        }));

        usort($files, static fn (array $a, array $b): int => strcmp((string) $b['modified'], (string) $a['modified']) ?: strcmp($b['name'], $a['name']));

        return array_slice($files, 0, max(1, $limit));
    }

    /**
     * Picks the highest-priority readable active log file from a directory listing.
     *
     * @param  list<FileEntry>  $entries
     * @return FileEntry|null
     */
    public static function pickLogFile(array $entries, int $maxBytes = 2_097_152): ?array
    {
        $byLower = [];

        foreach ($entries as $entry) {
            if (! $entry['file'] || $entry['symlink'] || $entry['size'] <= 0 || $entry['size'] > $maxBytes) {
                continue;
            }

            $byLower[mb_strtolower($entry['name'])] = $entry;
        }

        foreach (self::LOG_CANDIDATES as $candidate) {
            if (isset($byLower[$candidate])) {
                return $byLower[$candidate];
            }
        }

        return null;
    }

    /**
     * Merges events from all sources, deduplicating overlapping log/console entries and sorting newest first.
     *
     * @param  list<list<Event>>  $lists
     * @return list<Event>
     */
    public static function merge(array $lists, int $limit = 40): array
    {
        $merged = [];

        foreach ($lists as $list) {
            foreach ($list as $event) {
                $duplicateIndex = self::findDuplicate($merged, $event);

                if ($duplicateIndex === null) {
                    $merged[] = $event;

                    continue;
                }

                $existing = $merged[$duplicateIndex];
                $preferIncoming = self::eventRichness($event) > self::eventRichness($existing);
                $base = $preferIncoming ? $event : $existing;
                $other = $preferIncoming ? $existing : $event;

                $base['count'] = max($base['count'], $other['count']);

                if ($base['at'] === null && $other['at'] !== null) {
                    $base['at'] = $other['at'];
                }

                if (count($other['details']) > count($base['details'])) {
                    $base['details'] = $other['details'];
                }

                if ((self::SEVERITY_RANK[$other['severity']] ?? 0) > (self::SEVERITY_RANK[$base['severity']] ?? 0)) {
                    $base['severity'] = $other['severity'];
                }

                $merged[$duplicateIndex] = $base;
            }
        }

        usort($merged, static function (array $a, array $b): int {
            $timeA = $a['at'] !== null ? strtotime($a['at']) : false;
            $timeB = $b['at'] !== null ? strtotime($b['at']) : false;

            if ($timeA !== false && $timeB !== false && $timeA !== $timeB) {
                return $timeB <=> $timeA;
            }

            if ($timeA === false && $timeB !== false) {
                return $a['source'] === 'console' ? -1 : 1;
            }

            if ($timeA !== false && $timeB === false) {
                return $b['source'] === 'console' ? 1 : -1;
            }

            return (self::SEVERITY_RANK[$b['severity']] ?? 0) <=> (self::SEVERITY_RANK[$a['severity']] ?? 0);
        });

        return array_slice($merged, 0, max(1, $limit));
    }

    /**
     * Counts events by severity.
     *
     * @param  list<Event>  $events
     * @return array{crash: int, error: int, warning: int}
     */
    public static function counts(array $events): array
    {
        $counts = ['crash' => 0, 'error' => 0, 'warning' => 0];

        foreach ($events as $event) {
            if (isset($counts[$event['severity']])) {
                $counts[$event['severity']]++;
            }
        }

        return $counts;
    }

    /**
     * Reads live telemetry, console output, crash reports and the active log via callbacks.
     * Checks the root listing before entering subdirectories (Wings 1.13 returns 500 for missing dirs)
     * and catches every daemon error so the endpoint degrades cleanly.
     *
     * @param  callable(): array<string, mixed>  $readState
     * @param  callable(): list<string>  $readConsole
     * @param  callable(string): list<FileEntry>  $listDir
     * @param  callable(string, int): string  $readFile
     * @return array{
     *     resources: array<string, mixed>|null,
     *     crash_events: list<Event>,
     *     log_events: list<Event>,
     *     console_events: list<Event>,
     *     notice: string|null,
     * }
     */
    public static function collect(
        callable $readState,
        callable $readConsole,
        callable $listDir,
        callable $readFile,
        string $now,
        string $timezone = 'UTC',
    ): array {
        $resources = null;
        $stateFailed = false;

        try {
            $resources = $readState();
        } catch (Throwable) {
            $stateFailed = true;
        }

        $consoleEvents = [];
        $consoleFailed = false;

        try {
            $lines = $readConsole();

            if ($lines !== []) {
                $consoleEvents = self::fromLog(implode("\n", $lines), 'console', 'Console', $now, $timezone, 20);
            }
        } catch (Throwable) {
            $consoleFailed = true;
        }

        $crashEvents = [];
        $logEvents = [];
        $filesFailed = false;

        try {
            $root = $listDir('/');
            $directories = [];

            foreach ($root as $entry) {
                if (! $entry['file'] && ! $entry['symlink']) {
                    $directories[mb_strtolower($entry['name'])] = $entry['name'];
                }
            }

            if (isset($directories['crash-reports'])) {
                $crashDir = $directories['crash-reports'];

                try {
                    foreach (self::pickCrashReports($listDir("/{$crashDir}"), 3, self::MAX_CRASH_FILE_BYTES) as $file) {
                        $path = "{$crashDir}/{$file['name']}";

                        try {
                            $content = $readFile("/{$path}", self::MAX_CRASH_FILE_BYTES);
                            $crashEvents[] = self::fromCrashReport($path, $content, $file['modified'], $timezone);
                        } catch (Throwable) {
                            // Skip individual unreadable files.
                        }
                    }
                } catch (Throwable) {
                    // Skip unreadable crash-reports directory.
                }
            }

            foreach (self::pickJvmCrashLogs($root, 2, self::MAX_CRASH_FILE_BYTES) as $file) {
                try {
                    $content = $readFile("/{$file['name']}", self::MAX_CRASH_FILE_BYTES);
                    $crashEvents[] = self::fromCrashReport($file['name'], $content, $file['modified'], $timezone);
                } catch (Throwable) {
                    // Skip individual unreadable files.
                }
            }

            $logPath = null;
            $logEntry = null;

            if (isset($directories['logs'])) {
                $logsDir = $directories['logs'];

                try {
                    $picked = self::pickLogFile($listDir("/{$logsDir}"), self::MAX_LOG_FILE_BYTES);

                    if ($picked !== null) {
                        $logPath = "{$logsDir}/{$picked['name']}";
                        $logEntry = $picked;
                    }
                } catch (Throwable) {
                    // Fall back to root log files if logs directory could not be listed.
                }
            }

            if ($logPath === null) {
                $picked = self::pickLogFile($root, self::MAX_LOG_FILE_BYTES);

                if ($picked !== null) {
                    $logPath = $picked['name'];
                    $logEntry = $picked;
                }
            }

            if ($logPath !== null && $logEntry !== null) {
                try {
                    $content = $readFile("/{$logPath}", self::MAX_LOG_FILE_BYTES);
                    $logEvents = self::fromLog($content, 'log', $logPath, $logEntry['modified'] ?? $now, $timezone, 25);
                } catch (Throwable) {
                    // Skip unreadable log file.
                }
            }
        } catch (Throwable) {
            $filesFailed = true;
        }

        $notice = match (true) {
            $stateFailed && $consoleFailed && $filesFailed => 'Could not reach the node for live telemetry or log files. Showing recorded monitoring incidents.',
            $consoleFailed && $filesFailed => 'Could not read live console or log files from the node. Showing recorded monitoring incidents.',
            default => null,
        };

        return [
            'resources' => $resources,
            'crash_events' => $crashEvents,
            'log_events' => $logEvents,
            'console_events' => $consoleEvents,
            'notice' => $notice,
        ];
    }

    /** @return array{timestamp: string|null, level: string|null, body: string} */
    private static function parseLine(string $line, ?DateTimeImmutable $reference, DateTimeZone $zone): array
    {
        $trimmed = mb_trim($line);

        // Minecraft / Forge / Fabric / Paper: [14:23:01] [Server thread/ERROR]: msg
        // or [24Dec2026 14:23:01.123] [Server thread/ERROR] [logger]: msg
        if (preg_match('/^\[(?<ts>\d{1,2}[A-Za-z]{3}\d{4}\s+\d{2}:\d{2}:\d{2}(?:\.\d+)?|\d{4}-\d{2}-\d{2}[T\s]\d{2}:\d{2}:\d{2}(?:[.,]\d+)?(?:Z|[+-]\d{2}:?\d{2})?|\d{2}:\d{2}:\d{2}(?:\.\d+)?)\]\s*\[[^\]\/]*\/(?<level>FATAL|CRITICAL|ERROR|SEVERE|WARN|WARNING|INFO|DEBUG|TRACE)\](?:\s*\[[^\]]+\])?:?\s*(?<body>.*)$/i', $trimmed, $m) === 1) {
            return [
                'timestamp' => self::normalizeTimestamp($m['ts'], $reference, $zone),
                'level' => self::normalizeLevel($m['level']),
                'body' => mb_trim($m['body']),
            ];
        }

        // Paper / Purpur short form: [14:23:01 ERROR]: msg
        if (preg_match('/^\[(?<ts>\d{4}-\d{2}-\d{2}[T\s]\d{2}:\d{2}:\d{2}(?:[.,]\d+)?|\d{2}:\d{2}:\d{2}(?:\.\d+)?)\s+(?<level>FATAL|CRITICAL|ERROR|SEVERE|WARN|WARNING|INFO|DEBUG|TRACE)\]:?\s*(?<body>.*)$/i', $trimmed, $m) === 1) {
            return [
                'timestamp' => self::normalizeTimestamp($m['ts'], $reference, $zone),
                'level' => self::normalizeLevel($m['level']),
                'body' => mb_trim($m['body']),
            ];
        }

        // Bracketed timestamp + bracketed level: [14:23:01] [ERROR]: msg
        if (preg_match('/^\[(?<ts>\d{4}-\d{2}-\d{2}[T\s]\d{2}:\d{2}:\d{2}(?:[.,]\d+)?(?:Z|[+-]\d{2}:?\d{2})?|\d{2}:\d{2}:\d{2}(?:\.\d+)?)\]\s*\[(?<level>FATAL|CRITICAL|ERROR|SEVERE|WARN|WARNING|INFO|DEBUG|TRACE)\]:?\s*(?<body>.*)$/i', $trimmed, $m) === 1) {
            return [
                'timestamp' => self::normalizeTimestamp($m['ts'], $reference, $zone),
                'level' => self::normalizeLevel($m['level']),
                'body' => mb_trim($m['body']),
            ];
        }

        // ISO / date-time prefix + optional level: 2026-12-24 14:23:01 [ERROR] msg or 2026-12-24T14:23:01Z ERROR: msg
        if (preg_match('/^\[?(?<ts>\d{4}[-\/]\d{2}[-\/]\d{2}[T\s]\d{2}:\d{2}:\d{2}(?:[.,]\d+)?(?:Z|[+-]\d{2}:?\d{2})?)\]?\s+(?:\[(?<blevel>FATAL|CRITICAL|PANIC|ERROR|SEVERE|ERR|WARN|WARNING|INFO|DEBUG|TRACE)\]|(?<plevel>FATAL|CRITICAL|PANIC|ERROR|SEVERE|ERR|WARN|WARNING|INFO|DEBUG|TRACE))[:\s]+(?<body>.*)$/i', $trimmed, $m) === 1) {
            $rawLevel = $m['blevel'] !== '' ? $m['blevel'] : $m['plevel'];

            return [
                'timestamp' => self::normalizeTimestamp($m['ts'], $reference, $zone),
                'level' => self::normalizeLevel($rawLevel),
                'body' => mb_trim($m['body']),
            ];
        }

        // Timestamp only without explicit level: [14:23:01] msg or 2026-12-24 14:23:01 msg
        if (preg_match('/^\[(?<ts>\d{4}-\d{2}-\d{2}[T\s]\d{2}:\d{2}:\d{2}(?:[.,]\d+)?(?:Z|[+-]\d{2}:?\d{2})?|\d{2}:\d{2}:\d{2}(?:\.\d+)?)\]:?\s+(?<body>.*)$/', $trimmed, $m) === 1) {
            return [
                'timestamp' => self::normalizeTimestamp($m['ts'], $reference, $zone),
                'level' => null,
                'body' => mb_trim($m['body']),
            ];
        }

        // Level-only prefix without timestamp: [ERROR] msg or FATAL ERROR: msg
        if (preg_match('/^(?:\[(?<blevel>FATAL|CRITICAL|PANIC|ERROR|SEVERE|WARN|WARNING|INFO|DEBUG|TRACE)\]|(?<plevel>FATAL ERROR|FATAL|CRITICAL|PANIC|SEVERE|ERROR|WARNING|WARN))[:\s]+(?<body>.+)$/i', $trimmed, $m) === 1) {
            $rawLevel = $m['blevel'] !== '' ? $m['blevel'] : $m['plevel'];

            return [
                'timestamp' => null,
                'level' => self::normalizeLevel($rawLevel),
                'body' => mb_trim($m['body']),
            ];
        }

        return [
            'timestamp' => null,
            'level' => null,
            'body' => $trimmed,
        ];
    }

    /** @param array{timestamp: string|null, level: string|null, body: string} $parsed */
    private static function isContinuation(string $rawLine, array $parsed, bool $inTraceback): bool
    {
        $body = $parsed['body'];

        if ($inTraceback) {
            return preg_match('/^\s+/', $rawLine) === 1 || self::isTracebackTerminal(mb_trim($rawLine));
        }

        // Stack frames or chained causes, even when prefixed with a log timestamp/level (Paper/Spigot).
        if (preg_match('/^(?:at\s+(?:[\w.$<>\/@:-]+\(|[^\s]+\s+\([^)]+:\d+\)|\/[^\s]+:\d+)|Caused by:|Suppressed:|\.\.\.\s+\d+\s+more\b)/', $body) === 1) {
            return true;
        }

        // Unprefixed indented line (Java/Node/Rust/Python stack trace or wrapped context).
        if ($parsed['timestamp'] === null && $parsed['level'] === null) {
            if (preg_match('/^(?:\t| {2,})\S/', $rawLine) === 1) {
                return true;
            }

            if (self::looksLikeExceptionLine($body) || str_starts_with($body, 'note: run with `RUST_BACKTRACE')) {
                return true;
            }
        }

        return false;
    }

    /** @return array{severity: 'crash'|'error'|'warning', message: string}|null */
    private static function classify(?string $level, string $body): ?array
    {
        if ($body === '' || $level === 'DEBUG') {
            return null;
        }

        if ($level === 'INFO') {
            // Skip player chat lines like "<Steve> error".
            if (preg_match('/^<[^>]+>\s/', $body) === 1) {
                return null;
            }

            if (preg_match('/^\[STDERR\]:?\s*(.+)$/i', $body, $m) === 1) {
                $inner = mb_trim($m[1]);

                return [
                    'severity' => self::matchesCrash($inner) ? 'crash' : 'error',
                    'message' => $inner,
                ];
            }

            if (self::matchesInfoCrash($body)) {
                return ['severity' => 'crash', 'message' => $body];
            }

            return null;
        }

        if ($level === 'FATAL') {
            return ['severity' => 'crash', 'message' => $body];
        }

        if (self::matchesCrash($body)) {
            return ['severity' => 'crash', 'message' => $body];
        }

        if ($level === 'ERROR') {
            return ['severity' => 'error', 'message' => $body];
        }

        if ($level === 'WARN') {
            if (self::looksLikeExceptionLine($body)) {
                return ['severity' => 'error', 'message' => $body];
            }

            return ['severity' => 'warning', 'message' => $body];
        }

        if (self::matchesUnstructuredError($body)) {
            return ['severity' => 'error', 'message' => $body];
        }

        return null;
    }

    private static function matchesCrash(string $text): bool
    {
        return preg_match(
            '/\b(?:OutOfMemoryError|StackOverflowError|OOMKilled|SIGSEGV|SIGABRT|SIGKILL|SIGBUS)\b'
            .'|Out of memory|Reached heap limit|Java heap space|GC overhead limit exceeded|Container killed due to OOM'
            .'|Segmentation fault|core dumped|Fatal signal|exit(?:ed with)? code 137'
            .'|A fatal error has been detected|This crash report has been saved to:'
            .'|Encountered an unexpected exception|The server has stopped responding'
            .'|Failed to start the minecraft server|panicked at\s|^panic:\s|FATAL ERROR:/i',
            $text
        ) === 1;
    }

    private static function matchesInfoCrash(string $text): bool
    {
        return preg_match(
            '/This crash report has been saved to:|A fatal error has been detected|The server has stopped responding'
            .'|\b(?:OutOfMemoryError|OOMKilled|SIGSEGV|SIGABRT|SIGKILL)\b|Container killed due to OOM|Segmentation fault/i',
            $text
        ) === 1;
    }

    private static function matchesUnstructuredError(string $text): bool
    {
        return preg_match(
            '/^Exception in thread\b|^Traceback \(most recent call last\):|^UnhandledPromiseRejection|^Uncaught\b'
            .'|^[A-Za-z0-9_$.]+(?:Exception|Error)(?::\s|$)'
            .'|FAILED TO BIND TO PORT|Address already in use|\b(?:EADDRINUSE|ECONNREFUSED)\b'
            .'|Could not pass event\b|Error occurred while enabling\b'
            .'|exited with (?:status |exit )?code [1-9]\d*/i',
            $text
        ) === 1;
    }

    private static function isTracebackTerminal(string $line): bool
    {
        return preg_match('/^[A-Za-z_][\w.]*(?:Error|Exception|Interrupt|Exit)(?::\s.*)?$/', $line) === 1;
    }

    private static function looksLikeExceptionLine(string $line): bool
    {
        return preg_match('/^(?:[a-z][a-z0-9_]*\.)+[A-Z][\w$]*(?:Exception|Error)(?::|$)|^[A-Z][\w$]*(?:Exception|Error):/', $line) === 1;
    }

    private static function isGenericHeader(string $message): bool
    {
        return preg_match('/^(?:Encountered an unexpected exception|Exception in server tick loop|Traceback \(most recent call last\):|Unhandled exception)$/i', $message) === 1;
    }

    private static function normalizeLevel(string $raw): string
    {
        return match (mb_strtoupper($raw)) {
            'FATAL', 'FATAL ERROR', 'CRITICAL', 'PANIC' => 'FATAL',
            'ERROR', 'SEVERE', 'ERR' => 'ERROR',
            'WARN', 'WARNING' => 'WARN',
            'INFO' => 'INFO',
            default => 'DEBUG',
        };
    }

    private static function normalizeTimestamp(string $raw, ?DateTimeImmutable $reference, DateTimeZone $zone): ?string
    {
        $raw = str_replace(',', '.', mb_trim($raw));

        // Time-only (e.g. 14:23:01 or 14:23:01.123)
        if (preg_match('/^(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?$/', $raw, $m) === 1) {
            if ($reference === null) {
                return null;
            }

            $candidate = $reference->setTimezone($zone)->setTime((int) $m[1], (int) $m[2], (int) $m[3]);

            if ($candidate->getTimestamp() > $reference->getTimestamp() + 300) {
                $candidate = $candidate->modify('-1 day');
            }

            return $candidate->format(DATE_ATOM);
        }

        // Forge format: 24Dec2026 14:23:01.123
        if (preg_match('/^(\d{1,2}[A-Za-z]{3}\d{4}\s+\d{2}:\d{2}:\d{2})(?:\.\d+)?$/', $raw, $m) === 1) {
            $parsed = DateTimeImmutable::createFromFormat('jMY H:i:s', $m[1], $zone);

            return $parsed !== false ? $parsed->format(DATE_ATOM) : null;
        }

        return self::parseDateTime(str_replace('/', '-', $raw), $zone)?->format(DATE_ATOM);
    }

    /** @return Event */
    private static function parseMinecraftCrash(string $label, string $text, ?string $modifiedAt, DateTimeZone $zone): array
    {
        $description = null;
        $time = null;

        if (preg_match('/^Time:\s*(.+)$/m', $text, $m) === 1) {
            $time = self::parseDateTime(mb_trim($m[1]), $zone);
        }

        if ($time === null && preg_match('/crash-(\d{4}-\d{2}-\d{2})_(\d{2})\.(\d{2})\.(\d{2})/', $label, $m) === 1) {
            $time = self::parseDateTime("{$m[1]} {$m[2]}:{$m[3]}:{$m[4]}", $zone);
        }

        $time ??= self::parseDateTime($modifiedAt, $zone);

        if (preg_match('/^Description:\s*(.+)$/m', $text, $m) === 1) {
            $description = mb_trim($m[1]);
        }

        $details = self::extractMinecraftStack($text);
        $firstCause = $details[0] ?? null;

        if ($description !== null && $firstCause !== null && ! str_starts_with($firstCause, 'at ') && $firstCause !== $description) {
            $message = "{$description}: {$firstCause}";
        } else {
            $message = $description ?? $firstCause ?? "Crash report: {$label}";
        }

        $at = $time?->format(DATE_ATOM);

        return [
            'id' => self::eventId('crash-report', $label, $message, $at),
            'severity' => 'crash',
            'source' => 'crash-report',
            'label' => $label,
            'message' => self::clip($message),
            'at' => $at,
            'count' => 1,
            'details' => $details,
        ];
    }

    /** @return list<string> */
    private static function extractMinecraftStack(string $text): array
    {
        $lines = preg_split('/\n/', $text) ?: [];
        $details = [];
        $afterDescription = false;

        foreach ($lines as $line) {
            $trimmed = mb_trim($line);

            if (! $afterDescription) {
                if (str_starts_with($trimmed, 'Description:')) {
                    $afterDescription = true;
                }

                continue;
            }

            if ($trimmed === '') {
                if ($details !== []) {
                    break;
                }

                continue;
            }

            if (str_starts_with($trimmed, 'A detailed walkthrough') || str_starts_with($trimmed, '-- ') || preg_match('/^-{6,}$/', $trimmed) === 1) {
                break;
            }

            $details[] = self::clip($trimmed);

            if (count($details) >= self::MAX_DETAIL_LINES) {
                break;
            }
        }

        if ($details !== []) {
            return $details;
        }

        // Fall back to the -- Head -- Stacktrace block when no top-level exception precedes it.
        $inStack = false;

        foreach ($lines as $line) {
            $trimmed = mb_trim($line);

            if (! $inStack) {
                if ($trimmed === 'Stacktrace:') {
                    $inStack = true;
                }

                continue;
            }

            if ($trimmed === '' || str_starts_with($trimmed, '-- ')) {
                break;
            }

            $details[] = self::clip($trimmed);

            if (count($details) >= self::MAX_DETAIL_LINES) {
                break;
            }
        }

        return $details;
    }

    /** @return Event */
    private static function parseJvmCrash(string $label, string $text, ?string $modifiedAt, DateTimeZone $zone): array
    {
        $lines = array_map('mb_trim', preg_split('/\n/', $text) ?: []);
        $details = [];
        $signal = null;

        foreach ($lines as $line) {
            if (! str_starts_with($line, '#')) {
                if ($details !== []) {
                    break;
                }

                continue;
            }

            $clean = mb_trim(mb_substr($line, 1));

            if ($clean === '' || str_starts_with($clean, 'If you would like to submit')) {
                continue;
            }

            if ($signal === null && preg_match('/^(?:SIG[A-Z]+|EXCEPTION_[A-Z_]+|Internal Error)\b/', $clean) === 1) {
                $signal = $clean;
            }

            $details[] = self::clip($clean);

            if (count($details) >= self::MAX_DETAIL_LINES) {
                break;
            }
        }

        $at = self::parseDateTime($modifiedAt, $zone)?->format(DATE_ATOM);
        $message = $signal !== null ? "JVM fatal error: {$signal}" : 'A fatal error has been detected by the Java Runtime Environment';

        return [
            'id' => self::eventId('crash-report', $label, $message, $at),
            'severity' => 'crash',
            'source' => 'crash-report',
            'label' => $label,
            'message' => self::clip($message),
            'at' => $at,
            'count' => 1,
            'details' => $details,
        ];
    }

    /**
     * Collapses repeated entries with the same severity and message, keeping the newest timestamp and richest details.
     *
     * @param  list<Event>  $entries  Oldest first.
     * @return list<Event> Newest first.
     */
    private static function collapseAndLimit(array $entries, int $limit): array
    {
        $collapsed = [];
        $indexByKey = [];

        foreach ($entries as $entry) {
            $key = $entry['severity']."\0".mb_strtolower($entry['message']);

            if (isset($indexByKey[$key])) {
                $idx = $indexByKey[$key];
                $collapsed[$idx]['count']++;

                if ($entry['at'] !== null) {
                    $collapsed[$idx]['at'] = $entry['at'];
                }

                if (count($entry['details']) >= count($collapsed[$idx]['details'])) {
                    $collapsed[$idx]['details'] = $entry['details'];
                }

                // Move updated entry to the end so newest-first order reflects latest occurrence.
                $moved = $collapsed[$idx];
                unset($collapsed[$idx]);
                $collapsed = array_values($collapsed);
                $collapsed[] = $moved;
                $indexByKey = [];

                foreach ($collapsed as $i => $item) {
                    $indexByKey[$item['severity']."\0".mb_strtolower($item['message'])] = $i;
                }

                continue;
            }

            $indexByKey[$key] = count($collapsed);
            $collapsed[] = $entry;
        }

        $newestFirst = array_reverse($collapsed);
        $result = [];

        foreach (array_slice($newestFirst, 0, max(1, $limit)) as $item) {
            $item['id'] = self::eventId($item['source'], $item['label'], $item['message'], $item['at']);
            $result[] = $item;
        }

        return $result;
    }

    /**
     * Finds an existing log/console duplicate matching the incoming event.
     *
     * @param  list<Event>  $existing
     * @param  Event  $incoming
     */
    private static function findDuplicate(array $existing, array $incoming): ?int
    {
        if (! in_array($incoming['source'], ['log', 'console'], true)) {
            return null;
        }

        $needle = mb_strtolower($incoming['message']);

        foreach ($existing as $index => $candidate) {
            if (! in_array($candidate['source'], ['log', 'console'], true)) {
                continue;
            }

            if (mb_strtolower($candidate['message']) !== $needle) {
                continue;
            }

            if ($candidate['at'] === null || $incoming['at'] === null) {
                return $index;
            }

            $t1 = strtotime($candidate['at']);
            $t2 = strtotime($incoming['at']);

            if ($t1 !== false && $t2 !== false && abs($t1 - $t2) <= 120) {
                return $index;
            }
        }

        return null;
    }

    /** @param Event $event */
    private static function eventRichness(array $event): int
    {
        return count($event['details']) * 10
            + ($event['at'] !== null ? 5 : 0)
            + ($event['source'] === 'log' ? 2 : 0);
    }

    private static function cleanText(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/\e\][^\x07\e]*(?:\x07|\e\\\\)|\e\[[0-9;?]*[A-Za-z]/', '', $text);
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
    }

    private static function clip(string $line): string
    {
        $line = mb_trim($line);

        return mb_strlen($line) > self::MAX_LINE_LENGTH
            ? mb_substr($line, 0, self::MAX_LINE_LENGTH - 1).'…'
            : $line;
    }

    private static function eventId(string $source, string $label, string $message, ?string $at): string
    {
        return $source.':'.mb_substr(sha1("{$source}|{$label}|{$message}|{$at}"), 0, 12);
    }

    private static function timezone(string $name): DateTimeZone
    {
        try {
            return new DateTimeZone($name !== '' ? $name : 'UTC');
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    private static function parseDateTime(?string $value, DateTimeZone $zone): ?DateTimeImmutable
    {
        if ($value === null || mb_trim($value) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable(mb_trim($value), $zone);
        } catch (Throwable) {
            return null;
        }
    }
}
