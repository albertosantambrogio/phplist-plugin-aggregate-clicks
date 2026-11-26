#!/bin/bash
# Test del pixel di apertura /go/o/<token>.gif (open.php) con php-cgi, senza Apache.
# Uso: DB=... PHPLIST_CONFIG=... test_open_endpoint_cli.sh [ea-phpNN|php]   (altre variabili: EP, PHP_CGI, OWNER)
# Lavora su tabelle SEPARATE actest_AggregateClicksPlugin_{campaign,open}, create e poi eliminate:
# mai sulle tabelle vere (le righe vere non si cancellano mai, trigger _nodelete).
set -u
V=${1:-php}
# php-cgi to use: PHP_CGI, or the cPanel EasyApache one when the argument is "ea-phpNN".
case "$V" in ea-php*) CGI=${PHP_CGI:-/opt/cpanel/$V/root/usr/bin/php-cgi};; *) CGI=${PHP_CGI:-php-cgi};; esac
ROOT=$(cd "$(dirname "$0")/.." && pwd)
EP=${EP:-$ROOT/plugins/AggregateClicksPlugin/go/open.php}
DB=${DB:?set DB to the phpList database name (the test uses separate actest_ tables)}
PHPLIST_CONFIG=${PHPLIST_CONFIG:?set PHPLIST_CONFIG to the path of phpList config.php}
OWNER=${OWNER:-$(id -un)}
W=$(mktemp -d /tmp/actestopen.XXXXXX); chmod 755 $W
O=$(mktemp -d /tmp/actestopenout.XXXXXX) # output binario delle richieste (la GIF contiene byte 0: non sta in una variabile bash)
M="mysql -N -B $DB"
T=actest_AggregateClicksPlugin
pass=0; fail=0
ok(){ if [ "$1" = "$2" ]; then echo "ok   $3"; pass=$((pass+1)); else echo "FAIL $3 (atteso '$2', ottenuto '$1')"; fail=$((fail+1)); fi; }
cat > $W/config.php <<PHP
<?php return array('phplist_config'=>'$PHPLIST_CONFIG','table_prefix'=>'actest_','cache_dir'=>'$W/cache','fallback_url'=>'https://www.example.org/');
PHP
printf '<?php return array("db"=>array("host"=>"127.0.0.1","port"=>1,"user"=>"x","password"=>"x","name"=>"x"),"table_prefix"=>"actest_");' > $W/config.dbdown.php
chown -R $OWNER: $W 2>/dev/null
req(){ # method uri ua [config] -> output CGI completo (header + corpo)
  env -i REDIRECT_STATUS=1 GATEWAY_INTERFACE=CGI/1.1 SCRIPT_FILENAME=$EP REQUEST_METHOD="$1" REQUEST_URI="$2" \
    QUERY_STRING="${2#*\?}" HTTP_USER_AGENT="$3" HTTP_REFERER="https://mail.example.com/inbox/42" HTTP_COOKIE="sess=abc" REMOTE_ADDR=203.0.113.77 \
    AGGREGATECLICKS_CONFIG="${4:-$W/config.php}" $CGI -d display_errors=1 -d error_reporting=-1 2>&1 | tee $O/last.bin
}
hdr(){ sed -n '1,/^\r\{0,1\}$/p' | tr -d '\r'; }
status(){ awk 'NR==1 && !/^Status:/ {print "200"; exit} /^Status:/ {print $2; exit}'; }
# md5 del corpo dell'ultima risposta, letto dal file (stdin ignorato)
body_md5(){ cat >/dev/null; perl -0777 -ne '$i=index($_,"\r\n\r\n"); print substr($_,$i+4) if $i>=0' $O/last.bin | md5sum | cut -d' ' -f1; }
counts(){ $M -e "select coalesce(sum(opens),0), coalesce(sum(auto_opens),0) from ${T}_open where messageid=$1" | tr '\t' ' '; }
GIFMD5=$(echo 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' | base64 -d | md5sum | cut -d' ' -f1)

$M -e "drop table if exists ${T}_campaign, ${T}_open;
create table ${T}_campaign like phplist_AggregateClicksPlugin_campaign; create table ${T}_open like phplist_AggregateClicksPlugin_open;
insert into ${T}_campaign (messageid, open_token, created) values (900001,'TestOpenTok00001',now()), (900002,'TestOpenTok00002',now());"
CHROME='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'
IPHONE='Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148'
GMAIL='Mozilla/5.0 (Windows NT 5.1; rv:11.0) Gecko Firefox/11.0 (via ggpht.com GoogleImageProxy)'

out=$(req GET /go/o/TestOpenTok00001.gif "$CHROME")
ok "$(echo "$out" | status)" 200 "GET token valido -> 200"
ok "$(echo "$out" | hdr | grep -i '^Content-Type:' | tr 'A-Z' 'a-z')" "content-type: image/gif" "Content-Type image/gif"
ok "$(echo "$out" | hdr | grep -i '^Cache-Control:')" "Cache-Control: no-store, no-cache, must-revalidate" "Cache-Control esatto"
ok "$(echo "$out" | hdr | grep -i '^Pragma:')" "Pragma: no-cache" "Pragma: no-cache"
ok "$(echo "$out" | hdr | grep -ci '^Set-Cookie')" 0 "nessun cookie"
ok "$(echo "$out" | body_md5)" "$GIFMD5" "corpo = GIF 1x1 trasparente (42 byte)"
ok "$(counts 900001)" "1 0" "apertura contata (non automatica)"
req GET /go/o/TestOpenTok00001.gif "$IPHONE" >/dev/null; ok "$(counts 900001)" "2 0" "client reale iPhone: non automatica"
req GET /go/o/TestOpenTok00001.gif "$GMAIL" >/dev/null; ok "$(counts 900001)" "3 1" "Google Image Proxy -> automatica"
req GET /go/o/TestOpenTok00001.gif "Mozilla/5.0" >/dev/null; ok "$(counts 900001)" "4 2" "Apple Mail Privacy Protection (UA 'Mozilla/5.0') -> automatica"
req GET /go/o/TestOpenTok00001.gif "" >/dev/null; ok "$(counts 900001)" "5 3" "UA vuoto -> automatica"
req GET /go/o/TestOpenTok00001.gif "Mozilla/5.0 (compatible; Proofpoint URL Defense)" >/dev/null; ok "$(counts 900001)" "6 4" "scanner (Proofpoint) -> automatica"
out=$(req HEAD /go/o/TestOpenTok00001.gif "$CHROME"); ok "$(echo "$out" | status)" 200 "HEAD -> 200"
ok "$(echo "$out" | body_md5)" "$(printf '' | md5sum | cut -d' ' -f1)" "HEAD senza corpo"; ok "$(counts 900001)" "7 5" "HEAD -> automatica"
out=$(req GET "/go/o/TestOpenTok00001.gif?uid=0123456789abcdef&email=mario%40example.org" "$CHROME")
ok "$(echo "$out" | status)" 200 "parametri di query ignorati -> 200"; ok "$(counts 900001)" "8 5" "con query: contata una volta"
req GET /go/o/Z2xYwvUtSrQpOnMl/TestOpenTok00001.gif "$CHROME" >/dev/null; ok "$(counts 900001)" "9 5" "percorso interno con segmento in piu' (rewrite [PT] per mod_evasive, vedi README)"
# token sconosciuti / malformati: sempre la GIF, nessuna riga
out=$(req GET /go/o/NonEsisteNonEsiste.gif "$CHROME"); ok "$(echo "$out" | status)" 200 "token sconosciuto -> 200"
ok "$(echo "$out" | body_md5)" "$GIFMD5" "token sconosciuto -> GIF"
for u in /go/o/ /go/o/abc.gif /go/o/..%2F..%2Fetc%2Fpasswd /go/o/TestOpenTok00001.png "/go/o/Test'OR'1'='1aaaaaaaaaa.gif"; do
  out=$(req GET "$u" "$CHROME"); ok "$(echo "$out" | status) $(echo "$out" | body_md5)" "200 $GIFMD5" "malformato $u -> GIF"
done
ok "$($M -e "select count(*) from ${T}_open")" 1 "nessuna riga per token sconosciuti/malformati"
out=$(req POST /go/o/TestOpenTok00001.gif "$CHROME"); ok "$(echo "$out" | status) $(echo "$out" | body_md5)" "200 $GIFMD5" "POST -> GIF"; ok "$(counts 900001)" "9 5" "POST non conta"
ok "$(counts 900002)" "0 0" "l'altra campagna non cambia"
ok "$($M -e "select day=curdate() from ${T}_open where messageid=900001")" 1 "contatore per giorno (oggi)"
# nessun dato della richiesta salvato: le sole colonne sono messageid, day, opens, auto_opens
ok "$($M -e "select group_concat(column_name order by ordinal_position) from information_schema.columns where table_schema=database() and table_name='phplist_AggregateClicksPlugin_open'")" "messageid,day,opens,auto_opens" "tabella vera: solo contatori"
ok "$($M -e "select count(*) from ${T}_open where concat_ws('|',messageid,day,opens,auto_opens) regexp '203\\\\.0\\\\.113|Chrome|example|sess='")" 0 "nessun IP/UA/referer/cookie nei dati"
ok "$(ls -A $W | grep -v -e config.php -e config.dbdown.php | wc -l | tr -d ' ')" 0 "nessun file scritto (niente log)"
# DB irraggiungibile: GIF comunque
out=$(req GET /go/o/TestOpenTok00001.gif "$CHROME" $W/config.dbdown.php)
ok "$(echo "$out" | status) $(echo "$out" | body_md5)" "200 $GIFMD5" "DB irraggiungibile -> GIF"
ok "$(echo "$out" | grep -ci 'warning\|notice\|deprecated\|fatal')" 0 "nessun warning PHP"
# concorrenza: 60 richieste in parallelo -> esattamente +60
export -f req; export EP CGI W O
seq 60 | xargs -P 20 -I{} bash -c "O=\$(mktemp -d /tmp/actestopenout.XXXXXX); req GET /go/o/TestOpenTok00002.gif '$CHROME' >/dev/null; rm -rf \$O"
ok "$(counts 900002)" "60 0" "60 richieste in parallelo: 60 aperture, nessuna persa"
# trigger sulle tabelle vere (in una transazione annullata)
for t in campaign open; do
  err=$($M -e "start transaction; delete from phplist_AggregateClicksPlugin_$t limit 1; rollback;" 2>&1)
  rows=$($M -e "select count(*) from phplist_AggregateClicksPlugin_$t")
  case "$err" in *"non si cancellano mai"*|*"never deleted"*) ok 1 1 "trigger _nodelete attivo su _$t";;
    *) if [ "$rows" = 0 ]; then ok "$($M -e "select count(*) from information_schema.triggers where trigger_schema=database() and trigger_name='phplist_AggregateClicksPlugin_${t}_nodelete'")" 1 "trigger _nodelete presente su _$t (tabella vuota)"; else ok "$err" "errore del trigger" "trigger _nodelete attivo su _$t"; fi;;
  esac
done
$M -e "drop table ${T}_campaign, ${T}_open"
rm -rf $W $O
echo; echo "$V open.php: $pass ok, $fail falliti"
