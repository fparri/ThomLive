import { createOriginWeather } from './js/origin-weather.js?v=80';
import {
  debounce,
  escapeHtml,
  escapeParam,
  finiteNumberOrNull,
  formatDistanceKm,
  formatElevation,
  withTimeout,
} from './js/utils.js?v=80';
import { createScoreExplanation } from './js/score-explanation.js?v=80';
import { createExceptionalLocalitiesController } from './js/exceptional-localities.js?v=80';
import { createReliefReturnController } from './js/relief-return.js?v=80';
import { createI18n } from './js/i18n.js?v=80';
import {
  clearRankingCache,
  readMostRecentRankingPayload,
  readRankingPayload,
  safeStorageGet,
  safeStorageRemove,
  safeStorageSet,
  storeRankingPayload,
} from './js/storage.js?v=80';
import {
  activateWaitingWorker,
  setupInstallPrompt as setupPwaInstallPrompt,
  setupServiceWorker as setupPwaServiceWorker,
} from './js/pwa.js?v=80';

const APP_BUILD = '80';
const DEFAULT_RADIUS_KM = 70;
const RADIUS_OPTIONS = [20, 40, 70];
const MIN_SEARCH_QUERY_LENGTH = 3;
const LANGUAGE_KEY = 'thomlive:locale';
const FALLBACK_LOCALE = 'it';
const RELIEF_THRESHOLD = 24;
const COMFORT_THRESHOLD = 21;
const OUTDOOR_GOOD_THOM_THRESHOLD = 23.9;
const HEAT_AVOID_THOM_THRESHOLD = 24;
const OUTDOOR_ALWAYS_GOOD_HOURS = 23;
const RANKING_FILTERS = ['all', 'good-now', 'best-24h'];
const WEBCAM_DETAIL_RADIUS_KM = 25;
const MAX_SEARCH_QUERY_LENGTH = 80;

// To add a new UI language:
// 1) copy locales/it.json to locales/<code>.json and translate values;
// 2) add a record here with the same code, a human label and file path;
// 3) bump the service worker CACHE_NAME so the new file is cached by the PWA.
const SUPPORTED_LOCALES = [
  { code: 'it', label: 'Italiano', file: 'locales/it.json?v=80', format: 'it-IT' },
  { code: 'en', label: 'English', file: 'locales/en.json?v=80', format: 'en-US' },
  { code: 'fr', label: 'Français', file: 'locales/fr.json?v=80', format: 'fr-FR' },
  { code: 'pt', label: 'Português', file: 'locales/pt.json?v=80', format: 'pt-PT' },
  { code: 'de', label: 'Deutsch', file: 'locales/de.json?v=80', format: 'de-DE' },
  { code: 'es', label: 'Español', file: 'locales/es.json?v=80', format: 'es-ES' },
  { code: 'el', label: 'Ελληνικά', file: 'locales/el.json?v=80', format: 'el-GR' },
];

const THOM_LEVELS = {
  none: { color: '#0ea5e9', labelKey: 'levels.none', text: '#075985' },
  low: { color: '#22c55e', labelKey: 'levels.low', text: '#166534' },
  medium: { color: '#f59e0b', labelKey: 'levels.medium', text: '#92400e' },
  high: { color: '#dc2626', labelKey: 'levels.high', text: '#991b1b' },
  extreme: { color: '#111827', labelKey: 'levels.extreme', text: '#111827' },
};

const MAP_MODES = {
  relief: 'reliefToggle',
  heat: 'heatToggle',
  points: 'pointsToggle',
};

const els = {
  connectionPill: document.getElementById('connectionPill'),
  connectionText: document.getElementById('connectionText'),
  languageSelect: document.getElementById('languageSelect'),
  locationInput: document.getElementById('locationInput'),
  clearBtn: document.getElementById('clearBtn'),
  suggestions: document.getElementById('suggestions'),
  refreshBtn: document.getElementById('refreshBtn'),
  geoBtn: document.getElementById('geoBtn'),
  installBtn: document.getElementById('installBtn'),
  shareBtn: document.getElementById('shareBtn'),
  radiusSelect: document.getElementById('radiusSelect'),
  updateBanner: document.getElementById('updateBanner'),
  updateBtn: document.getElementById('updateBtn'),
  updateDismissBtn: document.getElementById('updateDismissBtn'),
  pullIndicator: document.getElementById('pullIndicator'),
  summaryCard: document.getElementById('summaryCard'),
  summaryTitle: document.getElementById('summaryTitle'),
  summaryMeta: document.getElementById('summaryMeta'),
  summaryChips: document.getElementById('summaryChips'),
  summaryDetailBtn: document.getElementById('summaryDetailBtn'),
  summaryDetailPanel: document.getElementById('summaryDetailPanel'),
  topScore: document.getElementById('topScore'),
  topScoreExplainer: document.getElementById('topScoreExplainer'),
  topScoreExplanation: document.getElementById('topScoreExplanation'),
  bestReliefTitle: document.getElementById('bestReliefTitle'),
  bestReliefMeta: document.getElementById('bestReliefMeta'),
  rankingAllBtn: document.getElementById('rankingAllBtn'),
  rankingGoodNowBtn: document.getElementById('rankingGoodNowBtn'),
  rankingAlwaysBtn: document.getElementById('rankingAlwaysBtn'),
  rankingFilterNote: document.getElementById('rankingFilterNote'),
  mapSection: document.getElementById('mapSection'),
  mapTitle: document.getElementById('mapTitle'),
  mapCanvas: document.getElementById('mapCanvas'),
  mapStatus: document.getElementById('mapStatus'),
  reliefToggle: document.getElementById('reliefToggle'),
  heatToggle: document.getElementById('heatToggle'),
  pointsToggle: document.getElementById('pointsToggle'),
  stateCard: document.getElementById('stateCard'),
  rankingSection: document.getElementById('rankingSection'),
  rankingGrid: document.getElementById('rankingGrid'),
  exceptionalLocalities: document.getElementById('exceptionalLocalities'),
  usefulAlternatives: document.getElementById('usefulAlternatives'),
  placeTemplate: document.getElementById('placeCardTemplate'),
};

const state = {
  selectedLocation: null,
  searchAbort: null,
  rankingAbort: null,
  installPrompt: null,
  lastPayload: null,
  lastRenderFromStorage: false,
  centerDetailPlace: null,
  map: null,
  heatLayer: null,
  markerLayer: null,
  reliefLayer: null,
  centerMarker: null,
  mapMarkers: new Map(),
  mapMode: 'relief',
  suggestions: [],
  activeSuggestionIndex: -1,
  rankingFilter: 'all',
  radiusKm: DEFAULT_RADIUS_KM,
  pendingServiceWorker: null,
  detailAbortControllers: new Map(),
  localitiesAbortControllers: new Map(),
  localityTimelineAbortControllers: new Map(),
  localityTimelineCache: new Map(),
  openLocalityTimelineKey: null,
  openLocalitiesPlaceId: null,
  webcamAbortControllers: new Map(),
  pullStartY: 0,
  pullArmed: false,
};

const i18n = createI18n({
  locales: SUPPORTED_LOCALES,
  fallbackLocale: FALLBACK_LOCALE,
  storageKey: LANGUAGE_KEY,
  storageGet: safeStorageGet,
  storageSet: safeStorageSet,
  withTimeout,
});

const t = i18n.t;
const formatLocale = i18n.formatLocale;
const detectInitialLocale = i18n.detectInitialLocale;

function setupLanguageSelector() {
  i18n.setupLanguageSelector(els.languageSelect, async (code) => {
    await setLocale(code, { rerender: true });
  });
}

async function setLocale(code, { rerender = false } = {}) {
  await i18n.setLocale(code, { languageSelect: els.languageSelect });
  updateConnectionState();

  if (rerender && state.lastPayload) {
    renderRanking(state.lastPayload, { fromStorage: state.lastRenderFromStorage });
  }
  if (rerender && state.centerDetailPlace) originWeather.rerender(state.centerDetailPlace);
}

function updateConnectionState() {
  const online = navigator.onLine;
  els.connectionPill.classList.toggle('offline', !online);
  els.connectionText.textContent = online ? t('topbar.online', {}, 'Online') : t('topbar.offline', {}, 'Offline');
}


function createElement(tagName, className, textContent) {
  const element = document.createElement(tagName);
  if (className) element.className = className;
  if (textContent !== undefined) element.textContent = textContent;
  return element;
}

async function fetchJson(url, options = {}) {
  const response = await fetch(url, {
    cache: 'no-store',
    headers: { Accept: 'application/json' },
    ...options,
  });

  let payload;
  try {
    payload = await response.json();
  } catch {
    throw new Error(t('errors.invalidServerResponse', { status: response.status }, `Risposta non valida dal server (${response.status}).`));
  }

  if (!response.ok || payload.ok === false) {
    throw new Error(payload.error || t('errors.server', { status: response.status }, `Errore server (${response.status}).`));
  }

  return payload;
}

function setSuggestions(items = []) {
  state.suggestions = items;
  state.activeSuggestionIndex = -1;
  els.suggestions.innerHTML = '';
  els.locationInput.setAttribute('aria-activedescendant', '');
  els.locationInput.setAttribute('aria-expanded', items.length ? 'true' : 'false');

  if (!items.length) {
    els.suggestions.hidden = true;
    return;
  }

  items.forEach((item, index) => {
    const button = document.createElement('button');
    button.className = 'suggestion-btn';
    button.type = 'button';
    button.id = `suggestion-${index}`;
    button.setAttribute('role', 'option');
    button.setAttribute('aria-selected', 'false');

    const main = document.createElement('span');
    const title = document.createElement('span');
    const meta = document.createElement('span');
    const coords = document.createElement('span');

    title.className = 'suggestion-title';
    meta.className = 'suggestion-meta';
    coords.className = 'suggestion-coords';

    title.textContent = item.name;
    meta.textContent = [item.state, item.country].filter(Boolean).join(', ') || t('search.suggestionFallback', {}, 'Comune');
    coords.textContent = `${Number(item.lat).toFixed(2)}, ${Number(item.lon).toFixed(2)}`;

    main.append(title, meta);
    button.append(main, coords);
    button.addEventListener('click', () => selectLocation(item));
    els.suggestions.append(button);
  });

  els.suggestions.hidden = false;
}

function updateActiveSuggestion(nextIndex) {
  const buttons = [...els.suggestions.querySelectorAll('.suggestion-btn')];
  if (!buttons.length) return;

  const max = buttons.length - 1;
  state.activeSuggestionIndex = Math.max(0, Math.min(max, nextIndex));

  buttons.forEach((button, index) => {
    const active = index === state.activeSuggestionIndex;
    button.classList.toggle('active', active);
    button.setAttribute('aria-selected', active ? 'true' : 'false');
    if (active) {
      els.locationInput.setAttribute('aria-activedescendant', button.id);
      button.scrollIntoView({ block: 'nearest' });
    }
  });
}

function chooseActiveSuggestion() {
  const item = state.suggestions[state.activeSuggestionIndex];
  if (item) selectLocation(item);
}

function handleSearchKeydown(event) {
  if (els.suggestions.hidden || !state.suggestions.length) return;

  if (event.key === 'ArrowDown') {
    event.preventDefault();
    updateActiveSuggestion(state.activeSuggestionIndex + 1);
  } else if (event.key === 'ArrowUp') {
    event.preventDefault();
    updateActiveSuggestion(state.activeSuggestionIndex <= 0 ? state.suggestions.length - 1 : state.activeSuggestionIndex - 1);
  } else if (event.key === 'Enter' && state.activeSuggestionIndex >= 0) {
    event.preventDefault();
    chooseActiveSuggestion();
  } else if (event.key === 'Escape') {
    els.suggestions.hidden = true;
    els.locationInput.setAttribute('aria-expanded', 'false');
    els.locationInput.setAttribute('aria-activedescendant', '');
  }
}

function setStateCard({ title, message, loading = false, icon = '◎' }) {
  els.stateCard.hidden = false;
  els.stateCard.innerHTML = loading
    ? `<div class="spinner" aria-hidden="true"></div><h3></h3><p></p>`
    : `<div class="empty-icon" aria-hidden="true"></div><h3></h3><p></p>`;

  if (!loading) {
    els.stateCard.querySelector('.empty-icon').textContent = icon;
  }
  els.stateCard.querySelector('h3').textContent = title;
  els.stateCard.querySelector('p').textContent = message;
}

async function searchLocations(query) {
  const q = query.trim().slice(0, MAX_SEARCH_QUERY_LENGTH);
  if (q.length < MIN_SEARCH_QUERY_LENGTH) {
    setSuggestions([]);
    return;
  }

  if (state.searchAbort) {
    state.searchAbort.abort();
  }
  state.searchAbort = new AbortController();

  try {
    const payload = await fetchJson(`api/geocode.php?q=${escapeParam(q)}&limit=5`, {
      signal: state.searchAbort.signal,
    });
    setSuggestions(payload.results || []);
  } catch (error) {
    if (error.name !== 'AbortError') {
      setSuggestions([]);
    }
  }
}

function selectLocation(location) {
  if (!isValidPublicCoordinate(location.lat, location.lon)) {
    setStateCard({
      title: t('state.rankingErrorTitle'),
      message: t('errors.invalidCoordinates', {}, 'Coordinate non valide.'),
      icon: '!',
    });
    return;
  }

  state.selectedLocation = {
    name: location.name || location.label || t('places.selectedDefault', {}, 'Comune selezionato'),
    label: location.label || [location.name, location.state, location.country].filter(Boolean).join(', '),
    lat: Number(location.lat),
    lon: Number(location.lon),
    source: location.source || 'geocode',
    privacySensitive: Boolean(location.privacySensitive),
  };

  els.locationInput.value = state.selectedLocation.label;
  els.suggestions.hidden = true;
  els.locationInput.setAttribute('aria-expanded', 'false');
  els.locationInput.setAttribute('aria-activedescendant', '');
  els.refreshBtn.disabled = false;
  els.shareBtn.disabled = false;
  updateShareUrl(state.selectedLocation, { replace: true });
  loadRanking();
}

function humanPlaceType(type) {
  const key = `placeTypes.${type}`;
  return t(key, {}, t('placeTypes.default', {}, 'comune'));
}

function formatWeatherTime(value) {
  if (!value) return '—';
  const date = typeof value === 'number'
    ? new Date(value * 1000)
    : new Date(String(value));

  if (Number.isNaN(date.getTime())) {
    return String(value).replace('T', ' ');
  }

  return new Intl.DateTimeFormat(formatLocale(), {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  }).format(date);
}

function formatUpdatedTime(value) {
  if (!value) return t('summary.updatedNow', {}, 'ora');
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return t('summary.updatedNow', {}, 'ora');
  return new Intl.DateTimeFormat(formatLocale(), { hour: '2-digit', minute: '2-digit' }).format(date);
}

function formatUpdatedDateTime(value) {
  if (!value) return t('summary.updatedNow', {}, 'ora');
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return t('summary.updatedNow', {}, 'ora');
  return new Intl.DateTimeFormat(formatLocale(), { dateStyle: 'short', timeStyle: 'short' }).format(date);
}

function formatHourOnly(value) {
  if (!value) return '—';
  const date = new Date(String(value));
  if (Number.isNaN(date.getTime())) return String(value).replace('T', ' ').slice(-5);
  return new Intl.DateTimeFormat(formatLocale(), { hour: '2-digit', minute: '2-digit' }).format(date);
}

function formatDecimal(value, digits = 1) {
  const number = Number(value);
  if (!Number.isFinite(number)) return '—';
  return new Intl.NumberFormat(formatLocale(), {
    minimumFractionDigits: digits,
    maximumFractionDigits: digits,
  }).format(number);
}

const {
  scoreExplainerHtml,
  updateScoreExplainer,
} = createScoreExplanation({
  t,
  formatDecimal,
  escapeHtml,
  joinClasses,
});

const reliefReturnController = createReliefReturnController({
  t,
  fetchJson,
  formatLocale,
  threshold: COMFORT_THRESHOLD,
  minimumConsecutiveHours: 2,
});

function formatWindow(windowValue) {
  if (!windowValue?.start) return t('windows.unavailable', {}, 'Non disponibile');
  return `${formatHourOnly(windowValue.start)}–${formatHourOnly(windowValue.end || windowValue.start)}`;
}

function parseWeatherDate(value) {
  if (!value) return null;
  if (value instanceof Date) return Number.isNaN(value.getTime()) ? null : value;
  const raw = String(value);
  const local = raw.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/);
  if (local) {
    const [, year, month, day, hour, minute] = local;
    const date = new Date(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute));
    return Number.isNaN(date.getTime()) ? null : date;
  }
  const parsed = new Date(raw);
  return Number.isNaN(parsed.getTime()) ? null : parsed;
}

function goodWindows(place) {
  return Array.isArray(place?.goodWindows) ? place.goodWindows.filter((item) => item?.start) : [];
}

function countGoodHours(place) {
  const explicitHours = Number(place?.goodHours);
  if (Number.isFinite(explicitHours) && explicitHours > 0) return Math.round(explicitHours);
  return goodWindows(place).reduce((total, item) => total + Math.max(0, Number(item.hours) || 0), 0);
}

function hasAllDayGoodWindow(place) {
  return countGoodHours(place) >= OUTDOOR_ALWAYS_GOOD_HOURS;
}

function formatWindowList(windows) {
  return windows.map(formatWindow).join(' · ');
}

function hourFromTime(value) {
  const date = parseWeatherDate(value);
  if (date) return date.getHours();
  const formatted = formatHourOnly(value);
  const hour = Number(String(formatted).slice(0, 2));
  return Number.isFinite(hour) ? hour : null;
}

function isWrappingWindow(windowValue) {
  const start = hourFromTime(windowValue?.start);
  const end = hourFromTime(windowValue?.end);
  return start !== null && end !== null && end <= start;
}

function humanGoodWindowText(windows, hours, text) {
  const only = windows.length === 1 ? windows[0] : null;
  if (!only || isWrappingWindow(only)) {
    return t('windows.cardGood', { hours, windows: text }, `${hours}h buone · ${text}`);
  }

  const start = hourFromTime(only.start);
  const end = hourFromTime(only.end || only.start);
  if (start !== null && end !== null && start >= 5 && start < 12 && end <= 13) {
    return t('windows.cardMorning', { window: text }, `Buono al mattino · ${text}`);
  }
  if (start !== null && start >= 17) {
    return t('windows.cardEvening', { window: text }, `Buono la sera · ${text}`);
  }
  return t('windows.cardGood', { hours, windows: text }, `${hours}h buone · ${text}`);
}

function outdoorWindowSummary(place, fallbackWindow = null) {
  const windows = goodWindows(place);
  const hours = countGoodHours(place);
  const threshold = formatDecimal(OUTDOOR_GOOD_THOM_THRESHOLD);
  const fallback = fallbackWindow?.start
    ? formatWindow(fallbackWindow)
    : (place?.bestWindow?.start ? formatWindow(place.bestWindow) : t('windows.unavailable', {}, 'Non disponibile'));

  if (windows.length && hours >= OUTDOOR_ALWAYS_GOOD_HOURS) {
    return {
      tone: 'always',
      hasGood: true,
      hours,
      title: t('windows.alwaysTitle', {}, 'Sempre buono'),
      text: t('windows.alwaysTitle', {}, 'Sempre buono'),
      meta: t('windows.alwaysMeta', { hours, threshold }, `${hours}h buone · Thom sotto ${threshold}`),
      cardText: t('windows.cardAlways', {}, 'Sempre buono'),
      shortText: t('windows.cardAlways', {}, 'Sempre buono'),
    };
  }

  if (windows.length) {
    const text = formatWindowList(windows);
    const cardText = humanGoodWindowText(windows, hours, text);
    return {
      tone: 'good',
      hasGood: true,
      hours,
      title: text,
      text,
      meta: t('windows.goodMeta', { hours, threshold }, `${hours}h buone · Thom sotto ${threshold}`),
      cardText,
      shortText: cardText,
    };
  }

  const noGoodTitle = t('windows.noGoodShort', {}, 'Nessuna ora buona');
  return {
    tone: 'nogood',
    hasGood: false,
    hours: 0,
    title: noGoodTitle,
    text: fallback,
    meta: t('windows.noGoodMeta', { window: fallback, threshold }, `Fascia meno pesante: ${fallback} · Thom mai sotto ${threshold}`),
    cardText: t('windows.cardNoGood', { window: fallback }, `Nessuna ora buona · meno pesante ${fallback}`),
    shortText: t('windows.tripNoGood', { window: fallback }, `Meno pesante ${fallback}`),
  };
}

function outdoorSummaryText(place, fallbackWindow = null) {
  return outdoorWindowSummary(place, fallbackWindow).meta;
}

function outdoorCardText(place) {
  return outdoorWindowSummary(place, place?.bestWindow).cardText;
}

function outdoorTripText(place) {
  const summary = outdoorWindowSummary(place, place?.bestWindow);
  if (summary.tone === 'always') return summary.cardText;
  if (summary.hasGood) return summary.cardText;
  return summary.shortText;
}

function isGoodNow(place) {
  const firstThom = Number(place?.hourly?.[0]?.thom);
  if (Number.isFinite(firstThom)) return firstThom < OUTDOOR_GOOD_THOM_THRESHOLD;
  const thom = Number(place?.thom);
  return Number.isFinite(thom) && thom < OUTDOOR_GOOD_THOM_THRESHOLD;
}

function best24hScore(place) {
  const explicit = Number(place?.best24hScore ?? place?.best24h?.score);
  if (Number.isFinite(explicit)) return explicit;

  const hourly = Array.isArray(place?.hourly) ? place.hourly : [];
  const rows = hourly.slice(0, 24).filter((row) => Number.isFinite(Number(row?.comfortScore)) && Number.isFinite(Number(row?.thom)));
  if (!rows.length) {
    const fallback = Number(place?.comfortScore ?? place?.heatResilienceScore);
    return Number.isFinite(fallback) ? fallback : 0;
  }

  const avgScore = rows.reduce((sum, row) => sum + Number(row.comfortScore), 0) / rows.length;
  const goodHours = rows.filter((row) => Number(row.thom) < OUTDOOR_GOOD_THOM_THRESHOLD).length;
  const worstScore = rows.reduce((min, row) => Math.min(min, Number(row.comfortScore)), 100);
  return Math.max(0, Math.min(100, Math.round((avgScore * 0.60) + ((goodHours / rows.length) * 25) + (worstScore * 0.15))));
}


function currentComfortScore(place = {}) {
  const value = Number(place.comfortScore ?? place.heatResilienceScore);
  return Number.isFinite(value) ? value : 0;
}

function activeCriterionScore(place = {}, filter = state.rankingFilter) {
  return filter === 'best-24h' ? best24hScore(place) : currentComfortScore(place);
}

function activeCriterionLevel(place = {}, filter = state.rankingFilter) {
  return filter === 'best-24h'
    ? comfortClass(activeCriterionScore(place, filter))
    : levelKey(place.level);
}

function activeCriterionColor(place = {}, filter = state.rankingFilter) {
  const key = activeCriterionLevel(place, filter);
  return THOM_LEVELS[key]?.color || THOM_LEVELS.none.color;
}

function averageThom24h(place = {}) {
  const explicit = Number(place?.avgThom24h ?? place?.best24h?.avgThom);
  if (Number.isFinite(explicit)) return explicit;
  const values = (Array.isArray(place?.hourly) ? place.hourly.slice(0, 24) : [])
    .map((row) => Number(row?.thom))
    .filter(Number.isFinite);
  if (!values.length) {
    const fallback = Number(place?.thom);
    return Number.isFinite(fallback) ? fallback : null;
  }
  return values.reduce((sum, value) => sum + value, 0) / values.length;
}

function activeCriterionName(filter = state.rankingFilter) {
  if (filter === 'best-24h') return t('ranking.filterAlways', {}, 'Migliori 24h');
  if (filter === 'good-now') return t('ranking.filterGoodNow', {}, 'Buoni ora');
  return t('ranking.filterAll', {}, 'Tutti');
}

function best24hRanking(ranking) {
  return [...ranking].sort((a, b) => {
    const scoreDiff = best24hScore(b) - best24hScore(a);
    if (scoreDiff !== 0) return scoreDiff;
    const hoursDiff = countGoodHours(b) - countGoodHours(a);
    if (hoursDiff !== 0) return hoursDiff;
    const comfortDiff = Number(b?.comfortScore ?? b?.heatResilienceScore ?? 0) - Number(a?.comfortScore ?? a?.heatResilienceScore ?? 0);
    if (comfortDiff !== 0) return comfortDiff;
    const thomDiff = Number(a?.thom ?? 99) - Number(b?.thom ?? 99);
    if (thomDiff !== 0) return thomDiff;
    return Number(a?.distanceKm ?? 999) - Number(b?.distanceKm ?? 999);
  });
}

function scoreBandLabel(score) {
  const value = Number(score);
  if (!Number.isFinite(value)) return t('scoreBands.unknown', {}, 'n.d.');
  if (value >= 90) return t('scoreBands.best', {}, 'Migliore scelta');
  if (value >= 75) return t('scoreBands.excellent', {}, 'Ottima scelta');
  if (value >= 60) return t('scoreBands.good', {}, 'Buona alternativa');
  if (value >= 40) return t('scoreBands.fair', {}, 'Così così');
  return t('scoreBands.low', {}, 'Poco consigliato');
}

function comfortLabel(score) {
  const value = Number(score);
  if (!Number.isFinite(value)) return t('comfort.unknown', {}, 'n.d.');
  if (value >= 82) return t('comfort.excellent', {}, 'ottimo');
  if (value >= 68) return t('comfort.good', {}, 'buono');
  if (value >= 52) return t('comfort.fair', {}, 'discreto');
  if (value >= 36) return t('comfort.heavy', {}, 'pesante');
  return t('comfort.critical', {}, 'critico');
}

function comfortClass(score) {
  const value = Number(score);
  if (!Number.isFinite(value)) return 'medium';
  if (value >= 68) return 'none';
  if (value >= 52) return 'low';
  if (value >= 36) return 'medium';
  if (value >= 20) return 'high';
  return 'extreme';
}

function metricValue(value, suffix = '') {
  return value === null || value === undefined || value === '' || Number.isNaN(Number(value))
    ? '—'
    : `${value}${suffix}`;
}

function formatTemperatureC(value) {
  const numeric = Number(value);
  return Number.isFinite(numeric) ? `${Math.round(numeric)}°C` : '—';
}

function formatWindSpeed(value) {
  const numeric = Number(value);
  return Number.isFinite(numeric) ? `${Math.round(numeric)} km/h` : '—';
}

function formatTemperatureCompact(value) {
  const numeric = Number(value);
  return Number.isFinite(numeric) ? `${Math.round(numeric)}°` : '—';
}

function formatWindSpeedCompact(value) {
  const numeric = Number(value);
  return Number.isFinite(numeric) ? String(Math.round(numeric)) : '—';
}

function isNullIsland(lat, lon) {
  return Math.abs(Number(lat)) < 0.00001 && Math.abs(Number(lon)) < 0.00001;
}

function isValidPublicCoordinate(lat, lon) {
  const latNum = Number(lat);
  const lonNum = Number(lon);
  return Number.isFinite(latNum)
    && Number.isFinite(lonNum)
    && latNum >= -90
    && latNum <= 90
    && lonNum >= -180
    && lonNum <= 180
    && !isNullIsland(latNum, lonNum);
}

function isIosDevice() {
  const ua = navigator.userAgent || '';
  return /iPad|iPhone|iPod/i.test(ua)
    || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
}

function isMobileDevice() {
  return isIosDevice() || /Android|webOS|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent || '');
}

function navigationButtonTitle(name) {
  const fallbackName = t('navigation.fallbackName', {}, 'questa località');
  return t('navigation.openFor', { name: name || fallbackName }, 'Apri navigatore per {name}');
}

function joinClasses(...classes) {
  return classes.map((item) => String(item || '').trim()).filter(Boolean).join(' ');
}

function setToggleButton(button, active, openKey, closeKey, openFallback, closeFallback) {
  if (!button) return;
  button.classList.toggle('active', Boolean(active));
  button.setAttribute('aria-pressed', active ? 'true' : 'false');
  button.textContent = active ? t(closeKey, {}, closeFallback) : t(openKey, {}, openFallback);
}

function setNavigationDataset(button, target = {}) {
  if (!button) return;
  const lat = Number(target.lat);
  const lon = Number(target.lon);
  if (!isValidPublicCoordinate(lat, lon)) {
    button.hidden = true;
    return;
  }

  const name = target.name || target.label || '';
  const title = navigationButtonTitle(name);
  button.hidden = false;
  button.textContent = t('navigation.open', {}, 'Vai');
  button.dataset.navLat = lat.toFixed(6);
  button.dataset.navLon = lon.toFixed(6);
  button.dataset.navLabel = name;
  button.setAttribute('title', title);
  button.setAttribute('aria-label', title);
}

function navigationButtonHtml(target = {}, className = '') {
  const lat = Number(target.lat);
  const lon = Number(target.lon);
  if (!isValidPublicCoordinate(lat, lon)) return '';
  const name = target.name || target.label || '';
  const title = navigationButtonTitle(name);
  const classes = joinClasses('nav-btn', className);
  const label = t('navigation.open', {}, 'Vai');
  return `<button class="${escapeHtml(classes)}" type="button" data-nav-lat="${escapeHtml(lat.toFixed(6))}" data-nav-lon="${escapeHtml(lon.toFixed(6))}" data-nav-label="${escapeHtml(name)}" title="${escapeHtml(title)}" aria-label="${escapeHtml(title)}">${escapeHtml(label)}</button>`;
}


function placeMapId(place = {}) {
  const explicit = place.id || place.osmId || place.osm_id || place.osmKey;
  if (explicit) return String(explicit);
  const lat = Number(place.lat);
  const lon = Number(place.lon);
  const coord = (Number.isFinite(lat) && Number.isFinite(lon)) ? `${lat.toFixed(5)},${lon.toFixed(5)}` : 'unknown';
  return `${normalizePlaceName(place.name || place.label || 'place')}@${coord}`;
}

function cssIdentifier(value) {
  const text = String(value || '');
  if (window.CSS && typeof window.CSS.escape === 'function') return window.CSS.escape(text);
  return text.replace(/[^a-zA-Z0-9_-]/g, '\\$&');
}

function mapCardButtonTitle(name = '') {
  const fallbackName = t('navigation.fallbackName', {}, 'questa località');
  return t('map.viewCardFor', { name: name || fallbackName }, `Vedi scheda di ${name || fallbackName}`);
}

function mapCardButtonHtml(place = {}, className = '') {
  const id = placeMapId(place);
  if (!id) return '';
  const name = place.name || place.label || '';
  const title = mapCardButtonTitle(name);
  const classes = joinClasses('map-card-btn', className);
  const label = t('map.viewCard', {}, 'Scheda');
  return `<button class="${escapeHtml(classes)}" type="button" data-scroll-place-id="${escapeHtml(id)}" title="${escapeHtml(title)}" aria-label="${escapeHtml(title)}">${escapeHtml(label)}</button>`;
}

function scrollToPlaceCard(placeId, { highlight = true, scroll = true } = {}) {
  const id = String(placeId || '');
  if (!id) return false;
  const card = document.querySelector(`[data-place-id="${cssIdentifier(id)}"]`);
  if (!card) return false;

  if (scroll) {
    card.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  if (highlight) {
    document.querySelectorAll('.place-card.is-highlighted').forEach((item) => item.classList.remove('is-highlighted'));
    card.classList.add('is-highlighted');
    window.setTimeout(() => card.classList.remove('is-highlighted'), 1900);
  }

  return true;
}

function revealPlaceCard(placeId, options = {}) {
  const id = String(placeId || '');
  if (!id) return false;

  if (scrollToPlaceCard(id, options)) return true;

  // Le Alternative utili possono comparire anche quando il filtro corrente non
  // mostra la card corrispondente, ad esempio in "Buoni ora" vuoto. In quel
  // caso passiamo a "Tutti", renderizziamo la classifica e poi apriamo la scheda.
  if (state.lastPayload && state.rankingFilter !== 'all') {
    state.rankingFilter = 'all';
    renderRankingCards(state.lastPayload);
    updateMap(state.lastPayload);
    window.requestAnimationFrame(() => {
      window.setTimeout(() => scrollToPlaceCard(id, options), 60);
    });
    return true;
  }

  return false;
}

function scrollMapIntoView() {
  if (!els.mapSection) return false;
  els.mapSection.hidden = false;
  els.mapSection.scrollIntoView({ behavior: 'smooth', block: 'center' });
  return true;
}

function findPlaceByMapId(placeId) {
  const id = String(placeId || '');
  if (!id || !state.lastPayload) return null;
  const ranking = primaryRanking(state.lastPayload);
  return ranking.find((place) => placeMapId(place) === id) || null;
}

function fallbackPlaceFromTrigger(trigger) {
  if (!trigger?.dataset) return null;
  const lat = Number(trigger.dataset.mapLat);
  const lon = Number(trigger.dataset.mapLon);
  if (!isValidPublicCoordinate(lat, lon)) return null;
  return {
    lat,
    lon,
    name: trigger.dataset.mapName || trigger.getAttribute('aria-label') || '',
  };
}

function markerStyleForPlace(place = {}) {
  const best24hMode = state.rankingFilter === 'best-24h';
  const thom = Number(place.thom);
  const score = activeCriterionScore(place);
  const radius = best24hMode
    ? Math.max(10, Math.min(18, 9 + ((score - 40) * 0.12)))
    : (Number.isFinite(thom) ? Math.max(10, Math.min(18, 9 + (thom - 22) * 1.25)) : 12);
  return {
    radius,
    color: '#ffffff',
    weight: 3,
    opacity: 0.98,
    fillColor: activeCriterionColor(place),
    fillOpacity: 0.92,
  };
}

function safePopupForPlace(place = {}) {
  const fullPlace = {
    distanceKm: 0,
    placeType: 'municipality',
    tempC: Number.isFinite(Number(place.tempC)) ? Number(place.tempC) : 0,
    humidity: Number.isFinite(Number(place.humidity)) ? Number(place.humidity) : 0,
    thom: Number.isFinite(Number(place.thom)) ? Number(place.thom) : 0,
    weatherCode: place.weatherCode ?? 0,
    level: place.level || 'none',
    ...place,
  };
  return popupNode(fullPlace);
}

function focusMapPlace(placeId, place = null, attempt = 0) {
  const id = String(placeId || '');
  const selectedPlace = findPlaceByMapId(id) || place;
  if (!id || !selectedPlace || !window.L) return false;

  const lat = Number(selectedPlace.lat);
  const lon = Number(selectedPlace.lon);
  if (!isValidPublicCoordinate(lat, lon)) return false;

  if (!state.map) {
    ensureMap({ lat, lon, label: selectedPlace.name || '' });
  }
  if (!state.map) return false;

  // Il runtime Leaflet-lite locale non espone L.latLng/marker.openPopup come
  // Leaflet completo: usiamo una coppia [lat, lon] compatibile con entrambi.
  const latLng = [lat, lon];
  const targetZoom = window.innerWidth < 560 ? 14 : 13;
  const popupContent = safePopupForPlace(selectedPlace);

  let marker = state.mapMarkers.get(id);
  if (!marker && state.markerLayer) {
    marker = L.circleMarker(latLng, {
      ...markerStyleForPlace(selectedPlace),
      radius: Math.max(14, markerStyleForPlace(selectedPlace).radius || 14),
      weight: 4,
      fillOpacity: 0.96,
      className: 'focused-map-marker',
    })
      .bindPopup(popupContent)
      .addTo(state.markerLayer);
    state.mapMarkers.set(id, marker);
  } else if (marker && typeof marker.setStyle === 'function') {
    marker.setStyle({ weight: 4, fillOpacity: 0.96 });
  }

  const openFocusedPopup = () => {
    if (!state.map) return;
    state.map.invalidateSize?.(true);
    marker?.bringToFront?.();

    if (typeof marker?.openPopup === 'function') {
      marker.openPopup();
      return;
    }

    // Leaflet-lite apre popup dalla mappa, non dal marker. Questo è il fallback
    // decisivo per il pulsante “Mappa” sulle installazioni self-hosted.
    if (typeof state.map.openPopup === 'function') {
      state.map.openPopup(popupContent, latLng);
    }
  };

  state.map.invalidateSize?.(true);
  state.map.setView(latLng, targetZoom, { animate: false });
  openFocusedPopup();

  // Dopo scroll/render mobile il canvas può cambiare dimensione: ripetiamo
  // setView + popup a breve distanza per mantenere centro, zoom e popup.
  [80, 220, 520].forEach((delay) => {
    window.setTimeout(() => {
      if (!state.map) return;
      state.map.invalidateSize?.(true);
      state.map.setView(latLng, targetZoom, { animate: false });
      openFocusedPopup();
    }, delay + (attempt * 80));
  });

  return true;
}

function setMapModeButtons(mode) {
  state.mapMode = MAP_MODES[mode] ? mode : 'relief';
  Object.entries(MAP_MODES).forEach(([key, elementId]) => {
    const button = els[elementId];
    if (!button) return;
    const active = key === state.mapMode;
    button.classList.toggle('active', active);
    button.setAttribute('aria-pressed', active ? 'true' : 'false');
  });
}

function openPlaceOnMap(placeId, fallbackPlace = null) {
  const id = String(placeId || '');
  if (!id) return false;

  const selectedPlace = findPlaceByMapId(id) || fallbackPlace;
  if (!selectedPlace) return false;

  if (els.mapSection) {
    els.mapSection.hidden = false;
  }

  // Prima inizializziamo la mappa usando direttamente il comune selezionato,
  // poi ridisegniamo i punti e infine facciamo il focus. L'ordine è importante.
  ensureMap({
    lat: Number(selectedPlace.lat),
    lon: Number(selectedPlace.lon),
    label: selectedPlace.name || '',
  });

  setMapModeButtons('points');
  if (state.lastPayload) {
    updateMap(state.lastPayload);
  }

  // Un'alternativa può non appartenere ai risultati visibili del filtro attivo:
  // manteniamo il filtro e mostriamo comunque il suo marker temporaneo.
  if (els.mapSection) {
    els.mapSection.hidden = false;
    els.mapSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  const focus = (attempt = 0) => {
    const ok = focusMapPlace(id, selectedPlace, attempt);
    if (!ok && attempt < 8) {
      window.setTimeout(() => focus(attempt + 1), 140 + (attempt * 90));
    }
  };

  window.requestAnimationFrame(() => {
    focus(0);
    window.setTimeout(() => focus(1), 360);
    window.setTimeout(() => focus(2), 760);
  });

  scrollToPlaceCard(id, { highlight: true, scroll: false });
  return true;
}

function handleMapPlaceLinkEvent(event) {
  const trigger = event.target?.closest?.('[data-map-place-id]');
  if (!trigger) return;

  const placeId = trigger.dataset.mapPlaceId;
  if (!placeId) return;

  // Su alcuni browser mobile il click può essere perso o ritardato: gestiamo
  // anche pointerup in capture e ignoriamo il click duplicato immediatamente dopo.
  const now = Date.now();
  const last = Number(trigger.dataset.mapHandledAt || 0);
  if (event.type === 'click' && last && now - last < 700) {
    event.preventDefault();
    return;
  }
  trigger.dataset.mapHandledAt = String(now);

  event.preventDefault();
  event.stopPropagation();
  openPlaceOnMap(placeId, fallbackPlaceFromTrigger(trigger));
}

function openNavigation(lat, lon, label = '') {
  const latNum = Number(lat);
  const lonNum = Number(lon);
  if (!isValidPublicCoordinate(latNum, lonNum)) return;

  const latText = latNum.toFixed(6);
  const lonText = lonNum.toFixed(6);
  const labelText = String(label || `${latText},${lonText}`).trim();
  const encodedLabel = encodeURIComponent(labelText);
  let url;

  if (isIosDevice()) {
    url = `https://maps.apple.com/?daddr=${latText},${lonText}&q=${encodedLabel}&dirflg=d`;
  } else if (isMobileDevice()) {
    url = `https://www.google.com/maps/dir/?api=1&destination=${latText},${lonText}&travelmode=driving`;
  } else {
    url = `https://www.openstreetmap.org/?mlat=${latText}&mlon=${lonText}#map=14/${latText}/${lonText}`;
  }

  window.open(url, '_blank', 'noopener,noreferrer');
}

function clearShareUrlParams() {
  if (!window.history?.replaceState) return;
  const url = new URL(window.location.href);
  ['lat', 'lon', 'label', 'name', 'radiusKm'].forEach((key) => url.searchParams.delete(key));
  window.history.replaceState(null, '', url.toString());
}

function shareableLocation(location = state.selectedLocation) {
  if (!location || location.privacySensitive || !isValidPublicCoordinate(location.lat, location.lon)) return null;
  return {
    label: location.label || location.name || t('places.selectedDefault', {}, 'Comune selezionato'),
    name: location.name || getFirstLabelPart(location.label),
    lat: Number(location.lat),
    lon: Number(location.lon),
    radiusKm: state.radiusKm,
  };
}

function buildShareUrl(location = state.selectedLocation) {
  const item = shareableLocation(location);
  if (!item) return window.location.href.split('#')[0];
  const url = new URL(window.location.href);
  url.searchParams.set('lat', item.lat.toFixed(5));
  url.searchParams.set('lon', item.lon.toFixed(5));
  url.searchParams.set('label', item.label);
  url.searchParams.set('name', item.name || getFirstLabelPart(item.label));
  url.searchParams.set('radiusKm', String(item.radiusKm || state.radiusKm || DEFAULT_RADIUS_KM));
  return url.toString();
}

function updateShareUrl(location = state.selectedLocation, { replace = false } = {}) {
  const item = shareableLocation(location);
  els.shareBtn.disabled = !item;
  if (!item) {
    if (replace) clearShareUrlParams();
    return;
  }
  if (!window.history?.replaceState) return;
  const url = buildShareUrl(item);
  if (replace) {
    window.history.replaceState(null, '', url);
  }
}

function buildShareText() {
  const ranking = primaryRanking(state.lastPayload || {});
  const best = chooseComfortPlace(state.lastPayload || {}, ranking);
  const centerLabel = state.lastPayload?.center?.label || state.selectedLocation?.label || 'ThomLive';
  const generated = state.lastPayload?.meta?.generatedAt ? formatUpdatedTime(state.lastPayload.meta.generatedAt) : '';
  const lines = [
    t('share.cardTitle', { place: centerLabel }, 'ThomLive · {place}'),
  ];
  if (best) {
    lines.push(t('share.bestLine', {
      place: best.name || '—',
      score: Math.round(Number(best.comfortScore ?? best.heatResilienceScore ?? 0)),
      thom: Number(best.thom).toFixed(1),
      temp: formatTemperatureC(best.tempC),
    }, 'Miglior posto: {place} · Score {score} · Thom {thom} · {temp}'));
    const outdoor = outdoorWindowSummary(best, best?.bestWindow);
    if (outdoor.cardText) {
      lines.push(t('share.windowLine', { window: outdoor.cardText }, 'Ore buone: {window}'));
    }
  } else if (state.selectedLocation?.label) {
    lines.push(state.selectedLocation.label);
  }
  if (generated) lines.push(t('share.updatedLine', { time: generated }, 'Aggiornato alle {time}'));
  lines.push(t('share.footer', {}, 'Trova dove il caldo pesa meno.'));
  return lines.filter(Boolean).join('\n');
}

async function copyShareLink() {
  const url = buildShareUrl();
  const text = buildShareText();
  try {
    if (navigator.share) {
      await navigator.share({ title: 'ThomLive', text, url });
    } else if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(`${text}\n${url}`);
    } else {
      window.prompt(t('share.prompt', {}, 'Copia questo testo'), `${text}\n${url}`);
    }
    const span = els.shareBtn.querySelector('span');
    const original = span?.textContent || t('actions.share', {}, 'Condividi');
    if (span) span.textContent = t('share.copied', {}, 'Condiviso');
    setTimeout(() => { if (span) span.textContent = original; }, 1800);
  } catch {
    // Annullamento share nativo o clipboard non disponibile: nessun errore visibile.
  }
}

function locationFromUrlParams() {
  const params = new URLSearchParams(window.location.search);
  const lat = Number(params.get('lat'));
  const lon = Number(params.get('lon'));
  if (!isValidPublicCoordinate(lat, lon)) return null;
  const radius = Number(params.get('radiusKm'));
  if (RADIUS_OPTIONS.includes(radius)) {
    state.radiusKm = radius;
    if (els.radiusSelect) els.radiusSelect.value = String(radius);
  }
  return {
    name: params.get('name') || getFirstLabelPart(params.get('label')) || t('places.selectedDefault', {}, 'Comune selezionato'),
    label: params.get('label') || params.get('name') || `${lat.toFixed(4)}, ${lon.toFixed(4)}`,
    lat,
    lon,
  };
}

function levelKey(level) {
  // Accept both the API level object ({ key: 'low' }) and an already-resolved
  // class key ('low'). Map score helpers return strings, while live Thom data
  // generally arrives as objects. Treating strings as objects made every map
  // marker fall back to `none` (blue).
  if (typeof level === 'string' && THOM_LEVELS[level]) return level;
  return level?.key && THOM_LEVELS[level.key] ? level.key : 'none';
}

function levelClass(level) {
  return `level-${levelKey(level)}`;
}

function levelLabel(level) {
  const key = levelKey(level);
  return t(THOM_LEVELS[key].labelKey, {}, level?.label || t('levels.index', {}, 'Indice Thom'));
}

function weatherDescription(place) {
  const code = place?.weatherCode;
  if (code !== null && code !== undefined) {
    const key = `weatherCodes.${code}`;
    const translated = i18n.lookup(key);
    if (translated) return i18n.interpolate(translated);
    return t('weatherCodes.unknown', { code }, place.weatherDescription || t('ranking.weatherFallback', {}, 'live'));
  }
  return place?.weatherDescription || levelLabel(place?.level) || t('ranking.weatherFallback', {}, 'live');
}


function weatherIconForCode(code) {
  const value = Number(code);
  if (!Number.isFinite(value)) return '☁️';
  if (value === 0) return '☀️';
  if (value === 1 || value === 2) return '🌤️';
  if (value === 3) return '☁️';
  if (value === 45 || value === 48) return '🌫️';
  if ((value >= 51 && value <= 67) || (value >= 80 && value <= 82)) return '🌧️';
  if ((value >= 71 && value <= 77) || value === 85 || value === 86) return '❄️';
  if (value >= 95) return '⛈️';
  return '☁️';
}

function setIconMetric(element, icon, text, label) {
  if (!element) return;
  const safeText = text || '—';
  element.classList.add('has-icon');
  element.setAttribute('aria-label', label ? `${label}: ${safeText}` : safeText);
  element.setAttribute('title', label ? `${label}: ${safeText}` : safeText);
  element.innerHTML = `<span class="metric-icon" aria-hidden="true">${escapeHtml(icon)}</span><span class="metric-text">${escapeHtml(safeText)}</span>`;
}

function outdoorCardHtml(place) {
  const summary = outdoorWindowSummary(place, place?.bestWindow);
  return `<span class="outdoor-inline-dot outdoor-${escapeHtml(summary.tone)}" aria-hidden="true"></span><span class="best-window-text"><span>${escapeHtml(summary.cardText)}</span></span>`;
}

function colorForLevel(level) {
  return THOM_LEVELS[levelKey(level)].color;
}

function sortByThomAsc(a, b) {
  return Number(a.thom) - Number(b.thom);
}

function sortByThomDesc(a, b) {
  return Number(b.thom) - Number(a.thom);
}

function sortBySurvivalDesc(a, b) {
  const scoreDiff = Number(b.comfortScore ?? b.heatResilienceScore ?? 0) - Number(a.comfortScore ?? a.heatResilienceScore ?? 0);
  if (scoreDiff !== 0) return scoreDiff;

  const thomDiff = Number(a.thom ?? 99) - Number(b.thom ?? 99);
  if (thomDiff !== 0) return thomDiff;

  return Number(a.distanceKm ?? 999) - Number(b.distanceKm ?? 999);
}

function primaryRanking(payload) {
  const rows = Array.isArray(payload?.ranking) ? payload.ranking : [];
  return [...rows].sort(sortBySurvivalDesc);
}

function topHeatRisk(payload, ranking = []) {
  const fromPayload = payload?.heatRiskRanking?.[0];
  return fromPayload || [...ranking].sort(sortByThomDesc)[0] || null;
}

function normalizePlaceName(value) {
  return String(value || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLocaleLowerCase(formatLocale())
    .replace(/[^a-z0-9\s]/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function getFirstLabelPart(label) {
  return String(label || '').split(',')[0].trim();
}

function distanceBetweenKm(a, b) {
  const lat1 = Number(a?.lat);
  const lon1 = Number(a?.lon);
  const lat2 = Number(b?.lat);
  const lon2 = Number(b?.lon);

  if (![lat1, lon1, lat2, lon2].every(Number.isFinite)) return Infinity;

  const earthRadiusKm = 6371;
  const toRad = (value) => (value * Math.PI) / 180;
  const dLat = toRad(lat2 - lat1);
  const dLon = toRad(lon2 - lon1);
  const x = Math.sin(dLat / 2) ** 2
    + Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLon / 2) ** 2;

  return earthRadiusKm * 2 * Math.atan2(Math.sqrt(x), Math.sqrt(1 - x));
}

function findCenterPlace(payload, ranking) {
  if (!ranking.length) return null;

  const center = payload.center || {};
  if (center.place?.id) {
    return ranking.find((place) => place.id === center.place.id) || center.place;
  }

  const names = new Set([
    center.name,
    getFirstLabelPart(center.label),
    state.selectedLocation?.name,
    getFirstLabelPart(state.selectedLocation?.label),
  ].map(normalizePlaceName).filter(Boolean));

  for (const place of ranking) {
    if (names.has(normalizePlaceName(place.name))) {
      return place;
    }
  }

  const centerPoint = { lat: center.lat, lon: center.lon };
  const nearest = [...ranking]
    .map((place) => ({ place, distance: distanceBetweenKm(centerPoint, place) }))
    .sort((a, b) => a.distance - b.distance)[0];

  // Per la posizione GPS non sempre il nome del comune è noto: usiamo il comune più vicino
  // solo se il centroide amministrativo è abbastanza vicino da non creare ambiguità.
  return nearest && nearest.distance <= 2 ? nearest.place : null;
}

function renderScoreBadge(place, label) {
  const value = Number(place?.comfortScore ?? place?.heatResilienceScore);
  if (!place || !Number.isFinite(value)) return '—';

  return `
    <span class="score-value">${Math.round(value)}</span>
    <span class="score-label">${escapeHtml(label)}</span>
  `;
}

function reliefColorForThom(thom) {
  const value = Number(thom);
  if (!Number.isFinite(value)) return THOM_LEVELS.none.color;
  return value < COMFORT_THRESHOLD ? THOM_LEVELS.none.color : THOM_LEVELS.low.color;
}

function reliefLabelForThom(thom) {
  const value = Number(thom);
  if (!Number.isFinite(value)) return t('relief.needsCheck', {}, 'Dato da verificare');
  if (value < COMFORT_THRESHOLD) return t('relief.clearComfort', {}, 'Benessere netto');
  if (value < RELIEF_THRESHOLD) return t('relief.lowDiscomfort', {}, 'Disagio lieve: meglio delle zone calde');
  return t('relief.presentDiscomfort', {}, 'Disagio presente');
}

function isReliefPlace(place) {
  return Number(place.thom) < RELIEF_THRESHOLD;
}

function heatIntensity(thom) {
  const value = Number(thom);
  if (!Number.isFinite(value)) return 0.2;
  return Math.max(0.24, Math.min(1, (value - (RELIEF_THRESHOLD - 0.4)) / 6.2));
}

function setMapStatus(message) {
  if (els.mapStatus) {
    els.mapStatus.textContent = message;
  }
}

function ensureMap(center) {
  els.mapSection.hidden = false;

  if (!window.L) {
    setMapStatus(t('map.notLoaded', {}, 'Mappa non caricata: verifica la connessione alle librerie Leaflet.'));
    return false;
  }

  if (!state.map) {
    state.map = L.map(els.mapCanvas, {
      zoomControl: false,
      scrollWheelZoom: true,
      dragging: true,
      tap: true,
    });

    L.control.zoom({ position: 'bottomright' }).addTo(state.map);

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 18,
      attribution: '&copy; OpenStreetMap',
    }).addTo(state.map);

    state.markerLayer = L.layerGroup().addTo(state.map);
    state.reliefLayer = L.layerGroup().addTo(state.map);
    state.map.setView([center.lat, center.lon], 9);
  }

  if (!state.markerLayer) {
    state.markerLayer = L.layerGroup().addTo(state.map);
  }

  if (!state.reliefLayer) {
    state.reliefLayer = L.layerGroup().addTo(state.map);
  }

  setTimeout(() => state.map.invalidateSize(), 80);
  return true;
}

function clearMapLayers() {
  state.mapMarkers.clear();
  if (!state.map) return;

  if (state.heatLayer) {
    state.map.removeLayer(state.heatLayer);
    state.heatLayer = null;
  }

  if (state.markerLayer) {
    state.markerLayer.clearLayers();
  }

  if (state.reliefLayer) {
    state.reliefLayer.clearLayers();
  }

  if (state.centerMarker) {
    state.map.removeLayer(state.centerMarker);
    state.centerMarker = null;
  }
}

function addCenterMarker(center) {
  if (!state.map || !window.L) return;

  const centerIcon = L.divIcon({
    className: '',
    html: '<div class="map-center-marker" aria-hidden="true"></div>',
    iconSize: [18, 18],
    iconAnchor: [9, 9],
  });

  const popup = createElement('div', 'map-popup');
  popup.append(
    createElement('p', 'map-popup-kicker', t('map.startingLocation', {}, 'Località di partenza')),
    createElement('p', 'map-popup-title', center.label || t('map.centerSearch', {}, 'Centro ricerca')),
    createElement('p', 'map-popup-meta', t('map.centerRadius', {}, 'Centro del raggio di 70 km')),
  );

  state.centerMarker = L.marker([center.lat, center.lon], {
    icon: centerIcon,
    keyboard: false,
    zIndexOffset: 900,
  })
    .bindPopup(popup)
    .addTo(state.map);
}

function popupNode(place) {
  const popup = createElement('div', 'map-popup');
  const distance = Number(place.distanceKm);
  const distanceText = Number.isFinite(distance) ? distance.toFixed(1) : '0.0';
  const placeType = humanPlaceType(place.placeType);

  popup.append(
    createElement('p', 'map-popup-title', place.name),
    createElement('p', 'map-popup-meta', `${distanceText} km · ${placeType}`),
  );

  if (state.rankingFilter === 'best-24h') {
    const score24h = Math.round(best24hScore(place));
    const hours = countGoodHours(place);
    const avgThom = averageThom24h(place);
    const currentThom = Number(place.thom);
    const currentMeta = [
      formatTemperatureC(place.tempC),
      Number.isFinite(currentThom) ? `Thom ${currentThom.toFixed(1)}` : null,
      weatherDescription(place),
    ].filter(Boolean).join(' · ');

    popup.append(
      createElement('p', 'map-popup-meta', t('map.popupBest24hMeta', {
        score: score24h,
        hours,
      }, `Score 24h ${score24h} · ${hours}h buone`)),
      createElement('p', 'map-popup-meta', Number.isFinite(avgThom)
        ? t('map.popupBest24hAverage', { thom: avgThom.toFixed(1) }, `Thom medio 24h ${avgThom.toFixed(1)}`)
        : scoreBandLabel(score24h)),
      createElement('p', 'map-popup-meta', t('map.popupCurrentMeta', { values: currentMeta }, `Adesso: ${currentMeta}`)),
    );

    const score = createElement('span', 'map-popup-score', String(score24h));
    score.style.backgroundColor = activeCriterionColor(place);
    score.setAttribute('title', t('map.popupBest24hScoreTitle', { score: score24h }, `Score 24h: ${score24h}`));
    popup.append(score);
  } else {
    const thomValue = Number(place.thom);
    const thom = Number.isFinite(thomValue) ? thomValue.toFixed(1) : '—';
    const temp = formatTemperatureC(place.tempC);
    const humidityValue = Number(place.humidity);
    const humidity = Number.isFinite(humidityValue) ? humidityValue.toFixed(0) : '—';
    const reliefLabel = reliefLabelForThom(place.thom);

    popup.append(
      createElement('p', 'map-popup-meta', `${temp} · ${humidity}% ${t('units.relativeHumidityShort', {}, 'UR')} · ${levelLabel(place.level)}`),
      createElement('p', 'map-popup-meta', `${weatherDescription(place)} · ${reliefLabel}`),
    );

    const score = createElement('span', 'map-popup-score', thom);
    score.style.backgroundColor = activeCriterionColor(place);
    popup.append(score);
  }

  const actions = createElement('div', 'map-popup-actions');
  actions.innerHTML = `${mapCardButtonHtml(place, 'map-popup-card')} ${navigationButtonHtml(place, 'map-popup-nav')}`.trim();
  popup.append(actions);

  return popup;
}

function activeMapIsRelief(place) {
  return state.rankingFilter === 'best-24h'
    ? activeCriterionScore(place) >= 68
    : isReliefPlace(place);
}

function activeMapHeatIntensity(place) {
  if (state.rankingFilter !== 'best-24h') return heatIntensity(place.thom);
  const score = activeCriterionScore(place);
  return Math.max(0.24, Math.min(1, (68 - score) / 48));
}

function addHeatLayer(ranking) {
  if (!state.map || !window.L || typeof L.heatLayer !== 'function') return 0;

  const points = ranking
    .filter((place) => state.rankingFilter === 'best-24h'
      ? activeCriterionScore(place) < 68
      : Number(place.thom) >= RELIEF_THRESHOLD)
    .map((place) => [
      Number(place.lat),
      Number(place.lon),
      activeMapHeatIntensity(place),
    ]);

  if (!points.length) return 0;

  state.heatLayer = L.heatLayer(points, {
    radius: 36,
    blur: 30,
    maxZoom: 11,
    max: 1,
    gradient: {
      0.20: THOM_LEVELS.medium.color,
      0.55: THOM_LEVELS.high.color,
      0.82: THOM_LEVELS.extreme.color,
      1.0: '#7f1d1d',
    },
  }).addTo(state.map);

  return points.length;
}

function addReliefMarkers(ranking) {
  if (!state.map || !state.reliefLayer || !window.L) return 0;

  const reliefPlaces = ranking
    .filter(activeMapIsRelief)
    .sort((a, b) => state.rankingFilter === 'best-24h'
      ? activeCriterionScore(b) - activeCriterionScore(a)
      : sortByThomAsc(a, b));

  reliefPlaces.forEach((place, index) => {
    const score = activeCriterionScore(place);
    const thom = Number(place.thom);
    const strong = state.rankingFilter === 'best-24h'
      ? score >= 90 || index < 3
      : thom < COMFORT_THRESHOLD || index < 3;
    const marker = L.circleMarker([Number(place.lat), Number(place.lon)], {
      radius: strong ? 14 : 10,
      color: '#ffffff',
      weight: strong ? 3 : 2,
      opacity: 1,
      fillColor: state.rankingFilter === 'best-24h' ? activeCriterionColor(place) : reliefColorForThom(thom),
      fillOpacity: 0.92,
      className: 'relief-circle-marker',
    })
      .bindPopup(popupNode(place))
      .addTo(state.reliefLayer);
    state.mapMarkers.set(placeMapId(place), marker);
  });

  return reliefPlaces.length;
}

function addPointMarkers(ranking) {
  if (!state.map || !state.markerLayer || !window.L) return;

  ranking.forEach((place) => {
    const style = markerStyleForPlace(place);
    const marker = L.circleMarker([Number(place.lat), Number(place.lon)], {
      ...style,
      weight: 2,
      opacity: 0.95,
      fillOpacity: 0.88,
    })
      .bindPopup(popupNode(place))
      .addTo(state.markerLayer);
    state.mapMarkers.set(placeMapId(place), marker);
  });
}

function updateMapContextUi() {
  const best24h = state.rankingFilter === 'best-24h';
  const goodNow = state.rankingFilter === 'good-now';

  if (els.mapTitle) {
    els.mapTitle.textContent = best24h
      ? t('map.titleBest24h', {}, 'Comfort nelle prossime 24h')
      : goodNow
        ? t('map.titleGoodNow', {}, 'Comuni buoni in questo momento')
        : t('map.title', {}, 'Sollievo e zone critiche');
  }

  if (els.reliefToggle) {
    els.reliefToggle.textContent = best24h
      ? t('map.reliefToggleBest24h', {}, 'Migliori 24h')
      : goodNow
        ? t('map.reliefToggleGoodNow', {}, 'Buoni ora')
        : t('map.reliefToggle', {}, 'Ripari');
  }
  if (els.heatToggle) {
    els.heatToggle.textContent = best24h
      ? t('map.heatToggleBest24h', {}, 'Più deboli')
      : t('map.heatToggle', {}, 'Caldo');
    els.heatToggle.disabled = goodNow;
    els.heatToggle.hidden = goodNow;
  }
  if (els.pointsToggle) {
    els.pointsToggle.textContent = t('map.pointsToggle', {}, 'Tutti');
  }


  if (goodNow && state.mapMode === 'heat') {
    setMapModeButtons('relief');
  } else {
    setMapModeButtons(state.mapMode);
  }
}

function updateMap(payload) {
  const ranking = filteredRanking(primaryRanking(payload));
  const center = payload.center || {};
  updateMapContextUi();

  if (!ranking.length || !center.lat || !center.lon) {
    if (state.map) clearMapLayers();
    els.mapSection.hidden = true;
    return;
  }

  if (!ensureMap(center)) return;

  clearMapLayers();
  addCenterMarker(center);

  const heatAvailable = typeof L.heatLayer === 'function';
  const mode = heatAvailable ? state.mapMode : (state.mapMode === 'points' ? 'points' : 'relief');
  let heatCount = 0;
  let reliefCount = 0;

  if (mode === 'relief') {
    heatCount = addHeatLayer(ranking);
    reliefCount = addReliefMarkers(ranking);
  } else if (mode === 'heat') {
    heatCount = addHeatLayer(ranking);
  } else {
    addPointMarkers(ranking);
  }

  const latLngs = ranking.map((place) => [Number(place.lat), Number(place.lon)]);
  latLngs.push([Number(center.lat), Number(center.lon)]);
  const bounds = L.latLngBounds(latLngs);
  state.map.fitBounds(bounds, {
    padding: window.innerWidth < 560 ? [22, 22] : [42, 42],
    maxZoom: 10,
  });

  if (state.rankingFilter === 'best-24h') {
    const best = [...ranking].sort((a, b) => activeCriterionScore(b) - activeCriterionScore(a))[0];
    const worst = [...ranking].sort((a, b) => activeCriterionScore(a) - activeCriterionScore(b))[0];
    if (mode === 'relief') {
      setMapStatus(t('map.best24hReliefStatus', {
        count: reliefCount,
        score: Math.round(activeCriterionScore(best)),
        place: best?.name || '—',
      }, `${reliefCount} comuni con comfort 24h buono · miglior score ${Math.round(activeCriterionScore(best))} a ${best?.name || '—'}`));
    } else if (mode === 'heat') {
      setMapStatus(t('map.best24hHeatStatus', {
        count: heatCount,
        score: Math.round(activeCriterionScore(worst)),
        place: worst?.name || '—',
      }, `${heatCount} comuni con comfort 24h più debole · score minimo ${Math.round(activeCriterionScore(worst))} a ${worst?.name || '—'}`));
    } else {
      setMapStatus(t('map.best24hPointsStatus', {
        count: ranking.length,
        maxScore: Math.round(activeCriterionScore(best)),
        maxPlace: best?.name || '—',
        minScore: Math.round(activeCriterionScore(worst)),
        minPlace: worst?.name || '—',
      }, `${ranking.length} comuni · miglior score 24h ${Math.round(activeCriterionScore(best))} a ${best?.name || '—'} · minimo ${Math.round(activeCriterionScore(worst))} a ${worst?.name || '—'}`));
    }
    return;
  }

  const best = [...ranking].sort(sortBySurvivalDesc)[0];
  const coolest = [...ranking].sort(sortByThomAsc)[0];
  const hottest = topHeatRisk(payload, ranking);
  const fallback = heatAvailable ? '' : ` · ${t('map.heatmapUnavailable', {}, 'heatmap non disponibile')}`;

  if (mode === 'relief') {
    const relief = reliefCount
      ? t('map.reliefPlaces', { count: reliefCount, score: Number(best?.comfortScore ?? 0).toFixed(0), place: best?.name || coolest?.name || '—' })
      : t('map.noReliefPlaces');
    const heat = heatCount
      ? t('map.heatPlaces', { count: heatCount })
      : t('map.noHeatPlaces');
    setMapStatus(t('map.reliefStatus', { heat, relief, fallback }));
  } else if (mode === 'heat') {
    const heat = heatCount
      ? t('map.heatPlacesWithMax', { count: heatCount, score: Number(hottest?.thom ?? 0).toFixed(1), place: hottest?.name || '—' })
      : t('map.noHeatOverThreshold');
    setMapStatus(t('map.heatStatus', { heat, fallback }));
  } else {
    setMapStatus(t('map.pointsStatus', {
      count: ranking.length,
      maxScore: Number(hottest?.thom ?? 0).toFixed(1),
      maxPlace: hottest?.name || '—',
      minScore: Number(coolest?.thom ?? 0).toFixed(1),
      minPlace: coolest?.name || '—',
    }));
  }
}

function chooseComfortPlace(payload, ranking) {
  return (payload.comfortRanking && payload.comfortRanking[0])
    || [...ranking].sort(sortBySurvivalDesc)[0]
    || ranking[0]
    || null;
}

function detailDotClass(thom) {
  const value = Number(thom);
  if (!Number.isFinite(value)) return 'unknown';
  if (value < COMFORT_THRESHOLD) return 'none';
  if (value < OUTDOOR_GOOD_THOM_THRESHOLD) return 'low';
  if (value < 27) return 'medium';
  if (value < 29) return 'high';
  return 'extreme';
}

function detailDotStatusLabel(thom) {
  const className = detailDotClass(thom);
  const labels = {
    none: t('levels.none', {}, 'Benessere'),
    low: t('levels.low', {}, 'Disagio lieve'),
    medium: t('levels.medium', {}, 'Disagio moderato'),
    high: t('levels.high', {}, 'Disagio forte'),
    extreme: t('levels.extreme', {}, 'Disagio molto forte'),
  };
  return labels[className] || t('levels.index', {}, 'Indice Thom');
}

function renderDetailDots(detail) {
  const rows = Array.isArray(detail?.hourly) ? detail.hourly.slice(0, 24) : [];
  if (!rows.length) return '';
  const dotLabels = [];
  const dots = rows.map((row, index) => {
    const thom = Number(row.thom);
    const time = formatHourOnly(row.time);
    const label = Number.isFinite(thom)
      ? t('detail.dotLabel', {
        time,
        thom: thom.toFixed(1),
        status: detailDotStatusLabel(thom),
      }, `${time} · Thom ${thom.toFixed(1)} · ${detailDotStatusLabel(thom)}`)
      : time;
    dotLabels[index] = label;
    const active = index === 0 ? ' active' : '';
    const pressed = index === 0 ? 'true' : 'false';
    return `<button class="detail-dot dot-${escapeHtml(detailDotClass(thom))}${active}" type="button" title="${escapeHtml(label)}" aria-label="${escapeHtml(label)}" aria-pressed="${pressed}" data-dot-label="${escapeHtml(label)}" data-dot-index="${index}"><span class="sr-only">${escapeHtml(label)}</span></button>`;
  }).join('');
  const labelEvery = Math.max(1, Math.ceil(rows.length / 8));
  const labels = rows.map((row, index) => (index % labelEvery === 0
    ? `<span style="grid-column:${index + 1}">${escapeHtml(formatHourOnly(row.time).slice(0, 2))}</span>`
    : '')).join('');
  return `
    <div class="detail-dots" aria-label="${escapeHtml(t('detail.dotsAria', {}, 'Andamento Thom ora per ora'))}">
      <div class="detail-dot-labels" style="grid-template-columns: repeat(${rows.length}, minmax(0, 1fr));">${labels}</div>
      <div class="detail-dot-track" style="grid-template-columns: repeat(${rows.length}, minmax(6px, 1fr));">${dots}</div>
      <p class="detail-dot-feedback" aria-live="polite">${escapeHtml(dotLabels[0] || '')}</p>
    </div>
  `;
}

function attachDetailDotInteractions(container) {
  const feedback = container?.querySelector('.detail-dot-feedback');
  const dots = Array.from(container?.querySelectorAll('.detail-dot') || []);
  if (!feedback || !dots.length) return;

  dots.forEach((dot) => {
    dot.addEventListener('click', () => {
      dots.forEach((item) => {
        item.classList.remove('active');
        item.setAttribute('aria-pressed', 'false');
      });
      dot.classList.add('active');
      dot.setAttribute('aria-pressed', 'true');
      feedback.textContent = dot.dataset.dotLabel || dot.getAttribute('aria-label') || '';
      feedback.hidden = false;
    });
  });
}

function detailMetricHtml(icon, value, label = '', ariaValue = value) {
  const aria = label ? ` aria-label="${escapeHtml(`${label}: ${ariaValue}`)}"` : '';
  return `<span${aria}><span class="detail-row-icon" aria-hidden="true">${escapeHtml(icon)}</span>${escapeHtml(value)}</span>`;
}

function renderDetailRows(detail) {
  const rows = Array.isArray(detail?.hourly) ? detail.hourly.slice(0, 8) : [];
  if (!rows.length) {
    return `<p>${escapeHtml(t('detail.empty', {}, 'Orari non disponibili.'))}</p>`;
  }
  return rows.map((row) => `
    <div class="detail-row">
      <span>${escapeHtml(formatHourOnly(row.time))}</span>
      ${detailMetricHtml('🌡️', formatTemperatureCompact(row.tempC), t('metrics.temperature', {}, 'Temperatura'), formatTemperatureC(row.tempC))}
      <span aria-label="${escapeHtml(t('metrics.thom', { value: Number(row.thom).toFixed(1) }, `Indice Thom ${Number(row.thom).toFixed(1)}`))}">Thom ${Number(row.thom).toFixed(1)}</span>
      ${detailMetricHtml('💨', formatWindSpeedCompact(row.windSpeed), t('metrics.wind', {}, 'Vento'), formatWindSpeed(row.windSpeed))}
      ${detailMetricHtml('☔', metricValue(row.precipitationProbability, '%'), t('metrics.precipitation', {}, 'Probabilità precipitazioni'))}
    </div>
  `).join('');
}


function webcamMeta(webcam) {
  const parts = [];
  if (Number.isFinite(Number(webcam?.distanceKm))) {
    parts.push(t('webcam.distance', { distance: formatDistanceKm(webcam.distanceKm) }, '{distance} dal punto'));
  }
  const locality = [webcam?.city, webcam?.region].filter(Boolean).join(' · ');
  if (locality) parts.push(locality);
  if (webcam?.lastUpdatedOn) parts.push(t('webcam.updated', { time: formatUpdatedDateTime(webcam.lastUpdatedOn) }, 'aggiornata {time}'));
  return parts.join(' · ');
}

function renderWebcamBox(payload) {
  if (!payload?.configured || !payload?.found || !payload.webcam) {
    return '';
  }
  const webcam = payload.webcam;
  const image = webcam.imageProxy || '';
  const title = webcam.title || t('webcam.fallbackName', {}, 'Webcam nelle vicinanze');
  const link = webcam.url || `https://www.windy.com/`;
  const preview = image ? `
        <button class="webcam-preview" type="button"
          data-webcam-image="${escapeHtml(image)}"
          data-webcam-title="${escapeHtml(title)}"
          data-webcam-link="${escapeHtml(link)}"
          aria-label="${escapeHtml(t('webcam.enlarge', {}, 'Ingrandisci webcam'))}"
          title="${escapeHtml(t('webcam.enlarge', {}, 'Ingrandisci webcam'))}">
          <img src="${escapeHtml(image)}" alt="${escapeHtml(title)}" loading="lazy" decoding="async">
        </button>` : '';
  return `
    <article class="webcam-box">
      <div class="webcam-copy">
        <strong>${escapeHtml(t('webcam.title', {}, 'Webcam vicina'))}</strong>
        <p>${escapeHtml(title)}</p>
        <small>${escapeHtml(webcamMeta(webcam))}</small>
      </div>
      ${preview}
      <a class="webcam-link" href="${escapeHtml(link)}" target="_blank" rel="noopener">${escapeHtml(t('webcam.open', {}, 'Apri webcam'))}</a>
      <small class="webcam-attribution">${escapeHtml(payload.attribution?.label || 'Windy.com')}</small>
    </article>
  `;
}

function ensureWebcamLightbox() {
  let lightbox = document.querySelector('.webcam-lightbox');
  if (lightbox) return lightbox;

  lightbox = document.createElement('div');
  lightbox.className = 'webcam-lightbox';
  lightbox.hidden = true;
  lightbox.setAttribute('role', 'dialog');
  lightbox.setAttribute('aria-modal', 'true');
  lightbox.setAttribute('aria-labelledby', 'webcamLightboxTitle');
  lightbox.innerHTML = `
    <div class="webcam-lightbox-backdrop" data-webcam-close></div>
    <div class="webcam-lightbox-panel">
      <button class="webcam-lightbox-close" type="button" data-webcam-close aria-label="${escapeHtml(t('webcam.close', {}, 'Chiudi'))}">×</button>
      <h3 id="webcamLightboxTitle" class="webcam-lightbox-title"></h3>
      <img class="webcam-lightbox-image" src="" alt="">
      <a class="webcam-lightbox-link" href="#" target="_blank" rel="noopener"></a>
    </div>
  `;
  document.body.append(lightbox);
  return lightbox;
}

function openWebcamLightbox(image, title = '', link = '') {
  if (!image) return;
  const lightbox = ensureWebcamLightbox();
  const safeTitle = title || t('webcam.fallbackName', {}, 'Webcam nelle vicinanze');
  const imageEl = lightbox.querySelector('.webcam-lightbox-image');
  const titleEl = lightbox.querySelector('.webcam-lightbox-title');
  const linkEl = lightbox.querySelector('.webcam-lightbox-link');
  const closeBtn = lightbox.querySelector('.webcam-lightbox-close');

  titleEl.textContent = safeTitle;
  imageEl.src = image;
  imageEl.alt = safeTitle;
  if (link) {
    linkEl.href = link;
    linkEl.textContent = t('webcam.open', {}, 'Apri webcam');
    linkEl.hidden = false;
  } else {
    linkEl.hidden = true;
  }

  lightbox.hidden = false;
  document.body.classList.add('modal-open');
  closeBtn?.focus({ preventScroll: true });
}

function closeWebcamLightbox() {
  const lightbox = document.querySelector('.webcam-lightbox');
  if (!lightbox || lightbox.hidden) return;
  lightbox.hidden = true;
  document.body.classList.remove('modal-open');
  const imageEl = lightbox.querySelector('.webcam-lightbox-image');
  if (imageEl) imageEl.removeAttribute('src');
}

async function loadWebcamForPlace(place, container) {
  const target = container?.querySelector('.webcam-target');
  if (!target || !isValidPublicCoordinate(place?.lat, place?.lon)) return;
  const existingAbort = state.webcamAbortControllers.get(place.id);
  if (existingAbort) existingAbort.abort();
  const controller = new AbortController();
  state.webcamAbortControllers.set(place.id, controller);
  const params = new URLSearchParams({
    lat: String(place.lat),
    lon: String(place.lon),
    radius: String(WEBCAM_DETAIL_RADIUS_KM),
    limit: '8',
    lang: i18n.locale || 'it',
  });
  try {
    const payload = await fetchJson(`api/webcam.php?${params.toString()}`, { signal: controller.signal });
    const html = renderWebcamBox(payload);
    target.innerHTML = html;
    target.hidden = !html;
  } catch (error) {
    if (error.name === 'AbortError') return;
    console.warn('Webcam non disponibile', error);
    target.innerHTML = '';
    target.hidden = true;
  } finally {
    state.webcamAbortControllers.delete(place.id);
  }
}

async function togglePlaceDetail(place, container, button, labels = {}) {
  if (!container || !button) return;
  const openKey = labels.openKey || 'detail.open';
  const closeKey = labels.closeKey || 'detail.close';
  const openFallback = labels.openFallback || 'Orari';
  const closeFallback = labels.closeFallback || 'Chiudi';
  if (!container.hidden) {
    const pending = state.detailAbortControllers.get(place.id);
    if (pending) pending.abort();
    state.detailAbortControllers.delete(place.id);
    reliefReturnController.cancelWithin(container);
    container.hidden = true;
    setToggleButton(button, false, openKey, closeKey, openFallback, closeFallback);
    return;
  }

  const existingAbort = state.detailAbortControllers.get(place.id);
  if (existingAbort) existingAbort.abort();
  const controller = new AbortController();
  state.detailAbortControllers.set(place.id, controller);

  container.hidden = false;
  container.innerHTML = `<p>${escapeHtml(t('detail.loading', {}, 'Caricamento orari...'))}</p>`;
  setToggleButton(button, true, openKey, closeKey, openFallback, closeFallback);

  const params = new URLSearchParams({
    lat: String(place.lat),
    lon: String(place.lon),
    name: place.name || '',
    hours: '24',
  });

  try {
    const detail = (place.id?.startsWith('start:') && (originWeather.get(place)?.cache !== 'offline' || !navigator.onLine) && originWeather.get(place)) || await fetchJson(`api/place-detail.php?${params.toString()}`, {
      signal: controller.signal,
    });
    if (controller.signal.aborted || container.hidden || !container.isConnected) return;
    const firstHour = Array.isArray(detail?.hourly) ? detail.hourly[0] : null;
    const detailPlace = firstHour ? { ...place, ...firstHour } : place;
    container.innerHTML = `
      <p class="detail-outdoor-summary">${outdoorCardHtml(detailPlace)}</p>
      <p><strong>${escapeHtml(t('detail.nextHours', {}, 'Prossime ore'))}</strong>${['stale','offline'].includes(detail.cache) ? ` · ${escapeHtml(t('summary.staleSuffix', {}, 'cache scaduta'))}` : ''}</p>
      ${renderDetailDots(detail)}
      ${renderDetailRows(detail)}
      <div class="relief-return-target" aria-live="polite" hidden></div>
      <div class="webcam-target" aria-live="polite" hidden></div>
    `;
    attachDetailDotInteractions(container);
    reliefReturnController.load({
      place,
      detail,
      target: container.querySelector('.relief-return-target'),
    });
    if (detail.cache !== 'offline' && navigator.onLine) loadWebcamForPlace(place, container);
  } catch (error) {
    if (error.name === 'AbortError') return;
    container.innerHTML = `<p class="detail-error">${escapeHtml(error.message)}</p>`;
  } finally {
    if (state.detailAbortControllers.get(place.id) === controller) {
      state.detailAbortControllers.delete(place.id);
    }
  }
}



function localityTimelineKey(locality = {}) {
  const id = String(locality.id || '').trim();
  if (id) return id;
  const lat = Number(locality.lat);
  const lon = Number(locality.lon);
  return Number.isFinite(lat) && Number.isFinite(lon)
    ? `${lat.toFixed(5)}:${lon.toFixed(5)}`
    : String(locality.name || 'locality');
}

function localityTimelineButtonLabel(button, expanded) {
  if (!button) return;
  const name = button.dataset.timelineName || '';
  button.textContent = t('localities.timelineButton', {}, 'Andamento 24h');
  button.classList.toggle('active', expanded);
  button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
  button.setAttribute('aria-label', expanded
    ? t('localities.timelineCloseAria', { name }, `Nascondi l'andamento delle prossime 24 ore per ${name}`)
    : t('localities.timelineOpenAria', { name }, `Mostra l'andamento delle prossime 24 ore per ${name}`));
}

function closeLocalityTimelines(root = document, exceptKey = null) {
  const panels = Array.from(root.querySelectorAll?.('.locality-timeline-panel') || []);
  panels.forEach((panel) => {
    const row = panel.closest('.locality-row');
    const button = row?.querySelector('.locality-timeline-btn');
    const key = button?.dataset.timelineKey || '';
    if (exceptKey && key === exceptKey) return;
    reliefReturnController.cancelWithin(panel);
    panel.hidden = true;
    localityTimelineButtonLabel(button, false);
    const controller = state.localityTimelineAbortControllers.get(key);
    if (controller) controller.abort();
    state.localityTimelineAbortControllers.delete(key);
    if (state.openLocalityTimelineKey === key) state.openLocalityTimelineKey = null;
  });
}

function renderLocalityTimeline(detail, localityName = '') {
  const rows = Array.isArray(detail?.hourly) ? detail.hourly.slice(0, 24) : [];
  if (!rows.length) {
    return `<p class="locality-timeline-error">${escapeHtml(t('localities.timelineEmpty', {}, 'Andamento orario non disponibile.'))}</p>`;
  }
  const goodHours = rows.filter((row) => Number(row?.thom) < OUTDOOR_GOOD_THOM_THRESHOLD).length;
  const firstLabel = (() => {
    const row = rows[0] || {};
    const thom = Number(row.thom);
    const score = Number(row.comfortScore);
    return t('localities.timelineDotLabel', {
      time: formatHourOnly(row.time),
      temp: formatTemperatureC(row.tempC),
      thom: Number.isFinite(thom) ? thom.toFixed(1) : '—',
      score: Number.isFinite(score) ? String(Math.round(score)) : '—',
      status: detailDotStatusLabel(thom),
    }, `${formatHourOnly(row.time)} · ${formatTemperatureC(row.tempC)} · Thom ${Number.isFinite(thom) ? thom.toFixed(1) : '—'} · Score ${Number.isFinite(score) ? Math.round(score) : '—'} · ${detailDotStatusLabel(thom)}`);
  })();
  const labels = [];
  const labelEvery = Math.max(1, Math.ceil(rows.length / 8));
  const dots = rows.map((row, index) => {
    const thom = Number(row?.thom);
    const score = Number(row?.comfortScore);
    const time = formatHourOnly(row?.time);
    const temp = formatTemperatureC(row?.tempC);
    const thomText = Number.isFinite(thom) ? thom.toFixed(1) : '—';
    const scoreText = Number.isFinite(score) ? String(Math.round(score)) : '—';
    const status = detailDotStatusLabel(thom);
    const label = t('localities.timelineDotLabel', {
      time,
      temp,
      thom: thomText,
      score: scoreText,
      status,
    }, `${time} · ${temp} · Thom ${thomText} · Score ${scoreText} · ${status}`);
    if (index % labelEvery === 0) {
      labels.push(`<span style="grid-column:${index + 1}">${escapeHtml(time.slice(0, 2))}</span>`);
    }
    return `<button class="detail-dot locality-hour-dot dot-${escapeHtml(detailDotClass(thom))}${index === 0 ? ' active' : ''}" type="button" title="${escapeHtml(label)}" aria-label="${escapeHtml(label)}" aria-pressed="${index === 0 ? 'true' : 'false'}" data-dot-label="${escapeHtml(label)}"><span class="sr-only">${escapeHtml(label)}</span></button>`;
  }).join('');
  return `
    <div class="locality-timeline" aria-label="${escapeHtml(t('localities.timelineAria', { name: localityName }, `Andamento delle prossime 24 ore per ${localityName}`))}">
      <div class="locality-timeline-head">
        <strong>${escapeHtml(t('localities.timelineTitle', {}, 'Andamento 24h'))}</strong>
        <span>${escapeHtml(t('localities.timelineSummary', { hours: goodHours }, `${goodHours} ore buone nelle prossime 24h`))}</span>
      </div>
      <div class="detail-dots locality-timeline-dots" aria-label="${escapeHtml(t('detail.dotsAria', {}, 'Andamento Thom ora per ora'))}">
        <div class="detail-dot-labels" style="grid-template-columns: repeat(${rows.length}, minmax(0, 1fr));">${labels.join('')}</div>
        <div class="detail-dot-track" style="grid-template-columns: repeat(${rows.length}, minmax(6px, 1fr));">${dots}</div>
      </div>
      <p class="locality-timeline-feedback" aria-live="polite">${escapeHtml(firstLabel)}</p>
      <div class="relief-return-target" aria-live="polite" hidden></div>
    </div>`;
}

function attachLocalityTimelineInteractions(panel) {
  const feedback = panel?.querySelector('.locality-timeline-feedback');
  const dots = Array.from(panel?.querySelectorAll('.locality-hour-dot') || []);
  if (!feedback || !dots.length) return;
  dots.forEach((dot) => {
    dot.addEventListener('click', () => {
      dots.forEach((item) => {
        item.classList.remove('active');
        item.setAttribute('aria-pressed', 'false');
      });
      dot.classList.add('active');
      dot.setAttribute('aria-pressed', 'true');
      feedback.textContent = dot.dataset.dotLabel || dot.getAttribute('aria-label') || '';
    });
  });
}

async function toggleLocalityTimeline(button) {
  const row = button?.closest('.locality-row');
  const panel = row?.querySelector('.locality-timeline-panel');
  if (!button || !panel) return;
  const key = button.dataset.timelineKey || '';
  const name = button.dataset.timelineName || '';

  if (!panel.hidden) {
    closeLocalityTimelines(row);
    return;
  }

  closeLocalityTimelines(document, key);
  state.openLocalityTimelineKey = key;
  panel.hidden = false;
  localityTimelineButtonLabel(button, true);

  const cached = state.localityTimelineCache.get(key);
  if (cached) {
    panel.innerHTML = renderLocalityTimeline(cached, name);
    attachLocalityTimelineInteractions(panel);
    reliefReturnController.load({
      place: {
        id: key,
        name,
        lat: Number(button.dataset.timelineLat),
        lon: Number(button.dataset.timelineLon),
      },
      detail: cached,
      target: panel.querySelector('.relief-return-target'),
    });
    return;
  }

  const previous = state.localityTimelineAbortControllers.get(key);
  if (previous) previous.abort();
  const controller = new AbortController();
  state.localityTimelineAbortControllers.set(key, controller);
  panel.innerHTML = `<p class="locality-timeline-loading">${escapeHtml(t('localities.timelineLoading', {}, 'Carico l’andamento delle prossime 24 ore...'))}</p>`;

  const params = new URLSearchParams({
    lat: button.dataset.timelineLat || '',
    lon: button.dataset.timelineLon || '',
    name,
    hours: '24',
  });

  try {
    const detail = await fetchJson(`api/place-detail.php?${params.toString()}`, { signal: controller.signal });
    state.localityTimelineCache.set(key, detail);
    if (!panel.isConnected || state.openLocalityTimelineKey !== key) return;
    panel.innerHTML = renderLocalityTimeline(detail, name);
    attachLocalityTimelineInteractions(panel);
    reliefReturnController.load({
      place: {
        id: key,
        name,
        lat: Number(button.dataset.timelineLat),
        lon: Number(button.dataset.timelineLon),
      },
      detail,
      target: panel.querySelector('.relief-return-target'),
    });
  } catch (error) {
    if (error.name === 'AbortError') return;
    if (!panel.isConnected) return;
    panel.innerHTML = `<p class="locality-timeline-error">${escapeHtml(t('localities.timelineError', {}, 'Impossibile caricare l’andamento 24h.'))}</p>`;
  } finally {
    if (state.localityTimelineAbortControllers.get(key) === controller) {
      state.localityTimelineAbortControllers.delete(key);
    }
  }
}

function wireLocalityTimelineButtons(container) {
  Array.from(container?.querySelectorAll('.locality-timeline-btn') || []).forEach((button) => {
    localityTimelineButtonLabel(button, false);
    button.addEventListener('click', (event) => {
      event.preventDefault();
      event.stopPropagation();
      toggleLocalityTimeline(button);
    });
  });
}

function localityStatIndexes(rows = [], mode = 'all') {
  const indexed = rows.map((loc, index) => ({ loc, index }));
  const byDistance = [...indexed].sort((a, b) => Number(a.loc.distanceKm ?? Infinity) - Number(b.loc.distanceKm ?? Infinity));

  if (mode === 'best-24h') {
    const byScore = [...indexed].sort((a, b) => Number(b.loc.best24hScore ?? -Infinity) - Number(a.loc.best24hScore ?? -Infinity));
    const byGoodHours = [...indexed].sort((a, b) => Number(b.loc.goodHours24h ?? -Infinity) - Number(a.loc.goodHours24h ?? -Infinity));
    const byStability = [...indexed].sort((a, b) => Number(b.loc.worstComfortScore24h ?? -Infinity) - Number(a.loc.worstComfortScore24h ?? -Infinity));
    return {
      best: byScore[0]?.index,
      goodHours: byGoodHours[0]?.index,
      stable: byStability[0]?.index,
      closest: byDistance[0]?.index,
    };
  }

  const byScore = [...indexed].sort((a, b) => Number(b.loc.comfortScore ?? b.loc.heatResilienceScore ?? -Infinity) - Number(a.loc.comfortScore ?? a.loc.heatResilienceScore ?? -Infinity));
  const byTemp = [...indexed].sort((a, b) => Number(a.loc.tempC ?? Infinity) - Number(b.loc.tempC ?? Infinity));
  const byElevation = [...indexed].sort((a, b) => Number(b.loc.elevation ?? -Infinity) - Number(a.loc.elevation ?? -Infinity));
  return {
    best: byScore[0]?.index,
    coolest: byTemp[0]?.index,
    closest: byDistance[0]?.index,
    highest: byElevation[0]?.index,
  };
}

function localityBadgesFor(index, statIndexes = {}, mode = 'all') {
  const badges = [];
  if (mode === 'best-24h') {
    if (index === statIndexes.best) badges.push(t('localities.badgeBest24h', {}, 'Migliore 24h'));
    if (index === statIndexes.goodHours) badges.push(t('localities.badgeGoodHours', {}, 'Più ore buone'));
    if (index === statIndexes.stable) badges.push(t('localities.badgeStable', {}, 'Più stabile'));
    if (index === statIndexes.closest) badges.push(t('localities.badgeClosest', {}, 'Più vicina'));
    return [...new Set(badges)].slice(0, 2);
  }

  if (index === statIndexes.best) badges.push(t(mode === 'good-now' ? 'localities.badgeBestNow' : 'localities.badgeBest', {}, mode === 'good-now' ? 'Migliore ora' : 'Migliore scelta'));
  if (index === statIndexes.coolest) badges.push(t('localities.badgeCoolest', {}, 'Più fresca'));
  if (index === statIndexes.closest) badges.push(t('localities.badgeClosest', {}, 'Più vicina'));
  if (index === statIndexes.highest) badges.push(t('localities.badgeHighest', {}, 'Quota più alta'));
  return [...new Set(badges)].slice(0, 2);
}

function localityModeCopy(mode = 'all') {
  if (mode === 'best-24h') {
    return {
      title: t('localities.titleBest24h', {}, 'Frazioni migliori nelle 24h'),
      note: t('localities.noteBest24h', {}, 'Mostro solo frazioni con uno score 24h uguale o migliore del comune, ordinate per stabilità nelle prossime 24 ore.'),
      emptyTitle: t('localities.emptyBest24hTitle', {}, 'Nessuna frazione migliore nelle 24h'),
      emptyText: t('localities.emptyBest24hText', {}, 'Ho trovato frazioni nel comune, ma nessuna ha uno score 24h uguale o migliore del comune selezionato.'),
      emptyHint: t('localities.emptyBest24hHint', {}, 'La classifica considera comfort medio, ore buone e ora peggiore delle prossime 24 ore.'),
    };
  }
  if (mode === 'good-now') {
    return {
      title: t('localities.titleGoodNow', {}, 'Frazioni buone ora'),
      note: t('localities.noteGoodNow', {}, 'Mostro solo frazioni buone in questo momento e almeno pari al comune selezionato.'),
      emptyTitle: t('localities.emptyGoodNowTitle', {}, 'Nessuna frazione buona ora'),
      emptyText: t('localities.emptyGoodNowText', {}, 'Ho trovato frazioni nel comune, ma nessuna è buona ora e almeno pari al comune selezionato.'),
      emptyHint: t('localities.emptyGoodNowHint', {}, 'Prova più tardi o confronta un comune vicino: le condizioni possono cambiare rapidamente.'),
    };
  }
  return {
    title: t('localities.titleAll', {}, 'Frazioni uguali o migliori ora'),
    note: t('localities.noteAll', {}, 'Mostro solo frazioni uguali o migliori del comune selezionato con il meteo attuale.'),
    emptyTitle: t('localities.emptyNotBetterTitle', {}, 'Nessuna frazione migliore'),
    emptyText: t('localities.emptyNotBetterText', {}, 'Ho trovato frazioni nel comune, ma nessuna è uguale o migliore del comune selezionato con il meteo attuale.'),
    emptyHint: t('localities.emptyNotBetterHint', {}, 'Prova un comune vicino o ricontrolla più tardi: vento, umidità e nuvolosità possono cambiare.'),
  };
}

function renderLocalityRows(payload) {
  const rows = Array.isArray(payload?.localities) ? payload.localities : [];
  const scope = t('localities.scope', {}, payload?.meta?.scopeLabel || 'nel comune');
  const mode = payload?.meta?.mode || state.rankingFilter || 'all';
  const copy = localityModeCopy(mode);

  if (!rows.length) {
    const reason = payload?.meta?.reason || '';
    const noOsmPlaces = reason === 'no_osm_places';
    const emptyTitle = noOsmPlaces ? t('localities.emptyTitle', {}, 'Nessuna località trovata') : copy.emptyTitle;
    const emptyText = noOsmPlaces ? t('localities.emptyText', {}, 'OSM non contiene zone o località mappate per questo comune.') : copy.emptyText;
    const emptyHint = noOsmPlaces ? t('localities.emptyHint', {}, 'Prova un comune vicino: alcune zone/località non sono ancora mappate in OpenStreetMap.') : copy.emptyHint;
    return `
      <div class="localities-empty">
        <div class="localities-head">
          <strong>${escapeHtml(emptyTitle)}</strong>
          <span>${escapeHtml(scope)}</span>
        </div>
        <p class="localities-note">${escapeHtml(emptyText)}</p>
        <p class="localities-note localities-hint">${escapeHtml(emptyHint)}</p>
      </div>
    `;
  }

  const freshness = payload?.meta?.dataFreshness === 'stale'
    ? ` · ${t('summary.staleSuffix', {}, 'cache scaduta')}`
    : '';
  const statIndexes = localityStatIndexes(rows, mode);

  return `
    <div class="localities-head">
      <strong>${escapeHtml(copy.title)}</strong>
      <span>${escapeHtml(scope)}${escapeHtml(freshness)}</span>
    </div>
    <p class="localities-note">${escapeHtml(copy.note)}</p>
    <div class="locality-list">
      ${rows.map((loc, index) => {
        const currentScore = Number(loc.comfortScore ?? loc.heatResilienceScore);
        const score = mode === 'best-24h' ? Number(loc.best24hScore) : currentScore;
        const thom = Number(loc.thom);
        const temp = Number(loc.tempC);
        const elevation = formatElevation(loc.elevation);
        const distance = Number.isFinite(Number(loc.distanceKm)) ? t('localities.distanceFromCenter', { distance: formatDistanceKm(loc.distanceKm) }, '{distance} dal centro') : '';
        const scoreText = Number.isFinite(score) ? String(Math.round(score)) : '—';
        const scorePeriod = mode === 'best-24h'
          ? t('ranking.best24hBadge', {}, '24h')
          : t('localities.scoreNow', {}, 'Ora');
        const thomText = Number.isFinite(thom) ? thom.toFixed(1) : '—';
        const badges = localityBadgesFor(index, statIndexes, mode);
        const badgeHtml = badges.length
          ? `<div class="locality-badges">${badges.map((badge) => `<span>${escapeHtml(badge)}</span>`).join('')}</div>`
          : '';
        const goodHours = Number(loc.goodHours24h);
        const avgThom24h = Number(loc.avgThom24h);
        const forecastParts = mode === 'best-24h'
          ? [
              Number.isFinite(goodHours) ? t('localities.goodHours24h', { hours: Math.round(goodHours) }, '{hours}h buone') : '',
              Number.isFinite(avgThom24h) ? t('localities.avgThom24h', { thom: avgThom24h.toFixed(1) }, 'Thom medio {thom}') : '',
            ].filter(Boolean)
          : [];
        const timelineKey = localityTimelineKey(loc);
        const explanationHtml = scoreExplainerHtml(loc, mode, 'locality-score-explainer');
        const locationParts = [
          distance ? `<span><span aria-hidden="true">📍</span> ${escapeHtml(distance)}</span>` : '',
          elevation ? `<span><span aria-hidden="true">⛰️</span> ${escapeHtml(t('localities.elevationFull', { elevation }, 'Quota {elevation}'))}</span>` : '',
        ].filter(Boolean).join('');
        return `
          <article class="locality-row level-${escapeHtml(comfortClass(score))}">
            <div class="locality-card-head">
              <div class="locality-rank">${escapeHtml(t('ranking.rank', { rank: index + 1 }, `#${index + 1}`))}</div>
              <div class="locality-main"><h4>${escapeHtml(loc.name || '—')}</h4></div>
              <div class="locality-score"><strong>${escapeHtml(scoreText)}</strong><span>${escapeHtml(scorePeriod)}</span></div>
            </div>
            ${badgeHtml}
            <div class="locality-info">
              ${locationParts ? `<p class="locality-location-line">${locationParts}</p>` : ''}
              <p class="locality-climate-line">
                <span><span aria-hidden="true">🌡️</span> ${escapeHtml(formatTemperatureC(temp))}</span>
                <span>Thom ${escapeHtml(thomText)}</span>
                <span><span aria-hidden="true">💨</span> ${escapeHtml(formatWindSpeed(loc.windSpeed))}</span>
              </p>
              ${forecastParts.length ? `<p class="locality-forecast-line"><span aria-hidden="true">◷</span> ${escapeHtml(forecastParts.join(' · '))}</p>` : ''}
              <p class="locality-weather-line"><span aria-hidden="true">${escapeHtml(weatherIconForCode(loc.weatherCode))}</span><span>${escapeHtml(weatherDescription(loc))}</span></p>
            </div>
            ${explanationHtml}
            <div class="locality-actions">
              <button class="locality-timeline-btn" type="button" data-timeline-key="${escapeHtml(timelineKey)}" data-timeline-name="${escapeHtml(loc.name || '')}" data-timeline-lat="${escapeHtml(String(loc.lat ?? ''))}" data-timeline-lon="${escapeHtml(String(loc.lon ?? ''))}" aria-expanded="false">${escapeHtml(t('localities.timelineButton', {}, 'Andamento 24h'))}</button>
              ${navigationButtonHtml(loc, 'locality-nav-btn')}
            </div>
            <div class="locality-timeline-panel" hidden></div>
          </article>
        `;
      }).join('')}
    </div>
  `;
}



let exceptionalLocalitiesController = null;

function getExceptionalLocalitiesController() {
  if (exceptionalLocalitiesController) return exceptionalLocalitiesController;
  exceptionalLocalitiesController = createExceptionalLocalitiesController({
    container: els.exceptionalLocalities,
    t,
    primaryRanking,
    getMode: () => state.rankingFilter,
    getRadius: () => state.radiusKm,
    getRenderedFromStorage: () => state.lastRenderFromStorage,
    closeTimelines: closeLocalityTimelines,
    wireTimelineButtons: wireLocalityTimelineButtons,
    fetchJson,
    isValidCoordinate: isValidPublicCoordinate,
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
    defaultRadiusKm: DEFAULT_RADIUS_KM,
    minimumScoreDelta: 10,
  });
  return exceptionalLocalitiesController;
}

function hideExceptionalLocalities() {
  getExceptionalLocalitiesController().hide();
}

async function loadExceptionalLocalities(payload) {
  return getExceptionalLocalitiesController().load(payload);
}

async function toggleLocalities(place, container, button) {
  if (!container || !button) return;
  const placeId = placeMapId(place);
  if (!container.hidden) {
    closeLocalityTimelines(container);
    container.hidden = true;
    const pending = state.localitiesAbortControllers.get(place.id);
    if (pending) pending.abort();
    if (state.openLocalitiesPlaceId === placeId) state.openLocalitiesPlaceId = null;
    setToggleButton(button, false, 'localities.open', 'localities.close', 'Frazioni', 'Chiudi');
    return;
  }
  state.openLocalitiesPlaceId = placeId;

  const existingAbort = state.localitiesAbortControllers.get(place.id);
  if (existingAbort) existingAbort.abort();
  const controller = new AbortController();
  state.localitiesAbortControllers.set(place.id, controller);

  container.hidden = false;
  container.innerHTML = `<p>${escapeHtml(t('localities.loading', {}, 'Cerco zone fresche nel comune...'))}</p>`;
  setToggleButton(button, true, 'localities.open', 'localities.close', 'Frazioni', 'Chiudi');

  const params = new URLSearchParams({
    lat: String(place.lat),
    lon: String(place.lon),
    name: place.name || '',
    osmId: place.id || '',
    mode: state.rankingFilter,
  });

  const centerParams = {
    centerTempC: place.tempC,
    centerThom: place.thom,
    centerComfortScore: place.comfortScore ?? place.heatResilienceScore,
    centerElevation: place.elevation,
    centerBest24hScore: best24hScore(place),
  };
  Object.entries(centerParams).forEach(([key, value]) => {
    const numeric = Number(value);
    if (Number.isFinite(numeric)) params.set(key, String(numeric));
  });

  try {
    const payload = await fetchJson(`api/localities.php?${params.toString()}`, {
      signal: controller.signal,
    });
    container.dataset.localitiesMode = payload?.meta?.mode || state.rankingFilter;
    container.innerHTML = renderLocalityRows(payload);
    wireLocalityTimelineButtons(container);
  } catch (error) {
    if (error.name === 'AbortError') return;
    container.innerHTML = `<p class="detail-error">${escapeHtml(error.message)}</p>`;
  } finally {
    if (state.localitiesAbortControllers.get(place.id) === controller) {
      state.localitiesAbortControllers.delete(place.id);
    }
  }
}

function updateRankingFilterButtons() {
  const buttons = [els.rankingAllBtn, els.rankingGoodNowBtn, els.rankingAlwaysBtn].filter(Boolean);
  buttons.forEach((button) => {
    const active = button.dataset.rankingFilter === state.rankingFilter;
    button.classList.toggle('active', active);
    button.setAttribute('aria-pressed', active ? 'true' : 'false');
  });
  if (els.rankingFilterNote) {
    const isBest24h = state.rankingFilter === 'best-24h';
    els.rankingFilterNote.hidden = !isBest24h;
    if (isBest24h) {
      els.rankingFilterNote.textContent = t('ranking.best24hNote', {}, 'Luoghi ordinati per comfort più stabile nelle prossime 24 ore.');
    }
  }
}

function filteredRanking(ranking) {
  if (state.rankingFilter === 'good-now') return ranking.filter(isGoodNow);
  if (state.rankingFilter === 'best-24h') return best24hRanking(ranking);
  return ranking;
}

function precipitationRiskScore(place = {}, hours = 3) {
  const code = Number(place.weatherCode);
  let risk = 0;

  if (Number.isFinite(code)) {
    if (code >= 95) risk = Math.max(risk, 95);
    else if ((code >= 80 && code <= 82) || (code >= 61 && code <= 67)) risk = Math.max(risk, 70);
    else if (code >= 51 && code <= 57) risk = Math.max(risk, 55);
    else if ((code >= 71 && code <= 77) || code === 85 || code === 86) risk = Math.max(risk, 45);
  }

  const precipitation = Number(place.precipitation);
  if (Number.isFinite(precipitation) && precipitation > 0) {
    risk = Math.max(risk, Math.min(95, 55 + precipitation * 18));
  }

  const windowHours = Math.max(1, Math.min(24, Number(hours) || 3));
  const hourly = Array.isArray(place.hourly) ? place.hourly.slice(0, windowHours) : [];
  hourly.forEach((row) => {
    const probability = Number(row?.precipitationProbability);
    if (Number.isFinite(probability)) risk = Math.max(risk, probability);
    const amount = Number(row?.precipitation);
    if (Number.isFinite(amount) && amount > 0) risk = Math.max(risk, Math.min(95, 50 + amount * 16));
    const hourlyCode = Number(row?.weatherCode);
    if (Number.isFinite(hourlyCode) && hourlyCode >= 95) risk = Math.max(risk, 95);
  });

  return Math.round(Math.max(0, Math.min(100, risk)));
}

function activePrecipitationRiskScore(place = {}) {
  return precipitationRiskScore(place, state.rankingFilter === 'best-24h' ? 24 : 3);
}

function usefulAlternativeScore(place = {}) {
  const score = activeCriterionScore(place);
  const distance = Number(place.distanceKm ?? 999);
  if (state.rankingFilter === 'best-24h') {
    const goodHours = countGoodHours(place);
    const worstPenalty = Math.max(0, 60 - score) * 0.25;
    return score + (goodHours * 0.08) - worstPenalty - (distance * 0.05);
  }
  const thom = Number(place.thom ?? 99);
  return score - (Math.max(0, thom - 24) * 1.8) - (distance * 0.05);
}

function topUsefulAlternatives(items, limit = 3) {
  const seen = new Set();
  const rows = [];
  items.forEach((place) => {
    const id = placeMapId(place);
    if (!id || seen.has(id)) return;
    seen.add(id);
    rows.push(place);
  });
  return rows.slice(0, limit);
}

function usefulAlternativesCriterionText() {
  if (state.rankingFilter === 'best-24h') {
    return t('usefulAlternatives.criterionBest24h', {}, 'Confronto basato sul comfort delle prossime 24 ore.');
  }
  if (state.rankingFilter === 'good-now') {
    return t('usefulAlternatives.criterionGoodNow', {}, 'Confronto basato sulle condizioni di questo momento.');
  }
  return t('usefulAlternatives.criterionAll', {}, 'Confronto basato sulle condizioni attuali.');
}

function buildUsefulAlternatives(payload, visibleRanking) {
  const ranking = primaryRanking(payload);
  if (!ranking.length) return null;

  const activeRanking = state.rankingFilter === 'best-24h'
    ? best24hRanking(ranking)
    : [...visibleRanking];

  if (state.rankingFilter === 'good-now' && visibleRanking.length === 0) {
    const items = topUsefulAlternatives(
      [...ranking].sort((a, b) => usefulAlternativeScore(b) - usefulAlternativeScore(a)),
      3
    );
    if (items.length) {
      return {
        type: 'no-good-now',
        title: t('usefulAlternatives.noGoodTitle', {}, 'Nessun posto davvero buono ora'),
        text: t('usefulAlternatives.noGoodText', {}, 'Puoi valutare questi posti meno critici nei dintorni.'),
        criterion: usefulAlternativesCriterionText(),
        items,
      };
    }
  }

  const rainReferencePool = state.rankingFilter === 'best-24h'
    ? activeRanking.filter((place) => activeCriterionScore(place) >= 60).slice(0, 6)
    : (state.rankingFilter === 'good-now' ? visibleRanking : ranking.filter(isGoodNow));

  const riskyPlaces = rainReferencePool
    .map((place) => ({ place, risk: activePrecipitationRiskScore(place) }))
    .filter((item) => item.risk >= 45)
    .sort((a, b) => b.risk - a.risk);

  if (riskyPlaces.length) {
    const referenceRisk = riskyPlaces[0].risk;
    const referenceScore = Math.max(...riskyPlaces.map((item) => activeCriterionScore(item.place)));
    const riskyIds = new Set(riskyPlaces.map((item) => placeMapId(item.place)));
    const safer = ranking
      .filter((place) => !riskyIds.has(placeMapId(place)))
      .map((place) => ({
        place,
        risk: activePrecipitationRiskScore(place),
        score: activeCriterionScore(place),
      }))
      .filter((item) => item.risk <= referenceRisk - 25)
      .filter((item) => item.score >= Math.max(45, referenceScore - 18))
      .filter((item) => state.rankingFilter !== 'good-now' || isGoodNow(item.place))
      .sort((a, b) => (a.risk - b.risk)
        || (b.score - a.score)
        || (Number(a.place.distanceKm ?? 999) - Number(b.place.distanceKm ?? 999)));
    const items = topUsefulAlternatives(safer.map((item) => item.place), 3);
    if (items.length) {
      return {
        type: 'less-rain',
        title: state.rankingFilter === 'best-24h'
          ? t('usefulAlternatives.lessRainTitle24h', {}, 'Alternative più asciutte nelle 24h')
          : t('usefulAlternatives.lessRainTitle', {}, 'Alternative con meno pioggia'),
        text: state.rankingFilter === 'best-24h'
          ? t('usefulAlternatives.lessRainText24h', {}, 'Queste località mantengono un comfort 24h competitivo con un rischio pioggia significativamente più basso.')
          : t('usefulAlternatives.lessRainText', {}, 'Alcuni posti buoni hanno rischio pioggia o temporali: questi sono più asciutti e ancora valutabili.'),
        criterion: usefulAlternativesCriterionText(),
        items,
      };
    }
  }

  const top = activeRanking[0];
  const topDistance = Number(top?.distanceKm);
  if (top && Number.isFinite(topDistance) && topDistance >= 45) {
    const topScore = activeCriterionScore(top);
    const nearLimit = Math.min(35, Math.max(18, topDistance * 0.62));
    const closer = ranking
      .filter((place) => placeMapId(place) !== placeMapId(top))
      .filter((place) => Number(place.distanceKm) <= nearLimit)
      .filter((place) => activeCriterionScore(place) >= Math.max(45, topScore - 18))
      .filter((place) => state.rankingFilter !== 'good-now' || isGoodNow(place))
      .sort((a, b) => (Number(a.distanceKm ?? 999) - Number(b.distanceKm ?? 999))
        || (activeCriterionScore(b) - activeCriterionScore(a)));
    const items = topUsefulAlternatives(closer, 3);
    if (items.length) {
      return {
        type: 'closer',
        title: state.rankingFilter === 'best-24h'
          ? t('usefulAlternatives.closerTitle24h', {}, 'Più vicini nelle prossime 24h')
          : t('usefulAlternatives.closerTitle', {}, 'Più vicini, anche se meno freschi'),
        text: state.rankingFilter === 'best-24h'
          ? t('usefulAlternatives.closerText24h', {}, 'Il miglior risultato 24h è lontano: queste opzioni sono più vicine e mantengono un comfort ancora competitivo.')
          : t('usefulAlternatives.closerText', {}, 'Il miglior posto è lontano: queste opzioni sono più vicine e restano ragionevoli.'),
        criterion: usefulAlternativesCriterionText(),
        items,
      };
    }
  }

  return null;
}

function usefulAlternativeMeta(place = {}, type = '') {
  const parts = [];
  const distance = Number(place.distanceKm);
  if (Number.isFinite(distance)) parts.push(t('usefulAlternatives.distance', { distance: distance.toFixed(1) }, '{distance} km'));

  const score = activeCriterionScore(place);
  if (Number.isFinite(score)) {
    parts.push(state.rankingFilter === 'best-24h'
      ? t('usefulAlternatives.score24h', { score: Math.round(score) }, `Score 24h ${Math.round(score)}`)
      : t('comfort.shortScore', { score: Math.round(score) }, `Score ${Math.round(score)}`));
  }

  if (state.rankingFilter === 'best-24h') {
    parts.push(t('usefulAlternatives.goodHours24h', { hours: countGoodHours(place) }, `${countGoodHours(place)}h buone`));
  } else {
    const thom = Number(place.thom);
    if (Number.isFinite(thom)) parts.push(`Thom ${thom.toFixed(1)}`);
  }

  if (type === 'less-rain') {
    const risk = activePrecipitationRiskScore(place);
    parts.push(state.rankingFilter === 'best-24h'
      ? t('usefulAlternatives.rainRisk24h', { risk }, `${risk}% pioggia nelle 24h`)
      : t('usefulAlternatives.rainRisk', { risk }, '{risk}% pioggia'));
  }

  return parts.join(' · ');
}

function usefulAlternativeRowHtml(place, index, type) {
  const id = placeMapId(place);
  const lat = Number(place.lat);
  const lon = Number(place.lon);
  const title = t('map.showOnMapFor', { name: place.name }, `Apri ${place.name} sulla mappa`);
  const cardButton = mapCardButtonHtml(place, 'useful-alt-card');
  const mapButton = isValidPublicCoordinate(lat, lon)
    ? `<button class="map-link-btn alt-map-btn" type="button" data-map-place-id="${escapeHtml(id)}" data-map-lat="${escapeHtml(lat.toFixed(6))}" data-map-lon="${escapeHtml(lon.toFixed(6))}" data-map-name="${escapeHtml(place.name || '')}" title="${escapeHtml(title)}" aria-label="${escapeHtml(title)}">${escapeHtml(t('map.showOnMap', {}, 'Mappa'))}</button>`
    : '';

  return `
    <article class="useful-alt-row" data-place-id="${escapeHtml(id)}">
      <span class="useful-alt-rank">#${index + 1}</span>
      <span class="useful-alt-main">
        <strong>${escapeHtml(place.name || '—')}</strong>
        <small>${escapeHtml(usefulAlternativeMeta(place, type))}</small>
      </span>
      <span class="useful-alt-actions">
        ${cardButton}
        ${mapButton}
        ${navigationButtonHtml(place, 'useful-alt-nav')}
      </span>
    </article>`;
}

function renderUsefulAlternatives(payload, visibleRanking = []) {
  if (!els.usefulAlternatives) return;
  const alternative = buildUsefulAlternatives(payload, visibleRanking);
  if (!alternative || !alternative.items?.length) {
    els.usefulAlternatives.hidden = true;
    els.usefulAlternatives.innerHTML = '';
    return;
  }

  els.usefulAlternatives.hidden = false;
  els.usefulAlternatives.innerHTML = `
    <div class="useful-alt-head">
      <p class="eyebrow">${escapeHtml(t('usefulAlternatives.eyebrow', {}, 'Alternative utili'))}</p>
      <h3>${escapeHtml(alternative.title)}</h3>
      <p>${escapeHtml(alternative.text)}</p>
      <p class="useful-alt-criterion">${escapeHtml(alternative.criterion || usefulAlternativesCriterionText())}</p>
    </div>
    <div class="useful-alt-list">
      ${alternative.items.map((place, index) => usefulAlternativeRowHtml(place, index, alternative.type)).join('')}
    </div>`;
}


function updatePlaceCardBadge(node, place, score, displayScore) {
  const badge = node.querySelector('.survival-badge');
  if (!badge) return;

  const roundedScore = Number.isFinite(displayScore) ? Math.round(displayScore) : '—';
  const band = scoreBandLabel(displayScore);
  const badgeLabel = state.rankingFilter === 'best-24h'
    ? t('ranking.best24hBadge', {}, '24h')
    : band;

  badge.classList.add(`level-${comfortClass(displayScore)}`);
  badge.innerHTML = `<span>${escapeHtml(roundedScore)}</span><small>${escapeHtml(badgeLabel)}</small>`;
  badge.setAttribute('title', t('ranking.scoreBadgeTitle', { score: roundedScore, band }, 'Indice ThomLive: {score} · {band}'));
}

function updatePlaceCardMetrics(node, place) {
  setIconMetric(
    node.querySelector('.temp'),
    '🌡️',
    formatTemperatureC(place.tempC),
    t('metrics.temperature', {}, 'Temperatura')
  );

  const thom = Number(place.thom);
  const thomText = Number.isFinite(thom) ? thom.toFixed(1) : '—';
  const thomEl = node.querySelector('.humidity');
  if (thomEl) {
    thomEl.textContent = `Thom ${thomText}`;
    thomEl.setAttribute('title', t('metrics.thom', { value: thomText }, `Indice Thom ${thomText}`));
  }

  setIconMetric(
    node.querySelector('.weather'),
    weatherIconForCode(place.weatherCode),
    weatherDescription(place),
    t('metrics.weather', {}, 'Meteo')
  );
  setIconMetric(
    node.querySelector('.wind'),
    '💨',
    formatWindSpeed(place.windSpeed),
    t('metrics.wind', {}, 'Vento')
  );
}

function updatePlaceCardOutdoor(node, place) {
  const outdoorEl = node.querySelector('.best-window');
  if (!outdoorEl) return;

  const outdoor = outdoorWindowSummary(place, place?.bestWindow);
  outdoorEl.innerHTML = outdoorCardHtml(place);
  const outdoorLabel = `${t('windows.outdoor', {}, 'Quando uscire')}: ${outdoor.cardText}`;
  outdoorEl.setAttribute('title', outdoorLabel);
  outdoorEl.setAttribute('aria-label', outdoorLabel.replace(' · ', '. '));
}

function wirePlaceCardActions(node, place, placeId) {
  const detailBtn = node.querySelector('.detail-btn');
  const detailContainer = node.querySelector('.place-detail');
  if (detailBtn && detailContainer) {
    setToggleButton(detailBtn, false, 'detail.open', 'detail.close', 'Orari', 'Chiudi');
    detailBtn.addEventListener('click', () => togglePlaceDetail(place, detailContainer, detailBtn));
  }

  const localitiesBtn = node.querySelector('.localities-btn');
  const localitiesPanel = node.querySelector('.localities-panel');
  if (localitiesBtn && localitiesPanel) {
    localitiesBtn.textContent = t('localities.open', {}, 'Frazioni');
    if (place.placeType && place.placeType !== 'municipality') {
      localitiesBtn.hidden = true;
    } else {
      localitiesBtn.addEventListener('click', () => toggleLocalities(place, localitiesPanel, localitiesBtn));
    }
  }

  setNavigationDataset(node.querySelector('.place-nav-btn'), place);
  wireMapButton(node.querySelector('.map-link-btn'), place, placeId);
}

function wireMapButton(button, place, placeId) {
  if (!button) return;

  button.textContent = t('map.showOnMap', {}, 'Mappa');
  button.dataset.mapPlaceId = placeId;
  button.dataset.mapLat = Number(place.lat).toFixed(6);
  button.dataset.mapLon = Number(place.lon).toFixed(6);
  button.dataset.mapName = place.name || '';

  const title = t('map.showOnMapFor', { name: place.name }, `Apri ${place.name} sulla mappa`);
  button.setAttribute('title', title);
  button.setAttribute('aria-label', title);

  const openThisPlace = (event) => {
    event.preventDefault();
    event.stopPropagation();
    openPlaceOnMap(placeId, place);
  };

  button.onclick = openThisPlace;
  button.addEventListener('pointerup', openThisPlace);
  button.addEventListener('click', openThisPlace);
  button.addEventListener('touchend', openThisPlace, { passive: false });
}

function renderRankingCards(payload) {
  const reopenLocalitiesId = state.openLocalitiesPlaceId;
  state.localitiesAbortControllers.forEach((controller) => controller.abort());
  state.localitiesAbortControllers.clear();
  state.localityTimelineAbortControllers.forEach((controller) => controller.abort());
  state.localityTimelineAbortControllers.clear();
  state.openLocalityTimelineKey = null;
  const ranking = primaryRanking(payload);
  const centerPlace = findCenterPlace(payload, ranking);
  const visibleRanking = filteredRanking(ranking);
  updateRankingFilterButtons();
  els.rankingGrid.innerHTML = '';

  if (!visibleRanking.length) {
    state.openLocalitiesPlaceId = null;
    els.rankingGrid.innerHTML = `<article class="filter-empty"><strong>${escapeHtml(t('ranking.filterEmptyTitle', {}, 'Nessun posto in questo filtro'))}</strong><span>${escapeHtml(t('ranking.filterEmptyText', {}, 'Prova con Tutti o amplia il raggio di ricerca.'))}</span></article>`;
    renderUsefulAlternatives(payload, visibleRanking);
    void loadExceptionalLocalities(payload);
    return;
  }

  visibleRanking.forEach((place, index) => {
    const node = els.placeTemplate.content.firstElementChild.cloneNode(true);
    const placeId = placeMapId(place);
    node.dataset.placeId = placeId;
    const score = Number(place.comfortScore ?? place.heatResilienceScore);
    const displayScore = state.rankingFilter === 'best-24h' ? best24hScore(place) : score;
    const cls = `level-${comfortClass(displayScore)}`;
    node.classList.add(cls, 'survival-card');
    if (index === 0) node.classList.add('top-1');
    if (centerPlace?.id === place.id) node.classList.add('selected-place');

    node.querySelector('.rank').textContent = centerPlace?.id === place.id
      ? t('ranking.centerRank', { rank: index + 1 })
      : t('ranking.rank', { rank: index + 1 }, `#${index + 1}`);
    node.querySelector('.place-name').textContent = place.name;
    const subBand = state.rankingFilter === 'best-24h'
      ? t('ranking.best24hSub', { band: scoreBandLabel(displayScore) }, `24h · ${scoreBandLabel(displayScore)}`)
      : scoreBandLabel(score);
    node.querySelector('.place-sub').textContent = `${Number(place.distanceKm).toFixed(1)} km · ${humanPlaceType(place.placeType)} · ${subBand}`;

    updatePlaceCardBadge(node, place, score, displayScore);
    updatePlaceCardMetrics(node, place);
    updatePlaceCardOutdoor(node, place);
    updateScoreExplainer(node.querySelector('.score-explainer'), place, state.rankingFilter);

    const updatedEl = node.querySelector('.updated');
    if (updatedEl) {
      updatedEl.textContent = t('ranking.weatherUpdated', {
        time: formatWeatherTime(place.weatherTime || place.weatherDt),
        level: levelLabel(place.level),
      });
    }

    wirePlaceCardActions(node, place, placeId);

    els.rankingGrid.append(node);
  });

  renderUsefulAlternatives(payload, visibleRanking);
  void loadExceptionalLocalities(payload);

  if (reopenLocalitiesId) {
    const card = Array.from(els.rankingGrid.querySelectorAll('.place-card')).find((item) => item.dataset.placeId === reopenLocalitiesId);
    const button = card?.querySelector('.localities-btn');
    if (button && !button.hidden) {
      window.setTimeout(() => button.click(), 0);
    } else {
      state.openLocalitiesPlaceId = null;
    }
  }
}

function setMapMode(mode) {
  state.mapMode = MAP_MODES[mode] ? mode : 'relief';

  Object.entries(MAP_MODES).forEach(([key, elementId]) => {
    const button = els[elementId];
    const active = key === state.mapMode;
    button.classList.toggle('active', active);
    button.setAttribute('aria-pressed', active ? 'true' : 'false');
  });

  if (state.lastPayload) {
    updateMap(state.lastPayload);
  }
}

function renderSkeletons() {
  els.rankingSection.hidden = false;
  els.rankingGrid.innerHTML = '';
  for (let i = 0; i < 6; i += 1) {
    const card = document.createElement('article');
    card.className = 'place-card loading-card';
    card.innerHTML = `
      <div class="rank">${t('ranking.rank', { rank: i + 1 }, `#${i + 1}`)}</div>
      <div class="place-main"><h3 class="place-name">${escapeHtml(t('ranking.loadingTitle', {}, 'Caricamento'))}</h3><p class="place-sub">${escapeHtml(t('ranking.loadingSubtitle', {}, 'meteo live...'))}</p></div>
      <div class="survival-badge"><span>—</span><small></small></div>
      <div class="metrics"><span class="metric">—</span><span class="metric">—</span></div>
    `;
    els.rankingGrid.append(card);
  }
}

const originWeather = createOriginWeather({ fetchJson, t, renderScoreBadge, updateScoreExplainer, formatUpdatedTime, formatTemperatureC });
function setupOrigin(place, { reset = false } = {}) {
  if (!place || !isValidPublicCoordinate(Number(place.lat),Number(place.lon))) return;
  const id=`start:${Number(place.lat).toFixed(5)}:${Number(place.lon).toFixed(5)}`;
  if (reset || state.centerDetailPlace?.id!==id) {
    const old=state.centerDetailPlace;
    if (old) state.detailAbortControllers.get(old.id)?.abort();
    reliefReturnController.cancelWithin(els.summaryDetailPanel);
    els.summaryDetailPanel.hidden=true;
    els.summaryDetailPanel.innerHTML='';
    setToggleButton(els.summaryDetailBtn,false,'summary.startDetailOpen','summary.startDetailClose','Dettagli meteo della partenza','Chiudi dettagli');
  }
  state.centerDetailPlace={...place,id,name:place.label||place.name};
  els.summaryCard.hidden=false;
  els.summaryDetailBtn.hidden=false;
  els.summaryTitle.textContent=place.label||place.name;
}
function showRankingUnavailable(message, cached=false) {
  setStateCard({title:t('resilience.rankingUnavailable'), message, icon:'!'});
  const retry=createElement('button','ghost-btn ranking-retry',t('resilience.retryRanking'));
  retry.type='button';
  retry.addEventListener('click',()=>loadRanking({rankingOnly:true}));
  els.stateCard.append(retry);
}

function renderRanking(payload, { fromStorage = false } = {}) {
  const ranking = primaryRanking(payload);
  state.lastPayload = payload;
  state.lastRenderFromStorage = fromStorage;

  els.stateCard.hidden = true;
  els.summaryCard.hidden = false;
  els.rankingSection.hidden = ranking.length === 0;

  const centerLabel = payload.center?.label || t('places.selectedDefault', {}, 'Comune selezionato');
  els.summaryTitle.textContent = centerLabel;

  const generatedAt = formatUpdatedTime(payload.meta?.generatedAt);
  const fullGeneratedAt = formatUpdatedDateTime(payload.meta?.generatedAt);
  const suffix = fromStorage ? ` · ${t('summary.offlineSuffix')}` : '';
  if (RADIUS_OPTIONS.includes(Number(payload.radiusKm))) {
    state.radiusKm = Number(payload.radiusKm);
    if (els.radiusSelect) els.radiusSelect.value = String(state.radiusKm);
  }

  const totalFound = Number(payload.meta?.totalPlacesFound || ranking.length);
  const used = Number(payload.meta?.placesUsed || ranking.length);
  const truncated = payload.meta?.truncated
    ? ` · ${t('summary.truncatedPrecise', { used, total: totalFound }, t('summary.truncated', { used, total: totalFound }))}`
    : ` · ${t('summary.municipalities', { count: ranking.length })}`;
  const freshness = payload.meta?.dataFreshness === 'stale' ? ` · ${t('summary.staleSuffix', {}, 'cache scaduta')}` : '';
  els.summaryMeta.textContent = fromStorage
    ? t('summary.offlineMeta', { radius: payload.radiusKm || state.radiusKm || DEFAULT_RADIUS_KM, details: truncated.replace(/^ · /, ''), time: fullGeneratedAt }, 'Dati salvati · {radius} km · {details} · ultimo live {time}')
    : `${payload.radiusKm || state.radiusKm || DEFAULT_RADIUS_KM} km${truncated} · ${t('summary.updatedAt', { time: generatedAt })}${freshness}`;

  const best = chooseComfortPlace(payload, ranking);
  const hottest = topHeatRisk(payload, ranking);
  setupOrigin(payload.center);
  const origin = originWeather.get(payload.center);
  if (!origin && payload.originDetail && fromStorage) originWeather.restore(payload.center,{...payload.originDetail,cache:'offline'});
  else if (origin) originWeather.rerender(payload.center);
  const bestCard=document.getElementById('bestReliefCard');
  bestCard.hidden=!best;
  els.summaryCard.classList.toggle('origin-only',!best);
  const bestRank = best ? ranking.findIndex((place) => place.id === best.id) + 1 : 0;
  const scoreLabel = t('summary.bestScoreLabel', {}, 'Indice ThomLive');

  els.topScore.innerHTML = renderScoreBadge(best, scoreLabel);
  els.topScore.className = `top-score ${best ? `level-${comfortClass(best.comfortScore)}` : ''}`;
  els.topScore.setAttribute('aria-label', t('summary.bestAria', { place: best?.name || '—' }, 'Indice ThomLive del miglior posto trovato'));
  updateScoreExplainer(els.topScoreExplainer, best, 'all');

  if (els.bestReliefTitle) {
    els.bestReliefTitle.textContent = best?.name || t('summary.noBestTitle', {}, 'Nessun posto calcolato');
  }
  if (els.bestReliefMeta) {
    const bestDistance = Number(best?.distanceKm);
    const sameAsBase = Boolean(best && distanceBetweenKm(best,payload.center)<0.1);
    if (!best) {
      els.bestReliefMeta.textContent = t('summary.noBestMeta', {}, 'Avvia una ricerca per vedere il miglior scampo dal caldo.');
    } else if (sameAsBase) {
      els.bestReliefMeta.textContent = t('summary.bestMetaSame', { rank: bestRank || 1 }, `#${bestRank || 1} nell’area · coincide con la base di partenza.`);
    } else if (Number.isFinite(bestDistance)) {
      els.bestReliefMeta.textContent = t('summary.bestMeta', { rank: bestRank || 1, distance: bestDistance.toFixed(1), base: centerLabel }, `#${bestRank || 1} nell’area · ${bestDistance.toFixed(1)} km dalla base. Non è il punteggio di ${centerLabel}.`);
    } else {
      els.bestReliefMeta.textContent = t('summary.bestMetaNoDistance', { rank: bestRank || 1, base: centerLabel }, `#${bestRank || 1} nell’area. Non è il punteggio di ${centerLabel}.`);
    }
  }

  if (els.summaryChips) {
    const chips = [];
    if (fromStorage) {
      chips.push(t('summary.cachedChip', { time: fullGeneratedAt }, 'Dati salvati · ultimo live {time}'));
    } else if (payload.meta?.dataFreshness === 'stale') {
      chips.push(t('summary.staleChipWithTime', { time: generatedAt }, 'Dati salvati · ultimo live {time}'));
    } else {
      chips.push(t('summary.liveChip', { time: generatedAt }, 'Dati live · aggiornato {time}'));
    }
    if (hottest) {
      chips.push(t('summary.heatPeak', { score: Number(hottest.thom).toFixed(1), place: hottest.name }, `picco caldo Thom ${Number(hottest.thom).toFixed(1)} a ${hottest.name}`));
    }
    els.summaryChips.innerHTML = chips.map((chip) => `<span class="summary-chip">${escapeHtml(chip)}</span>`).join('');
  }

  els.rankingGrid.innerHTML = '';

  if (!ranking.length) {
    els.mapSection.hidden = true;
    hideExceptionalLocalities();
    setStateCard({
      title: t('state.noMunicipalityTitle'),
      message: t('state.noMunicipalityMessage'),
      icon: '○',
    });
    return;
  }

  updateMap(payload);
  renderRankingCards(payload);

}

async function loadRanking({rankingOnly=false}={}) {
  if (!state.selectedLocation) return;
  state.rankingAbort?.abort();
  const controller=new AbortController();
  state.rankingAbort=controller;
  const selected={...state.selectedLocation};
  const radius=state.radiusKm||DEFAULT_RADIUS_KM;
  const active=()=>state.rankingAbort===controller&&!controller.signal.aborted;
  els.refreshBtn.disabled=true;
  state.lastPayload=null;
  setupOrigin(selected,{reset:!rankingOnly});
  els.summaryCard.classList.add('origin-only');
  document.getElementById('bestReliefCard').hidden=true;
  els.summaryMeta.textContent=t('resilience.originHeading');
  els.summaryChips.innerHTML='';
  els.mapSection.hidden=true;
  hideExceptionalLocalities();
  if (els.usefulAlternatives) els.usefulAlternatives.hidden=true;
  setStateCard({title:t('state.calculatingTitle'),message:t('state.calculatingMessage'),loading:true});
  renderSkeletons();
  const previous=originWeather.get(selected);
  const originPromise=rankingOnly&&previous ? Promise.resolve(previous) : originWeather.load(selected,controller.signal);
  const params=new URLSearchParams({lat:String(selected.lat),lon:String(selected.lon),name:selected.name||getFirstLabelPart(selected.label),label:selected.label,radiusKm:String(radius)});
  if(selected.source) params.set('source',selected.source);
  let payload=null;
  try {
    payload=await fetchJson(`api/ranking.php?${params}`,{signal:controller.signal});
    if(!active()) return;
    renderRanking(payload);
    if(!selected.privacySensitive) storeRankingPayload(selected,radius,{...payload,originDetail:originWeather.get(selected)});
  } catch(error) {
    if(!active()||error.name==='AbortError') return;
    els.rankingSection.hidden=true;
    const cached=readRankingPayload(selected,radius);
    if(cached) {
      renderRanking(cached,{fromStorage:true});
      showRankingUnavailable(t('resilience.cachedRanking'),true);
    } else showRankingUnavailable(t('resilience.originStillAvailable'));
  } finally {
    if(active()) els.refreshBtn.disabled=!state.selectedLocation;
  }
  const origin=await originPromise;
  if(active()&&origin&&payload&&!selected.privacySensitive) storeRankingPayload(selected,radius,{...payload,originDetail:origin});
}

function readLastPayload() {
  return readMostRecentRankingPayload();
}

function clearSearch() {
  els.locationInput.value = '';
  els.locationInput.focus();
  setSuggestions([]);
  els.locationInput.setAttribute('aria-expanded', 'false');
}


function useCurrentPosition() {
  if (!navigator.geolocation) {
    setStateCard({
      title: t('state.geoUnsupportedTitle'),
      message: t('state.geoUnsupportedMessage'),
      icon: '!',
    });
    return;
  }

  els.geoBtn.disabled = true;
  setStateCard({
    title: t('state.geoLoadingTitle'),
    message: t('state.geoLoadingMessage'),
    loading: true,
  });

  navigator.geolocation.getCurrentPosition(
    (position) => {
      const { latitude, longitude } = position.coords;
      selectLocation({
        name: t('places.currentPosition'),
        label: t('places.currentPosition'),
        lat: latitude,
        lon: longitude,
        source: 'geolocation',
        privacySensitive: true,
      });
      els.geoBtn.disabled = false;
    },
    (error) => {
      setStateCard({
        title: t('state.geoUnavailableTitle'),
        message: error.message || t('state.geoUnavailableMessage'),
        icon: '!',
      });
      els.geoBtn.disabled = false;
    },
    {
      enableHighAccuracy: false,
      timeout: 12000,
      maximumAge: 300000,
    },
  );
}

function restoreLastPayload() {
  const cached = readLastPayload();
  if (!cached || !isValidPublicCoordinate(cached.center?.lat, cached.center?.lon)) return;
  const labelKey = String(cached.center?.label || '').trim().toLowerCase();
  if (['posizione attuale', 'current position', 'current location'].includes(labelKey)) {
    clearRankingCache();
    return;
  }
  if (RADIUS_OPTIONS.includes(Number(cached.radiusKm))) {
    state.radiusKm = Number(cached.radiusKm);
    if (els.radiusSelect) els.radiusSelect.value = String(state.radiusKm);
  }
  renderRanking(cached, { fromStorage: true });
  state.selectedLocation = {
    name: cached.center.label || t('places.lastMunicipality'),
    label: cached.center.label || t('places.lastMunicipality'),
    lat: cached.center.lat,
    lon: cached.center.lon,
    source: 'cache',
    privacySensitive: false,
  };
  els.locationInput.value = state.selectedLocation.label;
  els.refreshBtn.disabled = false;
  els.shareBtn.disabled = false;
}

function setupInstallPrompt() {
  setupPwaInstallPrompt({
    button: els.installBtn,
    onPromptChange: (prompt) => { state.installPrompt = prompt; },
  });
}

function showUpdateBanner(worker) {
  state.pendingServiceWorker = worker;
  if (els.updateBanner) {
    els.updateBanner.hidden = false;
  }
}

function setupServiceWorker() {
  setupPwaServiceWorker({
    scriptUrl: 'sw.js?v=80',
    onUpdateReady: showUpdateBanner,
    onControllerChange: () => window.location.reload(),
  });
}


function showPullIndicator(visible, armed = false) {
  if (!els.pullIndicator) return;
  els.pullIndicator.classList.toggle('visible', visible);
  els.pullIndicator.classList.toggle('armed', armed);
  els.pullIndicator.textContent = armed
    ? t('pwa.pullRelease', {}, 'Rilascia per aggiornare')
    : t('pwa.pullHint', {}, 'Trascina verso il basso per aggiornare');
}

function setupPullToRefresh() {
  if (!els.pullIndicator) return;
  window.addEventListener('touchstart', (event) => {
    if (window.scrollY <= 2 && state.selectedLocation) {
      state.pullStartY = event.touches?.[0]?.clientY || 0;
      state.pullArmed = false;
    }
  }, { passive: true });

  window.addEventListener('touchmove', (event) => {
    if (!state.pullStartY || window.scrollY > 2 || !state.selectedLocation) return;
    const delta = (event.touches?.[0]?.clientY || 0) - state.pullStartY;
    const visible = delta > 44;
    const armed = delta > 86;
    state.pullArmed = armed;
    showPullIndicator(visible, armed);
  }, { passive: true });

  window.addEventListener('touchend', () => {
    const armed = state.pullArmed;
    state.pullStartY = 0;
    state.pullArmed = false;
    showPullIndicator(false, false);
    if (armed && state.selectedLocation) loadRanking();
  }, { passive: true });
}

function bindEvents() {
  const debouncedSearch = debounce((event) => searchLocations(event.target.value), 320);

  els.locationInput.addEventListener('input', debouncedSearch);
  els.locationInput.addEventListener('keydown', handleSearchKeydown);
  els.locationInput.addEventListener('focus', () => {
    if (els.suggestions.children.length) {
      els.suggestions.hidden = false;
      els.locationInput.setAttribute('aria-expanded', 'true');
    }
  });
  document.addEventListener('click', (event) => {
    if (!event.target.closest('.search-box')) {
      els.suggestions.hidden = true;
      els.locationInput.setAttribute('aria-expanded', 'false');
    }
  });
  document.addEventListener('click', (event) => {
    const button = event.target.closest('.nav-btn[data-nav-lat][data-nav-lon]');
    if (!button) return;
    event.preventDefault();
    openNavigation(button.dataset.navLat, button.dataset.navLon, button.dataset.navLabel || '');
  });
  document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-scroll-place-id]');
    if (!button) return;
    event.preventDefault();
    revealPlaceCard(button.dataset.scrollPlaceId);
  });
  document.addEventListener('pointerup', handleMapPlaceLinkEvent, true);
  document.addEventListener('click', handleMapPlaceLinkEvent, true);
  document.addEventListener('click', (event) => {
    const preview = event.target.closest('.webcam-preview[data-webcam-image]');
    if (!preview) return;
    event.preventDefault();
    openWebcamLightbox(
      preview.dataset.webcamImage,
      preview.dataset.webcamTitle || '',
      preview.dataset.webcamLink || '',
    );
  });
  document.addEventListener('click', (event) => {
    if (event.target.closest('[data-webcam-close]')) closeWebcamLightbox();
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closeWebcamLightbox();
  });
  els.clearBtn.addEventListener('click', clearSearch);
  els.refreshBtn.addEventListener('click', loadRanking);
  els.geoBtn.addEventListener('click', useCurrentPosition);
  els.shareBtn.addEventListener('click', copyShareLink);
  if (els.summaryDetailBtn && els.summaryDetailPanel) {
    els.summaryDetailBtn.addEventListener('click', () => {
      if (!state.centerDetailPlace) return;
      togglePlaceDetail(
        state.centerDetailPlace,
        els.summaryDetailPanel,
        els.summaryDetailBtn,
        {
          openKey: 'summary.startDetailOpen',
          closeKey: 'summary.startDetailClose',
          openFallback: 'Dettagli meteo della partenza',
          closeFallback: 'Chiudi dettagli',
        },
      );
    });
  }
  if (els.radiusSelect) {
    els.radiusSelect.value = String(state.radiusKm);
    els.radiusSelect.addEventListener('change', () => {
      const next = Number(els.radiusSelect.value);
      state.radiusKm = RADIUS_OPTIONS.includes(next) ? next : DEFAULT_RADIUS_KM;
      updateShareUrl(state.selectedLocation, { replace: true });
      if (state.selectedLocation) loadRanking();
    });
  }
  if (els.updateBtn) {
    els.updateBtn.addEventListener('click', () => {
      if (state.pendingServiceWorker) {
        activateWaitingWorker(state.pendingServiceWorker);
      } else {
        window.location.reload();
      }
    });
  }
  if (els.updateDismissBtn && els.updateBanner) {
    els.updateDismissBtn.addEventListener('click', () => { els.updateBanner.hidden = true; });
  }
  [els.rankingAllBtn, els.rankingGoodNowBtn, els.rankingAlwaysBtn].filter(Boolean).forEach((button) => {
    button.addEventListener('click', () => {
      const next = button.dataset.rankingFilter || 'all';
      state.rankingFilter = RANKING_FILTERS.includes(next) ? next : 'all';
      if (state.lastPayload && primaryRanking(state.lastPayload).length) {
        renderRankingCards(state.lastPayload);
        updateMap(state.lastPayload);
      }
    });
  });
  els.reliefToggle.addEventListener('click', () => setMapMode('relief'));
  els.heatToggle.addEventListener('click', () => setMapMode('heat'));
  els.pointsToggle.addEventListener('click', () => setMapMode('points'));
  window.addEventListener('online', updateConnectionState);
  window.addEventListener('offline', updateConnectionState);
}

async function initApp() {
  // I controlli statici devono restare utilizzabili anche se storage o traduzioni falliscono.
  bindEvents();
  setupLanguageSelector();
  setupInstallPrompt();
  setupServiceWorker();
  setupPullToRefresh();
  updateConnectionState();

  try {
    await setLocale(detectInitialLocale());
  } catch (error) {
    console.warn('ThomLive: inizializzazione lingua non riuscita', error);
    i18n.useFallback();
    i18n.applyStaticTranslations();
  }

  const sharedLocation = locationFromUrlParams();
  const shortcut = new URLSearchParams(window.location.search).get('shortcut');
  if (sharedLocation) {
    selectLocation(sharedLocation);
  } else {
    restoreLastPayload();
    if (shortcut === 'geo') {
      window.setTimeout(useCurrentPosition, 150);
    }
  }
}

initApp().catch((error) => {
  console.error('ThomLive: errore di inizializzazione', error);
  setStateCard({
    title: 'Applicazione non inizializzata',
    message: 'Ricarica la pagina. Se il problema continua, verifica cache e connessione.',
    icon: '!',
  });
});
