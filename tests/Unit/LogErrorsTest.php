<?php

declare(strict_types=1);

namespace Monitoring\Tests\Unit;

use Monitoring\Support\LogErrors;
use Monitoring\Support\State;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LogErrorsTest extends TestCase
{
    public function test_parses_minecraft_logs_groups_stacks_and_ignores_info_chat(): void
    {
        $log = <<<'LOG'
[14:20:01] [Server thread/INFO]: Starting minecraft server version 1.21.4
[14:21:05] [Server thread/INFO]: <Steve> I had an error in chat
[14:22:10] [Server thread/WARN]: Can't keep up! Is the server overloaded?
[14:22:30] [Server thread/ERROR]: Encountered an unexpected exception
net.minecraft.ReportedException: Ticking entity
	at net.minecraft.server.MinecraftServer.tickChildren(MinecraftServer.java:1520)
	at net.minecraft.server.dedicated.DedicatedServer.tickChildren(DedicatedServer.java:446)
Caused by: java.lang.OutOfMemoryError: Java heap space
	at com.example.Mod.onTick(Mod.java:88)
[14:22:31] [Server thread/INFO]: This crash report has been saved to: /home/container/crash-reports/crash-2026-12-24_14.22.31-server.txt
LOG;

        $events = LogErrors::fromLog($log, 'log', 'logs/latest.log', '2026-12-24T14:25:00+00:00', 'UTC');

        $this->assertCount(3, $events);
        // Newest first.
        $this->assertSame('crash', $events[0]['severity']);
        $this->assertStringContainsString('This crash report has been saved to:', $events[0]['message']);
        $this->assertSame('2026-12-24T14:22:31+00:00', $events[0]['at']);

        $this->assertSame('crash', $events[1]['severity']);
        $this->assertSame('Encountered an unexpected exception — net.minecraft.ReportedException: Ticking entity', $events[1]['message']);
        $this->assertCount(5, $events[1]['details']);
        $this->assertStringContainsString('Caused by: java.lang.OutOfMemoryError', $events[1]['details'][3]);

        $this->assertSame('warning', $events[2]['severity']);
        $this->assertSame("Can't keep up! Is the server overloaded?", $events[2]['message']);
    }

    public function test_groups_paper_timestamped_stack_frames_and_elevates_warn_exceptions(): void
    {
        $log = <<<'LOG'
[14:23:01 WARN]: java.lang.NullPointerException: Cannot invoke "Object.toString()"
[14:23:01 WARN]: 	at Plugin.jar//com.example.Plugin.run(Plugin.java:42)
[14:23:01 WARN]: 	at TRANSFORMER/minecraft@1.21.1/net.minecraft.server.MinecraftServer.tick(MinecraftServer.java:900)
[14:23:01 WARN]: Caused by: java.io.IOException: Broken pipe
[14:23:01 WARN]: 	at java.base/sun.nio.ch.FileDispatcherImpl.write0(Native Method)
[14:23:02 INFO]: Done
LOG;

        $events = LogErrors::fromLog($log, 'log', 'logs/latest.log', '2026-12-24T14:25:00+00:00', 'UTC');

        $this->assertCount(1, $events);
        $this->assertSame('error', $events[0]['severity']);
        $this->assertSame('java.lang.NullPointerException: Cannot invoke "Object.toString()"', $events[0]['message']);
        $this->assertCount(4, $events[0]['details']);
        $this->assertSame('at Plugin.jar//com.example.Plugin.run(Plugin.java:42)', $events[0]['details'][0]);
        $this->assertSame('Caused by: java.io.IOException: Broken pipe', $events[0]['details'][2]);
    }

    public function test_parses_python_node_rust_and_linux_crashes(): void
    {
        $log = <<<'LOG'
Traceback (most recent call last):
  File "/app/bot.py", line 42, in main
    run()
RuntimeError: database connection lost

TypeError: Cannot read properties of undefined (reading 'id')
    at handleMessage (/app/index.js:88:15)
    at /app/server.js:12:4

thread 'worker' panicked at src/net.rs:120:9:
index out of bounds: the len is 3 but the index is 5
note: run with `RUST_BACKTRACE=1` environment variable to display a backtrace

FATAL ERROR: Reached heap limit Allocation failed - JavaScript heap out of memory
Segmentation fault (core dumped)
LOG;

        $events = LogErrors::fromLog($log, 'console', 'Console');

        $this->assertCount(5, $events);
        $this->assertSame('crash', $events[0]['severity']);
        $this->assertSame('Segmentation fault (core dumped)', $events[0]['message']);

        $this->assertSame('crash', $events[1]['severity']);
        $this->assertStringContainsString('Reached heap limit', $events[1]['message']);

        $this->assertSame('crash', $events[2]['severity']);
        $this->assertStringContainsString("thread 'worker' panicked at src/net.rs:120:9:", $events[2]['message']);
        $this->assertStringContainsString('index out of bounds', $events[2]['message']);
        $this->assertCount(2, $events[2]['details']);

        $this->assertSame('error', $events[3]['severity']);
        $this->assertSame("TypeError: Cannot read properties of undefined (reading 'id')", $events[3]['message']);
        $this->assertCount(2, $events[3]['details']);

        $this->assertSame('error', $events[4]['severity']);
        $this->assertSame('RuntimeError: database connection lost', $events[4]['message']);
        $this->assertGreaterThanOrEqual(2, count($events[4]['details']));
    }

    public function test_collapses_repeated_entries_and_rolls_back_midnight_timestamps(): void
    {
        $log = <<<'LOG'
[23:58:10] [Server thread/WARN]: Can't keep up!
[23:59:10] [Server thread/WARN]: Can't keep up!
[00:01:05] [Server thread/WARN]: Can't keep up!
LOG;

        $events = LogErrors::fromLog($log, 'log', 'logs/latest.log', '2026-12-24T00:05:00+00:00', 'UTC');

        $this->assertCount(1, $events);
        $this->assertSame(3, $events[0]['count']);
        $this->assertSame('2026-12-24T00:01:05+00:00', $events[0]['at']);

        // Verify a single pre-midnight entry rolls back to the previous day.
        $beforeMidnight = LogErrors::fromLog('[23:58:10] [Server thread/ERROR]: Disk full', 'log', 'logs/latest.log', '2026-12-24T00:05:00+00:00', 'UTC');
        $this->assertSame('2026-12-23T23:58:10+00:00', $beforeMidnight[0]['at']);
    }

    public function test_tail_caps_by_bytes_drops_partial_first_line_and_strips_ansi(): void
    {
        $prefix = str_repeat("üüüü line\n", 40);
        $tailLine = "\e[31m[14:00:00 ERROR]: Boom\e[0m\n";
        $raw = $prefix.$tailLine;

        $tailed = LogErrors::tail($raw, 64);

        $this->assertLessThanOrEqual(64, mb_strlen($tailed, '8bit'));
        $this->assertStringNotContainsString("\e[", $tailed);
        $this->assertStringContainsString('[14:00:00 ERROR]: Boom', $tailed);
        // First line must be complete, not a truncated fragment.
        $firstLine = explode("\n", $tailed)[0];
        $this->assertTrue($firstLine === 'üüüü line' || $firstLine === '[14:00:00 ERROR]: Boom');
    }

    public function test_parses_minecraft_crash_report_and_jvm_hs_err_log(): void
    {
        $crash = <<<'CRASH'
---- Minecraft Crash Report ----
// Shall we play a game?

Time: 2026-12-24 14:23:01
Description: Exception in server tick loop

java.lang.OutOfMemoryError: Java heap space
	at net.minecraft.world.level.chunk.LevelChunk.tick(LevelChunk.java:142)
	at net.minecraft.server.level.ServerLevel.tickChunk(ServerLevel.java:510)

A detailed walkthrough of the error, its code path and all known details is as follows:
---------------------------------------------------------------------------------------
CRASH;

        $event = LogErrors::fromCrashReport('crash-reports/crash-2026-12-24_14.23.01-server.txt', $crash, null, 'UTC');

        $this->assertSame('crash', $event['severity']);
        $this->assertSame('crash-report', $event['source']);
        $this->assertSame('2026-12-24T14:23:01+00:00', $event['at']);
        $this->assertSame('Exception in server tick loop: java.lang.OutOfMemoryError: Java heap space', $event['message']);
        $this->assertCount(3, $event['details']);

        $hsErr = <<<'JVM'
#
# A fatal error has been detected by the Java Runtime Environment:
#
#  SIGSEGV (0xb) at pc=0x00007f1234, pid=123, tid=456
#
# Problematic frame:
# V  [libjvm.so+0x12345]  G1ParScanThreadState::trim_queue()+0x42
#
JVM;

        $jvm = LogErrors::fromCrashReport('hs_err_pid123.log', $hsErr, '2026-12-24T15:00:00+00:00', 'UTC');

        $this->assertSame('crash', $jvm['severity']);
        $this->assertStringContainsString('SIGSEGV', $jvm['message']);
        $this->assertSame('2026-12-24T15:00:00+00:00', $jvm['at']);
        $this->assertGreaterThanOrEqual(3, count($jvm['details']));
    }

    public function test_detects_transitions_and_possible_oom_from_samples(): void
    {
        $samples = [
            ['t' => 1_700_000_000, 'state' => State::RUNNING, 'cpu' => 45.0, 'memory' => 2000, 'disk' => 500],
            ['t' => 1_700_000_300, 'state' => State::OFFLINE, 'cpu' => 0.0, 'memory' => 0, 'disk' => 500],
            ['t' => 1_700_000_600, 'state' => State::RUNNING, 'cpu' => 20.0, 'memory' => 800, 'disk' => 500],
            ['t' => 1_700_000_900, 'state' => State::UNREACHABLE, 'cpu' => 0.0, 'memory' => 0, 'disk' => 0],
            ['t' => 1_700_001_200, 'state' => State::RUNNING, 'cpu' => 25.0, 'memory' => 900, 'disk' => 500],
            ['t' => 1_700_001_500, 'state' => State::OFFLINE, 'cpu' => 0.0, 'memory' => 0, 'disk' => 500],
        ];

        $events = LogErrors::transitions($samples, ['cpu' => 200, 'memory' => 2048, 'disk' => 10240]);

        $this->assertCount(3, $events);
        // Newest first.
        $this->assertSame('warning', $events[0]['severity']);
        $this->assertStringContainsString('offline unexpectedly', $events[0]['message']);

        $this->assertSame('error', $events[1]['severity']);
        $this->assertStringContainsString('unreachable', $events[1]['message']);

        $this->assertSame('crash', $events[2]['severity']);
        $this->assertStringContainsString('possible OOM', $events[2]['message']);
    }

    public function test_formats_alerts_and_deduplicates_console_and_log_entries(): void
    {
        $logEvent = LogErrors::fromLog(
            "[14:23:01] [Server thread/ERROR]: Failed to bind port\n\tat io.netty.Bootstrap.bind(Bootstrap.java:10)",
            'log',
            'logs/latest.log',
            '2026-12-24T14:25:00+00:00',
            'UTC',
        );
        $consoleEvent = LogErrors::fromLog(
            '[14:23:01] [Server thread/ERROR]: Failed to bind port',
            'console',
            'Console',
            '2026-12-24T14:25:00+00:00',
            'UTC',
        );
        $alert = LogErrors::fromAlert(7, 'memory', 'Memory above 90% for 5 min', 94.2, 97.5, '2026-12-24T14:24:00+00:00', null);

        $merged = LogErrors::merge([$logEvent, $consoleEvent, [$alert]]);

        $this->assertCount(2, $merged);
        $this->assertSame('alert:7', $merged[0]['id']);
        $this->assertSame('error', $merged[0]['severity']);
        $this->assertSame('logs/latest.log', $merged[1]['label']);
        $this->assertCount(1, $merged[1]['details']);
        $this->assertSame(['crash' => 0, 'error' => 2, 'warning' => 0], LogErrors::counts($merged));
    }

    public function test_collect_skips_missing_directories_and_survives_wings_errors(): void
    {
        $listed = [];

        // Non-Minecraft server with neither crash-reports/ nor logs/ directory.
        $clean = LogErrors::collect(
            static fn (): array => ['state' => 'running', 'suspended' => false, 'cpu' => 12.5, 'memory_bytes' => 512_000_000, 'disk_bytes' => 1_000_000, 'rx_bytes' => 0, 'tx_bytes' => 0, 'uptime_ms' => 60_000],
            static fn (): array => ['2026-12-24T14:20:00Z ERROR Connection refused'],
            static function (string $dir) use (&$listed): array {
                $listed[] = $dir;

                return [
                    ['name' => 'server.js', 'size' => 1024, 'file' => true, 'symlink' => false, 'modified' => '2026-12-24T14:00:00+00:00'],
                    ['name' => 'error.log', 'size' => 128, 'file' => true, 'symlink' => false, 'modified' => '2026-12-24T14:21:00+00:00'],
                    ['name' => 'latest.log', 'size' => 10_000_000, 'file' => true, 'symlink' => false, 'modified' => '2026-12-24T14:22:00+00:00'],
                    ['name' => 'crash.log', 'size' => 256, 'file' => true, 'symlink' => true, 'modified' => '2026-12-24T14:22:00+00:00'],
                ];
            },
            static function (string $path): string {
                if ($path === '/error.log') {
                    return "2026-12-24T14:21:00Z FATAL Out of memory\n";
                }

                throw new RuntimeException("Unexpected file read: {$path}");
            },
            '2026-12-24T14:25:00+00:00',
            'UTC',
        );

        // Must NEVER list missing /crash-reports or /logs on Wings 1.13.
        $this->assertSame(['/'], $listed);
        $this->assertNull($clean['notice']);
        $this->assertNotNull($clean['resources']);
        $this->assertCount(1, $clean['console_events']);
        $this->assertCount(1, $clean['log_events']);
        $this->assertSame('crash', $clean['log_events'][0]['severity']);

        // Unreachable Wings degrades gracefully without throwing.
        $unreachable = LogErrors::collect(
            static fn (): array => throw new RuntimeException('Wings unreachable'),
            static fn (): array => throw new RuntimeException('Wings unreachable'),
            static fn (): array => throw new RuntimeException('Wings unreachable'),
            static fn (): string => throw new RuntimeException('Wings unreachable'),
            '2026-12-24T14:25:00+00:00',
            'UTC',
        );

        $this->assertNull($unreachable['resources']);
        $this->assertSame([], $unreachable['crash_events']);
        $this->assertSame([], $unreachable['log_events']);
        $this->assertSame([], $unreachable['console_events']);
        $this->assertNotNull($unreachable['notice']);
    }

    public function test_collect_isolates_partial_file_failures_and_reads_crash_reports(): void
    {
        $result = LogErrors::collect(
            static fn (): array => ['state' => 'offline', 'suspended' => false, 'cpu' => 0.0, 'memory_bytes' => 0, 'disk_bytes' => 1024, 'rx_bytes' => 0, 'tx_bytes' => 0, 'uptime_ms' => 0],
            static fn (): array => throw new RuntimeException('Console unavailable'),
            static fn (string $dir): array => match ($dir) {
                '/' => [
                    ['name' => 'crash-reports', 'size' => 0, 'file' => false, 'symlink' => false, 'modified' => null],
                    ['name' => 'logs', 'size' => 0, 'file' => false, 'symlink' => false, 'modified' => null],
                ],
                '/crash-reports' => [
                    ['name' => 'crash-2026-12-24_14.00.00-server.txt', 'size' => 512, 'file' => true, 'symlink' => false, 'modified' => '2026-12-24T14:00:00+00:00'],
                    ['name' => 'crash-2026-12-24_14.10.00-server.txt', 'size' => 512, 'file' => true, 'symlink' => false, 'modified' => '2026-12-24T14:10:00+00:00'],
                    ['name' => 'old.txt.gz', 'size' => 128, 'file' => true, 'symlink' => false, 'modified' => '2026-12-24T14:15:00+00:00'],
                ],
                '/logs' => [
                    ['name' => 'latest.log', 'size' => 256, 'file' => true, 'symlink' => false, 'modified' => '2026-12-24T14:12:00+00:00'],
                ],
                default => throw new RuntimeException("Unexpected dir {$dir}"),
            },
            static fn (string $path): string => match ($path) {
                '/crash-reports/crash-2026-12-24_14.10.00-server.txt' => throw new RuntimeException('File locked'),
                '/crash-reports/crash-2026-12-24_14.00.00-server.txt' => "---- Minecraft Crash Report ----\nTime: 2026-12-24 14:00:00\nDescription: Watching Server\n\njava.lang.Error: Watchdog\n",
                '/logs/latest.log' => "[14:11:00] [Server thread/ERROR]: Chunk corrupt\n",
                default => throw new RuntimeException("Unexpected file {$path}"),
            },
            '2026-12-24T14:20:00+00:00',
            'UTC',
        );

        $this->assertNull($result['notice']);
        $this->assertCount(1, $result['crash_events']);
        $this->assertStringContainsString('Watching Server', $result['crash_events'][0]['message']);
        $this->assertCount(1, $result['log_events']);
        $this->assertSame('Chunk corrupt', $result['log_events'][0]['message']);
    }

    public function test_handles_stderr_info_lines_timezone_and_crash_fallbacks(): void
    {
        $log = <<<'LOG'
[14:20:00] [Server thread/INFO]: [STDERR] java.lang.IllegalStateException: Bad state
[14:20:01] [Server thread/INFO]: [STDERR] java.lang.OutOfMemoryError: Java heap space
LOG;

        $events = LogErrors::fromLog($log, 'log', 'logs/latest.log', '2026-12-24T15:00:00+01:00', 'Europe/Berlin');

        $this->assertCount(2, $events);
        $this->assertSame('crash', $events[0]['severity']);
        $this->assertSame('2026-12-24T14:20:01+01:00', $events[0]['at']);
        $this->assertSame('error', $events[1]['severity']);

        $headOnlyCrash = <<<'CRASH'
---- Minecraft Crash Report ----
// Oops

Description: Ticking block entity

A detailed walkthrough of the error, its code path and all known details is as follows:
-- Head --
Thread: Server thread
Stacktrace:
	at net.minecraft.world.level.Level.tickBlockEntities(Level.java:512)
CRASH;

        $report = LogErrors::fromCrashReport('crash-reports/crash-2026-12-24_14.15.30-server.txt', $headOnlyCrash, null, 'Europe/Berlin');

        $this->assertSame('2026-12-24T14:15:30+01:00', $report['at']);
        $this->assertSame('Ticking block entity', $report['message']);
        $this->assertSame(['at net.minecraft.world.level.Level.tickBlockEntities(Level.java:512)'], $report['details']);
    }
}
