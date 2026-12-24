import { afterEach, beforeAll, beforeEach, expect, test, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { createExtensionTestHost, createTestServer } from '@pterodactyl/sdk/testing';
import * as api from '../api';
import ServerScreen from './ServerScreen';

const defaultLive = (): api.ServerLive => ({
    checked_at: '2026-12-24T14:25:00+00:00',
    resources: {
        state: 'running',
        suspended: false,
        cpu: 31.4,
        memory_bytes: 1_073_741_824,
        disk_bytes: 2_147_483_648,
        rx_bytes: 524_288,
        tx_bytes: 1_048_576,
        uptime_ms: 3_720_000,
    },
    events: [
        {
            id: 'crash-report:1',
            severity: 'crash',
            source: 'crash-report',
            label: 'crash-reports/crash-2026-12-24_14.20.00-server.txt',
            message: 'Exception in server tick loop: java.lang.OutOfMemoryError: Java heap space',
            at: '2026-12-24T14:20:00+00:00',
            count: 1,
            details: [
                'java.lang.OutOfMemoryError: Java heap space',
                'at net.minecraft.world.level.chunk.LevelChunk.tick(LevelChunk.java:142)',
            ],
        },
        {
            id: 'log:2',
            severity: 'error',
            source: 'log',
            label: 'logs/latest.log',
            message: 'Could not pass event PlayerJoinEvent to MyPlugin v1.2',
            at: '2026-12-24T14:22:00+00:00',
            count: 3,
            details: ['java.lang.NullPointerException: item is null'],
        },
        {
            id: 'log:3',
            severity: 'warning',
            source: 'log',
            label: 'logs/latest.log',
            message: "Can't keep up! Is the server overloaded?",
            at: '2026-12-24T14:23:00+00:00',
            count: 2,
            details: [],
        },
    ],
    counts: { crash: 1, error: 1, warning: 1 },
    notice: null,
});

vi.mock('@pterodactyl/sdk', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@pterodactyl/sdk')>()),
    useServerResources: () => ({ data: undefined, dataUpdatedAt: 0 }),
}));

vi.mock('../api', async (importOriginal) => ({
    ...(await importOriginal<typeof import('../api')>()),
    getHistory: vi.fn(),
    getServer: vi.fn(),
    getLive: vi.fn(),
}));

let host: ReturnType<typeof createExtensionTestHost> | undefined;

beforeAll(() => {
    globalThis.ResizeObserver ??= class {
        observe() {}
        disconnect() {}
        unobserve() {}
    } as unknown as typeof ResizeObserver;
});

beforeEach(() => {
    vi.mocked(api.getHistory).mockResolvedValue({
        range: '24h',
        interval: 5,
        points: [
            { t: 1_700_000_000, cpu: 12, memory: 900, disk: 270, rx: 100, tx: 50, up: 1 },
            { t: 1_700_000_300, cpu: 30, memory: 950, disk: 271, rx: 120, tx: 80, up: 1 },
        ],
        uptime: 99.5,
        limits: { cpu: 200, memory: 2048, disk: 10240 },
        current: null,
    });
    vi.mocked(api.getServer).mockResolvedValue({
        rules: [{ id: 1, metric: 'memory', threshold: 90, minutes: 5, cooldown: 60, enabled: true, channels: [], description: 'Memory above 90% for 5 min', owner: 'alex', mine: false }],
        alerts: [{ id: 3, rule: 'Memory above 90% for 5 min', metric: 'memory', global: false, server: null, node: null, value: 95, peak: 97.5, started_at: new Date().toISOString(), resolved_at: null, acknowledged_at: null }],
        channels: [],
        push: null,
    });
    vi.mocked(api.getLive).mockResolvedValue(defaultLive());
});

afterEach(() => {
    cleanup();
    host?.dispose();
    host = undefined;
    vi.clearAllMocks();
});

function renderScreen(permissions: string[]) {
    host = createExtensionTestHost({ extensionId: 'monitoring', prefix: 'mon', server: createTestServer({ owner: false, permissions }) });
    render(<ServerScreen />, { wrapper: host.Wrapper });

    return host;
}

test('shows live telemetry, uptime, charts, alerts and rules', async () => {
    renderScreen(['ext.monitoring.read', 'ext.monitoring.manage']);

    expect(await screen.findByText('99.50%')).toBeTruthy();
    expect(screen.getByText('Live')).toBeTruthy();
    expect(await screen.findByText('Running')).toBeTruthy();
    expect(screen.getAllByText('31.4%').length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText('1h 2m')).toBeTruthy();
    expect(screen.getByText('CPU Load')).toBeTruthy();
    expect(await screen.findByText('97.5%')).toBeTruthy();
    expect(screen.getByText('Set up by alex')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Mark as seen' })).toBeTruthy();
    expect(screen.getByText('Uptime Kuma')).toBeTruthy();
});

test('updates telemetry in real time over websocket and pauses when toggled', async () => {
    const testHost = renderScreen(['ext.monitoring.read']);

    expect(await screen.findByText('Running')).toBeTruthy();

    act(() => {
        testHost.emitWebsocket(
            'stats',
            JSON.stringify({
                cpu_absolute: 77.8,
                memory_bytes: 1_610_612_736,
                disk_bytes: 2_147_483_648,
                uptime: 7_320_000,
                network: { rx_bytes: 600_000, tx_bytes: 1_200_000 },
            })
        );
    });

    expect((await screen.findAllByText('77.8%')).length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText('2h 2m')).toBeTruthy();

    // Pause freezes live telemetry and ignores incoming websocket stats.
    fireEvent.click(screen.getByRole('button', { name: 'Pause' }));
    expect(screen.getByText('Paused')).toBeTruthy();

    act(() => {
        testHost.emitWebsocket(
            'stats',
            JSON.stringify({
                cpu_absolute: 11.1,
                memory_bytes: 536_870_912,
                disk_bytes: 2_147_483_648,
                uptime: 7_330_000,
                network: { rx_bytes: 610_000, tx_bytes: 1_210_000 },
            })
        );
    });

    expect(screen.queryByText('11.1%')).toBeNull();
    expect(screen.getAllByText('77.8%').length).toBeGreaterThanOrEqual(1);

    // Resume re-enables live updates and refetches /live.
    const callsBefore = vi.mocked(api.getLive).mock.calls.length;
    fireEvent.click(screen.getByRole('button', { name: 'Resume' }));
    expect(screen.getByText('Live')).toBeTruthy();
    await waitFor(() => expect(vi.mocked(api.getLive).mock.calls.length).toBeGreaterThan(callsBefore));

    act(() => {
        testHost.emitWebsocket('status', 'offline');
    });
    expect((await screen.findAllByText('Offline')).length).toBeGreaterThanOrEqual(1);
});

test('shows recent errors & crashes with filtering, expandable details and live daemon errors', async () => {
    const testHost = renderScreen(['ext.monitoring.read']);

    expect(await screen.findByText('Recent errors & crashes')).toBeTruthy();
    expect(await screen.findByText('Exception in server tick loop: java.lang.OutOfMemoryError: Java heap space')).toBeTruthy();
    expect(screen.getByText('Could not pass event PlayerJoinEvent to MyPlugin v1.2')).toBeTruthy();
    expect(screen.getByText('×3')).toBeTruthy();

    // Expand stack trace details on the crash report.
    fireEvent.click(screen.getByRole('button', { name: 'Show details (2)' }));
    expect(screen.getByText(/LevelChunk\.tick\(LevelChunk\.java:142\)/)).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Hide details' }));
    expect(screen.queryByText(/LevelChunk\.tick\(LevelChunk\.java:142\)/)).toBeNull();

    // Filter to crashes only.
    fireEvent.click(screen.getByRole('button', { name: 'Crashes (1)' }));
    expect(screen.getByText('Exception in server tick loop: java.lang.OutOfMemoryError: Java heap space')).toBeTruthy();
    expect(screen.queryByText('Could not pass event PlayerJoinEvent to MyPlugin v1.2')).toBeNull();

    // Switch back to All and emit a live daemon error.
    fireEvent.click(screen.getByRole('button', { name: 'All (3)' }));
    act(() => {
        testHost.emitWebsocket('daemon error', 'Container terminated with OOM');
    });
    expect(await screen.findByText('Container terminated with OOM')).toBeTruthy();
});

test('shows empty state and node notice when no errors exist', async () => {
    vi.mocked(api.getLive).mockResolvedValue({
        checked_at: '2026-12-24T14:25:00+00:00',
        resources: null,
        events: [],
        counts: { crash: 0, error: 0, warning: 0 },
        notice: 'Could not reach the node for live telemetry or log files. Showing recorded monitoring incidents.',
    });

    renderScreen(['ext.monitoring.read']);

    expect(await screen.findByText('No recent errors or crashes')).toBeTruthy();
    expect(screen.getByText(/Could not reach the node/)).toBeTruthy();
});

test('shows error state with retry when live endpoint fails', async () => {
    vi.mocked(api.getLive)
        .mockRejectedValueOnce(new Error('Gateway timeout'))
        .mockResolvedValueOnce({
            checked_at: '2026-12-24T14:25:00+00:00',
            resources: null,
            events: [],
            counts: { crash: 0, error: 0, warning: 0 },
            notice: null,
        });

    renderScreen(['ext.monitoring.read']);

    expect(await screen.findByText('Could not load recent errors')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
    expect(await screen.findByText('No recent errors or crashes')).toBeTruthy();
});

test('is read only without the manage permission', async () => {
    renderScreen(['ext.monitoring.read']);

    expect(await screen.findByText('97.5%')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'New rule' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Mark as seen' })).toBeNull();
    expect(screen.queryByText('Uptime Kuma')).toBeNull();
});
