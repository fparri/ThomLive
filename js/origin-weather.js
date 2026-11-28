import { escapeHtml } from './utils.js?v=80';
export function createOriginWeather({ fetchJson, t, renderScoreBadge, updateScoreExplainer, formatUpdatedTime, formatTemperatureC }) {
  const metrics = document.getElementById('originWeatherMetrics');
  const explanation = document.getElementById('originScoreExplainer');
  let locationKey = '', current = null, pending = null;
  const key = place => `${Number(place?.lat).toFixed(5)}:${Number(place?.lon).toFixed(5)}`;
  function render(place, detail, status = 'ready') {
    if (!metrics) return;
    const data = detail?.current;
    if (!data) {
      metrics.textContent = status === 'loading' ? t('resilience.originLoading') : t('resilience.originUnavailable');
      updateScoreExplainer(explanation, null, 'all');
      return;
    }
    const label = t('summary.bestScoreLabel', {}, 'Indice ThomLive');
    metrics.innerHTML = `<div class="origin-weather-grid"><div class="origin-weather-score">${renderScoreBadge(data, label)}</div><div class="origin-weather-values"><strong>${escapeHtml(formatTemperatureC(data.tempC))}</strong><span>${escapeHtml(t('resilience.apparent', {temp:formatTemperatureC(data.apparentTempC)}))}</span><span>Thom ${escapeHtml(String(data.thom))}</span></div></div><p class="origin-weather-updated">${escapeHtml(t('resilience.originUpdated',{time:formatUpdatedTime(detail.generatedAt)}))}${detail.cache==='stale'||detail.cache==='offline' ? ' · '+escapeHtml(t('summary.staleSuffix', {}, 'cache scaduta')) : ''}</p>`;
    updateScoreExplainer(explanation, data, 'all');
  }
  async function load(place, signal) {
    const k=key(place);
    locationKey=k; current=null;
    render(place,null,'loading');
    const q=new URLSearchParams({lat:String(place.lat),lon:String(place.lon),name:place.name||place.label||'',hours:'24'});
    const request=fetchJson(`api/place-detail.php?${q}`,{signal}); pending=request;
    try {
      const detail=await request;
      if (signal.aborted || locationKey!==k || pending!==request) return null;
      current=detail; render(place,detail); return detail;
    } catch(error) {
      if (!signal.aborted && locationKey===k && pending===request) render(place,current,'error');
      return null;
    } finally { if(pending===request) pending=null; }
  }
  function restore(place,detail) {
    locationKey=key(place); current=detail||null;
    render(place,current);
  }
  return { load, restore, get:place=>key(place)===locationKey?current:null, rerender:place=>{if(key(place)===locationKey) render(place,current,pending?'loading':'error');} };
}
