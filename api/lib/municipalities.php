<?php
declare(strict_types=1);
require_once __DIR__ . "/overpass.php";

function municipality_name_key(string $name): string
{
    return normalize_text_key($name);
}

/**
 * Restituisce i comuni usando come punto meteo l'admin_centre OSM quando disponibile.
 * Il centro geometrico della boundary rimane solo un fallback esplicito.
 */
function load_places_from_overpass(float $centerLat, float $centerLon, float $radiusKm): array
{
    $radiusMeters = (int) round($radiusKm * 1000);
    $lat = number_format($centerLat, 6, '.', '');
    $lon = number_format($centerLon, 6, '.', '');

    $query = <<<OVERPASS
[out:json][timeout:20];
is_in({$lat},{$lon})->.centerAreas;
(
  relation(around:{$radiusMeters},{$lat},{$lon})["boundary"="administrative"]["admin_level"="8"]["name"];
  relation(pivot.centerAreas)["boundary"="administrative"]["admin_level"="8"]["name"];
)->.municipalityRelations;
(
  way(around:{$radiusMeters},{$lat},{$lon})["boundary"="administrative"]["admin_level"="8"]["name"];
  way(pivot.centerAreas)["boundary"="administrative"]["admin_level"="8"]["name"];
)->.municipalityWays;
.municipalityRelations out body center;
.municipalityWays out tags center;
node(r.municipalityRelations:"admin_centre");
out body;
OVERPASS;

    $response = overpass_fetch($query, overpass_region($centerLat, $centerLon, $radiusKm));
    $elements = is_array($response['elements'] ?? null) ? $response['elements'] : [];

    $adminCentresById = [];
    $adminCentresByName = [];
    foreach ($elements as $element) {
        if (($element['type'] ?? '') !== 'node') continue;
        if (!is_numeric($element['lat'] ?? null) || !is_numeric($element['lon'] ?? null)) continue;
        $tags = is_array($element['tags'] ?? null) ? $element['tags'] : [];
        $name = limit_text((string) ($tags['name'] ?? ''), 120);
        $row = [
            'lat' => (float) $element['lat'],
            'lon' => (float) $element['lon'],
            'id' => (string) ($element['id'] ?? ''),
        ];
        if ($row['id'] !== '') $adminCentresById[$row['id']] = $row;
        if ($name !== '') $adminCentresByName[municipality_name_key($name)][] = $row;
    }

    $places = [];
    $seen = [];
    foreach ($elements as $element) {
        $type = (string) ($element['type'] ?? '');
        if (!in_array($type, ['relation', 'way'], true)) continue;

        $tags = is_array($element['tags'] ?? null) ? $element['tags'] : [];
        $name = limit_text((string) ($tags['name'] ?? ''), 120);
        $center = is_array($element['center'] ?? null) ? $element['center'] : [];
        $boundaryLat = $element['lat'] ?? ($center['lat'] ?? null);
        $boundaryLon = $element['lon'] ?? ($center['lon'] ?? null);
        if ($name === '' || !is_numeric($boundaryLat) || !is_numeric($boundaryLon)) continue;

        $sampleLat = (float) $boundaryLat;
        $sampleLon = (float) $boundaryLon;
        $coordinateSource = $type === 'relation' ? 'boundary_center' : 'boundary_way_center';
        $nameKey = municipality_name_key($name);

        $representative = null;
        if ($type === 'relation' && is_array($element['members'] ?? null)) {
            foreach ($element['members'] as $member) {
                if (($member['type'] ?? '') !== 'node' || ($member['role'] ?? '') !== 'admin_centre') continue;
                $memberRef = (string) ($member['ref'] ?? '');
                if (isset($adminCentresById[$memberRef])) {
                    $representative = $adminCentresById[$memberRef];
                    break;
                }
            }
        }

        // Fallback per dati OSM incompleti: abbina il nodo per nome e prossimità.
        if ($representative === null && !empty($adminCentresByName[$nameKey])) {
            usort($adminCentresByName[$nameKey], static function (array $a, array $b) use ($sampleLat, $sampleLon): int {
                return haversine_km($sampleLat, $sampleLon, $a['lat'], $a['lon']) <=> haversine_km($sampleLat, $sampleLon, $b['lat'], $b['lon']);
            });
            $representative = $adminCentresByName[$nameKey][0];
        }

        if ($representative !== null) {
            $sampleLat = (float) $representative['lat'];
            $sampleLon = (float) $representative['lon'];
            $coordinateSource = 'admin_centre';
        }

        $distanceKm = haversine_km($centerLat, $centerLon, $sampleLat, $sampleLon);
        if ($distanceKm > $radiusKm) continue;

        $istatCode = trim((string) ($tags['ref:ISTAT'] ?? $tags['ref:istat'] ?? ''));
        $key = $istatCode !== '' ? 'istat:' . $istatCode : $nameKey . ':' . round($sampleLat, 2) . ':' . round($sampleLon, 2);
        $candidate = [
            'id' => $type . ':' . ($element['id'] ?? md5($name . $sampleLat . $sampleLon)),
            'name' => $name,
            'lat' => round_coord($sampleLat),
            'lon' => round_coord($sampleLon),
            'coordinateSource' => $coordinateSource,
            'boundaryCenter' => [
                'lat' => round_coord((float) $boundaryLat),
                'lon' => round_coord((float) $boundaryLon),
            ],
            'placeType' => 'municipality',
            'population' => isset($tags['population']) && is_numeric($tags['population']) ? (int) $tags['population'] : null,
            'distanceKm' => round($distanceKm, 1),
            'adminLevel' => (string) ($tags['admin_level'] ?? '8'),
            'istatCode' => $istatCode !== '' ? $istatCode : null,
            '_distanceRaw' => $distanceKm,
            '_priority' => $coordinateSource === 'admin_centre' ? 0 : ($type === 'relation' ? 1 : 2),
        ];

        if (!isset($seen[$key])) {
            $seen[$key] = count($places);
            $places[] = $candidate;
            continue;
        }

        $existingIndex = $seen[$key];
        $existing = $places[$existingIndex];
        if ($candidate['_priority'] < $existing['_priority'] || ($candidate['_priority'] === $existing['_priority'] && $candidate['_distanceRaw'] < $existing['_distanceRaw'])) {
            $places[$existingIndex] = $candidate;
        }
    }

    usort($places, static fn(array $a, array $b): int => $a['_distanceRaw'] <=> $b['_distanceRaw']);
    foreach ($places as &$place) {
        unset($place['_distanceRaw'], $place['_priority']);
    }
    unset($place);

    return $places;
}
