<?php
/**
 * AggregateClicksPlugin - riscrittura dei link (nessuna dipendenza da phpList, testabile da sola).
 *
 * Un link viene riscritto in <goBase><token> solo se:
 *  - e' http/https;
 *  - compare tale e quale nel contenuto della campagna PRIMA della personalizzazione
 *    (whitelist costruita dalla cache della campagna: un URL nato dall'espansione di un
 *    placeholder non c'e' e quindi resta invariato);
 *  - non punta alle pagine di phpList (disiscrizione, preferenze, forward, lt.php, ut.php...);
 *  - non contiene identificativi del destinatario (uniqid, uuid, email) ne' parametri tipo uid/email;
 *  - (solo HTML) il testo visibile del link non e' a sua volta un URL (come fa phpList: evita l'effetto phishing).
 * Solo gli href di <a> e <area>, mai gli src.
 * Dalla 1.1.0 anche il pixel di apertura aggregato (addOpenPixel), solo nella parte HTML.
 *
 * Compatibile PHP 7.2 - 8.3.
 */
class AggregateClicksRewriter
{
    /** @var string es. https://www.example.org/go/ */
    private $goBase;
    /** @var string[] prefissi host+path (minuscoli, senza schema) da non toccare */
    private $excludedPrefixes = array();
    /** @var array|null set degli URL ammessi (chiave = URL normalizzato); null = nessuna whitelist */
    private $allowed;
    /** @var string[] valori che identificano il destinatario */
    private $personal = array();
    /** @var callable function(string $url): ?string  restituisce il token o null */
    private $resolver;

    /** parametri di query che indicano un link personale */
    private static $personalParams = array('uid', 'email', 'emailaddress', 'mail', 'userid', 'subscriberid', 'subscriber', 'uuid', 'tid');

    public function __construct($goBase, $resolver, array $excludedPrefixes = array(), $allowed = null, array $personal = array())
    {
        $this->goBase = rtrim($goBase, '/').'/';
        $this->resolver = $resolver;
        foreach ($excludedPrefixes as $p) {
            // "host/percorso/" = prefisso; "host/percorso$" = solo quel percorso esatto
            $exact = substr($p, -1) === '$';
            $p = self::hostPath($exact ? substr($p, 0, -1) : $p);
            if ($p !== '') {
                $this->excludedPrefixes[] = $exact ? $p.'$' : $p;
            }
        }
        $this->excludedPrefixes[] = self::hostPath($this->goBase);
        $this->allowed = $allowed;
        foreach ($personal as $v) {
            $v = (string) $v;
            if (strlen($v) >= 6) {
                $this->personal[] = strtolower($v);
            }
        }
    }

    /** host+path in minuscolo senza schema e senza query, es. "www.example.org/lists/" */
    public static function hostPath($url)
    {
        $url = strtolower(trim($url));
        $url = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $url);
        $url = preg_replace('#[?\#].*$#s', '', $url);

        return $url;
    }

    /** URL come lo vede il browser: entita' HTML decodificate, spazi tolti */
    public static function normalize($url)
    {
        $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim($url);
    }

    /**
     * Estrae gli URL http(s) da un contenuto (href di <a>/<area> e URL nel testo), normalizzati.
     * Usato per costruire la whitelist dalla cache della campagna.
     */
    public static function extractUrls($content)
    {
        $found = array();
        if (!is_string($content) || $content === '') {
            return $found;
        }
        if (preg_match_all('/<(?:a|area)\b[^>]*?\shref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))/is', $content, $m, PREG_SET_ORDER)) {
            foreach ($m as $set) {
                $v = isset($set[3]) && $set[3] !== '' ? $set[3] : (isset($set[2]) && $set[2] !== '' ? $set[2] : $set[1]);
                $found[self::normalize($v)] = true;
            }
        }
        foreach (self::findTextUrls($content) as $u) {
            $found[self::normalize($u)] = true;
            $found[$u] = true;
        }

        return $found;
    }

    /** URL nel testo semplice (stessa idea della regex di phpList, piu' pulizia della punteggiatura finale) */
    private static function findTextUrls($text)
    {
        $out = array();
        if (preg_match_all('#https?://[^\s<>"\'{}]+#i', $text, $m)) {
            foreach ($m[0] as $u) {
                $out[] = self::trimTrailing($u);
            }
        }

        return $out;
    }

    private static function trimTrailing($u)
    {
        // punteggiatura finale che quasi certamente non fa parte dell'URL
        while ($u !== '' && strpos('.,;:!?)]', substr($u, -1)) !== false) {
            // tieni la ) se l'URL contiene una ( (es. wikipedia)
            if (substr($u, -1) === ')' && substr_count($u, '(') >= substr_count($u, ')')) {
                break;
            }
            $u = substr($u, 0, -1);
        }

        return $u;
    }

    /** true se l'URL (gia' normalizzato) si puo' riscrivere */
    public function isRewritable($url)
    {
        if (!preg_match('#^https?://[^/\s]+#i', $url)) {
            return false; // mailto:, tel:, #ancora, relativi, placeholder non espansi...
        }
        if (strpos($url, '[') !== false || strpos($url, ']') !== false || stripos($url, '%5B') !== false) {
            return false; // placeholder (anche non espanso)
        }
        $hp = self::hostPath($url);
        foreach ($this->excludedPrefixes as $p) {
            if (substr($p, -1) === '$' ? $hp === substr($p, 0, -1) : strpos($hp, $p) === 0) {
                return false; // pagine di phpList o link gia' /go/
            }
        }
        // parametri personali
        $q = parse_url($url, PHP_URL_QUERY);
        if (is_string($q) && $q !== '') {
            foreach (explode('&', $q) as $pair) {
                $name = strtolower(urldecode(strtok($pair, '=')));
                if (in_array($name, self::$personalParams, true)) {
                    return false;
                }
            }
        }
        // valori del destinatario, in chiaro o codificati
        if ($this->personal) {
            $hay = strtolower($url.' '.rawurldecode($url).' '.urldecode($url));
            foreach ($this->personal as $v) {
                if (strpos($hay, $v) !== false) {
                    return false;
                }
            }
        }
        if ($this->allowed !== null && !isset($this->allowed[$url])) {
            return false; // non presente nel contenuto prima della personalizzazione
        }

        return true;
    }

    private function goUrl($url)
    {
        $token = call_user_func($this->resolver, $url);
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9]{8,16}$/', $token)) {
            return null;
        }

        return $this->goBase.$token;
    }

    public function rewriteHtml($html)
    {
        if (!is_string($html) || $html === '' || stripos($html, 'href') === false) {
            return $html;
        }
        $self = $this;
        // <a ...>testo</a>
        $html = preg_replace_callback('/<a\b([^>]*)>(.*?)<\/a\s*>/is', function ($m) use ($self) {
            $visible = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (preg_match('#(https?://|www\.)#i', $visible)) {
                return $m[0]; // testo che sembra un URL: non riscrivere (come phpList)
            }
            $attrs = $self->rewriteHrefAttr($m[1]);

            return $attrs === $m[1] ? $m[0] : '<a'.$attrs.'>'.$m[2].'</a>';
        }, $html);
        // <area ... href=...>
        $html = preg_replace_callback('/<area\b([^>]*)>/is', function ($m) use ($self) {
            $attrs = $self->rewriteHrefAttr($m[1]);

            return $attrs === $m[1] ? $m[0] : '<area'.$attrs.'>';
        }, $html);

        return $html;
    }

    /** @internal usato dalle closure (public per PHP 7.2/closure scope) */
    public function rewriteHrefAttr($attrs)
    {
        $self = $this;

        return preg_replace_callback('/(\shref\s*=\s*)(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))/i', function ($m) use ($self) {
            $raw = isset($m[4]) && $m[4] !== '' ? $m[4] : (isset($m[3]) && $m[3] !== '' ? $m[3] : $m[2]);
            $url = AggregateClicksRewriter::normalize($raw);
            if (!$self->isRewritable($url)) {
                return $m[0];
            }
            $go = $self->goUrlPublic($url);
            if ($go === null) {
                return $m[0];
            }

            return $m[1].'"'.$go.'"';
        }, $attrs, 1);
    }

    /** @internal */
    public function goUrlPublic($url)
    {
        return $this->goUrl($url);
    }

    public function rewriteText($text)
    {
        if (!is_string($text) || $text === '' || stripos($text, 'http') === false) {
            return $text;
        }
        $self = $this;

        return preg_replace_callback('#https?://[^\s<>"\'{}]+#i', function ($m) use ($self) {
            $candidate = AggregateClicksRewriter::trimTrailingPublic($m[0]);
            $tail = (string) substr($m[0], strlen($candidate));
            $url = AggregateClicksRewriter::normalize($candidate);
            if (!$self->isRewritable($url)) {
                return $m[0];
            }
            $go = $self->goUrlPublic($url);

            return $go === null ? $m[0] : $go.$tail;
        }, $text);
    }

    /** @internal */
    public static function trimTrailingPublic($u)
    {
        return self::trimTrailing($u);
    }

    /**
     * Tag del pixel di apertura aggregato: identico per tutti i destinatari della campagna
     * (l'URL contiene solo il token della campagna, nessun dato del destinatario).
     */
    public static function openPixelTag($src)
    {
        return '<img src="'.htmlspecialchars($src, ENT_QUOTES, 'UTF-8').'" width="1" height="1" alt="" border="0"'
            .' style="display:block;width:1px;height:1px;border:0;margin:0;padding:0" />';
    }

    /**
     * Aggiunge il pixel in fondo alla parte HTML: prima dell'ultimo </body>, altrimenti prima di </html>,
     * altrimenti in coda (phpList racchiude poi il contenuto in <body>). Se c'e' gia', non lo ripete.
     * Solo per la parte HTML: la parte testo non va mai toccata.
     */
    public static function addOpenPixel($html, $src)
    {
        if (!is_string($html) || $html === '' || !is_string($src) || !preg_match('#^https://[^\s"<>]+$#', $src)) {
            return $html;
        }
        $tag = self::openPixelTag($src);
        if (strpos($html, $tag) !== false) {
            return $html;
        }
        foreach (array('</body', '</html') as $close) {
            $pos = strripos($html, $close);
            if ($pos !== false) {
                return substr($html, 0, $pos).$tag.substr($html, $pos);
            }
        }

        return $html.$tag;
    }

    /** token casuale base62 */
    public static function randomToken($len = 11)
    {
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $out = '';
        while (strlen($out) < $len) {
            $bytes = random_bytes($len * 2);
            for ($i = 0; $i < strlen($bytes) && strlen($out) < $len; ++$i) {
                $b = ord($bytes[$i]);
                if ($b < 248) { // 248 = 62*4: niente bias
                    $out .= $alphabet[$b % 62];
                }
            }
        }

        return $out;
    }
}
