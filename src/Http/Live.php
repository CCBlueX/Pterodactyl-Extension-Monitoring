<?php

declare(strict_types=1);

namespace Monitoring\Http;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Monitoring\Models\Alert;
use Monitoring\Models\Sample;
use Monitoring\Panel\Panel;
use Monitoring\Support\LogErrors;
use Pterodactyl\Models\Server;

/**
 * Live telemetry, crash reports, log errors and recorded incidents for one server.
 */
final readonly class Live
{
    private const int CACHE_SECONDS = 5;

    public function __construct(private Panel $panel) {}

    /** @return array<string, mixed> */
    public function for(Server $server): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $now = CarbonImmutable::now($timezone);

        $daemon = $this->readDaemon($server, $now, $timezone);
        $transitions = $this->transitions($server, $now);
        $alerts = $this->alerts($server, $now);

        $events = LogErrors::merge([
            $daemon['crash_events'],
            $daemon['log_events'],
            $daemon['console_events'],
            $transitions,
            $alerts,
        ], 40);

        return [
            'checked_at' => $now->toAtomString(),
            'resources' => $daemon['resources'],
            'events' => $events,
            'counts' => LogErrors::counts($events),
            'notice' => $daemon['notice'],
        ];
    }

    /**
     * @return array{
     *     resources: array<string, mixed>|null,
     *     crash_events: list<array<string, mixed>>,
     *     log_events: list<array<string, mixed>>,
     *     console_events: list<array<string, mixed>>,
     *     notice: string|null,
     * }
     */
    private function readDaemon(Server $server, CarbonImmutable $now, string $timezone): array
    {
        $cacheKey = "ext:monitoring:live:{$server->id}";
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        $result = LogErrors::collect(
            fn (): array => $this->panel->serverState($server),
            fn (): array => $this->panel->consoleLines($server),
            fn (string $directory): array => $this->panel->listDirectory($server, $directory),
            fn (string $path, int $maxBytes): string => $this->panel->readFile($server, $path, $maxBytes),
            $now->toAtomString(),
            $timezone,
        );

        if ($result['notice'] === null) {
            Cache::put($cacheKey, $result, self::CACHE_SECONDS);
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function transitions(Server $server, CarbonImmutable $now): array
    {
        $samples = Sample::query()
            ->where('server_id', $server->id)
            ->where('sampled_at', '>=', $now->subDay())
            ->orderBy('sampled_at')
            ->get(['sampled_at', 'state', 'cpu', 'memory', 'disk'])
            ->map(static fn (Sample $sample): array => [
                't' => $sample->sampled_at->getTimestamp(),
                'state' => $sample->state,
                'cpu' => $sample->cpu,
                'memory' => $sample->memory,
                'disk' => $sample->disk,
            ])
            ->all();

        return LogErrors::transitions($samples, ['cpu' => $server->cpu, 'memory' => $server->memory, 'disk' => $server->disk], 10);
    }

    /** @return list<array<string, mixed>> */
    private function alerts(Server $server, CarbonImmutable $now): array
    {
        return Alert::query()
            ->with('rule')
            ->where('server_id', $server->id)
            ->whereHas('rule', static fn ($query) => $query->whereNotNull('server_id'))
            ->where(static fn ($query) => $query->whereNull('resolved_at')->orWhere('started_at', '>=', $now->subDay()))
            ->latest('started_at')
            ->limit(10)
            ->get()
            ->map(static fn (Alert $alert): array => LogErrors::fromAlert(
                $alert->id,
                $alert->rule->metric,
                $alert->rule->describe(),
                $alert->value,
                $alert->peak,
                $alert->started_at->toAtomString(),
                $alert->resolved_at?->toAtomString(),
            ))
            ->all();
    }
}
