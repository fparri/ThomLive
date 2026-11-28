# ThomLive

**Trova posti più vivibili quando fa caldo.**

[Apri ThomLive](https://www.fabioparri.it/apps/thomlive/)

ThomLive è una web app che aiuta a trovare comuni e località vicine dove il caldo risulta più sopportabile. Confronta temperatura, umidità, vento, nuvolosità e precipitazioni per individuare condizioni meteorologiche più favorevoli, sia nel momento della ricerca sia nelle successive 24 ore.

Non è necessario scaricare un'app da uno store: ThomLive funziona direttamente nel browser di smartphone, tablet e computer e può essere installata sul dispositivo come Progressive Web App (PWA).

## Come si usa

1. Cerca una località oppure seleziona **Usa posizione attuale**, autorizzando la geolocalizzazione del browser.
2. Scegli un raggio di ricerca di **20, 40 o 70 km**.
3. Consulta le condizioni meteorologiche della base di partenza e la classifica dei comuni vicini.
4. Seleziona un comune o una frazione per approfondire le previsioni, visualizzarlo sulla mappa o aprire le indicazioni di navigazione.

Puoi aggiornare i risultati con **Aggiorna live** e condividere la ricerca con il pulsante **Condividi**.

## Le funzionalità principali

### Meteo della località di partenza

Il riepilogo mostra le condizioni della località selezionata, indipendentemente dalla classifica dei comuni. Con **Dettagli meteo della partenza** puoi consultare le previsioni orarie e verificare come potrebbe evolvere il disagio termico.

### Classifica anticaldo

I comuni vengono confrontati mediante l'Indice ThomLive. Sono disponibili tre filtri:

| Filtro | Cosa mostra |
| --- | --- |
| **Tutti** | I comuni analizzati, ordinati secondo le condizioni attuali. |
| **Buoni ora** | Le località che soddisfano il criterio di condizioni favorevoli nel momento della ricerca. |
| **Migliori 24h** | Le località che offrono condizioni di comfort più stabili nelle prossime 24 ore. |

La scheda di ogni comune riporta le informazioni meteorologiche disponibili, il punteggio, la distanza in linea d'aria dalla partenza e le finestre orarie favorevoli.

### Mappa interattiva

La mappa permette di individuare visivamente le zone più favorevoli e quelle più interessate dal disagio termico. I controlli **Ripari**, **Caldo** e **Tutti** consentono di cambiare la visualizzazione. Il pulsante **Mappa** di una scheda porta l'attenzione sulla località corrispondente; **Vai** apre le indicazioni per raggiungerla.

### Previsioni delle prossime 24 ore

Apri **Orari** nella scheda di un comune oppure **Andamento 24h** nella scheda di una frazione per vedere l'evoluzione prevista dell'indice Thom. Ogni pallino colorato rappresenta un'ora: selezionalo per leggere il relativo dettaglio.

Le ore favorevoli utilizzate dall'app sono individuate attraverso una soglia Thom inferiore a 23,9. Non sono una garanzia di condizioni adatte a ogni attività all'aperto: valuta anche pioggia, vento e condizioni personali.

### Frazioni e località minori

Il centro di un comune non rappresenta necessariamente le condizioni di tutto il suo territorio. Una frazione collinare o montana, ad esempio, può presentare un microclima differente.

Con **Frazioni** puoi scoprire località mappate all'interno del comune selezionato, con condizioni uguali o migliori secondo il filtro attivo.

ThomLive effettua inoltre una ricerca automatica di frazioni con un Indice ThomLive di almeno **10 punti superiore al miglior comune** della ricerca. Se ne trova, mostra fino a tre risultati, evitando località quasi coincidenti dello stesso comune. Se nessuna raggiunge la soglia, la sezione non appare.

Un punteggio superiore non significa necessariamente una temperatura più bassa: può dipendere anche da vento, umidità, nuvolosità o rischio di pioggia.

### Webcam

Quando il servizio e le immagini sono disponibili, nei dettagli dei comuni possono comparire webcam della zona, utili per osservare le condizioni visibili del luogo. Le webcam non sostituiscono le previsioni meteorologiche.

## Come leggere i due indici

### Indice Thom: quanto pesa il caldo

L'indice di disagio termico di Thom combina temperatura dell'aria e umidità relativa. A parità di temperatura, l'umidità può aumentare il disagio percepito.

La legenda dell'app distingue cinque fasce:

| Indice Thom | Livello |
| --- | --- |
| Inferiore a 21 | Benessere |
| Da 21 a 23,9 | Disagio lieve |
| Da 24 a 26,9 | Disagio moderato |
| Da 27 a 28,9 | Disagio forte |
| Da 29 in su | Disagio molto forte |

Le fasce sono orientative e riportate secondo la legenda dell'app. In generale, valori più bassi indicano minore disagio termico legato al caldo.

### Indice ThomLive: dove le condizioni sono migliori

L'Indice ThomLive è un punteggio comparativo proprietario da **0 a 100**. Tiene conto dell'indice Thom, della temperatura percepita, del vento, della nuvolosità e della probabilità di precipitazioni, quando disponibile.

Più alto è il punteggio, più favorevoli sono le condizioni secondo i criteri dell'app. Non è una temperatura, una percentuale di sicurezza o una misura sanitaria.

Selezionando **Perché questo punteggio?** puoi consultare i fattori, i bonus e le penalità che hanno determinato il risultato.

Il punteggio **Migliori 24h** considera invece il comfort medio delle ore successive, il numero di ore favorevoli e le condizioni dell'ora peggiore. Va confrontato con altri punteggi riferiti allo stesso periodo, non direttamente con quello corrente.

## Quando torna il sollievo?

Se, aprendo il dettaglio di una località, le previsioni disponibili per le prossime 24 ore non mostrano alcun valore Thom inferiore a 21, ThomLive può analizzare le possibili evoluzioni dei giorni successivi, fino a circa sette giorni complessivi.

La funzione è disponibile nei dettagli della partenza, dei comuni e delle frazioni. Si attiva soltanto quando apri il dettaglio e sono disponibili dati sufficienti.

### Come funziona la previsione Ensemble

ThomLive utilizza l'Ensemble API di Open-Meteo e il modello DWD ICON EPS seamless. Un ensemble comprende diversi scenari meteorologici (chiamati *membri*) prodotti dallo stesso sistema previsionale.

Per ciascuno scenario l'app cerca, dopo le prime 24 ore, una finestra di almeno **due ore consecutive con Thom inferiore a 21**.

Il risultato distingue:

- **Consenso sul ritorno:** quanti membri prevedono almeno una finestra sotto soglia.
- **Accordo temporale:** quanti membri collocano l'inizio della finestra nello stesso intervallo di 12 ore.
- **Finestra più condivisa:** il periodo in cui si concentra il maggior numero di scenari favorevoli.
- **Prima possibilità:** il ritorno più anticipato previsto da almeno uno dei membri.

Ad esempio, se 28 membri su 40 prevedono un ritorno sotto soglia, il consenso è del 70%. Questo non significa che tutti prevedano il miglioramento nello stesso giorno, né che esista una probabilità scientificamente calibrata del 70%.

### Interpretare il segnale

| Quota dei membri favorevoli | Indicazione |
| --- | --- |
| 0% | Nessun segnale al momento |
| Maggiore di 0% e inferiore al 25% | Segnale debole |
| Dal 25% a meno del 50% | Segnale emergente |
| Dal 50% a meno del 70% | Ritorno possibile |
| Dal 70% | Segnale diffuso |

Anche i segnali deboli vengono mostrati, con la necessaria prudenza. L'assenza di un segnale non dimostra che il caldo continuerà sicuramente per tutto il periodo.

Quando sono disponibili osservazioni precedenti realmente differenti e confrontabili, ThomLive indica inoltre se il segnale è **in consolidamento**, **sostanzialmente stabile** oppure **in indebolimento**. Un semplice aggiornamento della cache non viene contato come una nuova previsione.

## Installazione su smartphone e computer

- **Android:** apri ThomLive nel browser e seleziona **Installa app**, se disponibile, oppure cerca l'opzione di installazione nel menu del browser.
- **iPhone e iPad:** apri ThomLive in Safari, tocca **Condividi** e scegli **Aggiungi alla schermata Home**.
- **Computer:** utilizza l'opzione di installazione disponibile nei browser compatibili con le PWA.

Quando è disponibile una nuova versione, l'app può mostrare un avviso con il pulsante **Aggiorna**.

ThomLive è disponibile in italiano, inglese, francese, tedesco, spagnolo, portoghese e greco.

## Connessione, dati salvati e privacy

Per ottenere nuove previsioni, classifiche e dati Ensemble è necessaria una connessione Internet. Offline, l'app può riaprire l'interfaccia e mostrare i risultati precedentemente salvati compatibili con la località e il raggio richiesti. I dati salvati non sono previsioni aggiornate: controlla sempre l'orario indicato.

La geolocalizzazione è facoltativa. Puoi cercare manualmente una località senza autorizzare l'accesso alla posizione del dispositivo. Le ricerche basate sulla posizione precisa del dispositivo non vengono conservate nella cache persistente del browser. Le coordinate necessarie al servizio vengono comunque elaborate per recuperare i dati meteorologici e geografici; le query geografiche sono inviate ai provider cartografici selezionati.

In caso di indisponibilità dei servizi geografici, il meteo della partenza può rimanere accessibile, se il servizio meteorologico funziona. Il pulsante **Riprova classifica**, quando disponibile, permette di ritentare senza dover ricaricare tutto.

## Fonti e limiti dei risultati

- [OpenStreetMap](https://www.openstreetmap.org/copyright) — dati geografici e cartografia. © OpenStreetMap contributors.
- [Overpass API](https://wiki.openstreetmap.org/wiki/Overpass_API) — ricerca di comuni e località mappate.
- [Open-Meteo](https://open-meteo.com/) — condizioni meteorologiche e previsioni.
- [Open-Meteo Ensemble API](https://open-meteo.com/en/docs/ensemble-api) — scenari previsionali.
- [Windy Webcams](https://www.windy.com/) — immagini webcam, quando disponibili e abilitate.

Le previsioni sono stime modellistiche, non misurazioni garantite sul posto. I dati dei comuni si riferiscono a un punto rappresentativo, preferibilmente al centro amministrativo; non descrivono necessariamente ogni zona del territorio. Le distanze mostrate sono in linea d'aria, non tempi di viaggio. La copertura delle località dipende dai dati disponibili in OpenStreetMap; la classifica può riguardare soltanto una parte dei luoghi trovati, in particolare nelle aree molto dense. I servizi esterni possono essere temporaneamente indisponibili.

**ThomLive è uno strumento informativo e comparativo, non un servizio di allerta meteorologica o un dispositivo medico.** Anche uno score elevato o un Thom sotto 21 non garantiscono condizioni sicure per ogni persona. In caso di caldo intenso consulta le allerte ufficiali e le indicazioni delle autorità competenti.

---

[Apri ThomLive](https://www.fabioparri.it/apps/thomlive/) · [Codice sorgente e segnalazioni su GitHub](https://github.com/fparri/ThomLive)
