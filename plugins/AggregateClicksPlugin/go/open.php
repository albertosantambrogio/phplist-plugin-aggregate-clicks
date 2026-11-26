<?php
/**
 * AggregateClicksPlugin 1.1.0 - pixel di apertura aggregato /go/o/<token-campagna>.gif
 *
 * Indipendente da phpList (niente bootstrap, niente sessioni, niente cookie). Per ogni richiesta:
 *  - risponde SEMPRE con una GIF trasparente 1x1 (anche se il token non esiste o e' malformato),
 *    con Cache-Control: no-store, no-cache, must-revalidate e Pragma: no-cache;
 *  - se il token esiste, incrementa il contatore della campagna per il giorno corrente:
 *    `opens` (tutte) e, se la richiesta e' riconoscibile come automatica (Google Image Proxy,
 *    Apple Mail Privacy Protection, scanner di sicurezza, HEAD, user agent vuoto), anche `auto_opens`.
 *    Una sola query: INSERT ... SELECT ... ON DUPLICATE KEY UPDATE.
 * NON salva IP, user agent, referer, cookie, ora esatta o altri dati della richiesta: lo user agent
 * serve solo a scegliere la colonna e non viene scritto da nessuna parte. Nessun log dei token sconosciuti.
 * Il token viene letto dal percorso: i parametri di query sono ignorati.
 *
 * Configurazione: la stessa di /go/ (vedi index.php e config.sample.php).
 * Compatibile PHP 7.2 - 8.3.
 */
error_reporting(0);
ini_set('display_errors', '0');
if (function_exists('header_remove')) {
    header_remove('X-Powered-By');
    header_remove('Set-Cookie');
}

/** GIF 1x1 trasparente (42 byte) */
function aco_gif()
{
    return base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
}

function aco_send($method)
{
    $gif = aco_gif();
    http_response_code(200);
    header('Content-Type: image/gif');
    header('Content-Length: '.strlen($gif));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Content-Type-Options: nosniff');
    if ($method !== 'HEAD') {
        echo $gif;
    }
}

/**
 * Richiesta automatica? Lo user agent viene solo confrontato, mai salvato.
 * - HEAD e user agent vuoto;
 * - Apple Mail Privacy Protection: i server proxy di Apple scaricano le immagini al recapito con
 *   lo user agent "Mozilla/5.0" e nient'altro (un browser o un client di posta reale aggiunge sempre altro);
 * - proxy delle immagini (Gmail "GoogleImageProxy"/ggpht.com, Yahoo), scanner di sicurezza,
 *   anteprime e librerie HTTP.
 */
function aco_is_auto($method, $ua)
{
    if ($method === 'HEAD') {
        return true;
    }
    $ua = trim((string) $ua);
    if ($ua === '' || $ua === 'Mozilla/5.0') {
        return true;
    }
    static $re = '~(googleimageproxy|ggpht\.com|google-safety|feedfetcher|yahoomailproxy|yahoo! slurp|'
        .'bingpreview|safelinks|microsoft office existence discovery|ms-office|msoffice|outlook-ios-linkpreview|'
        .'barracuda|proofpoint|ppops|mimecast|trend ?micro|symantec|messagelabs|forcepoint|websense|sophos|fireeye|'
        .'ironport|cisco|zscaler|fortinet|fortiguard|cloudmark|avanan|check ?point|spamtitan|libraesva|hornet|\bvade\b|'
        .'kaspersky|bitdefender|\beset\b|sonicwall|watchguard|abnormal|tessian|area1|cloudflare-radar|urlscan|virustotal|'
        .'scanner|preview|prefetch|crawler|spider|headlesschrome|phantomjs|python-requests|python-urllib|aiohttp|'
        .'go-http-client|java/|okhttp|libwww-perl|curl/|wget/|httpclient|axios|node-fetch|[a-z]bot\b|bot/|\bbot\b)~i';
    if (stripos($ua, 'cubot') !== false) { // marca di telefoni, non un bot
        $ua = str_ireplace('cubot', 'phone', $ua);
    }

    return (bool) preg_match($re, $ua);
}

/** Token dal percorso originale (/go/o/<token>.gif): niente query string. */
function aco_token()
{
    $paths = array();
    if (isset($_SERVER['REQUEST_URI'])) {
        $paths[] = (string) $_SERVER['REQUEST_URI'];
    }
    if (isset($_SERVER['PATH_INFO'])) {
        $paths[] = (string) $_SERVER['PATH_INFO'];
    }
    foreach ($paths as $p) {
        $p = strtok($p, '?');
        if (is_string($p) && preg_match('~/o/(?:[^/]*/)*([A-Za-z0-9]{16,32})\.gif$~', $p, $m)) {
            return $m[1];
        }
    }

    return '';
}

function aco_config()
{
    $file = getenv('AGGREGATECLICKS_CONFIG');
    $file = $file ? $file : dirname(dirname(__DIR__)).'/aggregateclicks/config.php';
    $cfg = is_file($file) ? include $file : null;
    if (!is_array($cfg)) {
        return null;
    }
    if (empty($cfg['db']) && !empty($cfg['phplist_config']) && is_file($cfg['phplist_config'])) {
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

function aco_count($token, $auto)
{
    $cfg = aco_config();
    if (!$cfg || empty($cfg['db'])) {
        return;
    }
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = mysqli_init();
    if (!$db) {
        return;
    }
    $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 2);
    if (defined('MYSQLI_OPT_READ_TIMEOUT')) {
        $db->options(MYSQLI_OPT_READ_TIMEOUT, 3);
    }
    $d = $cfg['db'];
    if (!@$db->real_connect($d['host'], $d['user'], $d['password'], $d['name'],
        empty($d['port']) ? null : (int) $d['port'], empty($d['socket']) ? null : $d['socket'])) {
        return;
    }
    $p = preg_replace('/[^A-Za-z0-9_]/', '', $cfg['table_prefix']).'AggregateClicksPlugin_';
    $a = $auto ? 1 : 0;
    // $token e' gia' validato ([A-Za-z0-9]{16,32}): nessun carattere da escapare. Un token sconosciuto non inserisce nulla.
    @$db->query('INSERT INTO `'.$p.'open` (messageid, day, opens, auto_opens)
        SELECT messageid, CURDATE(), 1, '.$a.' FROM `'.$p.'campaign` WHERE open_token = \''.$token.'\'
        ON DUPLICATE KEY UPDATE opens = opens + 1, auto_opens = auto_opens + '.$a);
    $db->close();
}

// ------------------------------------------------------------------------------------------

$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
$token = aco_token();
$count = $token !== '' && ($method === 'GET' || $method === 'HEAD');
$auto = $count && aco_is_auto($method, isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '');

aco_send($method);
if ($count) {
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request(); // la GIF e' gia' arrivata al client: il conteggio non la rallenta
    }
    try {
        aco_count($token, $auto);
    } catch (Throwable $e) {
        // il conteggio non deve mai produrre errori visibili
    }
}
