import { escapeHtml, finiteNumberOrNull } from './utils.js?v=80';

export function createExceptionalLocalitiesController({
  container,
  t,
  primaryRanking,
  getMode,
  getRadius,
  getRenderedFromStorage,
  closeTimelines,
  wireTimelineButtons,
  fetchJson,
  isValidCoordinate,
  formatElevation,
  formatDistanceKm,
  formatTemperatureC,
  formatWindSpeed,
  weatherIconForCode,
  weatherDescription,
  comfortClass,
  localityTimelineKey,
  scoreExplainerHtml,
  navigationButtonHtml,
  defaultRadiusKm = 70,
  minimumScoreDelta = 10,
}) {
  let activeRequest = null;
  let activeRequestKey = null;
  const responseCache = new Map();


  function hide() {
    if (activeRequest) activeRequest.abort();
    activeRequest = null;
    activeRequestKey = null;
    if (!container) return;
    closeTimelines(container);
    container.hidden = true;
    container.innerHTML = '';
  }

  function bestMunicipality(payload) {
    const mode = getMode();
    const candidates = primaryRanking(payload)
      .map((place) => ({
        place,
        score: mode === 'best-24h'
          ? Number(place?.best24hScore ?? place?.best24h?.score)
          : Number(place?.comfortScore ?? place?.heatResilienceScore),
      }))
      .filter((row) => Number.isFinite(row.score));
    if (!candidates.length) return null;
    candidates.sort((a, b) => (b.score - a.score)
      || (Number(a.place?.distanceKm ?? Infinity) - Number(b.place?.distanceKm ?? Infinity)));
    return candidates[0];
  }

  function cacheKey(payload, baseline) {
    const center = payload?.center || {};
    return [
      Number(center.lat).toFixed(4),
      Number(center.lon).toFixed(4),
      Number(payload?.radiusKm || getRadius() || defaultRadiusKm).toFixed(1),
      getMode(),
      Math.round(Number(baseline?.score)),
      String(payload?.meta?.generatedAt || ''),
    ].join(':');
  }

  function parentLabel(locality) {
    const parent = String(locality?.parentName || '').trim();
    if (!parent) return '';
    return locality?.parentSource === 'osm_tag'
      ? t('exceptionalLocalities.parentMunicipality', { name: parent }, `Comune di ${parent}`)
      : t('exceptionalLocalities.parentNearby', { name: parent }, `Vicino a ${parent}`);
  }

  function render(payload) {
    if (!container) return;
    const rows = Array.isArray(payload?.localities) ? payload.localities : [];
    if (!rows.length) {
      container.hidden = true;
      container.innerHTML = '';
      return;
    }

    closeTimelines(container);
    const mode = payload?.meta?.mode || getMode() || 'all';
    const baselineName = payload?.meta?.baselineName || t('exceptionalLocalities.bestMunicipalityFallback', {}, 'miglior comune');
    const baselineScore = Number(payload?.meta?.baselineScore);
    const minimumDelta = Number(payload?.meta?.minimumDelta || minimumScoreDelta);
    const freshness = payload?.meta?.dataFreshness === 'stale'
      ? ` · ${t('summary.staleSuffix', {}, 'cache scaduta')}`
      : '';

    container.hidden = false;
    container.innerHTML = `
      <div class="exceptional-localities-head">
        <div>
          <p class="eyebrow">${escapeHtml(t('exceptionalLocalities.eyebrow', {}, 'Scoperte eccezionali'))}</p>
          <h3>${escapeHtml(t('exceptionalLocalities.title', {}, 'Frazioni che superano il miglior comune'))}</h3>
        </div>
        <span class="exceptional-threshold">${escapeHtml(t('exceptionalLocalities.thresholdBadge', { delta: Math.round(minimumDelta) }, `Almeno +${Math.round(minimumDelta)}`))}</span>
      </div>
      <p class="exceptional-localities-note">${escapeHtml(t('exceptionalLocalities.note', {
        delta: Math.round(minimumDelta),
        name: baselineName,
        score: Number.isFinite(baselineScore) ? Math.round(baselineScore) : '—',
      }, `Queste località hanno un Indice ThomLive di almeno ${Math.round(minimumDelta)} punti superiore a ${baselineName}, miglior comune della ricerca con score ${Number.isFinite(baselineScore) ? Math.round(baselineScore) : '—'}.`))}${escapeHtml(freshness)}</p>
      <div class="exceptional-locality-list">
        ${rows.map((locality, index) => renderCard(locality, index, mode)).join('')}
      </div>
      <p class="exceptional-localities-footnote">${escapeHtml(t('exceptionalLocalities.footnote', {}, 'Le frazioni sono confrontate con il miglior centro comunale della stessa ricerca. Il comune indicato deriva dai tag OpenStreetMap quando disponibili; altrimenti viene mostrato il comune valutato più vicino.'))}</p>
    `;
    wireTimelineButtons(container);
  }

  function renderCard(locality, index, mode) {
    const score = mode === 'best-24h'
      ? finiteNumberOrNull(locality.best24hScore)
      : finiteNumberOrNull(locality.comfortScore ?? locality.heatResilienceScore);
    const delta = finiteNumberOrNull(locality.scoreDeltaOverBestMunicipality);
    const thom = finiteNumberOrNull(locality.thom);
    const temp = finiteNumberOrNull(locality.tempC);
    const apparent = finiteNumberOrNull(locality.apparentTempC);
    const elevation = finiteNumberOrNull(locality.elevation) !== null ? formatElevation(locality.elevation) : '';
    const distanceValue = finiteNumberOrNull(locality.distanceKm);
    const distance = distanceValue !== null ? formatDistanceKm(distanceValue) : '';
    const municipality = parentLabel(locality);
    const scorePeriod = mode === 'best-24h'
      ? t('ranking.best24hBadge', {}, '24h')
      : t('localities.scoreNow', {}, 'Ora');
    const goodHours24h = finiteNumberOrNull(locality.goodHours24h);
    const avgThom24h = finiteNumberOrNull(locality.avgThom24h);
    const forecastParts = mode === 'best-24h'
      ? [
          goodHours24h !== null ? t('localities.goodHours24h', { hours: Math.round(goodHours24h) }, '{hours}h buone') : '',
          avgThom24h !== null ? t('localities.avgThom24h', { thom: avgThom24h.toFixed(1) }, 'Thom medio {thom}') : '',
        ].filter(Boolean)
      : [];
    const timelineKey = `exceptional:${localityTimelineKey(locality)}`;
    const explanationHtml = scoreExplainerHtml(locality, mode, 'locality-score-explainer');
    const locationParts = [
      municipality ? `<span><span aria-hidden="true">🏘️</span> ${escapeHtml(municipality)}</span>` : '',
      distance ? `<span><span aria-hidden="true">📍</span> ${escapeHtml(t('exceptionalLocalities.distanceFromStart', { distance }, '{distance} dalla partenza'))}</span>` : '',
      elevation ? `<span><span aria-hidden="true">⛰️</span> ${escapeHtml(t('localities.elevationFull', { elevation }, 'Quota {elevation}'))}</span>` : '',
    ].filter(Boolean).join('');
    const climateParts = [
      temp !== null ? `<span><span aria-hidden="true">🌡️</span> ${escapeHtml(formatTemperatureC(temp))}</span>` : '',
      apparent !== null ? `<span>${escapeHtml(t('exceptionalLocalities.apparentTemperature', { temperature: formatTemperatureC(apparent) }, '{temperature} percepiti'))}</span>` : '',
      thom !== null ? `<span>Thom ${escapeHtml(thom.toFixed(1))}</span>` : '',
      `<span><span aria-hidden="true">💨</span> ${escapeHtml(formatWindSpeed(locality.windSpeed))}</span>`,
    ].filter(Boolean).join('');

    return `
      <article class="locality-row exceptional-locality-card level-${escapeHtml(comfortClass(score))}">
        <div class="locality-card-head">
          <div class="locality-rank">${escapeHtml(t('ranking.rank', { rank: index + 1 }, `#${index + 1}`))}</div>
          <div class="locality-main"><h4>${escapeHtml(locality.name || '—')}</h4></div>
          <div class="locality-score"><strong>${escapeHtml(Number.isFinite(score) ? String(Math.round(score)) : '—')}</strong><span>${escapeHtml(scorePeriod)}</span></div>
        </div>
        <div class="locality-badges exceptional-locality-badges">
          <span>${escapeHtml(t('exceptionalLocalities.deltaBadge', { delta: delta !== null ? Math.round(delta) : '—' }, `+${delta !== null ? Math.round(delta) : '—'} sul miglior comune`))}</span>
        </div>
        <div class="locality-info">
          ${locationParts ? `<p class="locality-location-line">${locationParts}</p>` : ''}
          <p class="locality-climate-line">${climateParts}</p>
          ${forecastParts.length ? `<p class="locality-forecast-line"><span aria-hidden="true">◷</span> ${escapeHtml(forecastParts.join(' · '))}</p>` : ''}
          <p class="locality-weather-line"><span aria-hidden="true">${escapeHtml(weatherIconForCode(locality.weatherCode))}</span><span>${escapeHtml(weatherDescription(locality))}</span></p>
        </div>
        ${explanationHtml}
        <div class="locality-actions">
          <button class="locality-timeline-btn" type="button" data-timeline-key="${escapeHtml(timelineKey)}" data-timeline-name="${escapeHtml(locality.name || '')}" data-timeline-lat="${escapeHtml(String(locality.lat ?? ''))}" data-timeline-lon="${escapeHtml(String(locality.lon ?? ''))}" aria-expanded="false">${escapeHtml(t('localities.timelineButton', {}, 'Andamento 24h'))}</button>
          ${navigationButtonHtml(locality, 'locality-nav-btn')}
        </div>
        <div class="locality-timeline-panel" hidden></div>
      </article>`;
  }

  async function load(payload) {
    if (!container) return;
    if (getRenderedFromStorage() || !navigator.onLine) {
      hide();
      return;
    }

    const baseline = bestMunicipality(payload);
    const baselineScore = Number(baseline?.score);
    if (!baseline || !Number.isFinite(baselineScore) || baselineScore + minimumScoreDelta > 100) {
      hide();
      return;
    }

    const center = payload?.center || {};
    if (!isValidCoordinate(center.lat, center.lon)) {
      hide();
      return;
    }

    const requestKey = cacheKey(payload, baseline);
    activeRequestKey = requestKey;
    const cached = responseCache.get(requestKey);
    if (cached) {
      render(cached);
      return;
    }

    if (activeRequest) activeRequest.abort();
    const controller = new AbortController();
    activeRequest = controller;
    closeTimelines(container);
    container.hidden = false;
    container.innerHTML = `
      <div class="exceptional-localities-loading">
        <span class="spinner" aria-hidden="true"></span>
        <div><strong>${escapeHtml(t('exceptionalLocalities.loadingTitle', {}, 'Cerco frazioni eccezionali'))}</strong><p>${escapeHtml(t('exceptionalLocalities.loadingText', {}, 'Verifico se alcune località superano nettamente il miglior comune della ricerca.'))}</p></div>
      </div>`;

    const ranking = primaryRanking(payload);
    const requestPayload = {
      lat: Number(center.lat),
      lon: Number(center.lon),
      radiusKm: Number(payload?.radiusKm || getRadius() || defaultRadiusKm),
      mode: getMode(),
      baselineScore,
      baselineName: baseline.place?.name || t('exceptionalLocalities.bestMunicipalityFallback', {}, 'Miglior comune'),
      municipalities: ranking.map((place) => ({
        id: place.id || '',
        name: place.name || '',
        lat: Number(place.lat),
        lon: Number(place.lon),
      })).filter((place) => isValidCoordinate(place.lat, place.lon)),
    };

    try {
      const result = await fetchJson('api/exceptional-localities.php', {
        method: 'POST',
        signal: controller.signal,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: JSON.stringify(requestPayload),
      });
      responseCache.set(requestKey, result);
      if (activeRequestKey === requestKey) render(result);
    } catch (error) {
      if (error.name !== 'AbortError') {
        if (activeRequestKey === requestKey) {
          container.hidden = true;
          container.innerHTML = '';
        }
        console.warn('Ricerca frazioni eccezionali non disponibile', error);
      }
    } finally {
      if (activeRequest === controller) activeRequest = null;
    }
  }

  return { hide, load, clearCache: () => responseCache.clear() };
}
