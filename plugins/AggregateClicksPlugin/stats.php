<?php
/**
 * AggregateClicksPlugin - statistics page (admin/?page=stats&pi=AggregateClicksPlugin)
 * phpList administrators only: super users see every campaign, the others only their own.
 * Texts are English and go through AggregateClicksPlugin::t() (translations in lang/).
 */
if (!defined('PHPLISTINIT')) {
    exit;
}

$acPlugin = isset($GLOBALS['plugins']['AggregateClicksPlugin']) ? $GLOBALS['plugins']['AggregateClicksPlugin'] : null;
if (!$acPlugin) {
    echo '<p>The Aggregate Clicks plugin is not active.</p>';

    return;
}
$acLink = $acPlugin->linkTable();
$acClick = $acPlugin->clickTable();
$acCampaign = $acPlugin->campaignTable();
$acOpen = $acPlugin->openTable();
$acHasOpens = $acPlugin->tableExists($acOpen) && $acPlugin->tableExists($acCampaign);
// short helpers: translation (plain text, escaped) and number format of the admin language
$acT = function ($text) {
    return htmlspecialchars(call_user_func_array(array('AggregateClicksPlugin', 't'), func_get_args()), ENT_QUOTES, 'UTF-8');
};
// fixed note next to every open figure
$acOpenNote = AggregateClicksPlugin::t('Aggregate estimate: Apple Mail and other clients open e-mails automatically; the figure does not tell people or repeated opens apart.');
$acMsg = $GLOBALS['tables']['message'];
$acOwnerWhere = '';
if (!isSuperUser()) {
    $acOwnerWhere = sprintf(' and m.owner = %d', isset($_SESSION['logindetails']['id']) ? (int) $_SESSION['logindetails']['id'] : -1);
}
$acSentExpr = '(m.astext + m.ashtml + m.astextandhtml + m.aspdf + m.astextandpdf)';
$acId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
// campaigns in the statistics: with /go/ links or with the open pixel
$acIds = $acHasOpens ? sprintf('(select messageid from %s union select messageid from %s)', $acLink, $acCampaign) : sprintf('(select distinct messageid from %s)', $acLink);

// ---------------------------------------------------------------- search (combo box)
// "ID – subject" picked from the list, or an existing ID -> detail; otherwise filter on the subject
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
        // phpList may store the subject with escaped apostrophes (l\'evento): search both forms
        $acLikeOf = function ($v) {
            return sql_escape(str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $v));
        };
        $acSearchWhere = sprintf(" and (m.subject like '%%%s%%' or m.subject like '%%%s%%' or m.id = '%s')",
            $acLikeOf($acQ), $acLikeOf(addslashes($acQ)), sql_escape($acQ));
    }
}
$acSearchForm = function () use ($acIds, $acMsg, $acOwnerWhere, $acQ, $acId, $acT) {
    $tk = '';
    if (preg_match('/tk=([A-Za-z0-9]+)/', addCsrfGetToken(), $m)) {
        $tk = $m[1];
    }
    echo '<form method="get" action="./" class="acsearch" role="search">',
        '<input type="hidden" name="page" value="stats" /><input type="hidden" name="pi" value="AggregateClicksPlugin" />',
        $tk !== '' ? '<input type="hidden" name="tk" value="'.htmlspecialchars($tk).'" />' : '',
        '<label for="acq">', $acT('Search campaign'), '</label> ',
        '<input type="search" id="acq" name="q" list="acqlist" autocomplete="off" size="60" placeholder="', $acT('ID or words of the subject'), '" value="',
        htmlspecialchars($acId ? '' : $acQ, ENT_QUOTES, 'UTF-8'), '" /> ',
        '<button type="submit" class="button">', $acT('Search'), '</button>';
    if ($acQ !== '' || $acId) {
        echo ' <a class="button" href="./?page=stats&amp;pi=AggregateClicksPlugin', htmlspecialchars(addCsrfGetToken()), '">', $acT('All campaigns'), '</a>';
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
    return AggregateClicksPlugin::num($n);
};
// campaign without a pixel token = sent before open counting was enabled: "n/a", distinct from 0 opens
$acNd = '<span class="acnd" title="'.$acT('sent before open counting was enabled').'">'.$acT('n/a').'</span>';
$acRatio = function ($clicks, $sent) {
    return $sent > 0 ? AggregateClicksPlugin::num(100 * $clicks / $sent, 2).'%' : '&ndash;';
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

// ---------------------------------------------------------------- CSV export
if ($acId && isset($_GET['export']) && $_GET['export'] === 'csv') {
    $acCheck = Sql_Fetch_Row_Query(sprintf('select id from %s m where m.id = %d %s', $acMsg, $acId, $acOwnerWhere));
    if (empty($acCheck[0])) {
        echo '<p>', $acT('Campaign not found.'), '</p>';

        return;
    }
    $req = Sql_Query(sprintf('select l.token, l.url, c.day, c.clicks, c.bot_clicks from %s l left join %s c on c.linkid = l.id
        where l.messageid = %d order by l.id, c.day', $acLink, $acClick, $acId));
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.preg_replace('/[^a-z0-9-]/', '-', strtolower(AggregateClicksPlugin::t('aggregate-clicks-campaign'))).'-'.$acId.'.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM for Excel
    fputcsv($out, array_map(array('AggregateClicksPlugin', 't'), array('campaign', 'link_id', 'url', 'day', 'clicks_excluding_bots', 'bot_clicks', 'total_clicks')), ';');
    while ($r = Sql_Fetch_Assoc($req)) {
        $h = (int) $r['clicks'];
        $b = (int) $r['bot_clicks'];
        fputcsv($out, array($acId, $r['token'], $r['url'], (string) $r['day'], $h, $b, $h + $b), ';');
    }
    fclose($out);
    exit;
}

echo '<style>.acstats td,.acstats th{padding:4px 8px;border-bottom:1px solid #ddd;text-align:left;vertical-align:top}.acstats td.n,.acstats th.n{text-align:right;white-space:nowrap}.acnote{background:#f5f5f5;padding:8px 12px;margin:8px 0 16px}.acopennote{background:#fff8e1;border-left:4px solid #f0b400;padding:8px 12px;margin:8px 0 16px}.acsmall{font-size:90%;color:#666}.acsearch{margin:8px 0 16px}.acnd{cursor:help;border-bottom:1px dotted #999;color:#666}.acsearch input[type=search]{max-width:100%}</style>';
echo '<div class="acnote"><strong>', $acT('Total clicks, not people.'), '</strong> ',
    $acT('The plugin counts how many times each link was opened. By design it does not record who clicked, so it cannot tell unique people apart: the same recipient clicking three times counts three clicks. "Bot clicks" are HEAD requests and requests from security scanners and previews (Safe Links, Proofpoint, Mimecast, etc.).'),
    '</div>';
if (defined('CLICKTRACK') && CLICKTRACK) {
    echo '<p class="error">', $acT('Warning: CLICKTRACK is enabled in config.php, so phpList tracks clicks per user again (lt.php), on the /go/ links too.'), '</p>';
}

$acSearchForm();

// ---------------------------------------------------------------- campaign detail
if ($acId) {
    $m = Sql_Fetch_Assoc_Query(sprintf('select m.id, m.subject, m.sent, m.status, %s as sentcount from %s m where m.id = %d %s',
        $acSentExpr, $acMsg, $acId, $acOwnerWhere));
    if (empty($m['id'])) {
        echo '<p>', $acT('Campaign not found.'), '</p>';

        return;
    }
    $t = $acPlugin->messageTotals($acId);
    printf('<h3>%s</h3>', $acT('Campaign %d: %s', $acId, stripslashes($m['subject'])));
    printf('<p>%s: <strong>%s</strong> &middot; %s: <strong>%s</strong> &middot; %s: <strong>%s</strong> &middot; %s: <strong>%s</strong></p>',
        $acT('Sent'), $acNum($m['sentcount']), $acT('total clicks'), $acNum($t['human'] + $t['bot']), $acT('excluding bots'), $acNum($t['human']),
        $acT('clicks/sent (excluding bots)'), $acRatio($t['human'], $m['sentcount']));
    printf('<p><a class="button" href="%s&amp;export=csv">%s</a> <a class="button" href="%s">%s</a></p>',
        $acPlugin->statsUrl($acId), $acT('Export CSV'), $acPlugin->statsUrl(), $acT('All campaigns'));

    // ------------------------------------------------ aggregate opens (1.1.0)
    if ($acHasOpens) {
        $acPx = Sql_Fetch_Row_Query(sprintf('select open_token from %s where messageid = %d', $acCampaign, $acId));
        $o = $acPlugin->openTotals($acId);
        echo '<h4>', $acT('Opens (aggregate estimate)'), '</h4>';
        printf('<div class="acopennote">%s</div>', htmlspecialchars($acOpenNote, ENT_QUOTES, 'UTF-8'));
        if (empty($acPx[0])) {
            printf('<p>%s: %s &ndash; %s</p>', $acT('Opens'), $acNd, $acT('this campaign was sent before open counting was enabled.'));
        } else {
            printf('<p>%s: <strong>%s</strong> (%s) &middot; %s: <strong>%s</strong> (%s) &middot; %s: <strong>%s</strong></p>',
                $acT('Total opens'), $acNum($o['total']), $acT('%s of sent', $acRatio($o['total'], $m['sentcount'])),
                $acT('excluding automatic ones'), $acNum($o['human']), $acT('%s of sent', $acRatio($o['human'], $m['sentcount'])),
                $acT('automatic (proxies, prefetch, scanners, HEAD)'), $acNum($o['auto']));
            echo '<p class="acsmall">', $acT('Percentages are opens divided by sent: repeated opens count too, so they can exceed 100%.'), '</p>';
            printf('<table class="acstats"><tr><th>%s</th><th class="n">%s</th><th class="n">%s</th><th class="n">%s</th></tr>',
                $acT('Day'), $acT('Total opens'), $acT('Excluding automatic ones'), $acT('Automatic'));
            $req = Sql_Query(sprintf('select day, opens, auto_opens from %s where messageid = %d order by day', $acOpen, $acId));
            $acRows = 0;
            while ($r = Sql_Fetch_Assoc($req)) {
                ++$acRows;
                printf('<tr><td>%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td></tr>', htmlspecialchars($r['day']),
                    $acNum($r['opens']), $acNum(max(0, $r['opens'] - $r['auto_opens'])), $acNum($r['auto_opens']));
            }
            if (!$acRows) {
                echo '<tr><td colspan="4">', $acT('No opens so far.'), '</td></tr>';
            }
            echo '</table>';
        }
    }

    printf('<h4>%s</h4><table class="acstats"><tr><th>#</th><th>URL</th><th class="n">%s</th><th class="n">%s</th><th class="n">%s</th></tr>',
        $acT('Clicks per link'), $acT('Total'), $acT('Excluding bots'), $acT('Bots'));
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

    printf('<h4>%s</h4><table class="acstats"><tr><th>%s</th><th>%s</th><th class="n">%s</th><th class="n">%s</th><th class="n">%s</th></tr>',
        $acT('Clicks per day'), $acT('Day'), $acT('Link'), $acT('Total'), $acT('Excluding bots'), $acT('Bots'));
    $req = Sql_Query(sprintf('select c.day, c.linkid, c.clicks, c.bot_clicks from %s c join %s l on l.id = c.linkid
        where l.messageid = %d order by c.day, c.linkid', $acClick, $acLink, $acId));
    $acDay = null;
    $acDayTot = array(0, 0);
    $acFlush = function ($day, $tot) use ($acNum, $acT) {
        if ($day !== null) {
            printf('<tr><td><strong>%s</strong></td><td><strong>%s</strong></td><td class="n"><strong>%s</strong></td><td class="n"><strong>%s</strong></td><td class="n"><strong>%s</strong></td></tr>',
                htmlspecialchars($day), $acT('day total'), $acNum($tot[0] + $tot[1]), $acNum($tot[0]), $acNum($tot[1]));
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
        echo '<tr><td colspan="5">', $acT('No clicks so far.'), '</td></tr>';
    }
    echo '</table>';

    return;
}

// ---------------------------------------------------------------- campaign list
$acPerPage = 50;
$acStart = isset($_GET['start']) ? max(0, (int) $_GET['start']) : 0;
$acCount = Sql_Fetch_Row_Query(sprintf('select count(*) from %s ids join %s m on m.id = ids.messageid where 1 %s %s', $acIds, $acMsg, $acOwnerWhere, $acSearchWhere));
$acCount = isset($acCount[0]) ? (int) $acCount[0] : 0;
if ($acQ !== '') {
    printf('<p>%s</p>', $acT('%s campaigns found for "%s".', $acNum($acCount), $acQ));
}
if (!$acCount) {
    echo $acQ !== '' ? '' : '<p>'.$acT('No campaign sent with the plugin active yet.').'</p>';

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
    printf('<div class="acopennote"><strong>%s:</strong> %s %s</div>', $acT('Opens'), htmlspecialchars($acOpenNote, ENT_QUOTES, 'UTF-8'),
        $acT('Percentages are opens divided by sent (they can exceed 100%%). Campaigns sent before open counting was enabled show "%s"; "0" means the pixel was there and nobody opened.', AggregateClicksPlugin::t('n/a')));
}
// header labels may contain a line break, written as "|" in the text to translate
$acTh = function ($text) use ($acT) {
    return str_replace('|', '<br/>', $acT($text));
};
echo '<table class="acstats"><tr><th>ID</th><th>', $acT('Campaign'), '</th><th>', $acT('Status / sent'), '</th><th class="n">', $acT('Sent'), '</th>',
    '<th class="n">', $acT('Total clicks'), '</th><th class="n">', $acT('Excluding bots'), '</th><th class="n">', $acTh('Clicks/sent|(excluding bots)'), '</th>',
    '<th class="n">', $acTh('Opens|(estimate, total)'), '</th><th class="n">', $acTh('Opens/sent|(total)'), '</th>',
    '<th class="n">', $acTh('Opens excluding|automatic ones'), '</th><th class="n">', $acTh('Opens/sent|(excluding automatic ones)'), '</th><th></th></tr>';
$acDetail = $acT('details');
while ($r = Sql_Fetch_Assoc($req)) {
    printf('<tr><td>%d</td><td>%s</td><td>%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td><td><a href="%s">%s</a> &middot; <a href="%s&amp;export=csv">CSV</a></td></tr>',
        $r['id'], htmlspecialchars(stripslashes($r['subject'])),
        $r['status'] === 'sent' && $r['sent'] ? htmlspecialchars(formatDateTime($r['sent'], 1)) : htmlspecialchars($r['status']),
        $acNum($r['sentcount']), $acNum($r['h'] + $r['b']), $acNum($r['h']), $r['links'] ? $acRatio($r['h'], $r['sentcount']) : '&ndash;',
        $r['px'] ? $acNum($r['o']) : $acNd, $r['px'] ? $acRatio($r['o'], $r['sentcount']) : $acNd,
        $r['px'] ? $acNum(max(0, $r['o'] - $r['oa'])) : $acNd, $r['px'] ? $acRatio(max(0, $r['o'] - $r['oa']), $r['sentcount']) : $acNd,
        $acPlugin->statsUrl($r['id']), $acDetail, $acPlugin->statsUrl($r['id']));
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
