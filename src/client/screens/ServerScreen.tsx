import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    ServerContentBlock,
    SocketEvent,
    httpErrorToHuman,
    toast,
    useCurrentServerRequired,
    useServerPermission,
    useServerResources,
    useServerWebsocketEvent,
} from '@pterodactyl/sdk';
import {
    acknowledgeServerAlert,
    deleteServerRule,
    getHistory,
    getLive,
    getServer,
    keys,
    savePush,
    saveServerRule,
    type MonitoringEvent,
    type Range,
    type RuleInput,
    type ServerMonitoring,
} from '../api';
import AlertsTable from '../components/AlertsTable';
import HistoryCharts from '../components/HistoryCharts';
import KumaBox from '../components/KumaBox';
import LivePanel from '../components/LivePanel';
import RecentErrorsBox from '../components/RecentErrorsBox';
import RulesBox from '../components/RulesBox';
import {
    applyStatsPacket,
    applyStatusUpdate,
    fromLiveResources,
    fromSdkResources,
    isConsoleErrorLine,
    parseStatsPacket,
    type LiveSnapshot,
} from '../lib/live';

const LIVE_POLL_MS = 8_000;
const ERROR_REFRESH_DEBOUNCE_MS = 1_500;

export default function ServerScreen() {
    const serverAttributes = useCurrentServerRequired().attributes;
    const { identifier, uuid, limits } = serverAttributes;
    const queryClient = useQueryClient();
    const canManage = useServerPermission('ext.monitoring.manage');
    const [range, setRange] = useState<Range>('24h');
    const [liveEnabled, setLiveEnabled] = useState(true);
    const [liveStatus, setLiveStatus] = useState<string | null>(null);
    const [streamSnapshot, setStreamSnapshot] = useState<LiveSnapshot | null>(null);
    const [frozenSnapshot, setFrozenSnapshot] = useState<LiveSnapshot | null>(null);
    const [daemonErrors, setDaemonErrors] = useState<MonitoringEvent[]>([]);
    const refreshTimer = useRef<number | null>(null);
    const previousState = useRef<string | null>(null);

    const history = useQuery({
        queryKey: keys.history(identifier, range),
        queryFn: () => getHistory(identifier, range),
        refetchInterval: liveEnabled ? 60_000 : false,
        refetchIntervalInBackground: false,
        placeholderData: (previous) => previous,
    });
    const data = useQuery({
        queryKey: keys.server(identifier),
        queryFn: () => getServer(identifier),
        refetchInterval: liveEnabled ? 60_000 : false,
        refetchIntervalInBackground: false,
    });
    const liveData = useQuery({
        queryKey: keys.live(identifier),
        queryFn: () => getLive(identifier),
        refetchInterval: liveEnabled ? LIVE_POLL_MS : false,
        refetchIntervalInBackground: false,
        retry: false,
    });
    const sdkResources = useServerResources(uuid);

    const scheduleLiveRefresh = useCallback(() => {
        if (!liveEnabled || refreshTimer.current !== null) {
            return;
        }

        refreshTimer.current = window.setTimeout(() => {
            refreshTimer.current = null;
            void queryClient.invalidateQueries({ queryKey: keys.live(identifier) });
        }, ERROR_REFRESH_DEBOUNCE_MS);
    }, [identifier, liveEnabled, queryClient]);

    useEffect(() => {
        setLiveStatus(null);
        setStreamSnapshot(null);
        setFrozenSnapshot(null);
        setDaemonErrors([]);
        previousState.current = null;

        return () => {
            if (refreshTimer.current !== null) {
                window.clearTimeout(refreshTimer.current);
                refreshTimer.current = null;
            }
        };
    }, [identifier]);

    useServerWebsocketEvent(SocketEvent.STATUS, (state) => {
        if (!liveEnabled) {
            return;
        }

        const now = Date.now();
        const wasRunning = previousState.current === 'running';
        previousState.current = state;
        setLiveStatus(state);
        setStreamSnapshot((prev) => applyStatusUpdate(state, prev, now));

        if (wasRunning && (state === 'offline' || state === 'stopped')) {
            scheduleLiveRefresh();
        }
    });

    useServerWebsocketEvent(SocketEvent.STATS, (raw) => {
        if (!liveEnabled) {
            return;
        }

        const packet = parseStatsPacket(raw);

        if (!packet) {
            return;
        }

        const now = Date.now();
        setStreamSnapshot((prev) => {
            const next = applyStatsPacket(packet, prev, liveStatus, now);
            previousState.current = next.state;

            return next;
        });
    });

    useServerWebsocketEvent(SocketEvent.DAEMON_ERROR, (raw) => {
        if (!liveEnabled) {
            return;
        }

        const message = raw.trim();

        if (message !== '') {
            const now = new Date().toISOString();
            setDaemonErrors((prev) => [
                {
                    id: `daemon:${now}:${message.slice(0, 24)}`,
                    severity: 'error',
                    source: 'console',
                    label: 'Daemon',
                    message,
                    at: now,
                    count: 1,
                    details: [],
                },
                ...prev.slice(0, 4),
            ]);
        }

        scheduleLiveRefresh();
    });

    useServerWebsocketEvent(SocketEvent.CONSOLE_OUTPUT, (line) => {
        if (liveEnabled && isConsoleErrorLine(line)) {
            scheduleLiveRefresh();
        }
    });

    const polledSnapshot = useMemo<LiveSnapshot | null>(() => {
        const sdkAt = sdkResources.data ? sdkResources.dataUpdatedAt || Date.now() : 0;
        const liveAt = liveData.data?.resources ? liveData.dataUpdatedAt || Date.parse(liveData.data.checked_at) || Date.now() : 0;

        if (sdkResources.data && sdkAt >= liveAt) {
            return fromSdkResources(sdkResources.data, sdkAt);
        }

        if (liveData.data?.resources) {
            const parsedAt = Date.parse(liveData.data.checked_at);

            return fromLiveResources(liveData.data.resources, Number.isFinite(parsedAt) ? parsedAt : Date.now());
        }

        return null;
    }, [sdkResources.data, sdkResources.dataUpdatedAt, liveData.data, liveData.dataUpdatedAt]);

    const activeSnapshot = streamSnapshot ?? polledSnapshot;
    const displaySnapshot = liveEnabled ? activeSnapshot : (frozenSnapshot ?? activeSnapshot);

    useEffect(() => {
        if (activeSnapshot?.state) {
            previousState.current = activeSnapshot.state;
        }
    }, [activeSnapshot?.state]);

    const toggleLive = () => {
        if (liveEnabled) {
            setFrozenSnapshot(activeSnapshot);
            setLiveEnabled(false);

            if (refreshTimer.current !== null) {
                window.clearTimeout(refreshTimer.current);
                refreshTimer.current = null;
            }
        } else {
            setFrozenSnapshot(null);
            setLiveEnabled(true);
            void liveData.refetch();
        }
    };

    const refreshAll = () => {
        void Promise.all([liveData.refetch(), history.refetch(), data.refetch()]).then(([liveResult]) => {
            if (!liveEnabled && liveResult.data?.resources) {
                const parsedAt = Date.parse(liveResult.data.checked_at);
                setFrozenSnapshot(fromLiveResources(liveResult.data.resources, Number.isFinite(parsedAt) ? parsedAt : Date.now()));
            }
        });
    };

    const update = (result: ServerMonitoring) => queryClient.setQueryData(keys.server(identifier), result);
    const onError = (error: unknown) => toast.error(httpErrorToHuman(error));

    const saving = useMutation({ mutationFn: ({ input, id }: { input: RuleInput; id?: number; done: () => void }) => saveServerRule(identifier, input, id), onSuccess: (result, { done }) => (update(result), done()), onError });
    const removal = useMutation({ mutationFn: ({ id }: { id: number; done: () => void }) => deleteServerRule(identifier, id), onSuccess: (result, { done }) => (update(result), done()), onError });
    const acknowledging = useMutation({ mutationFn: (id: number) => acknowledgeServerAlert(identifier, id), onSuccess: update, onError });
    const pushing = useMutation({
        mutationFn: (url: string | null) => savePush(identifier, url),
        onSuccess: (result, url) => (update(result), toast.success(url ? 'Connected. The first heartbeat is sent with the next sample.' : 'Disconnected from Uptime Kuma.')),
        onError,
    });

    const chartLimits = history.data?.limits ?? { cpu: limits.cpu, memory: limits.memory, disk: limits.disk };

    return (
        <ServerContentBlock title='Monitoring'>
            <LivePanel
                snapshot={displaySnapshot}
                limits={chartLimits}
                live={liveEnabled}
                refreshing={liveData.isFetching || history.isFetching}
                onToggleLive={toggleLive}
                onRefresh={refreshAll}
            />
            <HistoryCharts history={history.data} error={history.error} range={range} onRange={setRange} live={displaySnapshot} />
            <div className='mon:mt-6 mon:grid mon:grid-cols-1 mon:gap-6 mon:lg:grid-cols-3'>
                <div className='mon:grid mon:min-w-0 mon:grid-cols-1 mon:content-start mon:gap-6 mon:lg:col-span-2'>
                    <RecentErrorsBox
                        data={liveData.data}
                        extraEvents={daemonErrors}
                        loading={liveData.isPending}
                        error={liveData.error}
                        live={liveEnabled}
                        onRetry={() => void liveData.refetch()}
                    />
                    {data.data && (
                        <section className='mon:min-w-0'>
                            <h2 className='mon:mb-3 mon:font-header mon:text-sm mon:font-semibold mon:uppercase mon:tracking-wide mon:text-foreground'>Alerts</h2>
                            <AlertsTable alerts={data.data.alerts} canAcknowledge={canManage} pending={acknowledging.isPending} onAcknowledge={(id) => acknowledging.mutate(id)} />
                        </section>
                    )}
                </div>
                {data.data && (
                    <div className='mon:grid mon:min-w-0 mon:grid-cols-1 mon:content-start mon:gap-6'>
                        <RulesBox
                            title='Alert rules'
                            rules={data.data.rules}
                            channels={data.data.channels}
                            canManage={canManage}
                            saving={saving.isPending}
                            removing={removal.isPending}
                            onSave={(input, id, done) => saving.mutate({ input, id, done })}
                            onDelete={(id, done) => removal.mutate({ id, done })}
                        />
                        {canManage && <KumaBox push={data.data.push} interval={history.data?.interval ?? 5} pending={pushing.isPending} onSave={(url) => pushing.mutate(url)} />}
                    </div>
                )}
            </div>
        </ServerContentBlock>
    );
}
