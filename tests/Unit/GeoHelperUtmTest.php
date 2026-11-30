<?php

use App\Support\GeoHelper;

it('projects the zone 48 central meridian on the equator to the false origin', function () {
    expect(GeoHelper::toUtm(0.0, 105.0))->toBe(['easting' => 500000.0, 'northing' => 10000000.0]);
});

it('projects a southern point one degree below the equator', function () {
    $utm = GeoHelper::toUtm(-1.0, 105.0);

    // Meridian arc for 1° on WGS84 is 110 574.39 m, scaled by k0 = 0.9996.
    expect($utm['easting'])->toEqualWithDelta(500000.0, 0.01)
        ->and($utm['northing'])->toEqualWithDelta(10000000 - 110574.39 * 0.9996, 1.0);
});

it('places points mirrored across the central meridian symmetrically', function () {
    $east = GeoHelper::toUtm(-3.0, 106.0);
    $west = GeoHelper::toUtm(-3.0, 104.0);

    expect($east['easting'] - 500000)->toEqualWithDelta(500000 - $west['easting'], 0.01)
        ->and($east['northing'])->toEqualWithDelta($west['northing'], 0.01)
        ->and($east['easting'])->toBeGreaterThan(611000.0);
});
