<?php
declare(strict_types=1);
require_once __DIR__ . '/overpass.php';
function geographic_radius_filter(array $rows, float $lat, float $lon, float $radius): array {
    $out=[];
    foreach ($rows as $row) {
        if (!is_array($row) || !is_numeric($row['lat']??null) || !is_numeric($row['lon']??null)) continue;
        $d=haversine_km($lat,$lon,(float)$row['lat'],(float)$row['lon']);
        if ($d>$radius) continue;
        $row['distanceKm']=round($d,1);
        if (isset($row['_distanceRaw'])) $row['_distanceRaw']=$d;
        $out[]=$row;
    }
    usort($out,static fn($a,$b)=>$a['distanceKm']<=>$b['distanceKm']);
    return $out;
}
function geographic_covering_record(string $kind,float $lat,float $lon,float $radius): ?array {
    $best=null;
    foreach (glob(cache_typed_dir('places').'/coverage-'.$kind.'-*.json') ?: [] as $file) {
        if (time()-(int)filemtime($file)>PLACES_PRUNE_MAX_AGE) continue;
        $v=cache_decode_path($file);
        if (!is_array($v) || !isset($v['lat'],$v['lon'],$v['radius'],$v['storedAt'],$v['rows']) || !is_array($v['rows'])) continue;
        $age=time()-(int)$v['storedAt'];
        if ($age<0 || $age>PLACES_PRUNE_MAX_AGE) continue;
        $distance=haversine_km($lat,$lon,(float)$v['lat'],(float)$v['lon']);
        if ($distance+$radius>(float)$v['radius']+0.000001) continue;
        if ($best===null || $v['storedAt']>$best['storedAt']) $best=$v;
    }
    return $best;
}
function geographic_radius_load(string $kind,float $lat,float $lon,float $radius,Closure $loader): array {
    $record=geographic_covering_record($kind,$lat,$lon,$radius);
    if ($record && time()-$record['storedAt']<=PLACES_CACHE_TTL) return [geographic_radius_filter($record['rows'],$lat,$lon,$radius),'hit'];
    try {
        $rows=$loader();
        $status=overpass_last_cache();
        // Raw cache hit is not new geographic data: preserve its original lifetime in the pool.
        if ($status==='live') {
            $path=cache_typed_dir('places').'/coverage-'.$kind.'-'.sha1(sprintf('%.6F:%.6F:%.3F',$lat,$lon,$radius)).'.json';
            cache_write_atomic($path,['lat'=>$lat,'lon'=>$lon,'radius'=>$radius,'storedAt'=>time(),'rows'=>$rows]);
        }
        return [geographic_radius_filter($rows,$lat,$lon,$radius),$status==='stale'?'stale':($status==='fresh'?'hit':'miss')];
    } catch (Throwable $e) {
        if ($record) return [geographic_radius_filter($record['rows'],$lat,$lon,$radius),'stale'];
        throw $e;
    }
}
