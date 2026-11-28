<?php
declare(strict_types=1);
require_once __DIR__ . "/ensemble-history.php";

/**
 * Estrae le serie Ensemble Open-Meteo e individua il ritorno di almeno
 * N ore consecutive con indice Thom inferiore alla soglia configurata.
 *
 * Oltre alla quota di membri favorevoli, il modulo misura quanto i membri
 * collocano il ritorno nello stesso intervallo temporale e conserva uno
 * storico leggero degli ultimi aggiornamenti per descrivere l'evoluzione
 * del segnale senza archiviare le serie meteo complete.
 */

function relief_return_member_id(string $key, string $variable): ?string
{
    if ($key === $variable) {
        return 'control';
    }
    $pattern = '/^' . preg_quote($variable, '/') . '_member(\d+)$/';
    if (preg_match($pattern, $key, $matches) === 1) {
        return 'member' . str_pad((string) ((int) $matches[1]), 2, '0', STR_PAD_LEFT);
    }
    return null;
}

function relief_return_member_series(array $hourly): array
{
    $temperatures = [];
    $humidities = [];

    foreach ($hourly as $key => $values) {
        if (!is_string($key) || !is_array($values)) {
            continue;
        }
        $temperatureMember = relief_return_member_id($key, 'temperature_2m');
        if ($temperatureMember !== null) {
            $temperatures[$temperatureMember] = $values;
            continue;
        }
        $humidityMember = relief_return_member_id($key, 'relative_humidity_2m');
        if ($humidityMember !== null) {
            $humidities[$humidityMember] = $values;
        }
    }

    $members = [];
    foreach ($temperatures as $memberId => $temperatureValues) {
        if (!isset($humidities[$memberId])) {
            continue;
        }
        $members[$memberId] = [
            'temperature' => $temperatureValues,
            'humidity' => $humidities[$memberId],
        ];
    }
    ksort($members, SORT_NATURAL);
    return $members;
}

function relief_return_window_end(array $times, int $lastIndex): string
{
    if (isset($times[$lastIndex + 1]) && is_string($times[$lastIndex + 1])) {
        return $times[$lastIndex + 1];
    }
    $value = isset($times[$lastIndex]) ? (string) $times[$lastIndex] : '';
    if ($value === '') {
        return '';
    }
    try {
        return (new DateTimeImmutable($value))->modify('+1 hour')->format('Y-m-d\TH:i');
    } catch (Throwable $e) {
        return $value;
    }
}

function relief_return_valid_pair_count(array $temperatures, array $humidities, int $skipHours): int
{
    $limit = min(count($temperatures), count($humidities));
    $count = 0;
    for ($i = max(0, $skipHours); $i < $limit; $i++) {
        if (is_numeric($temperatures[$i] ?? null) && is_numeric($humidities[$i] ?? null)) {
            $count++;
        }
    }
    return $count;
}

function relief_return_find_first_window(
    array $times,
    array $temperatures,
    array $humidities,
    float $threshold,
    int $minimumHours,
    int $skipHours
): ?array {
    $limit = min(count($times), count($temperatures), count($humidities));
    if ($limit <= $skipHours || $minimumHours < 1) {
        return null;
    }

    $runStart = null;
    $runValues = [];

    for ($i = max(0, $skipHours); $i < $limit; $i++) {
        $temp = $temperatures[$i] ?? null;
        $humidity = $humidities[$i] ?? null;
        $time = isset($times[$i]) ? (string) $times[$i] : '';
        if (!is_numeric($temp) || !is_numeric($humidity) || $time === '') {
            $runStart = null;
            $runValues = [];
            continue;
        }

        $thom = thom_index((float) $temp, (float) $humidity);
        if ($runStart !== null && $i > 0 && strtotime($time) - strtotime((string) $times[$i-1]) !== 3600) {
            if (count($runValues) >= $minimumHours) return ['start'=>(string)$times[$runStart], 'end'=>gmdate('Y-m-d\TH:i',strtotime((string)$times[$i-1])+3600), 'durationHours'=>count($runValues), 'minimumThom'=>round(min($runValues),1), 'averageThom'=>round(array_sum($runValues)/count($runValues),1)];
            $runStart=null; $runValues=[];
        }
        if ($thom < $threshold) {
            if ($runStart === null) {
                $runStart = $i;
                $runValues = [];
            }
            $runValues[] = $thom;
            continue;
        }

        if ($runStart !== null && count($runValues) >= $minimumHours) {
            $lastIndex = $i - 1;
            return [
                'start' => (string) $times[$runStart],
                'end' => relief_return_window_end($times, $lastIndex),
                'durationHours' => count($runValues),
                'minimumThom' => round(min($runValues), 1),
                'averageThom' => round(array_sum($runValues) / count($runValues), 1),
            ];
        }
        $runStart = null;
        $runValues = [];
    }

    if ($runStart !== null && count($runValues) >= $minimumHours) {
        $lastIndex = $runStart + count($runValues) - 1;
        return [
            'start' => (string) $times[$runStart],
            'end' => relief_return_window_end($times, $lastIndex),
            'durationHours' => count($runValues),
            'minimumThom' => round(min($runValues), 1),
            'averageThom' => round(array_sum($runValues) / count($runValues), 1),
        ];
    }

    return null;
}

function relief_return_time_sort_value(string $value): int
{
    $timestamp = strtotime($value);
    return $timestamp === false ? PHP_INT_MAX : $timestamp;
}

function relief_return_percentile(array $values, float $percentile): ?float
{
    $numeric = array_values(array_filter($values, static fn($value): bool => is_numeric($value)));
    if (!$numeric) {
        return null;
    }
    sort($numeric, SORT_NUMERIC);
    if (count($numeric) === 1) {
        return (float) $numeric[0];
    }

    $position = max(0.0, min(1.0, $percentile)) * (count($numeric) - 1);
    $lower = (int) floor($position);
    $upper = (int) ceil($position);
    if ($lower === $upper) {
        return (float) $numeric[$lower];
    }
    $weight = $position - $lower;
    return ((float) $numeric[$lower] * (1 - $weight)) + ((float) $numeric[$upper] * $weight);
}

function relief_return_start_spread_hours(array $windows): ?float
{
    $timestamps = [];
    foreach ($windows as $window) {
        $timestamp = relief_return_time_sort_value((string) ($window['start'] ?? ''));
        if ($timestamp !== PHP_INT_MAX) {
            $timestamps[] = $timestamp;
        }
    }
    if (count($timestamps) < 2) {
        return count($timestamps) === 1 ? 0.0 : null;
    }
    $q1 = relief_return_percentile($timestamps, 0.25);
    $q3 = relief_return_percentile($timestamps, 0.75);
    if ($q1 === null || $q3 === null) {
        return null;
    }
    return round(max(0.0, ($q3 - $q1) / 3600), 1);
}

/**
 * Trova il gruppo più numeroso di prime finestre il cui orario di inizio
 * cade entro un intervallo mobile configurabile (12 ore di default).
 */
function relief_return_temporal_consensus(array $windows, int $totalMembers, int $clusterHours = 12): ?array
{
    if (!$windows || $totalMembers < 1) {
        return null;
    }

    $items = [];
    foreach ($windows as $window) {
        $timestamp = relief_return_time_sort_value((string) ($window['start'] ?? ''));
        if ($timestamp === PHP_INT_MAX) {
            continue;
        }
        $items[] = ['timestamp' => $timestamp, 'window' => $window];
    }
    usort($items, static fn(array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);
    if (!$items) {
        return null;
    }

    $clusterSeconds = max(1, $clusterHours) * 3600;
    $bestLeft = 0;
    $bestRight = 0;
    $left = 0;
    foreach ($items as $right => $item) {
        while ($left < $right && ($item['timestamp'] - $items[$left]['timestamp']) > $clusterSeconds) {
            $left++;
        }
        $count = $right - $left + 1;
        $bestCount = $bestRight - $bestLeft + 1;
        $span = $item['timestamp'] - $items[$left]['timestamp'];
        $bestSpan = $items[$bestRight]['timestamp'] - $items[$bestLeft]['timestamp'];
        if ($count > $bestCount || ($count === $bestCount && $span < $bestSpan)) {
            $bestLeft = $left;
            $bestRight = $right;
        }
    }

    $clusterItems = array_slice($items, $bestLeft, $bestRight - $bestLeft + 1);
    $clusterWindows = array_map(static fn(array $item): array => $item['window'], $clusterItems);
    $memberCount = count($clusterWindows);
    $medianWindow = $clusterWindows[(int) floor(($memberCount - 1) / 2)];
    unset($medianWindow['memberId']);

    return [
        'members' => $memberCount,
        'percentOfAllMembers' => (int) round(($memberCount / $totalMembers) * 100),
        'percentOfReturningMembers' => (int) round(($memberCount / max(1, count($windows))) * 100),
        'clusterHours' => max(1, $clusterHours),
        'startRangeStart' => (string) ($clusterWindows[0]['start'] ?? ''),
        'startRangeEnd' => (string) ($clusterWindows[$memberCount - 1]['start'] ?? ''),
        'startSpanHours' => round(max(0, ($clusterItems[$memberCount - 1]['timestamp'] - $clusterItems[0]['timestamp']) / 3600), 1),
        'medianWindow' => $medianWindow,
    ];
}

function relief_return_summarize(
    array $decoded,
    float $threshold = 21.0,
    int $minimumHours = 2,
    int $skipHours = 24,
    int $clusterHours = 12
): array {
    $hourly = is_array($decoded['hourly'] ?? null) ? $decoded['hourly'] : [];
    $times = is_array($hourly['time'] ?? null) ? $hourly['time'] : [];
    $members = relief_return_member_series($hourly);

    $windows = [];
    $evaluableMembers = 0;
    $minimumEvaluableHours = min(24, max(2, count($times) - $skipHours));
    foreach ($members as $memberId => $series) {
        if (relief_return_valid_pair_count($series['temperature'], $series['humidity'], $skipHours) < $minimumEvaluableHours) {
            continue;
        }
        $evaluableMembers++;
        $window = relief_return_find_first_window(
            $times,
            $series['temperature'],
            $series['humidity'],
            $threshold,
            $minimumHours,
            $skipHours
        );
        if ($window !== null) {
            $window['memberId'] = $memberId;
            $windows[] = $window;
        }
    }

    usort($windows, static function (array $a, array $b): int {
        return relief_return_time_sort_value((string) ($a['start'] ?? ''))
            <=> relief_return_time_sort_value((string) ($b['start'] ?? ''));
    });

    $totalMembers = $evaluableMembers;
    $membersWithReturn = count($windows);
    $supportPercent = $totalMembers > 0
        ? (int) round(($membersWithReturn / $totalMembers) * 100)
        : 0;

    $medianWindow = null;
    if ($windows) {
        $medianWindow = $windows[(int) floor((count($windows) - 1) / 2)];
        unset($medianWindow['memberId']);
    }

    $earliestWindow = $windows[0] ?? null;
    if ($earliestWindow !== null) {
        unset($earliestWindow['memberId']);
    }

    $dayCounts = [];
    foreach ($windows as $window) {
        $day = substr((string) ($window['start'] ?? ''), 0, 10);
        if ($day === '') {
            continue;
        }
        $dayCounts[$day] = ($dayCounts[$day] ?? 0) + 1;
    }
    uksort($dayCounts, static function (string $a, string $b) use ($dayCounts): int {
        $countDiff = ($dayCounts[$b] ?? 0) <=> ($dayCounts[$a] ?? 0);
        return $countDiff !== 0 ? $countDiff : strcmp($a, $b);
    });
    $mostSharedDay = null;
    if ($dayCounts) {
        $day = (string) array_key_first($dayCounts);
        $mostSharedDay = [
            'date' => $day,
            'members' => (int) $dayCounts[$day],
            'percentOfAllMembers' => $totalMembers > 0
                ? (int) round(((int) $dayCounts[$day] / $totalMembers) * 100)
                : 0,
        ];
    }

    return [
        'totalMembers' => $totalMembers,
        'rawMembers' => count($members),
        'excludedMembers' => max(0, count($members) - $totalMembers),
        'membersWithReturn' => $membersWithReturn,
        'supportPercent' => $supportPercent,
        'earliestWindow' => $earliestWindow,
        'medianWindow' => $medianWindow,
        'mostSharedDay' => $mostSharedDay,
        'temporalConsensus' => relief_return_temporal_consensus($windows, $totalMembers, $clusterHours),
        'startSpreadHours' => relief_return_start_spread_hours($windows),
        'threshold' => $threshold,
        'minimumConsecutiveHours' => $minimumHours,
        'skippedFirstHours' => $skipHours,
        'forecastHours' => count($times),
        'timezone' => isset($decoded['timezone']) ? (string) $decoded['timezone'] : null,
        'utcOffsetSeconds' => isset($decoded['utc_offset_seconds']) && is_numeric($decoded['utc_offset_seconds'])
            ? (int) $decoded['utc_offset_seconds']
            : null,
    ];
}

function relief_return_snapshot(array $summary, string $generatedAt): array
{
    $temporal = is_array($summary['temporalConsensus'] ?? null) ? $summary['temporalConsensus'] : [];
    return [
        'generatedAt' => $generatedAt,
        'totalMembers' => (int) ($summary['totalMembers'] ?? 0),
        'membersWithReturn' => (int) ($summary['membersWithReturn'] ?? 0),
        'supportPercent' => (int) ($summary['supportPercent'] ?? 0),
        'temporalConsensusMembers' => (int) ($temporal['members'] ?? 0),
        'temporalConsensusPercent' => (int) ($temporal['percentOfAllMembers'] ?? 0),
        'clusterMedianStart' => isset($temporal['medianWindow']['start']) ? (string) $temporal['medianWindow']['start'] : null,
        'startSpreadHours' => isset($summary['startSpreadHours']) && is_numeric($summary['startSpreadHours'])
            ? (float) $summary['startSpreadHours']
            : null,
    ];
}

function relief_return_snapshot_timestamp(array $snapshot): int
{
    $timestamp = strtotime((string) ($snapshot['generatedAt'] ?? ''));
    return $timestamp === false ? 0 : $timestamp;
}

function relief_return_history_path(string $historyKey): string
{
    return cache_typed_dir('ensemble-history') . '/history-' . sha1($historyKey) . '.json';
}

/**
 * Salva al massimo pochi riepiloghi numerici. Le serie orarie dei membri non
 * vengono mai archiviate nello storico.
 */
function relief_return_history_update(
    string $historyKey,
    array $snapshot,
    int $maxSnapshots = 6,
    int $maxAgeSeconds = 259200
): array {
    $path = relief_return_history_path($historyKey);
    $handle = @fopen($path, 'c+');
    if ($handle === false) {
        return [$snapshot];
    }

    $snapshots = [];
    try {
        if (!flock($handle, LOCK_EX)) {
            return [$snapshot];
        }
        rewind($handle);
        $raw = stream_get_contents($handle);
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (is_array($decoded['snapshots'] ?? null)) {
            $snapshots = $decoded['snapshots'];
        }

        $now = time();
        $snapshots = array_values(array_filter($snapshots, static function ($item) use ($now, $maxAgeSeconds): bool {
            if (!is_array($item)) {
                return false;
            }
            $timestamp = relief_return_snapshot_timestamp($item);
            return $timestamp > 0 && ($now - $timestamp) <= max(3600, $maxAgeSeconds) && !empty($item['evidence']);
        }));
        usort($snapshots, static fn(array $a, array $b): int => relief_return_snapshot_timestamp($a) <=> relief_return_snapshot_timestamp($b));

        $lastIndex = count($snapshots) - 1;
        $lastTimestamp = $lastIndex >= 0 ? relief_return_snapshot_timestamp($snapshots[$lastIndex]) : 0;
        $currentTimestamp = relief_return_snapshot_timestamp($snapshot);
        // No cycle identifier is guaranteed by the API. Only count materially different overlapping
        // series, separated by at least 12h, as distinct observations. A rolling horizon alone is not evidence.
        if ($lastIndex < 0) {
            $snapshots[] = $snapshot;
        } elseif (empty(ensemble_history_common($snapshots[$lastIndex]['evidence'], $snapshot['evidence'] ?? []))) {
            $snapshots = [$snapshot];
        } elseif ($currentTimestamp - $lastTimestamp >= 43200 && ensemble_history_distinct($snapshots[$lastIndex]['evidence'], $snapshot['evidence'] ?? [])) {
            $snapshots[] = $snapshot;
        }
        $snapshots = array_slice($snapshots, -max(2, $maxSnapshots));

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode([
            'version' => 2,
            'updatedAt' => gmdate('c'),
            'snapshots' => $snapshots,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($handle);
        flock($handle, LOCK_UN);
    } finally {
        fclose($handle);
    }

    return $snapshots ?: [$snapshot];
}

function relief_return_similar_window_streak(array $snapshots, int $toleranceHours = 18): int
{
    if (!$snapshots) {
        return 0;
    }
    $count = 0;
    $reference = null;
    for ($i = count($snapshots) - 1; $i >= 0; $i--) {
        $start = strtotime((string) ($snapshots[$i]['clusterMedianStart'] ?? ''));
        if ($start === false) {
            break;
        }
        if ($reference !== null && abs($reference - $start) > max(1, $toleranceHours) * 3600) {
            break;
        }
        $count++;
        $reference = $start;
    }
    return $count;
}

function relief_return_signal_streak(array $snapshots): int
{
    $count = 0;
    for ($i = count($snapshots) - 1; $i >= 0; $i--) {
        if ((int) ($snapshots[$i]['membersWithReturn'] ?? 0) < 1) {
            break;
        }
        $count++;
    }
    return $count;
}

function relief_return_history_trend(array $snapshots): array
{
    $snapshots = array_values(array_filter($snapshots, 'is_array'));
    if (!$snapshots) {
        return [
            'previousAvailable' => false,
            'direction' => 'first',
            'reason' => 'no_history',
            'observationsStored' => 0,
            'consecutiveSignalUpdates' => 0,
            'consecutiveSimilarWindowUpdates' => 0,
        ];
    }

    $current = $snapshots[count($snapshots) - 1];
    $base = [
        'previousAvailable' => count($snapshots) > 1,
        'direction' => 'first',
        'reason' => 'no_history',
        'observationsStored' => count($snapshots),
        'consecutiveSignalUpdates' => relief_return_signal_streak($snapshots),
        'consecutiveSimilarWindowUpdates' => relief_return_similar_window_streak($snapshots),
        'current' => $current,
    ];
    if (count($snapshots) < 2) {
        return $base;
    }

    $previous = $snapshots[count($snapshots) - 2];
    $supportDelta = (int) ($current['supportPercent'] ?? 0) - (int) ($previous['supportPercent'] ?? 0);
    $timingDelta = (int) ($current['temporalConsensusPercent'] ?? 0) - (int) ($previous['temporalConsensusPercent'] ?? 0);
    $currentSpread = isset($current['startSpreadHours']) && is_numeric($current['startSpreadHours']) ? (float) $current['startSpreadHours'] : null;
    $previousSpread = isset($previous['startSpreadHours']) && is_numeric($previous['startSpreadHours']) ? (float) $previous['startSpreadHours'] : null;
    $spreadDelta = $currentSpread !== null && $previousSpread !== null
        ? round($currentSpread - $previousSpread, 1)
        : null;

    $direction = 'stable';
    $reason = 'minor_change';
    $currentReturning = (int) ($current['membersWithReturn'] ?? 0);
    $previousReturning = (int) ($previous['membersWithReturn'] ?? 0);

    if ($currentReturning === 0 && $previousReturning > 0) {
        $direction = 'weakening';
        $reason = 'signal_disappeared';
    } elseif ($currentReturning > 0 && $previousReturning === 0) {
        $direction = 'consolidating';
        $reason = 'signal_appeared';
    } elseif (
        ($supportDelta >= 10 && $timingDelta >= -5)
        || ($timingDelta >= 10 && $supportDelta >= -5)
        || ($supportDelta >= 5 && $timingDelta >= 5)
        || ($spreadDelta !== null && $spreadDelta <= -6 && $supportDelta >= -5 && $currentReturning > 0)
    ) {
        $direction = 'consolidating';
        $reason = $supportDelta >= 10
            ? 'support_up'
            : ($timingDelta >= 10 ? 'timing_up' : 'spread_tighter');
    } elseif (
        ($supportDelta <= -10 && $timingDelta <= 5)
        || ($timingDelta <= -10 && $supportDelta <= 5)
        || ($supportDelta <= -5 && $timingDelta <= -5)
        || ($spreadDelta !== null && $spreadDelta >= 6 && $supportDelta <= 5 && $previousReturning > 0)
    ) {
        $direction = 'weakening';
        $reason = $supportDelta <= -10
            ? 'support_down'
            : ($timingDelta <= -10 ? 'timing_down' : 'spread_wider');
    }

    return array_merge($base, [
        'previousAvailable' => true,
        'direction' => $direction,
        'reason' => $reason,
        'supportDeltaPoints' => $supportDelta,
        'temporalConsensusDeltaPoints' => $timingDelta,
        'spreadDeltaHours' => $spreadDelta,
        'previousGeneratedAt' => (string) ($previous['generatedAt'] ?? ''),
        'hoursSincePrevious' => round(max(0, relief_return_snapshot_timestamp($current) - relief_return_snapshot_timestamp($previous)) / 3600, 1),
        'previous' => $previous,
    ]);
}
