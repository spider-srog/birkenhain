<?php

/**
 * Baumeister — wer zur Ausschreibung der Aushub- und Baumeisterarbeiten angeschrieben
 * wurde, wer den QR-Code im Schreiben geöffnet und wer Interesse gemeldet hat.
 *
 * Jede angeschriebene Firma hat einen eigenen Code. Der QR-Code im Brief
 * führt auf `/baumeister/?c=<Code>`; die Seite zählt den Aufruf, legt den
 * Code in ein Cookie und leitet auf birkenhain.ch weiter. Dort begrüsst
 * ein Fenster die Firma mit Namen und fragt, ob sie mitrechnen will
 * (`/api/baumeister.php`). Die Antwort steht im internen Bereich.
 * `/baumeister/` selbst nimmt die Ansprechperson entgegen. Der Code steht
 * nur im QR-Code; niemand muss ihn eintippen. Wer die Adresse von Hand
 * eingibt, meldet sich ohne Zuordnung und wird im Bereich einer Firma
 * zugewiesen.
 *
 * Die Liste der Firmen kommt nie ins Repository. Sie gelangt nur über den
 * Import im internen Bereich auf den Server — wie die Umzugsplanung.
 *
 * Notizen und Verlauf nutzen `bi_notizen` und `bi_protokoll` mit dem
 * Schlüssel `baumeister:<id>`.
 */

declare(strict_types=1);

if (!defined('BIRKENHAIN_ENTRY')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/birkenhain.php';

const BB_STATUS = [
    'angeschrieben' => 'Angeschrieben',
    'interesse' => 'Interesse gemeldet',
    'unterlagen' => 'Unterlagen versendet',
    'offerte' => 'Offerte erhalten',
    'abgesagt' => 'Abgesagt',
];

const BB_KATEGORIE = [
    'A' => 'A · ganze Etappe',
    'B' => 'B · regional, Teillose',
    'C' => 'C · lokal, Kleinbauten',
    'S' => 'S · Spezialist',
    'T' => 'T · Tiefbau, Aushub',
];

/** Antwort im Begrüssungsfenster auf birkenhain.ch: «Haben Sie Interesse mitzurechnen?» */
const BB_MITRECHNEN = [
    'ja' => 'Ja',
    'nein' => 'Nein',
];

/**
 * Trägt den Code vom QR-Code auf die Seiten von birkenhain.ch. Nicht
 * HttpOnly: das Skript der statischen Seiten fragt die API nur, wenn es
 * das Cookie sieht — alle anderen Besucher lösen keine Anfrage aus.
 */
const BB_COOKIE = 'bh_baumeister';
const BB_COOKIE_TAGE = 120;

/** Ohne 0/O, 1/I und die übrigen Verwechsler — der Code wird auch abgetippt. */
const BB_CODE_ZEICHEN = 'ACDEFGHJKLMNPQRTUVWXY34679';
const BB_CODE_LAENGE = 6;

/** Höchstlängen der Felder im öffentlichen Formular. */
const BB_LIMITS = [
    'firma' => 160,
    'ansprechperson' => 120,
    'funktion' => 120,
    'email' => 254,
    'telefon' => 40,
    'bemerkung' => 2000,
];

/** Spalten der Importdatei, in dieser Reihenfolge. `code` und `firma` sind Pflicht. */
const BB_IMPORT_SPALTEN = ['code', 'firma', 'zusatz', 'strasse', 'plz', 'ort', 'kategorie', 'telefon', 'web', 'brief_am'];

function bb_db(): PDO
{
    static $bereit = false;
    $db = bh_db();
    if ($bereit) {
        return $db;
    }

    $db->exec("CREATE TABLE IF NOT EXISTS bi_bm_firmen (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        code TEXT NOT NULL UNIQUE,
        firma TEXT NOT NULL,
        zusatz TEXT NOT NULL DEFAULT '',
        strasse TEXT NOT NULL DEFAULT '',
        plz TEXT NOT NULL DEFAULT '',
        ort TEXT NOT NULL DEFAULT '',
        kategorie TEXT NOT NULL DEFAULT '',
        telefon TEXT NOT NULL DEFAULT '',
        web TEXT NOT NULL DEFAULT '',
        brief_am TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'angeschrieben',
        aufrufe INTEGER NOT NULL DEFAULT 0,
        erster_aufruf INTEGER NOT NULL DEFAULT 0,
        letzter_aufruf INTEGER NOT NULL DEFAULT 0,
        importiert_at INTEGER NOT NULL DEFAULT 0,
        geaendert_at INTEGER NOT NULL DEFAULT 0,
        geaendert_von TEXT NOT NULL DEFAULT ''
    )");
    // Meldungen bleiben auch ohne Zuordnung stehen: wer den Code nicht
    // eintippt, landet unter «ohne Zuordnung» und wird von Hand zugewiesen.
    $db->exec("CREATE TABLE IF NOT EXISTS bi_bm_meldungen (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        firma_id INTEGER,
        code TEXT NOT NULL DEFAULT '',
        firma TEXT NOT NULL,
        ansprechperson TEXT NOT NULL,
        funktion TEXT NOT NULL DEFAULT '',
        email TEXT NOT NULL,
        telefon TEXT NOT NULL DEFAULT '',
        bemerkung TEXT NOT NULL DEFAULT '',
        created_at INTEGER NOT NULL
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS bi_bm_meldungen_firma ON bi_bm_meldungen (firma_id)');

    // Spalten, die nach dem ersten Import dazukamen. Zwei Anfragen können
    // gleichzeitig hier ankommen; die zweite scheitert dann am Duplikat.
    $spalten = array_column($db->query('PRAGMA table_info(bi_bm_firmen)')->fetchAll(), 'name');
    foreach (['mitrechnen' => "TEXT NOT NULL DEFAULT ''", 'mitrechnen_am' => 'INTEGER NOT NULL DEFAULT 0'] as $spalte => $typ) {
        if (!in_array($spalte, $spalten, true)) {
            try {
                $db->exec("ALTER TABLE bi_bm_firmen ADD COLUMN $spalte $typ");
            } catch (PDOException $fehler) {
                if (!str_contains($fehler->getMessage(), 'duplicate column')) {
                    throw $fehler;
                }
            }
        }
    }

    $bereit = true;
    return $db;
}

function bb_schluessel(int $id): string
{
    return 'baumeister:' . $id;
}

/** Grossbuchstaben, ohne Leerzeichen und Striche. Leer, wenn es kein Code sein kann. */
function bb_code_normalisieren(string $eingabe): string
{
    $code = strtoupper(preg_replace('/[\s\-_.]+/', '', $eingabe) ?? '');
    $erlaubt = preg_quote(BB_CODE_ZEICHEN, '/');
    return preg_match('/^[' . $erlaubt . ']{' . BB_CODE_LAENGE . '}$/', $code) === 1 ? $code : '';
}

function bb_normalisieren(array $z): array
{
    foreach (['id', 'aufrufe', 'erster_aufruf', 'letzter_aufruf', 'importiert_at', 'geaendert_at', 'mitrechnen_am'] as $k) {
        $z[$k] = (int) ($z[$k] ?? 0);
    }
    if (!isset(BB_MITRECHNEN[$z['mitrechnen'] ?? ''])) {
        $z['mitrechnen'] = '';
    }
    if (!isset(BB_STATUS[$z['status']])) {
        $z['status'] = 'angeschrieben';
    }
    return $z;
}

function bb_firmen(): array
{
    $stmt = bb_db()->query('SELECT * FROM bi_bm_firmen ORDER BY kategorie, firma COLLATE NOCASE');
    return array_map('bb_normalisieren', $stmt->fetchAll());
}

function bb_firma(int $id): ?array
{
    $stmt = bb_db()->prepare('SELECT * FROM bi_bm_firmen WHERE id = ?');
    $stmt->execute([$id]);
    $z = $stmt->fetch();
    return is_array($z) ? bb_normalisieren($z) : null;
}

function bb_firma_nach_code(string $code): ?array
{
    $code = bb_code_normalisieren($code);
    if ($code === '') {
        return null;
    }
    $stmt = bb_db()->prepare('SELECT * FROM bi_bm_firmen WHERE code = ?');
    $stmt->execute([$code]);
    $z = $stmt->fetch();
    return is_array($z) ? bb_normalisieren($z) : null;
}

function bb_adresse(array $f): string
{
    return implode(', ', array_filter([$f['strasse'], trim($f['plz'] . ' ' . $f['ort'])]));
}

/** Der Link im QR-Code. */
function bb_link(string $code): string
{
    return bh_origin() . '/baumeister/?c=' . rawurlencode($code);
}

// --- Öffentliche Seite ------------------------------------------------------

function bb_https(): bool
{
    return (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/** Legt den Code der Firma ab, damit birkenhain.ch sie begrüssen kann. */
function bb_cookie_setzen(string $code): void
{
    setcookie(BB_COOKIE, $code, [
        'expires' => time() + BB_COOKIE_TAGE * 86400,
        'path' => '/',
        'secure' => bb_https(),
        'httponly' => false,
        'samesite' => 'Lax',
    ]);
}

function bb_firma_aus_cookie(): ?array
{
    $roh = is_string($_COOKIE[BB_COOKIE] ?? null) ? $_COOKIE[BB_COOKIE] : '';
    return $roh !== '' ? bb_firma_nach_code($roh) : null;
}

/**
 * Antwort aus dem Begrüssungsfenster. Die letzte gilt; jede Änderung
 * steht im Verlauf. Der Status folgt, solange ihn niemand weiter gesetzt
 * hat: Ja macht aus «angeschrieben» oder «abgesagt» ein «Interesse
 * gemeldet», Nein aus «angeschrieben» oder «Interesse gemeldet» ein
 * «Abgesagt». «Unterlagen versendet» und «Offerte erhalten» bleiben.
 *
 * Gibt false zurück, wenn die Antwort ungültig ist oder schon so stand.
 */
function bb_mitrechnen(array $firma, string $antwort): bool
{
    if (!isset(BB_MITRECHNEN[$antwort]) || $firma['mitrechnen'] === $antwort) {
        return false;
    }
    $neu = match (true) {
        $antwort === 'ja' && in_array($firma['status'], ['angeschrieben', 'abgesagt'], true) => 'interesse',
        $antwort === 'nein' && in_array($firma['status'], ['angeschrieben', 'interesse'], true) => 'abgesagt',
        default => null,
    };

    $db = bb_db();
    $jetzt = time();
    $db->beginTransaction();
    try {
        $db->prepare('UPDATE bi_bm_firmen SET mitrechnen = ?, mitrechnen_am = ? WHERE id = ?')
            ->execute([$antwort, $jetzt, $firma['id']]);
        if ($neu !== null) {
            $db->prepare("UPDATE bi_bm_firmen SET status = ?, geaendert_at = ?, geaendert_von = 'Website' WHERE id = ?")
                ->execute([$neu, $jetzt, $firma['id']]);
        }
        bb_protokoll('Website', 'Mitrechnen: ' . BB_MITRECHNEN[$antwort], bb_schluessel($firma['id']),
            $neu !== null ? 'Status ' . BB_STATUS[$firma['status']] . ' → ' . BB_STATUS[$neu] : '');
        $db->commit();
    } catch (Throwable $fehler) {
        $db->rollBack();
        throw $fehler;
    }
    return true;
}

/**
 * Zählt einen Aufruf über den QR-Code. Keine IP — nur Anzahl und
 * Zeitpunkt. Gibt true zurück, wenn es der erste Aufruf dieser Firma war.
 */
function bb_aufruf(array $firma): bool
{
    $jetzt = time();
    $stmt = bb_db()->prepare('UPDATE bi_bm_firmen SET aufrufe = aufrufe + 1,
        erster_aufruf = CASE WHEN erster_aufruf = 0 THEN ? ELSE erster_aufruf END,
        letzter_aufruf = ? WHERE id = ? AND erster_aufruf = 0');
    $stmt->execute([$jetzt, $jetzt, $firma['id']]);
    if ($stmt->rowCount() > 0) {
        bb_protokoll('Website', 'QR-Code erstmals geöffnet', bb_schluessel($firma['id']));
        return true;
    }
    bb_db()->prepare('UPDATE bi_bm_firmen SET aufrufe = aufrufe + 1, letzter_aufruf = ? WHERE id = ?')
        ->execute([$jetzt, $firma['id']]);
    return false;
}

/**
 * Prüft die Interessensmeldung. Verbindlich ist diese Prüfung, nicht die
 * im Browser.
 *
 * @return array{ok: bool, fields: array<string, string>, value: array<string, string>}
 */
function bb_validieren(array $post): array
{
    $value = [];
    foreach (BB_LIMITS as $feld => $max) {
        $value[$feld] = bh_field($post, $feld, $max);
        if ($feld !== 'bemerkung') {
            $value[$feld] = preg_replace('/\s+/u', ' ', $value[$feld]) ?? '';
        }
    }
    $value['code'] = bb_code_normalisieren(is_string($post['code'] ?? null) ? $post['code'] : '');

    $fields = [];
    if ($value['firma'] === '') {
        $fields['firma'] = 'Bitte die Firma angeben.';
    }
    if ($value['ansprechperson'] === '') {
        $fields['ansprechperson'] = 'Bitte eine Ansprechperson angeben.';
    }
    if ($value['email'] === '' || filter_var($value['email'], FILTER_VALIDATE_EMAIL) === false) {
        $fields['email'] = 'Bitte eine gültige E-Mail-Adresse angeben.';
    }
    foreach (['firma' => 'Firma', 'ansprechperson' => 'Ansprechperson', 'funktion' => 'Funktion', 'telefon' => 'Telefon'] as $feld => $titel) {
        if (preg_match('~https?://|www\.|\[url~i', $value[$feld]) === 1) {
            $fields[$feld] = 'Bitte ohne Link.';
        }
    }

    return ['ok' => $fields === [], 'fields' => $fields, 'value' => $value];
}

/**
 * Legt eine Interessensmeldung ab. Ist der Code bekannt, wird sie der
 * Firma zugeordnet und deren Status von «Angeschrieben» auf «Interesse
 * gemeldet» gesetzt — ein späterer Status bleibt.
 *
 * @return array{id: int, firma: ?array}
 */
function bb_meldung_ablegen(array $value): array
{
    $db = bb_db();
    $firma = $value['code'] !== '' ? bb_firma_nach_code($value['code']) : null;
    $jetzt = time();

    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO bi_bm_meldungen (firma_id, code, firma, ansprechperson, funktion, email, telefon, bemerkung, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $firma['id'] ?? null, $value['code'], $value['firma'], $value['ansprechperson'], $value['funktion'],
                $value['email'], $value['telefon'], $value['bemerkung'], $jetzt,
            ]);
        $id = (int) $db->lastInsertId();
        if ($firma !== null) {
            bb_protokoll('Website', 'Interesse gemeldet', bb_schluessel($firma['id']), $value['ansprechperson'] . ', ' . $value['email']);
            if ($firma['status'] === 'angeschrieben') {
                $db->prepare("UPDATE bi_bm_firmen SET status = 'interesse', geaendert_at = ?, geaendert_von = 'Website' WHERE id = ?")
                    ->execute([$jetzt, $firma['id']]);
            }
        }
        $db->commit();
    } catch (Throwable $fehler) {
        $db->rollBack();
        throw $fehler;
    }

    return ['id' => $id, 'firma' => $firma];
}

/**
 * Protokollzeile, auch ohne geladenen internen Bereich. Die Tabelle legt
 * `bi_db()` an; die öffentliche Seite braucht sie, bevor je jemand im
 * Bereich war.
 */
function bb_protokoll(string $benutzer, string $aktion, string $schluessel = '', string $detail = ''): void
{
    $db = bb_db();
    $db->exec("CREATE TABLE IF NOT EXISTS bi_protokoll (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        zeit INTEGER NOT NULL,
        benutzer TEXT NOT NULL,
        aktion TEXT NOT NULL,
        email_hash TEXT NOT NULL DEFAULT '',
        detail TEXT NOT NULL DEFAULT ''
    )");
    $db->prepare('INSERT INTO bi_protokoll (zeit, benutzer, aktion, email_hash, detail) VALUES (?, ?, ?, ?, ?)')
        ->execute([time(), $benutzer, $aktion, $schluessel, $detail]);
}

// --- Interner Bereich ---------------------------------------------------------

/** @return array<int, list<array>> Meldungen je Firma, neueste zuerst; Schlüssel 0 = ohne Zuordnung. */
function bb_meldungen(): array
{
    $alle = [];
    foreach (bb_db()->query('SELECT * FROM bi_bm_meldungen ORDER BY created_at DESC, id DESC') as $m) {
        $m['id'] = (int) $m['id'];
        $m['created_at'] = (int) $m['created_at'];
        $m['firma_id'] = $m['firma_id'] === null ? 0 : (int) $m['firma_id'];
        $alle[$m['firma_id']][] = $m;
    }
    return $alle;
}

function bb_filter(array $q): array
{
    $s = static fn (string $k): string => is_string($q[$k] ?? null) ? trim($q[$k]) : '';
    $status = $s('status');
    $kategorie = $s('kategorie');
    $merkmal = $s('merkmal');
    return [
        'q' => mb_substr($s('q'), 0, 100),
        'status' => isset(BB_STATUS[$status]) || $status === 'aktiv' ? $status : '',
        'kategorie' => isset(BB_KATEGORIE[$kategorie]) ? $kategorie : '',
        'merkmal' => in_array($merkmal, ['geoeffnet', 'nicht_geoeffnet', 'gemeldet', 'mitrechnen_ja', 'mitrechnen_nein', 'ohne_antwort'], true) ? $merkmal : '',
    ];
}

function bb_filter_query(array $f): string
{
    return http_build_query(['seite' => 'baumeister'] + array_filter($f, static fn (string $v): bool => $v !== ''));
}

function bb_filtern(array $alle, array $f, array $meldungen): array
{
    return array_values(array_filter($alle, static function (array $x) use ($f, $meldungen): bool {
        if ($f['status'] === 'aktiv' && in_array($x['status'], ['abgesagt'], true)) {
            return false;
        }
        if ($f['status'] !== '' && $f['status'] !== 'aktiv' && $x['status'] !== $f['status']) {
            return false;
        }
        if ($f['kategorie'] !== '' && $x['kategorie'] !== $f['kategorie']) {
            return false;
        }
        if ($f['merkmal'] === 'geoeffnet' && $x['aufrufe'] === 0) {
            return false;
        }
        if ($f['merkmal'] === 'nicht_geoeffnet' && $x['aufrufe'] > 0) {
            return false;
        }
        if ($f['merkmal'] === 'gemeldet' && !isset($meldungen[$x['id']])) {
            return false;
        }
        if ($f['merkmal'] === 'mitrechnen_ja' && $x['mitrechnen'] !== 'ja') {
            return false;
        }
        if ($f['merkmal'] === 'mitrechnen_nein' && $x['mitrechnen'] !== 'nein') {
            return false;
        }
        if ($f['merkmal'] === 'ohne_antwort' && ($x['mitrechnen'] !== '' || $x['aufrufe'] === 0)) {
            return false;
        }
        if ($f['q'] !== '') {
            $heu = mb_strtolower(implode(' ', [$x['firma'], $x['zusatz'], $x['ort'], $x['code'], $x['telefon']]));
            foreach ($meldungen[$x['id']] ?? [] as $m) {
                $heu .= ' ' . mb_strtolower($m['ansprechperson'] . ' ' . $m['email']);
            }
            if (!str_contains($heu, mb_strtolower($f['q']))) {
                return false;
            }
        }
        return true;
    }));
}

function bb_kennzahlen(array $alle, array $meldungen): array
{
    $kz = ['firmen' => count($alle), 'geoeffnet' => 0, 'gemeldet' => 0, 'offerte' => 0, 'abgesagt' => 0, 'ohne' => count($meldungen[0] ?? []), 'ja' => 0, 'nein' => 0];
    foreach ($alle as $x) {
        $kz['ja'] += $x['mitrechnen'] === 'ja' ? 1 : 0;
        $kz['nein'] += $x['mitrechnen'] === 'nein' ? 1 : 0;
        $kz['geoeffnet'] += $x['aufrufe'] > 0 ? 1 : 0;
        $kz['gemeldet'] += isset($meldungen[$x['id']]) ? 1 : 0;
        $kz['offerte'] += $x['status'] === 'offerte' ? 1 : 0;
        $kz['abgesagt'] += $x['status'] === 'abgesagt' ? 1 : 0;
    }
    return $kz;
}

function bb_status_setzen(int $id, string $status, string $von): bool
{
    $f = bb_firma($id);
    if ($f === null || !isset(BB_STATUS[$status]) || $f['status'] === $status) {
        return false;
    }
    bb_db()->prepare('UPDATE bi_bm_firmen SET status = ?, geaendert_at = ?, geaendert_von = ? WHERE id = ?')
        ->execute([$status, time(), $von, $id]);
    bi_protokoll($von, 'Status', bb_schluessel($id), BB_STATUS[$f['status']] . ' → ' . BB_STATUS[$status]);
    return true;
}

function bb_notiz(int $id, string $text, string $von): bool
{
    $text = mb_substr(trim(bh_strip_control($text)), 0, BI_NOTIZ_MAX);
    if ($text === '' || bb_firma($id) === null) {
        return false;
    }
    bi_db()->prepare('INSERT INTO bi_notizen (email_hash, text, autor, created_at) VALUES (?, ?, ?, ?)')
        ->execute([bb_schluessel($id), $text, $von, time()]);
    return true;
}

function bb_notiz_loeschen(int $notizId, int $id, string $von): bool
{
    $stmt = bi_db()->prepare('DELETE FROM bi_notizen WHERE id = ? AND email_hash = ?');
    $stmt->execute([$notizId, bb_schluessel($id)]);
    if ($stmt->rowCount() === 0) {
        return false;
    }
    bi_protokoll($von, 'Notiz gelöscht', bb_schluessel($id));
    return true;
}

/** Weist eine Meldung ohne Code einer Firma zu. */
function bb_meldung_zuordnen(int $meldungId, int $firmaId, string $von): bool
{
    $f = bb_firma($firmaId);
    if ($f === null) {
        return false;
    }
    $db = bb_db();
    $stmt = $db->prepare('UPDATE bi_bm_meldungen SET firma_id = ? WHERE id = ? AND firma_id IS NULL');
    $stmt->execute([$firmaId, $meldungId]);
    if ($stmt->rowCount() === 0) {
        return false;
    }
    bi_protokoll($von, 'Meldung zugeordnet', bb_schluessel($firmaId), 'Nr. ' . $meldungId);
    if ($f['status'] === 'angeschrieben') {
        bb_status_setzen($firmaId, 'interesse', $von);
    }
    return true;
}

function bb_meldung_loeschen(int $meldungId, string $von): bool
{
    $stmt = bb_db()->prepare('DELETE FROM bi_bm_meldungen WHERE id = ?');
    $stmt->execute([$meldungId]);
    if ($stmt->rowCount() === 0) {
        return false;
    }
    bi_protokoll($von, 'Baumeister-Meldung gelöscht', '', 'Nr. ' . $meldungId);
    return true;
}

/**
 * Liest die Firmenliste (CSV, Semikolon oder Komma, Kopfzeile mit den
 * Spaltennamen aus BB_IMPORT_SPALTEN). Bestehende Codes werden in den
 * Stammdaten nachgeführt; Status, Aufrufe, Meldungen und Notizen bleiben.
 * Firmen, die im Import fehlen, bleiben ebenfalls.
 *
 * @return array{ok: bool, fehler?: string, neu?: int, aktualisiert?: int, uebersprungen?: list<string>}
 */
function bb_import(string $csv, string $von): array
{
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', trim($csv)) ?? '';
    $zeilen = preg_split('/\r\n|\r|\n/', $csv) ?: [];
    if (count($zeilen) < 2) {
        return ['ok' => false, 'fehler' => 'Leer: erwartet wird eine Kopfzeile und mindestens eine Firma.'];
    }
    $trenner = substr_count($zeilen[0], ';') >= substr_count($zeilen[0], ',') ? ';' : ',';
    $kopf = array_map(static fn (string $s): string => mb_strtolower(trim($s)), str_getcsv($zeilen[0], $trenner, '"', '\\'));
    if (!in_array('code', $kopf, true) || !in_array('firma', $kopf, true)) {
        return ['ok' => false, 'fehler' => 'Die Kopfzeile braucht mindestens die Spalten «code» und «firma». Möglich: ' . implode(', ', BB_IMPORT_SPALTEN) . '.'];
    }

    $s = static fn (mixed $v, int $max = 200): string => is_scalar($v) ? mb_substr(trim(bh_strip_control((string) $v)), 0, $max) : '';
    $db = bb_db();
    $jetzt = time();
    $neu = 0;
    $aktualisiert = 0;
    $uebersprungen = [];

    $db->beginTransaction();
    try {
        foreach (array_slice($zeilen, 1) as $nr => $zeile) {
            if (trim($zeile) === '') {
                continue;
            }
            $felder = str_getcsv($zeile, $trenner, '"', '\\');
            $z = [];
            foreach ($kopf as $i => $name) {
                if (in_array($name, BB_IMPORT_SPALTEN, true)) {
                    $z[$name] = $s($felder[$i] ?? '');
                }
            }
            $code = bb_code_normalisieren($z['code'] ?? '');
            if ($code === '' || ($z['firma'] ?? '') === '') {
                $uebersprungen[] = 'Zeile ' . ($nr + 2);
                continue;
            }
            $werte = [];
            foreach (array_diff(BB_IMPORT_SPALTEN, ['code']) as $k) {
                $werte[$k] = $z[$k] ?? '';
            }
            $werte['kategorie'] = isset(BB_KATEGORIE[strtoupper($werte['kategorie'])]) ? strtoupper($werte['kategorie']) : '';
            $werte['brief_am'] = bb_datum_iso($werte['brief_am']);

            $stmt = $db->prepare('SELECT id FROM bi_bm_firmen WHERE code = ?');
            $stmt->execute([$code]);
            $id = $stmt->fetchColumn();
            $spalten = array_keys($werte);
            if ($id === false) {
                $db->prepare('INSERT INTO bi_bm_firmen (code, ' . implode(', ', $spalten) . ', importiert_at)
                    VALUES (?' . str_repeat(', ?', count($spalten)) . ', ?)')
                    ->execute([$code, ...array_values($werte), $jetzt]);
                bi_protokoll($von, 'Baumeister importiert', bb_schluessel((int) $db->lastInsertId()));
                $neu++;
                continue;
            }
            $db->prepare('UPDATE bi_bm_firmen SET ' . implode(', ', array_map(static fn (string $k): string => $k . ' = ?', $spalten)) . ', importiert_at = ? WHERE id = ?')
                ->execute([...array_values($werte), $jetzt, $id]);
            $aktualisiert++;
        }
        bi_protokoll($von, 'Baumeister importiert', '', "{$neu} neu, {$aktualisiert} nachgeführt" . ($uebersprungen !== [] ? ', ' . count($uebersprungen) . ' übersprungen' : ''));
        $db->commit();
    } catch (Throwable $fehler) {
        $db->rollBack();
        throw $fehler;
    }

    return ['ok' => true, 'neu' => $neu, 'aktualisiert' => $aktualisiert, 'uebersprungen' => $uebersprungen];
}

/** TT.MM.JJJJ oder JJJJ-MM-TT nach ISO; sonst leer. */
function bb_datum_iso(string $wert): string
{
    $wert = trim($wert);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $wert, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return $wert;
    }
    if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $wert, $m) === 1 && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }
    return '';
}

/** «17. Dezember 2026» — für Fliesstext, wie im Brief. */
function bb_datum_lang(string $iso): string
{
    static $monate = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) === 1 ? (int) $m[3] . '. ' . $monate[(int) $m[2] - 1] . ' ' . $m[1] : '';
}

function bb_datum_ch(string $iso): string
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) === 1 ? $m[3] . '.' . $m[2] . '.' . $m[1] : '';
}

const BB_CSV_SPALTEN = [
    'Code', 'Firma', 'Zusatz', 'Strasse', 'PLZ', 'Ort', 'Kategorie', 'Telefon', 'Web', 'Brief am', 'Status',
    'QR geöffnet', 'Erster Aufruf', 'Letzter Aufruf', 'Mitrechnen', 'Antwort am', 'Ansprechperson', 'Funktion', 'E-Mail', 'Telefon Meldung', 'Gemeldet am', 'Bemerkung',
];

function bb_csv(array $firmen, array $meldungen): string
{
    $h = fopen('php://temp', 'r+');
    fwrite($h, "\u{FEFF}");
    fputcsv($h, BB_CSV_SPALTEN, ';', '"', '\\');
    foreach ($firmen as $x) {
        $m = $meldungen[$x['id']][0] ?? null;
        fputcsv($h, array_map('bi_csv_zelle', [
            $x['code'], $x['firma'], $x['zusatz'], $x['strasse'], $x['plz'], $x['ort'], $x['kategorie'], $x['telefon'], $x['web'],
            bb_datum_ch($x['brief_am']), BB_STATUS[$x['status']], (string) $x['aufrufe'],
            $x['erster_aufruf'] > 0 ? bi_zeitpunkt($x['erster_aufruf']) : '', $x['letzter_aufruf'] > 0 ? bi_zeitpunkt($x['letzter_aufruf']) : '',
            BB_MITRECHNEN[$x['mitrechnen']] ?? '', $x['mitrechnen_am'] > 0 ? bi_zeitpunkt($x['mitrechnen_am']) : '',
            $m['ansprechperson'] ?? '', $m['funktion'] ?? '', $m['email'] ?? '', $m['telefon'] ?? '',
            $m !== null ? bi_zeitpunkt($m['created_at']) : '', str_replace(["\r\n", "\r", "\n"], ' ', $m['bemerkung'] ?? ''),
        ]), ';', '"', '\\');
    }
    rewind($h);
    $csv = (string) stream_get_contents($h);
    fclose($h);
    return $csv;
}
