# Aggregate Clicks — statistiche di clic e aperture per phpList, senza tracciare le persone (versione 1.2.0)

*[Read in English](README.md)*

Storico versioni (dettagli in [CHANGELOG.md](CHANGELOG.md)):
- **1.2.0** (26/11/2026): interfaccia in **inglese con traduzione italiana automatica** (lingua dell'admin di phpList, file `lang/it.php`); le pagine pubbliche di `/go/` seguono la lingua del browser. In italiano i testi restano quelli di prima.
- **1.1.0** (24/11/2026): **conteggio aggregato e anonimo delle aperture**, facoltativo e **disattivato per impostazione predefinita**: pixel `/go/o/<token-campagna>.gif` identico per tutti i destinatari della campagna, contatori solo per campagna e giorno, `/go/o/` escluso dagli access log e da mod_evasive. Statistiche delle aperture nella pagina del plugin, nel dettaglio campagna e nella colonna di stato delle campagne sospese. Trigger «non si cancella» anche sulle tabelle nuove. Vedi «Aperture aggregate».
- **1.0.2** (21/11/2026): le righe dei link **non si cancellano mai** (trigger `…_link_nodelete` che rifiuta i DELETE; tolte dal README le istruzioni che cancellavano righe); un link inesistente o malformato non mostra più «Link non trovato» ma **reindirizza alla home** (`fallback_url`) e annota data e token in `missing.log`; tollerata la punteggiatura in coda al token.
- **1.0.1** (20/11/2026): `messageStatus` non restituisce più nulla per le campagne in invio (prima nascondeva velocità e ETA di phpList).
- **1.0.0** (20/11/2026): prima versione.

Statistiche dei clic **solo aggregate** per phpList 3.6.x e 3.7.0 (in produzione su 3.7.0; hook identici in 3.6.6 e 3.6.16).
Funziona con PHP 7.2–8.3, sia web sia CLI.

Ogni link http/https di una campagna diventa `https://<sito>/go/<id>`.
- L'URL è identico per tutti i destinatari e `<id>` è un token casuale base62 di 11 caratteri.
- L'endpoint `/go/` incrementa un contatore per link e per giorno, poi reindirizza (302).
- Non salva IP, user agent, referer, cookie né altri dati della richiesta, quindi **non è possibile risalire a chi ha cliccato**.
- I numeri sono clic totali, non persone uniche.

## Come funziona
- **Riscrittura** con gli hook `parseOutgoingHTMLMessage` / `parseOutgoingTextMessage`.
  - In `sendEmail()` vengono chiamati *dopo* l'espansione dei placeholder e *prima* del click tracking di phpList e degli UTM (`google_track`).
  - Un link viene riscritto solo se compare tale e quale nel contenuto della campagna *prima* della personalizzazione (template, testo, footer dalla cache di phpList).
  - Restano invariati:
    - i link nati da placeholder ([UNSUBSCRIBE], [PREFERENCES], [FORWARD], URL con [EMAIL] o attributi);
    - le pagine di phpList (la cartella di phpList sul sito);
    - i link con uid/email/uniqid del destinatario;
    - mailto:, tel:, ancore e link non http;
    - i link il cui testo visibile è un URL.
  - Solo gli `href` di `<a>` e `<area>`, mai gli `src`.
  - Gli header (List-Unsubscribe) non vengono toccati.
- **UTM:** se la campagna ha `google_track`, phpList aggiunge gli UTM al link /go/ dopo il plugin. L'endpoint li porta nell'URL di destinazione (`utm_*`, `pk_*`, `mtm_*`), sostituendo quelli con lo stesso prefisso, come fa phpList.
- **Bot:** le richieste HEAD e gli user agent di scanner e anteprime (Safe Links/BingPreview, Barracuda, Proofpoint, Mimecast, GoogleImageProxy, ecc.) vanno in `bot_clicks`. Lo user agent serve solo a classificare la richiesta.
- **Link inesistente o malformato:** 302 verso `fallback_url` (la home del sito), con `Cache-Control: no-store`. In `missing.log` (accanto al config dell'endpoint, fuori dal webroot) viene scritta una riga `AAAA-MM-GG<TAB>token`, **nient'altro** (niente IP, user agent, referer). I token malformati non vengono annotati; il file smette di crescere a 5 MB. La punteggiatura rimasta attaccata al link (`/go/AbC123xyz09.`) viene ignorata.
  - Normalmente compaiono token inventati da scanner antiphishing (IP OVH, user agent a rotazione, pochi minuti dopo ogni invio, mai un 302): provano un indirizzo inesistente accanto a quello vero per vedere se il sito fa cloaking. Non sono link persi.
- **DB irraggiungibile:** l'endpoint usa la copia `token → URL` in `cache_dir` e reindirizza senza contare. Se non trova la copia, mostra una pagina di cortesia (503).
- **Disattivazione:** spegnendo il plugin, le nuove campagne tornano ad avere i link diretti. `/go/` è indipendente da phpList e continua a funzionare per le email già inviate.

## Aperture aggregate (1.1.0)
Conteggio delle aperture **aggregato e anonimo**, pensato per le linee guida del Garante sui tracking pixel (par. 5): l'elemento è identico per tutti i destinatari della campagna, non è collegato al singolo e non si conserva nessun dato tecnico della richiesta.

**Attivazione.** Configurazione → Impostazioni → «Clic aggregati»:
- `aggregateclicks_open_pixel` — *Aperture aggregate: aggiungi alle email HTML il pixel anonimo*. **Predefinito: No.** Vale per i messaggi spediti dopo il cambio: phpList legge le impostazioni all'avvio di ogni processqueue, quindi una campagna già in invio cambia dal giro di cron successivo.
- `aggregateclicks_open_pixel_test_ids` — ID delle campagne di prova con il pixel attivo anche se l'impostazione generale è No (separati da virgola). Serve per provare senza toccare le campagne reali; svuotarlo dopo le prove.
- **Disattivare:** rimettere `aggregateclicks_open_pixel` a No (e svuotare gli ID di prova). Le email già spedite continuano a caricare il pixel, che risponde sempre: lasciare `/go/o/` attivo.

**Il pixel.**
- Al momento dell'invio, nell'hook `parseOutgoingHTMLMessage` (dopo la riscrittura dei link), il plugin aggiunge **in fondo alla parte HTML** un'immagine 1×1: `<img src="https://<sito>/go/o/<token>.gif" width="1" height="1" alt="" …>`, subito prima dell'ultimo `</body>` (o di `</html>`, o in coda se il contenuto è un frammento: phpList lo racchiude poi in `<body>`).
- **Mai nella parte testo** (`parseOutgoingTextMessage` non lo aggiunge).
- `<token>` è casuale (16 caratteri base62, non sequenziale), **uno per campagna**, creato al primo messaggio e salvato in `_campaign`: **identico byte per byte per tutti i destinatari**. Nell'URL non c'è uid, email, attributo o altro dato del destinatario, e non ci sono parametri di query.
- L'hook gira dopo l'espansione dei placeholder di phpList: il plugin non tocca placeholder, link personali (disiscrizione, preferenze) né header.
- **Non reintroduce il tracciamento individuale di phpList:** niente `[USERTRACK]`, niente `ut.php`. `ALWAYS_ADD_USERTRACK` e `CLICKTRACK` devono restare 0.
- `EMBEDEXTERNALIMAGES` deve restare false e il plugin `embedremoteimages` disattivato: altrimenti il server scaricherebbe il pixel al momento dell'invio e lo incorporerebbe nella mail.

**L'endpoint `/go/o/` (`<docroot>/go/open.php`).**
- Risponde **sempre** con una GIF trasparente 1×1 (42 byte), anche se il token non esiste o è malformato: `Content-Type: image/gif`, `Cache-Control: no-store, no-cache, must-revalidate`, `Pragma: no-cache`, nessun cookie. Qualunque metodo riceve la GIF; contano solo GET e HEAD.
- Con un token valido incrementa il contatore della campagna per il giorno corrente, con **una sola query** (`INSERT … SELECT … ON DUPLICATE KEY UPDATE`), senza bootstrap di phpList e senza sessioni. Sotto PHP-FPM la GIF parte prima del conteggio (`fastcgi_finish_request`).
- Due colonne: `opens` (tutte le richieste) e `auto_opens` (quelle riconoscibili come automatiche: HEAD, user agent vuoto, **Apple Mail Privacy Protection** — i proxy Apple usano lo user agent `Mozilla/5.0` e nient'altro —, **Google Image Proxy** di Gmail, proxy Yahoo, scanner di sicurezza e anteprime). Lo user agent serve solo a scegliere la colonna.

**Cosa NON viene salvato.** IP, user agent, referer, cookie, ora esatta, parametri, token sconosciuti: niente, da nessuna parte. Le tabelle contengono solo `messageid`, giorno e due contatori. L'endpoint non scrive file e non ha un log dei token mancanti (a differenza di `/go/`).

**Esclusione dai log del server** (fuori dal plugin, una volta per dominio; l'esempio è per cPanel):
- con i log a pipe di cPanel i `CustomLog` sono globali (domlog, bytes_log, traffic) e tutti hanno `env=!isproxyrequest`;
- l'include del vhost `/etc/apache2/conf.d/userdata/{std,ssl}/2_4/<utente>/<dominio>/aggregateclicks-pixel.conf` contiene `SetEnvIf Request_URI "^/go/o/" isproxyrequest aggregateclicks_pixel`: le richieste del pixel non finiscono in nessun log;
- gli include di `userdata` sopravvivono ai rebuild di cPanel (dopo averli creati: `/scripts/rebuildhttpdconf`, `apachectl -t`, `apachectl -k graceful`).
- Verifica: `curl -s -o /dev/null https://<dominio>/go/o/ProvaLog1234567.gif` e poi `grep -c ProvaLog1234567 /var/log/apache2/domlogs/<utente>/<dominio>-ssl_log` → 0.

**mod_evasive** (solo dove c'è): conta le richieste per coppia (IP, URI). Il pixel ha lo stesso URI per tutti e i proxy di Apple e Google arrivano da pochi IP, quindi dopo `DOSPageCount` richieste scatterebbe il 429. Il modulo 1.10.1 non ha esclusioni per URL: nell'include SSL una riscrittura interna rende unico l'URI che mod_evasive vede:
```apache
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteRule "^/go/o/([^/]+)$" "/go/o/%{ENV:UNIQUE_ID}/$1" [PT,L]
</IfModule>
```
L'URL pubblico non cambia e `open.php` legge il token dall'URI originale. Resta il limite per IP su tutto il sito (`DOSSiteCount`).

**Statistiche.** Pagina del plugin: nell'elenco le colonne «Aperture (stima, totali)» ed «escluse le automatiche», ciascuna con la sua percentuale sugli inviati («Aperture/inviati», come «Clic/inviati»; contando anche le aperture ripetute può superare il 100%); nel dettaglio, i totali con le stesse percentuali e l'andamento per giorno. Dettaglio campagna di phpList: riga «Clic e aperture aggregati». Lista campagne: aperture accanto ai clic per le campagne **sospese**; per quelle **in invio** il plugin non restituisce nulla, per non togliere velocità ed ETA di phpList (vedi «Pagina statistiche»). Accanto ai dati c'è sempre la nota: *«Stima aggregata: Apple Mail e altri client aprono automaticamente le e-mail; il dato non distingue persone né aperture ripetute.»*

**Limiti.** È una stima. Apple Mail scarica le immagini al recapito anche se la mail non viene letta; Gmail le scarica alla prima apertura e poi le tiene in cache; molti client bloccano le immagini; la stessa persona che apre tre volte conta tre aperture. La colonna «automatiche» è una stima per difetto: un proxy con uno user agent da browser non è riconoscibile.

## Traduzioni
L'interfaccia è scritta in inglese. Se la lingua dell'admin di phpList è l'italiano, i testi vengono da `plugins/AggregateClicksPlugin/lang/it.php` e i numeri usano il formato italiano (1.234,56). Le pagine pubbliche di `/go/` (che i destinatari vedono solo se il database non risponde o con un metodo sbagliato) seguono la lingua del browser.

Per aggiungere una lingua basta copiare `lang/it.php` in `lang/<codice>.php` (il codice lingua di phpList, es. `fr`, `de`, `pt_BR`) e tradurre i valori, lasciando i segnaposto `%s`/`%d`.

**Trigger già esistenti:** chi aggiorna dalla 1.1.0 tiene i trigger creati allora, con il messaggio in italiano; le installazioni nuove li creano con il messaggio in inglese. Il comportamento è identico.

## Tabelle (InnoDB, create all'attivazione)
- `<prefix>AggregateClicksPlugin_link`: `id`, `token` (univoco), `messageid`, `urlhash` (sha1, univoco con messageid), `url`, `created`
  - **Le righe non si cancellano mai**, per nessun motivo: né eliminando una campagna (phpList non tocca questa tabella in `deleteMessage()`, e il plugin non ha hook di cancellazione), né nelle pulizie delle campagne di test. Un token finito in una email deve funzionare per sempre. Una campagna eliminata lascia righe «orfane»: sono innocue e la pagina statistiche non le mostra.
  - Un trigger impedisce le cancellazioni: vedi la sezione seguente.

## Trigger `phplist_AggregateClicksPlugin_link_nodelete`
**Perché esiste.** Una volta la pulizia manuale di una campagna di prova ha cancellato anche i suoi link, e il giorno dopo il link della mail già ricevuta rispondeva «link non trovato». Né phpList né il plugin cancellano queste righe: il rischio vero sono le operazioni a mano (pulizie, script, test). Il trigger le blocca nel database, qualunque sia la loro origine.

**Cosa fa.** `BEFORE DELETE` su `<prefix>AggregateClicksPlugin_link`: qualunque `DELETE`, anche di una sola riga, fallisce con l'errore `1644 (45000): AggregateClicksPlugin: i link /go/ non si cancellano mai (romperebbero le email inviate)`. Se vedi questo errore, il blocco è voluto: non è un guasto. Le altre tabelle non sono protette (`_click` e le tabelle di phpList).

**Cosa non ferma.** `TRUNCATE TABLE` e `DROP TABLE` non attivano i trigger: non vanno mai usati su questa tabella. `DROP TABLE` elimina anche il trigger.

**Come si crea.** Il plugin prova a crearlo all'attivazione (`createNoDeleteTrigger()`). Se l'utente MySQL di phpList non ha il privilegio TRIGGER, va creato da root:
```sql
CREATE TRIGGER phplist_AggregateClicksPlugin_link_nodelete BEFORE DELETE ON phplist_AggregateClicksPlugin_link
  FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'AggregateClicksPlugin: i link /go/ non si cancellano mai (romperebbero le email inviate)';
```
Per controllare che ci sia (deve restituire 1):
```sql
SELECT COUNT(*) FROM information_schema.triggers
 WHERE trigger_schema = DATABASE() AND trigger_name = 'phplist_AggregateClicksPlugin_link_nodelete';
```

**Come si disattiva, consapevolmente.** Serve solo per la disinstallazione definitiva, o se una riga va davvero tolta (per esempio un URL inserito per errore e mai spedito):
```sql
DROP TRIGGER phplist_AggregateClicksPlugin_link_nodelete;
-- … operazione, dopo un dump della tabella …
-- e poi, se il plugin resta in uso, ricrearlo con il CREATE TRIGGER qui sopra
```
Prima di toglierlo, chiediti se quel link è finito in qualche email: in quel caso, dopo la cancellazione chi lo apre finisce sulla home.

**Dopo un ripristino del database va ricontrollato, e se manca va ricreato.** Il trigger è un oggetto del DB e non sta nei file del plugin. Si perde se:
- si ripristina da un backup fatto prima della creazione del trigger;
- il dump è stato fatto con `mysqldump --skip-triggers`, oppure con esportazioni che di solito non includono i trigger (alcune configurazioni di phpMyAdmin, export di sole tabelle o di soli dati);
- la tabella viene ricreata (`DROP` + `CREATE`, o la migrazione in un altro DB).

Un `mysqldump` normale include i trigger. Dopo ogni ripristino, migrazione o upgrade di phpList che tocca il DB, esegui la query di controllo e, se dà 0, il `CREATE TRIGGER`.
- `<prefix>AggregateClicksPlugin_click`: `linkid`, `day`, `clicks` (esclusi i bot), `bot_clicks`; PK (`linkid`, `day`)
- **1.1.0** `<prefix>AggregateClicksPlugin_campaign`: `messageid` (PK), `open_token` (univoco), `created`. Trigger `…_campaign_nodelete`: un token finito nelle email non si cancella.
- **1.1.0** `<prefix>AggregateClicksPlugin_open`: `messageid`, `day`, `opens`, `auto_opens`; PK (`messageid`, `day`). Trigger `…_open_nodelete`.
  - Su un'installazione 1.0.x già attiva le due tabelle e i trigger si creano da soli alla prima occasione (`ensureSchema()`, guidato da `aggregateclicks_schema` in config), oppure da root con lo stesso DDL di `createTables()`. Se l'utente MySQL non ha il privilegio TRIGGER, i trigger vanno creati da root come quello dei link (stessa sintassi, messaggi «i token del pixel /go/o/ non si cancellano mai» e «i contatori delle aperture non si cancellano mai»).
  - Le stesse regole del trigger dei link valgono per tutti e tre: controllarli dopo ogni ripristino (`SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = DATABASE();` → 3 righe).

## File
```
admin/plugins/AggregateClicksPlugin.php          classe del plugin (hook, installazione tabelle)
admin/plugins/AggregateClicksPlugin/Rewriter.php riscrittura dei link (senza dipendenze, testabile)
admin/plugins/AggregateClicksPlugin/stats.php    pagina statistiche
admin/plugins/AggregateClicksPlugin/go/          sorgente dell'endpoint (da copiare nel docroot)
admin/plugins/AggregateClicksPlugin/config.sample.php  esempio di config dell'endpoint
<docroot>/go/index.php, <docroot>/go/.htaccess   endpoint pubblico (/go/<token>)
<docroot>/go/open.php                            pixel di apertura (/go/o/<token>.gif, 1.1.0)
/etc/apache2/conf.d/userdata/{std,ssl}/2_4/<utente>/<dominio>/aggregateclicks-pixel.conf   /go/o/ fuori dai log (e da mod_evasive)
<home>/aggregateclicks/config.php (600)          config dell'endpoint, fuori dal webroot
<home>/aggregateclicks/cache/                    copia di riserva token → URL
<home>/aggregateclicks/missing.log               data e token dei link non trovati
/etc/logrotate.d/aggregateclicks                 rotazione settimanale di missing.log (facoltativa)
```

## Installazione
Prima di iniziare:
- `CLICKTRACK` deve essere 0 in config.php. Con CLICKTRACK attivo phpList avvolgerebbe i link /go/ in lt.php, cioè di nuovo tracciamento individuale.
- Controllare le campagne in coda (`submitted`/`inprocess`): il plugin vale per i messaggi spediti dopo l'attivazione, compresi i destinatari restanti di una campagna già in corso.

1. **Plugin:** copiare `plugins/AggregateClicksPlugin.php` e la cartella `plugins/AggregateClicksPlugin/` di questo repository in `admin/plugins/` di phpList (file 644, cartelle 755). Al primo caricamento phpList lo registra come **disattivato**.
2. **Endpoint:**
   ```bash
   mkdir <docroot>/go && cp admin/plugins/AggregateClicksPlugin/go/{index.php,open.php,.htaccess} <docroot>/go/
   mkdir -p ~/aggregateclicks/cache && chmod 700 ~/aggregateclicks && chmod 750 ~/aggregateclicks/cache
   cp admin/plugins/AggregateClicksPlugin/config.sample.php ~/aggregateclicks/config.php && chmod 600 ~/aggregateclicks/config.php
   ```
   - In `config.php` indicare `phplist_config` (percorso del config.php di phpList), `cache_dir` e `fallback_url` (home del sito, es. `https://www.example.org/`).
   - Il percorso del config si ricava da solo: due livelli sopra `go/` (`/home/UTENTE/public_html/go` → `/home/UTENTE/aggregateclicks/config.php`). Se il docroot è diverso, si può impostare `SetEnv AGGREGATECLICKS_CONFIG /percorso/config.php`.
   - Da root, `/etc/logrotate.d/aggregateclicks` per `missing.log` (`weekly`, `rotate 8`, `compress`, `missingok`, `notifempty`, `create 0640 UTENTE UTENTE`, `su UTENTE UTENTE`: la cartella non è di root, senza `su` logrotate la rifiuta).
3. **`.htaccess` del docroot:**
   - Se ha un redirect http→https con `RewriteRule ^(.*)$ https://dominio/$1` e `RewriteOptions InheritDownBefore`, escludere `/go/` oppure usare `%{REQUEST_URI}`: dentro `go/` `$1` è relativo e il redirect perderebbe `go/`.
   - Senza `InheritDownBefore` il problema non c'è.
4. **Prova** (prima di attivare il plugin):
   - `curl -I https://dominio/go/NonEsiste123` → 302 verso la home, e in `missing.log` compare la riga;
   - per provare un redirect vero si inserisce una riga con `messageid` 0 e token `Prova000001`: **la riga resta** (non si cancella, vedi Tabelle). Non dà fastidio: nessuna campagna ha id 0.
   - I test automatici (`tests/` in questo repository) lavorano su tabelle separate `actest_…` create e poi eliminate dal test, mai su quelle vere.
5. **Attivazione:** in phpList, Configurazione → Plugin → *Aggregate Clicks* → Abilita. Le tabelle vengono create in InnoDB.
6. **Impostazioni** (Configurazione → Impostazioni → «Clic aggregati»):
   - `aggregateclicks_base_url`: es. `https://www.example.org/go/`; vuoto = `https://<website>/go/`.
   - `aggregateclicks_cache_dir`: lo stesso valore di `cache_dir`.
7. **Verifica:** inviare una campagna di prova a un solo indirizzo e controllare nel sorgente:
   - i link sono `/go/<id>`;
   - disiscrizione e preferenze sono invariati;
   - List-Unsubscribe è intatto.

   Poi aprire Statistiche → «Clic aggregati».

Nota sulle versioni di PHP: nessuna sintassi PHP 8, quindi funziona anche dove web e CLI usano versioni diverse (per esempio 7.4 e 8.1). Testato su 7.2, 7.4 e 8.3, con lint anche su 8.0 e 8.2.

## Pagina statistiche
Si trova in Statistiche → «Clic aggregati» (`admin/?page=stats&pi=AggregateClicksPlugin`).
- **Ricerca** (in cima alla pagina): casella combinata con l'elenco delle campagne presenti nelle statistiche (`<datalist>`, «ID – oggetto», le 1.000 più recenti). Scegliendo una voce, o scrivendo l'ID di una campagna, si apre il dettaglio; un testo filtra l'elenco per oggetto (anche con apostrofi; `%` e `_` valgono come caratteri normali) e la paginazione mantiene il filtro.
- **Elenco delle campagne:** inviati (contatori di phpList), clic totali, clic esclusi i bot, rapporto clic/inviati.
- **Dettaglio:** clic per link e per giorno, esportazione CSV.
- **Dettaglio campagna di phpList** (`?page=message&id=N`): riga «Clic aggregati» (hook `viewMessage`).
- **Lista campagne:** il totale compare nella colonna di stato **solo per le campagne sospese** (hook `messageStatus`).
  - **Per le campagne in invio il plugin non restituisce nulla, di proposito.** In `actions/msgstatus.php` (3.6.6 e 3.6.16), se un plugin restituisce qualcosa per una campagna `inprocess`, phpList salta il calcolo di velocità (msg/ora) e fine prevista (ETA) e mostra solo l'output del plugin. Era il difetto della 1.0.0, corretto nella 1.0.1.
  - Per le campagne inviate phpList riscrive la colonna e non esiste un hook per aggiungere colonne.
  - I clic delle campagne in invio si vedono nel dettaglio campagna e nella pagina statistiche.
- **Chi la vede:** solo gli amministratori di phpList. I superuser vedono tutte le campagne, gli altri solo le proprie.

## Prestazioni
- `/go/` fa una select per token e un `INSERT … ON DUPLICATE KEY UPDATE`, con query preparate, timeout di connessione 2 s e di lettura 3 s.
- `/go/o/` fa una sola query (`INSERT … SELECT … ON DUPLICATE KEY UPDATE`) dopo aver già inviato la GIF; gli stessi timeout.
- Con **suPHP** ogni richiesta avvia un nuovo php-cgi: su un VPS a 2 CPU il limite è di circa 8 richieste al secondo, anche per un PHP di una riga.
- Con **PHP-FPM** il costo dello spawn sparisce.

## Disinstallazione
1. Configurazione → Plugin → disabilita. Le nuove campagne tornano ai link diretti e senza pixel.
2. **Lasciare `/go/` attivo** finché servono i link delle email già inviate.
3. Si possono togliere i file del plugin (`admin/plugins/AggregateClicksPlugin*`), ma **`<docroot>/go/` (anche `open.php`), gli include Apache, `~/aggregateclicks/` e le tabelle restano**: le email già inviate vengono aperte anche dopo anni, e senza tabella ogni link porterebbe alla home invece che alla pagina giusta. Anche il trigger resta.
4. Solo se si decide che i link delle email inviate non contano più: dump delle due tabelle, `DROP TRIGGER phplist_AggregateClicksPlugin_link_nodelete;`, poi le tabelle. Togliere anche `/etc/logrotate.d/aggregateclicks`.

## Test
```sh
php tests/test_rewriter.php                          # test unitari, senza database
DB=phplist PHPLIST_CONFIG=/percorso/lists/config/config.php tests/test_endpoint_cli.sh
DB=phplist PHPLIST_CONFIG=/percorso/lists/config/config.php tests/test_open_endpoint_cli.sh
```

## Licenza
AGPL-3.0-or-later, come phpList. Autore: Alberto Santambrogio (OneCoffee).
