#!/usr/bin/env bash
#
# Testet den internen Bereich /intern/ gegen PHPs eingebauten Server:
# Zugang, Sitzung, CSRF, Liste und Filter, Status, Notizen, Export,
# Erfassen, Spam übernehmen, Konten, Löschen.
#
#   ./scripts/test-intern.sh
#
set -euo pipefail

PORT="${PORT:-8299}"
TMP="$(mktemp -d)"
ROOT="$TMP/webroot"
DATA="$TMP/birkenhain-data"
JAR="$TMP/jar"
FAILED=0
BASE="http://127.0.0.1:$PORT"

cleanup() {
  kill "${SRV:-}" 2>/dev/null || true
  rm -rf "$TMP"
}
trap cleanup EXIT

mkdir -p "$ROOT" "$DATA"
cp -r public/api public/intern "$ROOT/"

cat > "$DATA/config.php" <<'PHP'
<?php
return [
    'mail_transport' => 'log',
    'spam_dns' => false,
    'list_password_hash' => password_hash('test-passwort', PASSWORD_DEFAULT),
];
PHP

BIRKENHAIN_DATA_DIR="$DATA" php -S "127.0.0.1:$PORT" -t "$ROOT" >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 40); do
  curl -s --noproxy '*' -o /dev/null "$BASE/intern/" && break
  sleep 0.2
done

# Mit Cookie-Dose: c = mit Sitzung, n = ohne.
c() { curl -s --noproxy '*' -b "$JAR" -c "$JAR" "$@"; }
n() { curl -s --noproxy '*' "$@"; }
status_of() { c -o /dev/null -w '%{http_code}' "$@"; }
csrf() { c "$BASE/intern/" | grep -o 'name="csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//'; }
db() { php -r "\$d=new PDO('sqlite:$DATA/anmeldungen.sqlite');echo \$d->query(\"$1\")->fetchColumn();" 2>/dev/null || echo ''; }
anmelden() {
  curl -s --noproxy '*' -H 'Accept: application/json' "$@" "$BASE/api/anmeldung.php" >/dev/null
}

check() {
  if [ "$2" = "$3" ]; then
    printf '  ok    %s\n' "$1"
  else
    printf '  FAIL  %s\n        erwartet: %s\n        erhalten: %s\n' "$1" "$3" "$2"
    FAILED=$((FAILED + 1))
  fi
}

echo "Interner Bereich"

# --- Daten über das echte Formular -------------------------------------

anmelden -d firstName=Anna -d lastName=Muster -d email=anna@example.test -d consent=on \
  -d rooms=3.5 -d area=80 -d moveIn=2030 -d parking=mit -d 'extras[]=garten' -d locale=de
anmelden -d firstName=Beat -d lastName=Keller -d email=beat@example.test -d consent=on \
  -d rooms=4.5 --data-urlencode 'phone=+41 79 111 22 33' -d 'message==HYPERLINK("x")' -d locale=en
anmelden -d firstName=Carla -d lastName=Brunner -d email=carla@example.test -d consent=on -d locale=de
anmelden -d 'firstName=Spam https://x.example' -d lastName=Bot -d email=spam@example.test -d consent=on

check "drei Anmeldungen, eine aussortiert" "$(db 'SELECT COUNT(*) FROM signups')/$(db 'SELECT COUNT(*) FROM spam')" "3/1"
check "Verlauf beginnt mit dem Eingang" "$(db "SELECT COUNT(*) FROM bi_protokoll WHERE aktion='Anmeldung eingegangen'")" "3"
check "Benachrichtigung verlinkt die Anmeldung" \
  "$(grep -c 'Öffnen: .*/intern/?id=' "$DATA/mail.log" || true)" "3"

# --- Zugang -------------------------------------------------------------

check "ohne Sitzung nur das Anmeldeformular" "$(n "$BASE/intern/" | grep -c 'anna@example.test' || true)" "0"
check "Anmeldeformular da" "$(n "$BASE/intern/" | grep -c 'name="passwort"')" "1"
check "nicht für Suchmaschinen" \
  "$(n -D- -o /dev/null "$BASE/intern/" | grep -ci 'x-robots-tag: noindex')" "1"
check "nicht zwischenspeichern" \
  "$(n -D- -o /dev/null "$BASE/intern/" | grep -ci 'cache-control: no-store')" "1"
check "Export ohne Sitzung gibt nichts her" "$(n "$BASE/intern/?seite=csv" | grep -c 'anna@example.test' || true)" "0"
check "Detail ohne Sitzung gibt nichts her" "$(n "$BASE/intern/?id=1" | grep -c 'anna@example.test' || true)" "0"

check "falsches Passwort: 403" \
  "$(n -o /dev/null -w '%{http_code}' -d aktion=anmelden -d passwort=daneben "$BASE/intern/")" "403"
check "unbekannte E-Mail: 403" \
  "$(n -o /dev/null -w '%{http_code}' -d aktion=anmelden -d email=x@example.test -d passwort=test-passwort "$BASE/intern/")" "403"
check "Hauptzugang leitet weiter, wohin man wollte" \
  "$(c -o /dev/null -w '%{http_code} %{redirect_url}' -d aktion=anmelden -d passwort=test-passwort -d 'weiter=status=neu' "$BASE/intern/")" \
  "303 $BASE/intern/?status=neu"
# Am Set-Cookie-Header, nicht an der Cookie-Dose: neuere curl-Versionen
# schreiben den Pfad dort ohne Schrägstrich am Ende.
check "Cookie nur für /intern/, HttpOnly, SameSite" \
  "$(n -D- -o /dev/null -d aktion=anmelden -d passwort=test-passwort "$BASE/intern/" \
    | grep -i '^set-cookie: bh_intern=' | grep -ci 'path=/intern/; httponly; samesite=lax')" "1"
check "fremde Weiterleitung wird verworfen" \
  "$(curl -s --noproxy '*' -o /dev/null -w '%{redirect_url}' -d aktion=anmelden -d passwort=test-passwort -d 'weiter=//evil.example' "$BASE/intern/")" \
  "$BASE/intern/"

# --- Liste --------------------------------------------------------------

check "Liste zeigt die Anmeldungen" "$(c "$BASE/intern/" | grep -c 'mailto:anna@example.test')" "1"
check "Kennzahl: drei neue" "$(c "$BASE/intern/" | grep -A1 'href="?status=neu"' | grep -c '>3<')" "1"
check "Suche nach Name" "$(c "$BASE/intern/?q=keller" | grep -c 'mailto:')" "1"
check "Suche nach Telefon ohne Leerzeichen" "$(c "$BASE/intern/?q=791112233" | grep -c 'mailto:beat@')" "1"
check "Filter Zimmer" "$(c "$BASE/intern/?zimmer=3.5" | grep -c 'mailto:')" "1"
check "Filter Zimmer noch offen" "$(c "$BASE/intern/?zimmer=offen" | grep -c 'mailto:carla@')" "1"
check "Filter Wunsch" "$(c "$BASE/intern/?wunsch=garten" | grep -c 'mailto:anna@')" "1"
check "unsinniger Filter zeigt alles" "$(c "$BASE/intern/?status=%3Cscript%3E" | grep -c 'mailto:')" "3"
check "Eingaben werden maskiert" "$(c "$BASE/intern/?q=%3Cb%3Ex" | grep -c '<b>x' || true)" "0"
check "Seiten antworten" \
  "$(for s in auswertung aussortiert konten protokoll erfassen; do printf '%s ' "$(status_of "$BASE/intern/?seite=$s")"; done)" \
  "200 200 200 200 200 "
check "unbekannte Anmeldung: 404" "$(status_of "$BASE/intern/?id=999")" "404"

ANNA="$(db "SELECT rowid FROM signups WHERE payload LIKE '%anna@%'")"
BEAT="$(db "SELECT rowid FROM signups WHERE payload LIKE '%beat@%'")"
CARLA="$(db "SELECT rowid FROM signups WHERE payload LIKE '%carla@%'")"
check "Detail zeigt die Anmeldung" "$(c "$BASE/intern/?id=$ANNA" | grep -c 'mit Ladestation')" "1"

# --- Ändern -------------------------------------------------------------

T="$(csrf)"
check "POST ohne Token wird abgewiesen" \
  "$(status_of -d aktion=status -d id="$ANNA" -d status=kontaktiert "$BASE/intern/")" "400"
check "POST mit fremdem Origin wird abgewiesen" \
  "$(status_of -H 'Origin: https://evil.example' -d csrf="$T" -d aktion=status -d id="$ANNA" -d status=kontaktiert "$BASE/intern/")" "400"
check "und ändert nichts" "$(db 'SELECT COUNT(*) FROM bi_status')" "0"

check "Status setzen" \
  "$(c -o /dev/null -w '%{http_code}' -d csrf="$T" -d aktion=status -d id="$ANNA" -d status=kontaktiert "$BASE/intern/")" "303"
check "Status steht" "$(db "SELECT status FROM bi_status")" "kontaktiert"
check "Rückmeldung nach dem Weiterleiten" "$(c "$BASE/intern/?id=$ANNA" | grep -c 'Status gespeichert')" "1"
check "Rückmeldung nur einmal" "$(c "$BASE/intern/?id=$ANNA" | grep -c 'Status gespeichert' || true)" "0"
check "Status im Verlauf" "$(c "$BASE/intern/?id=$ANNA" | grep -c 'Neu → Kontaktiert')" "1"
check "ungültiger Status ändert nichts" \
  "$(c -o /dev/null -d csrf="$T" -d aktion=status -d id="$ANNA" -d status=quatsch "$BASE/intern/"; db 'SELECT status FROM bi_status')" "kontaktiert"

c -o /dev/null -d csrf="$T" -d aktion=notiz -d id="$ANNA" --data-urlencode 'text=Angerufen, <i>meldet sich</i>' "$BASE/intern/"
check "Notiz gespeichert" "$(db 'SELECT COUNT(*) FROM bi_notizen')" "1"
check "Notiz maskiert" "$(c "$BASE/intern/?id=$ANNA" | grep -c '&lt;i&gt;meldet sich')" "1"
NOTIZ="$(db 'SELECT id FROM bi_notizen')"
c -o /dev/null -d csrf="$T" -d aktion=notiz_loeschen -d id="$BEAT" -d notiz="$NOTIZ" "$BASE/intern/"
check "Notiz nur bei ihrer Anmeldung löschbar" "$(db 'SELECT COUNT(*) FROM bi_notizen')" "1"

c -o /dev/null -d csrf="$T" -d aktion=mehrere_status -d status=vorgemerkt -d "ids[]=$BEAT" -d "ids[]=$CARLA" "$BASE/intern/"
check "Mehrere auf einmal" "$(db "SELECT COUNT(*) FROM bi_status WHERE status='vorgemerkt'")" "2"
check "Filter Status" "$(c "$BASE/intern/?status=vorgemerkt" | grep -c 'mailto:')" "2"
check "Adressen der Auswahl" \
  "$(c -d csrf="$T" -d aktion=mehrere_adressen -d "ids[]=$BEAT" -d "ids[]=$ANNA" "$BASE/intern/" | grep -c 'anna@example.test; beat@example.test\|beat@example.test; anna@example.test')" "1"

# --- Export -------------------------------------------------------------

CSV="$(c "$BASE/intern/?seite=csv")"
check "CSV mit Kopfzeile" "$(printf '%s' "$CSV" | head -1 | tr -d '\357\273\277\r"' | cut -d';' -f1-5)" "Nr.;Eingang;Vorname;Name;E-Mail"
check "CSV mit allen" "$(printf '%s' "$CSV" | tail -n +2 | grep -c '@example.test')" "3"
check "CSV entschärft Formeln" "$(printf '%s' "$CSV" | grep -c "'=HYPERLINK")" "1"
check "CSV lässt Telefonnummern" "$(printf '%s' "$CSV" | grep -c ';"+41 79 111 22 33";')" "1"
check "CSV mit Filter" "$(c "$BASE/intern/?seite=csv&status=vorgemerkt" | tail -n +2 | grep -c '@example.test')" "2"

# --- Erfassen -----------------------------------------------------------

check "Erfassen ohne Einverständnis: 422" \
  "$(status_of -d csrf="$T" -d aktion=erfassen -d firstName=Dora -d lastName=Frei -d email=dora@example.test "$BASE/intern/")" "422"
check "Erfassen legt an" \
  "$(c -o /dev/null -w '%{http_code}' -d csrf="$T" -d aktion=erfassen -d firstName=Dora -d lastName=Frei -d email=dora@example.test -d consent=1 -d rooms=2.5 "$BASE/intern/")" "303"
check "von Hand markiert" "$(db "SELECT COUNT(*) FROM signups WHERE payload LIKE '%manuell%'")" "1"
check "Liste der Datei nachgeführt" "$(grep -c 'dora@example.test' "$DATA/anmeldungen.csv")" "1"

# --- Aussortierte -------------------------------------------------------

SPAM="$(db 'SELECT id FROM spam')"
check "Aussortierte sichtbar mit Grund" "$(c "$BASE/intern/?seite=aussortiert" | grep -c 'Link im Feld Vorname')" "1"
c -o /dev/null -d csrf="$T" -d aktion=spam_uebernehmen -d spam="$SPAM" "$BASE/intern/"
check "übernommen: aus spam raus" "$(db 'SELECT COUNT(*) FROM spam')" "0"
check "übernommen: in der Liste" "$(db "SELECT COUNT(*) FROM signups WHERE payload LIKE '%spam@example.test%'")" "1"

# --- Konten -------------------------------------------------------------

NEU="$(c -d csrf="$T" -d aktion=konto_anlegen -d name='Bea Test' -d email=Bea@Example.test "$BASE/intern/?seite=konten")"
PW="$(printf '%s' "$NEU" | grep -o '<code>[^<]*</code>' | head -1 | sed 's/<[^>]*>//g')"
check "Konto angelegt, Passwort einmal gezeigt" "$([ ${#PW} -eq 19 ] && echo ja || echo nein)" "ja"
check "nur der Hash gespeichert" "$(db "SELECT COUNT(*) FROM bi_benutzer WHERE hash LIKE '\$2y\$%'")" "1"
check "doppelte Adresse abgewiesen" \
  "$(status_of -d csrf="$T" -d aktion=konto_anlegen -d name=X -d email=bea@example.test "$BASE/intern/?seite=konten")" "422"

JAR2="$TMP/jar2"
check "persönliches Konto meldet sich an" \
  "$(curl -s --noproxy '*' -c "$JAR2" -o /dev/null -w '%{http_code}' -d aktion=anmelden -d email=bea@example.test --data-urlencode "passwort=$PW" "$BASE/intern/")" "303"
check "und sieht die Liste" "$(curl -s --noproxy '*' -b "$JAR2" "$BASE/intern/" | grep -c 'Bea Test')" "1"

BEA="$(db 'SELECT id FROM bi_benutzer')"
c -o /dev/null -d csrf="$T" -d aktion=konto_loeschen -d konto="$BEA" "$BASE/intern/?seite=konten"
check "gelöschtes Konto: Sitzung sofort zu" "$(curl -s --noproxy '*' -b "$JAR2" "$BASE/intern/" | grep -c 'name="passwort"')" "1"

# --- Löschen ------------------------------------------------------------

check "Löschen ohne Häkchen löscht nicht" \
  "$(c -o /dev/null -d csrf="$T" -d aktion=loeschen -d id="$ANNA" "$BASE/intern/"; db "SELECT COUNT(*) FROM signups WHERE rowid=$ANNA")" "1"
c -o /dev/null -d csrf="$T" -d aktion=loeschen -d id="$ANNA" -d bestaetigt=1 "$BASE/intern/"
check "gelöscht" "$(db "SELECT COUNT(*) FROM signups WHERE rowid=$ANNA")" "0"
check "samt Status und Notizen" "$(db "SELECT (SELECT COUNT(*) FROM bi_notizen)+(SELECT COUNT(*) FROM bi_status WHERE status='kontaktiert')")" "0"
check "Protokoll ohne Spur der Person" "$(db "SELECT COUNT(*) FROM bi_protokoll WHERE detail LIKE '%Anna%' OR detail LIKE '%anna@%'")" "0"
check "Löschung protokolliert" "$(db "SELECT COUNT(*) FROM bi_protokoll WHERE aktion='Anmeldung gelöscht'")" "1"
check "Liste der Datei nachgeführt" "$(grep -c 'anna@example.test' "$DATA/anmeldungen.csv" || true)" "0"

# --- Abmelden -----------------------------------------------------------

c -o /dev/null -d csrf="$T" -d aktion=abmelden "$BASE/intern/"
check "nach dem Abmelden wieder das Formular" "$(c "$BASE/intern/" | grep -c 'name="passwort"')" "1"

# --- Sperre -------------------------------------------------------------

for _ in $(seq 1 10); do n -o /dev/null -d aktion=anmelden -d passwort=falsch "$BASE/intern/"; done
check "nach zehn Fehlversuchen gesperrt" \
  "$(n -o /dev/null -w '%{http_code}' -d aktion=anmelden -d passwort=test-passwort "$BASE/intern/")" "429"

if grep -qiE 'PHP (Fatal|Warning|Notice|Deprecated)|\[birkenhain\] Intern' "$TMP/server.log"; then
  echo "  FAIL  PHP meldet:"
  grep -iE 'PHP (Fatal|Warning|Notice|Deprecated)|\[birkenhain\] Intern' "$TMP/server.log" | head -5
  FAILED=$((FAILED + 1))
else
  echo "  ok    keine PHP-Warnungen"
fi

echo
if [ "$FAILED" -gt 0 ]; then
  echo "$FAILED Test(s) fehlgeschlagen"
  exit 1
fi
echo "Alle Tests bestanden"
