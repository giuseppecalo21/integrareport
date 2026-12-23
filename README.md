# Integra Report — plugin WordPress

Interfaccia web guidata per produrre i **Report di Consulenza per PMI siciliane** (metodologia della skill `report-consulenza-pmi-sicilia`) a partire dai documenti aziendali, usando le API di Anthropic per leggere i documenti e scrivere i commenti.

L'obiettivo principale è l'**affidabilità**: ogni numero del report deve essere riconducibile alla sua fonte.

## Come garantisce l'affidabilità

1. **L'AI non esegue calcoli.** Claude legge ogni documento ed estrae i singoli valori (es. "C.II.1 Crediti verso clienti 2024") indicando **pagina del PDF e citazione testuale**. Se un valore si otterrebbe solo con un calcolo, non lo riporta.
2. **Controllo automatico delle citazioni.** Se la citazione non contiene esattamente il numero estratto (cifre, decimali e segno), il dato viene marcato "affidabilità bassa" e va verificato.
3. **Fonti incrociate.** Lo stesso dato letto da due documenti (es. il 2023 nel bilancio 2023 e come comparativo nel 2024) viene confrontato: se coincide risulta "confermato da 2 fonti". Se differisce, per le voci di bilancio valgono due regole contabili fisse, sempre tracciate e modificabili dal consulente: prevale il **bilancio più recente che riespone l'esercizio** (saldi comparativi riclassificati) e, a parità di bilancio, il **prospetto ufficiale** sulla Nota Integrativa. Negli altri casi è un **conflitto** che blocca il calcolo finché il consulente non sceglie.
   I numeri di Stato Patrimoniale, Conto Economico e Rendiconto si leggono solo dai prospetti ufficiali: dalla Relazione sulla gestione (documento **B7**) si traggono esclusivamente informazioni qualitative.
4. **Calcoli deterministici in PHP** con le formule di `formule_kpi.md`. Ogni indicatore registra formula, valori in ingresso e fonte di ciascuno. Se manca anche un solo dato, l'indicatore è "non valutabile" ed elenca cosa manca: nessuna stima.
   Le quote di crediti e debiti **entro/oltre l'esercizio** partono sempre dal totale di Stato Patrimoniale: la quota oltre è letta dal prospetto (righe delle singole voci negli schemi ordinari), la quota entro è la differenza. Così il riclassificato quadra con il totale di bilancio anche per le voci non ripartite (es. imposte anticipate) e per gli esercizi presenti solo come colonna comparativa.
5. **Controlli di quadratura** su ogni esercizio (attivo = passivo, riclassificato = totale di bilancio, A − B = EBIT, risultato ante imposte, utile CE = utile SP, rendiconto...). Un valore letto male fa fallire il controllo.
6. **Nel testo l'AI non scrive numeri**: usa segnaposto che il plugin sostituisce con i valori calcolati. Qualunque numero scritto "a mano" viene **evidenziato in giallo** come non tracciato. Le affermazioni qualitative tratte dai documenti sono collegate al passaggio citato (citazioni dell'API).
7. **Correzioni manuali solo con nota obbligatoria**: il valore originale e l'autore restano nella traccia.
8. **Tracciabilità cliccabile**: nell'interfaccia ogni numero apre un pannello con formula → valori → dato → documento e pagina (con pulsante "Apri il documento a pagina N").
9. **Due file distinti all'esportazione.** Il **Report per il cliente** contiene copertina, premessa, capitoli numerati in sequenza, documentazione esaminata (descritta in modo formale), appendice contabile, fonti e disclaimer: nessun nome di file, nome utente, avviso di lavorazione o materiale interno. Il **Fascicolo di audit interno**, a uso esclusivo dello studio, contiene checklist, controlli di quadratura con la possibile causa degli scostamenti, avvisi sul testo e le appendici *A — Tracciabilità dei calcoli*, *B — Registro dei dati estratti*, *C — Citazioni documentali*.
10. **Contesto globale condiviso.** Prima della stesura una scheda di inquadramento (qualifica dimensionale ex Racc. 2003/361/CE compresa la regola sul controllo pubblico, rapporti di gruppo, specificità del settore) viene generata una volta e passata a tutti i capitoli insieme ai dati dimensionali certi (ricavi, totale attivo, patrimonio netto, addetti). La scheda orienta il testo e non modifica alcun numero; ciò che non è documentato resta "da verificare".
11. **Grafici senza numeri nuovi.** I grafici disegnano solo indicatori già calcolati e tracciati: se un indicatore non è valutabile, il grafico non compare. Il fascicolo di audit resta senza grafici.
12. **Uso dell'AI dichiarato.** La premessa di ogni report informa il cliente dell'uso dell'intelligenza artificiale (art. 13 L. 132/2025) e distingue i report da documenti da quelli da sola banca dati.
13. **Nessun file definitivo se il report non è allineato.** Ogni capitolo conserva l'impronta dei valori con cui è stato scritto. Se dati, parametri o anagrafica cambiano, se manca un capitolo o se il cruscotto non è approvato, PDF e Word per il cliente escono con la scritta **Bozza** (copertina, intestazione, nome del file; nel PDF anche in filigrana) e il visualizzatore propone di riscrivere solo i capitoli interessati. Tabelle e grafici usano sempre le soglie del calcolo approvato, anche se le impostazioni cambiano dopo.
14. **Approvazione con riserva.** Con quadrature non superate o dati ancora da verificare il cruscotto si approva solo scrivendo una motivazione: resta nel fascicolo di audit, e la premessa avvisa il cliente che una parte dei valori è provvisoria.
15. **Dato mancante diverso da zero e da «nessuno».** Una scadenza non letta è segnalata tra i controlli; un'informazione che la banca dati non restituisce è «non disponibile», non «nessun protesto». Se PFN/EBITDA e DSCR non sono valutabili, il testo non deve esprimere giudizi sulla sostenibilità del debito: se lo fa compare un avviso.
16. **Conferme legate alle fonti.** La conferma di un dato vale per i documenti e i valori visti in quel momento: se la fonte viene sostituita o riletta con un importo diverso, il dato torna da verificare. Anche un documento caricato e non ancora letto rende il report una bozza.
17. **Una sola impresa per report.** Lo storico (A8) di un'impresa diversa dalla scheda azienda (A7) viene rifiutato prima dell'addebito; se si aggiorna la scheda azienda con un'altra impresa, lo storico precedente viene rimosso.
18. **Numeri nei testi.** Un importo scritto dall'AI senza segnaposto è segnalato, salvo che provenga da un fatto citato nello stesso paragrafo. Sono riconosciuti anche gli interi senza separatore e i numeri seguiti da un'unità di misura.
16. **I documenti non sono istruzioni.** Eventuali comandi contenuti nei documenti caricati vengono ignorati e segnalati.

## L'interfaccia

- **Cruscotto di sintesi**: in testa al report; ogni riquadro è cliccabile e apre la traccia del calcolo.
- **Home**: archivio dei report come schede con anello di avanzamento, creazione rapida dalla testata e **check-up rapido** dalla sola partita IVA.
- **Percorso animato**: i cinque passi sono una linea con un omino che si sposta sul passo corrente e un indicatore di completamento complessivo.
- **La fabbrica del report**: durante estrazione e stesura ogni documento (o capitolo) è una postazione; l'omino si sposta sulla postazione in lavorazione, i pezzi pronti compaiono con la spunta, con percentuale, tempo trascorso e token usati.
- **Documenti e capitoli**: caselle con trascinamento dei file, contatori dei capitoli sbloccati in tempo reale, capitoli come schede con interruttore e selezione rapida (consigliati / tutti / nessuno).
- **Sala confronti**: per ogni dato con fonti discordanti mostra il confronto visivo dei valori, le fonti affiancate con citazione e pagina, i *consigli del metodo* (regole deterministiche: errori di scala, arrotondamenti, voce assente vs rilevata, bilancio dell'anno vs colonna comparativa — art. 2423-ter c. 5 c.c., coerente con la regola del motore che fa prevalere il saldo riesposto —, prospetto ufficiale vs Nota integrativa, bilancio depositato vs dato contabile interno, affidabilità della lettura) e, su richiesta, il **parere dell'AI** (`POST /reports/{id}/advise`): quale valore userebbe e perché, perché potrebbe non essere giusto, cosa controllare, riferimenti normativi solo se certi. I conflitti risolti in automatico con le regole contabili sono elencati a parte, con la regola applicata e la possibilità di scegliere un'altra fonte. Il costo dei pareri entra nella stima di spesa del report. Il parere riceve solo valori e citazioni già estratti, viene salvato in cache finché le fonti non cambiano e resta un suggerimento: la scelta è sempre del consulente ed è tracciata come prima.

## Il percorso (sempre uguale)

1. **Azienda** — ragione sociale, settore (per benchmark e scelta Z'/Z''), dimensione, finalità A-F. Con la banca dati collegata, i campi si compilano dalla partita IVA.
2. **Documenti** — matrice dei documenti A1…G5 per area, con caricamento per riga (anche trascinando i file) e note dell'intervista al management. A destra, in tempo reale, i capitoli abilitati e quelli obbligatori per la finalità ancora mancanti.
3. **Capitoli** — preselezione automatica di obbligatori, consigliati e specifici per la Sicilia (§17, §20).
4. **Dati e KPI** — estrazione, verifica dei dati (conflitti, dati da verificare, correzioni), parametri, calcolo, controlli di quadratura e cruscotto KPI da approvare.
5. **Report** — stesura, lettura con tracciabilità, rigenerazione del singolo capitolo, download del **report per il cliente** e del **fascicolo di audit interno** in .docx (design system Integra, apribili in Google Docs) e del **report per il cliente in PDF**, impaginato sul server (copertina, indice, cruscotto, grafici, intestazione e numeri di pagina) con Dompdf (`GET /reports/{id}/pdf`); resta disponibile anche la stampa dal browser.

L'estrazione e la stesura girano in background sul server: si può chiudere la pagina e tornare più tardi.

## Installazione

Requisiti: WordPress 6.2+, **PHP 8.1+** con estensioni `zip`, `curl`, `mbstring`, `simplexml` e `dom`; `gd` serve solo se il logo dello studio è un PNG trasparente (PDF); `upload_max_filesize` e `post_max_size` di almeno 20 MB.

1. Scarica lo zip del plugin (vedi *Creare lo zip* sotto) e caricalo da **Plugin › Aggiungi nuovo › Carica plugin**, poi attivalo.
2. Inserisci la chiave API in `wp-config.php` (consigliato rispetto al salvataggio nel database):
   ```php
   define('INTEGRA_REPORT_ANTHROPIC_KEY', 'sk-ant-...');
   ```
   In alternativa: **Integra Report › Impostazioni**.
3. In **Impostazioni** imposta nome dello studio, sito e firma del consulente (copertina, piè di pagina, disclaimer).
4. All'attivazione la capability `use_integra_report` viene assegnata ad **Amministratori** ed **Editori**. Per altri ruoli usa un plugin di gestione ruoli.

### Sicurezza dei documenti

I file sono salvati in `wp-content/uploads/integra-report/{id}/` con nomi casuali e sono serviti solo agli utenti autorizzati. Su Apache l'accesso diretto è bloccato da `.htaccess`; **su Nginx aggiungi**:

```nginx
location ^~ /wp-content/uploads/integra-report/ { deny all; }
```

La pagina **Impostazioni** del plugin prova ad aprire un file della cartella e avvisa se è raggiungibile dal web. L'archivio dei report è unico per tutti gli utenti autorizzati: un'installazione va usata da un solo studio.

I documenti vengono inviati alle API di Anthropic per l'elaborazione: verifica che ciò sia coerente con gli accordi con i clienti e con la vostra informativa privacy.

### Elaborazione in background

Il plugin avvia i lavori lunghi con una richiesta "loopback" al proprio sito. Se l'hosting la blocca, dopo 15 secondi il browser esegue il lavoro direttamente (in questo caso è meglio tenere aperta la pagina fino al termine).

### Ripresa dei lavori interrotti

Durante le chiamate lunghe il lavoro aggiorna un segnale di vita. Se il processo viene interrotto dal server (timeout dell'hosting), dopo cinque minuti senza segnale il browser lo fa ripartire dal punto di arresto: documenti e capitoli già completati non vengono rielaborati. Per la stesura sono disponibili anche *Riprendi la stesura* e *Completa i capitoli mancanti*, che riscrivono solo i capitoli in errore o mai generati. Un capitolo previsto ma non generato viene sempre dichiarato: avviso nel visualizzatore e voce *Capitoli non generati* nella Checklist del documento.

### Modelli e costi

In *Impostazioni* si sceglie un modello generale e, facoltativamente, un modello distinto per l'estrazione dei dati e per la stesura. Senza scelta esplicita le due fasi usano il modello generale.

- **Documenti semplici.** Le categorie da cui si ricavano quasi solo dati anagrafici e descrittivi (visura, statuto, organigramma, verbali, polizze…) vengono lette con un modello più economico, per impostazione predefinita Claude Sonnet 5.5. Bilanci, Centrale Rischi, scadenziari e gli altri documenti numerici usano sempre il modello di estrazione.
- **Capitoli analitici.** I capitoli che commentano tabelle già calcolate vengono scritti con un modello più economico, per impostazione predefinita Claude Sonnet 5.5: lì il testo non può contenere numeri propri, solo riferimenti verificati dal plugin. Sommario esecutivo, capitoli qualitativi, rating (§21) e raccomandazioni (§22) usano il modello di stesura.
- **Allegati in cache.** I capitoli che allegano la visura vengono scritti di seguito e con gli allegati nello stesso ordine, così la seconda lettura dello stesso documento è servita dalla cache dell'API a prezzo ridotto.
- **Memoria delle estrazioni.** Se lo stesso file viene elaborato di nuovo con le stesse istruzioni e lo stesso modello, anche in un altro report, la risposta già ottenuta viene riusata senza costo. *Rielabora* su un singolo file forza una nuova lettura. Le risposte restano nella cartella protetta dei documenti per 30 giorni (valore modificabile; 0 disattiva la memoria).
- **Spesa stimata.** L'intestazione di ogni report mostra la spesa API stimata: token registrati per prezzi di listino, comprese le rielaborazioni, con il dettaglio per fase e il risparmio dovuto alla memoria. È una stima: fa fede la console Anthropic.

## Check-up rapido (solo partita IVA)

La strada breve per quando non ci sono ancora documenti, ad esempio per presentarsi a un'azienda con un report già pronto. Richiede il token Openapi.

1. Nella home si scrive la partita IVA e si preme **Prepara il check-up**. Il plugin crea il report, consulta la banca dati (scheda A7 e, se attivo il servizio Risk, storico A8), compila l'anagrafica, imposta la finalità G e seleziona i capitoli possibili. Se la banca dati risponde in ritardo ricontrolla da solo per circa mezzo minuto, senza nuovi addebiti; una partita IVA errata viene respinta prima di qualunque consultazione.
2. Al passo 4 un riquadro riassume esercizi, quadrature e capitoli. **Conferma i dati e scrivi il report** conferma in blocco le voci (con firma e nota), calcola gli indicatori, approva e avvia la stesura.

La conferma in blocco vale solo per gli esercizi con almeno quattro quadrature eseguite e tutte superate. Il percorso si ferma prima della stesura se una quadratura non torna o restano dati da verificare. Se la banca dati non ha bilanci, si ferma al passo 2 e chiede di caricarne uno. Per avere più esercizi va attivato «Storico di bilancio e rischi» nelle impostazioni.

## Banca dati delle imprese (Openapi)

Facoltativa. Al passo 1, con la partita IVA, il plugin interroga la banca dati Openapi (servizio *Company Full* o *Company Advanced*, a scelta nelle impostazioni) e:

- propone i campi dell'anagrafica (ragione sociale, forma giuridica, ATECO, sedi, provincia, dimensione e macro-settore per i benchmark); il consulente sceglie quali usare;
- salva la risposta come documento **A7** del report: un testo a righe numerate, citabile come gli altri documenti, con anagrafica, sedi, soci e quote, cariche, dipendenti e appartenenza a un gruppo. La scheda A7 sblocca i capitoli §1, §2, §17 e §20 anche senza visura, che resta comunque il documento di base consigliato.

Regole, tutte deterministiche (nessuna chiamata all'AI):

- **I documenti ufficiali prevalgono sempre.** Nell'anagrafica e nella scheda di inquadramento un dato della visura o del bilancio vince su quello della banca dati.
- **Bilancio dell'ultimo esercizio dalla legenda Openapi.** Le voci identificate da codici (`IIC…`/`IPL…`) sono collegate alle voci del plugin secondo la [legenda pubblicata da Openapi](https://docs.openapi.it/company-legend.html): circa 85 voci di Stato patrimoniale e Conto economico, comprese le righe "esigibili oltre" delle singole voci di crediti e debiti. Sulle voci della banca dati il plugin esegue 10 controlli di quadratura (attivo, passivo, crediti, debiti, A − B, risultato ante imposte, utile).
- **Come si usano.** Se c'è anche il bilancio dello stesso esercizio, i valori concordi risultano "confermati da 2 fonti"; se differiscono prevale il bilancio, con la regola tracciata e il valore scartato visibile nella sala confronti. Se il bilancio manca, i dati restano "da verificare": si confermano voce per voce oppure, solo se tutte le quadrature della banca dati sono superate, in blocco dal passo 4 (ogni voce resta firmata, con data e nota). Una nuova consultazione annulla le conferme in blocco precedenti.
- **Storico di bilancio e rischi (scheda A8, facoltativa).** Se nelle impostazioni è attivo il servizio Risk «credit score top» (`IT-creditscore-top`), la stessa ricerca acquisisce fino a tre esercizi di bilancio **riclassificato** dalla banca dati, con 8 quadrature per anno, più protesti, procedure e pregiudizievoli (anche sugli esponenti), capogruppo con patrimonio e risultato, variazioni anagrafiche. Le voci accorpate dalla banca dati sono trattate così: B.7 = «Costi per servizi» − «Spese per godimento beni di terzi» (la banca dati li somma); C = risultato corrente − risultato operativo; accantonamenti e proventi finanziari solo quando valgono zero; debiti verso fornitori e crediti verso clienti solo quando il totale è certo. Ogni valore ricavato riporta la formula e i numeri di partenza. Rating, indici e confronto settoriale della banca dati restano nella scheda, per consultazione, e non entrano nei calcoli.
- **Fonti tra loro.** Bilancio depositato > scheda A7 (voce per voce) > scheda A8 (riclassificata). Le schede A7 e A8 sbloccano anche i capitoli di bilancio (§3-§7, §9, §16, §21, §22 e gli altri che richiedono B1); i dati che arrivano solo dalla banca dati restano "da verificare" finché non vengono confermati (in blocco solo per gli esercizi con quadrature superate).
- **Cosa resta non valutabile con la sola scheda A8** negli esercizi precedenti: posizione finanziaria netta e indicatori collegati (manca il dettaglio dei debiti finanziari diversi dalle banche), giorni di incasso e pagamento quando clienti e fornitori non sono certi, riserve di utili (e quindi la voce X2 dello Z-Score). Per l'ultimo esercizio li fornisce la scheda A7.
- **Limiti.** La scheda A7 riguarda un solo esercizio: per indici di andamento, rendiconto finanziario e capitale circolante servono la scheda A8 o un altro bilancio. Con Company Advanced, o se la risposta non contiene le voci, si usano solo fatturato e patrimonio netto.
- **Non si usano** gli indici e i margini già calcolati dalla banca dati: le formule non sono documentate. Forme giuridiche e cariche sono tradotte con le tabelle della stessa legenda (`references/openapi-legenda.json`).
- **Avvisi automatici**: dati non aggiornati da oltre un anno, ultimo bilancio datato, denominazione incoerente con la forma giuridica, quote dei soci che non sommano a 100, unità locali in Sicilia con sede legale altrove.
- **Dati personali minimi**: di amministratori, sindaci e soci persone fisiche si conservano solo nome e carica (niente codice fiscale, data e luogo di nascita, età, genere); non si conservano recapiti.
- **Costi**: una partita IVA già consultata viene ripresa dalla memoria senza costi per i giorni di "Memoria delle estrazioni"; ogni consultazione a pagamento entra nella stima di spesa del report al prezzo indicato nelle impostazioni.

Configurazione: in `wp-config.php` `define('INTEGRA_REPORT_OPENAPI_KEY', '…');` (oppure il campo Token in **Impostazioni**), poi servizio e prezzo per consultazione. Se la banca dati risponde in modo asincrono, l'interfaccia propone "Controlla di nuovo" (nessun nuovo addebito).

## Grafici e cruscotto di sintesi

Ogni report si apre con un **cruscotto di sintesi**: i numeri chiave dell'ultimo esercizio con variazione e andamento, ricavi/EBITDA/utile negli esercizi, margini, la "pagella" degli indicatori (giudizio con icona e testo rispetto alla soglia) e la composizione di impieghi e fonti. Nei capitoli i grafici compaiono subito dopo la tabella a cui si riferiscono: struttura patrimoniale anno per anno (§3), dal valore della produzione all'utile e andamento (§4), margini, liquidità e pagella (§5), ROE e ROI (§5), flussi del rendiconto (§6), Z-Score sulle aree di rischio (§7), PFN (§9), ciclo di cassa (§10), DSCR (§13), scenari di stress (§14), capitale circolante (§16), scala del rating (§21).

- I grafici usano **solo valori già calcolati dal motore**: nessun numero nuovo; se un indicatore non è valutabile, il grafico non compare.
- Sono disegnati in SVG dal server (classe `IR_Charts`) con regole fisse: una sola scala per grafico, palette categoriale validata per il daltonismo (al massimo tre serie insieme), colori di stato sempre accompagnati da icona e testo, etichette selettive.
- Nel **file Word** i grafici sono immagini: al download il browser converte gli stessi SVG in PNG ad alta risoluzione e li invia al server (`POST /reports/{id}/charts`), legate all'impronta del disegno. Nella **stampa** e nel **PDF generato sul server** (classe `IR_Pdf`, `GET /reports/{id}/pdf`) sono gli stessi SVG, vettoriali.
- **Copertina**: logo Integra compreso nel plugin (`assets/img/`), sostituibile da Impostazioni › Logo dello studio con un PNG o JPG della Libreria media, tipo di report, nome dell'azienda in grande, tre numeri chiave dell'ultimo esercizio (ricavi con variazione, EBITDA margin, rating interno o utile) e il giudizio sintetico sugli indicatori (adeguati, da tenere d'occhio, critici, con icona e testo); data, studio e firma del consulente a piè di pagina. Stessa copertina a schermo, in stampa, nel PDF e nel Word.
- Finalità **G — Check-up economico-finanziario da banca dati**: capitoli scelti per i dati delle schede A7/A8, copertina "Check-up Economico-Finanziario", premessa che dichiara fonti, data della consultazione e controlli di quadratura, e un paragrafo sugli approfondimenti possibili con la documentazione interna.

## Parametri normativi

Soglie, benchmark di settore, aliquote ZES, soglie CCII e tabella del rating sono parametri orientativi del modello, raccolti in `includes/class-ir-params.php` (valori della skill, normativa aggiornata a **maggio 2026**). Si aggiornano senza toccare il codice da **Impostazioni › Parametri normativi** inserendo solo le chiavi da modificare in JSON. Ogni report riporta la versione dei parametri usata.

Prima di un report da consegnare, verificare in particolare: aliquote e coefficiente di riparto ZES Unica, soglie dell'art. 25-novies CCII, aliquota IRAP regionale.

## Sviluppo

- Codice PHP in `integra-report/includes/`, interfaccia in `integra-report/assets/` (JavaScript puro, nessun passaggio di build).
- Test del motore di calcolo (senza WordPress né API): `php integra-report/tests/run-tests.php`
- Chiamate API tramite SDK ufficiale `anthropic-ai/sdk` (streaming, structured output per l'estrazione, citazioni per i capitoli qualitativi, prompt caching, fallback lato server in caso di rifiuto). Modello predefinito: Claude Opus 5.5.

### Creare lo zip

```bash
cd integra-report && composer install --no-dev --optimize-autoloader
```

```bash
./bin/build-zip.sh
```

Lo zip (con la cartella `vendor/` inclusa e senza i test) viene creato in `dist/`.
