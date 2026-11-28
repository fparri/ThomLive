<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$dir=sys_get_temp_dir().'/thom-e2e-'.bin2hex(random_bytes(6));putenv('THOMLIVE_CACHE_DIR='.$dir);
require __DIR__.'/../api/_bootstrap.php';require __DIR__.'/../api/lib/overpass.php';require __DIR__.'/../api/lib/ranking-weather.php';
function checkE($pass,$msg){if(!$pass)throw new RuntimeException('FAIL '.$msg);echo 'OK '.$msg.PHP_EOL;}
function endpointE(string $endpoint,array $query):array{
 $script='$_SERVER["REQUEST_METHOD"]="GET"; $_GET='.var_export($query,true).';require '.var_export(__DIR__.'/../api/'.$endpoint,true).';';
 $cmd=escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($script);$out=shell_exec($cmd);$decoded=json_decode((string)$out,true);if(!is_array($decoded))throw new RuntimeException('Invalid endpoint response: '.$endpoint.' '.$out);return $decoded;
}
try{
 $states=[];foreach(array_keys(ThomOverpassPool::GLOBAL_ENDPOINTS) as $id)$states[$id]=['blockedUntil'=>time()+3600];$states['dresel-eu']=['blockedUntil'=>time()+3600];cache_write_atomic(cache_typed_dir('overpass').'/providers.json',$states);
 $q=['lat'=>41.89,'lon'=>12.51,'radiusKm'=>70,'name'=>'Roma','label'=>'Roma'];$r=endpointE('ranking.php',$q);checkE($r['ok']===false&&$r['code']==='geography_unavailable','ranking fails cleanly when all mirrors blocked');
 $detail=['ok'=>true,'cache'=>'miss','generatedAt'=>gmdate('c'),'place'=>['name'=>'Roma','lat'=>41.89,'lon'=>12.51],'current'=>['tempC'=>30,'thom'=>26,'comfortScore'=>60],'hourly'=>[['time'=>'2026-11-28T22:00','thom'=>26]]];cache_set('openmeteo-detail-v3:41.89:12.51:h24',$detail);
 $r=endpointE('place-detail.php',$q+['hours'=>24]);checkE($r['ok']===true&&$r['current']['thom']===26&&$r['cache']==='hit','origin endpoint remains available when Overpass unavailable');
 $place=['id'=>'relation:1','name'=>'Roma','lat'=>41.89,'lon'=>12.51,'placeType'=>'municipality','population'=>null,'distanceKm'=>0.0,'coordinateSource'=>'admin_centre'];
 cache_write_atomic(cache_typed_dir('places').'/coverage-municipalities-fixture.json',['lat'=>41.89,'lon'=>12.51,'radius'=>70,'storedAt'=>time(),'rows'=>[$place]]);
 $weather=normalize_openmeteo_current_payload(['current'=>['temperature_2m'=>30,'relative_humidity_2m'=>80,'apparent_temperature'=>34,'weather_code'=>0,'wind_speed_10m'=>5,'cloud_cover'=>20,'time'=>'2026-11-28T22:00']]);cache_set(weather_cache_key(41.89,12.51),$weather);
 $r=endpointE('ranking.php',$q);checkE($r['ok']===true&&count($r['ranking'])===1&&$r['meta']['placesCache']==='hit'&&$r['ranking'][0]['coordinateSource']==='admin_centre','cached geography + weather still generate full ranking during outage');
 $r=endpointE('health.php',[]);checkE($r['ok']===true,'health endpoint');
 $r=endpointE('ranking.php',['lat'=>999,'lon'=>12]);checkE($r['ok']===false,'coordinate validation');
}finally{if(is_dir($dir)){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($dir);}}
