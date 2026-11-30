<?php

use App\Models\Alert;
use App\Models\Device;
use App\Models\Geofence;
use App\Models\GpsLog;
use App\Models\MapTileset;
use App\Models\User;
use Carbon\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    // Report dates are WIB days: pin the clock to midday WIB so UTC and WIB share the same date.
    $this->travelTo(Carbon::parse('2026-03-10 05:00:00', 'UTC'));
    $this->admin = User::factory()->admin()->create();
    $this->operator = User::factory()->operator()->create();
    $this->device = Device::factory()->create();
});

// --- Access control ---

it('allows admin to view reports page', function () {
    $this->actingAs($this->admin)
        ->get('/admin/reports')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/reports/index')
            ->has('tilesets')
        );
});

it('passes map tilesets to the reports page', function () {
    $tileset = MapTileset::create([
        'name' => 'Satellite Overlay',
        'slug' => 'satellite-overlay',
        'min_zoom' => 0,
        'max_zoom' => 19,
    ]);

    $this->actingAs($this->admin)
        ->get('/admin/reports')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/reports/index')
            ->has('tilesets', 1)
            ->where('tilesets.0.id', $tileset->id)
            ->where('tilesets.0.name', $tileset->name)
            ->where('tilesets.0.slug', $tileset->slug)
            ->where('tilesets.0.tile_url', fn ($url) => str_contains($url, "map-tiles/{$tileset->slug}/{z}/{x}/{y}.png"))
        );
});

it('denies operator access to reports page', function () {
    $this->actingAs($this->operator)
        ->get('/admin/reports')
        ->assertForbidden();
});

it('redirects unauthenticated users from reports page', function () {
    $this->get('/admin/reports')
        ->assertRedirect('/login');
});

// --- Fleet utilization ---

it('returns fleet utilization data as JSON', function () {
    GpsLog::factory()->count(3)->sequence(
        fn ($seq) => ['recorded_at' => now()->subHours(1)->subSeconds($seq->index + 1)]
    )->create(['dev_eui' => $this->device->dev_eui]);

    $this->actingAs($this->admin)
        ->getJson('/admin/reports/fleet-utilization?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                '*' => ['dev_eui', 'device_name', 'unit_type', 'log_count', 'operation_hours', 'distance_km', 'avg_speed_kmh', 'max_speed_kmh'],
            ],
        ]);
});

it('filters fleet utilization by device', function () {
    $other = Device::factory()->create();
    GpsLog::factory()->count(2)->sequence(
        fn ($seq) => ['recorded_at' => now()->subSeconds($seq->index + 1)]
    )->create(['dev_eui' => $this->device->dev_eui]);
    GpsLog::factory()->count(2)->sequence(
        fn ($seq) => ['recorded_at' => now()->subSeconds($seq->index + 1)]
    )->create(['dev_eui' => $other->dev_eui]);

    $response = $this->actingAs($this->admin)
        ->getJson('/admin/reports/fleet-utilization?from='.today()->toDateString().'&to='.today()->toDateString().'&dev_eui='.$this->device->dev_eui)
        ->assertOk();

    $data = $response->json('data');
    expect($data)->toHaveCount(1)
        ->and($data[0]['dev_eui'])->toBe($this->device->dev_eui);
});

// --- Summary KPIs ---

it('returns summary KPIs as JSON', function () {
    Device::factory()->create(['is_active' => true, 'last_seen_at' => now()]);
    Alert::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'alert_type' => 'overspeed',
        'triggered_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->getJson('/admin/reports/summary')
        ->assertOk()
        ->assertJsonStructure(['active_units', 'online_now', 'alerts_today', 'avg_utilization_pct']);
});

it('denies operator access to summary KPIs', function () {
    $this->actingAs($this->operator)
        ->get('/admin/reports/summary')
        ->assertForbidden();
});

// --- Raw GPS data ---

it('returns paginated raw GPS data as JSON', function () {
    GpsLog::factory()->count(3)->sequence(
        fn ($seq) => ['recorded_at' => now()->subSeconds($seq->index + 1)]
    )->create(['dev_eui' => $this->device->dev_eui]);

    $response = $this->actingAs($this->admin)
        ->getJson('/admin/reports/raw-gps-data?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                '*' => ['dev_eui', 'device_name', 'unit_type', 'latitude', 'longitude', 'speed_kmh', 'heading_deg', 'rssi', 'snr', 'recorded_at'],
            ],
            'current_page',
            'last_page',
            'total',
        ]);

    expect($response->json('total'))->toBe(3);
});

it('denies operator access to raw GPS data report', function () {
    $this->actingAs($this->operator)
        ->get('/admin/reports/raw-gps-data')
        ->assertForbidden();
});

// --- Speed violations ---

it('returns speed violations as JSON', function () {
    Alert::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'alert_type' => 'overspeed',
        'triggered_at' => now(),
        'meta' => ['speed_kmh' => 85, 'threshold' => 60],
    ]);

    $this->actingAs($this->admin)
        ->getJson('/admin/reports/speed-violations?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                '*' => ['id', 'dev_eui', 'device_name', 'speed_kmh', 'threshold_kmh', 'triggered_at', 'is_resolved'],
            ],
            'summary',
        ]);
});

it('excludes non-overspeed alerts from speed violations report', function () {
    Alert::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'alert_type' => 'offline',
        'triggered_at' => now(),
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson('/admin/reports/speed-violations?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk();

    expect($response->json('data'))->toBeEmpty();
});

// --- CSV exports ---

it('exports GPS logs as CSV download', function () {
    GpsLog::factory()->create(['dev_eui' => $this->device->dev_eui, 'recorded_at' => now()]);

    $this->actingAs($this->admin)
        ->get('/admin/reports/export/gps-logs?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
});

it('exports alerts as CSV download', function () {
    Alert::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'alert_type' => 'overspeed',
        'triggered_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->get('/admin/reports/export/alerts?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
});

it('denies operator access to CSV exports', function () {
    $this->actingAs($this->operator)
        ->get('/admin/reports/export/gps-logs')
        ->assertForbidden();

    $this->actingAs($this->operator)
        ->get('/admin/reports/export/alerts')
        ->assertForbidden();
});

// --- Geofence alerts ---

it('returns geofence alerts as JSON', function () {
    Alert::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'alert_type' => 'geofence',
        'triggered_at' => now(),
        'meta' => ['geofence_name' => 'Loading Zone A', 'event' => 'enter'],
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson('/admin/reports/geofence-alerts?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertJsonStructure([
            'data' => ['*' => ['id', 'dev_eui', 'device_name', 'geofence_name', 'event', 'triggered_at']],
        ]);

    expect($response->json('data.0.geofence_name'))->toBe('Loading Zone A')
        ->and($response->json('data.0.event'))->toBe('enter');
});

it('excludes non-geofence alerts from geofence alerts report', function () {
    Alert::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'alert_type' => 'overspeed',
        'triggered_at' => now(),
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson('/admin/reports/geofence-alerts?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk();

    expect($response->json('data'))->toBeEmpty();
});

it('exports geofence alerts as Excel download', function () {
    Alert::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'alert_type' => 'geofence',
        'triggered_at' => now(),
        'meta' => ['geofence_name' => 'Loading Zone A', 'event' => 'enter'],
    ]);

    $this->actingAs($this->admin)
        ->get('/admin/reports/export/geofence-alerts?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('denies operator access to geofence alerts report and export', function () {
    $this->actingAs($this->operator)
        ->get('/admin/reports/geofence-alerts')
        ->assertForbidden();

    $this->actingAs($this->operator)
        ->get('/admin/reports/export/geofence-alerts')
        ->assertForbidden();
});

// --- Cycle time ---

it('detects a completed loading-dumping-loading cycle', function () {
    Geofence::factory()->create([
        'zone_type' => 'loading',
        'polygon' => [
            ['lat' => 1.001, 'lng' => 0.999],
            ['lat' => 1.001, 'lng' => 1.001],
            ['lat' => 0.999, 'lng' => 1.001],
            ['lat' => 0.999, 'lng' => 0.999],
        ],
    ]);
    Geofence::factory()->create([
        'zone_type' => 'dumping',
        'polygon' => [
            ['lat' => 2.001, 'lng' => 1.999],
            ['lat' => 2.001, 'lng' => 2.001],
            ['lat' => 1.999, 'lng' => 2.001],
            ['lat' => 1.999, 'lng' => 1.999],
        ],
    ]);

    $this->device->update(['unit_type' => 'dt']);
    $start = today()->addHours(8);

    // [lat/lng, minute]: loading → haul road → dumping → haul road → loading.
    foreach ([[1.0, 0], [1.5, 2], [2.0, 10], [1.5, 12], [1.0, 20]] as [$coord, $minute]) {
        GpsLog::factory()->create([
            'dev_eui' => $this->device->dev_eui,
            'latitude' => $coord,
            'longitude' => $coord,
            'recorded_at' => $start->copy()->addMinutes($minute),
        ]);
    }

    $response = $this->actingAs($this->admin)
        ->getJson('/admin/reports/cycle-time?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk();

    $trips = $response->json('trips');
    expect($trips)->toHaveCount(1)
        ->and($trips[0]['cycle_duration_min'])->toBe(20)
        ->and($trips[0]['haul_duration_min'])->toBe(8)
        ->and($trips[0]['distance_km'])->toBeGreaterThan(0)
        ->and($trips[0]['avg_speed_kmh'])->toBeGreaterThan(0);
});

// --- Delay & waiting time ---

it('detects a delay stop outside any geofence', function () {
    $start = now()->subHours(2);

    // Simulate a device reporting every 30s while stationary for 10 minutes (real send interval).
    GpsLog::factory()->count(21)->sequence(
        fn ($seq) => ['recorded_at' => $start->copy()->addSeconds($seq->index * 30)]
    )->create([
        'dev_eui' => $this->device->dev_eui,
        'latitude' => 1.0,
        'longitude' => 1.0,
        'speed_kmh' => 0.5,
    ]);

    GpsLog::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'latitude' => 1.0,
        'longitude' => 1.0,
        'speed_kmh' => 40,
        'recorded_at' => $start->copy()->addMinutes(11),
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson('/admin/reports/delay-waiting?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertJsonStructure([
            'stops' => ['*' => ['dev_eui', 'type', 'zone', 'started_at', 'ended_at', 'duration_min']],
            'summary',
        ]);

    $stops = $response->json('stops');
    expect($stops)->toHaveCount(1)
        ->and($stops[0]['type'])->toBe('delay')
        ->and($stops[0]['zone'])->toBe('on_route');
});

it('ignores short stationary periods below the minimum stop threshold', function () {
    $start = now()->subHour();
    GpsLog::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'speed_kmh' => 0.5,
        'recorded_at' => $start,
    ]);
    GpsLog::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'speed_kmh' => 0.5,
        'recorded_at' => $start->copy()->addMinute(),
    ]);
    GpsLog::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'speed_kmh' => 40,
        'recorded_at' => $start->copy()->addMinutes(2),
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson('/admin/reports/delay-waiting?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk();

    expect($response->json('stops'))->toBeEmpty();
});

// --- Gateway reliability ---

it('returns gateway reliability stats as JSON', function () {
    GpsLog::factory()->count(3)->sequence(
        fn ($seq) => ['recorded_at' => now()->subSeconds($seq->index + 1)]
    )->create([
        'dev_eui' => $this->device->dev_eui,
        'gateway_id' => 'GW-001',
        'rssi' => -90,
        'snr' => 5,
    ]);

    $response = $this->actingAs($this->admin)
        ->getJson('/admin/reports/gateway-reliability?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertJsonStructure([
            'data' => ['*' => ['gateway_id', 'uplink_count', 'device_count', 'avg_rssi', 'min_rssi', 'max_rssi', 'avg_snr', 'first_seen', 'last_seen']],
        ]);

    $data = $response->json('data');
    expect($data)->toHaveCount(1)
        ->and($data[0]['gateway_id'])->toBe('GW-001')
        ->and($data[0]['uplink_count'])->toBe(3);
});

it('denies operator access to delay-waiting and gateway-reliability reports', function () {
    $this->actingAs($this->operator)
        ->get('/admin/reports/delay-waiting')
        ->assertForbidden();

    $this->actingAs($this->operator)
        ->get('/admin/reports/gateway-reliability')
        ->assertForbidden();
});

// --- Excel exports ---

it('exports fleet utilization as Excel download', function () {
    GpsLog::factory()->create(['dev_eui' => $this->device->dev_eui, 'recorded_at' => now()]);

    $this->actingAs($this->admin)
        ->get('/admin/reports/export/fleet-utilization?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('exports speed violations as Excel download', function () {
    Alert::factory()->create([
        'dev_eui' => $this->device->dev_eui,
        'alert_type' => 'overspeed',
        'triggered_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->get('/admin/reports/export/speed-violations?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('exports cycle time as Excel download', function () {
    $this->actingAs($this->admin)
        ->get('/admin/reports/export/cycle-time?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('exports delay & waiting as Excel download', function () {
    $this->actingAs($this->admin)
        ->get('/admin/reports/export/delay-waiting?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('exports gateway reliability as Excel download', function () {
    GpsLog::factory()->create(['dev_eui' => $this->device->dev_eui, 'gateway_id' => 'GW-001', 'recorded_at' => now()]);

    $this->actingAs($this->admin)
        ->get('/admin/reports/export/gateway-reliability?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

it('denies operator access to Excel exports', function () {
    $this->actingAs($this->operator)
        ->get('/admin/reports/export/fleet-utilization')
        ->assertForbidden();

    $this->actingAs($this->operator)
        ->get('/admin/reports/export/speed-violations')
        ->assertForbidden();

    $this->actingAs($this->operator)
        ->get('/admin/reports/export/cycle-time')
        ->assertForbidden();

    $this->actingAs($this->operator)
        ->get('/admin/reports/export/delay-waiting')
        ->assertForbidden();

    $this->actingAs($this->operator)
        ->get('/admin/reports/export/gateway-reliability')
        ->assertForbidden();
});

// --- Geofence visits ---

it('lists every geofence visit with entry and exit times', function () {
    $square = fn (float $c) => [
        ['lat' => $c + 0.001, 'lng' => $c - 0.001],
        ['lat' => $c + 0.001, 'lng' => $c + 0.001],
        ['lat' => $c - 0.001, 'lng' => $c + 0.001],
        ['lat' => $c - 0.001, 'lng' => $c - 0.001],
    ];
    Geofence::factory()->create(['name' => 'Workshop', 'zone_type' => 'none', 'polygon' => $square(1.0)]);
    Geofence::factory()->create(['name' => 'Parkir A', 'zone_type' => 'parking', 'polygon' => $square(2.0)]);

    $start = today()->addHours(8);

    // Workshop 08:00–08:10 (exit at first fix outside), then still parked at Parkir A at the end.
    foreach ([[1.0, 0], [1.0, 5], [1.5, 10], [2.0, 15], [2.0, 20]] as [$coord, $minute]) {
        GpsLog::factory()->create([
            'dev_eui' => $this->device->dev_eui,
            'latitude' => $coord,
            'longitude' => $coord,
            'recorded_at' => $start->copy()->addMinutes($minute),
        ]);
    }

    $visits = $this->actingAs($this->admin)
        ->getJson('/admin/reports/geofence-visits?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->json('visits');

    $workshop = collect($visits)->firstWhere('geofence_name', 'Workshop');
    $parking = collect($visits)->firstWhere('geofence_name', 'Parkir A');

    expect($visits)->toHaveCount(2)
        ->and($workshop['duration_min'])->toEqual(10)
        ->and($workshop['exited_at'])->not->toBeNull()
        ->and($parking['zone_type'])->toBe('parking')
        ->and($parking['exited_at'])->toBeNull()
        ->and($parking['duration_min'])->toEqual(5);
});

it('exports geofence visits as Excel download', function () {
    $this->actingAs($this->admin)
        ->get('/admin/reports/export/geofence-visits?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertDownload();
});

it('counts idle time in a parking zone separately from operational idle', function () {
    Geofence::factory()->create([
        'zone_type' => 'parking',
        'polygon' => [
            ['lat' => 1.001, 'lng' => 0.999],
            ['lat' => 1.001, 'lng' => 1.001],
            ['lat' => 0.999, 'lng' => 1.001],
            ['lat' => 0.999, 'lng' => 0.999],
        ],
    ]);
    $start = today()->addHours(8);

    GpsLog::factory()->count(21)->sequence(
        fn ($seq) => ['recorded_at' => $start->copy()->addSeconds($seq->index * 30)]
    )->create(['dev_eui' => $this->device->dev_eui, 'latitude' => 1.0, 'longitude' => 1.0, 'speed_kmh' => 0]);

    $response = $this->actingAs($this->admin)
        ->getJson('/admin/reports/delay-waiting?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk();

    expect($response->json('stops.0.type'))->toBe('parking')
        ->and($response->json('summary.0.parking_min'))->toEqual(10)
        ->and($response->json('summary.0.idle_min'))->toEqual(0);
});

// --- Speed profile ---

it('returns daily speed stats and a time-weighted speed distribution', function () {
    $start = today()->addHours(8);

    // 0–4 min at 30 km/h, 4–6 min at 60 km/h, then stopped.
    foreach ([[30, 0], [30, 2], [60, 4], [0, 6]] as [$speed, $minute]) {
        GpsLog::factory()->create([
            'dev_eui' => $this->device->dev_eui,
            'speed_kmh' => $speed,
            'recorded_at' => $start->copy()->addMinutes($minute),
        ]);
    }

    $response = $this->actingAs($this->admin)
        ->getJson('/admin/reports/speed-profile?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk();

    $distribution = collect($response->json('distribution'))->keyBy('label');

    expect($response->json('daily'))->toHaveCount(1)
        ->and($response->json('daily.0.max_speed_kmh'))->toEqual(60)
        ->and($response->json('daily.0.avg_speed_kmh'))->toEqual(40)
        ->and($distribution['30–40']['pct'])->toEqual(66.7)
        ->and($distribution['50+']['pct'])->toEqual(33.3);
});

it('exports the speed profile as Excel download', function () {
    $this->actingAs($this->admin)
        ->get('/admin/reports/export/speed-profile?from='.today()->toDateString().'&to='.today()->toDateString())
        ->assertOk()
        ->assertDownload();
});

it('denies operator access to geofence visits and speed profile', function () {
    $this->actingAs($this->operator)->getJson('/admin/reports/geofence-visits')->assertForbidden();
    $this->actingAs($this->operator)->getJson('/admin/reports/speed-profile')->assertForbidden();
});

it('adds UTM 48S coordinates to the GPS log CSV export', function () {
    GpsLog::factory()->create(['dev_eui' => $this->device->dev_eui, 'latitude' => 0, 'longitude' => 105, 'recorded_at' => today()->addHours(8)]);

    $csv = $this->actingAs($this->admin)
        ->get('/admin/reports/export/gps-logs?from='.today()->toDateString().'&to='.today()->toDateString())
        ->streamedContent();

    expect($csv)->toContain('UTM 48S Easting')
        ->and($csv)->toContain(',500000,10000000,');
});

it('treats report dates as WIB calendar days', function () {
    // 2026-03-10 20:00 UTC is 2026-03-11 03:00 WIB.
    foreach ([0, 2] as $minute) {
        GpsLog::factory()->create([
            'dev_eui' => $this->device->dev_eui,
            'speed_kmh' => 20,
            'recorded_at' => Carbon::parse('2026-03-10 20:00:00', 'UTC')->addMinutes($minute),
        ]);
    }

    $march10 = $this->actingAs($this->admin)
        ->getJson('/admin/reports/speed-profile?from=2026-03-10&to=2026-03-10')
        ->assertOk();
    $march11 = $this->actingAs($this->admin)
        ->getJson('/admin/reports/speed-profile?from=2026-03-11&to=2026-03-11')
        ->assertOk();

    expect($march10->json('daily'))->toBeEmpty()
        ->and($march11->json('daily.0.date'))->toBe('2026-03-11');
});
