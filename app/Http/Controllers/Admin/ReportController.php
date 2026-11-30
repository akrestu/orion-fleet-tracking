<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ArrayExport;
use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\Device;
use App\Models\GpsLog;
use App\Models\MapTileset;
use App\Services\DashboardService;
use App\Services\ReportService;
use App\Support\GeoHelper;
use App\Support\SpreadsheetSanitizer;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reportService) {}

    public function index(): InertiaResponse
    {
        $devices = Device::active()
            ->orderBy('device_name')
            ->get(['dev_eui', 'device_name', 'unit_type'])
            ->map(fn ($d) => [
                'dev_eui' => $d->dev_eui,
                'device_name' => $d->device_name,
                'unit_type' => $d->unit_type,
            ]);

        $tilesets = MapTileset::orderBy('name')->get()->map(fn (MapTileset $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'slug' => $t->slug,
            'min_zoom' => $t->min_zoom,
            'max_zoom' => $t->max_zoom,
            'tile_url' => asset("storage/map-tiles/{$t->slug}/{z}/{x}/{y}.png"),
        ]);

        return Inertia::render('admin/reports/index', [
            'devices' => $devices,
            'tilesets' => $tilesets,
        ]);
    }

    public function summary(): JsonResponse
    {
        $today = now(DashboardService::TIMEZONE)->startOfDay();

        $activeUnits = Device::active()->count();
        $onlineNow = Device::active()->where('last_seen_at', '>=', now()->subMinutes(10))->count();
        $alertsToday = Alert::whereIn('alert_type', ['overspeed', 'geofence'])
            ->whereBetween('triggered_at', [$today->copy()->utc(), $today->copy()->endOfDay()->utc()])
            ->count();

        $utilizationRows = $this->reportService->fleetUtilizationRows($today, $today, null);
        $ratios = collect($utilizationRows)
            ->filter(fn (array $r) => $r['operation_hours'] > 0)
            ->map(fn (array $r) => $r['running_hours'] / $r['operation_hours'] * 100);
        $avgUtilizationPct = $ratios->isNotEmpty() ? round((float) $ratios->avg(), 1) : null;

        return response()->json([
            'active_units' => $activeUnits,
            'online_now' => $onlineNow,
            'alerts_today' => $alertsToday,
            'avg_utilization_pct' => $avgUtilizationPct,
        ]);
    }

    public function fleetUtilization(Request $request): JsonResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request);

        $rows = $this->reportService->fleetUtilizationRows($from, $to, $devEuiFilter);

        return response()->json(['data' => $rows]);
    }

    public function exportFleetUtilization(Request $request): BinaryFileResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, abortOnRangeExceeded: true);

        $rows = $this->reportService->fleetUtilizationRows($from, $to, $devEuiFilter);

        $export = array_map(fn (array $r) => [
            'Device Name' => $r['device_name'],
            'DEV EUI' => $r['dev_eui'],
            'Unit Type' => $r['unit_type'],
            'Operation Hours' => $r['operation_hours'],
            'Running Hours' => $r['running_hours'],
            'Idle Hours' => $r['idle_hours'],
            'Distance (km)' => $r['distance_km'],
            'Avg Speed (km/h)' => $r['avg_speed_kmh'],
            'Max Speed (km/h)' => $r['max_speed_kmh'],
            'GPS Points' => $r['log_count'],
        ], $rows);

        $filename = 'fleet-utilization-'.$from->toDateString().'-to-'.$to->toDateString().'.xlsx';

        return Excel::download(
            new ArrayExport($export, ['Device Name', 'DEV EUI', 'Unit Type', 'Operation Hours', 'Running Hours', 'Idle Hours', 'Distance (km)', 'Avg Speed (km/h)', 'Max Speed (km/h)', 'GPS Points'], 'Fleet Utilization'),
            $filename,
        );
    }

    public function speedViolations(Request $request): JsonResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request);

        [$rows, $summary] = $this->reportService->speedViolationsData($from, $to, $devEuiFilter);

        return response()->json(['data' => $rows, 'summary' => $summary]);
    }

    public function exportSpeedViolations(Request $request): BinaryFileResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, abortOnRangeExceeded: true);

        [$rows] = $this->reportService->speedViolationsData($from, $to, $devEuiFilter);

        $export = array_map(fn (array $r) => [
            'Device Name' => $r['device_name'],
            'DEV EUI' => $r['dev_eui'],
            'Unit Type' => $r['unit_type'],
            'Speed (km/h)' => $r['speed_kmh'],
            'Threshold (km/h)' => $r['threshold_kmh'],
            'Triggered At' => $r['triggered_at'],
            'Status' => $r['is_resolved'] ? 'Resolved' : 'Active',
        ], $rows);

        $filename = 'speed-violations-'.$from->toDateString().'-to-'.$to->toDateString().'.xlsx';

        return Excel::download(
            new ArrayExport($export, ['Device Name', 'DEV EUI', 'Unit Type', 'Speed (km/h)', 'Threshold (km/h)', 'Triggered At', 'Status'], 'Speed Violations'),
            $filename,
        );
    }

    public function exportGpsLogs(Request $request): StreamedResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, abortOnRangeExceeded: true);

        $query = GpsLog::with('device')
            ->whereBetween('recorded_at', [$from->copy()->utc(), $to->copy()->endOfDay()->utc()])
            ->orderBy('recorded_at');

        if ($devEuiFilter) {
            $query->where('dev_eui', $devEuiFilter);
        }

        $filename = 'gps-logs-'.$from->toDateString().'-to-'.$to->toDateString().'.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, ['Device Name', 'DEV EUI', 'Unit Type', 'Latitude', 'Longitude', 'UTM 48S Easting', 'UTM 48S Northing', 'Speed (km/h)', 'Heading (°)', 'HDOP', 'Satellites', 'RSSI', 'SNR', 'Recorded At']);

            $sanitize = fn (string $value): mixed => SpreadsheetSanitizer::cell($value);

            $query->chunk(500, function ($logs) use ($handle, $sanitize) {
                foreach ($logs as $log) {
                    $utm = GeoHelper::toUtm((float) $log->latitude, (float) $log->longitude);

                    fputcsv($handle, [
                        $sanitize($log->device?->device_name ?? $log->dev_eui),
                        $sanitize($log->dev_eui),
                        $sanitize($log->device?->unit_type ?? 'other'),
                        $log->latitude,
                        $log->longitude,
                        $utm['easting'],
                        $utm['northing'],
                        $log->speed_kmh,
                        $log->heading_deg,
                        $log->hdop,
                        $log->satellites,
                        $log->rssi,
                        $log->snr,
                        $log->recorded_at?->toDateTimeString(),
                    ]);
                }
            });

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function exportAlerts(Request $request): StreamedResponse
    {
        $request->validate(['alert_type' => ['nullable', 'string']]);

        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, abortOnRangeExceeded: true);

        $query = Alert::with('device')
            ->whereBetween('triggered_at', [$from->copy()->utc(), $to->copy()->endOfDay()->utc()])
            ->orderBy('triggered_at', 'desc');

        if ($devEuiFilter) {
            $query->where('dev_eui', $devEuiFilter);
        }

        if ($request->filled('alert_type')) {
            $query->where('alert_type', $request->alert_type);
        }

        $filename = 'alerts-'.$from->toDateString().'-to-'.$to->toDateString().'.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, ['Device Name', 'DEV EUI', 'Unit Type', 'Alert Type', 'Speed (km/h)', 'Threshold (km/h)', 'Triggered At', 'Status', 'Resolved At']);

            $sanitize = fn (string $value): mixed => SpreadsheetSanitizer::cell($value);

            $query->chunk(500, function ($alerts) use ($handle, $sanitize) {
                foreach ($alerts as $alert) {
                    fputcsv($handle, [
                        $sanitize($alert->device?->device_name ?? $alert->dev_eui),
                        $sanitize($alert->dev_eui),
                        $sanitize($alert->device?->unit_type ?? 'other'),
                        $sanitize($alert->alert_type->value),
                        $alert->meta['speed_kmh'] ?? '',
                        $alert->meta['threshold'] ?? '',
                        $alert->triggered_at?->toDateTimeString(),
                        $alert->resolved_at ? 'Resolved' : 'Active',
                        $alert->resolved_at?->toDateTimeString() ?? '',
                    ]);
                }
            });

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function rawGpsData(Request $request): JsonResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request);

        $request->validate(['page' => ['nullable', 'integer', 'min:1']]);

        $paginator = GpsLog::with('device')
            ->whereBetween('recorded_at', [$from->copy()->utc(), $to->copy()->endOfDay()->utc()])
            ->when($devEuiFilter, fn ($q) => $q->where('dev_eui', $devEuiFilter))
            ->orderBy('recorded_at', 'desc')
            ->paginate(50, page: $request->integer('page', 1));

        $rows = $paginator->getCollection()->map(fn (GpsLog $log) => [
            'dev_eui' => $log->dev_eui,
            'device_name' => $log->device?->device_name ?? $log->dev_eui,
            'unit_type' => $log->device?->unit_type ?? 'other',
            'latitude' => $log->latitude,
            'longitude' => $log->longitude,
            'speed_kmh' => $log->speed_kmh,
            'heading_deg' => $log->heading_deg,
            'rssi' => $log->rssi,
            'snr' => $log->snr,
            'recorded_at' => $log->recorded_at?->toIso8601String(),
        ])->values();

        return response()->json([
            'data' => $rows,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ]);
    }

    public function geofenceAlerts(Request $request): JsonResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request);

        $rows = $this->reportService->geofenceAlertsData($from, $to, $devEuiFilter);

        return response()->json(['data' => $rows]);
    }

    public function exportGeofenceAlerts(Request $request): BinaryFileResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, abortOnRangeExceeded: true);

        $rows = $this->reportService->geofenceAlertsData($from, $to, $devEuiFilter);

        $export = array_map(fn (array $r) => [
            'Device Name' => $r['device_name'],
            'DEV EUI' => $r['dev_eui'],
            'Unit Type' => $r['unit_type'],
            'Geofence' => $r['geofence_name'],
            'Event' => ucfirst((string) $r['event']),
            'Triggered At' => $r['triggered_at'],
        ], $rows);

        $filename = 'geofence-alerts-'.$from->toDateString().'-to-'.$to->toDateString().'.xlsx';

        return Excel::download(
            new ArrayExport($export, ['Device Name', 'DEV EUI', 'Unit Type', 'Geofence', 'Event', 'Triggered At'], 'Geofence Alerts'),
            $filename,
        );
    }

    public function cycleTime(Request $request): JsonResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, startOfDay: true);

        ['trips' => $trips, 'summary' => $summary, 'warning' => $warning] = $this->reportService->cycleTimeData($from, $to, $devEuiFilter);

        return response()->json(['trips' => $trips, 'summary' => $summary, 'warning' => $warning]);
    }

    public function exportCycleTime(Request $request): BinaryFileResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, startOfDay: true, abortOnRangeExceeded: true);

        ['trips' => $trips] = $this->reportService->cycleTimeData($from, $to, $devEuiFilter);

        $export = array_map(fn (array $t) => [
            'Device Name' => $t['device_name'],
            'DEV EUI' => $t['dev_eui'],
            'Unit Type' => $t['unit_type'],
            'Load Start' => $t['load_start'],
            'Load End' => $t['load_end'],
            'Dump Start' => $t['dump_start'],
            'Dump End' => $t['dump_end'],
            'Loading Time (min)' => $t['load_duration_min'],
            'Haul Duration (min)' => $t['haul_duration_min'],
            'Dumping Time (min)' => $t['dump_duration_min'],
            'Return Duration (min)' => $t['return_duration_min'],
            'Cycle Duration (min)' => $t['cycle_duration_min'],
            'Distance (km)' => $t['distance_km'],
            'Avg Speed (km/h)' => $t['avg_speed_kmh'],
        ], $trips);

        $filename = 'cycle-time-'.$from->toDateString().'-to-'.$to->toDateString().'.xlsx';

        return Excel::download(
            new ArrayExport($export, ['Device Name', 'DEV EUI', 'Unit Type', 'Load Start', 'Load End', 'Dump Start', 'Dump End', 'Loading Time (min)', 'Haul Duration (min)', 'Dumping Time (min)', 'Return Duration (min)', 'Cycle Duration (min)', 'Distance (km)', 'Avg Speed (km/h)'], 'Cycle Time'),
            $filename,
        );
    }

    public function delayWaiting(Request $request): JsonResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, startOfDay: true);

        ['stops' => $stops, 'summary' => $summary] = $this->reportService->delayWaitingData($from, $to, $devEuiFilter);

        return response()->json(['stops' => $stops, 'summary' => $summary]);
    }

    public function exportDelayWaiting(Request $request): BinaryFileResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, startOfDay: true, abortOnRangeExceeded: true);

        ['stops' => $stops] = $this->reportService->delayWaitingData($from, $to, $devEuiFilter);

        $export = array_map(fn (array $s) => [
            'Device Name' => $s['device_name'],
            'DEV EUI' => $s['dev_eui'],
            'Unit Type' => $s['unit_type'],
            'Type' => ucfirst($s['type']),
            'Zone' => $s['zone'],
            'Started At' => $s['started_at'],
            'Ended At' => $s['ended_at'],
            'Duration (min)' => $s['duration_min'],
        ], $stops);

        $filename = 'delay-waiting-'.$from->toDateString().'-to-'.$to->toDateString().'.xlsx';

        return Excel::download(
            new ArrayExport($export, ['Device Name', 'DEV EUI', 'Unit Type', 'Type', 'Zone', 'Started At', 'Ended At', 'Duration (min)'], 'Delay & Waiting'),
            $filename,
        );
    }

    public function geofenceVisits(Request $request): JsonResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, startOfDay: true);

        return response()->json($this->reportService->geofenceVisitsData($from, $to, $devEuiFilter));
    }

    public function exportGeofenceVisits(Request $request): BinaryFileResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, startOfDay: true, abortOnRangeExceeded: true);

        ['visits' => $visits] = $this->reportService->geofenceVisitsData($from, $to, $devEuiFilter);

        $export = array_map(fn (array $v) => [
            'Device Name' => $v['device_name'],
            'DEV EUI' => $v['dev_eui'],
            'Unit Type' => $v['unit_type'],
            'Geofence' => $v['geofence_name'],
            'Zone Type' => ucfirst((string) $v['zone_type']),
            'Entered At' => $v['entered_at'],
            'Exited At' => $v['exited_at'] ?? 'Still inside',
            'Duration (min)' => $v['duration_min'],
        ], $visits);

        $filename = 'geofence-visits-'.$from->toDateString().'-to-'.$to->toDateString().'.xlsx';

        return Excel::download(
            new ArrayExport($export, ['Device Name', 'DEV EUI', 'Unit Type', 'Geofence', 'Zone Type', 'Entered At', 'Exited At', 'Duration (min)'], 'Geofence Visits'),
            $filename,
        );
    }

    public function speedProfile(Request $request): JsonResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, startOfDay: true);

        return response()->json($this->reportService->speedProfileData($from, $to, $devEuiFilter));
    }

    public function exportSpeedProfile(Request $request): BinaryFileResponse
    {
        [$from, $to, $devEuiFilter] = $this->parseDateRange($request, startOfDay: true, abortOnRangeExceeded: true);

        ['daily' => $daily] = $this->reportService->speedProfileData($from, $to, $devEuiFilter);

        $export = array_map(fn (array $d) => [
            'Date' => $d['date'],
            'Device Name' => $d['device_name'],
            'DEV EUI' => $d['dev_eui'],
            'Unit Type' => $d['unit_type'],
            'Avg Moving Speed (km/h)' => $d['avg_speed_kmh'],
            'Max Speed (km/h)' => $d['max_speed_kmh'],
            'Moving Hours' => $d['moving_hours'],
            'GPS Points' => $d['point_count'],
        ], $daily);

        $filename = 'speed-profile-'.$from->toDateString().'-to-'.$to->toDateString().'.xlsx';

        return Excel::download(
            new ArrayExport($export, ['Date', 'Device Name', 'DEV EUI', 'Unit Type', 'Avg Moving Speed (km/h)', 'Max Speed (km/h)', 'Moving Hours', 'GPS Points'], 'Speed Profile'),
            $filename,
        );
    }

    public function gatewayReliability(Request $request): JsonResponse
    {
        [$from, $to] = $this->parseDateRange($request, defaultFrom: fn () => now()->subDay());

        $rows = $this->reportService->gatewayReliabilityRows($from, $to);

        return response()->json(['data' => $rows]);
    }

    public function exportGatewayReliability(Request $request): BinaryFileResponse
    {
        [$from, $to] = $this->parseDateRange($request, defaultFrom: fn () => now()->subDay(), abortOnRangeExceeded: true);

        $rows = $this->reportService->gatewayReliabilityRows($from, $to);

        $export = array_map(fn (array $r) => [
            'Gateway ID' => $r['gateway_id'],
            'Uplinks' => $r['uplink_count'],
            'Devices Served' => $r['device_count'],
            'Avg RSSI (dBm)' => $r['avg_rssi'],
            'Min RSSI (dBm)' => $r['min_rssi'],
            'Max RSSI (dBm)' => $r['max_rssi'],
            'Avg SNR (dB)' => $r['avg_snr'],
            'First Seen' => $r['first_seen'],
            'Last Seen' => $r['last_seen'],
        ], $rows);

        $filename = 'gateway-reliability-'.$from->toDateString().'-to-'.$to->toDateString().'.xlsx';

        return Excel::download(
            new ArrayExport($export, ['Gateway ID', 'Uplinks', 'Devices Served', 'Avg RSSI (dBm)', 'Min RSSI (dBm)', 'Max RSSI (dBm)', 'Avg SNR (dB)', 'First Seen', 'Last Seen'], 'Gateway Reliability'),
            $filename,
        );
    }

    /**
     * Validate and resolve the common `from`/`to`/`dev_eui` report filters.
     *
     * Dates are site calendar days (WIB); queries convert the bounds to UTC, the storage timezone.
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface, 2: ?string}
     */
    private function parseDateRange(
        Request $request,
        bool $startOfDay = false,
        bool $abortOnRangeExceeded = false,
        ?\Closure $defaultFrom = null,
    ): array {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'dev_eui' => ['nullable', 'string'],
        ]);

        $timezone = DashboardService::TIMEZONE;
        $from = $request->date('from', tz: $timezone)
            ?? ($defaultFrom ? $defaultFrom() : ($startOfDay ? now($timezone)->startOfDay() : now($timezone)->startOfMonth()));
        $to = $request->date('to', tz: $timezone) ?? now($timezone)->endOfDay();

        if ($from->diffInDays($to) > 90) {
            if ($abortOnRangeExceeded) {
                abort(422, 'Date range cannot exceed 90 days.');
            }

            abort(response()->json(['message' => 'Date range cannot exceed 90 days.'], 422));
        }

        return [$from, $to, $request->string('dev_eui')->value() ?: null];
    }
}
