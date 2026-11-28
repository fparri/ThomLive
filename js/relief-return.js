import { escapeHtml, finiteNumberOrNull } from './utils.js?v=80';

function parseForecastWallTime(value) {
  const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/);
  if (!match) return null;
  return new Date(Date.UTC(
    Number(match[1]),
    Number(match[2]) - 1,
    Number(match[3]),
    Number(match[4]),
    Number(match[5]),
  ));
}

function clampPercent(value) {
  return Math.max(0, Math.min(100, Number(value) || 0));
}

function signedNumber(value) {
  const numeric = Number(value) || 0;
  return `${numeric > 0 ? '+' : ''}${numeric}`;
}

export function createReliefReturnController({
  t,
  fetchJson,
  formatLocale,
  threshold = 21,
  minimumConsecutiveHours = 2,
  clientCacheTtlMs = 55 * 60 * 1000,
}) {
  const activeRequests = new Map();
  const responseCache = new Map();

  function eligible(detail) {
    if (!navigator.onLine || ['stale','offline'].includes(detail?.cache)) return false;
    const rows = Array.isArray(detail?.hourly) ? detail.hourly.slice(0, 24) : [];
    const values = rows
      .map((row) => finiteNumberOrNull(row?.thomRaw ?? row?.thom))
      .filter((value) => value !== null);
    return values.length >= 18 && values.every((value) => value >= threshold);
  }

  function cacheKey(place = {}) {
    const lat = finiteNumberOrNull(place.lat);
    const lon = finiteNumberOrNull(place.lon);
    if (lat === null || lon === null) return '';
    return `${lat.toFixed(4)}:${lon.toFixed(4)}`;
  }

  function formatWindow(windowValue) {
    const start = parseForecastWallTime(windowValue?.start);
    const end = parseForecastWallTime(windowValue?.end);
    if (!start) return '—';
    const date = new Intl.DateTimeFormat(formatLocale(), {
      weekday: 'long',
      day: 'numeric',
      month: 'long',
      timeZone: 'UTC',
    }).format(start);
    const startTime = new Intl.DateTimeFormat(formatLocale(), {
      hour: '2-digit',
      minute: '2-digit',
      timeZone: 'UTC',
    }).format(start);
    const endTime = end
      ? new Intl.DateTimeFormat(formatLocale(), {
          hour: '2-digit',
          minute: '2-digit',
          timeZone: 'UTC',
        }).format(end)
      : '';
    return endTime ? `${date}, ${startTime}–${endTime}` : `${date}, ${startTime}`;
  }

  function supportTone(percent) {
    if (percent >= 70) return {
      key: 'strong',
      label: t('reliefReturn.supportStrong', {}, 'Segnale diffuso'),
    };
    if (percent >= 50) return {
      key: 'possible',
      label: t('reliefReturn.supportPossible', {}, 'Ritorno possibile'),
    };
    if (percent >= 25) return {
      key: 'emerging',
      label: t('reliefReturn.supportEmerging', {}, 'Segnale emergente'),
    };
    return {
      key: 'weak',
      label: t('reliefReturn.supportWeak', {}, 'Prima possibilità, segnale debole'),
    };
  }

  function renderTemporalConsensus(ensemble, total) {
    const temporal = ensemble?.temporalConsensus;
    if (!temporal || Number(temporal.members || 0) < 1) return '';
    const members = Number(temporal.members || 0);
    const percent = Number(temporal.percentOfAllMembers || 0);
    const clusterHours = Number(temporal.clusterHours || 12);
    const sharedWindow = temporal.medianWindow || ensemble.medianWindow;
    return `
      <div class="relief-return-timing">
        <div class="relief-return-timing-head">
          <strong>${escapeHtml(t('reliefReturn.timingTitle', {}, 'Accordo sulla finestra temporale'))}</strong>
          <span>${escapeHtml(t('reliefReturn.timingCount', { members, total, percent }, `${members} su ${total} (${percent}%)`))}</span>
        </div>
        <div class="relief-return-meter relief-return-meter-secondary" role="img" aria-label="${escapeHtml(t('reliefReturn.timingMeterAria', { percent }, `Accordo sulla finestra temporale: ${percent}%`))}">
          <span style="width:${clampPercent(percent)}%"></span>
        </div>
        <p>${escapeHtml(t('reliefReturn.timingExplanation', {
          members,
          total,
          hours: clusterHours,
        }, `${members} membri collocano l’inizio del ritorno nella stessa finestra mobile di ${clusterHours} ore.`))}</p>
        ${sharedWindow ? `<p class="relief-return-window"><strong>${escapeHtml(t('reliefReturn.sharedWindowLabel', {}, 'Finestra più condivisa'))}</strong><span>${escapeHtml(formatWindow(sharedWindow))}</span></p>` : ''}
      </div>`;
  }

  function renderTrend(trend) {
    if (!trend || !trend.previousAvailable) {
      const observations = Number(trend?.observationsStored || 1);
      return `
        <div class="relief-return-trend relief-return-trend-first">
          <div class="relief-return-trend-head">
            <strong>${escapeHtml(t('reliefReturn.trendFirstTitle', {}, 'Primo aggiornamento disponibile'))}</strong>
            <span>${escapeHtml(t('reliefReturn.trendFirstBadge', {}, 'Storico in avvio'))}</span>
          </div>
          <p>${escapeHtml(t('reliefReturn.trendFirstText', {}, 'Servirà almeno un nuovo aggiornamento del modello per capire se il segnale si consolida o si indebolisce.'))}</p>
          <small>${escapeHtml(t('reliefReturn.trendObservations', { count: observations }, `${observations} aggiornamento salvato per questa località.`))}</small>
        </div>`;
    }

    const direction = ['consolidating', 'weakening', 'stable'].includes(trend.direction)
      ? trend.direction
      : 'stable';
    const current = trend.current || {};
    const previous = trend.previous || {};
    const currentSupport = Number(current.supportPercent || 0);
    const previousSupport = Number(previous.supportPercent || 0);
    const supportDelta = Number(trend.supportDeltaPoints || 0);
    const currentTiming = Number(current.temporalConsensusPercent || 0);
    const previousTiming = Number(previous.temporalConsensusPercent || 0);
    const timingDelta = Number(trend.temporalConsensusDeltaPoints || 0);
    const observations = Number(trend.observationsStored || 2);
    const signalStreak = Number(trend.consecutiveSignalUpdates || 0);
    const windowStreak = Number(trend.consecutiveSimilarWindowUpdates || 0);

    const titles = {
      consolidating: t('reliefReturn.trendConsolidatingTitle', {}, 'Segnale in consolidamento'),
      weakening: t('reliefReturn.trendWeakeningTitle', {}, 'Segnale in indebolimento'),
      stable: t('reliefReturn.trendStableTitle', {}, 'Segnale sostanzialmente stabile'),
    };
    const badges = {
      consolidating: t('reliefReturn.trendConsolidatingBadge', {}, 'Più consistente'),
      weakening: t('reliefReturn.trendWeakeningBadge', {}, 'Meno consistente'),
      stable: t('reliefReturn.trendStableBadge', {}, 'Stabile'),
    };
    const textKeys = {
      consolidating: 'reliefReturn.trendConsolidatingText',
      weakening: 'reliefReturn.trendWeakeningText',
      stable: 'reliefReturn.trendStableText',
    };
    const fallbacks = {
      consolidating: `Rispetto all’aggiornamento precedente, il consenso sul ritorno è ${previousSupport}%→${currentSupport}% e l’accordo sull’orario ${previousTiming}%→${currentTiming}%.`,
      weakening: `Rispetto all’aggiornamento precedente, il consenso sul ritorno è ${previousSupport}%→${currentSupport}% e l’accordo sull’orario ${previousTiming}%→${currentTiming}%.`,
      stable: `I due indicatori restano vicini al precedente aggiornamento: ritorno ${previousSupport}%→${currentSupport}%, orario ${previousTiming}%→${currentTiming}%.`,
    };

    const persistence = windowStreak >= 2
      ? `<p class="relief-return-persistence">${escapeHtml(t('reliefReturn.windowPersistence', { count: windowStreak }, `Una finestra temporale simile compare da ${windowStreak} aggiornamenti consecutivi.`))}</p>`
      : (signalStreak >= 2
        ? `<p class="relief-return-persistence">${escapeHtml(t('reliefReturn.signalPersistence', { count: signalStreak }, `Il segnale di ritorno è presente da ${signalStreak} aggiornamenti consecutivi.`))}</p>`
        : '');

    return `
      <div class="relief-return-trend relief-return-trend-${escapeHtml(direction)}">
        <div class="relief-return-trend-head">
          <strong>${escapeHtml(titles[direction])}</strong>
          <span>${escapeHtml(badges[direction])}</span>
        </div>
        <p>${escapeHtml(t(textKeys[direction], {
          previous: previousSupport,
          current: currentSupport,
          timingPrevious: previousTiming,
          timingCurrent: currentTiming,
        }, fallbacks[direction]))}</p>
        <div class="relief-return-trend-metrics">
          <span>${escapeHtml(t('reliefReturn.supportChange', {
            delta: signedNumber(supportDelta),
            previous: previousSupport,
            current: currentSupport,
          }, `Consenso sul ritorno ${signedNumber(supportDelta)} punti`))}</span>
          <span>${escapeHtml(t('reliefReturn.timingChange', {
            delta: signedNumber(timingDelta),
            previous: previousTiming,
            current: currentTiming,
          }, `Accordo sull’orario ${signedNumber(timingDelta)} punti`))}</span>
        </div>
        ${persistence}
        ${trend.comparisonHours ? `<small>${escapeHtml(t('resilience.commonForecastHours'))} (${escapeHtml(String(trend.comparisonHours))}h)</small>` : ''}
        ${trend.lastDistinctAt ? `<small>${escapeHtml(t('resilience.lastDistinct',{time:new Date(trend.lastDistinctAt).toLocaleString(formatLocale())}))}</small>` : ''}
        <small>${escapeHtml(t('reliefReturn.trendObservationsPlural', { count: observations }, `${observations} aggiornamenti conservati per questa località.`))}</small>
      </div>`;
  }

  function render(target, payload) {
    const ensemble = payload?.ensemble || {};
    const total = Number(ensemble.totalMembers || 0);
    const returning = Number(ensemble.membersWithReturn || 0);
    const percent = Number(ensemble.supportPercent || 0);
    const hours = Number(ensemble.minimumConsecutiveHours || minimumConsecutiveHours);
    const forecastHours = Number(ensemble.forecastHours || 0);
    const horizonDays = Math.max(1, Math.floor(forecastHours / 24));
    const tone = supportTone(percent);
    const stale = payload?.cache === 'stale';
    const model = ensemble.modelLabel || ensemble.model || 'Open-Meteo Ensemble';

    const resultHtml = returning > 0
      ? `
        <div class="relief-return-result">
          <div class="relief-return-support relief-return-support-${escapeHtml(tone.key)}">
            <strong>${escapeHtml(t('reliefReturn.memberCount', {
              returning,
              total,
              percent,
            }, `${returning} membri su ${total} (${percent}%)`))}</strong>
            <span>${escapeHtml(tone.label)}</span>
          </div>
          <div class="relief-return-meter" role="img" aria-label="${escapeHtml(t('reliefReturn.meterAria', { percent }, `Quota dei membri ensemble: ${percent}%`))}">
            <span style="width:${clampPercent(percent)}%"></span>
          </div>
          <p>${escapeHtml(t('reliefReturn.memberExplanation', {
            returning,
            total,
            hours,
            threshold,
            days: horizonDays,
          }, `${returning} membri previsionali su ${total} vedono almeno ${hours} ore consecutive con Thom sotto ${threshold} entro ${horizonDays} giorni.`))}</p>
          ${renderTemporalConsensus(ensemble, total)}
          ${ensemble.earliestWindow ? `<p class="relief-return-window relief-return-window-secondary"><strong>${escapeHtml(t('reliefReturn.earliestWindowLabel', {}, 'Prima possibilità tra i membri'))}</strong><span>${escapeHtml(formatWindow(ensemble.earliestWindow))}</span></p>` : ''}
        </div>`
      : `
        <div class="relief-return-result relief-return-none">
          <strong>${escapeHtml(t('reliefReturn.noneTitle', {}, 'Nessun ritorno sotto soglia nell’ensemble'))}</strong>
          <p>${escapeHtml(t('reliefReturn.noneText', {
            total,
            hours,
            threshold,
            days: horizonDays,
          }, `Nessuno dei ${total} membri disponibili prevede almeno ${hours} ore consecutive con Thom sotto ${threshold} entro ${horizonDays} giorni.`))}</p>
        </div>`;

    target.hidden = false;
    target.innerHTML = `
      <section class="relief-return-card" aria-label="${escapeHtml(t('reliefReturn.aria', {}, 'Previsione del ritorno sotto soglia'))}">
        <div class="relief-return-head">
          <div>
            <p class="eyebrow">${escapeHtml(t('reliefReturn.eyebrow', {}, 'Tendenza ensemble'))}</p>
            <h4>${escapeHtml(t('reliefReturn.title', {}, 'Quando torna il sollievo?'))}</h4>
          </div>
          <span class="relief-return-threshold">Thom &lt; ${escapeHtml(String(threshold))}</span>
        </div>
        <p class="relief-return-trigger">${escapeHtml(t('reliefReturn.trigger', {
          threshold,
        }, `Nelle prossime 24 ore non è prevista alcuna ora con Thom inferiore a ${threshold}.`))}</p>
        ${resultHtml}
        ${renderTrend(payload?.trend)}
        <p class="relief-return-source">${escapeHtml(t('reliefReturn.source', { model }, `Fonte: ${model}`))}${stale ? ` · ${escapeHtml(t('summary.staleSuffix', {}, 'cache scaduta'))}` : ''}</p>
        <p class="relief-return-note">${escapeHtml(t('reliefReturn.note', {}, 'La quota dei membri rappresenta la convergenza degli scenari del modello, non una certezza meteorologica o sanitaria.'))}</p>
      </section>`;
  }

  function renderError(target) {
    target.hidden = false;
    target.innerHTML = `<p class="relief-return-error">${escapeHtml(t('reliefReturn.unavailable', {}, 'Tendenza ensemble temporaneamente non disponibile.'))}</p>`;
  }

  function cancel(target) {
    const controller = activeRequests.get(target);
    if (controller) controller.abort();
    activeRequests.delete(target);
  }

  function cancelWithin(root) {
    Array.from(root?.querySelectorAll?.('.relief-return-target') || []).forEach(cancel);
  }

  async function load({ place, detail, target }) {
    if (!target) return;
    cancel(target);
    if (!eligible(detail)) {
      target.hidden = true;
      target.innerHTML = '';
      return;
    }

    const key = cacheKey(place);
    if (!key) {
      target.hidden = true;
      return;
    }
    const cached = responseCache.get(key);
    if (cached && (Date.now() - cached.savedAt) < clientCacheTtlMs) {
      render(target, cached.payload);
      return;
    }
    if (cached) responseCache.delete(key);

    const controller = new AbortController();
    activeRequests.set(target, controller);
    target.hidden = false;
    target.innerHTML = `
      <div class="relief-return-loading">
        <span class="spinner" aria-hidden="true"></span>
        <div><strong>${escapeHtml(t('reliefReturn.loadingTitle', {}, 'Cerco il ritorno sotto soglia'))}</strong><p>${escapeHtml(t('reliefReturn.loadingText', {}, 'Confronto gli scenari dell’ensemble solo per questa località.'))}</p></div>
      </div>`;

    const params = new URLSearchParams({
      lat: String(place.lat),
      lon: String(place.lon),
      name: place.name || place.label || '',
    });

    try {
      const payload = await fetchJson(`api/relief-return.php?${params.toString()}`, {
        signal: controller.signal,
      });
      responseCache.set(key, { payload, savedAt: Date.now() });
      if (activeRequests.get(target) === controller && target.isConnected) {
        render(target, payload);
      }
    } catch (error) {
      if (error.name !== 'AbortError' && target.isConnected) {
        renderError(target);
      }
    } finally {
      if (activeRequests.get(target) === controller) activeRequests.delete(target);
    }
  }

  return {
    eligible,
    load,
    cancel,
    cancelWithin,
    clearCache: () => responseCache.clear(),
  };
}
