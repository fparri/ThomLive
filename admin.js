const tokenInput = document.getElementById('tokenInput');
const statusEl = document.getElementById('status');
const summaryCard = document.getElementById('summaryCard');
const locationsCard = document.getElementById('locationsCard');
const searchesCard = document.getElementById('searchesCard');
const geocodeCard = document.getElementById('geocodeCard');
const maintenanceCard = document.getElementById('maintenanceCard');
const maintenanceOutput = document.getElementById('maintenanceOutput');
const logoutBtn = document.getElementById('logoutBtn');
let csrfToken = '';

function fmt(value) {
  if (value === null || value === undefined || value === '') return '—';
  if (typeof value === 'number') return new Intl.NumberFormat('it-IT').format(value);
  return String(value);
}

function escapeHtml(value) {
  return fmt(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

function renderSummary(cache, prune) {
  const entries = [
    ['File totali', cache.totalFiles],
    ['Dimensione cache', `${Math.round((cache.totalBytes || 0) / 102.4) / 10} KB`],
    ['Geocode', cache.geocodeFiles],
    ['Comuni OSM', cache.placesFiles],
    ['Meteo', cache.weatherFiles],
    ['Rate limit', cache.rateLimitFiles],
    ['Statistiche', cache.statsFiles],
    ['Altro', cache.unknownFiles],
    ['Prune eliminati', prune?.deleted ?? 0],
    ['Ultima modifica', cache.newestModifiedAt ? new Date(cache.newestModifiedAt).toLocaleString('it-IT') : '—'],
  ];
  document.getElementById('summaryGrid').innerHTML = entries.map(([label, value]) => `
    <div class="admin-stat"><strong>${escapeHtml(value)}</strong><span>${escapeHtml(label)}</span></div>
  `).join('');
  summaryCard.hidden = false;
}

function renderProviders(payload) {
  const names={'private-coffee':'Private.coffee','fosssgis':'FOSSGIS','vk-maps':'VK Maps','dresel-eu':'Dresel Europa','dresel-na':'Dresel Nord America','dresel-ca':'Dresel Centro America','dresel-sa':'Dresel Sud America','dresel-as':'Dresel Asia','dresel-af':'Dresel Africa','dresel-oc':'Dresel Oceania','open-meteo-forecast':'Open-Meteo Forecast','open-meteo-ensemble':'Open-Meteo Ensemble','open-meteo-geocoding':'Open-Meteo Geocoding'};
  const rows={...(payload.providers||{}),...(payload.weatherProviders||{})}; const now=Date.now()/1000;
  document.getElementById('providersTable').innerHTML='<thead><tr><th>Provider</th><th>Ultimo esito</th><th>Richieste</th><th>Successo</th><th>Media ms</th><th>Ultima attività</th></tr></thead><tbody>'+Object.entries(names).map(([id,name])=>{
    const v=rows[id]||{};const n=Number(v.requests||0); const state=!n?'Non verificato':v.blockedUntil>now?'Sospeso fino alle '+new Date(v.blockedUntil*1000).toLocaleTimeString('it-IT'):v.lastError?v.lastError:v.healthyUntil>now?'Verificato':'Ultima richiesta OK';
    return `<tr><td>${escapeHtml(name)}</td><td>${escapeHtml(state)}</td><td>${n}</td><td>${n?Math.round(v.successes/n*100)+'%':'—'}</td><td>${n?Math.round((v.totalMs||0)/n):'—'}</td><td>${v.lastAt?escapeHtml(new Date(v.lastAt*1000).toLocaleString('it-IT')):'—'}</td></tr>`;
  }).join('')+'</tbody>';
  const c=payload.overpassCache||{};document.getElementById('providerCacheStats').textContent=`Cache Overpass: ${c.fresh||0} hit · ${c.stale||0} emergenza · ${c.live||0} live · ${c.error||0} errori.`;
  document.getElementById('providersCard').hidden=false;
}
function renderLocations(rows) {
  const body = (rows || []).map((row, index) => `
    <tr>
      <td>#${index + 1}</td>
      <td><strong>${escapeHtml(row.label)}</strong><br><span class="admin-muted">${escapeHtml(row.lat)}, ${escapeHtml(row.lon)}</span></td>
      <td>${escapeHtml(row.rankingCount || row.count || 0)}</td>
      <td>${row.lastSeen ? new Date(row.lastSeen).toLocaleString('it-IT') : '—'}</td>
    </tr>
  `).join('');
  document.getElementById('locationsTable').innerHTML = `
    <thead><tr><th>#</th><th>Località</th><th>Ranking validi</th><th>Ultima richiesta</th></tr></thead>
    <tbody>${body || '<tr><td colspan="4">Nessuna località ranking ancora disponibile.</td></tr>'}</tbody>
  `;
  locationsCard.hidden = false;
}

function renderSearchQueries(rows) {
  const body = (rows || []).map((row, index) => `
    <tr>
      <td>#${index + 1}</td>
      <td><strong>${escapeHtml(row.query)}</strong></td>
      <td>${escapeHtml(row.count)}</td>
      <td>${escapeHtml(row.lastResultCount)}</td>
      <td>${row.lastSeen ? new Date(row.lastSeen).toLocaleString('it-IT') : '—'}</td>
    </tr>
  `).join('');
  document.getElementById('searchesTable').innerHTML = `
    <thead><tr><th>#</th><th>Query</th><th>Ricerche</th><th>Risultati classifica</th><th>Ultima richiesta</th></tr></thead>
    <tbody>${body || '<tr><td colspan="5">Nessuna ricerca confermata ancora disponibile.</td></tr>'}</tbody>
  `;
  searchesCard.hidden = false;
}

function renderGeocodeCache(rows) {
  const body = (rows || []).map((row, index) => `
    <tr><td>#${index + 1}</td><td><strong>${escapeHtml(row.label)}</strong></td><td>${escapeHtml(row.cacheFiles)}</td><td>${row.lastSeen ? new Date(row.lastSeen).toLocaleString('it-IT') : '—'}</td></tr>
  `).join('');
  document.getElementById('geocodeTable').innerHTML = `
    <thead><tr><th>#</th><th>Query</th><th>File cache</th><th>Ultima modifica</th></tr></thead>
    <tbody>${body || '<tr><td colspan="4">Nessuna query geocode trovata in cache.</td></tr>'}</tbody>
  `;
  geocodeCard.hidden = false;
}

async function login(token) {
  const response = await fetch('api/admin-login.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ token }),
    cache: 'no-store',
    credentials: 'same-origin',
  });
  const payload = await response.json().catch(() => null);
  if (!response.ok || !payload || payload.ok === false) {
    throw new Error((payload && payload.error) || `Errore login ${response.status}`);
  }
  csrfToken = payload.csrfToken || '';
}

async function loadStats() {
  statusEl.textContent = 'Caricamento...';
  statusEl.className = 'admin-muted';
  const response = await fetch('api/admin-stats.php', {
    headers: { Accept: 'application/json' },
    cache: 'no-store',
    credentials: 'same-origin',
  });
  const payload = await response.json().catch(() => null);
  if (!response.ok || !payload || payload.ok === false) {
    throw new Error((payload && payload.error) || `Errore server ${response.status}`);
  }
  csrfToken = payload.csrfToken || csrfToken;
  renderSummary(payload.cache || {}, payload.prune || {});
  renderProviders(payload);
  renderLocations(payload.topRankingLocations || []);
  renderSearchQueries(payload.topSearchQueries || []);
  renderGeocodeCache(payload.geocodeQueriesFromCache || []);
  maintenanceCard.hidden = false;
  statusEl.textContent = `Aggiornato: ${new Date(payload.generatedAt).toLocaleString('it-IT')}`;
  statusEl.className = 'admin-ok';
}

async function runMaintenance(action) {
  maintenanceOutput.textContent = 'Esecuzione...';
  if (!csrfToken) {
    throw new Error('Sessione admin non pronta: ricarica le statistiche o rifai il login.');
  }
  const response = await fetch('api/admin-maintenance.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrfToken },
    body: JSON.stringify({ action }),
    cache: 'no-store',
    credentials: 'same-origin',
  });
  const payload = await response.json().catch(() => null);
  if (!response.ok || !payload || payload.ok === false) {
    throw new Error((payload && payload.error) || `Errore manutenzione ${response.status}`);
  }
  maintenanceOutput.textContent = JSON.stringify(payload, null, 2);
  await loadStats();
}

document.getElementById('adminForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  try {
    await login(tokenInput.value.trim());
    tokenInput.value = '';
    await loadStats();
  } catch (error) {
    statusEl.textContent = error.message;
    statusEl.className = 'admin-error';
  }
});

logoutBtn.addEventListener('click', async () => {
  await fetch('api/admin-logout.php', { method: 'POST', credentials: 'same-origin', cache: 'no-store' }).catch(() => null);
  csrfToken = '';
  statusEl.textContent = 'Sessione chiusa.';
  statusEl.className = 'admin-muted';
  [summaryCard, locationsCard, searchesCard, geocodeCard, maintenanceCard, document.getElementById('providersCard')].forEach((el) => { el.hidden = true; });
});

document.querySelectorAll('[data-maintenance]').forEach((button) => {
  button.addEventListener('click', async () => {
    try {
      if (button.dataset.confirm === 'true' && !window.confirm('Svuotare tutta la cache runtime? Verranno eliminati cache, statistiche, rate limit e log salvati.')) {
        return;
      }
      await runMaintenance(button.dataset.maintenance);
    } catch (error) {
      maintenanceOutput.textContent = error.message;
    }
  });
});

loadStats().catch(() => {
  // Nessuna sessione attiva: resta la schermata login.
});
