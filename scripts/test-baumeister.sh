#!/usr/bin/env bash
#
# Testet die Baumeister-Seite /baumeister/ und ihren Teil im internen
# Bereich gegen PHPs eingebauten Server: Import, Aufruf über den QR-Code,
# Begrüssung und Antwort (Mitrechnen), Meldung mit und ohne Code,
# Zuordnen, Status, Notiz, Export.
#
#   ./scripts/test-baumeister.sh
#
set -euo pipefail

PORT="${PORT:-8298}"
TMP="$(mktemp -d)"
ROOT="$TMP/webroot"
DATA="$TMP/birkenhain-data"
JAR="$TMP/jar"
FAILED=0
BASE="http://127.0.0.1:$PORT"
UA='Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Safari/604.1'

cleanup() {
  kill "${SRV:-}" 2>/dev/null || true
  rm -rf "$TMP"
}
trap cleanup EXIT

mkdir -p "$ROOT" "$DATA"
cp -r public/api public/intern public/baumeister "$ROOT/"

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
  curl -s --noproxy '*' -o /dev/null "$BASE/baumeister/" && break
  sleep 0.2
done

c() { curl -s --noproxy '*' -A "$UA" -b "$JAR" -c "$JAR" "$@"; }
n() { curl -s --noproxy '*' -A "$UA" "$@"; }
# Ein Telefon, das den QR-Code scannt: eigenes Cookie-Glas.
QJ="$TMP/qr"
q() { curl -s --noproxy '*' -A "$UA" -b "$QJ" -c "$QJ" "$@"; }
API="$BASE/api/baumeister.php"
status_of() { c -o /dev/null -w '%{http_code}' "$@"; }
csrf() { c "$BASE/intern/" | grep -o 'name="csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//'; }
db() { php -r "\$d=new PDO('sqlite:$DATA/anmeldungen.sqlite');echo \$d->query(\"$1\")->fetchColumn();" 2>/dev/null || echo ''; }

check() {
  if [ "$2" = "$3" ]; then
    printf '  ok    %s\n' "$1"
  else
    printf '  FAIL  %s\n        erwartet: %s\n        erhalten: %s\n' "$1" "$3" "$2"
    FAILED=$((FAILED + 1))
  fi
}

echo "Baumeister"

# --- Öffentliche Seite ohne Liste --------------------------------------

check "Seite antwortet ohne Code" "$(n -o /dev/null -w '%{http_code}' "$BASE/baumeister/")" "200"
check "nicht für Suchmaschinen" \
  "$(n -D- -o /dev/null "$BASE/baumeister/" | grep -ci 'x-robots-tag: noindex')" "1"
check "ohne QR-Code kein Feld für einen Code" "$(n "$BASE/baumeister/" | grep -c 'name="code"' || true)" "0"

# --- Import -------------------------------------------------------------

c -o /dev/null -d aktion=anmelden -d passwort=test-passwort "$BASE/intern/"
T="$(csrf)"
check "Seite Baumeister im Bereich" "$(status_of "$BASE/intern/?seite=baumeister")" "200"
check "Import-Seite" "$(status_of "$BASE/intern/?seite=baumeister-import")" "200"

CSV=$'code;firma;zusatz;strasse;plz;ort;kategorie;telefon;web;brief_am\nKC4ATM;Muster Bau AG;;Hauptstrasse 1;5000;Aarau;A;056 000 00 00;muster.example;17.12.2026\nHX7QRP;Beispiel Hochbau AG;Niederlassung Zürich;Seestrasse 9;8000;Zürich;t;;;2026-12-17\n00000;Kaputt AG;;;;;;;;'
check "Import" \
  "$(c -o /dev/null -w '%{http_code}' -d csrf="$T" -d aktion=baumeister_import --data-urlencode "daten=$CSV" "$BASE/intern/")" "303"
check "zwei Firmen angelegt, eine übersprungen" "$(db 'SELECT COUNT(*) FROM bi_bm_firmen')" "2"
check "Rückmeldung nennt die übersprungene Zeile" "$(c "$BASE/intern/?seite=baumeister" | grep -c 'Zeile 4')" "1"
check "Kategorie T (Tiefbau), klein geschrieben" "$(db "SELECT kategorie FROM bi_bm_firmen WHERE code='HX7QRP'")" "T"
check "Datum als ISO" "$(db "SELECT brief_am FROM bi_bm_firmen WHERE code='KC4ATM'")" "2026-12-17"
check "Import ohne Kopfzeile code/firma: 422" \
  "$(status_of -d csrf="$T" -d aktion=baumeister_import --data-urlencode $'daten=a;b\n1;2' "$BASE/intern/")" "422"

# --- Aufruf über den QR-Code -------------------------------------------

check "QR-Code: weiter auf die Website" "$(q -o /dev/null -w '%{http_code} %{redirect_url}' "$BASE/baumeister/?c=KC4ATM")" "303 $BASE/?willkommen=1"
check "Cookie trägt den Code" "$(awk '$6=="bh_baumeister"{print $7}' "$QJ")" "KC4ATM"
check "Code mit Leerzeichen und klein" "$(n -o /dev/null -w '%{http_code}' "$BASE/baumeister/?c=kc4%20atm")" "303"
check "zwei Aufrufe gezählt" "$(db "SELECT aufrufe FROM bi_bm_firmen WHERE code='KC4ATM'")" "2"
check "keine Mail beim Scan" "$(cat "$DATA/mail.log" 2>/dev/null | grep -c 'QR-Code geöffnet' || true)" "0"
check "erster Scan im Verlauf" "$(db "SELECT COUNT(*) FROM bi_protokoll WHERE aktion='QR-Code erstmals geöffnet'")" "1"
curl -s --noproxy '*' -A 'WhatsApp/2.23' -o /dev/null "$BASE/baumeister/?c=KC4ATM"
curl -s --noproxy '*' -o /dev/null "$BASE/baumeister/?c=KC4ATM"
check "Vorschau-Abrufer zählen nicht" "$(db "SELECT aufrufe FROM bi_bm_firmen WHERE code='KC4ATM'")" "2"
check "unbekannter Code: Seite ohne Firma" "$(n "$BASE/baumeister/?c=QQQQQQ" | grep -c '<strong>' || true)" "0"
check "Formular nennt die Firma aus dem Cookie" "$(q "$BASE/baumeister/" | grep -c 'Schreiben an <strong>Muster Bau AG</strong> vom 17. Dezember 2026')" "1"
check "Code versteckt im Formular" "$(q "$BASE/baumeister/" | grep -c 'type="hidden" name="code" value="KC4ATM"')" "1"
check "Formular zählt nicht als Aufruf" "$(db "SELECT aufrufe FROM bi_bm_firmen WHERE code='KC4ATM'")" "2"
check "Eingaben werden maskiert" "$(n "$BASE/baumeister/?c=%3Cscript%3E" | grep -c '<script>' || true)" "0"

# --- Begrüssung auf birkenhain.ch: Mitrechnen? ---------------------------

J='Content-Type: application/json'
check "Begrüssung ohne Cookie: 404" "$(n -o /dev/null -w '%{http_code}' "$API")" "404"
check "Begrüssung nennt die Firma" "$(q "$API")" '{"ok":true,"firma":"Muster Bau AG","antwort":""}'
check "Antwort von fremder Seite: 403" \
  "$(q -o /dev/null -w '%{http_code}' -H 'Origin: https://fremd.example' -H "$J" -d '{"antwort":"ja"}' "$API")" "403"
check "ungültige Antwort: 422" \
  "$(q -o /dev/null -w '%{http_code}' -H "Origin: $BASE" -H "$J" -d '{"antwort":"vielleicht"}' "$API")" "422"
check "Antwort Ja" "$(q -H "Origin: $BASE" -H "$J" -d '{"antwort":"ja"}' "$API")" '{"ok":true,"antwort":"ja"}'
check "Ja steht, Status Interesse" "$(db "SELECT mitrechnen || '/' || status FROM bi_bm_firmen WHERE code='KC4ATM'")" "ja/interesse"
check "geändert auf Nein (Formular)" "$(q -o /dev/null -w '%{http_code}' -H "Origin: $BASE" -d antwort=nein "$API")" "200"
check "Nein steht, Status Abgesagt" "$(db "SELECT mitrechnen || '/' || status FROM bi_bm_firmen WHERE code='KC4ATM'")" "nein/abgesagt"
q -o /dev/null -H "Origin: $BASE" -H "$J" -d '{"antwort":"ja"}' "$API"
check "wieder Ja: Interesse" "$(db "SELECT mitrechnen || '/' || status FROM bi_bm_firmen WHERE code='KC4ATM'")" "ja/interesse"
q -o /dev/null -H "Origin: $BASE" -H "$J" -d '{"antwort":"ja"}' "$API"
check "jede Änderung im Verlauf, Wiederholung nicht" "$(db "SELECT COUNT(*) FROM bi_protokoll WHERE aktion LIKE 'Mitrechnen:%'")" "3"
check "Begrüssung kennt die Antwort" "$(q "$API" | grep -c '"antwort":"ja"')" "1"
check "Antwort ohne Cookie: 404" "$(n -o /dev/null -w '%{http_code}' -H "Origin: $BASE" -d antwort=ja "$API")" "404"

# --- Interessensmeldung -------------------------------------------------

check "Pflichtfelder fehlen: 422" \
  "$(n -o /dev/null -w '%{http_code}' -d firma=X -d email=kaputt "$BASE/baumeister/")" "422"
check "und nichts abgelegt" "$(db 'SELECT COUNT(*) FROM bi_bm_meldungen')" "0"
check "Meldung mit Code" \
  "$(n -o /dev/null -w '%{http_code} %{redirect_url}' -d code=KC4ATM -d 'firma=Muster Bau AG' -d 'ansprechperson=Petra Muster' \
    -d funktion=Kalkulation -d email=petra@muster.example --data-urlencode 'telefon=+41 56 000 00 01' -d 'bemerkung=1. Etappe' "$BASE/baumeister/")" \
  "303 $BASE/baumeister/?c=KC4ATM&gesendet=1"
check "zugeordnet" "$(db "SELECT firma_id FROM bi_bm_meldungen WHERE email='petra@muster.example'")" "$(db "SELECT id FROM bi_bm_firmen WHERE code='KC4ATM'")"
check "Status springt auf Interesse" "$(db "SELECT status FROM bi_bm_firmen WHERE code='KC4ATM'")" "interesse"
VORHER="$(db "SELECT aufrufe FROM bi_bm_firmen WHERE code='KC4ATM'")"
n -o /dev/null "$BASE/baumeister/?c=KC4ATM&gesendet=1"
check "Dankesseite zählt nicht als Aufruf" "$(db "SELECT aufrufe FROM bi_bm_firmen WHERE code='KC4ATM'")" "$VORHER"
check "Dankesseite" "$(n "$BASE/baumeister/?c=KC4ATM&gesendet=1" | grep -c 'Danke für Ihre Meldung')" "1"
check "keine Mail bei der Meldung" "$(cat "$DATA/mail.log" 2>/dev/null | grep -c 'Baumeister' || true)" "0"
check "unbekannter Code: angenommen, ohne Zuordnung" \
  "$(n -o /dev/null -w '%{http_code}' -d code=QQQQQQ -d firma=X -d ansprechperson=Y -d email=y@x.example "$BASE/baumeister/"; db 'SELECT COUNT(*) FROM bi_bm_meldungen WHERE firma_id IS NULL')" "3031"
check "Meldung ohne Code" \
  "$(n -o /dev/null -w '%{http_code}' -d 'firma=Beispiel Hochbau' -d 'ansprechperson=Hans Beispiel' -d email=hans@beispiel.example "$BASE/baumeister/")" "303"
check "ohne Zuordnung abgelegt" "$(db 'SELECT COUNT(*) FROM bi_bm_meldungen WHERE firma_id IS NULL')" "2"
check "Honigtopf: still verworfen" \
  "$(n -o /dev/null -w '%{http_code}' -d website=x -d firma=Bot -d ansprechperson=Bot -d email=bot@x.example "$BASE/baumeister/"; db 'SELECT COUNT(*) FROM bi_bm_meldungen')" "3033"

# --- Interner Bereich -----------------------------------------------------

check "Liste: geöffnet" "$(c "$BASE/intern/?seite=baumeister&merkmal=geoeffnet" | grep -c 'tr data-href')" "1"
check "Liste: nicht geöffnet" "$(c "$BASE/intern/?seite=baumeister&merkmal=nicht_geoeffnet" | grep -c 'Beispiel Hochbau AG</a>')" "1"
check "Liste: Mitrechnen Ja" "$(c "$BASE/intern/?seite=baumeister&merkmal=mitrechnen_ja" | grep -c 'tr data-href')" "1"
check "Liste zeigt die Antwort" "$(c "$BASE/intern/?seite=baumeister" | grep -c 'mitrechnen mitrechnen--ja')" "1"
check "Detail zeigt die Antwort" "$(c "$BASE/intern/?baumeister=$(db "SELECT id FROM bi_bm_firmen WHERE code='KC4ATM'")" | grep -c 'mitrechnen mitrechnen--ja')" "1"
check "Liste zeigt die Ansprechperson" "$(c "$BASE/intern/?seite=baumeister" | grep -c 'Petra Muster')" "1"
check "Meldung ohne Code steht unten" "$(c "$BASE/intern/?seite=baumeister" | grep -c 'mailto:hans@beispiel.example')" "1"

HX="$(db "SELECT id FROM bi_bm_firmen WHERE code='HX7QRP'")"
M="$(db "SELECT id FROM bi_bm_meldungen WHERE firma_id IS NULL AND email='hans@beispiel.example'")"
T="$(csrf)"
check "zuordnen" "$(status_of -d csrf="$T" -d aktion=baumeister_zuordnen -d meldung="$M" -d firma="$HX" "$BASE/intern/")" "303"
check "zugeordnet, Status Interesse" "$(db "SELECT firma_id FROM bi_bm_meldungen WHERE id=$M")/$(db "SELECT status FROM bi_bm_firmen WHERE id=$HX")" "$HX/interesse"
check "Detail" "$(c "$BASE/intern/?baumeister=$HX" | grep -c 'Hans Beispiel')" "1"
check "Status setzen" "$(status_of -d csrf="$T" -d aktion=baumeister_status -d baumeister="$HX" -d status=offerte "$BASE/intern/")" "303"
check "Status steht" "$(db "SELECT status FROM bi_bm_firmen WHERE id=$HX")" "offerte"
check "Notiz" "$(status_of -d csrf="$T" -d aktion=baumeister_notiz -d baumeister="$HX" -d 'text=Telefoniert' "$BASE/intern/")" "303"
check "Verlauf zeigt Notiz und Status" "$(c "$BASE/intern/?baumeister=$HX" | grep -cE 'Telefoniert|Interesse gemeldet → Offerte erhalten')" "2"
check "Status ohne Token: 400" "$(status_of -d aktion=baumeister_status -d baumeister="$HX" -d status=abgesagt "$BASE/intern/")" "400"
check "CSV" "$(c "$BASE/intern/?seite=baumeister-csv" | grep -c 'petra@muster.example')" "1"
check "CSV mit Antwort" "$(c "$BASE/intern/?seite=baumeister-csv" | grep 'KC4ATM' | grep -c ';Ja;')" "1"
check "unbekannte Firma: 404" "$(status_of "$BASE/intern/?baumeister=999")" "404"
check "ohne Sitzung nichts" "$(n "$BASE/intern/?seite=baumeister" | grep -c 'Petra' || true)" "0"

# Import erneut: Stammdaten nachgeführt, Status bleibt.
CSV2=$'code,firma,ort\nHX7QRP,Beispiel Hochbau AG neu,Zürich'
c -o /dev/null -d csrf="$T" -d aktion=baumeister_import --data-urlencode "daten=$CSV2" "$BASE/intern/"
check "erneuter Import führt nach, Status bleibt" "$(db "SELECT firma || '/' || status FROM bi_bm_firmen WHERE id=$HX")" "Beispiel Hochbau AG neu/offerte"

if grep -qiE 'PHP (Fatal|Warning|Notice|Deprecated)|\[birkenhain\] (Intern|Baumeister)' "$TMP/server.log"; then
  echo "  FAIL  PHP meldet:"
  grep -iE 'PHP (Fatal|Warning|Notice|Deprecated)|\[birkenhain\] (Intern|Baumeister)' "$TMP/server.log" | head -5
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
