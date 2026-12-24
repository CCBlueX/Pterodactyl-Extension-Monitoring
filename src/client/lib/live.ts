import type { SdkServerResources, StatProps } from '@pterodactyl/sdk';
import type { History, LiveResources, Point } from '../api';

export interface StatsPacket {
    cpu_absolute: number;
    memory_bytes: number;
    disk_bytes: number;
    uptime?: number;
    network: {
        rx_bytes: number;
        tx_bytes: number;
    };
}

export interface LiveSnapshot {
    state: string;
    suspended: boolean;
    cpu: number;
    memoryBytes: number;
    diskBytes: number;
    rxBytes: number;
    txBytes: number;
    rxRate: number | null;
    txRate: number | null;
    uptimeMs: number;
    at: number;
    stream: 'websocket' | 'poll';
}

const isFiniteNum = (value: unknown): value is number => typeof value === 'number' && Number.isFinite(value);

export function parseStatsPacket(raw: string): StatsPacket | null {
    try {
        const parsed: unknown = JSON.parse(raw);

        if (typeof parsed !== 'object' || parsed === null) {
            return null;
        }

        const record = parsed as Record<string, unknown>;
        const network = record.network as Record<string, unknown> | undefined;

        if (
            !isFiniteNum(record.cpu_absolute) ||
            !isFiniteNum(record.memory_bytes) ||
            !isFiniteNum(record.disk_bytes) ||
            typeof network !== 'object' ||
            network === null ||
            !isFiniteNum(network.rx_bytes) ||
            !isFiniteNum(network.tx_bytes)
        ) {
            return null;
        }

        const uptime = record.uptime;

        if (uptime !== undefined && !isFiniteNum(uptime)) {
            return null;
        }

        return {
            cpu_absolute: record.cpu_absolute,
            memory_bytes: record.memory_bytes,
            disk_bytes: record.disk_bytes,
            uptime,
            network: {
                rx_bytes: network.rx_bytes,
                tx_bytes: network.tx_bytes,
            },
        };
    } catch {
        return null;
    }
}

export function computeRates(
    prev: Pick<LiveSnapshot, 'at' | 'rxBytes' | 'txBytes'> | null,
    rxBytes: number,
    txBytes: number,
    at: number
): { rxRate: number | null; txRate: number | null } {
    if (!prev || at <= prev.at) {
        return { rxRate: null, txRate: null };
    }

    const seconds = (at - prev.at) / 1000;

    return {
        rxRate: Math.max(0, rxBytes - prev.rxBytes) / seconds,
        txRate: Math.max(0, txBytes - prev.txBytes) / seconds,
    };
}

export function fromLiveResources(resources: LiveResources, at: number, prev: LiveSnapshot | null = null): LiveSnapshot {
    const running = resources.state === 'running';
    const rates = running ? computeRates(prev, resources.rx_bytes, resources.tx_bytes, at) : { rxRate: null, txRate: null };

    return {
        state: resources.state,
        suspended: resources.suspended,
        cpu: resources.cpu,
        memoryBytes: resources.memory_bytes,
        diskBytes: resources.disk_bytes,
        rxBytes: resources.rx_bytes,
        txBytes: resources.tx_bytes,
        rxRate: rates.rxRate,
        txRate: rates.txRate,
        uptimeMs: resources.uptime_ms,
        at,
        stream: 'poll',
    };
}

export function fromSdkResources(resources: SdkServerResources, at: number, prev: LiveSnapshot | null = null): LiveSnapshot {
    const { current_state, is_suspended, resources: usage } = resources.attributes;

    return fromLiveResources(
        {
            state: current_state === 'stopped' ? 'offline' : current_state,
            suspended: is_suspended,
            cpu: usage.cpu_absolute,
            memory_bytes: usage.memory_bytes,
            disk_bytes: usage.disk_bytes,
            rx_bytes: usage.network_rx_bytes,
            tx_bytes: usage.network_tx_bytes,
            uptime_ms: usage.uptime,
        },
        at,
        prev
    );
}

export function applyStatsPacket(packet: StatsPacket, prev: LiveSnapshot | null, status: string | null, at: number): LiveSnapshot {
    const inferred = (packet.uptime ?? 0) > 0 || packet.cpu_absolute > 0 || packet.memory_bytes > 0 ? 'running' : 'offline';
    const state = status ?? prev?.state ?? inferred;
    const running = state === 'running';
    const rates = running ? computeRates(prev, packet.network.rx_bytes, packet.network.tx_bytes, at) : { rxRate: null, txRate: null };

    return {
        state,
        suspended: prev?.suspended ?? false,
        cpu: packet.cpu_absolute,
        memoryBytes: packet.memory_bytes,
        diskBytes: packet.disk_bytes,
        rxBytes: packet.network.rx_bytes,
        txBytes: packet.network.tx_bytes,
        rxRate: rates.rxRate,
        txRate: rates.txRate,
        uptimeMs: packet.uptime ?? prev?.uptimeMs ?? 0,
        at,
        stream: 'websocket',
    };
}

export function applyStatusUpdate(state: string, prev: LiveSnapshot | null, at: number): LiveSnapshot {
    const normalized = state === 'stopped' ? 'offline' : state;
    const offline = normalized === 'offline';

    return {
        state: normalized,
        suspended: prev?.suspended ?? false,
        cpu: offline ? 0 : (prev?.cpu ?? 0),
        memoryBytes: offline ? 0 : (prev?.memoryBytes ?? 0),
        diskBytes: prev?.diskBytes ?? 0,
        rxBytes: offline ? 0 : (prev?.rxBytes ?? 0),
        txBytes: offline ? 0 : (prev?.txBytes ?? 0),
        rxRate: offline ? null : (prev?.rxRate ?? null),
        txRate: offline ? null : (prev?.txRate ?? null),
        uptimeMs: offline ? 0 : (prev?.uptimeMs ?? 0),
        at,
        stream: 'websocket',
    };
}

/** Merges the current live snapshot into the trailing bucket (or appends it) so history charts reflect real time. */
export function mergeLivePoint(history: History, live: LiveSnapshot | null): History {
    if (!live || history.uptime === null || history.points.length === 0) {
        return history;
    }

    const t = Math.floor(live.at / 1000);
    const running = live.state === 'running';
    const point: Point = {
        t,
        cpu: running ? Math.round(live.cpu * 100) / 100 : null,
        memory: running ? Math.round((live.memoryBytes / 1_048_576) * 10) / 10 : null,
        disk: Math.round((live.diskBytes / 1_048_576) * 10) / 10,
        rx: running ? live.rxRate : null,
        tx: running ? live.txRate : null,
        up: running ? 1 : 0,
    };

    const last = history.points[history.points.length - 1];

    if (last.up === null && t >= last.t) {
        return { ...history, points: [...history.points.slice(0, -1), point] };
    }

    if (t > last.t) {
        return { ...history, points: [...history.points, point] };
    }

    return history;
}

const ANSI = /\u001b\[[0-9;?]*[A-Za-z]/g;

/** Lightweight check for live console lines that should trigger a debounced refresh of recent errors. */
export function isConsoleErrorLine(raw: string): boolean {
    const line = raw.replace(ANSI, '').trim();

    if (!line || /\[[^\]/]*\/INFO\]:?\s*<[^>]+>\s/i.test(line)) {
        return false;
    }

    return (
        /(?:\/|\s|\[)(?:FATAL|CRITICAL|PANIC|ERROR|SEVERE)(?:\]|:|\s)/i.test(line) ||
        /\b(?:OutOfMemoryError|StackOverflowError|OOMKilled|SIGSEGV|SIGABRT|SIGKILL)\b|Segmentation fault|Traceback \(most recent call last\):|This crash report has been saved to:|panicked at\s|FATAL ERROR:|Exception in thread\b/i.test(line)
    );
}

export function stateMeta(state: string | null, suspended: boolean): { label: string; tone: StatProps['tone'] } {
    if (suspended) {
        return { label: 'Suspended', tone: 'danger' };
    }

    switch (state) {
        case 'running':
            return { label: 'Running', tone: 'success' };
        case 'starting':
            return { label: 'Starting', tone: 'warning' };
        case 'stopping':
            return { label: 'Stopping', tone: 'warning' };
        case 'offline':
        case 'stopped':
            return { label: 'Offline', tone: 'danger' };
        default:
            return { label: 'Checking', tone: 'neutral' };
    }
}

export function usageTone(percent: number | null): StatProps['tone'] {
    if (percent === null) return 'neutral';
    if (percent >= 90) return 'danger';
    if (percent >= 75) return 'warning';

    return 'neutral';
}
