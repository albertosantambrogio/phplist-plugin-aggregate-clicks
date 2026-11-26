<?php
// Test unitari di AggregateClicksRewriter. Uso: php test_rewriter.php
require __DIR__.'/../plugins/AggregateClicksPlugin/Rewriter.php';

$fail = 0;
$n = 0;
function check($name, $cond, $detail = '')
{
    global $fail, $n;
    ++$n;
    if ($cond) {
        echo "ok   $name\n";
    } else {
        ++$fail;
        echo "FAIL $name $detail\n";
    }
}

$stored = array(); // url => token, come la tabella (per una campagna)
$resolver = function ($url) use (&$stored) {
    if (!isset($stored[$url])) {
        $stored[$url] = AggregateClicksRewriter::randomToken(11);
    }

    return $stored[$url];
};

// contenuto della campagna PRIMA della personalizzazione (cache di phpList)
$campaignHtml = <<<'HTML'
<p><a href="https://www.example.com/articolo">Articolo</a></p>
<p><a href="https://www.example.com/evento?utm_source=newsletter&amp;utm_medium=email">Evento con UTM</a></p>
<p><a href="https://www.example.com/cerca?a=1&amp;b=2">Con &amp;</a></p>
<p><a href="https://it.wikipedia.org/wiki/Università_degli_Studi">Unicode</a></p>
<p><a href="https://shop.example.com/?ref=[FIRSTNAME]">Personalizzato con attributo</a></p>
<p><a href="mailto:redazione@example.com">Scrivici</a> <a href="tel:+39021234567">Chiama</a> <a href="#sezione2">Vai sotto</a></p>
<p><a href="https://www.example.com/banner"><img src="https://cdn.example.com/banner.jpg" alt="banner"></a></p>
<img src="https://cdn.example.com/solo-immagine.png">
<p><a href="https://www.example.com/articolo">https://www.example.com/articolo</a></p>
<p><a href='https://www.example.com/apici'>Apici singoli</a> <a href=https://www.example.com/senza-virgolette>Senza virgolette</a></p>
<map><area shape="rect" coords="0,0,10,10" href="https://www.example.com/mappa"></map>
<p><a href="ftp://ftp.example.com/file">FTP</a></p>
<p><a href="https://www.example.org/go/AbCdEfGhIjK">Gia' /go/</a></p>
<p><a href="https://www.example.com/pagina?email=[EMAIL]">Email nel link</a></p>
<p>[UNSUBSCRIBE] [PREFERENCES] [FORWARD]</p>
HTML;
$campaignText = "Leggi l'articolo <https://www.example.com/articolo>.\nTesto: https://www.example.com/solo-testo, fine.\n";
$allowed = AggregateClicksRewriter::extractUrls($campaignHtml) + AggregateClicksRewriter::extractUrls($campaignText);

// destinatario
$user = array('uniqid' => '0123456789abcdef0123456789abcdef', 'uuid' => '7b0c4f0e-1111-2222-3333-444455556666', 'email' => 'mario.rossi@example.org');
$personal = array($user['email'], $user['uniqid'], $user['uuid'], rawurlencode($user['email']), urlencode($user['email']));
$excluded = array('www.example.org/mailing/');
$rw = new AggregateClicksRewriter('https://www.example.org/go/', $resolver, $excluded, $allowed, $personal);

// messaggio IN USCITA: placeholder gia' espansi da phpList
$unsub = 'https://www.example.org/mailing/?p=unsubscribe&amp;uid=0123456789abcdef0123456789abcdef';
$prefs = 'https://www.example.org/mailing/?p=preferences&amp;uid=0123456789abcdef0123456789abcdef';
$fwd = 'https://www.example.org/mailing/?p=forward&amp;uid=0123456789abcdef0123456789abcdef&amp;mid=2400';
$outHtml = str_replace(
    array('[FIRSTNAME]', '[EMAIL]', '[UNSUBSCRIBE]', '[PREFERENCES]', '[FORWARD]'),
    array('Mario', 'mario.rossi@example.org', '<a href="'.$unsub.'">Disiscriviti</a>', '<a href="'.$prefs.'">Preferenze</a>', '<a href="'.$fwd.'">Inoltra</a>'),
    $campaignHtml);
$outHtml .= '<p><a href="https://www.example.com/non-nella-campagna">Link aggiunto dopo (es. da un placeholder)</a></p>';
$outHtml .= '<p><a href="https://www.example.com/x?uid=0123456789abcdef0123456789abcdef">uid altrui dominio</a></p>';
$res = $rw->rewriteHtml($outHtml);
$tok = function ($url) use (&$stored) {
    return isset($stored[$url]) ? 'https://www.example.org/go/'.$stored[$url] : 'NONE';
};

check('link normale riscritto', strpos($res, 'href="'.$tok('https://www.example.com/articolo').'">Articolo<') !== false);
check('link con UTM: riscritto, UTM salvati nella destinazione', isset($stored['https://www.example.com/evento?utm_source=newsletter&utm_medium=email']));
check('link con &amp;: salvato con & decodificato', isset($stored['https://www.example.com/cerca?a=1&b=2']));
check('link unicode riscritto e salvato in chiaro', isset($stored['https://it.wikipedia.org/wiki/Università_degli_Studi']));
check('link personalizzato da attributo NON riscritto', strpos($res, 'https://shop.example.com/?ref=Mario') !== false);
check('link personalizzato da attributo NON salvato', !preg_grep('/ref=/', array_keys($stored)));
check('disiscrizione intatta', strpos($res, 'href="'.$unsub.'"') !== false);
check('preferenze intatte', strpos($res, 'href="'.$prefs.'"') !== false);
check('forward intatto', strpos($res, 'href="'.$fwd.'"') !== false);
check('mailto intatto', strpos($res, 'href="mailto:redazione@example.com"') !== false);
check('tel intatto', strpos($res, 'href="tel:+39021234567"') !== false);
check('ancora intatta', strpos($res, 'href="#sezione2"') !== false);
check('link su immagine: href riscritto', strpos($res, 'href="'.$tok('https://www.example.com/banner').'"><img src="https://cdn.example.com/banner.jpg"') !== false);
check('src delle immagini mai toccati', strpos($res, 'src="https://cdn.example.com/solo-immagine.png"') !== false && !isset($stored['https://cdn.example.com/banner.jpg']));
check('testo del link = URL: non riscritto', strpos($res, '<a href="https://www.example.com/articolo">https://www.example.com/articolo</a>') !== false);
check('apici singoli', isset($stored['https://www.example.com/apici']) && strpos($res, "href='https://www.example.com/apici'") === false);
check('senza virgolette', isset($stored['https://www.example.com/senza-virgolette']));
check('area href', isset($stored['https://www.example.com/mappa']) && strpos($res, '<area shape="rect" coords="0,0,10,10" href="https://www.example.org/go/') !== false);
check('ftp intatto', strpos($res, 'href="ftp://ftp.example.com/file"') !== false);
check('link gia /go/ intatto', strpos($res, 'href="https://www.example.org/go/AbCdEfGhIjK"') !== false);
check('link con email del destinatario intatto', strpos($res, 'email=mario.rossi@example.org') !== false);
check('link non presente nella campagna intatto', strpos($res, 'href="https://www.example.com/non-nella-campagna"') !== false);
check('link con uid intatto', strpos($res, 'x?uid=0123456789abcdef0123456789abcdef"') !== false);
$all = implode("\n", array_keys($stored));
check('nessun uid/email/uuid nelle URL salvate', stripos($all, 'uid=') === false && stripos($all, $user['uniqid']) === false && stripos($all, 'mario.rossi') === false && stripos($all, $user['uuid']) === false);
preg_match_all('#https://www.example.org/go/([A-Za-z0-9]+)#', $res, $gm);
check('formato /go/<11 caratteri base62>', count($gm[1]) > 0 && count(array_filter($gm[1], function ($t) { return strlen($t) == 11; })) == count($gm[1]));

// testo
$outText = $campaignText."Disiscriviti: https://www.example.org/mailing/?p=unsubscribe&uid=0123456789abcdef0123456789abcdef\n"
    ."Personale: https://www.example.com/pagina?email=mario.rossi%40example.org\n";
$rt = $rw->rewriteText($outText);
check('testo: link tra < > riscritto, < > e punto finale conservati', strpos($rt, '<'.$tok('https://www.example.com/articolo').'>.') !== false);
check('testo: virgola finale non inclusa', strpos($rt, $tok('https://www.example.com/solo-testo').', fine') !== false);
check('testo: disiscrizione intatta', strpos($rt, 'p=unsubscribe&uid=0123456789abcdef0123456789abcdef') !== false);
check('testo: email codificata intatta', strpos($rt, 'email=mario.rossi%40example.org') !== false);

// stesso URL -> stesso token (identico per tutti i destinatari)
$rw2 = new AggregateClicksRewriter('https://www.example.org/go/', $resolver, $excluded, $allowed,
    array('altro.utente@example.net', 'ffffffffffffffffffffffffffffffff'));
$res2 = $rw2->rewriteHtml('<a href="https://www.example.com/articolo">Articolo</a>');
check('stesso link, altro destinatario -> stesso URL /go/', strpos($res2, $tok('https://www.example.com/articolo')) !== false);

// phpList nella radice del sito (prefissi esatti)
$rw3 = new AggregateClicksRewriter('https://ex.it/go/', $resolver, array('ex.it/$', 'ex.it/index.php$', 'ex.it/lt.php$'), null, array());
check('radice: ?p=unsubscribe escluso', !$rw3->isRewritable('https://ex.it/?p=unsubscribe&uid=x'));
check('radice: index.php?p=preferences escluso', !$rw3->isRewritable('https://ex.it/index.php?p=preferences'));
check('radice: altre pagine del sito riscrivibili', $rw3->isRewritable('https://ex.it/notizie/1'));

// token
$t = AggregateClicksRewriter::randomToken(11);
check('randomToken base62 11', (bool) preg_match('/^[0-9A-Za-z]{11}$/', $t));

// ---------------------------------------------------------------- 1.1.0: pixel di apertura aggregato
$px = 'https://www.example.org/go/o/AbCdEfGh12345678.gif';
$tag = AggregateClicksRewriter::openPixelTag($px);
check('pixel: tag 1x1 con src esatto', strpos($tag, 'src="'.$px.'"') === 0 + strlen('<img ') && strpos($tag, 'width="1" height="1"') !== false);
$doc = "<html><head></head><body><p>Ciao</p>\n</body>\n</html>";
$res = AggregateClicksRewriter::addOpenPixel($doc, $px);
check('pixel: inserito subito prima di </body>', strpos($res, $tag."</body>") !== false);
check('pixel: un solo pixel', substr_count($res, $px) === 1);
check('pixel: non ripetuto se gia\' presente', AggregateClicksRewriter::addOpenPixel($res, $px) === $res);
$res = AggregateClicksRewriter::addOpenPixel("<BODY><p>x</p></BODY>", $px);
check('pixel: </BODY> maiuscolo', $res === "<BODY><p>x</p>".$tag."</BODY>");
$res = AggregateClicksRewriter::addOpenPixel("<body><div>a</body></div><p>b</p></body>", $px);
check('pixel: prima dell\'ULTIMO </body>', substr($res, -strlen($tag.'</body>')) === $tag.'</body>');
$res = AggregateClicksRewriter::addOpenPixel("<html><p>x</p></html>", $px);
check('pixel: senza body, prima di </html>', $res === "<html><p>x</p>".$tag."</html>");
$res = AggregateClicksRewriter::addOpenPixel("<p>solo frammento</p>", $px);
check('pixel: frammento, in coda', $res === "<p>solo frammento</p>".$tag);
check('pixel: contenuto vuoto invariato', AggregateClicksRewriter::addOpenPixel('', $px) === '');
check('pixel: URL non https rifiutato', AggregateClicksRewriter::addOpenPixel('<p>x</p>', 'http://x/go/o/a.gif') === '<p>x</p>');
check('pixel: URL con virgolette rifiutato', AggregateClicksRewriter::addOpenPixel('<p>x</p>', 'https://x/"onerror="a') === '<p>x</p>');
// placeholder e link personali non toccati dall'inserimento
$personalised = '<p><a href="https://www.example.org/mailing/?p=unsubscribe&amp;uid=0123456789abcdef">Cancellati</a> [NONESPANSO]</p></body>';
$res = AggregateClicksRewriter::addOpenPixel($personalised, $px);
check('pixel: resto del messaggio identico', str_replace($tag, '', $res) === $personalised);
check('pixel: nessun dato del destinatario nel tag', strpos($tag, 'uid') === false && strpos($tag, '@') === false && strpos($tag, '?') === false);
// identico per due destinatari: dipende solo dall'URL della campagna
$a = AggregateClicksRewriter::addOpenPixel('<body>Mario</body>', $px);
$b = AggregateClicksRewriter::addOpenPixel('<body>Anna</body>', $px);
check('pixel: stesso tag per destinatari diversi', str_replace('Mario', '', $a) === str_replace('Anna', '', $b));
// il pixel non e' un link: la riscrittura dei link non lo tocca
$rwp = $rw->rewriteHtml(AggregateClicksRewriter::addOpenPixel('<body><a href="https://www.example.com/articolo">A</a></body>', $px));
check('pixel: src non riscritto dal rewriter', strpos($rwp, 'src="'.$px.'"') !== false);
$t16 = AggregateClicksRewriter::randomToken(16);
check('randomToken base62 16 (token campagna)', (bool) preg_match('/^[0-9A-Za-z]{16}$/', $t16));

echo "\n$n test, $fail falliti (PHP ".PHP_VERSION.")\n";
exit($fail ? 1 : 0);
