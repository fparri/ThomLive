import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {createOriginWeather} from '../js/origin-weather.js';
const src=fs.readFileSync(new URL('../app.js',import.meta.url),'utf8');
const extract=(name,next)=>src.slice(src.indexOf(name),src.indexOf(next,src.indexOf(name)));
const checks=[];
const mark=(msg)=>{checks.push(msg);console.log('OK '+msg);};
// Test the real loading orchestration with a controlled DOM/API harness.
const calls=[]; let mode='error', origin=null, currentDeferred=null;
const el=()=>({hidden:false,disabled:false,textContent:'',innerHTML:'',classList:{add(){}}});
const els={refreshBtn:el(),summaryCard:el(),summaryMeta:el(),summaryChips:el(),mapSection:el(),rankingSection:el(),usefulAlternatives:el()};
const selected={lat:41.89,lon:12.51,name:'Roma',label:'Roma',source:'geocode',privacySensitive:false};
const context={AbortController,URLSearchParams,state:{selectedLocation:selected,radiusKm:70,rankingAbort:null},els,document:{getElementById:()=>el()},DEFAULT_RADIUS_KM:70,t:k=>k,setupOrigin:(p,o)=>calls.push(['setup',o.reset]),hideExceptionalLocalities:()=>{},setStateCard:()=>{},renderSkeletons:()=>{},getFirstLabelPart:x=>x,readRankingPayload:()=>null,storeRankingPayload:(l,r,p)=>calls.push(['store',p]),renderRanking:p=>calls.push(['ranking',p]),showRankingUnavailable:()=>calls.push(['error']),originWeather:{get:()=>origin,load:()=>{calls.push(['origin']);return new Promise(resolve=>{currentDeferred=()=>{origin={current:{thom:27},hourly:[]};resolve(origin);};});}},fetchJson:async url=>{calls.push(['fetch',url]);if(mode==='error')throw new Error('503');return {center:selected,ranking:[{id:'relation:1'}]};}};
const load=vm.runInNewContext('('+extract('async function loadRanking(', 'function readLastPayload()')+')',context);
const first=load();await new Promise(r=>setImmediate(r));
assert.equal(calls[1][0],'origin');assert.ok(calls.find(c=>c[0]==='error'));assert.equal(els.summaryCard.hidden,false);assert.equal(els.rankingSection.hidden,true);mark('origin starts independently; ranking error is isolated');
currentDeferred();await first;mode='ok';await load({rankingOnly:true});assert.equal(calls.filter(c=>c[0]==='origin').length,1);assert.ok(calls.some(c=>c[0]==='ranking'));assert.ok(calls.some(c=>c[0]==='store'&&c[1].originDetail?.current?.thom===27));mark('ranking-only retry preserves origin and stores matching result');
// Exercise the extracted frontend origin module, including stale response races.
const metrics={textContent:'',innerHTML:''};const explanation={};globalThis.document={getElementById:id=>id==='originWeatherMetrics'?metrics:explanation};
let resolveA,resolveB;const weather=createOriginWeather({fetchJson:url=>new Promise(r=>{if(url.includes('lat=1&'))resolveA=r;else resolveB=r;}),t:k=>k,renderScoreBadge:p=>String(p.comfortScore),updateScoreExplainer:()=>{},formatUpdatedTime:()=> '22:00',formatTemperatureC:x=>`${x} °C`});
const a={lat:1,lon:2},b={lat:3,lon:4};const ca=new AbortController(),cb=new AbortController();const pa=weather.load(a,ca.signal);ca.abort();const pb=weather.load(b,cb.signal);resolveB({current:{tempC:30,thom:26,comfortScore:70},generatedAt:'2026-11-28'});await pb;resolveA({current:{tempC:10,thom:10,comfortScore:100}});await pa;assert.equal(weather.get(a),null);assert.equal(weather.get(b).current.thom,26);assert.ok(metrics.innerHTML.includes('Thom 26'));mark('late origin response cannot overwrite new search');
assert.ok(src.includes('reliefReturnController.load({')&& !extract('async function loadRanking(', 'function readLastPayload()').includes('relief-return.php'));mark('Ensemble remains on detail interaction only');
console.log(`${checks.length} frontend harness checks passed`);
