# Deployment

Klassisches PHP-Hosting (Hostpoint, Infomaniak, cyon o. ä.). Der Astro-Build
liefert statisches HTML, das Anmeldeformular läuft über zwei PHP-Dateien.
Kein Cloudflare, kein Node auf dem Server, kein Composer.

## Stand

| Schritt | Status |
| --- | --- |
| Endpoint auf PHP portiert, 19 Tests grün | erledigt |
| Hosting-Paket mit PHP 8.1+ und PDO/SQLite | offen |
| `birkenhain-data/` mit `config.php` anlegen | offen |
| Domain aufschalten | offen |
| Inhalte | offen, siehe `HANDOFF-TODO.md` |

Die Site ist bis zur Freigabe für Suchmaschinen gesperrt:
`features.indexable` in `src/lib/flags.ts` ist `false`, dadurch liefert
`robots.txt` ein `Disallow: /` und jede Seite ein `noindex`. Das ist der
Schalter für den Launch — nicht vor den echten Inhalten umlegen.

## 0. CI

`.github/workflows/ci.yml` läuft bei jedem Push auf `main` und bei jedem
Pull Request: `astro check`, PHP-Syntax, die Endpoint-Tests, die
Projektfakten und der Build. Das Ergebnis liegt als `dist`-Artefakt am Lauf.

Ein zweiter Job holt die Schriften. Dort trägt nur der Download-Schritt
`continue-on-error` — Google Fonts ist ein externer Dienst und soll den PR
nicht blockieren. Die Prüfung danach trägt es bewusst nicht: sie vergleicht
die Checksummen und macht den Lauf rot, wenn mehrere woff2-Dateien
byte-identisch sind.

Solange kein `package-lock.json` im Repo liegt, läuft `npm install` statt
`npm ci` und das npm-Caching in `setup-node` ist deaktiviert. Nach dem ersten
lokalen `npm install` das Lockfile committen; beide Stellen sind im `ci.yml`
kommentiert.

## 1. Anforderungen ans Hosting

- PHP 8.1 oder neuer
- `pdo_sqlite` (auf Schweizer Shared Hosting Standard)
- Mailversand über den Hoster (`mail()`)
- Apache mit `.htaccess`, oder nginx — dann die fertigen Direktiven aus
  [`PLESK-NGINX.md`](PLESK-NGINX.md) einsetzen. Auf birkenhain.ch ist
  nginx davor, `.htaccess` wird dort ignoriert (nachgemessen)
- Schreibrechte auf ein Verzeichnis **über** dem Webroot

Kein Node, kein Composer, keine Datenbank-Instanz.

## 2. Lokal bauen

```bash
npm install
npm run fonts        # Readex Pro nach public/fonts/
npm run check        # Astro: Typen und Templates
npm run check:php    # PHP-Syntax
npm run test:endpoint # 19 Fälle gegen PHPs eingebauten Server
npm run check:data   # listet die offenen Werte
npm run build        # nach dist/
```

`dist/` enthält danach alles: HTML, Assets, `.htaccess`, `404.html`,
`robots.txt`, `sitemap.xml` und `api/`.

## 3. Datenverzeichnis

**Eine Ebene über dem Webroot** — dort kommt kein Browser hin:

```
/home/<user>/
├── birkenhain-data/          <- hierhin
│   ├── config.php            (optional, siehe unten)
│   ├── opt-in-secret         (erzeugt der Endpoint selbst, 0600)
│   ├── anmeldungen.sqlite    (wird beim ersten Request angelegt)
│   ├── anmeldungen.csv       (Liste, wird bei der ersten Bestätigung angelegt)
│   └── mail.log              (nur bei mail_transport = log)
└── www/                      <- Webroot, hier landet dist/
```

**Das Verzeichnis legt der Endpoint selbst an, und eine `config.php`
braucht er nicht.** Fehlt sie, gelten die Vorgaben aus
`public/api/lib/birkenhain.php` (`CONFIG_DEFAULTS`) — dieselben Werte wie
in `docs/config.sample.php`: Absender `noreply@birkenhain.ch`, interne
Meldung an `birkenhain@realnorth.ch`, Mailweg des Hosters. Den Schlüssel
für den Prüfwert der E-Mail-Adressen erzeugt er beim ersten Bedarf und
legt ihn als `opt-in-secret` daneben, nur für den eigenen Benutzer
lesbar.

Das war bis zum 26.10.2026 anders: ohne `config.php` verweigerte der
Endpoint den Dienst — in der Absicht, eine fehlende Konfiguration nicht
stillschweigend durchlaufen zu lassen. Live hiess das, dass das Formular
keine einzige Anmeldung annahm und von aussen nicht zu sehen war, warum.

**Eine `config.php` ist trotzdem sinnvoll**, denn sie sticht die Vorgaben
Feld für Feld. `docs/config.sample.php` nach `birkenhain-data/config.php`
kopieren und nur eintragen, was abweichen soll. Ein eigenes Secret erzeugt:

```bash
openssl rand -base64 48
```

Eine vorhandene, aber unbrauchbare `config.php` bleibt ein Fehler: sie
muss ein Array zurückgeben. Sonst antwortet der Endpoint mit
`{"error":"config","hinweis":"config-kaputt"}` und leitet ohne
JSON-Header auf `/anmeldung/fehler`. Weitere Hinweise:
`datenverzeichnis` (nicht anlegbar), `schluessel` (nicht schreibbar),
`absender` (`mail_from` leer gesetzt). Im Fehlerprotokoll von PHP steht
dann `[birkenhain] Konfiguration unbrauchbar: …`.

Von aussen prüfen lässt sich das so:

```bash
curl -sS -H 'Accept: application/json' -d firstName=A -d lastName=B \
  -d email=test@example.test -d consent=on -d locale=de \
  https://birkenhain.ch/api/anmeldung.php
```

`{"ok":true}` heisst: die Anmeldung steht auf der Liste.

Liegt das Verzeichnis woanders, den Pfad per `BIRKENHAIN_DATA_DIR` setzen
(in der `.htaccess` mit `SetEnv BIRKENHAIN_DATA_DIR /pfad/dazu`). Ohne
Angabe sucht der Endpoint `birkenhain-data/` neben dem Webroot.

## 4. Hochladen

**Empfohlen: einmal einrichten, danach automatisch.** Die CI schreibt den
fertigen Stand auf den Branch `deploy`, und Plesks Git-Extension zieht ihn
direkt ins Webroot — kein Zip, kein Entpacken, bei keiner Änderung mehr.
Anleitung: [`PLESK-GIT.md`](PLESK-GIT.md).

Wer es von Hand machen will oder muss:

Den **Inhalt** von `dist/` ins Webroot, nicht den Ordner selbst. Per SFTP,
rsync oder Deploy-Tool des Hosters:

```bash
rsync -avz --delete dist/ user@host:~/www/
```

`--delete` räumt alte Dateien weg. Das Datenverzeichnis liegt aussserhalb
und bleibt unberührt.

## 5. Absenderadresse

`mail_from` in der `config.php` muss eine Adresse der eigenen Domain sein.
Dann greifen SPF und DKIM des Hosters und die interne Benachrichtigung
landet nicht im Spam. Die Anmeldung selbst hängt nicht am Mailversand: sie
wird mit dem Absenden gespeichert, ob eine Mail ankommt oder nicht.

Vor dem Livegang mit `mail_transport => 'log'` testen: dann schreibt der
Endpoint nach `birkenhain-data/mail.log`, statt zu senden.

## 5a. Vorschau auf GitHub Pages

`.github/workflows/pages.yml` veröffentlicht bei jedem Push eine statische
Vorschau auf `https://<owner>.github.io/birkenhain/`. Sie ist zum Anschauen
gedacht, nicht als Deployment.

Adresse: **https://spifroca.github.io/birkenhain/**

**Einmalig einzuschalten, und zwar von Hand** (für dieses Repo bereits
erledigt; für einen Fork oder ein neues Repo erneut nötig):

> Settings → Pages → Build and deployment → Source: **GitHub Actions**

Das lässt sich nicht automatisieren. Eine Pages-Site anzulegen ist eine
Admin-Operation, und der `GITHUB_TOKEN` eines Workflows hat sie nicht — der
`permissions`-Block kann Rechte nur einschränken, nie hinzufügen.

Solange Pages aus ist, überspringt der Workflow alles und endet **grün mit
einer Warnung**. Eine offene Voraussetzung ist kein Build-Fehler und soll am
Pull Request kein rotes X erzeugen, das keinen Defekt bezeichnet. Nach dem
Einschalten läuft er bei jedem Push von selbst.

Eigenschaften der Vorschau:

- Kein PHP, das Anmeldeformular kann dort nicht absenden. Der Knopf ist
  gesperrt und die Vorschau-Leiste sagt es.
- Läuft unter einem Unterpfad. `astro.config.mjs` nimmt `SITE_BASE` und
  `SITE_ORIGIN` aus der Umgebung; ohne gesetzte Variablen kommt der
  Produktionsstand heraus.
- `robots.txt` und `noindex` gelten dort genauso, solange
  `features.indexable` false ist. Das Repo ist öffentlich — wer die URL
  kennt, kommt hin.

Der Workflow prüft nach dem Build, dass Navigation, Schrift-Stylesheet und
Formular-Action den Basispfad tragen. Ohne diese Prüfung fiele eine kaputte
Vorschau erst beim Klicken auf.

## 6. Vor der Freigabe

Solange Platzhalter ausgeliefert werden, die Vorschau zusätzlich zum
`noindex` mit einem Passwort schützen (`.htpasswd` beim Hoster).
`robots.txt` hält Suchmaschinen fern, aber nicht Menschen mit dem Link.

## Aufschaltung durch einen Browser-Agenten

Für einen Claude-Chat mit Browser-MCP, der Plesk über die Weboberfläche
bedient, liegt ein selbsttragendes Briefing bereit:
[`PLESK-BRIEFING.md`](PLESK-BRIEFING.md). Es setzt kein Repo voraus und
nennt die Plesk-spezifischen Fallen — vor allem die Frage, ob nginx vor
Apache sitzt und `.htaccess` damit ignoriert wird.

## Launch-Checkliste

- [ ] `HANDOFF-TODO.md` abgearbeitet, `npm run check:data` ohne offene Punkte
- [ ] Impressum und Datenschutzerklärung juristisch geprüft und eingesetzt
- [ ] Domain bestätigt: `site` in `astro.config.mjs` und `site_origin` in
      der `config.php` zeigen auf die echte Domain. Beides steht auf
      `birkenhain.ch` — erschlossen, nicht bestätigt
- [ ] `config.php` liegt über dem Webroot und ist nicht per URL erreichbar
- [ ] `mail_transport` auf `mail`, Absenderadresse der eigenen Domain
- [ ] Anmeldung einmal echt durchgespielt: Formular, Zeile in der Liste,
      interne Benachrichtigung
- [ ] Formular ohne JavaScript getestet (Redirect auf die Statusseite)
- [ ] Rate-Limit greift (mehr als 10 Versuche pro Stunde)
- [ ] `anmeldungen.sqlite` nicht per URL erreichbar
- [ ] Karte lädt die Tiles von OpenStreetMap und von nirgends sonst — im
      Netzwerk-Tab kein Request an einen Dritten, auch nicht an Google
- [ ] Tastatur-Durchgang: Skip-Link, Navigation, Situationsplan, Lightbox
- [ ] Lighthouse und axe auf `/` und `/anmeldung`
- [ ] `features.indexable` auf `true`, Deploy, `robots.txt` und
      `sitemap.xml` im Browser prüfen
- [ ] Passwortschutz entfernen

## Interner Bereich: `https://birkenhain.ch/intern/`

Die Interessentenliste für die Vermietung, im Auftritt der Real North AG.

| Seite | Was |
| --- | --- |
| Interessenten | Liste mit Suche, Filtern (Status, Zimmer, Fläche, Bezug, Wunsch, Einstellplatz), Sortierung, Kennzahlen; Markierte auf einen Status setzen, ihre E-Mail-Adressen für Bcc holen oder als CSV laden |
| Anmeldung (`?id=…`) | Kontakt, Wohnungswunsch, Bemerkung; Status, Notizen, Verlauf; Löschen auf Wunsch der Person |
| Erfassen | Interessenten von Hand eintragen, etwa nach einem Anruf |
| Auswertung | Eingänge pro Woche, Verteilung nach Status, Zimmer, Fläche, Bezug, Einstellplatz, Wünschen, Sprache |
| Aussortiert | was die Spamabwehr zurückhielt, mit Grund; «Übernehmen» holt es auf die Liste |
| Konten | persönliche Zugänge anlegen, Passwort neu erzeugen, löschen; eigenes Passwort ändern |
| Protokoll | wer wann was geändert hat |

**Zugang.** Am ersten Tag mit dem Hauptzugang: E-Mail-Feld leer lassen,
dasselbe Passwort wie für `liste.php` (`list_password_hash`). Danach unter
«Konten» persönliche Zugänge anlegen; das Passwort erzeugt der Server und
zeigt es einmal an. Gespeichert wird nur der bcrypt-Hash.

**Sitzung.** Ein Cookie `bh_intern`, nur für den Pfad `/intern/`,
`HttpOnly`, `Secure`, `SameSite=Lax`. Im Cookie steht ein Zufallswert, in
der Datenbank sein SHA-256. Nach vier Stunden ohne Klick oder spätestens
nach zwölf Stunden ist die Sitzung zu. Besucherinnen der Website bekommen
kein Cookie — die Aussage der Datenschutzerklärung gilt für sie weiter.
Jede Änderung braucht zusätzlich das Token aus dem Formular; ein fremder
`Origin` wird abgewiesen. Zehn Fehlversuche pro Stunde und IP, dann 429.

**Daten.** Dieselbe SQLite-Datei wie das Formular. Die Tabelle `signups`
bleibt unverändert; Status, Notizen, Protokoll, Konten und Sitzungen liegen
in eigenen Tabellen mit dem Präfix `bi_`, verknüpft über den Hash der
E-Mail-Adresse. Wird eine Anmeldung gelöscht, gehen Status, Notizen und
ihre Protokollzeilen mit; im Protokoll bleibt nur «Anmeldung gelöscht,
Nr. …».

**Benachrichtigung.** Die interne Mail nach jedem Eingang enthält einen
Link direkt auf die Anmeldung (`/intern/?id=…`).

### Umzugsplanung (`/intern/?seite=umzug`)

Für die Haushalte, die dem Neubau weichen: Liegenschaft 1006 Islerenstrasse
(Islerenstrasse 15/17, Obere Dorfstrasse 78–88) und Islerenstrasse 18/20.

| Seite | Was |
| --- | --- |
| Haushalte | Wohnung, Mieter, Haushalt (Erwachsene, Kinder mit Alter), Mieter seit, befristeter Vertrag hervorgehoben, Website-Anmeldung, Ziel, Status; Filter und CSV |
| Haushalt (`?haushalt=…`) | alles bearbeiten, Ziel wählen (Wohnung der Real North AG, Im Birkenhain, ausserhalb), Notizen, Verlauf |
| Zielwohnungen | Wohnungen der übrigen Liegenschaften mit Belegung laut GaraioREM und Zuteilung |
| Import | JSON aus `scripts/umzug-aufbereiten.py` hochladen |

**Daten.** Die Personendaten kommen **nie ins Repository**. Ablauf:

```
python3 scripts/umzug-aufbereiten.py --dump Backup_realnorth.bak \
  --spiegel Mieterspiegel_1006.xlsx --liste1820 Mieterliste_18-20.xlsx
```

erzeugt `umzug-import.json`; die Datei unter «Umzug → Import» hochladen und
danach löschen. Ein neuer Import führt Wohnung, Miete, Vertragsparteien,
Nebenobjekte und Kündigungen nach, füllt Kontakt und Vertragsdaten nur, wo
nichts steht, und lässt alles, was das Team erfasst hat, unberührt.

**Abgleich mit der Website.** Ein Haushalt gilt als angemeldet, wenn eine
seiner E-Mail-Adressen in der Interessentenliste steht; stimmt nur der Name
überein, steht «Name gleich» — dann bitte prüfen.

**Befristete Verträge** sind in der Liste markiert; gefüllt, wenn sie vor
dem voraussichtlichen Abbruch auslaufen. Den Termin stellt man oben auf der
Seite «Umzug» ein (Standard 31.12.2030, `BU_ABBRUCH_STANDARD`).

**Tests.** `npm run test:intern`, läuft in der CI.

### Baumeister (`/intern/?seite=baumeister`) und `/baumeister/`

Für die Ausschreibung der Aushub- und Baumeisterarbeiten (Februar 2027). Jede
angeschriebene Firma bekommt im Brief einen QR-Code mit eigenem Code:
`https://birkenhain.ch/baumeister/?c=<Code>`. Die Seite zählt den Aufruf,
legt den Code ins Cookie `bh_baumeister` (120 Tage, SameSite=Lax) und leitet
auf `/?willkommen=1` weiter. Dort schwebt unten rechts ein durchscheinendes
Fenster über der Seite (`src/components/BaumeisterGruss.astro`): «Willkommen,
<Firma>» und die Frage «Haben Sie Interesse mitzurechnen?» mit Ja und Nein.
Es sperrt nichts; man kann die Seiten wechseln, und es kommt wieder, bis die
Frage beantwortet oder das Fenster geschlossen ist. Die Antwort geht an
`/api/baumeister.php` und steht im Bereich. Nur wer das Cookie trägt, löst
eine Anfrage aus. `/baumeister/` ohne Code nimmt die Ansprechperson entgegen
(Firma, Ansprechperson, Funktion, E-Mail, Telefon, Bemerkung); das Cookie
füllt die Firma vor. Mails verschickt die Seite keine; Scans, Antworten und
Meldungen stehen im Bereich. Eingetippt wird der Code
nie: wer die Adresse von Hand eingibt, landet unter «Meldungen ohne Code»
und wird im Bereich zugeordnet.

| Seite | Was |
| --- | --- |
| Firmen | angeschrieben, QR-Code geöffnet (Anzahl, zuletzt), Mitrechnen (Ja/Nein, wann), Ansprechperson, Status; Filter und CSV; darunter die Meldungen ohne Code |
| Firma (`?baumeister=…`) | Mitrechnen, Meldungen, Aufrufe, Link, Status, Notizen, Verlauf, Anschrift |
| Import | CSV `code;firma;zusatz;strasse;plz;ort;kategorie;telefon;web;brief_am` |

**Daten.** Die Firmenliste mit den Codes kommt **nie ins Repository**; sie
gelangt nur über «Baumeister → Import» auf den Server. Ein erneuter Import
führt die Stammdaten nach und lässt Status, Aufrufe, Meldungen und Notizen
stehen. Codes: sechs Zeichen aus `ACDEFGHJKLMNPQRTUVWXY34679`.

**Was gezählt wird.** Pro Firma Anzahl, erster und letzter Aufruf — keine
IP-Adresse, kein Gerät. Das Cookie trägt nur den Code. Vorschau-Abrufer von Messengern und
Suchmaschinen zählen nicht, die Dankesseite nach dem Absenden auch nicht.

**Mitrechnen.** Ja setzt «Angeschrieben» oder «Abgesagt» auf «Interesse
gemeldet», Nein «Angeschrieben» oder «Interesse gemeldet» auf «Abgesagt»;
«Unterlagen versendet» und «Offerte erhalten» bleiben. Die letzte Antwort
gilt, jede steht im Verlauf. POST nur von der eigenen Origin.

**Meldung.** Status springt von «Angeschrieben» auf «Interesse gemeldet»;
ein späterer Status bleibt. Honigtopf und Rate-Limit (zehn pro Stunde und IP) wie
beim Anmeldeformular.

**Tests.** `npm run test:baumeister`, läuft in der CI.

## Anmeldungen auslesen ohne Anmeldung am Bereich

**Der kurze Weg: `https://birkenhain.ch/api/liste.php`.** Passwort
eingeben, Tabelle lesen, bei Bedarf als CSV herunterladen. Die Seite ist
nirgends verlinkt, für Suchmaschinen gesperrt (`X-Robots-Tag: noindex`)
und setzt kein Cookie — das Passwort wird bei jedem Abruf erneut
eingegeben.

Das Passwort kennt die Bauherrschaft; im Repository steht nur sein
bcrypt-Hash (`CONFIG_DEFAULTS['list_password_hash']`), aus dem es sich
nicht zurückrechnen lässt. Ein eigenes setzen:

```php
// in birkenhain-data/config.php
'list_password_hash' => '<Ausgabe von password_hash()>',
```

Den Hash erzeugt `php -r "echo password_hash('…', PASSWORD_DEFAULT);"`.
Ein leerer Wert sperrt den Abruf vollständig.

Falsche Versuche zählen wie Anmeldeversuche: nach zehn pro Stunde und
IP-Adresse antwortet die Seite mit 429.

### Dieselbe Liste als Datei

`birkenhain-data/anmeldungen.csv` trägt denselben Inhalt — Semikolon als
Trennzeichen und ein BOM voran, damit Excel die Datei per Doppelklick
richtig aufteilt und die Umlaute stehen lässt. Die Spalten:

```
Angemeldet am; Vorname; Name; E-Mail; Telefon; Zimmer; Fläche ab (m²);
Bezugstermin; Einstellplatz; Gartenwohnung; Attikawohnung; Bastelraum;
Haustier; Sprache; Bemerkung
```

Die Datei wird bei jeder Anmeldung und jeder Bestätigung neu erzeugt, aus
der Datenbank. Verbindlich bleibt die Datenbank; lässt sich die Datei
nicht schreiben, steht die Anmeldung trotzdem, und im Protokoll die Zeile
`[birkenhain] Liste nicht schreibbar`.

Herunterladen über den Dateimanager von Plesk oder per `scp`:

```bash
scp <user>@birkenhain.ch:birkenhain-data/anmeldungen.csv .
```

### Aus der Datenbank

SQLite, eine Datei. Als CSV exportieren:

```bash
sqlite3 -header -csv birkenhain-data/anmeldungen.sqlite \
  "SELECT json_extract(payload,'\$.firstName') AS vorname,
          json_extract(payload,'\$.lastName')  AS nachname,
          json_extract(payload,'\$.email')     AS email,
          json_extract(payload,'\$.phone')     AS telefon,
          json_extract(payload,'\$.rooms')     AS zimmer,
          json_extract(payload,'\$.moveIn')    AS bezug,
          datetime(confirmed_at,'unixepoch')   AS bestaetigt_am
     FROM signups ORDER BY confirmed_at;" > anmeldungen.csv
```

In `signups` stehen die Anmeldungen, in `spam` die aussortierten.

## Spamabwehr

Es gibt keine Bestätigungsmail mehr. Statt zu prüfen, ob jemand auf einen
Link klickt, bewertet `bh_spam()` jede Anmeldung nach mehreren Merkmalen
und zählt Punkte:

| Merkmal | Punkte |
|---|---|
| Honigtopf-Feld gefüllt | 10 |
| Link im Vornamen, Namen oder Telefon | 7 |
| BBCode in der Bemerkung | 6 |
| E-Mail-Domain nimmt keine Mail an (MX/A) | 6 |
| in unter 2,5 Sekunden ausgefüllt | 5 |
| von einer fremden Seite abgeschickt | 5 |
| zwei oder mehr Links in der Bemerkung | 4 |
| Ziffern im Namen | 2 |

Ab **6 Punkten** gilt eine Anmeldung als Spam. Ein einzelnes schwaches
Merkmal reicht also nicht — ein schneller Mensch oder eine Ziffer im Namen
allein fällt nicht durch.

Kein Captcha, kein Dienst eines Dritten: ein reCAPTCHA würde die IP-Adresse
jeder Besucherin an Google senden, was die Datenschutzerklärung zu Recht
ausschliesst.

Aussortierte Anmeldungen werden **nicht verworfen**, sondern 90 Tage in
der Tabelle `spam` aufbewahrt und unter `/intern/` → «Aussortiert»
(sowie auf `liste.php`) samt Begründung angezeigt; von dort lassen sie
sich auf die Liste übernehmen. Ein Fehlgriff bleibt damit sichtbar und
nachholbar. Die Antwort an die Absenderin ist dieselbe wie bei Erfolg —
ein Bot soll nicht lernen, welches Merkmal ihn verraten hat.

Die DNS-Abfrage lässt sich mit `'spam_dns' => false` in der `config.php`
abschalten, etwa wo kein DNS erreichbar ist. Schlägt schon die
Kontrollabfrage auf `birkenhain.ch` fehl, zählt das Merkmal von selbst
nicht mit.
