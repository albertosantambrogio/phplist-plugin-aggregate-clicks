<?php
/**
 * AggregateClicksPlugin - endpoint di redirect /go/<token>
 *
 * Indipendente da phpList. Per ogni richiesta:
 *  - cerca il token; se non esiste (o e' malformato) -> 302 verso la home del sito (fallback_url),
 *    annotando in missing_log solo la data e il token mancante;
 *  - incrementa il contatore aggregato (link, giorno) in clicks oppure, per HEAD e user agent
 *    di scanner/prefetch, in bot_clicks;
 *  - risponde 302 verso l'URL salvato (Cache-Control: no-store, Referrer-Policy: no-referrer).
 * NON salva IP, user agent, referer, cookie o altri dati della richiesta; non apre sessioni.
 * Se il DB non risponde usa la copia dei link in cache_dir (il clic non viene contato);
 * se non puo', mostra una pagina di cortesia (503: il link potrebbe essere valido).
 * L'endpoint NON cancella mai nulla dalle tabelle.
 *
 * Configurazione: file PHP fuori dal webroot che restituisce un array (vedi config.sample.php).
 * Percorso: variabile d'ambiente AGGREGATECLICKS_CONFIG, altrimenti <home>/aggregateclicks/config.php
 * (due livelli sopra questa cartella: /home/USER/public_html/go -> /home/USER/aggregateclicks/config.php).
 *
 * Compatibile PHP 7.2 - 8.3.
 * Versione 1.0.2.
 */
error_reporting(0);
ini_set('display_errors', '0');
if (function_exists('header_remove')) {
    header_remove('X-Powered-By');
}

/**
 * Visitor-facing texts. This endpoint does not load phpList, so the language comes from the
 * browser (Accept-Language): Italian if it is the visitor's first choice, English otherwise.
 * Add a language by adding a column here.
 */
function ac_lang()
{
    static $lang = null;
    if ($lang === null) {
        $accept = isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? strtolower(trim($_SERVER['HTTP_ACCEPT_LANGUAGE'])) : '';
        $lang = preg_match('/^it\b/', $accept) ? 'it' : 'en';
    }

    return $lang;
}

function ac_text($key)
{
    $texts = array(
        'continue' => array('en' => 'Continue', 'it' => 'Continua'),
        'method_title' => array('en' => 'Method not allowed', 'it' => 'Metodo non consentito'),
        'method_text' => array('en' => 'This address only accepts GET requests.', 'it' => 'Questo indirizzo accetta solo richieste GET.'),
        'down_title' => array('en' => 'Service temporarily unavailable', 'it' => 'Servizio momentaneamente non disponibile'),
        'down_text' => array('en' => 'We cannot open the link right now. Please try again in a few minutes.', 'it' => 'Non riusciamo ad aprire il link in questo momento. Riprova tra qualche minuto.'),
    );

    return isset($texts[$key][ac_lang()]) ? $texts[$key][ac_lang()] : $texts[$key]['en'];
}

function ac_page($code, $title, $text)
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        echo '<!doctype html><html lang="', ac_lang(), '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
            '<meta name="robots" content="noindex"><title>', htmlspecialchars($title), '</title>',
            '<style>body{font-family:system-ui,sans-serif;max-width:36em;margin:4em auto;padding:0 1em;color:#222}</style></head><body>',
            '<h1>', htmlspecialchars($title), '</h1><p>', htmlspecialchars($text), '</p></body></html>';
    }
    exit;
}

/** HEAD e user agent tipici di scanner di sicurezza, anteprime e prefetch. Lo UA non viene salvato. */
function ac_is_bot($method, $ua)
{
    if ($method === 'HEAD') {
        return true;
    }
    $ua = trim((string) $ua);
    if ($ua === '') {
        return true;
    }
    static $re = '~(bingpreview|safelinks|microsoft office existence discovery|ms-office|msoffice|outlook-ios-linkpreview|'
        .'barracuda|proofpoint|ppops|mimecast|googleimageproxy|google-safety|google-read-aloud|feedfetcher|yahoomailproxy|'
        .'trend ?micro|symantec|messagelabs|forcepoint|websense|sophos|fireeye|ironport|cisco|zscaler|fortinet|fortiguard|'
        .'cloudmark|avanan|check ?point|spamtitan|libraesva|hornet|\bvade\b|kaspersky|bitdefender|\beset\b|sonicwall|watchguard|'
        .'abnormal|tessian|area1|cloudflare-radar|urlscan|virustotal|scanner|preview|prefetch|crawler|spider|'
        .'facebookexternalhit|slackbot|twitterbot|linkedinbot|whatsapp|telegrambot|discordbot|skypeuripreview|applebot|'
        .'headlesschrome|phantomjs|python-requests|python-urllib|aiohttp|go-http-client|java/|okhttp|libwww-perl|'
        .'curl/|wget/|httpclient|axios|node-fetch|[a-z]bot\b|bot/|\bbot\b)~i';
    if (stripos($ua, 'cubot') !== false) { // marca di telefoni, non un bot
        $ua = str_ireplace('cubot', 'phone', $ua);
    }

    return (bool) preg_match($re, $ua);
}

function ac_config_file()
{
    $file = getenv('AGGREGATECLICKS_CONFIG');

    return $file ? $file : dirname(dirname(__DIR__)).'/aggregateclicks/config.php';
}

function ac_config()
{
    $file = ac_config_file();
    $cfg = is_file($file) ? include $file : null;
    if (!is_array($cfg)) {
        return null;
    }
    if (empty($cfg['db']) && !empty($cfg['phplist_config']) && is_file($cfg['phplist_config'])) {
        // credenziali lette dal config di phpList (cosi' una rotazione della password si fa in un posto solo)
        $read = function ($f) {
            ob_start();
            include $f;
            ob_end_clean();

            return array(
                'host' => isset($database_host) ? $database_host : 'localhost',
                'user' => isset($database_user) ? $database_user : '',
                'password' => isset($database_password) ? $database_password : '',
                'name' => isset($database_name) ? $database_name : '',
                'port' => isset($database_port) ? $database_port : null,
                'socket' => isset($database_socket) ? $database_socket : null,
                'table_prefix' => isset($table_prefix) ? $table_prefix : 'phplist_',
            );
        };
        $db = $read($cfg['phplist_config']);
        if (!isset($cfg['table_prefix'])) {
            $cfg['table_prefix'] = $db['table_prefix'];
        }
        $cfg['db'] = $db;
    }
    if (!isset($cfg['table_prefix'])) {
        $cfg['table_prefix'] = 'phplist_';
    }

    return $cfg;
}

/** Percent-encoding dei caratteri non ASCII / spazi, per un header Location valido. */
function ac_location($url)
{
    $url = str_replace(array("\r", "\n", "\0"), '', $url);

    return preg_replace_callback('/[^\x21-\x7E]/', function ($m) {
        return rawurlencode($m[0]);
    }, $url);
}

/**
 * Parametri di analytics aggiunti da phpList al link /go/ (always_add_googletracking / Matomo):
 * li porta nell'URL di destinazione, sostituendo quelli con lo stesso prefisso (come addAnalyticsTracking()).
 */
function ac_forward_params($url, array $get)
{
    $add = array();
    $prefixes = array();
    foreach ($get as $k => $v) {
        if ($k === 'id' || !is_string($v) || strlen($v) > 200 || !preg_match('/^(utm|pk|mtm)_[a-z]{1,20}$/', $k)) {
            continue;
        }
        $add[$k] = $v;
        $prefixes[strtok($k, '_').'_'] = true;
    }
    if (!$add) {
        return $url;
    }
    $fragment = '';
    if (($p = strpos($url, '#')) !== false) {
        $fragment = substr($url, $p);
        $url = substr($url, 0, $p);
    }
    $query = '';
    if (($p = strpos($url, '?')) !== false) {
        $query = substr($url, $p + 1);
        $url = substr($url, 0, $p);
    }
    $keep = array();
    foreach ($query === '' ? array() : explode('&', $query) as $pair) {
        $name = strtolower(urldecode(strtok($pair, '=')));
        $drop = false;
        foreach (array_keys($prefixes) as $pre) {
            if (strpos($name, $pre) === 0) {
                $drop = true;
            }
        }
        if (!$drop && $pair !== '') {
            $keep[] = $pair;
        }
    }
    $keep[] = http_build_query($add);

    return $url.'?'.implode('&', $keep).$fragment;
}

function ac_cache_file($cfg, $token)
{
    if (empty($cfg['cache_dir'])) {
        return '';
    }

    return rtrim($cfg['cache_dir'], '/').'/'.substr($token, 0, 2).'/'.$token;
}

/**
 * Link inesistente o malformato: niente pagina di errore, 302 verso la home del sito.
 * Annota solo data e token (se ha la forma di un token); nessun dato del visitatore.
 */
function ac_missing($cfg, $token)
{
    if ($token !== '') {
        $log = $cfg && !empty($cfg['missing_log']) ? $cfg['missing_log'] : dirname(ac_config_file()).'/missing.log';
        $dir = dirname($log);
        // tetto di 5 MB: oltre, non si scrive piu' (gli scanner provano token inventati)
        if (is_dir($dir) && is_writable($dir) && (!is_file($log) || @filesize($log) < 5242880)) {
            @file_put_contents($log, date('Y-m-d')."\t".$token."\n", FILE_APPEND | LOCK_EX);
            @chmod($log, 0640);
        }
    }
    $home = $cfg && !empty($cfg['fallback_url']) && preg_match('#^https?://[^\s]+$#i', $cfg['fallback_url']) ? $cfg['fallback_url'] : '/';
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header('Location: '.ac_location($home), true, 302);
    header('Content-Type: text/html; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        echo '<!doctype html><title>Redirect</title><a href="', htmlspecialchars(ac_location($home)), '">', htmlspecialchars(ac_text('continue')), '</a>';
    }
    exit;
}

// ------------------------------------------------------------------------------------------

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    ac_page(405, ac_text('method_title'), ac_text('method_text'));
}

$cfg = ac_config();
$token = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
// punteggiatura o barre rimaste attaccate al link copiato da una mail ("…/go/AbC123xyz09.")
$token = preg_replace('~[/.,;:!?)\]}>"\'\s]+$~', '', $token);
if (!preg_match('/^[A-Za-z0-9]{8,16}$/', $token)) {
    ac_missing($cfg, '');
}

$url = null;
$dbOk = false;

if ($cfg && !empty($cfg['db'])) {
    try {
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = mysqli_init();
        if ($db) {
            $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 2);
            if (defined('MYSQLI_OPT_READ_TIMEOUT')) {
                $db->options(MYSQLI_OPT_READ_TIMEOUT, 3);
            }
            $d = $cfg['db'];
            $ok = @$db->real_connect($d['host'], $d['user'], $d['password'], $d['name'],
                empty($d['port']) ? null : (int) $d['port'], empty($d['socket']) ? null : $d['socket']);
            if ($ok) {
                $prefix = preg_replace('/[^A-Za-z0-9_]/', '', $cfg['table_prefix']);
                $st = $db->prepare('SELECT id, url FROM `'.$prefix.'AggregateClicksPlugin_link` WHERE token = ? LIMIT 1');
                if ($st && $st->bind_param('s', $token) && $st->execute()) {
                    $dbOk = true;
                    $linkId = null;
                    $dbUrl = null;
                    $st->bind_result($linkId, $dbUrl);
                    if ($st->fetch()) {
                        $url = (string) $dbUrl;
                        $st->close();
                        $bot = ac_is_bot($method, isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '') ? 1 : 0;
                        $human = 1 - $bot;
                        $up = $db->prepare('INSERT INTO `'.$prefix.'AggregateClicksPlugin_click` (linkid, day, clicks, bot_clicks)
                            VALUES (?, CURDATE(), ?, ?) ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks), bot_clicks = bot_clicks + VALUES(bot_clicks)');
                        if ($up) {
                            $up->bind_param('iii', $linkId, $human, $bot);
                            $up->execute(); // un errore qui non deve bloccare il redirect
                            $up->close();
                        }
                    } else {
                        $st->close();
                    }
                }
                $db->close();
            }
        }
    } catch (Throwable $e) {
        // DB non disponibile: si prova con la cache sotto
    }
}

$cacheFile = $cfg ? ac_cache_file($cfg, $token) : '';
if ($url === null && !$dbOk && $cacheFile !== '' && is_file($cacheFile)) {
    $url = (string) @file_get_contents($cacheFile); // DB giu': redirect senza conteggio
} elseif ($url !== null && $cacheFile !== '' && !is_file($cacheFile) && is_dir($cfg['cache_dir']) && is_writable($cfg['cache_dir'])) {
    // ricostruisce la copia di riserva mancante
    $sub = dirname($cacheFile);
    if (!is_dir($sub)) {
        @mkdir($sub, 0750);
    }
    $tmp = $cacheFile.'.'.getmypid().'.tmp';
    if (@file_put_contents($tmp, $url) !== false) {
        @chmod($tmp, 0640);
        @rename($tmp, $cacheFile);
    }
}

if ($url === null || $url === '') {
    if ($dbOk) {
        ac_missing($cfg, $token);
    }
    ac_page(503, ac_text('down_title'), ac_text('down_text'));
}
if (!preg_match('#^https?://#i', $url)) {
    ac_missing($cfg, $token);
}

$url = ac_forward_params($url, $_GET);
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Location: '.ac_location($url), true, 302);
header('Content-Type: text/html; charset=utf-8');
if ($method !== 'HEAD') {
    echo '<!doctype html><title>Redirect</title><a href="', htmlspecialchars(ac_location($url)), '">', htmlspecialchars(ac_text('continue')), '</a>';
}
