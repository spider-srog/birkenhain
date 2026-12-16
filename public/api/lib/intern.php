<?php

/**
 * Interner Bereich unter /intern/ — Logik ohne Ausgabe.
 *
 * Die Interessentenliste für die Vermietung: Anmeldungen lesen, filtern,
 * Status führen, Notizen schreiben, exportieren, löschen. Dazu die
 * aussortierten Anmeldungen der Spamabwehr, eine Auswertung und die
 * Benutzerkonten.
 *
 * Baut auf `birkenhain.php` auf und schreibt in dieselbe SQLite-Datei. Die
 * Tabelle `signups` bleibt, wie sie ist: alles, was die Vermietung dazu
 * führt, liegt in eigenen Tabellen mit dem Präfix `bi_` und hängt am
 * `email_hash` — so berührt der interne Bereich das Formular nicht.
 */

declare(strict_types=1);

if (!defined('BIRKENHAIN_ENTRY')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/birkenhain.php';

/** Name des Sitzungs-Cookies. Gilt nur unter /intern/. */
const BI_COOKIE = 'bh_intern';

/** Nach vier Stunden ohne Klick ist die Sitzung zu. */
const BI_LEERLAUF = 4 * 3600;

/** Und nach zwölf Stunden in jedem Fall. */
const BI_HOECHSTENS = 12 * 3600;

const BI_PRO_SEITE = 100;
const BI_PASSWORT_MIN = 10;
const BI_NOTIZ_MAX = 4000;

/**
 * Status einer Anmeldung. Ohne Eintrag gilt `neu`. Die Reihenfolge ist die
 * der Bearbeitung und zugleich die Reihenfolge in Auswahl und Auswertung.
 */
const BI_STATUS = [
    'neu' => 'Neu',
    'kontaktiert' => 'Kontaktiert',
    'vorgemerkt' => 'Vorgemerkt',
    'bewerbung' => 'Bewerbung',
    'mietvertrag' => 'Mietvertrag',
    'abgesagt' => 'Kein Interesse',
];

/** Beschriftungen der sprachneutralen Schlüssel aus dem Formular. */
const BI_BEZUG = [
    'asap' => 'so früh wie möglich',
    'flexibel' => 'flexibel',
    '2030' => 'ab 2030',
    '2032' => 'ab 2032',
];

const BI_PARKPLATZ = [
    'ohne' => 'ohne Ladestation',
    'mit' => 'mit Ladestation',
];

const BI_WUENSCHE = [
    'garten' => 'Gartenwohnung',
    'attika' => 'Attikawohnung',
    'bastelraum' => 'Bastelraum',
    'haustier' => 'mit Haustier',
];

const BI_ZIMMER = ['2.5', '3.5', '4.5', '5.5'];
const BI_FLAECHE = ['60', '80', '100', '120', '150'];

const BI_SORTIERUNG = ['eingang', 'name', 'zimmer', 'flaeche', 'bezug', 'status'];

/** Für den Fall «unbekannte Adresse»: gleich teuer wie ein echter Vergleich. */
const BI_ATTRAPPE = '$2y$12$KQIMmWQVplsvwtem6HUmAOqRYKGXeY0/Fe2zb1Mg8wcEI/P3DIrZW';

/** Die Datenbank samt den Tabellen des internen Bereichs. */
function bi_db(): PDO
{
    static $bereit = false;
    $db = bh_db();
    if ($bereit) {
        return $db;
    }

    $db->exec("CREATE TABLE IF NOT EXISTS bi_status (
        email_hash TEXT PRIMARY KEY,
        status TEXT NOT NULL,
        geaendert_at INTEGER NOT NULL,
        geaendert_von TEXT NOT NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS bi_notizen (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email_hash TEXT NOT NULL,
        text TEXT NOT NULL,
        autor TEXT NOT NULL,
        created_at INTEGER NOT NULL
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS bi_notizen_hash ON bi_notizen (email_hash)');
    // Wer hat wann was getan. Personendaten stehen hier keine: die
    // Anmeldung ist über den Hash verknüpft, und beim Löschen einer
    // Anmeldung verschwinden auch ihre Zeilen.
    $db->exec("CREATE TABLE IF NOT EXISTS bi_protokoll (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        zeit INTEGER NOT NULL,
        benutzer TEXT NOT NULL,
        aktion TEXT NOT NULL,
        email_hash TEXT NOT NULL DEFAULT '',
        detail TEXT NOT NULL DEFAULT ''
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS bi_protokoll_hash ON bi_protokoll (email_hash)');
    $db->exec("CREATE TABLE IF NOT EXISTS bi_benutzer (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL UNIQUE,
        name TEXT NOT NULL,
        hash TEXT NOT NULL,
        created_at INTEGER NOT NULL,
        letzte_anmeldung INTEGER NOT NULL DEFAULT 0
    )");
    // Im Cookie steht nur ein Zufallswert; hier liegt sein SHA-256. Wer die
    // Datenbank liest, kann damit keine Sitzung übernehmen.
    $db->exec("CREATE TABLE IF NOT EXISTS bi_sitzungen (
        token_hash TEXT PRIMARY KEY,
        benutzer_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        csrf TEXT NOT NULL,
        created_at INTEGER NOT NULL,
        last_seen INTEGER NOT NULL,
        meldung TEXT NOT NULL DEFAULT ''
    )");

    $bereit = true;
    return $db;
}

/** Zufallswert, URL-tauglich. */
function bi_zufall(int $bytes): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

/**
 * Ein Passwort, das sich vorlesen und abtippen lässt: vier Gruppen zu vier
 * Zeichen, ohne die Zeichen, die man verwechselt (0/O, 1/l/I).
 */
function bi_passwort_erzeugen(): string
{
    $zeichen = 'abcdefghjkmnpqrstuvwxyzACDEFGHJKLMNPQRTUVWXY2346789';
    $gruppen = [];
    for ($g = 0; $g < 4; $g++) {
        $teil = '';
        for ($i = 0; $i < 4; $i++) {
            $teil .= $zeichen[random_int(0, strlen($zeichen) - 1)];
        }
        $gruppen[] = $teil;
    }
    return implode('-', $gruppen);
}

function bi_protokoll(string $benutzer, string $aktion, string $hash = '', string $detail = ''): void
{
    bi_db()->prepare('INSERT INTO bi_protokoll (zeit, benutzer, aktion, email_hash, detail) VALUES (?, ?, ?, ?, ?)')
        ->execute([time(), $benutzer, $aktion, $hash, $detail]);
}

// --- Anmeldung und Sitzung -------------------------------------------------

/**
 * IP-Adresse für die Sperre nach Fehlversuchen.
 *
 * Nicht `bh_client_ip()`: die nimmt den ersten Eintrag aus
 * X-Forwarded-For, und den schreibt der Absender selbst — wer rät, könnte
 * die Sperre so mit jeder Anfrage umgehen. Hier gilt die Adresse, die der
 * eigene Proxy (nginx vor Apache) zuletzt angehängt hat, und nur dann, wenn
 * die Verbindung tatsächlich von einem internen Proxy kommt.
 */
function bi_client_ip(): string
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $xff = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    $oeffentlich = filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

    if ($xff !== '' && !$oeffentlich) {
        $teile = array_map('trim', explode(',', $xff));
        $letzte = (string) end($teile);
        if (filter_var($letzte, FILTER_VALIDATE_IP)) {
            return $letzte;
        }
    }
    return $remote !== '' ? $remote : 'unknown';
}

function bi_https(): bool
{
    return (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/** Pfad des Cookies: das Verzeichnis dieses Bereichs, sonst nichts. */
function bi_cookie_pfad(): string
{
    $dir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/intern/index.php')));
    return rtrim($dir, '/') . '/';
}

function bi_cookie(string $wert, int $ablauf): void
{
    setcookie(BI_COOKIE, $wert, [
        'expires' => $ablauf,
        'path' => bi_cookie_pfad(),
        'secure' => bi_https(),
        'httponly' => true,
        // Lax statt Strict: der Link in der Benachrichtigungsmail soll
        // direkt auf die Anmeldung führen, ohne erneute Anmeldung. Jede
        // Änderung läuft per POST mit eigenem Token.
        'samesite' => 'Lax',
    ]);
}

/**
 * Prüft die Zugangsdaten.
 *
 * Leere E-Mail heisst Hauptzugang: geprüft wird gegen das Passwort der
 * bisherigen Abrufseite (`list_password_hash`). Damit ist der Bereich vom
 * ersten Tag an erreichbar, ohne dass jemand eine Datei auf dem Server
 * anfassen muss; persönliche Konten legt man danach im Bereich selbst an.
 *
 * @return array{id: int, name: string}|null
 */
function bi_zugang_pruefen(string $email, string $passwort): ?array
{
    $email = mb_strtolower(trim($email));
    if ($passwort === '') {
        return null;
    }

    if ($email === '') {
        return bh_list_password_ok($passwort) ? ['id' => 0, 'name' => 'Hauptzugang'] : null;
    }

    $stmt = bi_db()->prepare('SELECT id, name, hash FROM bi_benutzer WHERE email = ?');
    $stmt->execute([$email]);
    $konto = $stmt->fetch();

    if (!is_array($konto)) {
        // Gleich viel Zeit wie bei einem echten Konto: die Antwortzeit soll
        // nicht verraten, welche Adressen ein Konto haben.
        password_verify($passwort, BI_ATTRAPPE);
        return null;
    }
    if (!password_verify($passwort, (string) $konto['hash'])) {
        return null;
    }

    $db = bi_db();
    if (password_needs_rehash((string) $konto['hash'], PASSWORD_DEFAULT)) {
        $db->prepare('UPDATE bi_benutzer SET hash = ? WHERE id = ?')
            ->execute([password_hash($passwort, PASSWORD_DEFAULT), $konto['id']]);
    }
    $db->prepare('UPDATE bi_benutzer SET letzte_anmeldung = ? WHERE id = ?')
        ->execute([time(), $konto['id']]);

    return ['id' => (int) $konto['id'], 'name' => (string) $konto['name']];
}

/** @param array{id: int, name: string} $konto */
function bi_sitzung_starten(array $konto): void
{
    $token = bi_zufall(32);
    bi_db()->prepare('INSERT INTO bi_sitzungen (token_hash, benutzer_id, name, csrf, created_at, last_seen)
        VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([hash('sha256', $token), $konto['id'], $konto['name'], bi_zufall(24), time(), time()]);
    // Sitzungs-Cookie ohne Ablaufdatum; die Frist führt der Server.
    bi_cookie($token, 0);
    bi_protokoll($konto['name'], 'Angemeldet');
}

/**
 * Die laufende Sitzung oder null.
 *
 * @return array{token_hash: string, benutzer_id: int, name: string, csrf: string, meldung: string}|null
 */
function bi_sitzung(): ?array
{
    static $sitzung = false;
    if ($sitzung !== false) {
        return $sitzung;
    }

    $db = bi_db();
    $jetzt = time();
    $db->prepare('DELETE FROM bi_sitzungen WHERE last_seen < ? OR created_at < ?')
        ->execute([$jetzt - BI_LEERLAUF, $jetzt - BI_HOECHSTENS]);

    $token = $_COOKIE[BI_COOKIE] ?? '';
    if (!is_string($token) || strlen($token) < 32) {
        return $sitzung = null;
    }

    $stmt = $db->prepare('SELECT * FROM bi_sitzungen WHERE token_hash = ?');
    $stmt->execute([hash('sha256', $token)]);
    $zeile = $stmt->fetch();
    if (!is_array($zeile)) {
        return $sitzung = null;
    }

    // Ein gelöschtes Konto beendet seine Sitzungen sofort, nicht erst nach
    // Ablauf.
    if ((int) $zeile['benutzer_id'] > 0) {
        $gibt = $db->prepare('SELECT 1 FROM bi_benutzer WHERE id = ?');
        $gibt->execute([$zeile['benutzer_id']]);
        if ($gibt->fetchColumn() === false) {
            $db->prepare('DELETE FROM bi_sitzungen WHERE token_hash = ?')->execute([$zeile['token_hash']]);
            return $sitzung = null;
        }
    }

    if ($jetzt - (int) $zeile['last_seen'] > 60) {
        $db->prepare('UPDATE bi_sitzungen SET last_seen = ? WHERE token_hash = ?')
            ->execute([$jetzt, $zeile['token_hash']]);
    }

    $zeile['benutzer_id'] = (int) $zeile['benutzer_id'];
    return $sitzung = $zeile;
}

function bi_abmelden(array $sitzung): void
{
    bi_db()->prepare('DELETE FROM bi_sitzungen WHERE token_hash = ?')->execute([$sitzung['token_hash']]);
    bi_cookie('', time() - 3600);
}

/**
 * Stammt der POST aus diesem Bereich? Token aus dem Formular und, falls der
 * Browser einen schickt, der Origin-Header.
 */
function bi_post_ok(array $sitzung): bool
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && $origin !== 'null') {
        $host = parse_url($origin, PHP_URL_HOST);
        if (!is_string($host) || strcasecmp($host, (string) parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) !== 0) {
            return false;
        }
    }

    $token = $_POST['csrf'] ?? '';
    return is_string($token) && $token !== '' && hash_equals($sitzung['csrf'], $token);
}

/** Rückmeldung für die nächste Seite (Post/Redirect/Get). */
function bi_meldung(array $sitzung, string $text): void
{
    bi_db()->prepare('UPDATE bi_sitzungen SET meldung = ? WHERE token_hash = ?')
        ->execute([$text, $sitzung['token_hash']]);
}

function bi_meldung_abholen(array $sitzung): string
{
    $text = (string) ($sitzung['meldung'] ?? '');
    if ($text !== '') {
        bi_db()->prepare("UPDATE bi_sitzungen SET meldung = '' WHERE token_hash = ?")
            ->execute([$sitzung['token_hash']]);
    }
    return $text;
}

// --- Anmeldungen lesen ----------------------------------------------------

/** Eine Zeile aus `signups` in ein flaches, lesbares Feld. */
function bi_normalisieren(array $zeile): ?array
{
    $r = json_decode((string) $zeile['payload'], true);
    if (!is_array($r)) {
        return null;
    }

    $eingang = (string) ($r['createdAt'] ?? '');
    $ts = $eingang !== '' ? strtotime($eingang) : false;
    $wuensche = array_values(array_filter(explode(',', (string) ($r['extras'] ?? '')), 'strlen'));

    return [
        'id' => (int) $zeile['id'],
        'hash' => (string) $zeile['email_hash'],
        'eingang' => $eingang,
        'eingang_ts' => $ts === false ? 0 : $ts,
        'vorname' => (string) ($r['firstName'] ?? ''),
        'name' => (string) ($r['lastName'] ?? ''),
        'email' => (string) ($r['email'] ?? ''),
        'telefon' => (string) ($r['phone'] ?? ''),
        'zimmer' => (string) ($r['rooms'] ?? ''),
        'flaeche' => (string) ($r['area'] ?? ''),
        'bezug' => (string) ($r['moveIn'] ?? ''),
        'parkplatz' => (string) ($r['parking'] ?? ''),
        'wuensche' => $wuensche,
        'bemerkung' => (string) ($r['message'] ?? ''),
        'sprache' => (string) ($r['locale'] ?? 'de'),
        'quelle' => (string) ($r['quelle'] ?? 'formular'),
        'erfasst_von' => (string) ($r['erfasstVon'] ?? ''),
        'status' => isset(BI_STATUS[(string) ($zeile['status'] ?? '')]) ? (string) $zeile['status'] : 'neu',
        'status_at' => (int) ($zeile['geaendert_at'] ?? 0),
        'notizen' => (int) ($zeile['notizen'] ?? 0),
    ];
}

const BI_SQL_ANMELDUNGEN = 'SELECT s.rowid AS id, s.email_hash, s.payload, st.status, st.geaendert_at,
        (SELECT COUNT(*) FROM bi_notizen n WHERE n.email_hash = s.email_hash) AS notizen
    FROM signups s
    LEFT JOIN bi_status st ON st.email_hash = s.email_hash';

/** Alle Anmeldungen, neueste zuerst. */
function bi_anmeldungen(): array
{
    $alle = [];
    foreach (bi_db()->query(BI_SQL_ANMELDUNGEN . ' ORDER BY s.rowid DESC') as $zeile) {
        $a = bi_normalisieren($zeile);
        if ($a !== null) {
            $alle[] = $a;
        }
    }
    return $alle;
}

function bi_anmeldung(int $id): ?array
{
    $stmt = bi_db()->prepare(BI_SQL_ANMELDUNGEN . ' WHERE s.rowid = ?');
    $stmt->execute([$id]);
    $zeile = $stmt->fetch();
    return is_array($zeile) ? bi_normalisieren($zeile) : null;
}

/** Die Nummer (rowid) einer Anmeldung, über die Adresse gefunden. */
function bi_id_zu_hash(string $hash): int
{
    $stmt = bi_db()->prepare('SELECT rowid FROM signups WHERE email_hash = ?');
    $stmt->execute([$hash]);
    return (int) ($stmt->fetchColumn() ?: 0);
}

// --- Beschriftung ---------------------------------------------------------

function bi_bezug_text(string $wert): string
{
    if ($wert === '') {
        return '';
    }
    if (isset(BI_BEZUG[$wert])) {
        return BI_BEZUG[$wert];
    }
    // Ältere Formulare schickten einen Monat.
    if (preg_match('/^(\d{4})-(\d{2})$/', $wert, $m) === 1) {
        return 'ab ' . $m[2] . '.' . $m[1];
    }
    return $wert;
}

function bi_parkplatz_text(string $wert): string
{
    return BI_PARKPLATZ[$wert] ?? $wert;
}

function bi_wuensche_text(array $wuensche): string
{
    return implode(', ', array_map(static fn (string $k): string => BI_WUENSCHE[$k] ?? $k, $wuensche));
}

function bi_sprache_text(string $wert): string
{
    return $wert === 'en' ? 'Englisch' : 'Deutsch';
}

/** Datum ohne Uhrzeit, Schweizer Schreibweise. */
function bi_datum(int $ts): string
{
    if ($ts <= 0) {
        return '';
    }
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Zurich'))->format('d.m.Y');
}

function bi_zeitpunkt(int $ts): string
{
    return $ts > 0 ? bh_zeit($ts) : '';
}

// --- Filtern und Sortieren ------------------------------------------------

/**
 * Filter aus der Anfrage, auf erlaubte Werte zurückgeschnitten. Was nicht
 * passt, fällt weg — eine kaputte Adresse zeigt dann einfach alles.
 */
function bi_filter(array $q): array
{
    $wert = static fn (string $k): string => is_string($q[$k] ?? null) ? trim($q[$k]) : '';

    $f = [
        'q' => mb_substr($wert('q'), 0, 100),
        'status' => $wert('status'),
        'zimmer' => $wert('zimmer'),
        'flaeche' => $wert('flaeche'),
        'bezug' => $wert('bezug'),
        'wunsch' => $wert('wunsch'),
        'parkplatz' => $wert('parkplatz'),
        'sort' => $wert('sort'),
        'richtung' => $wert('richtung'),
        'nr' => max(1, (int) $wert('nr')),
    ];

    if ($f['status'] !== 'offen' && !isset(BI_STATUS[$f['status']])) {
        $f['status'] = '';
    }
    if ($f['zimmer'] !== 'offen' && preg_match('/^\d(?:\.\d)?$/', $f['zimmer']) !== 1) {
        $f['zimmer'] = '';
    }
    if ($f['flaeche'] !== 'offen' && preg_match('/^\d{2,3}$/', $f['flaeche']) !== 1) {
        $f['flaeche'] = '';
    }
    if ($f['bezug'] !== 'offen' && !isset(BI_BEZUG[$f['bezug']])) {
        $f['bezug'] = '';
    }
    if (!isset(BI_WUENSCHE[$f['wunsch']])) {
        $f['wunsch'] = '';
    }
    if ($f['parkplatz'] !== 'offen' && !isset(BI_PARKPLATZ[$f['parkplatz']])) {
        $f['parkplatz'] = '';
    }
    if (!in_array($f['sort'], BI_SORTIERUNG, true)) {
        $f['sort'] = 'eingang';
    }
    if ($f['richtung'] !== 'auf' && $f['richtung'] !== 'ab') {
        $f['richtung'] = $f['sort'] === 'eingang' ? 'ab' : 'auf';
    }

    return $f;
}

/** Nur die Werte, die vom Standard abweichen — für kurze Adressen. */
function bi_filter_query(array $f, array $ueberschreiben = []): string
{
    $f = array_merge($f, $ueberschreiben);
    $teile = [];
    foreach (['q', 'status', 'zimmer', 'flaeche', 'bezug', 'wunsch', 'parkplatz'] as $k) {
        if (($f[$k] ?? '') !== '') {
            $teile[$k] = (string) $f[$k];
        }
    }
    if ($f['sort'] !== 'eingang') {
        $teile['sort'] = $f['sort'];
    }
    if ($f['richtung'] !== ($f['sort'] === 'eingang' ? 'ab' : 'auf')) {
        $teile['richtung'] = $f['richtung'];
    }
    if ((int) $f['nr'] > 1) {
        $teile['nr'] = (string) (int) $f['nr'];
    }
    return http_build_query($teile);
}

function bi_filter_aktiv(array $f): bool
{
    foreach (['q', 'status', 'zimmer', 'flaeche', 'bezug', 'wunsch', 'parkplatz'] as $k) {
        if ($f[$k] !== '') {
            return true;
        }
    }
    return false;
}

function bi_filtern(array $alle, array $f): array
{
    $treffer = array_filter($alle, static function (array $a) use ($f): bool {
        if ($f['q'] !== '') {
            $heuhaufen = implode(' ', [
                $a['vorname'], $a['name'], $a['vorname'] . ' ' . $a['name'],
                $a['email'], $a['telefon'], $a['bemerkung'],
            ]);
            if (mb_stripos($heuhaufen, $f['q']) === false) {
                // Telefonnummern ohne Leerzeichen vergleichen.
                $ziffern = preg_replace('/\D/', '', $f['q']) ?? '';
                if (strlen($ziffern) < 4 || !str_contains(preg_replace('/\D/', '', $a['telefon']) ?? '', $ziffern)) {
                    return false;
                }
            }
        }
        if ($f['status'] === 'offen' && in_array($a['status'], ['mietvertrag', 'abgesagt'], true)) {
            return false;
        }
        if ($f['status'] !== '' && $f['status'] !== 'offen' && $a['status'] !== $f['status']) {
            return false;
        }
        foreach (['zimmer', 'flaeche', 'parkplatz'] as $feld) {
            if ($f[$feld] === 'offen' && $a[$feld] !== '') {
                return false;
            }
            if ($f[$feld] !== '' && $f[$feld] !== 'offen' && $a[$feld] !== $f[$feld]) {
                return false;
            }
        }
        if ($f['bezug'] === 'offen' && $a['bezug'] !== '') {
            return false;
        }
        if ($f['bezug'] !== '' && $f['bezug'] !== 'offen' && $a['bezug'] !== $f['bezug']) {
            return false;
        }
        if ($f['wunsch'] !== '' && !in_array($f['wunsch'], $a['wuensche'], true)) {
            return false;
        }
        return true;
    });

    $reihenfolge = array_flip(array_keys(BI_STATUS));
    $bezugsfolge = array_flip(array_keys(BI_BEZUG));
    $schluessel = static function (array $a) use ($f, $reihenfolge, $bezugsfolge): array {
        // Leere Angaben stehen immer hinten, in beiden Richtungen.
        return match ($f['sort']) {
            'name' => [0, mb_strtolower($a['name'] . ' ' . $a['vorname'])],
            'zimmer' => [$a['zimmer'] === '' ? 1 : 0, (float) $a['zimmer']],
            'flaeche' => [$a['flaeche'] === '' ? 1 : 0, (int) $a['flaeche']],
            'bezug' => [$a['bezug'] === '' ? 1 : 0, $bezugsfolge[$a['bezug']] ?? 50],
            'status' => [0, $reihenfolge[$a['status']] ?? 99],
            default => [0, $a['eingang_ts']],
        };
    };

    $ab = $f['richtung'] === 'ab';
    usort($treffer, static function (array $x, array $y) use ($schluessel, $ab): int {
        [$lx, $wx] = $schluessel($x);
        [$ly, $wy] = $schluessel($y);
        if ($lx !== $ly) {
            return $lx <=> $ly;
        }
        $c = $ab ? ($wy <=> $wx) : ($wx <=> $wy);
        return $c !== 0 ? $c : ($y['id'] <=> $x['id']);
    });

    return $treffer;
}

// --- Auswertung -----------------------------------------------------------

function bi_kennzahlen(array $alle): array
{
    $verteilung = [
        'status' => array_fill_keys(array_keys(BI_STATUS), 0),
        'zimmer' => array_fill_keys(BI_ZIMMER, 0),
        'flaeche' => array_fill_keys(BI_FLAECHE, 0),
        'bezug' => array_fill_keys(array_keys(BI_BEZUG), 0),
        'parkplatz' => array_fill_keys(array_keys(BI_PARKPLATZ), 0),
        'wuensche' => array_fill_keys(array_keys(BI_WUENSCHE), 0),
        'sprache' => ['de' => 0, 'en' => 0],
    ];
    $offen = ['zimmer' => 0, 'flaeche' => 0, 'bezug' => 0, 'parkplatz' => 0];

    // Die letzten zwölf Kalenderwochen, die laufende eingeschlossen.
    $tz = new DateTimeZone('Europe/Zurich');
    $montag = (new DateTimeImmutable('monday this week', $tz))->setTime(0, 0);
    $wochen = [];
    for ($i = 11; $i >= 0; $i--) {
        $w = $montag->modify('-' . $i . ' weeks');
        $wochen[$w->format('o-W')] = ['von' => $w, 'anzahl' => 0];
    }

    $woche = 0;
    $grenze = time() - 7 * 86400;
    foreach ($alle as $a) {
        $verteilung['status'][$a['status']]++;
        foreach (array_keys($offen) as $feld) {
            $wert = $a[$feld];
            if ($wert === '') {
                $offen[$feld]++;
                continue;
            }
            // Monatsangaben älterer Formulare zählen nicht als eigener Balken.
            if (!isset($verteilung[$feld][$wert])) {
                $wert = 'andere';
            }
            $verteilung[$feld][$wert] = ($verteilung[$feld][$wert] ?? 0) + 1;
        }
        foreach ($a['wuensche'] as $k) {
            if (isset($verteilung['wuensche'][$k])) {
                $verteilung['wuensche'][$k]++;
            }
        }
        $verteilung['sprache'][$a['sprache'] === 'en' ? 'en' : 'de']++;
        if ($a['eingang_ts'] >= $grenze) {
            $woche++;
        }
        if ($a['eingang_ts'] > 0) {
            $k = (new DateTimeImmutable('@' . $a['eingang_ts']))->setTimezone($tz)->format('o-W');
            if (isset($wochen[$k])) {
                $wochen[$k]['anzahl']++;
            }
        }
    }

    return $verteilung + [
        'total' => count($alle),
        'neu' => $verteilung['status']['neu'],
        'woche' => $woche,
        'offen' => $offen,
        'wochen' => $wochen,
    ];
}

function bi_spam_anzahl(): int
{
    return (int) bi_db()->query('SELECT COUNT(*) FROM spam')->fetchColumn();
}

// --- Ändern ---------------------------------------------------------------

/** Setzt den Status für eine oder mehrere Anmeldungen. Gibt die Zahl der Änderungen zurück. */
function bi_status_setzen(array $ids, string $status, string $von): int
{
    if (!isset(BI_STATUS[$status])) {
        return 0;
    }

    $db = bi_db();
    $geaendert = 0;
    $db->beginTransaction();
    try {
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $a = bi_anmeldung($id);
            if ($a === null || $a['status'] === $status) {
                continue;
            }
            $db->prepare('INSERT INTO bi_status (email_hash, status, geaendert_at, geaendert_von) VALUES (?, ?, ?, ?)
                ON CONFLICT(email_hash) DO UPDATE SET status = excluded.status,
                    geaendert_at = excluded.geaendert_at, geaendert_von = excluded.geaendert_von')
                ->execute([$a['hash'], $status, time(), $von]);
            bi_protokoll($von, 'Status', $a['hash'], BI_STATUS[$a['status']] . ' → ' . BI_STATUS[$status]);
            $geaendert++;
        }
        $db->commit();
    } catch (Throwable $fehler) {
        $db->rollBack();
        throw $fehler;
    }
    return $geaendert;
}

function bi_notiz(int $id, string $text, string $von): bool
{
    $a = bi_anmeldung($id);
    $text = mb_substr(trim(bh_strip_control($text)), 0, BI_NOTIZ_MAX);
    if ($a === null || $text === '') {
        return false;
    }
    bi_db()->prepare('INSERT INTO bi_notizen (email_hash, text, autor, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$a['hash'], $text, $von, time()]);
    return true;
}

function bi_notiz_loeschen(int $notizId, int $id, string $von): bool
{
    $a = bi_anmeldung($id);
    if ($a === null) {
        return false;
    }
    $stmt = bi_db()->prepare('DELETE FROM bi_notizen WHERE id = ? AND email_hash = ?');
    $stmt->execute([$notizId, $a['hash']]);
    if ($stmt->rowCount() === 0) {
        return false;
    }
    bi_protokoll($von, 'Notiz gelöscht', $a['hash']);
    return true;
}

/** Notizen und Protokoll einer Anmeldung, neueste zuerst. */
function bi_verlauf(string $hash): array
{
    $db = bi_db();
    $eintraege = [];

    $stmt = $db->prepare('SELECT id, text, autor, created_at FROM bi_notizen WHERE email_hash = ?');
    $stmt->execute([$hash]);
    foreach ($stmt as $n) {
        $eintraege[] = [
            'art' => 'notiz', 'id' => (int) $n['id'], 'zeit' => (int) $n['created_at'],
            'wer' => (string) $n['autor'], 'text' => (string) $n['text'], 'aktion' => '',
        ];
    }

    $stmt = $db->prepare('SELECT id, zeit, benutzer, aktion, detail FROM bi_protokoll WHERE email_hash = ?');
    $stmt->execute([$hash]);
    foreach ($stmt as $p) {
        $eintraege[] = [
            'art' => 'protokoll', 'id' => (int) $p['id'], 'zeit' => (int) $p['zeit'],
            'wer' => (string) $p['benutzer'], 'text' => (string) $p['detail'], 'aktion' => (string) $p['aktion'],
        ];
    }

    usort($eintraege, static fn (array $x, array $y): int => [$y['zeit'], $y['id']] <=> [$x['zeit'], $x['id']]);
    return $eintraege;
}

/**
 * Löscht eine Anmeldung samt Status, Notizen und Protokollzeilen — etwa auf
 * Wunsch der Person (Recht auf Löschung). Im Protokoll bleibt nur, dass
 * gelöscht wurde, ohne Namen und ohne Hash.
 */
function bi_loeschen(int $id, string $von): bool
{
    $a = bi_anmeldung($id);
    if ($a === null) {
        return false;
    }

    $db = bi_db();
    $db->beginTransaction();
    try {
        foreach (['signups', 'bi_status', 'bi_notizen', 'bi_protokoll'] as $tabelle) {
            $db->prepare("DELETE FROM {$tabelle} WHERE email_hash = ?")->execute([$a['hash']]);
        }
        bi_protokoll($von, 'Anmeldung gelöscht', '', 'Nr. ' . $id);
        $db->commit();
    } catch (Throwable $fehler) {
        $db->rollBack();
        throw $fehler;
    }

    bh_write_list();
    return true;
}

/**
 * Legt eine Anmeldung an oder aktualisiert sie — für das Formular und für
 * die Erfassung von Hand. Gibt die Nummer und ob sie neu ist zurück.
 *
 * @return array{id: int, neu: bool, hash: string}
 */
function bi_ablegen(array $record): array
{
    $hash = bh_hash_email((string) $record['email']);
    $vorher = bi_id_zu_hash($hash);

    bi_db()->prepare('INSERT INTO signups (email_hash, payload, confirmed_at) VALUES (?, ?, 0)
        ON CONFLICT(email_hash) DO UPDATE SET payload = excluded.payload')
        ->execute([$hash, json_encode($record, JSON_UNESCAPED_UNICODE)]);

    return ['id' => $vorher > 0 ? $vorher : bi_id_zu_hash($hash), 'neu' => $vorher === 0, 'hash' => $hash];
}

/**
 * Erfassung von Hand, etwa nach einem Anruf. Dieselbe Prüfung wie das
 * Formular; das Einverständnis bestätigt, wer erfasst.
 *
 * @return array{ok: bool, fields?: array, id?: int, neu?: bool}
 */
function bi_erfassen(array $post, string $von): array
{
    $pruefung = bh_validate($post);
    if (!$pruefung['ok']) {
        return ['ok' => false, 'fields' => $pruefung['fields']];
    }

    $record = $pruefung['value'] + [
        'createdAt' => gmdate('c'),
        'quelle' => 'manuell',
        'erfasstVon' => $von,
    ];
    $ergebnis = bi_ablegen($record);
    bi_protokoll($von, $ergebnis['neu'] ? 'Von Hand erfasst' : 'Von Hand aktualisiert', $ergebnis['hash']);
    bh_write_list();

    return ['ok' => true, 'id' => $ergebnis['id'], 'neu' => $ergebnis['neu']];
}

// --- Aussortierte ---------------------------------------------------------

function bi_spam(): array
{
    $zeilen = [];
    foreach (bi_db()->query('SELECT id, payload, punkte, gruende, created_at FROM spam ORDER BY id DESC') as $z) {
        $r = json_decode((string) $z['payload'], true);
        if (!is_array($r)) {
            continue;
        }
        $zeilen[] = [
            'id' => (int) $z['id'],
            'zeit' => (int) $z['created_at'],
            'punkte' => (int) $z['punkte'],
            'gruende' => (string) $z['gruende'],
            'vorname' => (string) ($r['firstName'] ?? ''),
            'name' => (string) ($r['lastName'] ?? ''),
            'email' => (string) ($r['email'] ?? ''),
            'telefon' => (string) ($r['phone'] ?? ''),
            'bemerkung' => (string) ($r['message'] ?? ''),
        ];
    }
    return $zeilen;
}

/** Holt eine aussortierte Anmeldung in die Liste. Gibt ihre neue Nummer zurück. */
function bi_spam_uebernehmen(int $spamId, string $von): int
{
    $db = bi_db();
    $stmt = $db->prepare('SELECT payload FROM spam WHERE id = ?');
    $stmt->execute([$spamId]);
    $record = json_decode((string) ($stmt->fetchColumn() ?: ''), true);
    if (!is_array($record) || !filter_var($record['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
        return 0;
    }

    $db->beginTransaction();
    try {
        $ergebnis = bi_ablegen($record);
        $db->prepare('DELETE FROM spam WHERE id = ?')->execute([$spamId]);
        bi_protokoll($von, 'Aus der Spamabwehr übernommen', $ergebnis['hash']);
        $db->commit();
    } catch (Throwable $fehler) {
        $db->rollBack();
        throw $fehler;
    }

    bh_write_list();
    return $ergebnis['id'];
}

function bi_spam_loeschen(int $spamId, string $von): bool
{
    $stmt = bi_db()->prepare('DELETE FROM spam WHERE id = ?');
    $stmt->execute([$spamId]);
    if ($stmt->rowCount() === 0) {
        return false;
    }
    bi_protokoll($von, 'Aussortierte Anmeldung gelöscht', '', 'Nr. ' . $spamId);
    return true;
}

// --- Benutzer -------------------------------------------------------------

function bi_benutzer(): array
{
    return bi_db()->query('SELECT id, email, name, created_at, letzte_anmeldung FROM bi_benutzer ORDER BY name')->fetchAll();
}

/**
 * Legt ein Konto an und gibt das erzeugte Passwort zurück — einmal, zum
 * Weitergeben. Gespeichert wird nur sein Hash.
 *
 * @return array{ok: bool, fehler?: string, passwort?: string}
 */
function bi_benutzer_anlegen(string $name, string $email, string $von): array
{
    $name = mb_substr(trim(bh_strip_control($name)), 0, 80);
    $email = mb_strtolower(trim($email));
    if ($name === '') {
        return ['ok' => false, 'fehler' => 'Bitte einen Namen angeben.'];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'fehler' => 'Bitte eine gültige E-Mail-Adresse angeben.'];
    }

    $stmt = bi_db()->prepare('SELECT 1 FROM bi_benutzer WHERE email = ?');
    $stmt->execute([$email]);
    if ($stmt->fetchColumn() !== false) {
        return ['ok' => false, 'fehler' => 'Für diese Adresse besteht schon ein Konto.'];
    }

    $passwort = bi_passwort_erzeugen();
    bi_db()->prepare('INSERT INTO bi_benutzer (email, name, hash, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$email, $name, password_hash($passwort, PASSWORD_DEFAULT), time()]);
    bi_protokoll($von, 'Konto angelegt', '', $name);

    return ['ok' => true, 'passwort' => $passwort];
}

/** Neues Passwort für ein Konto; alle seine Sitzungen enden. */
function bi_benutzer_zuruecksetzen(int $kontoId, string $von): ?array
{
    $stmt = bi_db()->prepare('SELECT name, email FROM bi_benutzer WHERE id = ?');
    $stmt->execute([$kontoId]);
    $konto = $stmt->fetch();
    if (!is_array($konto)) {
        return null;
    }

    $passwort = bi_passwort_erzeugen();
    bi_db()->prepare('UPDATE bi_benutzer SET hash = ? WHERE id = ?')
        ->execute([password_hash($passwort, PASSWORD_DEFAULT), $kontoId]);
    bi_db()->prepare('DELETE FROM bi_sitzungen WHERE benutzer_id = ?')->execute([$kontoId]);
    bi_protokoll($von, 'Passwort zurückgesetzt', '', (string) $konto['name']);

    return ['name' => (string) $konto['name'], 'email' => (string) $konto['email'], 'passwort' => $passwort];
}

function bi_benutzer_loeschen(int $kontoId, array $sitzung): bool
{
    if ($kontoId === $sitzung['benutzer_id']) {
        return false;
    }
    $stmt = bi_db()->prepare('SELECT name FROM bi_benutzer WHERE id = ?');
    $stmt->execute([$kontoId]);
    $name = $stmt->fetchColumn();
    if ($name === false) {
        return false;
    }

    bi_db()->prepare('DELETE FROM bi_benutzer WHERE id = ?')->execute([$kontoId]);
    bi_db()->prepare('DELETE FROM bi_sitzungen WHERE benutzer_id = ?')->execute([$kontoId]);
    bi_protokoll($sitzung['name'], 'Konto gelöscht', '', (string) $name);
    return true;
}

/** Eigenes Passwort ändern. Andere Sitzungen desselben Kontos enden. */
function bi_passwort_aendern(array $sitzung, string $alt, string $neu, string $wiederholung): ?string
{
    if ($sitzung['benutzer_id'] === 0) {
        return 'Das Passwort des Hauptzugangs steht in der Serverkonfiguration.';
    }

    $stmt = bi_db()->prepare('SELECT hash FROM bi_benutzer WHERE id = ?');
    $stmt->execute([$sitzung['benutzer_id']]);
    $hash = $stmt->fetchColumn();
    if (!is_string($hash) || !password_verify($alt, $hash)) {
        return 'Das bisherige Passwort stimmt nicht.';
    }
    if (mb_strlen($neu) < BI_PASSWORT_MIN) {
        return 'Das neue Passwort braucht mindestens ' . BI_PASSWORT_MIN . ' Zeichen.';
    }
    if ($neu !== $wiederholung) {
        return 'Die beiden neuen Passwörter stimmen nicht überein.';
    }

    $db = bi_db();
    $db->prepare('UPDATE bi_benutzer SET hash = ? WHERE id = ?')
        ->execute([password_hash($neu, PASSWORD_DEFAULT), $sitzung['benutzer_id']]);
    $db->prepare('DELETE FROM bi_sitzungen WHERE benutzer_id = ? AND token_hash <> ?')
        ->execute([$sitzung['benutzer_id'], $sitzung['token_hash']]);
    bi_protokoll($sitzung['name'], 'Eigenes Passwort geändert');
    return null;
}

function bi_protokoll_liste(int $anzahl = 300): array
{
    // Haushalte der Umzugsplanung tragen «haushalt:<id>» statt eines Hashes.
    $namen = [];
    try {
        foreach (bi_db()->query('SELECT id, mieter FROM bi_haushalte') as $h) {
            $namen[(int) $h['id']] = (string) $h['mieter'];
        }
    } catch (PDOException) {
        // Tabelle noch nicht angelegt.
    }

    $stmt = bi_db()->prepare('SELECT p.zeit, p.benutzer, p.aktion, p.detail, p.email_hash, s.rowid AS id, s.payload
        FROM bi_protokoll p
        LEFT JOIN signups s ON p.email_hash <> \'\' AND s.email_hash = p.email_hash
        ORDER BY p.id DESC LIMIT ?');
    $stmt->bindValue(1, $anzahl, PDO::PARAM_INT);
    $stmt->execute();

    $zeilen = [];
    foreach ($stmt as $z) {
        $r = json_decode((string) ($z['payload'] ?? ''), true);
        $haushalt = str_starts_with((string) $z['email_hash'], 'haushalt:') ? (int) substr((string) $z['email_hash'], 9) : 0;
        $zeilen[] = [
            'zeit' => (int) $z['zeit'],
            'benutzer' => (string) $z['benutzer'],
            'aktion' => (string) $z['aktion'],
            'detail' => (string) $z['detail'],
            'id' => (int) ($z['id'] ?? 0),
            'haushalt' => isset($namen[$haushalt]) ? $haushalt : 0,
            'person' => is_array($r) ? trim(($r['firstName'] ?? '') . ' ' . ($r['lastName'] ?? '')) : ($namen[$haushalt] ?? ''),
        ];
    }
    return $zeilen;
}

// --- Export ---------------------------------------------------------------

const BI_CSV_SPALTEN = [
    'Nr.', 'Eingang', 'Vorname', 'Name', 'E-Mail', 'Telefon', 'Zimmer', 'Fläche ab (m²)',
    'Bezugstermin', 'Einstellplatz', 'Weitere Wünsche', 'Sprache', 'Status', 'Status seit',
    'Notizen', 'Quelle', 'Bemerkung',
];

/** CSV für Excel in der Schweizer Einstellung: Semikolon, BOM. */
function bi_csv(array $anmeldungen): string
{
    $h = fopen('php://temp', 'r+');
    fwrite($h, "\u{FEFF}");
    fputcsv($h, BI_CSV_SPALTEN, ';', '"', '\\');
    foreach ($anmeldungen as $a) {
        fputcsv($h, array_map('bi_csv_zelle', [
            (string) $a['id'],
            bi_zeitpunkt($a['eingang_ts']),
            $a['vorname'],
            $a['name'],
            $a['email'],
            $a['telefon'],
            $a['zimmer'],
            $a['flaeche'],
            bi_bezug_text($a['bezug']),
            bi_parkplatz_text($a['parkplatz']),
            bi_wuensche_text($a['wuensche']),
            bi_sprache_text($a['sprache']),
            BI_STATUS[$a['status']],
            bi_datum($a['status_at']),
            (string) $a['notizen'],
            $a['quelle'] === 'manuell' ? 'von Hand' : 'Formular',
            str_replace(["\r\n", "\r", "\n"], ' ', $a['bemerkung']),
        ]), ';', '"', '\\');
    }
    rewind($h);
    $csv = (string) stream_get_contents($h);
    fclose($h);
    return $csv;
}

/**
 * Formeln entschärfen: eine Zelle, die mit = + - @ beginnt, würde Excel
 * ausführen. Die Eingaben stammen aus einem öffentlichen Formular.
 */
function bi_csv_zelle(string $wert): string
{
    // Telefonnummern wie «+41 79 …» sind keine Formel und bleiben, wie sie sind.
    if (preg_match('~^[+\-]?[\d\s/().-]+$~', $wert) === 1) {
        return $wert;
    }
    return preg_match('/^[=+\-@\t\r]/', $wert) === 1 ? "'" . $wert : $wert;
}
