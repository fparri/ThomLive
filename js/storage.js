const RANKING_CACHE_STORAGE_KEY = 'thomlive:ranking-cache:v1';
const LEGACY_PAYLOAD_KEYS = ['thomlive:last-payload:comuni-v15-no-compare'];
const MAX_RANKING_CACHE_ENTRIES = 8;

function storageAvailable() {
  try {
    const key = '__thomlive_storage_test__';
    window.localStorage.setItem(key, '1');
    window.localStorage.removeItem(key);
    return true;
  } catch {
    return false;
  }
}

const hasLocalStorage = typeof window !== 'undefined' && storageAvailable();

export function safeStorageGet(key, fallback = null) {
  if (!hasLocalStorage) return fallback;
  try {
    const value = window.localStorage.getItem(key);
    return value === null ? fallback : value;
  } catch {
    return fallback;
  }
}

export function safeStorageSet(key, value) {
  if (!hasLocalStorage) return false;
  try {
    window.localStorage.setItem(key, String(value));
    return true;
  } catch {
    return false;
  }
}

export function safeStorageRemove(key) {
  if (!hasLocalStorage) return false;
  try {
    window.localStorage.removeItem(key);
    return true;
  } catch {
    return false;
  }
}

function normalizeCoordinate(value) {
  const numeric = Number(value);
  return Number.isFinite(numeric) ? numeric.toFixed(4) : '';
}

export function rankingCacheKey(location, radiusKm) {
  const lat = normalizeCoordinate(location?.lat);
  const lon = normalizeCoordinate(location?.lon);
  const radius = Number(radiusKm);
  if (!lat || !lon || !Number.isFinite(radius)) return '';
  return `${lat}:${lon}:r${Math.round(radius)}`;
}

function readCacheIndex() {
  const raw = safeStorageGet(RANKING_CACHE_STORAGE_KEY, '');
  if (!raw) return {};
  try {
    const parsed = JSON.parse(raw);
    return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
  } catch {
    return {};
  }
}

function writeCacheIndex(index) {
  return safeStorageSet(RANKING_CACHE_STORAGE_KEY, JSON.stringify(index));
}

function payloadRecord(payload) {
  return {
    savedAt: new Date().toISOString(),
    payload,
  };
}

export function storeRankingPayload(location, radiusKm, payload) {
  const key = rankingCacheKey(location, radiusKm);
  if (!key || !payload || typeof payload !== 'object') return false;

  const index = readCacheIndex();
  index[key] = payloadRecord(payload);

  const ordered = Object.entries(index)
    .sort(([, a], [, b]) => Date.parse(b?.savedAt || 0) - Date.parse(a?.savedAt || 0))
    .slice(0, MAX_RANKING_CACHE_ENTRIES);

  return writeCacheIndex(Object.fromEntries(ordered));
}

export function readRankingPayload(location, radiusKm) {
  const key = rankingCacheKey(location, radiusKm);
  if (!key) return null;
  const record = readCacheIndex()[key];
  return record?.payload && typeof record.payload === 'object' ? record.payload : null;
}

export function readMostRecentRankingPayload() {
  const records = Object.values(readCacheIndex())
    .filter((record) => record?.payload && typeof record.payload === 'object')
    .sort((a, b) => Date.parse(b?.savedAt || 0) - Date.parse(a?.savedAt || 0));

  if (records.length) return records[0].payload;

  // Migrazione trasparente della cache singola usata dalle versioni precedenti.
  for (const legacyKey of LEGACY_PAYLOAD_KEYS) {
    const raw = safeStorageGet(legacyKey, '');
    if (!raw) continue;
    try {
      const payload = JSON.parse(raw);
      if (!payload?.center) continue;
      storeRankingPayload(payload.center, payload.radiusKm, payload);
      safeStorageRemove(legacyKey);
      return payload;
    } catch {
      safeStorageRemove(legacyKey);
    }
  }

  return null;
}

export function clearRankingCache() {
  safeStorageRemove(RANKING_CACHE_STORAGE_KEY);
  LEGACY_PAYLOAD_KEYS.forEach(safeStorageRemove);
}
