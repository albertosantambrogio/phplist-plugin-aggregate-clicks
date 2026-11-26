<?php
/**
 * AggregateClicksPlugin per phpList 3.6.x
 *
 * Statistiche dei clic SOLO aggregate: ogni link http/https di una campagna diventa
 * <base>/go/<token>, uguale per tutti i destinatari. L'endpoint /go/ conta i clic per
 * link e per giorno senza salvare nulla della richiesta (IP, user agent, referer, cookie).
 *
 * Dalla 1.1.0, opzionale (impostazione aggregateclicks_open_pixel, predefinito NO): conteggio
 * aggregato e anonimo delle aperture. In fondo alla parte HTML (mai nel testo) un'immagine 1x1
 * <base>/go/o/<token-campagna>.gif, IDENTICA per tutti i destinatari della campagna; /go/o/
 * conta solo per (campagna, giorno), senza salvare nulla della richiesta.
 *
 * Il plugin non cancella MAI righe dalla tabella dei link (nemmeno quando si elimina una campagna):
 * ogni token finito in una email deve continuare a funzionare. Un trigger nel DB rifiuta i DELETE.
 *
 * Vedi AggregateClicksPlugin/README.md per installazione, configurazione e disinstallazione.
 * Compatibile phpList 3.6.6 - 3.7.0, PHP 7.2 - 8.3.
 */
if (!defined('PHPLISTINIT')) {
    exit;
}

class AggregateClicksPlugin extends phplistPlugin
{
    const PLUGIN_VERSION = '1.1.0';
    /** versione dello schema del DB: se quella salvata e' piu' vecchia, le tabelle mancanti si creano da sole */
    const SCHEMA_VERSION = 2;

    public $name = 'Aggregate Clicks';
    public $version = self::PLUGIN_VERSION;
    public $authors = 'OneCoffee';
    public $description = 'Statistiche dei clic (e, se attivato, delle aperture) solo aggregate: URL /go/ identici per tutti i destinatari, nessun dato personale.';
    public $documentationUrl = '';
    public $enabled = 1;
    // priorita' bassa = gli hook di invio girano dopo quelli degli altri plugin
    public $priority = 1;
    public $coderoot = '';
    public $settings = array();
    public $tables = array();
    public $topMenuLinks = array(
        'stats' => array('category' => 'statistics'),
    );
    public $pageTitles = array(
        'stats' => 'Clic aggregati',
    );
    public $DBstruct = array(
        'link' => array(
            'id' => array('integer unsigned not null primary key auto_increment', 'ID'),
            'token' => array('varchar(16) character set ascii collate ascii_bin not null', 'Token pubblico'),
            'messageid' => array('integer not null', 'Campagna'),
            'urlhash' => array('char(40) character set ascii collate ascii_bin not null', 'sha1 URL'),
            'url' => array('blob not null', 'URL di destinazione'),
            'created' => array('datetime not null', 'Creato'),
            'unique_1' => array('tokenidx (token)', ''),
            'unique_2' => array('msgurlidx (messageid,urlhash)', ''),
        ),
        'click' => array(
            'linkid' => array('integer unsigned not null', 'Link'),
            'day' => array('date not null', 'Giorno'),
            'clicks' => array('integer unsigned not null default 0', 'Clic (esclusi i bot)'),
            'bot_clicks' => array('integer unsigned not null default 0', 'Clic di bot/scanner/HEAD'),
            'primary key' => array('(linkid,day)', ''),
        ),
        // 1.1.0: aperture aggregate
        'campaign' => array(
            'messageid' => array('integer not null primary key', 'Campagna'),
            'open_token' => array('varchar(32) character set ascii collate ascii_bin not null', 'Token pubblico del pixel'),
            'created' => array('datetime not null', 'Creato'),
            'unique_1' => array('opentokenidx (open_token)', ''),
        ),
        'open' => array(
            'messageid' => array('integer not null', 'Campagna'),
            'day' => array('date not null', 'Giorno'),
            'opens' => array('integer unsigned not null default 0', 'Aperture totali (comprese le automatiche)'),
            'auto_opens' => array('integer unsigned not null default 0', 'Di cui automatiche (proxy/prefetch/scanner/HEAD)'),
            'primary key' => array('(messageid,day)', ''),
        ),
    );

    /** @var array [messageid => set di URL ammessi] */
    private $allowed = array();
    /** @var array [messageid => [url => token|false]] */
    private $tokens = array();
    /** @var array [messageid => URL del pixel|false] */
    private $pixels = array();
    private $errorLogged = false;
    private $pixelErrorLogged = false;

    public function __construct()
    {
        $this->coderoot = dirname(__FILE__).'/AggregateClicksPlugin/';
        $this->settings = array(
            'aggregateclicks_base_url' => array(
                'description' => 'Clic aggregati: URL base dei link di redirect, con la barra finale (es. https://www.example.org/go/). Vuoto = https://<sito>/go/',
                'type' => 'text',
                'value' => '',
                'allowempty' => true,
                'category' => 'Clic aggregati',
            ),
            'aggregateclicks_cache_dir' => array(
                'description' => 'Clic aggregati: cartella fuori dal webroot con la copia dei link, usata da /go/ se il database non risponde (vuoto = nessuna copia)',
                'type' => 'text',
                'value' => '',
                'allowempty' => true,
                'category' => 'Clic aggregati',
            ),
            'aggregateclicks_open_pixel' => array(
                'description' => 'Aperture aggregate: aggiungi alle email HTML il pixel anonimo /go/o/ (stesso URL per tutti i destinatari della campagna, nessun dato personale). Vale per i messaggi spediti dopo il cambio',
                'type' => 'boolean',
                'value' => false,
                'allowempty' => true,
                'category' => 'Clic aggregati',
            ),
            'aggregateclicks_open_pixel_test_ids' => array(
                'description' => 'Aperture aggregate: ID delle campagne di prova con il pixel attivo anche se l\'impostazione generale e\' disattivata (separati da virgola; vuoto = nessuna)',
                'type' => 'text',
                'value' => '',
                'allowempty' => true,
                'category' => 'Clic aggregati',
            ),
        );
        parent::__construct();
    }

    public function adminmenu()
    {
        return array('stats' => 'Clic aggregati');
    }

    // ------------------------------------------------------------------ installazione

    /** Crea le tabelle in InnoDB (Sql_Create_Table del core non specifica il motore) e poi segna il plugin come inizializzato. */
    public function initialise()
    {
        $this->createTables();
        parent::initialise();
    }

    public function createTables()
    {
        $p = $GLOBALS['table_prefix'].__CLASS__.'_';
        Sql_Query('CREATE TABLE IF NOT EXISTS '.$p.'link (
            id integer unsigned not null auto_increment,
            token varchar(16) character set ascii collate ascii_bin not null,
            messageid integer not null,
            urlhash char(40) character set ascii collate ascii_bin not null,
            url blob not null,
            created datetime not null,
            primary key (id),
            unique key tokenidx (token),
            unique key msgurlidx (messageid,urlhash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8', 1);
        Sql_Query('CREATE TABLE IF NOT EXISTS '.$p.'click (
            linkid integer unsigned not null,
            day date not null,
            clicks integer unsigned not null default 0,
            bot_clicks integer unsigned not null default 0,
            primary key (linkid,day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8', 1);
        Sql_Query('CREATE TABLE IF NOT EXISTS '.$p.'campaign (
            messageid integer not null,
            open_token varchar(32) character set ascii collate ascii_bin not null,
            created datetime not null,
            primary key (messageid),
            unique key opentokenidx (open_token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8', 1);
        Sql_Query('CREATE TABLE IF NOT EXISTS '.$p.'open (
            messageid integer not null,
            day date not null,
            opens integer unsigned not null default 0,
            auto_opens integer unsigned not null default 0,
            primary key (messageid,day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8', 1);
        $this->createNoDeleteTrigger();
        $this->createNoDeleteTrigger($this->campaignTable(), 'AggregateClicksPlugin: i token del pixel /go/o/ non si cancellano mai');
        $this->createNoDeleteTrigger($this->openTable(), 'AggregateClicksPlugin: i contatori delle aperture non si cancellano mai');
        SaveConfig('aggregateclicks_schema', self::SCHEMA_VERSION, 0);
    }

    /** Per le installazioni gia' attive (1.0.x): crea le tabelle della 1.1.0 alla prima occasione. */
    public function ensureSchema()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        if ((int) getConfig('aggregateclicks_schema') < self::SCHEMA_VERSION) {
            $this->createTables();
        }
    }

    /**
     * Rete di sicurezza: un DELETE sulla tabella dei link (anche fatto a mano) fallisce.
     * Se l'utente MySQL non ha il privilegio TRIGGER l'errore viene ignorato: va creato da root (vedi README).
     */
    public function createNoDeleteTrigger($table = null, $message = null)
    {
        $table = $table === null ? $this->linkTable() : $table;
        $message = $message === null ? 'AggregateClicksPlugin: i link /go/ non si cancellano mai (romperebbero le email inviate)' : $message;
        $exists = Sql_Fetch_Row_Query(sprintf("select count(*) from information_schema.triggers
            where trigger_schema = database() and trigger_name = '%s_nodelete'", sql_escape($table)), 1);
        if (!empty($exists[0])) {
            return;
        }
        Sql_Query('CREATE TRIGGER '.$table.'_nodelete BEFORE DELETE ON '.$table.' FOR EACH ROW
            SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \''.sql_escape($message).'\'', 1);
    }

    public function linkTable()
    {
        return $GLOBALS['table_prefix'].__CLASS__.'_link';
    }

    public function clickTable()
    {
        return $GLOBALS['table_prefix'].__CLASS__.'_click';
    }

    public function campaignTable()
    {
        return $GLOBALS['table_prefix'].__CLASS__.'_campaign';
    }

    public function openTable()
    {
        return $GLOBALS['table_prefix'].__CLASS__.'_open';
    }

    /** true se la tabella esiste (le pagine admin non devono rompersi se lo schema 1.1.0 non c'e' ancora) */
    public function tableExists($table)
    {
        $row = Sql_Fetch_Row_Query(sprintf("select count(*) from information_schema.tables where table_schema = database() and table_name = '%s'", sql_escape($table)), 1);

        return !empty($row[0]);
    }

    public function baseUrl()
    {
        $base = trim((string) getConfig('aggregateclicks_base_url'));
        if ($base === '') {
            $scheme = !empty($GLOBALS['public_scheme']) ? $GLOBALS['public_scheme'] : 'https';
            $base = $scheme.'://'.getConfig('website').'/go/';
        }

        return rtrim($base, '/').'/';
    }

    // ------------------------------------------------------------------ hook di invio

    public function processPrecachedCampaign($messageid, array &$message)
    {
        // la cache della campagna e' stata (ri)costruita: la whitelist si ricalcola al primo invio
        unset($this->allowed[$messageid]);
    }

    public function parseOutgoingTextMessage($messageid, $content, $destination, $userdata = null)
    {
        return $this->rewrite('text', $messageid, $content, $destination, $userdata);
    }

    public function parseOutgoingHTMLMessage($messageid, $content, $destination, $userdata = null)
    {
        $content = $this->rewrite('html', $messageid, $content, $destination, $userdata);

        return $this->addOpenPixel($messageid, $content);
    }

    // ------------------------------------------------------------------ pixel di apertura (1.1.0)

    private static function truthy($value)
    {
        return $value === true || $value === 1 || in_array(strtolower(trim((string) $value)), array('1', 'true', 'yes', 'on', 'si', 'sì'), true);
    }

    /** ID delle campagne di prova con il pixel sempre attivo */
    public function pixelTestIds()
    {
        $ids = array();
        foreach (preg_split('/[^0-9]+/', (string) getConfig('aggregateclicks_open_pixel_test_ids'), -1, PREG_SPLIT_NO_EMPTY) as $id) {
            $ids[(int) $id] = true;
        }

        return $ids;
    }

    /** Il pixel va messo in questa campagna? (impostazione generale, oppure campagna di prova) */
    public function pixelEnabledFor($messageid)
    {
        if (self::truthy(getConfig('aggregateclicks_open_pixel'))) {
            return true;
        }
        $ids = $this->pixelTestIds();

        return isset($ids[(int) $messageid]);
    }

    /** URL del pixel: <base>/go/o/<token>.gif, uguale per tutti i destinatari. Il token si crea alla prima occorrenza. */
    public function pixelUrl($messageid)
    {
        $messageid = (int) $messageid;
        $token = $this->openTokenFor($messageid);

        return $token === null ? null : $this->baseUrl().'o/'.$token.'.gif';
    }

    public function openTokenFor($messageid)
    {
        $this->ensureSchema();
        $table = $this->campaignTable();
        $select = sprintf('select open_token from %s where messageid = %d', $table, $messageid);
        $row = Sql_Fetch_Row_Query($select, 1);
        if (!empty($row[0])) {
            return $row[0];
        }
        for ($i = 0; $i < 5; ++$i) {
            // se il token collide con quello di un'altra campagna l'insert e' un no-op e la select non trova la riga: si riprova
            Sql_Query(sprintf("insert into %s (messageid, open_token, created) values (%d, '%s', now()) on duplicate key update messageid = messageid",
                $table, $messageid, AggregateClicksRewriter::randomToken(16)), 1);
            $row = Sql_Fetch_Row_Query($select, 1);
            if (!empty($row[0])) {
                return $row[0];
            }
        }

        return null;
    }

    private function addOpenPixel($messageid, $content)
    {
        try {
            $messageid = (int) $messageid;
            if ($messageid <= 0 || !is_string($content) || $content === '' || !$this->pixelEnabledFor($messageid)) {
                return $content;
            }
            if (!class_exists('AggregateClicksRewriter', false)) {
                require_once $this->coderoot.'Rewriter.php';
            }
            if (!isset($this->pixels[$messageid])) {
                if (count($this->pixels) > 20) {
                    $this->pixels = array();
                }
                $url = $this->pixelUrl($messageid);
                $this->pixels[$messageid] = $url === null ? false : $url;
            }
            if ($this->pixels[$messageid] === false) {
                return $content;
            }

            return AggregateClicksRewriter::addOpenPixel($content, $this->pixels[$messageid]);
        } catch (Throwable $e) {
            if (!$this->pixelErrorLogged) {
                $this->pixelErrorLogged = true;
                logEvent('AggregateClicksPlugin: pixel di apertura non aggiunto, campagna '.(int) $messageid.': '.$e->getMessage());
            }

            return $content; // mai bloccare l'invio
        }
    }

    private function rewrite($format, $messageid, $content, $destination, $userdata)
    {
        try {
            $messageid = (int) $messageid;
            if ($messageid <= 0 || !is_string($content) || $content === '') {
                return $content;
            }
            $rw = $this->rewriterFor($messageid, $destination, is_array($userdata) ? $userdata : array());
            $out = $format === 'html' ? $rw->rewriteHtml($content) : $rw->rewriteText($content);

            return is_string($out) ? $out : $content;
        } catch (Throwable $e) {
            if (!$this->errorLogged) {
                $this->errorLogged = true;
                logEvent('AggregateClicksPlugin: errore nella riscrittura dei link, campagna '.(int) $messageid.' inviata con link diretti: '.$e->getMessage());
            }

            return $content; // mai bloccare l'invio
        }
    }

    private function rewriterFor($messageid, $destination, array $userdata)
    {
        if (!class_exists('AggregateClicksRewriter', false)) {
            require_once $this->coderoot.'Rewriter.php';
        }
        if (!isset($this->allowed[$messageid])) {
            $this->allowed[$messageid] = $this->buildAllowed($messageid);
        }
        $personal = array($destination);
        foreach (array('uniqid', 'uuid', 'email') as $k) {
            if (!empty($userdata[$k])) {
                $personal[] = $userdata[$k];
                $personal[] = rawurlencode($userdata[$k]);
                $personal[] = urlencode($userdata[$k]);
            }
        }
        if (!empty($destination)) {
            $personal[] = rawurlencode($destination);
            $personal[] = urlencode($destination);
        }
        $self = $this;

        return new AggregateClicksRewriter(
            $this->baseUrl(),
            function ($url) use ($self, $messageid) {
                return $self->tokenFor($messageid, $url);
            },
            $this->excludedPrefixes(),
            $this->allowed[$messageid],
            $personal
        );
    }

    /** URL presenti nel contenuto della campagna prima della personalizzazione (cache di phpList). */
    private function buildAllowed($messageid)
    {
        $allowed = array();
        $c = isset($GLOBALS['cached'][$messageid]) && is_array($GLOBALS['cached'][$messageid]) ? $GLOBALS['cached'][$messageid] : array();
        foreach (array('content', 'textcontent', 'template', 'template_text', 'htmlfooter', 'textfooter', 'footer') as $k) {
            if (!empty($c[$k]) && is_string($c[$k])) {
                $allowed += AggregateClicksRewriter::extractUrls($c[$k]);
            }
        }

        return $allowed;
    }

    /** Prefissi host+path delle pagine di phpList: mai riscritti. */
    private function excludedPrefixes()
    {
        $dirs = array();
        if (!empty($GLOBALS['website'])) {
            $dirs[] = AggregateClicksRewriter::hostPath($GLOBALS['website'].(isset($GLOBALS['pageroot']) ? $GLOBALS['pageroot'] : '').'/');
        }
        foreach (array('unsubscribeurl', 'preferencesurl', 'forwardurl', 'confirmationurl', 'subscribeurl', 'blacklisturl', 'vcardurl') as $item) {
            $hp = AggregateClicksRewriter::hostPath((string) getConfig($item));
            if ($hp !== '' && strpos($hp, '/') !== false) {
                $dirs[] = substr($hp, 0, strrpos($hp, '/') + 1); // cartella della pagina
            }
        }
        $prefixes = array();
        foreach (array_unique($dirs) as $dir) {
            if (substr_count($dir, '/') > 1) {
                $prefixes[] = $dir; // phpList in una sottocartella (es. sito/mailing/): esclusa tutta
            } else {
                // phpList nella radice del sito: escludi solo le sue pagine, non tutto il sito
                foreach (array('', 'index.php', 'lt.php', 'ut.php', 'dl.php') as $f) {
                    $prefixes[] = $dir.$f.'$';
                }
            }
        }

        return $prefixes;
    }

    /** Token del link (messageid, url): lo crea alla prima occorrenza. */
    public function tokenFor($messageid, $url)
    {
        if (isset($this->tokens[$messageid][$url])) {
            return $this->tokens[$messageid][$url] ?: null;
        }
        if (count($this->tokens) > 20) {
            $this->tokens = array(); // limite memoria nei processqueue lunghi
        }
        $table = $this->linkTable();
        $hash = sha1($url);
        $select = sprintf("select token from %s where messageid = %d and urlhash = '%s'", $table, $messageid, $hash);
        $row = Sql_Fetch_Row_Query($select, 1);
        $token = null;
        if (!empty($row[0])) {
            $token = $row[0];
        } else {
            for ($i = 0; $i < 5 && $token === null; ++$i) {
                $candidate = AggregateClicksRewriter::randomToken(11);
                // se il token collide con un'altra riga, l'update e' un no-op e la select sotto non trova la coppia: si riprova
                Sql_Query(sprintf("insert into %s (token, messageid, urlhash, url, created) values ('%s', %d, '%s', '%s', now())
                    on duplicate key update id = id", $table, $candidate, $messageid, $hash, sql_escape($url)), 1);
                $row = Sql_Fetch_Row_Query($select, 1);
                if (!empty($row[0])) {
                    $token = $row[0];
                }
            }
        }
        if ($token !== null) {
            $this->writeCache($token, $url);
        }
        $this->tokens[$messageid][$url] = $token === null ? false : $token;

        return $token;
    }

    /** Copia di riserva token -> URL per l'endpoint quando il DB non risponde. */
    private function writeCache($token, $url)
    {
        $dir = rtrim(trim((string) getConfig('aggregateclicks_cache_dir')), '/');
        if ($dir === '' || !is_dir($dir) || !is_writable($dir)) {
            return;
        }
        $sub = $dir.'/'.substr($token, 0, 2);
        $file = $sub.'/'.$token;
        if (is_file($file)) {
            return;
        }
        if (!is_dir($sub)) {
            @mkdir($sub, 0750);
        }
        $tmp = $file.'.'.getmypid().'.tmp';
        if (@file_put_contents($tmp, $url) !== false) {
            @chmod($tmp, 0640);
            @rename($tmp, $file);
        }
    }

    // ------------------------------------------------------------------ admin

    public function messageTotals($messageid)
    {
        $row = Sql_Fetch_Row_Query(sprintf('select count(distinct l.id), coalesce(sum(c.clicks),0), coalesce(sum(c.bot_clicks),0)
            from %s l left join %s c on c.linkid = l.id where l.messageid = %d', $this->linkTable(), $this->clickTable(), (int) $messageid), 1);

        return array(
            'links' => isset($row[0]) ? (int) $row[0] : 0,
            'human' => isset($row[1]) ? (int) $row[1] : 0,
            'bot' => isset($row[2]) ? (int) $row[2] : 0,
        );
    }

    /** Aperture aggregate di una campagna: totali e automatiche (0 se lo schema 1.1.0 non c'e' ancora). */
    public function openTotals($messageid)
    {
        static $has = null;
        if ($has === null) {
            $has = $this->tableExists($this->openTable());
        }
        if (!$has) {
            return array('total' => 0, 'auto' => 0, 'human' => 0);
        }
        $row = Sql_Fetch_Row_Query(sprintf('select coalesce(sum(opens),0), coalesce(sum(auto_opens),0) from %s where messageid = %d',
            $this->openTable(), (int) $messageid), 1);
        $total = isset($row[0]) ? (int) $row[0] : 0;
        $auto = isset($row[1]) ? (int) $row[1] : 0;

        return array('total' => $total, 'auto' => $auto, 'human' => max(0, $total - $auto));
    }

    public function statsUrl($messageid = 0)
    {
        return './?page=stats&amp;pi='.__CLASS__.($messageid ? '&amp;id='.(int) $messageid : '').addCsrfGetToken();
    }

    /** Riga aggiuntiva nella pagina di dettaglio della campagna (admin/?page=message&id=N). */
    public function viewMessage($messageid, array $messagedata)
    {
        $t = $this->messageTotals($messageid);
        $o = $this->openTotals($messageid);
        if (!$t['links'] && !$o['total']) {
            return false;
        }
        $parts = array();
        if ($t['links']) {
            $parts[] = sprintf('%s clic totali, %s esclusi i bot (%d link)',
                number_format($t['human'] + $t['bot'], 0, ',', '.'), number_format($t['human'], 0, ',', '.'), $t['links']);
        }
        if ($o['total']) {
            $parts[] = sprintf('aperture (stima): %s totali, %s escluse le automatiche',
                number_format($o['total'], 0, ',', '.'), number_format($o['human'], 0, ',', '.'));
        }

        return array(
            $o['total'] ? 'Clic e aperture aggregati' : 'Clic aggregati',
            implode('<br/>', $parts).sprintf(' &ndash; <a href="%s">dettaglio</a>', $this->statsUrl($messageid)),
        );
    }

    /**
     * Colonna di stato della lista campagne (actions/msgstatus.php).
     * Solo per le campagne "suspended", dove phpList AGGIUNGE l'output dei plugin (clic e, dalla 1.1.0, aperture).
     * Per le "inprocess" NON restituire nulla: se un plugin restituisce qualcosa, phpList salta il calcolo
     * di velocita' (msg/ora) e fine prevista (ETA) e mostra solo l'output del plugin.
     * Per le "sent" la colonna viene comunque riscritta da messages.php.
     * I clic di una campagna in invio sono nel dettaglio campagna (viewMessage) e nella pagina statistiche.
     */
    public function messageStatus($id, $status)
    {
        if ($status !== 'suspended') {
            return '';
        }
        $t = $this->messageTotals($id);
        $o = $this->openTotals($id);
        if (!$t['links'] && !$o['total']) {
            return '';
        }
        $out = '';
        if ($t['links']) {
            $out .= sprintf('<br/><a href="%s">Clic aggregati: %s</a>', $this->statsUrl($id), number_format($t['human'] + $t['bot'], 0, ',', '.'));
        }
        if ($o['total']) {
            $out .= sprintf('<br/><a href="%s">Aperture (stima): %s</a>', $this->statsUrl($id), number_format($o['total'], 0, ',', '.'));
        }

        return $out;
    }
}
