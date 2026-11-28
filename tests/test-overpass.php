<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__.'/../api/lib/overpass-pool.php';
$root = sys_get_temp_dir().'/thom-test-'.bin2hex(random_bytes(6));
$now = 1800000000; $calls=[]; $mode='initial';
$ok = static fn(array $data,int $ms=20): array => ['status'=>200,'data'=>$data,'ms'=>$ms,'bytes'=>100];
$probe = ['elements'=>[['type'=>'count','tags'=>['total'=>'1']]]];
$full = ['elements'=>[['type'=>'relation','id'=>123]]];
$transport = function(array $urls,string $query,int $timeout,bool $isProbe) use (&$calls,&$mode,$ok,$probe,$full): array {
    $calls[] = ['ids'=>array_keys($urls),'probe'=>$isProbe,'query'=>$query];
    $r=[];
    foreach ($urls as $id=>$url) {
        if ($mode==='down') $r[$id]=['status'=>502,'data'=>null,'ms'=>1];
        elseif ($mode==='rate') $r[$id]=['status'=>429,'data'=>null,'retryAfter'=>900,'ms'=>2];
        elseif ($mode==='badquery' && !$isProbe) $r[$id]=['status'=>400,'data'=>null];
        elseif ($mode==='partial' && !$isProbe) $r[$id]=$ok(['elements'=>[], 'remark'=>'runtime error']);
        elseif ($mode==='initial' && $id==='private-coffee' && !$isProbe) $r[$id]=['status'=>502,'data'=>null];
        elseif ($mode==='initial' && $id==='fosssgis' && $isProbe) $r[$id]=['status'=>200,'data'=>['elements'=>[]]];
        else $r[$id]=$ok($isProbe ? $probe : $full);
    }
    return $r;
};
$check=function(bool $pass,string $name):void { if(!$pass) throw new RuntimeException('FAIL '.$name); echo 'OK '.$name.PHP_EOL; };
$pool = new ThomOverpassPool($root.'/main','ThomLive test', $transport, function() use (&$now){return $now;});
try {
    $r=$pool->query('query1');
    $check($r['provider']==='vk-maps' && $r['cache']==='live','fallback after failed full query');
    $check(count($calls)===3 && $calls[0]['probe'] && count($calls[0]['ids'])===3 && !$calls[1]['probe'] && count($calls[1]['ids'])===1,'parallel probe batch + one full query at a time');
    $check(!str_contains($calls[0]['query'],'query1'),'no location or user query in probe');
    $n=count($calls); $r=$pool->query('query1'); $check($r['cache']==='fresh' && count($calls)===$n,'fresh 30-day cache without network');
    $r=$pool->query('query2'); $check(count($calls)===$n+1 && $r['provider']==='vk-maps','reuse health state and exclude failing servers');
    $check($pool->diagnostics()['private-coffee']['blockedUntil']>$now && $pool->diagnostics()['fosssgis']['blockedUntil']>$now,'circuit breaker for HTTP 502 and malformed probe');
    $mode='down'; $now+=31*86400; $r=$pool->query('query1'); $check($r['cache']==='stale','stale cache on provider outage');
    $n=count($calls); $r=$pool->query('query1'); $check(count($calls)===$n,'no repeated probes during cooldown');
    $now+=151*86400;
    try{$pool->query('query1'); $check(false,'expired');}catch(RuntimeException $e){$check(str_contains($e->getMessage(),'non disponibile'),'180-day expiry');}
    $check($pool->cacheDiagnostics()['fresh']===1 && $pool->cacheDiagnostics()['stale']===2,'cache diagnostics');
    $mode='good';$calls=[];$p2=new ThomOverpassPool($root.'/region','ThomLive test',$transport,function() use (&$now){return $now;});
    $p2->query('regional','eu'); $check(count($calls[0]['ids'])===4 && in_array('dresel-eu',$calls[0]['ids'],true),'regional probe only when explicitly verified');
    $mode='badquery';$calls=[];
    try{$p2->query('bad');$check(false,'HTTP 400');}catch(RuntimeException $e){$check(str_contains($e->getMessage(),'HTTP 400') && count($calls)===1,'malformed query no retry');}
    $mode='rate';$calls=[];$p3=new ThomOverpassPool($root.'/rate','ThomLive test',$transport,function() use (&$now){return $now;});
    try{$p3->query('rate');$check(false,'HTTP 429');}catch(RuntimeException $e){$check($p3->diagnostics()['private-coffee']['blockedUntil'] >= $now+900,'Retry-After honored');}
    $mode='partial';$calls=[];$p4=new ThomOverpassPool($root.'/partial','ThomLive test',$transport,function() use (&$now){return $now;});
    try{$p4->query('partial');$check(false,'partial response');}catch(RuntimeException $e){$check(count(glob($root.'/partial/q-*.json'))===0,'partial JSON never cached');}
    $check(ThomOverpassPool::valid(['elements'=>[]]),'valid empty result accepted');
} finally {
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($root);
}
