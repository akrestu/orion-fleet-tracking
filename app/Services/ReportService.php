<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\Device;
use App\Models\Geofence;
use App\Models\GpsLog;
use App\Support\GeoHelper;
use App\Support\UnitTypes;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class ReportService
{
    public function __construct(private readonly FleetUtilizationService $fleetUtilizationService) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fleetUtilizationRows(CarbonInterface $from, CarbonInterface $to, ?string $devEuiFilter): array
    {
        // Exclude devices that are on standby or breakdown — they are not in operation.
        $excludedDevEuis = Device::whereIn('operational_status', ['standby', 'breakdown'])
            ->pluck('dev_eui');

        // Devices with meaningful data (exclude standby/breakdown already handled above).
        $devEuis = Device::active()
            ->when($excludedDevEuis->isNotEmpty(), fn ($q) => $q->whereNotIn('dev_eui', $excludedDevEuis))
            ->when($devEuiFilter, fn ($q) => $q->where('dev_eui', $devEuiFilter))
            ->orderBy('device_name')
            ->pluck('dev_eui', 'dev_eui');

        $deviceNames = Device::whereIn('dev_eui', $devEuis)
            ->pluck('device_name', 'dev_eui');
        $deviceUnitTypes = Device::whereIn('dev_eui', $devEuis)
            ->pluck('unit_type', 'dev_eui');

        $rows = [];

        // Process one device at a time to avoid loading all logs into memory.
        foreach ($devEuis as $devEui) {
            $stats = $this->fleetUtilizationService->computeForDevice($devEui, $from, $to);

            if ($stats === null) {
                continue;
            }

            $rows[] = [
                'dev_eui' => $devEui,
                'device_name' => $deviceNames[$devEui] ?? $devEui,
                'unit_type' => $deviceUnitTypes[$devEui] ?? 'other',
                ...$stats,
            ];
        }

        return array_values($rows);
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    public function speedViolationsData(CarbonInterface $from, CarbonInterface $to, ?string $devEuiFilter): array
    {
        $query = Alert::with('device')
            ->where('alert_type', 'overspeed')
            ->whereBetween('triggered_at', [$from->copy()->utc(), $to->copy()->endOfDay()->utc()])
            ->orderBy('triggered_at', 'desc');

        if ($devEuiFilter) {
            $query->where('dev_eui', $devEuiFilter);
        }

        $alerts = $query->get();

        $rows = $alerts->map(fn ($alert) => [
            'id' => $alert->id,
            'dev_eui' => $alert->dev_eui,
            'device_name' => $alert->device?->device_name ?? $alert->dev_eui,
            'unit_type' => $alert->device?->unit_type ?? 'other',
            'speed_kmh' => isset($alert->meta['speed_kmh']) ? round((float) $alert->meta['speed_kmh'], 1) : null,
            'threshold_kmh' => isset($alert->meta['threshold']) ? round((float) $alert->meta['threshold'], 1) : null,
            'triggered_at' => $alert->triggered_at?->toIso8601String(),
            'triggered_at_human' => $alert->triggered_at?->diffForHumans(),
            'is_resolved' => $alert->resolved_at !== null,
        ])->values()->all();

        $summary = $alerts->groupBy('dev_eui')->map(function ($deviceAlerts, $devEui) {
            $device = $deviceAlerts->first()->device;
            $speeds = $deviceAlerts->pluck('meta')->filter()->map(fn ($m) => $m['speed_kmh'] ?? null)->filter();

            return [
                'dev_eui' => $devEui,
                'device_name' => $device?->device_name ?? $devEui,
                'unit_type' => $device?->unit_type ?? 'other',
                'violation_count' => $deviceAlerts->count(),
                'max_speed_kmh' => $speeds->isNotEmpty() ? round((float) $speeds->max(), 1) : null,
                'avg_speed_kmh' => $speeds->isNotEmpty() ? round((float) $speeds->avg(), 1) : null,
            ];
        })->values()->all();

        return [$rows, $summary];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function geofenceAlertsData(CarbonInterface $from, CarbonInterface $to, ?string $devEuiFilter): array
    {
        $query = Alert::with('device')
            ->where('alert_type', 'geofence')
            ->whereBetween('triggered_at', [$from->copy()->utc(), $to->copy()->endOfDay()->utc()])
            ->orderBy('triggered_at', 'desc');

        if ($devEuiFilter) {
            $query->where('dev_eui', $devEuiFilter);
        }

        return $query->get()->map(fn ($alert) => [
            'id' => $alert->id,
            'dev_eui' => $alert->dev_eui,
            'device_name' => $alert->device?->device_name ?? $alert->dev_eui,
            'unit_type' => $alert->device?->unit_type ?? 'other',
            'geofence_name' => $alert->meta['geofence_name'] ?? null,
            'event' => $alert->meta['event'] ?? null,
            'triggered_at' => $alert->triggered_at?->toIso8601String(),
            'triggered_at_human' => $alert->triggered_at?->diffForHumans(),
        ])->values()->all();
    }

    /**
     * @return array{trips: array<int, array<string, mixed>>, summary: array<int, array<string, mixed>>, warning: ?string}
     */
    public function cycleTimeData(CarbonInterface $from, CarbonInterface $to, ?string $devEuiFilter): array
    {
        // Only geofences with a meaningful zone_type
        $geofences = Geofence::where('is_active', true)
            ->whereIn('zone_type', ['loading', 'dumping', 'parking'])
            ->get();

        if ($geofences->isEmpty()) {
            return ['trips' => [], 'summary' => [], 'warning' => 'No loading/dumping/parking zones configured.'];
        }

        // Cycles only make sense for haulers — loaders/excavators stay inside the loading zone.
        $devices = Device::active()
            ->whereIn('unit_type', UnitTypes::haulers())
            ->when($devEuiFilter, fn ($q) => $q->where('dev_eui', $devEuiFilter))
            ->orderBy('device_name')
            ->get(['dev_eui', 'device_name', 'unit_type'])
            ->keyBy('dev_eui');

        $trips = [];

        // Process one device at a time to avoid loading all logs into memory.
        foreach ($devices as $devEui => $device) {

            // Build zone timeline by streaming rows one at a time.
            $timeline = [];
            GpsLog::where('dev_eui', $devEui)
                ->whereBetween('recorded_at', [$from->copy()->utc(), $to->copy()->endOfDay()->utc()])
                ->orderBy('recorded_at')
                ->select(['dev_eui', 'latitude', 'longitude', 'speed_kmh', 'recorded_at'])
                ->lazy()
                ->each(function ($log) use ($geofences, &$timeline) {
                    $lat = (float) $log->latitude;
                    $lng = (float) $log->longitude;
                    $zoneType = null;
                    foreach ($geofences as $geofence) {
                        if (GeoHelper::pointInPolygon($lat, $lng, $geofence->polygon)) {
                            $zoneType = $geofence->zone_type;
                            break;
                        }
                    }
                    $timeline[] = ['zone' => $zoneType, 'at' => $log->recorded_at, 'speed' => (float) $log->speed_kmh, 'lat' => $lat, 'lng' => $lng];
                });

            $tripDistanceKm = function (CarbonInterface $start, CarbonInterface $end) use ($timeline): float {
                $distance = 0.0;
                $prevPoint = null;
                foreach ($timeline as $point) {
                    if ($point['at']->lt($start) || $point['at']->gt($end)) {
                        continue;
                    }
                    if ($prevPoint !== null) {
                        $distance += GeoHelper::haversineKm($prevPoint['lat'], $prevPoint['lng'], $point['lat'], $point['lng']);
                    }
                    $prevPoint = $point;
                }

                return round($distance, 2);
            };

            // Compress consecutive same-zone segments. A segment ends at the first fix
            // *outside* it ("exit"): a unit parked/loading only sends a 120 s heartbeat,
            // but uplinks immediately once it starts moving.
            $segments = [];
            foreach ($timeline as $point) {
                $last = end($segments);
                if ($last && $last['zone'] === $point['zone']) {
                    $segments[array_key_last($segments)]['end'] = $point['at'];
                } else {
                    $segments[] = ['zone' => $point['zone'], 'start' => $point['at'], 'end' => $point['at']];
                }
            }
            foreach ($segments as $i => $segment) {
                $segments[$i]['exit'] = $segments[$i + 1]['start'] ?? $segment['end'];
            }

            $minutesBetween = fn (CarbonInterface $a, CarbonInterface $b): float => round(abs($b->diffInSeconds($a)) / 60, 1);
            $newTrip = fn (array $seg): array => [
                'dev_eui' => $devEui,
                'device_name' => $device?->device_name ?? $devEui,
                'unit_type' => $device?->unit_type ?? 'other',
                'load_start' => $seg['start']->toIso8601String(),
                'load_end' => $seg['exit']->toIso8601String(),
                'dump_start' => null,
                'dump_end' => null,
                'return_start' => null,
                'load_duration_min' => $minutesBetween($seg['start'], $seg['exit']),
                'dump_duration_min' => null,
                'cycle_duration_min' => null,
                'haul_duration_min' => null,
                'return_duration_min' => null,
                'distance_km' => null,
                'avg_speed_kmh' => null,
            ];

            // Detect cycles: loading → (haul) → dumping → (return) → loading...
            $currentTrip = null;
            foreach ($segments as $seg) {
                if ($seg['zone'] === 'loading' && $currentTrip !== null && $currentTrip['dump_start'] !== null) {
                    // Back at loading = cycle complete
                    $loadStart = Carbon::parse($currentTrip['load_start']);
                    $currentTrip['return_start'] = $currentTrip['dump_end'];
                    $currentTrip['return_duration_min'] = $minutesBetween(Carbon::parse($currentTrip['dump_end']), $seg['start']);
                    $currentTrip['cycle_duration_min'] = $minutesBetween($loadStart, $seg['start']);
                    $currentTrip['distance_km'] = $tripDistanceKm($loadStart, $seg['start']);
                    $currentTrip['avg_speed_kmh'] = $currentTrip['cycle_duration_min'] > 0
                        ? round($currentTrip['distance_km'] / ($currentTrip['cycle_duration_min'] / 60), 1)
                        : null;
                    $trips[] = $currentTrip;
                    $currentTrip = $newTrip($seg);
                } elseif ($seg['zone'] === 'loading') {
                    $currentTrip = $newTrip($seg);
                } elseif ($seg['zone'] === 'dumping' && $currentTrip !== null && $currentTrip['dump_start'] === null) {
                    $currentTrip['dump_start'] = $seg['start']->toIso8601String();
                    $currentTrip['dump_end'] = $seg['exit']->toIso8601String();
                    $currentTrip['dump_duration_min'] = $minutesBetween($seg['start'], $seg['exit']);
                    $currentTrip['haul_duration_min'] = $minutesBetween(Carbon::parse($currentTrip['load_end']), $seg['start']);
                }
            }
        }

        // Per-device summary
        $summaryMap = [];
        foreach ($trips as $trip) {
            $key = $trip['dev_eui'];
            if (! isset($summaryMap[$key])) {
                $summaryMap[$key] = [
                    'dev_eui' => $trip['dev_eui'],
                    'device_name' => $trip['device_name'],
                    'unit_type' => $trip['unit_type'],
                    'trip_count' => 0,
                    'avg_cycle_min' => [],
                    'avg_load_min' => [],
                    'avg_haul_min' => [],
                    'avg_dump_min' => [],
                    'avg_return_min' => [],
                ];
            }
            $summaryMap[$key]['trip_count']++;
            foreach (['cycle', 'load', 'haul', 'dump', 'return'] as $phase) {
                if ($trip["{$phase}_duration_min"] !== null) {
                    $summaryMap[$key]["avg_{$phase}_min"][] = $trip["{$phase}_duration_min"];
                }
            }
        }

        $summary = array_values(array_map(function ($s) {
            $avg = fn (array $arr) => count($arr) > 0 ? round(array_sum($arr) / count($arr), 1) : null;

            return [
                'dev_eui' => $s['dev_eui'],
                'device_name' => $s['device_name'],
                'unit_type' => $s['unit_type'],
                'trip_count' => $s['trip_count'],
                'avg_cycle_min' => $avg($s['avg_cycle_min']),
                'avg_load_min' => $avg($s['avg_load_min']),
                'avg_haul_min' => $avg($s['avg_haul_min']),
                'avg_dump_min' => $avg($s['avg_dump_min']),
                'avg_return_min' => $avg($s['avg_return_min']),
            ];
        }, $summaryMap));

        return ['trips' => $trips, 'summary' => $summary, 'warning' => null];
    }

    /**
     * @return array{stops: array<int, array<string, mixed>>, summary: array<int, array<string, mixed>>}
     */
    public function delayWaitingData(CarbonInterface $from, CarbonInterface $to, ?string $devEuiFilter): array
    {
        $idleThresholdKmh = 2.0;
        $minStopSeconds = 180;
        $maxGapSeconds = 300;

        $geofences = Geofence::where('is_active', true)
            ->whereIn('zone_type', ['loading', 'dumping', 'parking'])
            ->get();

        $devices = Device::active()
            ->when($devEuiFilter, fn ($q) => $q->where('dev_eui', $devEuiFilter))
            ->orderBy('device_name')
            ->get(['dev_eui', 'device_name', 'unit_type'])
            ->keyBy('dev_eui');

        $stops = [];

        foreach ($devices as $devEui => $device) {
            $prev = null;
            $stopStart = null;
            $stopPoint = null;

            $closeStop = function () use (&$stopStart, &$stopPoint, &$prev, $geofences, $devEui, $device, &$stops, $minStopSeconds) {
                if ($stopStart === null || $prev === null) {
                    return;
                }

                $duration = abs($prev->recorded_at->diffInSeconds($stopStart));
                if ($duration < $minStopSeconds) {
                    return;
                }

                $zone = null;
                foreach ($geofences as $geofence) {
                    if (GeoHelper::pointInPolygon((float) $stopPoint->latitude, (float) $stopPoint->longitude, $geofence->polygon)) {
                        $zone = $geofence->zone_type;
                        break;
                    }
                }

                $stops[] = [
                    'dev_eui' => $devEui,
                    'device_name' => $device?->device_name ?? $devEui,
                    'unit_type' => $device?->unit_type ?? 'other',
                    'type' => match ($zone) {
                        null => 'delay',
                        'parking' => 'parking',
                        default => 'waiting',
                    },
                    'zone' => $zone ?? 'on_route',
                    'latitude' => (float) $stopPoint->latitude,
                    'longitude' => (float) $stopPoint->longitude,
                    'started_at' => $stopStart->toIso8601String(),
                    'ended_at' => $prev->recorded_at->toIso8601String(),
                    'duration_min' => round($duration / 60, 1),
                ];
            };

            GpsLog::where('dev_eui', $devEui)
                ->whereBetween('recorded_at', [$from->copy()->utc(), $to->copy()->endOfDay()->utc()])
                ->orderBy('recorded_at')
                ->select(['dev_eui', 'latitude', 'longitude', 'speed_kmh', 'recorded_at'])
                ->lazy()
                ->each(function ($curr) use (&$prev, &$stopStart, &$stopPoint, $idleThresholdKmh, $maxGapSeconds, $closeStop) {
                    if ($prev !== null) {
                        $gap = abs($curr->recorded_at->diffInSeconds($prev->recorded_at));
                        if ($gap > $maxGapSeconds) {
                            $closeStop();
                            $stopStart = null;
                        }
                    }

                    $isStopped = (float) $curr->speed_kmh < $idleThresholdKmh;

                    if ($isStopped) {
                        if ($stopStart === null) {
                            $stopStart = $curr->recorded_at;
                            $stopPoint = $curr;
                        }
                    } else {
                        $closeStop();
                        $stopStart = null;
                    }

                    $prev = $curr;
                });

            $closeStop();
        }

        $summaryMap = [];
        foreach ($stops as $stop) {
            $key = $stop['dev_eui'];
            if (! isset($summaryMap[$key])) {
                $summaryMap[$key] = [
                    'dev_eui' => $stop['dev_eui'],
                    'device_name' => $stop['device_name'],
                    'unit_type' => $stop['unit_type'],
                    'waiting_count' => 0,
                    'waiting_min' => 0.0,
                    'delay_count' => 0,
                    'delay_min' => 0.0,
                    'parking_count' => 0,
                    'parking_min' => 0.0,
                ];
            }

            $summaryMap[$key][$stop['type'].'_count']++;
            $summaryMap[$key][$stop['type'].'_min'] += $stop['duration_min'];
        }

        $summary = array_values(array_map(function ($s) {
            $s['waiting_min'] = round($s['waiting_min'], 1);
            $s['delay_min'] = round($s['delay_min'], 1);
            $s['parking_min'] = round($s['parking_min'], 1);
            $s['idle_min'] = round($s['waiting_min'] + $s['delay_min'], 1);

            return $s;
        }, $summaryMap));

        usort($stops, fn ($a, $b) => strcmp($b['started_at'], $a['started_at']));

        return ['stops' => $stops, 'summary' => $summary];
    }

    /**
     * Every entry into and exit from any active geofence, replayed from GPS fixes.
     *
     * A visit starts at the first fix inside and ends at the first fix outside. When the
     * unit goes silent for longer than the gap limit, the visit is closed at its last fix
     * inside; a visit still open at the end of the range has no exit time.
     *
     * @return array{visits: array<int, array<string, mixed>>, warning: ?string}
     */
    public function geofenceVisitsData(CarbonInterface $from, CarbonInterface $to, ?string $devEuiFilter): array
    {
        $maxGapSeconds = 1800;

        $geofences = Geofence::where('is_active', true)->get(['id', 'name', 'zone_type', 'polygon']);

        if ($geofences->isEmpty()) {
            return ['visits' => [], 'warning' => 'No active geofences configured.'];
        }

        $devices = Device::active()
            ->when($devEuiFilter, fn ($q) => $q->where('dev_eui', $devEuiFilter))
            ->orderBy('device_name')
            ->get(['dev_eui', 'device_name', 'unit_type']);

        $visits = [];

        foreach ($devices as $device) {
            /** @var array<int, array{entered_at: CarbonInterface, last_inside: CarbonInterface}> $open */
            $open = [];
            $prevAt = null;

            $close = function (int $geofenceId, ?CarbonInterface $exitedAt) use (&$open, &$visits, $geofences, $device): void {
                $visit = $open[$geofenceId];
                $geofence = $geofences->firstWhere('id', $geofenceId);
                $end = $exitedAt ?? $visit['last_inside'];

                $visits[] = [
                    'dev_eui' => $device->dev_eui,
                    'device_name' => $device->device_name ?? $device->dev_eui,
                    'unit_type' => $device->unit_type ?? 'other',
                    'geofence_name' => $geofence->name,
                    'zone_type' => $geofence->zone_type,
                    'entered_at' => $visit['entered_at']->toIso8601String(),
                    'exited_at' => $exitedAt?->toIso8601String(),
                    'duration_min' => round(abs($end->diffInSeconds($visit['entered_at'])) / 60, 1),
                ];

                unset($open[$geofenceId]);
            };

            GpsLog::where('dev_eui', $device->dev_eui)
                ->whereBetween('recorded_at', [$from->copy()->utc(), $to->copy()->endOfDay()->utc()])
                ->orderBy('recorded_at')
                ->select(['dev_eui', 'latitude', 'longitude', 'recorded_at'])
                ->lazy()
                ->each(function ($log) use (&$open, &$prevAt, $geofences, $close, $maxGapSeconds) {
                    if ($prevAt !== null && abs($log->recorded_at->diffInSeconds($prevAt)) > $maxGapSeconds) {
                        foreach (array_keys($open) as $geofenceId) {
                            $close($geofenceId, $open[$geofenceId]['last_inside']);
                        }
                    }

                    foreach ($geofences as $geofence) {
                        $inside = GeoHelper::pointInPolygon((float) $log->latitude, (float) $log->longitude, $geofence->polygon);

                        if ($inside) {
                            $open[$geofence->id] ??= ['entered_at' => $log->recorded_at, 'last_inside' => $log->recorded_at];
                            $open[$geofence->id]['last_inside'] = $log->recorded_at;
                        } elseif (isset($open[$geofence->id])) {
                            $close($geofence->id, $log->recorded_at);
                        }
                    }

                    $prevAt = $log->recorded_at;
                });

            foreach (array_keys($open) as $geofenceId) {
                $close($geofenceId, null);
            }
        }

        usort($visits, fn ($a, $b) => strcmp($b['entered_at'], $a['entered_at']));

        return ['visits' => $visits, 'warning' => null];
    }

    /** Speed bands (km/h, lower bound inclusive) for the speed distribution. */
    public const SPEED_BANDS = [
        ['label' => '0–2 (stopped)', 'min' => 0, 'max' => 2],
        ['label' => '2–10', 'min' => 2, 'max' => 10],
        ['label' => '10–20', 'min' => 10, 'max' => 20],
        ['label' => '20–30', 'min' => 20, 'max' => 30],
        ['label' => '30–40', 'min' => 30, 'max' => 40],
        ['label' => '40–50', 'min' => 40, 'max' => 50],
        ['label' => '50+', 'min' => 50, 'max' => null],
    ];

    /**
     * Speed statistics per unit per day plus a time-weighted speed distribution.
     *
     * Each fix's speed holds until the next fix; gaps longer than the gap limit are not counted.
     * Average speed only covers moving time (≥ 2 km/h) so parked hours do not drag it down.
     *
     * @return array{daily: array<int, array<string, mixed>>, distribution: array<int, array<string, mixed>>, units: array<int, array<string, mixed>>}
     */
    public function speedProfileData(CarbonInterface $from, CarbonInterface $to, ?string $devEuiFilter): array
    {
        $movingThresholdKmh = 2.0;
        $maxGapSeconds = 300;
        $bandCount = count(self::SPEED_BANDS);

        $devices = Device::active()
            ->when($devEuiFilter, fn ($q) => $q->where('dev_eui', $devEuiFilter))
            ->orderBy('device_name')
            ->get(['dev_eui', 'device_name', 'unit_type']);

        $daily = [];
        $units = [];
        $fleetBandSeconds = array_fill(0, $bandCount, 0);

        $bandIndex = function (float $speed): int {
            foreach (self::SPEED_BANDS as $i => $band) {
                if ($band['max'] === null || $speed < $band['max']) {
                    return $i;
                }
            }

            return count(self::SPEED_BANDS) - 1;
        };

        foreach ($devices as $device) {
            /** @var array<string, array{moving_seconds: int, speed_seconds: float, max: float, points: int}> $days */
            $days = [];
            $unitBandSeconds = array_fill(0, $bandCount, 0);
            $prev = null;

            GpsLog::where('dev_eui', $device->dev_eui)
                ->whereBetween('recorded_at', [$from->copy()->utc(), $to->copy()->endOfDay()->utc()])
                ->orderBy('recorded_at')
                ->select(['dev_eui', 'speed_kmh', 'recorded_at'])
                ->lazy()
                ->each(function ($curr) use (&$prev, &$days, &$unitBandSeconds, $bandIndex, $movingThresholdKmh, $maxGapSeconds) {
                    $speed = (float) $curr->speed_kmh;
                    $day = $curr->recorded_at->copy()->setTimezone(DashboardService::TIMEZONE)->toDateString();
                    $days[$day] ??= ['moving_seconds' => 0, 'speed_seconds' => 0.0, 'max' => 0.0, 'points' => 0];
                    $days[$day]['points']++;
                    $days[$day]['max'] = max($days[$day]['max'], $speed);

                    if ($prev !== null) {
                        $gap = abs($curr->recorded_at->diffInSeconds($prev->recorded_at));
                        $prevSpeed = (float) $prev->speed_kmh;
                        $prevDay = $prev->recorded_at->copy()->setTimezone(DashboardService::TIMEZONE)->toDateString();

                        if ($gap > 0 && $gap <= $maxGapSeconds) {
                            $unitBandSeconds[$bandIndex($prevSpeed)] += $gap;

                            if ($prevSpeed >= $movingThresholdKmh) {
                                $days[$prevDay]['moving_seconds'] += $gap;
                                $days[$prevDay]['speed_seconds'] += $prevSpeed * $gap;
                            }
                        }
                    }

                    $prev = $curr;
                });

            if ($days === []) {
                continue;
            }

            $unitMoving = 0;
            $unitSpeedSeconds = 0.0;
            $unitMax = 0.0;

            foreach ($days as $date => $d) {
                $daily[] = [
                    'dev_eui' => $device->dev_eui,
                    'device_name' => $device->device_name ?? $device->dev_eui,
                    'unit_type' => $device->unit_type ?? 'other',
                    'date' => $date,
                    'avg_speed_kmh' => $d['moving_seconds'] > 0 ? round($d['speed_seconds'] / $d['moving_seconds'], 1) : null,
                    'max_speed_kmh' => round($d['max'], 1),
                    'moving_hours' => round($d['moving_seconds'] / 3600, 2),
                    'point_count' => $d['points'],
                ];

                $unitMoving += $d['moving_seconds'];
                $unitSpeedSeconds += $d['speed_seconds'];
                $unitMax = max($unitMax, $d['max']);
            }

            $unitTotal = array_sum($unitBandSeconds);
            $units[] = [
                'dev_eui' => $device->dev_eui,
                'device_name' => $device->device_name ?? $device->dev_eui,
                'unit_type' => $device->unit_type ?? 'other',
                'avg_speed_kmh' => $unitMoving > 0 ? round($unitSpeedSeconds / $unitMoving, 1) : null,
                'max_speed_kmh' => round($unitMax, 1),
                'moving_hours' => round($unitMoving / 3600, 2),
                'bands_pct' => array_map(fn (int $s) => $unitTotal > 0 ? round($s / $unitTotal * 100, 1) : 0.0, $unitBandSeconds),
            ];

            foreach ($unitBandSeconds as $i => $seconds) {
                $fleetBandSeconds[$i] += $seconds;
            }
        }

        $fleetTotal = array_sum($fleetBandSeconds);
        $distribution = array_map(fn (array $band, int $seconds) => [
            'label' => $band['label'],
            'min_kmh' => $band['min'],
            'max_kmh' => $band['max'],
            'hours' => round($seconds / 3600, 2),
            'pct' => $fleetTotal > 0 ? round($seconds / $fleetTotal * 100, 1) : 0.0,
        ], self::SPEED_BANDS, $fleetBandSeconds);

        usort($daily, fn ($a, $b) => [$b['date'], $a['device_name']] <=> [$a['date'], $b['device_name']]);

        return ['daily' => $daily, 'distribution' => $distribution, 'units' => $units];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function gatewayReliabilityRows(CarbonInterface $from, CarbonInterface $to): array
    {
        return GpsLog::query()
            ->selectRaw('gateway_id, COUNT(*) as uplink_count, COUNT(DISTINCT dev_eui) as device_count, AVG(rssi) as avg_rssi, MIN(rssi) as min_rssi, MAX(rssi) as max_rssi, AVG(snr) as avg_snr, MIN(recorded_at) as first_seen, MAX(recorded_at) as last_seen')
            ->whereNotNull('gateway_id')
            ->whereBetween('recorded_at', [$from->copy()->utc(), $to->copy()->endOfDay()->utc()])
            ->groupBy('gateway_id')
            ->orderByDesc('uplink_count')
            ->get()
            ->map(fn ($row) => [
                'gateway_id' => $row->gateway_id,
                'uplink_count' => (int) $row->uplink_count,
                'device_count' => (int) $row->device_count,
                'avg_rssi' => round((float) $row->avg_rssi, 1),
                'min_rssi' => (int) $row->min_rssi,
                'max_rssi' => (int) $row->max_rssi,
                'avg_snr' => round((float) $row->avg_snr, 1),
                'first_seen' => Carbon::parse($row->first_seen)->toIso8601String(),
                'last_seen' => Carbon::parse($row->last_seen)->toIso8601String(),
            ])
            ->values()
            ->all();
    }
}
