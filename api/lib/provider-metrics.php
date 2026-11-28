<?php
declare(strict_types=1);
function provider_metric_id(string $url): ?string {
    return match(parse_url($url,PHP_URL_HOST)) {
        'api.open-meteo.com'=>'open-meteo-forecast', 'ensemble-api.open-meteo.com'=>'open-meteo-ensemble', 'geocoding-api.open-meteo.com'=>'open-meteo-geocoding', default=>null
    };
}
function provider_metrics_read(): array { return cache_decode_path(cache_typed_dir('stats').'/provider-metrics.json')??[]; }
function provider_metric_record(string $url,bool $ok,float $start,?int $status=null): void {
    $id=provider_metric_id($url); if(!$id)return;
    $path=cache_typed_dir('stats').'/provider-metrics.json'; $lock=@fopen($path.'.lock','c'); if(!$lock)return;
    try {if(!flock($lock,LOCK_EX))return;$rows=provider_metrics_read();$v=$rows[$id]??[];
        $ms=(int)round((microtime(true)-$start)*1000);$v['requests']=(int)($v['requests']??0)+1;$v['successes']=(int)($v['successes']??0)+(int)$ok;$v['totalMs']=(int)($v['totalMs']??0)+$ms;$v['lastMs']=$ms;$v['lastAt']=time();$v['lastHttp']=$status;$v['lastError']=$ok?null:($status?'HTTP '.$status:'Transport/JSON error');$rows[$id]=$v;cache_write_atomic($path,$rows);
    }catch(Throwable $ignored){}finally{flock($lock,LOCK_UN);fclose($lock);}
}
