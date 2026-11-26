<?php
/**
 * AggregateClicksPlugin - pagina statistiche (admin/?page=stats&pi=AggregateClicksPlugin)
 * Solo amministratori phpList: i superuser vedono tutte le campagne, gli altri solo le proprie.
 */
if (!defined('PHPLISTINIT')) {
    exit;
}

$acPlugin = isset($GLOBALS['plugins']['AggregateClicksPlugin']) ? $GLOBALS['plugins']['AggregateClicksPlugin'] : null;
if (!$acPlugin) {
    echo '<p>Il plugin Aggregate Clicks non è attivo.</p>';

    return;
}
$acLink = $acPlugin->linkTable();
$acClick = $acPlugin->clickTable();
$acCampaign = $acPlugin->campaignTable();
$acOpen = $acPlugin->openTable();
$acHasOpens = $acPlugin->tableExists($acOpen) && $acPlugin->tableExists($acCampaign);
// nota fissa accanto a ogni dato di apertura
$acOpenNote = 'Stima aggregata: Apple Mail e altri client aprono automaticamente le e-mail; il dato non distingue persone né aperture ripetute.';
$acMsg = $GLOBALS['tables']['message'];
$acOwnerWhere = '';
if (!isSuperUser()) {
    $acOwnerWhere = sprintf(' and m.owner = %d', isset($_SESSION['logindetails']['id']) ? (int) $_SESSION['logindetails']['id'] : -1);
}
$acSentExpr = '(m.astext + m.ashtml + m.astextandhtml + m.aspdf + m.astextandpdf)';
$acId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
// campagne presenti nelle statistiche: con link /go/ oppure con il pixel di apertura
$acIds = $acHasOpens ? sprintf('(select messageid from %s union select messageid from %s)', $acLink, $acCampaign) : sprintf('(select distinct messageid from %s)', $acLink);

// ---------------------------------------------------------------- ricerca (casella combinata)
// "ID – oggetto" scelto dall'elenco, oppure un ID esistente -> dettaglio; altrimenti filtro sull'oggetto
$acQ = isset($_GET['q']) && is_string($_GET['q']) ? trim(function_exists('mb_substr') ? mb_substr($_GET['q'], 0, 200, 'UTF-8') : substr($_GET['q'], 0, 200)) : '';
$acSearchWhere = '';
if (!$acId && $acQ !== '') {
    if (preg_match('/^#?(\d{1,10})(?:\s*[\x{2013}-].*)?$/u', $acQ, $acM)) {
        $acFound = Sql_Fetch_Row_Query(sprintf('select m.id from %s ids join %s m on m.id = ids.messageid where m.id = %d %s', $acIds, $acMsg, (int) $acM[1], $acOwnerWhere));
        if (!empty($acFound[0])) {
            $acId = (int) $acFound[0];
        }
    }
    if (!$acId) {
        // phpList puo' salvare l'oggetto con gli apostrofi escapati (l\'evento): si cercano entrambe le forme
        $acLikeOf = function ($v) {
            return sql_escape(str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $v));
        };
        $acSearchWhere = sprintf(" and (m.subject like '%%%s%%' or m.subject like '%%%s%%' or m.id = '%s')",
            $acLikeOf($acQ), $acLikeOf(addslashes($acQ)), sql_escape($acQ));
    }
}
$acSearchForm = function () use ($acIds, $acMsg, $acOwnerWhere, $acQ, $acId) {
    $tk = '';
    if (preg_match('/tk=([A-Za-z0-9]+)/', addCsrfGetToken(), $m)) {
        $tk = $m[1];
    }
    echo '<form method="get" action="./" class="acsearch" role="search">',
        '<input type="hidden" name="page" value="stats" /><input type="hidden" name="pi" value="AggregateClicksPlugin" />',
        $tk !== '' ? '<input type="hidden" name="tk" value="'.htmlspecialchars($tk).'" />' : '',
        '<label for="acq">Cerca campagna</label> ',
        '<input type="search" id="acq" name="q" list="acqlist" autocomplete="off" size="60" placeholder="ID o parole dell\'oggetto" value="',
        htmlspecialchars($acId ? '' : $acQ, ENT_QUOTES, 'UTF-8'), '" /> ',
        '<button type="submit" class="button">Cerca</button>';
    if ($acQ !== '' || $acId) {
        echo ' <a class="button" href="./?page=stats&amp;pi=AggregateClicksPlugin', htmlspecialchars(addCsrfGetToken()), '">Tutte le campagne</a>';
    }
    echo '<datalist id="acqlist">';
    $req = Sql_Query(sprintf('select m.id, m.subject from %s ids join %s m on m.id = ids.messageid where 1 %s order by m.id desc limit 1000', $acIds, $acMsg, $acOwnerWhere));
    while ($r = Sql_Fetch_Assoc($req)) {
        $subj = trim(preg_replace('/\s+/', ' ', stripslashes($r['subject'])));
        echo '<option value="', htmlspecialchars($r['id'].' – '.$subj, ENT_QUOTES, 'UTF-8'), '"></option>';
    }
    echo '</datalist></form>';
};

$acNum = function ($n) {
    return number_format((float) $n, 0, ',', '.');
};
// campagna senza token del pixel = spedita prima dell'attivazione del conteggio aperture: "n.d.", distinto da 0 aperture
$acNd = '<span class="acnd" title="inviata prima dell&#39;attivazione del conteggio aperture">n.d.</span>';
$acRatio = function ($clicks, $sent) {
    return $sent > 0 ? number_format(100 * $clicks / $sent, 2, ',', '.').'%' : '&ndash;';
};
$acShort = function ($url, $len = 80) {
    $u = (string) $url;
    if (function_exists('mb_strlen')) {
        $short = mb_strlen($u, 'UTF-8') > $len ? mb_substr($u, 0, $len - 1, 'UTF-8').'…' : $u;
    } else {
        $short = strlen($u) > $len ? substr($u, 0, $len - 1).'…' : $u;
    }

    return '<span title="'.htmlspecialchars($u, ENT_QUOTES, 'UTF-8').'">'.htmlspecialchars($short, ENT_QUOTES, 'UTF-8').'</span>';
};

// ---------------------------------------------------------------- esportazione CSV
if ($acId && isset($_GET['export']) && $_GET['export'] === 'csv') {
    $acCheck = Sql_Fetch_Row_Query(sprintf('select id from %s m where m.id = %d %s', $acMsg, $acId, $acOwnerWhere));
    if (empty($acCheck[0])) {
        echo '<p>Campagna non trovata.</p>';

        return;
    }
    $req = Sql_Query(sprintf('select l.token, l.url, c.day, c.clicks, c.bot_clicks from %s l left join %s c on c.linkid = l.id
        where l.messageid = %d order by l.id, c.day', $acLink, $acClick, $acId));
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="clic-aggregati-campagna-'.$acId.'.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM per Excel
    fputcsv($out, array('campagna', 'link_id', 'url', 'giorno', 'clic_esclusi_bot', 'clic_bot', 'clic_totali'), ';');
    while ($r = Sql_Fetch_Assoc($req)) {
        $h = (int) $r['clicks'];
        $b = (int) $r['bot_clicks'];
        fputcsv($out, array($acId, $r['token'], $r['url'], (string) $r['day'], $h, $b, $h + $b), ';');
    }
    fclose($out);
    exit;
}

echo '<style>.acstats td,.acstats th{padding:4px 8px;border-bottom:1px solid #ddd;text-align:left;vertical-align:top}.acstats td.n,.acstats th.n{text-align:right;white-space:nowrap}.acnote{background:#f5f5f5;padding:8px 12px;margin:8px 0 16px}.acopennote{background:#fff8e1;border-left:4px solid #f0b400;padding:8px 12px;margin:8px 0 16px}.acsmall{font-size:90%;color:#666}.acsearch{margin:8px 0 16px}.acnd{cursor:help;border-bottom:1px dotted #999;color:#666}.acsearch input[type=search]{max-width:100%}</style>';
echo '<div class="acnote"><strong>Clic totali, non persone.</strong> Il plugin conta quante volte è stato aperto ciascun link. '
    .'Per scelta non registra chi ha cliccato, quindi non può distinguere le persone uniche: '
    .'lo stesso destinatario che clicca tre volte conta tre clic. '
    .'I «clic dei bot» sono le richieste HEAD e quelle di scanner di sicurezza e anteprime (Safe Links, Proofpoint, Mimecast, ecc.).</div>';
if (defined('CLICKTRACK') && CLICKTRACK) {
    echo '<p class="error">Attenzione: CLICKTRACK è attivo in config.php, quindi phpList traccia di nuovo i clic per singolo utente (lt.php) anche sui link /go/.</p>';
}

$acSearchForm();

// ---------------------------------------------------------------- dettaglio campagna
if ($acId) {
    $m = Sql_Fetch_Assoc_Query(sprintf('select m.id, m.subject, m.sent, m.status, %s as sentcount from %s m where m.id = %d %s',
        $acSentExpr, $acMsg, $acId, $acOwnerWhere));
    if (empty($m['id'])) {
        echo '<p>Campagna non trovata.</p>';

        return;
    }
    $t = $acPlugin->messageTotals($acId);
    printf('<h3>Campagna %d: %s</h3>', $acId, htmlspecialchars(stripslashes($m['subject'])));
    printf('<p>Inviati: <strong>%s</strong> &middot; clic totali: <strong>%s</strong> &middot; esclusi i bot: <strong>%s</strong> &middot; clic/inviati (esclusi i bot): <strong>%s</strong></p>',
        $acNum($m['sentcount']), $acNum($t['human'] + $t['bot']), $acNum($t['human']), $acRatio($t['human'], $m['sentcount']));
    printf('<p><a class="button" href="%s&amp;export=csv">Esporta CSV</a> <a class="button" href="%s">Tutte le campagne</a></p>',
        $acPlugin->statsUrl($acId), $acPlugin->statsUrl());

    // ------------------------------------------------ aperture aggregate (1.1.0)
    if ($acHasOpens) {
        $acPx = Sql_Fetch_Row_Query(sprintf('select open_token from %s where messageid = %d', $acCampaign, $acId));
        $o = $acPlugin->openTotals($acId);
        echo '<h4>Aperture (stima aggregata)</h4>';
        printf('<div class="acopennote">%s</div>', htmlspecialchars($acOpenNote, ENT_QUOTES, 'UTF-8'));
        if (empty($acPx[0])) {
            printf('<p>Aperture: %s &ndash; questa campagna è stata inviata prima dell&#39;attivazione del conteggio aperture.</p>', $acNd);
        } else {
            printf('<p>Aperture totali: <strong>%s</strong> (%s degli inviati) &middot; escluse le automatiche: <strong>%s</strong> (%s degli inviati) &middot; automatiche (proxy, prefetch, scanner, HEAD): <strong>%s</strong></p>',
                $acNum($o['total']), $acRatio($o['total'], $m['sentcount']), $acNum($o['human']), $acRatio($o['human'], $m['sentcount']), $acNum($o['auto']));
            echo '<p class="acsmall">Le percentuali sono aperture divise per inviati: contano anche le aperture ripetute, quindi possono superare il 100%.</p>';
            echo '<table class="acstats"><tr><th>Giorno</th><th class="n">Aperture totali</th><th class="n">Escluse le automatiche</th><th class="n">Automatiche</th></tr>';
            $req = Sql_Query(sprintf('select day, opens, auto_opens from %s where messageid = %d order by day', $acOpen, $acId));
            $acRows = 0;
            while ($r = Sql_Fetch_Assoc($req)) {
                ++$acRows;
                printf('<tr><td>%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td></tr>', htmlspecialchars($r['day']),
                    $acNum($r['opens']), $acNum(max(0, $r['opens'] - $r['auto_opens'])), $acNum($r['auto_opens']));
            }
            if (!$acRows) {
                echo '<tr><td colspan="4">Nessuna apertura finora.</td></tr>';
            }
            echo '</table>';
        }
    }

    echo '<h4>Clic per link</h4><table class="acstats"><tr><th>#</th><th>URL</th><th class="n">Totali</th><th class="n">Esclusi i bot</th><th class="n">Bot</th></tr>';
    $req = Sql_Query(sprintf('select l.id, l.token, l.url, coalesce(sum(c.clicks),0) as h, coalesce(sum(c.bot_clicks),0) as b
        from %s l left join %s c on c.linkid = l.id where l.messageid = %d group by l.id, l.token, l.url order by h desc, l.id', $acLink, $acClick, $acId));
    $acIndex = array();
    $i = 0;
    while ($r = Sql_Fetch_Assoc($req)) {
        $acIndex[$r['id']] = ++$i;
        printf('<tr><td>%d</td><td>%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td></tr>',
            $i, $acShort($r['url']), $acNum($r['h'] + $r['b']), $acNum($r['h']), $acNum($r['b']));
    }
    echo '</table>';

    echo '<h4>Clic per giorno</h4><table class="acstats"><tr><th>Giorno</th><th>Link</th><th class="n">Totali</th><th class="n">Esclusi i bot</th><th class="n">Bot</th></tr>';
    $req = Sql_Query(sprintf('select c.day, c.linkid, c.clicks, c.bot_clicks from %s c join %s l on l.id = c.linkid
        where l.messageid = %d order by c.day, c.linkid', $acClick, $acLink, $acId));
    $acDay = null;
    $acDayTot = array(0, 0);
    $acFlush = function ($day, $tot) use ($acNum) {
        if ($day !== null) {
            printf('<tr><td><strong>%s</strong></td><td><strong>totale giorno</strong></td><td class="n"><strong>%s</strong></td><td class="n"><strong>%s</strong></td><td class="n"><strong>%s</strong></td></tr>',
                htmlspecialchars($day), $acNum($tot[0] + $tot[1]), $acNum($tot[0]), $acNum($tot[1]));
        }
    };
    while ($r = Sql_Fetch_Assoc($req)) {
        if ($acDay !== null && $r['day'] !== $acDay) {
            $acFlush($acDay, $acDayTot);
            $acDayTot = array(0, 0);
        }
        $acDay = $r['day'];
        $acDayTot[0] += $r['clicks'];
        $acDayTot[1] += $r['bot_clicks'];
        printf('<tr><td>%s</td><td>#%d</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td></tr>',
            htmlspecialchars($r['day']), isset($acIndex[$r['linkid']]) ? $acIndex[$r['linkid']] : 0,
            $acNum($r['clicks'] + $r['bot_clicks']), $acNum($r['clicks']), $acNum($r['bot_clicks']));
    }
    $acFlush($acDay, $acDayTot);
    if ($acDay === null) {
        echo '<tr><td colspan="5">Nessun clic finora.</td></tr>';
    }
    echo '</table>';

    return;
}

// ---------------------------------------------------------------- elenco campagne
$acPerPage = 50;
$acStart = isset($_GET['start']) ? max(0, (int) $_GET['start']) : 0;
$acCount = Sql_Fetch_Row_Query(sprintf('select count(*) from %s ids join %s m on m.id = ids.messageid where 1 %s %s', $acIds, $acMsg, $acOwnerWhere, $acSearchWhere));
$acCount = isset($acCount[0]) ? (int) $acCount[0] : 0;
if ($acQ !== '') {
    printf('<p>%s campagne trovate per &laquo;%s&raquo;.</p>', $acNum($acCount), htmlspecialchars($acQ, ENT_QUOTES, 'UTF-8'));
}
if (!$acCount) {
    echo $acQ !== '' ? '' : '<p>Nessuna campagna inviata con il plugin attivo.</p>';

    return;
}
$acOpenJoin = $acHasOpens
    ? sprintf('left join (select messageid, 1 as px from %s) p on p.messageid = ids.messageid
       left join (select messageid, sum(opens) as o, sum(auto_opens) as oa from %s group by messageid) o on o.messageid = ids.messageid', $acCampaign, $acOpen)
    : '';
$acOpenCols = $acHasOpens ? ', coalesce(p.px,0) as px, coalesce(o.o,0) as o, coalesce(o.oa,0) as oa' : ', 0 as px, 0 as o, 0 as oa';
$req = Sql_Query(sprintf('select m.id, m.subject, m.sent, m.status, %s as sentcount, coalesce(x.links,0) as links, coalesce(x.h,0) as h, coalesce(x.b,0) as b %s
    from %s ids
    join %s m on m.id = ids.messageid
    left join (select l.messageid, count(distinct l.id) as links, coalesce(sum(c.clicks),0) as h, coalesce(sum(c.bot_clicks),0) as b
          from %s l left join %s c on c.linkid = l.id group by l.messageid) x on x.messageid = ids.messageid
    %s
    where 1 %s %s order by m.id desc limit %d offset %d',
    $acSentExpr, $acOpenCols, $acIds, $acMsg, $acLink, $acClick, $acOpenJoin, $acOwnerWhere, $acSearchWhere, $acPerPage, $acStart));
if ($acHasOpens) {
    printf('<div class="acopennote"><strong>Aperture:</strong> %s Le percentuali sono aperture divise per inviati (possono superare il 100%%). Le campagne inviate prima dell&#39;attivazione del conteggio aperture mostrano &laquo;n.d.&raquo;; &laquo;0&raquo; vuol dire pixel presente e nessuna apertura.</div>', htmlspecialchars($acOpenNote, ENT_QUOTES, 'UTF-8'));
}
echo '<table class="acstats"><tr><th>ID</th><th>Campagna</th><th>Stato / inviata</th><th class="n">Inviati</th><th class="n">Clic totali</th><th class="n">Esclusi i bot</th><th class="n">Clic/inviati<br/>(esclusi i bot)</th>'
    .'<th class="n">Aperture<br/>(stima, totali)</th><th class="n">Aperture/inviati<br/>(totali)</th><th class="n">Aperture escluse<br/>le automatiche</th><th class="n">Aperture/inviati<br/>(escluse le automatiche)</th><th></th></tr>';
while ($r = Sql_Fetch_Assoc($req)) {
    printf('<tr><td>%d</td><td>%s</td><td>%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td><a href="%s">dettaglio</a> &middot; <a href="%s&amp;export=csv">CSV</a></td></tr>',
        $r['id'], htmlspecialchars(stripslashes($r['subject'])),
        $r['status'] === 'sent' && $r['sent'] ? htmlspecialchars(formatDateTime($r['sent'], 1)) : htmlspecialchars($r['status']),
        $acNum($r['sentcount']), $acNum($r['h'] + $r['b']), $acNum($r['h']), $r['links'] ? $acRatio($r['h'], $r['sentcount']) : '&ndash;',
        $r['px'] ? $acNum($r['o']) : $acNd, $r['px'] ? $acRatio($r['o'], $r['sentcount']) : $acNd,
        $r['px'] ? $acNum(max(0, $r['o'] - $r['oa'])) : $acNd, $r['px'] ? $acRatio(max(0, $r['o'] - $r['oa']), $r['sentcount']) : $acNd,
        $acPlugin->statsUrl($r['id']), $acPlugin->statsUrl($r['id']));
}
echo '</table>';
if ($acCount > $acPerPage) {
    echo '<p>';
    for ($s = 0; $s < $acCount; $s += $acPerPage) {
        if ($s == $acStart) {
            printf(' <strong>%d</strong>', $s / $acPerPage + 1);
        } else {
            printf(' <a href="%s&amp;start=%d%s">%d</a>', $acPlugin->statsUrl(), $s, $acQ !== '' ? '&amp;q='.htmlspecialchars(rawurlencode($acQ)) : '', $s / $acPerPage + 1);
        }
    }
    echo '</p>';
}
