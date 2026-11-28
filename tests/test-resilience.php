<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$root=sys_get_temp_dir().'/thom-v80-'.bin2hex(random_bytes(6));putenv('THOMLIVE_CACHE_DIR='.$root);
require __DIR__.'/../api/_bootstrap.php';require __DIR__.'/../api/lib/geographic-cache.php';require __DIR__.'/../api/lib/relief-return.php';require __DIR__.'/../api/lib/localities.php';
function check80(bool $pass,string $name):void{if(!$pass)throw new RuntimeException('FAIL '.$name);echo "OK $name\n";}
function fixture80(int $start,int $cool,bool $changed=false):array{
 $hourly=['time'=>[],'temperature_2m'=>[],'relative_humidity_2m'=>[],'temperature_2m_member01'=>[],'relative_humidity_2m_member01'=>[]];
 for($i=0;$i<168;$i++){ $absolute=$start+$i; $hourly['time'][]=gmdate('Y-m-d\TH:i',strtotime('2026-11-25T00:00:00Z')+$absolute*3600); $hourly['temperature_2m'][]=$absolute>=$cool&&$absolute<$cool+8?18:32;$hourly['relative_humidity_2m'][]=80;$hourly['temperature_2m_member01'][]=$changed&&$absolute>=$cool&&$absolute<$cool+8?18:32;$hourly['relative_humidity_2m_member01'][]=80;}
 return ['hourly'=>$hourly,'timezone'=>'UTC'];
}
try {
 $lat=41.89;$lon=12.51;$near=['id'=>'node:1','lat'=>41.9,'lon'=>12.52,'distanceKm'=>1.2];$far=['id'=>'node:2','lat'=>42.3,'lon'=>12.51,'distanceKm'=>45];$calls=0;
 $loader=function()use(&$calls,$near,$far){$calls++;$GLOBALS['thom_overpass_last']='live';return [$near,$far];};
 [$rows,$status]=geographic_radius_load('test',$lat,$lon,70,$loader);check80(count($rows)===2&&$status==='miss','live geographic coverage cache');
 [$rows,$status]=geographic_radius_load('test',41.90,12.51,20,$loader);check80(count($rows)===1&&$status==='hit'&&$calls===1,'contained nearby search recalculates distance');
 $record=geographic_covering_record('test',$lat,$lon,70);check80($record!==null&&geographic_covering_record('test',43,12.5,70)===null,'no reuse outside coverage');
 $file=glob(cache_typed_dir('places').'/coverage-test-*.json')[0];$record['storedAt']=time()-31*86400;cache_write_atomic($file,$record);
 [$rows,$status]=geographic_radius_load('test',$lat,$lon,20,static function(){throw new RuntimeException('all down');});check80($status==='stale'&&count($rows)===1,'stale area survives all-provider failure');
 check80(cache_decode_path($file)['storedAt']===$record['storedAt'],'stale cache age unchanged');
 $record['storedAt']=time()-181*86400;cache_write_atomic($file,$record);try{geographic_radius_load('test',$lat,$lon,20,static function(){throw new RuntimeException('down');});check80(false,'expiry');}catch(RuntimeException $e){check80($e->getMessage()==='down','expired coverage refused');}
 check80(overpass_region(41.89,12.51,70)==='eu'&&overpass_region(0,179.9,70)===null,'regional eligibility and worldwide fallback');
 $a=fixture80(0,55);$same=fixture80(12,55);$b=fixture80(12,55,true);$e1=ensemble_history_evidence($a,21,24);$eSame=ensemble_history_evidence($same,21,24);$e2=ensemble_history_evidence($b,21,24);
 check80(!ensemble_history_distinct($e1,$eSame),'rolling identical forecast rejected');check80(ensemble_history_distinct($e1,$e2),'distinct overlap recognized');
 $s1=relief_return_snapshot(relief_return_summarize($a),gmdate('c',time()-13*3600))+['evidence'=>$e1];$sSame=relief_return_snapshot(relief_return_summarize($same),gmdate('c'))+['evidence'=>$eSame];$s2=relief_return_snapshot(relief_return_summarize($b),gmdate('c'))+['evidence'=>$e2];
 $history=relief_return_history_update('test',$s1);$history=relief_return_history_update('test',$sSame);check80(count($history)===1,'same weather not stored as new run');
 $history=relief_return_history_update('test',$s2);check80(count($history)===2,'distinct forecast stored after 12h');
 $trend=ensemble_history_public_trend($history,2,12);check80($trend['direction']==='consolidating'&&$trend['supportDeltaPoints']===50&&$trend['comparisonHours']===132,'common horizon and member denominator');
 check80(!isset($trend['current']['evidence']),'internal evidence not exposed');
 $history=relief_return_history_update('test',$s2);check80(count($history)===2,'repeated request does not increase persistence');
 $shifted=fixture80(24,55,true);$e3=ensemble_history_evidence($shifted,21,24);$pair=ensemble_history_comparable($s2,$s2+['x'=>1],2,12);check80($pair['previous']['supportPercent']===$pair['current']['supportPercent'],'identical comparable data produce no trend delta');
 $cacheKey='municipalities-test';cache_set($cacheKey,[$near]);check80(array_is_list(cache_get_stale($cacheKey,100)),'stale list not polluted by metadata');
 check80(EXCEPTIONAL_LOCALITY_MAX_RESULTS===3&&EXCEPTIONAL_LOCALITY_NEAR_DUPLICATE_KM===1.0,'existing exceptional limits preserved');
}finally{if(is_dir($root)){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($root);}}
