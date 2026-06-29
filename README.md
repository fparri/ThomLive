# ThomLive PWA — solo comuni

PWA pronta da caricare su hosting PHP. L'app consente di cercare una località con autocomplete, genera la classifica dei **comuni amministrativi** entro 70 km tramite OpenStreetMap/Overpass, recupera temperatura e umidità live da Open-Meteo e mostra una mappa mobile-first che evidenzia sia il disagio da calore sia i comuni con indice Thom più basso. La UI è stata rifinita con una palette semantica: blu/verde per benessere o disagio lieve, giallo/arancio/rosso per disagio crescente. L’app usa inoltre una nuova icona premium caldo/fresco sia come brand visual interno sia come set di icone PWA.

Questa versione non mostra frazioni, quartieri, hamlet, suburb, neighbourhood o località minori: usa solo boundary amministrative OSM con `boundary=administrative` e `admin_level=8`, che in Italia corrispondono normalmente ai comuni.

## Requisiti

- Hosting con PHP 7.4+ o PHP 8+
- Estensione PHP cURL attiva oppure `allow_url_fopen` abilitato
- Nessuna API key Open-Meteo per uso pubblico/non commerciale
- HTTPS consigliato per installazione PWA e geolocalizzazione browser
- Connessione alle CDN Leaflet/leaflet.heat per la mappa interattiva

## Installazione

1. Carica tutti i file della cartella sul tuo hosting.
2. Verifica che la cartella `api/cache` sia scrivibile dal server web.
3. Apri il dominio nel browser.

Se aggiorni da una versione precedente che includeva anche frazioni/località minori, puoi svuotare `api/cache`. Questa versione usa comunque una nuova chiave cache per i comuni.

## Struttura

```txt
thomlive-pwa/
├─ index.html
├─ styles.css
├─ app.js
├─ manifest.json
├─ sw.js
├─ assets/
│  ├─ app-icon.png
│  ├─ favicon.svg
│  └─ icons/
│     ├─ favicon-16.png
│     ├─ favicon-32.png
│     ├─ apple-touch-icon.png
│     ├─ icon-192.png
│     └─ icon-512.png
└─ api/
   ├─ config.php
   ├─ config.sample.php
   ├─ _bootstrap.php
   ├─ geocode.php
   ├─ ranking.php
   └─ cache/
```

## Endpoint interni

### Autocomplete località

```txt
GET api/geocode.php?q=Rimini&limit=5
```

Usa Open-Meteo Geocoding e restituisce coordinate candidate.

### Classifica live comuni

```txt
GET api/ranking.php?lat=44.0678&lon=12.5695&label=Rimini&radiusKm=70
```

Esegue:

1. query Overpass per comuni OSM entro 70 km;
2. recupero anche del comune che contiene il centro ricerca tramite `is_in()`;
3. chiamate batch a Open-Meteo Forecast API `current` per temperatura e umidità;
4. calcolo indice Thom;
5. ordinamento decrescente;
6. rendering classifica + mappa mobile-first.

## Mappa disagio + comuni più freschi

La UI include una sezione **Disagio e comuni più freschi** subito sotto il riepilogo. La mappa usa:

- Leaflet per la mappa mobile-friendly;
- tile OpenStreetMap;
- leaflet.heat per la visualizzazione a densità/calore;
- fallback automatico ai punti se il plugin heatmap non si carica.

Sono disponibili tre modalità:

- **Scenario**: modalità predefinita. Mostra la heatmap solo dove Thom è almeno 24 e sovrappone marker evidenti sui comuni sotto 24.
- **Disagio**: evidenzia solo i comuni con indice Thom almeno 24.
- **Punti**: mostra tutti i comuni come marker tappabili con popup contenente comune, distanza, temperatura, umidità e indice Thom.

Sotto la mappa c'è anche la sezione **Dove il disagio cala**, ordinata per Thom crescente.

## Asset PWA

La release include la nuova icona visuale ottimizzata `assets/app-icon.png` a 512×512, i favicon PNG, `apple-touch-icon.png` e le icone PWA `192×192` e `512×512`, usate da `index.html`, `manifest.json` e `sw.js`. La precedente variante 1024×1024 è stata rimossa perché non necessaria per il manifest e troppo pesante per una PWA leggera.

## Cache

Valori configurabili in `api/config.php`:

```php
define('PLACES_CACHE_TTL', 60 * 60 * 24 * 14); // 14 giorni
define('GEOCODE_CACHE_TTL', 60 * 60 * 24);     // 1 giorno
define('WEATHER_CACHE_TTL', 60 * 10);          // 10 minuti
define('CACHE_PRUNE_INTERVAL', 60 * 60);       // pulizia max una volta/ora
define('CACHE_PRUNE_MAX_AGE', PLACES_CACHE_TTL + 60 * 60 * 24); // 15 giorni
define('MAX_WEATHER_PLACES', 250);             // limite comuni meteo
```

La funzione `cache_prune()` è richiamata dagli endpoint tramite `cache_maybe_prune()`: elimina i file `.json` più vecchi di `CACHE_PRUNE_MAX_AGE` e usa il marker `api/cache/.last-prune` per non eseguire la scansione a ogni richiesta. Se la pulizia fallisce, gli endpoint continuano a rispondere normalmente.

## Formula Thom e legenda UI

In fondo all’app è presente una sezione “Cosa sono gli indici Thom” con formula, spiegazione e legenda.

```txt
Thom = T - (0.55 - 0.0055 × UR) × (T - 14.5)
```

Dove:

- `T` = temperatura in °C
- `UR` = umidità relativa in percentuale

Scala usata in backend, classifica, badge e mappa:

| Thom | Etichetta | Colore UI |
| --- | --- | --- |
| `< 21` | Benessere | Blu/ciano |
| `21–23.9` | Disagio lieve | Verde |
| `24–26.9` | Disagio moderato | Giallo/ambra |
| `27–28.9` | Disagio forte | Arancio |
| `≥ 29` | Disagio molto forte | Rosso |

## Note operative

- La query Overpass usa le boundary amministrative `admin_level=8`. È la scelta giusta per i comuni italiani; fuori dall'Italia gli admin level possono variare da Paese a Paese.
- Open-Meteo viene chiamato lato PHP e non serve una API key per l’uso pubblico/non commerciale.
- Per aree molto dense l'app limita i comuni meteo a `MAX_WEATHER_PLACES` per proteggere i tempi di risposta.
- La PWA funziona offline per la shell grafica e può mostrare l'ultima classifica salvata nel browser, ma dati live, tile mappa e librerie CDN richiedono connessione.

## Personalizzazioni rapide

- Colori UI, heatmap e marker: modifica le variabili `:root` in `styles.css` e l’oggetto `THOM_LEVELS` in `app.js`.
- Raggio: cambia `RADIUS_KM` in `app.js` e `DEFAULT_RADIUS_KM` in `api/config.php`.
- Soglie disagio: modifica `thom_level()` in `api/_bootstrap.php`.
- Tipologia di enti: modifica la query Overpass in `api/ranking.php`.

## Fix visuale icona hero

L'icona principale è renderizzata dentro un contenitore quadrato con `aspect-ratio: 1 / 1` e `object-fit: contain`, così non viene deformata anche se il layout della hero cambia dimensione.


### Nota coerenza riepilogo/classifica

Il badge nella scheda “Centro ricerca” mostra ora il valore Thom del comune selezionato quando quel comune è presente nella classifica. Se il punto proviene da GPS o non è associabile con sicurezza a un comune amministrativo, il badge viene etichettato esplicitamente come “picco area”. La card del comune selezionato è evidenziata in classifica per evitare ambiguità tra valore locale e valore massimo dell’area.


## Localizzazione UI

La UI è pronta per essere tradotta senza toccare il codice applicativo principale:

- le traduzioni stanno in `locales/it.json` e `locales/en.json`;
- il selettore lingua è nella topbar e salva la scelta in `localStorage`;
- per aggiungere una lingua, copia `locales/it.json` in un nuovo file, ad esempio `locales/fr.json`, traduci i valori e registra il codice in `SUPPORTED_LOCALES` dentro `app.js`;
- le stringhe dinamiche usano placeholder tra graffe, per esempio `{count}`, `{place}`, `{score}`: vanno mantenuti identici nella traduzione;
- dopo aver aggiunto o modificato file di lingua, aggiorna il nome cache in `sw.js` per forzare il refresh PWA.
