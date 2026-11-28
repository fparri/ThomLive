# ThomLive — sicurezza e hardening

Queste note descrivono le protezioni applicate e le attività obbligatorie prima della pubblicazione.

## 1. Segreti

Il repository e gli ZIP distribuibili non devono contenere chiavi o token operativi.

Variabili previste:

```txt
WINDY_WEBCAMS_API_KEY
WEBCAM_IMAGE_PROXY_SECRET
ADMIN_STATS_TOKEN
ADMIN_SESSION_SECRET
```

Requisiti consigliati:

- almeno 32 byte casuali per `WEBCAM_IMAGE_PROXY_SECRET` e `ADMIN_SESSION_SECRET`;
- token admin non riutilizzato in altri servizi;
- rotazione immediata dopo una condivisione accidentale;
- permessi di lettura limitati all’utente del processo web;
- log e pagine di diagnostica non devono stampare i valori.

## 2. Proxy webcam chiuso

L’endpoint `api/webcam-image.php` non accetta più `?u=<url>` né URL in base64. Accetta solo token HMAC temporanei e richiede un segreto di almeno 32 byte.

Accetta esclusivamente `?t=<token>` dove il token:

- contiene URL HTTPS e scadenza;
- è firmato HMAC-SHA256 dal backend;
- viene generato solo dopo la normalizzazione di una risposta Windy valida;
- scade entro un’ora;
- non è verificabile quando il segreto è vuoto.

Difese applicate al download:

- solo schema HTTPS e porta 443;
- risoluzione DNS A e AAAA;
- rifiuto di IP privati, loopback, link-local e riservati;
- controllo ripetuto dopo ogni redirect;
- redirect automatici disabilitati;
- massimo 2 redirect;
- timeout e connect timeout;
- massimo 5 MB;
- rate limit file-based;
- MIME raster ammessi: JPEG, PNG, WebP, GIF, AVIF;
- SVG e contenuti non immagine rifiutati;
- `X-Content-Type-Options: nosniff` e CSP sandboxata.

Il token limita l’abuso come proxy aperto. Il controllo DNS riduce SSRF e DNS rebinding, ma il server deve comunque avere egress firewall restrittivo quando possibile.

## 3. Admin

- Login solo tramite `POST` JSON su `api/admin-login.php`.
- Nessun token in URL, query string o header generici.
- Sessione cookie `HttpOnly`, `SameSite=Strict`.
- `Secure` obbligatorio in produzione HTTPS.
- `ADMIN_SESSION_SECRET` separato dal token di login.
- Rate limit dedicato al login.
- Azioni di manutenzione protette da CSRF.
- `admin.html` e `admin.js` esclusi dalla cache PWA.
- Con token vuoto l’area admin resta disabilitata.

## 4. Storage e privacy

- Coordinate non valide e `0,0` vengono rifiutate.
- Le coordinate precise da geolocalizzazione non sono persistite nel browser.
- La cache offline pubblica è indicizzata per coordinate arrotondate e raggio.
- Il fallback offline non usa un payload appartenente a una ricerca diversa.
- Le statistiche usano coordinate ridotte e non salvano IP completi.
- I log tecnici devono evitare URL firmati, token e coordinate precise.

## 5. Cache server

- `api/cache` deve essere scrivibile dal backend e non servita dal web server.
- `.htaccess` protegge Apache; Nginx, Caddy e reverse proxy richiedono regole equivalenti.
- Le scritture cache dovrebbero essere atomiche: file temporaneo e `rename` sullo stesso filesystem.
- Le cache stale vengono usate solo entro finestre definite.
- Il pruning è separato per tipo di dato.

Esempio Nginx:

```nginx
location ^~ /api/cache/ {
    deny all;
    return 404;
}
```

## 6. HTTP in uscita

- cURL è obbligatorio per il proxy immagini webcam, perché consente di fissare l’IP già validato; per le API JSON resta disponibile il fallback stream.
- Impostare timeout di connessione e totale.
- Non seguire redirect per contenuti sensibili senza rivalidazione.
- Limitare la concorrenza Open-Meteo con `OPENMETEO_MAX_CONCURRENCY`.
- Personalizzare `APP_HTTP_USER_AGENT` con un contatto reale.
- Usare firewall e allowlist egress se l’infrastruttura lo consente.

## 7. CSP e header

La CSP deve permettere solo risorse necessarie. Il runtime mappa usa posizionamento dinamico inline per tile e marker, quindi l’attuale compatibilità richiede `style-src-attr 'unsafe-inline'`.

Header minimi:

```txt
Content-Security-Policy
X-Content-Type-Options: nosniff
Referrer-Policy: strict-origin-when-cross-origin
Permissions-Policy
Cross-Origin-Opener-Policy
```

Valutare `Strict-Transport-Security` solo dopo aver verificato che tutto il dominio e i sottodomini siano stabilmente HTTPS.

## 8. Service worker

- API e area admin sono network-only.
- La nuova cache viene popolata prima dell’attivazione.
- Il worker non usa `skipWaiting()` automaticamente durante `install`.
- L’utente attiva l’update dal banner.
- Le vecchie cache ThomLive vengono eliminate in `activate`.
- Non cancellare tutte le cache dell’origine: potrebbero appartenere ad altre applicazioni.

## 9. OpenStreetMap

L’attribuzione `© OpenStreetMap contributors` deve restare visibile, cliccabile e non coperta da altri controlli. Verificare l’attribuzione dopo ogni modifica al runtime mappa.

## 10. Verifiche prima del deploy

```bash
find api -name '*.php' -print0 | xargs -0 -n1 php -l
node --check app.js
node --check sw.js
node --check js/storage.js
node --check js/pwa.js
node --check js/utils.js
```

Verifiche manuali:

1. `api/webcam-image.php?u=https://example.com/a.jpg` deve fallire.
2. un token alterato o scaduto deve rispondere `403`.
3. SVG deve rispondere `415`.
4. il proxy non deve raggiungere indirizzi privati o loopback.
5. una ricerca offline diversa dall’ultima salvata non deve mostrare dati incoerenti.
6. l’aggiornamento PWA deve conservare la shell fino all’attivazione.
7. la mappa deve mostrare l’attribuzione.
8. nessun segreto deve comparire nello ZIP finale.
