import { useMemo, useState } from 'react';
import {
    Badge,
    Button,
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
    NamedIcon,
    ServerError,
    Spinner,
    TitledGreyBox,
    httpErrorToHuman,
} from '@pterodactyl/sdk';
import type { EventSeverity, MonitoringEvent, ServerLive } from '../api';
import { formatAgo, plural } from '../lib/format';

type Filter = 'all' | EventSeverity;

interface Props {
    data: ServerLive | undefined;
    extraEvents?: MonitoringEvent[];
    loading: boolean;
    error: unknown;
    live: boolean;
    onRetry: () => void;
}

const SEVERITY_BADGE: Record<EventSeverity, { label: string; variant: 'solid' | 'soft'; tone: 'danger' | 'warning' }> = {
    crash: { label: 'Crash', variant: 'solid', tone: 'danger' },
    error: { label: 'Error', variant: 'soft', tone: 'danger' },
    warning: { label: 'Warning', variant: 'soft', tone: 'warning' },
};

export default function RecentErrorsBox({ data, extraEvents = [], loading, error, live, onRetry }: Props) {
    const [filter, setFilter] = useState<Filter>('all');
    const [expanded, setExpanded] = useState<Record<string, boolean>>({});

    const events = useMemo(() => {
        const base = data?.events ?? [];

        if (extraEvents.length === 0) {
            return base;
        }

        const seen = new Set(base.map((item) => item.id));

        return [...extraEvents.filter((item) => !seen.has(item.id)), ...base];
    }, [data?.events, extraEvents]);

    const counts = useMemo(() => {
        const totals: Record<EventSeverity, number> = { crash: 0, error: 0, warning: 0 };

        for (const item of events) {
            totals[item.severity]++;
        }

        return totals;
    }, [events]);

    const shown = filter === 'all' ? events : events.filter((item) => item.severity === filter);
    const toggle = (id: string) => setExpanded((current) => ({ ...current, [id]: !current[id] }));

    const filters: { value: Filter; label: string; count: number }[] = [
        { value: 'all', label: 'All', count: events.length },
        { value: 'crash', label: 'Crashes', count: counts.crash },
        { value: 'error', label: 'Errors', count: counts.error },
        { value: 'warning', label: 'Warnings', count: counts.warning },
    ];

    return (
        <TitledGreyBox
            className='mon:min-w-0'
            title={
                <div className='mon:flex mon:min-w-0 mon:flex-wrap mon:items-center mon:justify-between mon:gap-2'>
                    <h2 className='mon:font-header mon:text-sm mon:font-semibold mon:uppercase mon:tracking-wide mon:text-foreground'>
                        Recent errors &amp; crashes
                    </h2>
                    <div className='mon:flex mon:flex-wrap mon:items-center mon:gap-1.5'>
                        {counts.crash > 0 && (
                            <Badge variant='solid' tone='danger'>
                                {plural(counts.crash, 'crash', 'crashes')}
                            </Badge>
                        )}
                        {counts.error > 0 && (
                            <Badge variant='soft' tone='danger'>
                                {plural(counts.error, 'error')}
                            </Badge>
                        )}
                        {counts.warning > 0 && (
                            <Badge variant='soft' tone='warning'>
                                {plural(counts.warning, 'warning')}
                            </Badge>
                        )}
                    </div>
                </div>
            }
        >
            {error && !data ? (
                <ServerError title='Could not load recent errors' message={httpErrorToHuman(error)} onRetry={onRetry} />
            ) : loading && !data ? (
                <Spinner centered />
            ) : (
                <div className='mon:grid mon:grid-cols-1 mon:gap-3'>
                    {data?.notice && (
                        <p className='mon:flex mon:items-start mon:gap-2 mon:rounded-sm mon:border mon:border-border mon:bg-sunken mon:px-3 mon:py-2 mon:text-xs mon:text-muted-foreground'>
                            <NamedIcon name='info' aria-hidden className='mon:mt-0.5 mon:h-3.5 mon:w-3.5 mon:shrink-0' />
                            <span>{data.notice}</span>
                        </p>
                    )}

                    {events.length > 0 && (
                        <div className='mon:flex mon:flex-wrap mon:gap-1' role='group' aria-label='Filter by severity'>
                            {filters.map((item) =>
                                item.value === filter ? (
                                    <Button key={item.value} size='xsmall' aria-pressed>
                                        {`${item.label} (${item.count})`}
                                    </Button>
                                ) : (
                                    <Button.Text key={item.value} size='xsmall' onClick={() => setFilter(item.value)}>
                                        {`${item.label} (${item.count})`}
                                    </Button.Text>
                                )
                            )}
                        </div>
                    )}

                    {events.length === 0 ? (
                        <Empty size='compact'>
                            <EmptyHeader>
                                <EmptyMedia variant='icon'>
                                    <NamedIcon name='shield-check' />
                                </EmptyMedia>
                                <EmptyTitle>No recent errors or crashes</EmptyTitle>
                                <EmptyDescription>
                                    {live ? 'Watching crash reports, logs and monitoring incidents in real time.' : 'Crash reports, log errors and monitoring incidents appear here.'}
                                </EmptyDescription>
                            </EmptyHeader>
                        </Empty>
                    ) : shown.length === 0 ? (
                        <Empty size='compact'>
                            <EmptyHeader>
                                <EmptyMedia variant='icon'>
                                    <NamedIcon name='filter' />
                                </EmptyMedia>
                                <EmptyTitle>No matching entries</EmptyTitle>
                                <EmptyDescription>There are no entries for this severity filter.</EmptyDescription>
                            </EmptyHeader>
                            <EmptyContent>
                                <Button.Text size='small' onClick={() => setFilter('all')}>
                                    Show all
                                </Button.Text>
                            </EmptyContent>
                        </Empty>
                    ) : (
                        <ul className='mon:grid mon:grid-cols-1 mon:gap-2'>
                            {shown.map((event) => {
                                const badge = SEVERITY_BADGE[event.severity];
                                const isOpen = Boolean(expanded[event.id]);

                                return (
                                    <li key={event.id} className='mon:min-w-0 mon:rounded-sm mon:bg-sunken mon:px-4 mon:py-3'>
                                        <div className='mon:flex mon:flex-wrap mon:items-center mon:justify-between mon:gap-2'>
                                            <div className='mon:flex mon:min-w-0 mon:flex-wrap mon:items-center mon:gap-2'>
                                                <Badge variant={badge.variant} tone={badge.tone}>
                                                    {badge.label}
                                                </Badge>
                                                <span className='mon:truncate mon:text-xs mon:text-muted-foreground' title={event.label}>
                                                    {event.label}
                                                </span>
                                                {event.count > 1 && <Badge variant='soft'>{`×${event.count}`}</Badge>}
                                            </div>
                                            <span
                                                className='mon:shrink-0 mon:text-xs mon:text-muted-foreground'
                                                title={event.at ? new Date(event.at).toLocaleString() : undefined}
                                            >
                                                {event.at ? formatAgo(event.at) : 'Recent'}
                                            </span>
                                        </div>
                                        <p className='mon:mt-1.5 mon:break-words mon:font-mono mon:text-xs mon:leading-relaxed mon:text-foreground'>
                                            {event.message}
                                        </p>
                                        {event.details.length > 0 && (
                                            <div className='mon:mt-2'>
                                                <Button.Text size='xsmall' aria-expanded={isOpen} onClick={() => toggle(event.id)}>
                                                    <NamedIcon name={isOpen ? 'chevron-down' : 'chevron-right'} aria-hidden className='mon:h-3.5 mon:w-3.5' />
                                                    {isOpen ? 'Hide details' : `Show details (${event.details.length})`}
                                                </Button.Text>
                                                {isOpen && (
                                                    <pre className='mon:mt-2 mon:max-h-60 mon:overflow-auto mon:rounded-sm mon:bg-terminal mon:p-3 mon:font-mono mon:text-xs mon:leading-relaxed mon:text-terminal-foreground'>
                                                        {event.details.join('\n')}
                                                    </pre>
                                                )}
                                            </div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </div>
            )}
        </TitledGreyBox>
    );
}
