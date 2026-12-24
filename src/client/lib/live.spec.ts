import { expect, test } from 'vitest';
import type { History } from '../api';
import { applyStatsPacket, applyStatusUpdate, isConsoleErrorLine, mergeLivePoint, parseStatsPacket } from './live';

test('parses valid websocket stats packets and computes network rates', () => {
    expect(parseStatsPacket('not json')).toBeNull();
    expect(parseStatsPacket('{}')).toBeNull();

    const firstPacket = parseStatsPacket(
        JSON.stringify({
            cpu_absolute: 22.5,
            memory_bytes: 536_870_912,
            disk_bytes: 1_073_741_824,
            uptime: 120_000,
            network: { rx_bytes: 10_000, tx_bytes: 20_000 },
        })
    );
    expect(firstPacket).not.toBeNull();

    const first = applyStatsPacket(firstPacket!, null, 'running', 1_700_000_000_000);
    expect(first.rxRate).toBeNull();
    expect(first.txRate).toBeNull();

    const secondPacket = parseStatsPacket(
        JSON.stringify({
            cpu_absolute: 48.2,
            memory_bytes: 600_000_000,
            disk_bytes: 1_073_741_824,
            uptime: 122_000,
            network: { rx_bytes: 14_000, tx_bytes: 26_000 },
        })
    );
    const second = applyStatsPacket(secondPacket!, first, 'running', 1_700_000_002_000);
    expect(second.rxRate).toBe(2000);
    expect(second.txRate).toBe(3000);

    const offline = applyStatusUpdate('offline', second, 1_700_000_004_000);
    expect(offline.state).toBe('offline');
    expect(offline.cpu).toBe(0);
    expect(offline.diskBytes).toBe(1_073_741_824);
});

test('merges live snapshot into history points cleanly', () => {
    const base: History = {
        range: '1h',
        interval: 5,
        points: [
            { t: 1_700_000_000, cpu: 15, memory: 500, disk: 1000, rx: 10, tx: 20, up: 1 },
            { t: 1_700_000_300, cpu: null, memory: null, disk: null, rx: null, tx: null, up: null },
        ],
        uptime: 100,
        limits: { cpu: 200, memory: 2048, disk: 10240 },
        current: null,
    };

    const snapshot = applyStatsPacket(
        {
            cpu_absolute: 42.4,
            memory_bytes: 1024 * 1_048_576,
            disk_bytes: 2048 * 1_048_576,
            uptime: 60_000,
            network: { rx_bytes: 5000, tx_bytes: 8000 },
        },
        null,
        'running',
        1_700_000_400_000
    );

    // Replaces empty trailing bucket.
    const filled = mergeLivePoint(base, snapshot);
    expect(filled.points).toHaveLength(2);
    expect(filled.points[1]).toMatchObject({ t: 1_700_000_400, cpu: 42.4, memory: 1024, disk: 2048, up: 1 });

    // Appends when trailing bucket already has data.
    const appended = mergeLivePoint(
        { ...base, points: [base.points[0]] },
        snapshot
    );
    expect(appended.points).toHaveLength(2);
    expect(appended.points[1].cpu).toBe(42.4);
});

test('detects console error lines while ignoring info player chat', () => {
    expect(isConsoleErrorLine('\u001b[31m[14:20:00] [Server thread/ERROR]: Failed to bind port\u001b[0m')).toBe(true);
    expect(isConsoleErrorLine('java.lang.OutOfMemoryError: Java heap space')).toBe(true);
    expect(isConsoleErrorLine("thread 'main' panicked at src/main.rs:10:")).toBe(true);
    expect(isConsoleErrorLine('[14:20:00] [Server thread/INFO]: <Steve> I had an error')).toBe(false);
    expect(isConsoleErrorLine('[14:20:00] [Server thread/INFO]: Done (2.4s)!')).toBe(false);
});
