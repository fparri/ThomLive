<?php
// ThomLive PWA - configurazione backend Open-Meteo
// Open-Meteo non richiede API key per uso non commerciale secondo la documentazione pubblica.

// Geocoding/autocomplete località.
define('OPENMETEO_GEO_ENDPOINT', 'https://geocoding-api.open-meteo.com/v1/search');

// Meteo live/previsionale corrente.
define('OPENMETEO_FORECAST_ENDPOINT', 'https://api.open-meteo.com/v1/forecast');

// Previsioni probabilistiche calcolate solo quando l'utente apre un dettaglio
// e non esistono ore con Thom < 21 nelle prime 24 ore.
define('OPENMETEO_ENSEMBLE_ENDPOINT', 'https://ensemble-api.open-meteo.com/v1/ensemble');
define('OPENMETEO_ENSEMBLE_MODEL', 'icon_seamless_eps');
define('RELIEF_RETURN_FORECAST_HOURS', 24 * 7);
define('RELIEF_RETURN_SKIP_HOURS', 24);
define('RELIEF_RETURN_MIN_CONSECUTIVE_HOURS', 2);
define('RELIEF_RETURN_THOM_THRESHOLD', 21.0);
define('RELIEF_RETURN_CLUSTER_HOURS', 12); // accordo temporale: partenze entro la stessa finestra mobile
define('ENSEMBLE_HISTORY_MAX_SNAPSHOTS', 6);
define('ENSEMBLE_HISTORY_MAX_AGE', 60 * 60 * 72); // 72 ore

// OpenStreetMap via Overpass per generare i comuni amministrativi entro il raggio.
// Overpass: lista di server pubblici in api/lib/overpass-pool.php.

// Cache: i comuni OSM cambiano raramente; il meteo live va aggiornato più spesso.
define('PLACES_CACHE_TTL', 86400 * 30); // 30 giorni
define('GEOCODE_CACHE_TTL', 86400 * 90); // 90 giorni
define('WEATHER_CACHE_TTL', 60 * 10);          // 10 minuti
define('ENSEMBLE_CACHE_TTL', 60 * 60);        // 1 ora

// Identità HTTP inviata verso Open-Meteo/Overpass. Personalizza dominio/contatto prima del deploy.
define('APP_HTTP_USER_AGENT', getenv('THOMLIVE_USER_AGENT') ?: 'ThomLive/80 (+https://www.fabioparri.it/apps/thomlive/)');

// Pulizia automatica cache: eseguita al massimo una volta all'ora.
// I file JSON più vecchi della TTL più lunga + 1 giorno vengono eliminati.
define('CACHE_PRUNE_INTERVAL', 60 * 60);
define('CACHE_PRUNE_MAX_AGE', 86400 * 180); // fallback 180 giorni
define('GEOCODE_PRUNE_MAX_AGE', 86400 * 180); // 180 giorni
define('PLACES_PRUNE_MAX_AGE', 86400 * 180); // 180 giorni
define('WEATHER_PRUNE_MAX_AGE', 60 * 60 * 3);                       // 3 ore
define('ENSEMBLE_PRUNE_MAX_AGE', 60 * 60 * 12);                    // 12 ore
define('RATE_LIMIT_CACHE_MAX_AGE', 60 * 60 * 24);                   // 24 ore
define('LOG_PRUNE_MAX_AGE', 60 * 60 * 24 * 60);                    // 60 giorni

// Limite difensivo: Open-Meteo supporta più coordinate in una chiamata, ma conviene non esagerare.
define('MAX_WEATHER_PLACES', 250);
define('OPENMETEO_BATCH_SIZE', 40);
define('OPENMETEO_MAX_CONCURRENCY', 4); // richieste batch simultanee con curl_multi

// Frazioni eccezionali: il blocco appare solo oltre il miglior comune della ricerca.
define('EXCEPTIONAL_LOCALITY_MIN_SCORE_DELTA', 10);
define('EXCEPTIONAL_LOCALITY_MAX_RESULTS', 3);
define('EXCEPTIONAL_LOCALITY_MAX_PER_MUNICIPALITY', 2);
define('EXCEPTIONAL_LOCALITY_NEAR_DUPLICATE_KM', 1.0); // nello stesso comune, conserva solo la migliore entro 1 km
define('EXCEPTIONAL_LOCALITY_CANDIDATE_LIMIT', 180);


// Webcam vicina opzionale (Windy Webcams). Lascia la key vuota per disattivare la feature.
define('WINDY_WEBCAMS_ENDPOINT', 'https://api.windy.com/webcams/api/v3/webcams');
define('WINDY_WEBCAMS_API_KEY', getenv('WINDY_WEBCAMS_API_KEY') ?: getenv('WINDY_API_KEY') ?: '');
define('WEBCAM_CACHE_TTL', 60 * 30); // 30 minuti
// Segreto HMAC per il proxy immagini. Se vuoto, il proxy resta disattivato.
define('WEBCAM_IMAGE_PROXY_SECRET', getenv('WEBCAM_IMAGE_PROXY_SECRET') ?: '');

// Soglie Thom usate per comunicare le ore buone fuori casa.
define('THOM_OUTDOOR_GOOD_THRESHOLD', 23.9);
define('THOM_HEAT_AVOID_THRESHOLD', 24.0);

// Statistiche admin nascoste. Il token viene accettato solo dal form di login admin via POST,
// mai da URL; poi si usa una sessione cookie HttpOnly.
// In produzione imposta un valore lungo e casuale. Con valore vuoto l'admin resta disabilitato.
define('ADMIN_STATS_TOKEN', getenv('ADMIN_STATS_TOKEN') ?: '');
define('ADMIN_STATS_MAX_ITEMS', 500);
define('ADMIN_SESSION_TTL', 60 * 60 * 8); // 8 ore
define('ADMIN_SESSION_SECRET', getenv('ADMIN_SESSION_SECRET') ?: ''); // opzionale: secret lungo e casuale separato dal token
define('ADMIN_FORCE_SECURE_COOKIES', filter_var(getenv('ADMIN_FORCE_SECURE_COOKIES') ?: 'false', FILTER_VALIDATE_BOOLEAN)); // true in produzione HTTPS

// Raggio app previsto.
define('DEFAULT_RADIUS_KM', 70);
define('GEOCODE_MIN_QUERY_LENGTH', 3);
