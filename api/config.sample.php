<?php
// ThomLive PWA - configurazione backend Open-Meteo
// Open-Meteo non richiede API key per uso non commerciale secondo la documentazione pubblica.

// Geocoding/autocomplete località.
define('OPENMETEO_GEO_ENDPOINT', 'https://geocoding-api.open-meteo.com/v1/search');

// Meteo live/previsionale corrente.
define('OPENMETEO_FORECAST_ENDPOINT', 'https://api.open-meteo.com/v1/forecast');

// OpenStreetMap via Overpass per generare i comuni amministrativi entro il raggio.
define('OVERPASS_ENDPOINT', 'https://overpass-api.de/api/interpreter');

// Cache: i comuni OSM cambiano raramente; il meteo live va aggiornato più spesso.
define('PLACES_CACHE_TTL', 60 * 60 * 24 * 14); // 14 giorni
define('GEOCODE_CACHE_TTL', 60 * 60 * 24);     // 1 giorno
define('WEATHER_CACHE_TTL', 60 * 10);          // 10 minuti

// Pulizia automatica cache: eseguita al massimo una volta all'ora.
// I file JSON più vecchi della TTL più lunga + 1 giorno vengono eliminati.
define('CACHE_PRUNE_INTERVAL', 60 * 60);
define('CACHE_PRUNE_MAX_AGE', PLACES_CACHE_TTL + 60 * 60 * 24); // 15 giorni

// Limite difensivo: Open-Meteo supporta più coordinate in una chiamata, ma conviene non esagerare.
define('MAX_WEATHER_PLACES', 250);
define('OPENMETEO_BATCH_SIZE', 40);

// Raggio app previsto.
define('DEFAULT_RADIUS_KM', 70);
