const RADIUS_KM = 70;
const LAST_PAYLOAD_KEY = 'thomlive:last-payload:comuni-v4';
const LANGUAGE_KEY = 'thomlive:locale';
const FALLBACK_LOCALE = 'it';
const RELIEF_THRESHOLD = 24;
const COMFORT_THRESHOLD = 21;

// To add a new UI language:
// 1) copy locales/it.json to locales/<code>.json and translate values;
// 2) add a record here with the same code, a human label and file path;
// 3) bump the service worker CACHE_NAME so the new file is cached by the PWA.
const SUPPORTED_LOCALES = [
  { code: 'it', label: 'Italiano', file: 'locales/it.json', format: 'it-IT' },
  { code: 'en', label: 'English', file: 'locales/en.json', format: 'en-US' },
];

const THOM_LEVELS = {
  none: { color: '#0ea5e9', labelKey: 'levels.none', text: '#075985' },
  low: { color: '#22c55e', labelKey: 'levels.low', text: '#166534' },
  medium: { color: '#f59e0b', labelKey: 'levels.medium', text: '#92400e' },
  high: { color: '#f97316', labelKey: 'levels.high', text: '#9a3412' },
  extreme: { color: '#dc2626', labelKey: 'levels.extreme', text: '#991b1b' },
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
  summaryCard: document.getElementById('summaryCard'),
  summaryTitle: document.getElementById('summaryTitle'),
  summaryMeta: document.getElementById('summaryMeta'),
  topScore: document.getElementById('topScore'),
  mapSection: document.getElementById('mapSection'),
  mapCanvas: document.getElementById('mapCanvas'),
  mapStatus: document.getElementById('mapStatus'),
  reliefToggle: document.getElementById('reliefToggle'),
  heatToggle: document.getElementById('heatToggle'),
  pointsToggle: document.getElementById('pointsToggle'),
  reliefSection: document.getElementById('reliefSection'),
  reliefGrid: document.getElementById('reliefGrid'),
  reliefNote: document.getElementById('reliefNote'),
  stateCard: document.getElementById('stateCard'),
  rankingSection: document.getElementById('rankingSection'),
  rankingGrid: document.getElementById('rankingGrid'),
  placeTemplate: document.getElementById('placeCardTemplate'),
};

const state = {
  selectedLocation: null,
  searchAbort: null,
  rankingAbort: null,
  installPrompt: null,
  lastPayload: null,
  lastRenderFromStorage: false,
  map: null,
  heatLayer: null,
  markerLayer: null,
  reliefLayer: null,
  centerMarker: null,
  mapMode: 'relief',
};

const i18n = {
  locale: FALLBACK_LOCALE,
  messages: {},
  fallback: {},
};

function debounce(fn, wait = 350) {
  let timeout;
  return (...args) => {
    clearTimeout(timeout);
    timeout = setTimeout(() => fn(...args), wait);
  };
}

function getByPath(source, key) {
  return String(key || '')
    .split('.')
    .reduce((value, part) => (value && Object.prototype.hasOwnProperty.call(value, part) ? value[part] : undefined), source);
}

function interpolate(template, params = {}) {
  return String(template).replace(/\{(\w+)\}/g, (match, key) => (
    Object.prototype.hasOwnProperty.call(params, key) ? String(params[key]) : match
  ));
}

function t(key, params = {}, fallback = '') {
  const message = getByPath(i18n.messages, key) ?? getByPath(i18n.fallback, key) ?? (fallback || key);
  return interpolate(message, params);
}

function localeInfo(code = i18n.locale) {
  return SUPPORTED_LOCALES.find((locale) => locale.code === code) || SUPPORTED_LOCALES[0];
}

function formatLocale() {
  return localeInfo().format || 'it-IT';
}

function supportedLocaleCode(code) {
  return SUPPORTED_LOCALES.some((locale) => locale.code === code) ? code : FALLBACK_LOCALE;
}

function detectInitialLocale() {
  const saved = localStorage.getItem(LANGUAGE_KEY);
  if (saved) return supportedLocaleCode(saved);

  const browser = (navigator.language || FALLBACK_LOCALE).slice(0, 2).toLowerCase();
  return supportedLocaleCode(browser);
}

async function fetchLocale(localeCode) {
  const info = localeInfo(localeCode);
  const response = await fetch(info.file, { headers: { Accept: 'application/json' } });
  if (!response.ok) throw new Error(`Locale ${localeCode} not available`);
  return response.json();
}

function setupLanguageSelector() {
  if (!els.languageSelect) return;

  els.languageSelect.innerHTML = '';
  SUPPORTED_LOCALES.forEach((locale) => {
    const option = document.createElement('option');
    option.value = locale.code;
    option.textContent = locale.label;
    els.languageSelect.append(option);
  });

  els.languageSelect.addEventListener('change', async () => {
    await setLocale(els.languageSelect.value, { rerender: true });
  });
}

function applyStaticTranslations() {
  document.documentElement.lang = i18n.locale;
  document.title = t('meta.title', {}, 'ThomLive');

  document.querySelectorAll('[data-i18n]').forEach((element) => {
    element.textContent = t(element.dataset.i18n, {}, element.textContent);
  });

  document.querySelectorAll('[data-i18n-attr]').forEach((element) => {
    element.dataset.i18nAttr.split(';').forEach((item) => {
      const [attribute, key] = item.split(':').map((part) => part.trim());
      if (!attribute || !key) return;
      element.setAttribute(attribute, t(key, {}, element.getAttribute(attribute) || ''));
    });
  });
}

async function setLocale(code, { rerender = false } = {}) {
  const nextLocale = supportedLocaleCode(code);
  i18n.locale = nextLocale;

  if (!Object.keys(i18n.fallback).length) {
    try {
      i18n.fallback = await fetchLocale(FALLBACK_LOCALE);
    } catch {
      i18n.fallback = {};
    }
  }

  try {
    i18n.messages = nextLocale === FALLBACK_LOCALE ? i18n.fallback : await fetchLocale(nextLocale);
  } catch {
    i18n.locale = FALLBACK_LOCALE;
    i18n.messages = i18n.fallback;
  }

  localStorage.setItem(LANGUAGE_KEY, i18n.locale);
  if (els.languageSelect) els.languageSelect.value = i18n.locale;

  applyStaticTranslations();
  updateConnectionState();

  if (rerender && state.lastPayload) {
    renderRanking(state.lastPayload, { fromStorage: state.lastRenderFromStorage });
  }
}

function updateConnectionState() {
  const online = navigator.onLine;
  els.connectionPill.classList.toggle('offline', !online);
  els.connectionText.textContent = online ? t('topbar.online', {}, 'Online') : t('topbar.offline', {}, 'Offline');
}

function escapeParam(value) {
  return encodeURIComponent(String(value));
}

function escapeHtml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

async function fetchJson(url, options = {}) {
  const response = await fetch(url, {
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
  els.suggestions.innerHTML = '';

  if (!items.length) {
    els.suggestions.hidden = true;
    return;
  }

  for (const item of items) {
    const button = document.createElement('button');
    button.className = 'suggestion-btn';
    button.type = 'button';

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
  }

  els.suggestions.hidden = false;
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
  const q = query.trim();
  if (q.length < 2) {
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
  state.selectedLocation = {
    name: location.name || location.label || t('places.selectedDefault', {}, 'Comune selezionato'),
    label: location.label || [location.name, location.state, location.country].filter(Boolean).join(', '),
    lat: Number(location.lat),
    lon: Number(location.lon),
  };

  els.locationInput.value = state.selectedLocation.label;
  els.suggestions.hidden = true;
  els.refreshBtn.disabled = false;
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

function levelKey(level) {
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
    const translated = getByPath(i18n.messages, key) ?? getByPath(i18n.fallback, key);
    if (translated) return interpolate(translated);
    return t('weatherCodes.unknown', { code }, place.weatherDescription || t('ranking.weatherFallback', {}, 'live'));
  }
  return place?.weatherDescription || levelLabel(place?.level) || t('ranking.weatherFallback', {}, 'live');
}

function colorForLevel(level) {
  return THOM_LEVELS[levelKey(level)].color;
}

function sortByThomAsc(a, b) {
  return Number(a.thom) - Number(b.thom);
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
  const value = Number(place?.thom);
  if (!place || !Number.isFinite(value)) return '—';

  return `
    <span class="score-value">${value.toFixed(1)}</span>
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
      scrollWheelZoom: false,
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

  state.centerMarker = L.marker([center.lat, center.lon], {
    icon: centerIcon,
    keyboard: false,
    zIndexOffset: 900,
  })
    .bindPopup(`<strong>${escapeHtml(center.label || t('map.centerSearch', {}, 'Centro ricerca'))}</strong><br>${escapeHtml(t('map.centerRadius', {}, 'Centro del raggio di 70 km'))}`)
    .addTo(state.map);
}

function popupHtml(place) {
  const thom = Number(place.thom).toFixed(1);
  const temp = Number(place.tempC).toFixed(1);
  const humidity = Number(place.humidity).toFixed(0);
  const reliefLabel = reliefLabelForThom(place.thom);
  return `
    <div class="map-popup">
      <p class="map-popup-title">${escapeHtml(place.name)}</p>
      <p class="map-popup-meta">${Number(place.distanceKm).toFixed(1)} km · ${escapeHtml(humanPlaceType(place.placeType))}</p>
      <p class="map-popup-meta">${temp}°C · ${humidity}% ${t('units.relativeHumidityShort', {}, 'UR')} · ${escapeHtml(levelLabel(place.level))}</p>
      <p class="map-popup-meta">${escapeHtml(weatherDescription(place))} · ${escapeHtml(reliefLabel)}</p>
      <span class="map-popup-score" style="background:${colorForLevel(place.level)}">${thom}</span>
    </div>
  `;
}

function addHeatLayer(ranking) {
  if (!state.map || !window.L || typeof L.heatLayer !== 'function') return 0;

  const points = ranking
    .filter((place) => Number(place.thom) >= RELIEF_THRESHOLD)
    .map((place) => [
      Number(place.lat),
      Number(place.lon),
      heatIntensity(place.thom),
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
    .filter(isReliefPlace)
    .sort(sortByThomAsc);

  reliefPlaces.forEach((place, index) => {
    const thom = Number(place.thom);
    const strong = thom < COMFORT_THRESHOLD || index < 3;
    L.circleMarker([Number(place.lat), Number(place.lon)], {
      radius: strong ? 14 : 10,
      color: '#ffffff',
      weight: strong ? 3 : 2,
      opacity: 1,
      fillColor: reliefColorForThom(thom),
      fillOpacity: 0.92,
      className: 'relief-circle-marker',
    })
      .bindPopup(popupHtml(place))
      .addTo(state.reliefLayer);
  });

  return reliefPlaces.length;
}

function addPointMarkers(ranking) {
  if (!state.map || !state.markerLayer || !window.L) return;

  ranking.forEach((place) => {
    const thom = Number(place.thom);
    const radius = Math.max(8, Math.min(18, 8 + (thom - 22) * 1.35));
    L.circleMarker([Number(place.lat), Number(place.lon)], {
      radius,
      color: '#ffffff',
      weight: 2,
      opacity: 0.95,
      fillColor: colorForLevel(place.level),
      fillOpacity: 0.88,
    })
      .bindPopup(popupHtml(place))
      .addTo(state.markerLayer);
  });
}

function updateMap(payload) {
  const ranking = payload.ranking || [];
  const center = payload.center || {};

  if (!ranking.length || !center.lat || !center.lon) {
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

  const top = ranking[0];
  const lowest = [...ranking].sort(sortByThomAsc)[0];
  const fallback = heatAvailable ? '' : ` · ${t('map.heatmapUnavailable', {}, 'heatmap non disponibile')}`;

  if (mode === 'relief') {
    const relief = reliefCount
      ? t('map.reliefPlaces', { count: reliefCount, score: Number(lowest.thom).toFixed(1), place: lowest.name })
      : t('map.noReliefPlaces');
    const heat = heatCount
      ? t('map.heatPlaces', { count: heatCount })
      : t('map.noHeatPlaces');
    setMapStatus(t('map.reliefStatus', { heat, relief, fallback }));
  } else if (mode === 'heat') {
    const heat = heatCount
      ? t('map.heatPlacesWithMax', { count: heatCount, score: Number(top.thom).toFixed(1), place: top.name })
      : t('map.noHeatOverThreshold');
    setMapStatus(t('map.heatStatus', { heat, fallback }));
  } else {
    setMapStatus(t('map.pointsStatus', {
      count: ranking.length,
      maxScore: Number(top.thom).toFixed(1),
      maxPlace: top.name,
      minScore: Number(lowest.thom).toFixed(1),
      minPlace: lowest.name,
    }));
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
      <div class="thom-badge">—</div>
      <div class="metrics"><span class="metric">—</span><span class="metric">—</span></div>
    `;
    els.rankingGrid.append(card);
  }
}

function renderReliefPlaces(ranking) {
  if (!ranking.length) {
    els.reliefSection.hidden = true;
    return;
  }

  const reliefPlaces = ranking
    .filter(isReliefPlace)
    .sort(sortByThomAsc);

  els.reliefGrid.innerHTML = '';
  els.reliefSection.hidden = false;

  if (!reliefPlaces.length) {
    const lowest = [...ranking].sort(sortByThomAsc)[0];
    els.reliefNote.textContent = lowest
      ? t('relief.noPlaces', { score: Number(lowest.thom).toFixed(1), place: lowest.name })
      : t('relief.noData');
    return;
  }

  els.reliefNote.textContent = t('relief.note', { count: reliefPlaces.length });

  reliefPlaces.slice(0, 6).forEach((place, index) => {
    const card = document.createElement('article');
    card.className = `relief-card ${Number(place.thom) < COMFORT_THRESHOLD ? 'strong' : ''}`;
    card.innerHTML = `
      <div class="relief-rank">${t('ranking.rank', { rank: index + 1 }, `#${index + 1}`)}</div>
      <div class="relief-copy">
        <h3>${escapeHtml(place.name)}</h3>
        <p>${Number(place.distanceKm).toFixed(1)} km · ${escapeHtml(humanPlaceType(place.placeType))}</p>
      </div>
      <div class="relief-badge">${Number(place.thom).toFixed(1)}</div>
      <p class="relief-meta">${escapeHtml(reliefLabelForThom(place.thom))} · ${Number(place.tempC).toFixed(1)}°C · ${place.humidity}% ${t('units.relativeHumidityShort', {}, 'UR')}</p>
    `;
    els.reliefGrid.append(card);
  });
}

function renderRanking(payload, { fromStorage = false } = {}) {
  const ranking = payload.ranking || [];
  state.lastPayload = payload;
  state.lastRenderFromStorage = fromStorage;

  els.stateCard.hidden = true;
  els.summaryCard.hidden = false;
  els.rankingSection.hidden = ranking.length === 0;

  const centerLabel = payload.center?.label || t('places.selectedDefault', {}, 'Comune selezionato');
  els.summaryTitle.textContent = centerLabel;

  const generatedAt = formatUpdatedTime(payload.meta?.generatedAt);
  const suffix = fromStorage ? ` · ${t('summary.offlineSuffix')}` : '';
  const totalFound = Number(payload.meta?.totalPlacesFound || ranking.length);
  const used = Number(payload.meta?.placesUsed || ranking.length);
  const truncated = payload.meta?.truncated
    ? ` · ${t('summary.truncated', { used, total: totalFound })}`
    : ` · ${t('summary.municipalities', { count: ranking.length })}`;
  els.summaryMeta.textContent = `${payload.radiusKm || RADIUS_KM} km${truncated} · ${t('summary.updatedAt', { time: generatedAt })}${suffix}`;

  const top = ranking[0];
  const centerPlace = findCenterPlace(payload, ranking);
  const scorePlace = centerPlace || top;
  const scoreRank = centerPlace ? ranking.findIndex((place) => place.id === centerPlace.id) + 1 : 0;
  const scoreLabel = centerPlace
    ? t('summary.selectedScoreLabel', { rank: scoreRank })
    : t('summary.areaPeakScoreLabel', { place: top?.name || '—' });

  els.topScore.innerHTML = renderScoreBadge(scorePlace, scoreLabel);
  els.topScore.className = `top-score ${scorePlace ? levelClass(scorePlace.level) : ''}`;
  els.topScore.setAttribute('aria-label', centerPlace
    ? t('summary.selectedAria', { place: centerPlace.name })
    : t('summary.areaPeakAria'));

  if (centerPlace && top && top.id !== centerPlace.id) {
    els.summaryMeta.textContent += ` · ${t('summary.areaPeak', { score: Number(top.thom).toFixed(1), place: top.name })}`;
  } else if (!centerPlace && top) {
    els.summaryMeta.textContent += ` · ${t('summary.shownValuePeak', { place: top.name })}`;
  }

  els.rankingGrid.innerHTML = '';

  if (!ranking.length) {
    els.mapSection.hidden = true;
    els.reliefSection.hidden = true;
    setStateCard({
      title: t('state.noMunicipalityTitle'),
      message: t('state.noMunicipalityMessage'),
      icon: '○',
    });
    return;
  }

  renderReliefPlaces(ranking);
  updateMap(payload);

  ranking.forEach((place, index) => {
    const node = els.placeTemplate.content.firstElementChild.cloneNode(true);
    const cls = levelClass(place.level);
    node.classList.add(cls);
    if (index === 0) node.classList.add('top-1');
    if (centerPlace?.id === place.id) node.classList.add('selected-place');

    node.querySelector('.rank').textContent = centerPlace?.id === place.id
      ? t('ranking.centerRank', { rank: index + 1 })
      : t('ranking.rank', { rank: index + 1 }, `#${index + 1}`);
    node.querySelector('.place-name').textContent = place.name;
    node.querySelector('.place-sub').textContent = `${Number(place.distanceKm).toFixed(1)} km · ${humanPlaceType(place.placeType)}`;
    node.querySelector('.thom-badge').textContent = Number(place.thom).toFixed(1);
    node.querySelector('.temp').textContent = `${Number(place.tempC).toFixed(1)}°C`;
    node.querySelector('.humidity').textContent = `${place.humidity}% ${t('units.relativeHumidityShort', {}, 'UR')}`;
    node.querySelector('.weather').textContent = weatherDescription(place);
    node.querySelector('.updated').textContent = t('ranking.weatherUpdated', {
      time: formatWeatherTime(place.weatherTime || place.weatherDt),
      level: levelLabel(place.level),
    });

    els.rankingGrid.append(node);
  });
}

async function loadRanking() {
  if (!state.selectedLocation) return;

  if (state.rankingAbort) {
    state.rankingAbort.abort();
  }
  state.rankingAbort = new AbortController();

  els.refreshBtn.disabled = true;
  els.summaryCard.hidden = true;
  els.mapSection.hidden = true;
  els.reliefSection.hidden = true;
  setStateCard({
    title: t('state.calculatingTitle'),
    message: t('state.calculatingMessage'),
    loading: true,
  });
  renderSkeletons();

  const params = new URLSearchParams({
    lat: String(state.selectedLocation.lat),
    lon: String(state.selectedLocation.lon),
    name: state.selectedLocation.name || getFirstLabelPart(state.selectedLocation.label),
    label: state.selectedLocation.label,
    radiusKm: String(RADIUS_KM),
  });

  try {
    const payload = await fetchJson(`api/ranking.php?${params.toString()}`, {
      signal: state.rankingAbort.signal,
    });
    localStorage.setItem(LAST_PAYLOAD_KEY, JSON.stringify(payload));
    renderRanking(payload);
  } catch (error) {
    if (error.name === 'AbortError') return;

    els.rankingSection.hidden = true;
    els.reliefSection.hidden = true;
    const cached = readLastPayload();
    if (cached) {
      renderRanking(cached, { fromStorage: true });
      setStateCard({
        title: t('state.liveUnavailableTitle'),
        message: t('state.liveUnavailableMessage', { error: error.message }),
        icon: '!',
      });
      return;
    }

    setStateCard({
      title: t('state.rankingErrorTitle'),
      message: error.message,
      icon: '!',
    });
  } finally {
    els.refreshBtn.disabled = !state.selectedLocation;
  }
}

function readLastPayload() {
  try {
    const raw = localStorage.getItem(LAST_PAYLOAD_KEY);
    return raw ? JSON.parse(raw) : null;
  } catch {
    return null;
  }
}

function clearSearch() {
  els.locationInput.value = '';
  els.locationInput.focus();
  setSuggestions([]);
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
  if (!cached) return;
  renderRanking(cached, { fromStorage: true });
  if (cached.center?.lat && cached.center?.lon) {
    state.selectedLocation = {
      name: cached.center.label || t('places.lastMunicipality'),
      label: cached.center.label || t('places.lastMunicipality'),
      lat: cached.center.lat,
      lon: cached.center.lon,
    };
    els.locationInput.value = state.selectedLocation.label;
    els.refreshBtn.disabled = false;
  }
}

function setupInstallPrompt() {
  window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    state.installPrompt = event;
    els.installBtn.hidden = false;
  });

  els.installBtn.addEventListener('click', async () => {
    if (!state.installPrompt) return;
    state.installPrompt.prompt();
    await state.installPrompt.userChoice;
    state.installPrompt = null;
    els.installBtn.hidden = true;
  });
}

function setupServiceWorker() {
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('sw.js').catch(() => {
        // La PWA resta funzionante anche senza service worker.
      });
    });
  }
}

function bindEvents() {
  const debouncedSearch = debounce((event) => searchLocations(event.target.value), 320);

  els.locationInput.addEventListener('input', debouncedSearch);
  els.locationInput.addEventListener('focus', () => {
    if (els.suggestions.children.length) els.suggestions.hidden = false;
  });
  document.addEventListener('click', (event) => {
    if (!event.target.closest('.search-box')) {
      els.suggestions.hidden = true;
    }
  });
  els.clearBtn.addEventListener('click', clearSearch);
  els.refreshBtn.addEventListener('click', loadRanking);
  els.geoBtn.addEventListener('click', useCurrentPosition);
  els.reliefToggle.addEventListener('click', () => setMapMode('relief'));
  els.heatToggle.addEventListener('click', () => setMapMode('heat'));
  els.pointsToggle.addEventListener('click', () => setMapMode('points'));
  window.addEventListener('online', updateConnectionState);
  window.addEventListener('offline', updateConnectionState);
}

async function initApp() {
  setupLanguageSelector();
  await setLocale(detectInitialLocale());
  bindEvents();
  setupInstallPrompt();
  setupServiceWorker();
  restoreLastPayload();
}

initApp();
