/**
 * WGS84 lat/lng → UTM (Transverse Mercator). Defaults to zone 48 South
 * (EPSG:32748), the site grid. Mirrors `GeoHelper::toUtm()` on the backend.
 */
export function toUtm(
    lat: number,
    lng: number,
    zone = 48,
    south = true,
): { easting: number; northing: number } {
    const a = 6378137;
    const f = 1 / 298.257223563;
    const k0 = 0.9996;
    const e2 = f * (2 - f);
    const ep2 = e2 / (1 - e2);
    const rad = Math.PI / 180;

    const phi = lat * rad;
    const lambda0 = ((zone - 1) * 6 - 180 + 3) * rad;

    const n = a / Math.sqrt(1 - e2 * Math.sin(phi) ** 2);
    const t = Math.tan(phi) ** 2;
    const c = ep2 * Math.cos(phi) ** 2;
    const A = Math.cos(phi) * (lng * rad - lambda0);

    const m =
        a *
        ((1 - e2 / 4 - (3 * e2 ** 2) / 64 - (5 * e2 ** 3) / 256) * phi -
            ((3 * e2) / 8 + (3 * e2 ** 2) / 32 + (45 * e2 ** 3) / 1024) *
                Math.sin(2 * phi) +
            ((15 * e2 ** 2) / 256 + (45 * e2 ** 3) / 1024) * Math.sin(4 * phi) -
            ((35 * e2 ** 3) / 3072) * Math.sin(6 * phi));

    const easting =
        k0 *
            n *
            (A +
                ((1 - t + c) * A ** 3) / 6 +
                ((5 - 18 * t + t ** 2 + 72 * c - 58 * ep2) * A ** 5) / 120) +
        500000;

    let northing =
        k0 *
        (m +
            n *
                Math.tan(phi) *
                (A ** 2 / 2 +
                    ((5 - t + 9 * c + 4 * c ** 2) * A ** 4) / 24 +
                    ((61 - 58 * t + t ** 2 + 600 * c - 330 * ep2) * A ** 6) /
                        720));

    if (south) {
        northing += 10000000;
    }

    return { easting, northing };
}

/** "E 412345 · N 9876543" — whole metres, the usual site notation. */
export function formatUtm(lat: number, lng: number): string {
    const { easting, northing } = toUtm(lat, lng);

    return `E ${Math.round(easting)} · N ${Math.round(northing)}`;
}
