#!/bin/bash
# Test dell'endpoint /go/ con php-cgi (senza Apache).
# Uso: DB=... PHPLIST_CONFIG=... test_endpoint_cli.sh [ea-phpNN|php]   (altre variabili: EP, PHP_CGI, OWNER)
# Dalla 1.0.2 lavora su tabelle SEPARATE actest_AggregateClicksPlugin_{link,click} (create e poi eliminate),
# mai sulle tabelle vere: le righe dei link veri non si cancellano mai (trigger _nodelete).
set -u
V=${1:-php}
# php-cgi to use: PHP_CGI, or the cPanel EasyApache one when the argument is "ea-phpNN".
case "$V" in ea-php*) CGI=${PHP_CGI:-/opt/cpanel/$V/root/usr/bin/php-cgi};; *) CGI=${PHP_CGI:-php-cgi};; esac
ROOT=$(cd "$(dirname "$0")/.." && pwd)
EP=${EP:-$ROOT/plugins/AggregateClicksPlugin/go/index.php}
DB=${DB:?set DB to the phpList database name (the test uses separate actest_ tables)}
PHPLIST_CONFIG=${PHPLIST_CONFIG:?set PHPLIST_CONFIG to the path of phpList config.php}
W=$(mktemp -d /tmp/actest.XXXXXX); chmod 755 $W
M="mysql -N -B $DB"
T=actest_AggregateClicksPlugin
pass=0; fail=0
ok(){ if [ "$1" = "$2" ]; then echo "ok   $3"; pass=$((pass+1)); else echo "FAIL $3 (atteso '$2', ottenuto '$1')"; fail=$((fail+1)); fi; }
cat > $W/config.php <<PHP
<?php return array('phplist_config'=>'$PHPLIST_CONFIG','table_prefix'=>'actest_','cache_dir'=>'$W/cache','fallback_url'=>'https://www.example.org/');
PHP
printf '<?php return array("db"=>array("host"=>"127.0.0.1","port"=>1,"user"=>"x","password"=>"x","name"=>"x"),"cache_dir"=>"%s/cache","fallback_url"=>"https://www.example.org/");' $W > $W/config.dbdown.php
mkdir $W/cache; chown -R ${OWNER:-$(id -un)}: $W 2>/dev/null
req(){ # method query ua [config]
  env -i REDIRECT_STATUS=1 GATEWAY_INTERFACE=CGI/1.1 SCRIPT_FILENAME=$EP REQUEST_METHOD="$1" QUERY_STRING="$2" \
    HTTP_USER_AGENT="$3" AGGREGATECLICKS_CONFIG="${4:-$W/config.php}" $CGI -d display_errors=1 -d error_reporting=-1 2>&1
}
status(){ awk 'NR==1 && !/^Status:/ {print "200"; exit} /^Status:/ {print $2; exit}'; }
loc(){ grep -i '^Location:' | tr -d '\r'; }
counts(){ $M -e "select coalesce(sum(clicks),0), coalesce(sum(bot_clicks),0) from ${T}_click c join ${T}_link l on l.id=c.linkid where l.token='$1'" | tr '\t' ' '; }

$M -e "drop table if exists ${T}_link, ${T}_click; create table ${T}_link like phplist_AggregateClicksPlugin_link; create table ${T}_click like phplist_AggregateClicksPlugin_click;
insert into ${T}_link (token,messageid,urlhash,url,created) values
 ('TestTok0001',0,sha1('https://www.example.com/a?x=1&y=2'),'https://www.example.com/a?x=1&y=2',now()),
 ('TestTok0002',0,sha1('https://it.wikipedia.org/wiki/Università'),'https://it.wikipedia.org/wiki/Università',now()),
 ('TestTok0003',0,sha1('https://www.example.com/b?utm_source=vecchio&k=v#frag'),'https://www.example.com/b?utm_source=vecchio&k=v#frag',now()),
 ('TestTok0004',0,sha1('javascript:alert(1)'),'javascript:alert(1)',now());"
CHROME='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'

out=$(req GET id=TestTok0001 "$CHROME"); ok "$(echo "$out" | status)" 302 "GET link valido -> 302"
ok "$(echo "$out" | loc)" "Location: https://www.example.com/a?x=1&y=2" "Location corretta"
ok "$(echo "$out" | grep -ci '^Cache-Control: no-store')" 1 "Cache-Control: no-store"
ok "$(echo "$out" | grep -ci '^Referrer-Policy: no-referrer')" 1 "Referrer-Policy: no-referrer"
ok "$(echo "$out" | grep -ci '^Set-Cookie')" 0 "nessun cookie"
ok "$(counts TestTok0001)" "1 0" "contatore +1 (clicks)"
out=$(req GET id=TestTok0001 "$CHROME"); ok "$(counts TestTok0001)" "2 0" "secondo clic +1"
out=$(req GET "id=TestTok0001." "$CHROME"); ok "$(echo "$out" | loc)" "Location: https://www.example.com/a?x=1&y=2" "punto in coda ignorato"
out=$(req GET "id=TestTok0001/" "$CHROME"); ok "$(echo "$out" | status)" 302 "barra in coda ignorata"; ok "$(counts TestTok0001)" "4 0" "contati anche con punteggiatura"
# link inesistenti -> home + missing.log
out=$(req GET id=NonEsiste99 "$CHROME"); ok "$(echo "$out" | status)" 302 "token inesistente -> 302"
ok "$(echo "$out" | loc)" "Location: https://www.example.org/" "token inesistente -> home (fallback_url)"
ok "$(echo "$out" | grep -ci '^Cache-Control: no-store')" 1 "redirect home no-store"
ok "$(cat $W/missing.log 2>/dev/null)" "$(date +%F)	NonEsiste99" "missing.log: solo data e token"
out=$(req GET id=ab "$CHROME"); ok "$(echo "$out" | loc)" "Location: https://www.example.org/" "token malformato -> home"
out=$(req GET "id=..%2F..%2Fetc" "$CHROME"); ok "$(echo "$out" | loc)" "Location: https://www.example.org/" "percorso strano -> home"
out=$(req GET "" "$CHROME"); ok "$(echo "$out" | loc)" "Location: https://www.example.org/" "/go/ senza token -> home"
ok "$(wc -l < $W/missing.log | tr -d ' ')" 1 "malformati non annotati"
out=$(req GET id=TestTok0004 "$CHROME"); ok "$(echo "$out" | loc)" "Location: https://www.example.org/" "URL non http nel DB -> home"
ok "$(grep -c "$CHROME\|127.0.0.1" $W/missing.log)" 0 "nessun dato del visitatore nel log"
# bot
out=$(req GET "id=TestTok0001" "Mozilla/5.0 (Windows NT 10.0; Win64; x64; BingPreview/1.0b) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36")
ok "$(echo "$out" | status)" 302 "UA Safe Links/BingPreview -> 302"; ok "$(counts TestTok0001)" "4 1" "UA Safe Links -> bot_clicks"
out=$(req GET id=TestTok0001 "Mozilla/5.0 (compatible; Proofpoint URL Defense)"); ok "$(counts TestTok0001)" "4 2" "UA Proofpoint -> bot_clicks"
out=$(req GET id=TestTok0001 ""); ok "$(counts TestTok0001)" "4 3" "UA vuoto -> bot_clicks"
out=$(req HEAD id=TestTok0001 "$CHROME"); ok "$(echo "$out" | status)" 302 "HEAD -> 302"; ok "$(counts TestTok0001)" "4 4" "HEAD -> bot_clicks"
out=$(req POST id=TestTok0001 "$CHROME"); ok "$(echo "$out" | status)" 405 "POST -> 405"; ok "$(counts TestTok0001)" "4 4" "POST non conta"
out=$(req GET id=TestTok0002 "$CHROME"); ok "$(echo "$out" | loc)" "Location: https://it.wikipedia.org/wiki/Universit%C3%A0" "unicode codificato nel Location"
out=$(req GET "id=TestTok0003&utm_source=phpList&utm_medium=email&utm_content=HTML&evil=1" "$CHROME")
ok "$(echo "$out" | loc)" "Location: https://www.example.com/b?k=v&utm_source=phpList&utm_medium=email&utm_content=HTML#frag" "UTM aggiunti da phpList portati a destinazione"
ok "$(ls $W/cache/Te/ 2>/dev/null | sort | tr '\n' ' ')" "TestTok0001 TestTok0002 TestTok0003 TestTok0004 " "copia di riserva creata"
# DB non raggiungibile
out=$(req GET id=TestTok0001 "$CHROME" $W/config.dbdown.php)
ok "$(echo "$out" | status)" 302 "DB giu', link in cache -> 302"; ok "$(counts TestTok0001)" "4 4" "DB giu': nessun conteggio"
out=$(req GET id=NonInCache1 "$CHROME" $W/config.dbdown.php)
ok "$(echo "$out" | status)" 503 "DB giu', link non in cache -> 503 (potrebbe essere valido)"
ok "$(echo "$out" | grep -ci 'warning\|notice\|deprecated\|fatal')" 0 "nessun warning PHP"
# trigger sulle tabelle vere
# su una riga vera ma dentro una transazione annullata: se il trigger mancasse, la riga tornerebbe comunque
err=$($M -e "start transaction; delete from phplist_AggregateClicksPlugin_link order by id limit 1; rollback;" 2>&1)
case "$err" in *"non si cancellano mai"*|*"never deleted"*) ok 1 1 "trigger _nodelete attivo sulla tabella vera";; *) ok "$err" "errore del trigger" "trigger _nodelete attivo sulla tabella vera";; esac
$M -e "drop table ${T}_link, ${T}_click"
rm -rf $W
echo; echo "$V: $pass ok, $fail falliti"
