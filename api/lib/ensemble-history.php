<?php
declare(strict_types=1);

/** Record per-hour fingerprints and threshold flags, not the temperatures/humidity themselves. */
function ensemble_history_evidence(array $decoded, float $threshold, int $skipHours): array {
    $hourly=$decoded['hourly']??[];
    $times=$hourly['time']??[];
    $members=relief_return_member_series($hourly);
    $hours=[];
    foreach ($times as $i=>$time) {
        if ($i<$skipHours || !is_string($time) || $time==='') continue;
        $flags=[]; $values=[];
        foreach ($members as $id=>$series) {
            $t=$series['temperature'][$i]??null; $h=$series['humidity'][$i]??null;
            $valid=is_numeric($t)&&is_numeric($h);
            $flags[$id]=$valid?(thom_index((float)$t,(float)$h)<$threshold?'1':'0'):'?';
            $values[$id]=$valid?[(float)$t,(float)$h]:null;
        }
        $hours[$time]=['hash'=>hash('sha256',json_encode($values,JSON_PRESERVE_ZERO_FRACTION)), 'flags'=>implode('',$flags)];
    }
    return ['members'=>array_keys($members),'hours'=>$hours,'timezone'=>$decoded['timezone']??null];
}
function ensemble_history_common(array $a,array $b): array {
    if (($a['members']??null)!==($b['members']??null) || ($a['timezone']??null)!==($b['timezone']??null) || empty($a['members'])) return [];
    $keys=array_keys(array_intersect_key($a['hours']??[],$b['hours']??[])); sort($keys,SORT_STRING);
    return $keys;
}
function ensemble_history_distinct(array $a,array $b): bool {
    $keys=ensemble_history_common($a,$b);
    if (count($keys)<24) return false;
    foreach ($keys as $time) if ($a['hours'][$time]['hash']!==$b['hours'][$time]['hash']) return true;
    return false;
}
function ensemble_history_metrics(array $evidence,array $times,array $memberIndexes,int $minimumHours,int $clusterHours): array {
    $windows=[]; $total=count($memberIndexes);
    foreach ($memberIndexes as $index) {
        $run=[];
        foreach ($times as $time) {
            if (($evidence['hours'][$time]['flags'][$index]??'?')==='1') {
                if ($run && strtotime($time)-strtotime(end($run))!==3600) $run=[];
                $run[]=$time;
                if (count($run)>=$minimumHours) { $windows[]=['start'=>$run[0],'end'=>gmdate('Y-m-d\TH:i',strtotime($time)+3600),'durationHours'=>count($run)]; break; }
            } else $run=[];
        }
    }
    return relief_return_snapshot(['totalMembers'=>$total,'membersWithReturn'=>count($windows),'supportPercent'=>$total?(int)round(count($windows)*100/$total):0,
        'temporalConsensus'=>relief_return_temporal_consensus($windows,$total,$clusterHours),'startSpreadHours'=>relief_return_start_spread_hours($windows)],'');
}
function ensemble_history_comparable(array $a,array $b,int $minimumHours,int $clusterHours): ?array {
    $ea=$a['evidence']??[]; $eb=$b['evidence']??[];
    $times=ensemble_history_common($ea,$eb);
    if(count($times)<24) return null;
    $indices=[];
    foreach($ea['members'] as $i=>$id) {
        // Same denominator and complete data in both forecasts over the comparison interval.
        foreach($times as $time) if(!in_array($ea['hours'][$time]['flags'][$i]??'?', ['0','1'],true)||!in_array($eb['hours'][$time]['flags'][$i]??'?', ['0','1'],true)) continue 2;
        $indices[]=$i;
    }
    if(!$indices || count($indices)<ceil(count($ea['members'])*0.75)) return null;
    $ma=ensemble_history_metrics($ea,$times,$indices,$minimumHours,$clusterHours);
    $mb=ensemble_history_metrics($eb,$times,$indices,$minimumHours,$clusterHours);
    $ma['generatedAt']=$a['generatedAt']; $mb['generatedAt']=$b['generatedAt'];
    return ['previous'=>$ma,'current'=>$mb,'hours'=>count($times)];
}
function ensemble_history_public_trend(array $history,int $minimumHours,int $clusterHours): array {
    if(count($history)<2) { $clean=array_map(static function($s){unset($s['evidence']);return $s;},$history); return relief_return_history_trend($clean); }
    $pair=ensemble_history_comparable($history[count($history)-2],$history[count($history)-1],$minimumHours,$clusterHours);
    if(!$pair) return ['previousAvailable'=>false,'direction'=>'first','reason'=>'not_comparable','observationsStored'=>count($history),'consecutiveSignalUpdates'=>0,'consecutiveSimilarWindowUpdates'=>0];
    $trend=relief_return_history_trend([$pair['previous'],$pair['current']]);
    $trend['observationsStored']=count($history); $trend['comparisonHours']=$pair['hours'];
    // Persistence claims require a common interval across every observation, not just adjacent pairs.
    $trend['consecutiveSignalUpdates']=0; $trend['consecutiveSimilarWindowUpdates']=0;
    $latest=$history[count($history)-1];
    $common=$latest['evidence']['hours']??[]; $eligible=true;
    foreach($history as $snap) { if (($snap['evidence']['members']??null)!==($latest['evidence']['members']??null)||($snap['evidence']['timezone']??null)!==($latest['evidence']['timezone']??null)) {$eligible=false;break;} $common=array_intersect_key($common,$snap['evidence']['hours']??[]); }
    if($eligible && count($common)>=24) {
        $times=array_keys($common);sort($times,SORT_STRING);$indices=[];
        foreach($latest['evidence']['members'] as $i=>$id){foreach($history as $snap)foreach($times as $time)if(!in_array($snap['evidence']['hours'][$time]['flags'][$i]??'?', ['0','1'],true))continue 3;$indices[]=$i;}
        if($indices && count($indices)>=ceil(count($latest['evidence']['members'])*0.75)) {
            $metrics=array_map(static fn($snap)=>ensemble_history_metrics($snap['evidence'],$times,$indices,$minimumHours,$clusterHours),$history);
            $trend['consecutiveSignalUpdates']=relief_return_signal_streak($metrics);
            $trend['consecutiveSimilarWindowUpdates']=relief_return_similar_window_streak($metrics);
        }
    }
    return $trend;
}
