<?php
/**
 * Live map support:
 *  - work_locations.route_path (optional): a project route drawn on the map, JSON [[lat, lng], …], entered in
 *    Organization → Work locations as one "latitude, longitude" pair per line
 *  - map_tiles_csp(): lets ONLY the page that calls it load map images from OpenStreetMap (all other pages keep img-src 'self')
 * Map library: Leaflet 1.9.4 in assets/vendor/leaflet (BSD-2-Clause; verified against the npm registry integrity hash).
 * Tiles: © OpenStreetMap contributors. The public OSM tile server suits light use; for heavy use pick a tile provider
 * (change MAP_TILE_URL and MAP_TILE_HOST together).
 */

require_once __DIR__ . '/db.php';

const MAP_TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
const MAP_TILE_HOST = 'https://tile.openstreetmap.org';
const MAP_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';
const MAP_ROUTE_MAX_POINTS = 500;

function map_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = array_column(db()->query('SHOW COLUMNS FROM work_locations')->fetch_all(MYSQLI_ASSOC), 'Field');
        if (!in_array('route_path', $have, true)) db()->query('ALTER TABLE work_locations ADD COLUMN route_path TEXT NULL');
    } catch (Throwable $e) {
        error_log('map_schema: ' . $e->getMessage());
    }
}

/** Parses "lat, lng" lines into [[lat, lng], …]. Returns [points|null, error|null]; empty text = no route. */
function map_parse_route(string $text): array
{
    $pts = [];
    foreach (preg_split('/\R/', trim($text)) as $n => $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (!preg_match('/^(-?\d{1,2}(?:\.\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:\.\d+)?)$/', $line, $m)) return [null, 'Line ' . ($n + 1) . ' is not "latitude, longitude".'];
        $lat = (float) $m[1]; $lng = (float) $m[2];
        if (abs($lat) > 90 || abs($lng) > 180) return [null, 'Line ' . ($n + 1) . ' is outside the valid range.'];
        $pts[] = [round($lat, 7), round($lng, 7)];
        if (count($pts) > MAP_ROUTE_MAX_POINTS) return [null, 'At most ' . MAP_ROUTE_MAX_POINTS . ' points.'];
    }
    if (count($pts) === 1) return [null, 'A route needs at least two points.'];
    return [$pts ?: null, null];
}

/** Stored route → editable text (one pair per line). */
function map_route_text(?string $json): string
{
    $pts = json_decode((string) $json, true);
    if (!is_array($pts)) return '';
    return implode("\n", array_map(fn ($p) => $p[0] . ', ' . $p[1], array_filter($pts, 'is_array')));
}

/** Sends this page's Content-Security-Policy with the map tile host added to img-src (replaces the default header). */
function map_tiles_csp(): void
{
    if (headers_sent()) return;
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' 'wasm-unsafe-eval'; "
         . "style-src 'self' 'unsafe-inline'; font-src 'self' data:; "
         . "img-src 'self' data: blob: " . MAP_TILE_HOST . "; media-src 'self' blob:; connect-src 'self'; worker-src 'self' blob:; "
         . "frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'");
}
