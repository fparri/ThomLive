# ThomLive v80 — Resilience & Performance

ThomLive confronta i comuni vicini a una località e li ordina in base alle condizioni in cui il caldo risulta più sopportabile. Usa:

- OpenStreetMap/Overpass per individuare i comuni amministrativi;
- Open-Meteo per meteo corrente e previsioni orarie;
- indice Thom e Indice ThomLive proprietario per il confronto;
- una PWA installabile e utilizzabile offline per shell e risultati già salvati.

La classifica principale usa solo boundary amministrative OSM con `boundary=administrative` e `admin_level=8`. Le frazioni e località minori possono essere caricate su richiesta dentro la scheda del comune. Inoltre, una ricerca secondaria asincrona fa emergere automaticamente fino a 3 frazioni che superano di almeno 10 punti il miglior comune della ricerca.

## Requisiti

- PHP 8.1 o successivo (raccomandato 8.2+);
- estensione cURL necessaria per i mini-test Overpass e il ranking paralleli e obbligatoria per il proxy immagini webcam; `allow_url_fopen` resta il fallback per le API JSON;
- HTTPS per installazione PWA, geolocalizzazione e cookie sicuri;
- directory cache scrivibile dal processo web; preferibilmente esterna alla document root tramite `THOMLIVE_CACHE_DIR`;
- accesso in uscita HTTPS verso Open-Meteo, Overpass e, opzionalmente, Windy Webcams.

Con cURL e `curl_multi` attivi, i batch Open-Meteo vengono richiesti in parallelo. Senza cURL l’app usa richieste sequenziali compatibili.

## Installazione

1. Esegui un backup della versione attuale, poi carica il contenuto della cartella sul server. Non sovrascrivere una configurazione di produzione personalizzata senza prima confrontarla con `api/config.sample.php`. Non cancellare le cache geografiche già presenti.
2. Integra in `api/config.php` le nuove impostazioni di cache. Elimina il vecchio `OVERPASS_ENDPOINT`: il pool usa una lista fissa di server pubblici. Conserva i segreti esclusivamente in variabili d’ambiente.
3. Configura i segreti tramite variabili d’ambiente o secret manager.
4. Verifica che `api/cache` sia scrivibile ma non accessibile dal web.
5. Personalizza `THOMLIVE_USER_AGENT` con dominio e contatto reali. Verifica che l’hosting consenta richieste HTTPS in uscita e un tempo massimo adeguato (il budget Overpass è 55 secondi; a seguire il ranking meteo può richiedere altro tempo).
6. Apri `api/health.php` per il controllo minimo.
7. Apri l’app e forza un aggiornamento del service worker se provieni da una release precedente.

## Variabili d’ambiente sensibili

```txt
WINDY_WEBCAMS_API_KEY       opzionale, abilita Windy Webcams
WEBCAM_IMAGE_PROXY_SECRET   opzionale, almeno 32 byte casuali
ADMIN_STATS_TOKEN           opzionale, token di login admin lungo e casuale
ADMIN_SESSION_SECRET        opzionale, segreto separato per la sessione admin
```

Il pacchetto non contiene più credenziali operative. Con valori vuoti:

- la ricerca webcam può restituire metadati, ma nessun URL immagine remoto viene esposto al browser;
- il proxy immagini webcam non accetta richieste;
- l’area admin resta disabilitata.

Esempio per generare un segreto:

```bash
openssl rand -hex 32
```

## Struttura

```txt
thomlive/
├─ index.html
├─ app.js
├─ styles.css                componenti e layout base
├─ premium.css               tema visuale premium e rifiniture responsive
├─ sw.js
├─ manifest.json
├─ js/
│  ├─ i18n.js                caricamento locale e traduzioni statiche
│  ├─ pwa.js                 ciclo service worker e install prompt
│  ├─ score-explanation.js   breakdown e UI dell’Indice ThomLive
│  ├─ exceptional-localities.js controller UI delle frazioni eccezionali
│  ├─ relief-return.js        UI e caricamento on-demand della tendenza ensemble
│  ├─ origin-weather.js    meteo indipendente della partenza
│  ├─ storage.js             storage sicuro e cache ranking per ricerca
│  └─ utils.js               utility frontend condivise
├─ vendor/leaflet/           runtime mappa self-hosted
├─ locales/                  traduzioni UI
├─ assets/
└─ api/
   ├─ _bootstrap.php
   ├─ ranking.php
   ├─ localities.php
   ├─ exceptional-localities.php
   ├─ relief-return.php       analisi on-demand dei membri ensemble
   ├─ webcam.php
   ├─ webcam-image.php
   ├─ config.php
   ├─ config.sample.php
   ├─ lib/
   │  ├─ overpass-pool.php  mini-test, failover, cooldown e cache raw
   │  ├─ overpass.php       adattatore e routing geografico
   │  ├─ geographic-cache.php riuso aree contenute
   │  ├─ ensemble-history.php confronto su ore e membri comuni
   │  ├─ provider-metrics.php diagnostica passiva
   │  ├─ http.php            client HTTP e richieste parallele
   │  ├─ municipalities.php  comuni e coordinate rappresentative
   │  ├─ localities.php      località OSM, meteo batch e selezione eccezioni
   │  ├─ ranking-weather.php normalizzazione e ranking meteo
   │  ├─ relief-return.php    parser e aggregatore delle serie ensemble
   │  └─ webcam-token.php    token HMAC temporanei del proxy
   └─ cache/
```

## Coordinate rappresentative dei comuni

La release precedente campionava il meteo sul centro geometrico della boundary comunale. Ora la priorità è:

1. nodo OSM con ruolo `admin_centre`, abbinato al nome del comune;
2. centro della relation amministrativa;
3. centro della way amministrativa.

Ogni risultato include `coordinateSource`, per esempio `admin_centre` o `boundary_center`. Il backend conserva anche `boundaryCenter` come informazione diagnostica.

La chiave cache dei comuni è stata incrementata, quindi i vecchi centroidi non vengono riutilizzati.

## Ranking e prestazioni

`api/ranking.php` esegue:

1. ricerca dei comuni nel raggio selezionato;
2. scelta del punto rappresentativo;
3. lettura delle cache meteo valide;
4. raggruppamento dei comuni mancanti in batch;
5. richieste batch parallele tramite `curl_multi`, con concorrenza configurabile;
6. fallback a cache stale se il provider non risponde;
7. calcolo Thom, Indice ThomLive, finestre buone e indicatori 24 ore;
8. ordinamento per resilienza al caldo.

Parametri principali in `api/config.php`:

```php
define('MAX_WEATHER_PLACES', 250);
define('OPENMETEO_BATCH_SIZE', 40);
define('OPENMETEO_MAX_CONCURRENCY', 4);
define('EXCEPTIONAL_LOCALITY_MIN_SCORE_DELTA', 10);
define('EXCEPTIONAL_LOCALITY_MAX_RESULTS', 3);
define('EXCEPTIONAL_LOCALITY_MAX_PER_MUNICIPALITY', 2);
define('EXCEPTIONAL_LOCALITY_NEAR_DUPLICATE_KM', 1.0);
define('EXCEPTIONAL_LOCALITY_CANDIDATE_LIMIT', 180);
define('PLACES_CACHE_TTL', 86400 * 30);
define('PLACES_PRUNE_MAX_AGE', 86400 * 180);
define('GEOCODE_CACHE_TTL', 86400 * 90);
define('WEATHER_CACHE_TTL', 60 * 10);
```

Le frazioni dello stesso comune distanti al massimo 1 km vengono considerate quasi coincidenti: poiché l’elenco è già ordinato per qualità, viene conservata solo la migliore.

Una concorrenza tra 3 e 5 è normalmente adeguata. Valori più alti possono sovraccaricare hosting condivisi o provider esterni.

## Resilienza geografica v80

Il nuovo gestore `api/lib/overpass-pool.php` interroga soltanto istanze pubbliche senza registrazione o chiave API: Private.coffee, FOSSGIS (overpass-api.de), VK Maps e Dresel Systems. Le istanze globali sono sempre candidate; per le query a raggio si aggiunge un endpoint Dresel solo nelle aree interne conservative configurate in `overpass.php`. Ai confini fra estratti, nelle zone non classificate e nelle query su confini comunali completi vengono usati i server globali. Gli estratti regionali non sono mondiali e possono avere copertura OSM incompleta: i rettangoli sono una scelta prudenziale, non una certificazione cartografica. Una risposta regionale vuota richiede conferma da un server globale.

1. Cache geografica: 30 giorni, emergenza fino a 180. Le ricerche con cerchio interamente contenuto in un'area già scaricata possono riusare i risultati, ricalcolando le distanze. Non si riusano cerchi solo parzialmente sovrapposti. La cache raw è per query esatta. La cache storica non viene rinnovata artificialmente.
2. Se manca una risposta valida e non esiste un provider verificato negli ultimi 10 minuti, partono mini-query in parallelo (5 secondi complessivi) verso i provider ammissibili. Non contengono le coordinate dell'utente. Si sceglie la prima risposta JSON valida; le successive ricerche riusano lo stato, non ripetono il mini-test per ogni utente. Senza cURL, fallback sequenziale entro il budget disponibile.
3. Una sola query geografica completa alla volta; failover in caso di errore HTTP, timeout, JSON non valido o risposta parziale. Una query malformata HTTP 400 non viene ripetuta sugli altri provider. Timeout del server 20 s, budget complessivo 55 s. Lock condivisi limitano richieste duplicate e concorrenza verso le istanze pubbliche. Backoff 5/15/30/60 minuti e rispetto di Retry-After. Su FOSSGIS si applica inoltre un budget giornaliero prudenziale interno; non è una quota garantita dal gestore.
4. L'interfaccia carica in parallelo il meteo esatto della partenza tramite `place-detail.php` (corrente e 24h) e la classifica. Anche se Overpass non risponde, i dettagli della partenza e l'Ensemble su clic restano disponibili se Open-Meteo funziona. Il comando Riprova classifica non ricarica il meteo già ottenuto. La mappa e le frazioni eccezionali restano subordinate alla disponibilità del ranking.
5. L'area admin mostra i risultati osservati delle richieste, conteggi, percentuali di successo, latenza media, ultimo esito e cooldown. Nessuna scansione automatica aggiuntiva al caricamento della dashboard.

Fonti e condizioni dei gestori: https://wiki.openstreetmap.org/wiki/Overpass_API ; https://ovp.dresel.systems/en/faq.html . I server pubblici non offrono garanzie SLA; verificare periodicamente politiche e disponibilità, usare un identificativo HTTP appropriato. Le query geografiche vengono trasmesse ai provider selezionati (VK Maps incluso); configurare le politiche privacy del proprio deployment di conseguenza. Nessuna chiave a pagamento introdotta per Overpass. Windy resta un'integrazione preesistente facoltativa, disattivata senza chiave.

Il database geografico autonomo è una possibile evoluzione futura; non è incluso in questa release. Le classi di gestione provider e cache sono separate per consentire un futuro adattatore locale.

## Indice ThomLive spiegabile

Ogni score mostrato nella classifica, nel riepilogo e nelle frazioni può essere aperto tramite **“Perché questo punteggio?”**. La spiegazione usa gli stessi valori e gli stessi coefficienti del ranking, quindi non è una descrizione approssimativa.

Lo score corrente parte da 100 e applica questi contributi:

```txt
Indice Thom              −6,6 punti per unità oltre 19,5
Temperatura percepita    −2 punti/°C oltre 27 °C
                         +0,5 punti/°C sotto 18 °C
Vento                    +5 punti tra 5 e 18 km/h
                         −0,8 punti per km/h oltre 28, fino a −12
Nuvolosità               +3 punti tra 25% e 70% con Thom ≥ 23
Probabilità di pioggia   −0,18 punti per punto %, fino a −18
```

I contributi e il totale grezzo sono mostrati con un decimale, mentre il punteggio finale è arrotondato e limitato all’intervallo 0–100. La probabilità di pioggia compare come “non applicata” quando il provider non la fornisce per l’istante corrente.

Il backend restituisce `comfortBreakdown` con `baseScore`, `rawScore`, `score`, `clamped` e l’elenco `factors`. La versione della formula è `thomlive-current-v1`.

Il filtro **Migliori 24h** usa una formula diversa e la espone in `best24hBreakdown`:

```txt
score 24h = 60% media score orari
          + fino a 25 punti per le ore con Thom favorevole
          + 15% dello score dell’ora peggiore
```

La versione della formula 24 ore è `thomlive-24h-v1`. Il valore resta un indice comparativo ThomLive e non una misura sanitaria o un’allerta ufficiale.

## Frazioni eccezionali

Dopo il rendering della classifica dei comuni, il frontend avvia una ricerca secondaria senza bloccare l’interfaccia. Il blocco viene mostrato soltanto quando almeno una frazione raggiunge:

```txt
score frazione >= miglior score comunale + 10
```

La regola usa lo stesso criterio temporale attivo: score corrente per **Tutti** e **Buoni ora**, score 24 ore per **Migliori 24h**. In modalità **Buoni ora** resta valida anche la soglia Thom delle ore favorevoli.

Vincoli applicati:

- massimo 3 risultati;
- massimo 2 frazioni per comune;
- esclusione dei punti OSM che coincidono con il centro di un comune già presente nel ranking;
- stesso raggio della ricerca principale;
- risultati ordinati per score, poi stabilità/Thom e distanza;
- blocco nascosto quando la soglia non è raggiunta o quando il miglior comune ha già uno score superiore a 90;
- ricerca disattivata sui risultati offline, per non mescolare dati con aggiornamenti differenti.

Il comune di appartenenza viene ricavato dai tag OSM quando corrisponde a uno dei comuni valutati; in assenza di un tag affidabile viene dichiarato esplicitamente il comune valutato più vicino. L’elenco candidati è diversificato per distanza, quota nota e parte esterna del raggio, poi limitato prima delle chiamate meteo.

## Ritorno del Thom sotto 21 con Ensemble API

La funzione viene eseguita **solo quando l’utente apre un dettaglio**. È disponibile per:

- località di partenza, tramite il pulsante nel riepilogo;
- ogni comune, tramite **Orari**;
- ogni frazione ordinaria o eccezionale, tramite **Andamento 24h**.

Il primo dettaglio usa la Forecast API per le prossime 24 ore. La richiesta Ensemble parte soltanto se tutti i valori validi delle prime 24 ore hanno Thom maggiore o uguale a 21. Il browser non scarica dati ensemble durante il ranking o durante la ricerca delle frazioni.

La regola di ritorno è:

```txt
almeno 2 ore consecutive con Thom < 21
dopo le prime 24 ore
entro 168 ore complessive di previsione
```

`api/relief-return.php` interroga il modello `icon_seamless_eps`, abbina le serie `temperature_2m` e `relative_humidity_2m` di ogni membro, calcola il Thom e restituisce soltanto dati aggregati:

- membri totali disponibili;
- membri che individuano almeno una finestra valida;
- percentuale di convergenza sul ritorno;
- gruppo più numeroso di membri che colloca l’inizio del ritorno nella stessa finestra mobile di 12 ore;
- finestra più condivisa e prima possibilità tra i membri;
- dispersione temporale delle prime finestre previste.

Il pannello resta visibile anche con un segnale debole, ma cambia linguaggio e gerarchia in base alla quota dei membri: prima possibilità, segnale emergente, ritorno possibile o segnale diffuso. La percentuale descrive la convergenza degli scenari del modello e non viene presentata come certezza meteorologica o sanitaria.

### Evoluzione del segnale

Lo storico conserva al massimo 6 osservazioni distinte per 72 ore. Un rinnovo della cache non equivale a un nuovo ciclo del modello: la v80 confronta impronte SHA-256 per ora sulle serie sovrapposte e richiede almeno 12 ore fra osservazioni accettate. Le serie identiche, anche con orizzonte scorrevole, non aumentano il conteggio. In assenza di un identificatore ufficiale del run, le osservazioni sono definite *previsioni distinte osservate*, non run certificati.

Per il confronto si usano soltanto ore condivise (almeno 24) e gli stessi membri con dati completi in entrambi gli intervalli. Lo storico memorizza riepiloghi, impronte e flag sotto/sopra soglia per membro, non temperature e umidità complete. I trend e la persistenza si riferiscono all'intervallo comune, mentre il pannello principale descrive l'orizzonte corrente. La v79 non conteneva le evidenze necessarie, quindi lo storico riparte. La risposta Ensemble è memorizzata per un'ora; il fallback stale dura fino a 12 ore. Nessuna chiamata Ensemble se il dettaglio è offline o stale.

Parametri configurabili:

```php
define('OPENMETEO_ENSEMBLE_MODEL', 'icon_seamless_eps');
define('RELIEF_RETURN_FORECAST_HOURS', 24 * 7);
define('RELIEF_RETURN_SKIP_HOURS', 24);
define('RELIEF_RETURN_MIN_CONSECUTIVE_HOURS', 2);
define('RELIEF_RETURN_THOM_THRESHOLD', 21.0);
define('RELIEF_RETURN_CLUSTER_HOURS', 12);
define('ENSEMBLE_CACHE_TTL', 60 * 60);
define('ENSEMBLE_HISTORY_MAX_SNAPSHOTS', 6);
define('ENSEMBLE_HISTORY_MAX_AGE', 60 * 60 * 72);
```

## Refactoring e tema premium

La release v76 separa il controller delle frazioni eccezionali in `js/exceptional-localities.js` e centralizza le utility generiche in `js/utils.js`. `app.js` conserva il coordinamento dell’app, mentre il caricamento, la cache, il rendering e la cancellazione delle richieste delle frazioni eccezionali sono isolati nel relativo modulo.

Il look & feel è suddiviso in due livelli:

- `styles.css`: layout e componenti funzionali;
- `premium.css`: identità visuale, superfici, gerarchia, micro-interazioni e rifiniture responsive.

Il tema premium usa una hero ad alto contrasto, una palette professionale blu petrolio con accenti discreti, card più pulite, pulsanti coerenti e una modalità `prefers-reduced-motion`. Il manifest PWA usa ora un `id` stabile, orientamento libero e colori coerenti con il nuovo tema.

## Cache offline corretta

Il browser non salva più un unico payload globale. I risultati sono indicizzati tramite:

```txt
latitudine arrotondata + longitudine arrotondata + raggio
```

Se una richiesta live fallisce, l’app mostra un risultato offline solo quando coordinate e raggio corrispondono alla ricerca corrente. All’avvio può ripristinare il risultato pubblico più recente.

Le ricerche basate sulla posizione precisa del dispositivo non vengono persistite.

## Service worker e aggiornamenti

La shell corrente usa cache `v80-resilience`.

Il nuovo ciclo di aggiornamento:

- installa la nuova shell in una cache separata;
- non cancella la cache attiva durante il download;
- mostra il banner solo quando il worker è pronto;
- invia `SKIP_WAITING` dopo il clic dell’utente;
- elimina le vecchie cache ThomLive durante `activate`;
- ricarica la pagina dopo `controllerchange`.

Non usare più il messaggio `CLEAR_THOMLIVE_CACHES`: poteva rimuovere anche la shell appena necessaria al passaggio di versione.

A ogni release aggiorna in modo coerente:

- query `?v=` in `index.html` e `app.js`;
- `CACHE_NAME` e `APP_VERSION` in `sw.js`;
- elenco `APP_SHELL`.

## OpenStreetMap

Le tile sono fornite da OpenStreetMap. L’attribuzione è visualizzata in modo permanente sopra la mappa anche con il runtime Leaflet-lite self-hosted:

```txt
© OpenStreetMap contributors
```

Non rimuovere o nascondere questa attribuzione.

## Webcam e proxy immagini

`api/webcam-image.php` non è più un proxy URL generico.

Flusso:

1. `api/webcam.php` riceve una webcam valida dal provider;
2. firma l’URL immagine con `WEBCAM_IMAGE_PROXY_SECRET` e scadenza breve;
3. il frontend riceve solo un token temporaneo;
4. `webcam-image.php` verifica firma e scadenza;
5. il downloader risolve e fissa l’IP pubblico con cURL, bloccando IP privati, riservati e cambi DNS tra verifica e connessione;
6. ogni redirect viene rivalidato e sono limitati tempo e dimensione;
7. il formato reale viene rilevato dai byte: sono ammessi solo JPEG, PNG, WebP, GIF e AVIF; SVG è rifiutato.

Se `WEBCAM_IMAGE_PROXY_SECRET` è vuoto o più corto di 32 byte, `imageProxy` è `null` e l’endpoint firmato risponde `403`. Senza estensione cURL il proxy fallisce in modalità chiusa con `503`.

## Inizializzazione frontend

Gli event listener principali vengono collegati prima del caricamento delle traduzioni. Le operazioni su `localStorage` sono protette da wrapper e il caricamento locale ha timeout.

Un errore di storage, traduzione o service worker non deve impedire l’uso dei controlli statici. Gli errori non recuperabili vengono mostrati nella state card e registrati in console.

## CSS

Il foglio mantiene un unico set di design token in `:root`, inclusi `--primary-strong` e `--ink`, prima mancanti. Sono stati rimossi blocchi esattamente duplicati e le regole aggiuntive sono raggruppate per componente anziché per numero di versione.

Durante modifiche future:

- preferire variabili e componenti condivisi;
- evitare nuovi `!important` salvo override responsive documentati;
- non duplicare lo stesso selettore nello stesso breakpoint;
- verificare mobile a 320, 375, 430 e 560 px.

## Endpoint principali

```txt
GET api/health.php
GET api/geocode.php?q=Rimini&limit=5
GET api/ranking.php?lat=44.0678&lon=12.5695&label=Rimini&radiusKm=70
GET api/place-detail.php?lat=...&lon=...&name=...&hours=24
GET api/relief-return.php?lat=...&lon=...&name=...
GET api/localities.php?lat=...&lon=...&name=...
POST api/exceptional-localities.php  JSON: lat, lon, radiusKm, mode, baselineScore, baselineName, municipalities[]
GET api/webcam.php?lat=...&lon=...&radius=25
GET api/webcam-image.php?t=<token-firmato>
```

## Formula Thom

```txt
Thom = T - (0.55 - 0.0055 × UR) × (T - 14.5)
```

- `T`: temperatura in °C;
- `UR`: umidità relativa percentuale.

L’Indice ThomLive è un indicatore comparativo proprietario dell’app, non un indice sanitario ufficiale e non sostituisce allerte o indicazioni delle autorità.

## Checklist di deploy

- [ ] nessun segreto è presente nei file distribuiti;
- [ ] `WEBCAM_IMAGE_PROXY_SECRET` contiene almeno 32 byte casuali se il proxy è usato;
- [ ] `api/cache` non è raggiungibile via HTTP;
- [ ] HTTPS è attivo;
- [ ] `APP_HTTP_USER_AGENT` contiene dominio e contatto reali;
- [ ] cURL è attivo se il proxy webcam è abilitato; `curl_multi` è attivo per il ranking parallelo;
- [ ] `api/health.php` risponde;
- [ ] la mappa mostra l’attribuzione OpenStreetMap;
- [ ] una ricerca offline non mostra dati di una località diversa;
- [ ] il banner update attiva la nuova versione senza schermata vuota;
- [ ] la spiegazione dello score coincide con il valore mostrato, anche nel filtro 24h;
- [ ] la CSP del server è coerente con `.htaccess`.

Leggi anche `SECURITY_HARDENING.md`.

## Verifiche v80

Eseguibili dalla radice con `php tests/test-overpass.php`, `php tests/test-resilience.php`, `php tests/test-endpoints.php` e `node --experimental-default-type=module tests/test-frontend.mjs` (Node 22). Sono test deterministici con trasporto simulato, cache temporanee, invocazioni PHP CLI degli endpoint e un harness JavaScript; non richiedono accesso ai provider. Il runtime di build non disponeva di PHP cURL e i quattro test HTTPS live hanno fallito la risoluzione DNS; Chromium ha bloccato la navigazione locale per policy. Pertanto non sono certificati il comportamento reale di curl_multi sul server di produzione, l'operatività live delle istanze o il rendering integrale su browser. Eseguire il collaudo finale sul proprio hosting.

Non sono distribuiti cache/log/statistiche o segreti del backup. I vecchi changelog e report sono stati consolidati in questo README; il codice dei test è incluso.
