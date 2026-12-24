import { Activity, Clock, Cpu, HardDrive, MemoryStick, Network } from 'lucide-react';
import { Badge, Button, NamedIcon, Stat } from '@pterodactyl/sdk';
import { formatBytes, formatMiB, formatUptime } from '../lib/format';
import { stateMeta, usageTone, type LiveSnapshot } from '../lib/live';

interface Props {
    snapshot: LiveSnapshot | null;
    limits: { cpu: number; memory: number; disk: number };
    live: boolean;
    refreshing: boolean;
    onToggleLive: () => void;
    onRefresh: () => void;
}

const formatClock = (timestampMs: number) => new Date(timestampMs).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit', second: '2-digit' });

export default function LivePanel({ snapshot, limits, live, refreshing, onToggleLive, onRefresh }: Props) {
    const meta = stateMeta(snapshot?.state ?? null, snapshot?.suspended ?? false);
    const running = snapshot?.state === 'running';

    const cpuPercent = running && limits.cpu > 0 ? Math.min(100, (snapshot.cpu / limits.cpu) * 100) : null;
    const memoryMiB = snapshot ? snapshot.memoryBytes / 1_048_576 : 0;
    const memoryPercent = running && limits.memory > 0 ? Math.min(100, (memoryMiB / limits.memory) * 100) : null;
    const diskMiB = snapshot ? snapshot.diskBytes / 1_048_576 : 0;
    const diskPercent = snapshot && limits.disk > 0 ? Math.min(100, (diskMiB / limits.disk) * 100) : null;

    const networkValue = !snapshot
        ? '–'
        : !running
          ? 'Offline'
          : snapshot.rxRate !== null && snapshot.txRate !== null
            ? `${formatBytes(snapshot.rxRate)}/s ↓ · ${formatBytes(snapshot.txRate)}/s ↑`
            : `${formatBytes(snapshot.rxBytes)} ↓ · ${formatBytes(snapshot.txBytes)} ↑`;

    return (
        <section aria-label='Live telemetry' className='mon:mb-6'>
            <div className='mon:mb-3 mon:flex mon:flex-wrap mon:items-center mon:justify-between mon:gap-3'>
                <div className='mon:flex mon:flex-wrap mon:items-center mon:gap-2'>
                    <Badge variant='soft' tone={live ? 'success' : 'neutral'}>
                        {live ? 'Live' : 'Paused'}
                    </Badge>
                    <span className='mon:text-xs mon:text-muted-foreground'>
                        {snapshot ? `Updated ${formatClock(snapshot.at)}` : 'Waiting for live telemetry…'}
                    </span>
                </div>
                <div className='mon:flex mon:items-center mon:gap-1'>
                    <Button.Text size='small' onClick={onToggleLive}>
                        <NamedIcon name={live ? 'pause' : 'play'} aria-hidden className='mon:h-3.5 mon:w-3.5' />
                        {live ? 'Pause' : 'Resume'}
                    </Button.Text>
                    <Button.Text size='small' isLoading={refreshing} onClick={onRefresh}>
                        <NamedIcon name='refresh-cw' aria-hidden className='mon:h-3.5 mon:w-3.5' />
                        Refresh
                    </Button.Text>
                </div>
            </div>
            <div className='mon:grid mon:grid-cols-2 mon:gap-3 mon:sm:grid-cols-3 mon:xl:grid-cols-6'>
                <Stat
                    label='State'
                    value={meta.label}
                    icon={Activity}
                    tone={meta.tone}
                    unavailable={!snapshot}
                    className='mon:h-full mon:min-w-0'
                />
                <Stat
                    label='CPU'
                    value={!snapshot ? '–' : running ? `${snapshot.cpu.toFixed(1)}%` : 'Offline'}
                    limit={running && limits.cpu > 0 ? `/ ${limits.cpu}%` : undefined}
                    meter={cpuPercent}
                    tone={usageTone(cpuPercent)}
                    icon={Cpu}
                    unavailable={!running}
                    className='mon:h-full mon:min-w-0'
                />
                <Stat
                    label='Memory'
                    value={!snapshot ? '–' : running ? formatBytes(snapshot.memoryBytes) : 'Offline'}
                    limit={running && limits.memory > 0 ? `/ ${formatMiB(limits.memory)}` : undefined}
                    meter={memoryPercent}
                    tone={usageTone(memoryPercent)}
                    icon={MemoryStick}
                    unavailable={!running}
                    className='mon:h-full mon:min-w-0'
                />
                <Stat
                    label='Disk'
                    value={snapshot ? formatBytes(snapshot.diskBytes) : '–'}
                    limit={snapshot && limits.disk > 0 ? `/ ${formatMiB(limits.disk)}` : undefined}
                    meter={diskPercent}
                    tone={usageTone(diskPercent)}
                    icon={HardDrive}
                    unavailable={!snapshot}
                    className='mon:h-full mon:min-w-0'
                />
                <Stat
                    label='Network'
                    value={networkValue}
                    icon={Network}
                    tone='neutral'
                    unavailable={!running}
                    className='mon:h-full mon:min-w-0'
                />
                <Stat
                    label='Uptime'
                    value={!snapshot ? '–' : running ? formatUptime(snapshot.uptimeMs) : 'Offline'}
                    icon={Clock}
                    tone='neutral'
                    unavailable={!running}
                    className='mon:h-full mon:min-w-0'
                />
            </div>
        </section>
    );
}
