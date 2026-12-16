<?php

/**
 * Umzugsplanung für die Häuser, die dem Neubau weichen.
 *
 * Zwei Listen:
 *
 * - **Haushalte** — wer heute in den Abbruchhäusern wohnt (Liegenschaft
 *   1006 Islerenstrasse und Islerenstrasse 18/20). Stammdaten aus dem
 *   Import, ergänzt im Bereich: Haushalt, Kinder, Bemerkungen, und vor
 *   allem wohin der Haushalt zieht.
 * - **Zielwohnungen** — die Wohnungen der übrigen Liegenschaften der
 *   Real North AG mit ihrem Belegungsstand laut GaraioREM.
 *
 * Die Personendaten kommen nie ins Repository. Sie gelangen nur über den
 * Import im Bereich selbst in die Datenbank auf dem Server.
 *
 * Notizen und Verlauf nutzen die Tabellen `bi_notizen` und `bi_protokoll`
 * mit dem Schlüssel `haushalt:<id>` statt eines E-Mail-Hashes.
 */

declare(strict_types=1);

if (!defined('BIRKENHAIN_ENTRY')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/intern.php';

/**
 * Voraussichtlicher Abbruch, solange im Bereich nichts anderes eingetragen
 * ist. Dient nur dazu, Verträge und Wohnungen zu markieren, die vorher
 * auslaufen oder frei werden; eingestellt wird er auf der Seite «Umzug».
 */
const BU_ABBRUCH_STANDARD = '2030-12-31';

const BU_STATUS = [
    'offen' => 'Offen',
    'gespraech' => 'Im Gespräch',
    'angebot' => 'Angebot gemacht',
    'zugesagt' => 'Zugesagt',
    'umgezogen' => 'Umgezogen',
    'eigene' => 'Eigene Lösung',
];

const BU_ZIEL = [
    'wohnung' => 'Wohnung der Real North AG',
    'birkenhain' => 'Im Birkenhain (Neubau)',
    'extern' => 'Ausserhalb',
];

const BU_WOHNUNG_STATUS = [
    'leer' => 'leer',
    'gekuendigt' => 'gekündigt',
    'befristet' => 'befristet',
    'vermietet_ab' => 'neu vermietet',
    'belegt' => 'belegt',
];

/** Felder, die der Import immer nachführt: sie stammen aus der Bewirtschaftung. */
const BU_QUELLFELDER = [
    'liegenschaft', 'verwaltung', 'adresse', 'geschoss', 'wohnung', 'zimmer', 'flaeche', 'miete',
    'personen_vertrag', 'nebenobjekte', 'gekuendigt_per',
];

/** Felder, die der Import nur füllt, solange sie leer sind — danach gilt, was im Bereich steht. */
const BU_ERGAENZFELDER = ['mieter', 'weitere', 'telefon', 'email', 'mieter_seit', 'befristet_bis', 'hinweis'];

/** Was im Bereich bearbeitet wird. */
const BU_BEARBEITBAR = [
    'mieter', 'weitere', 'telefon', 'email', 'mieter_seit', 'befristet_bis',
    'erwachsene', 'kinder', 'einwendung', 'bemerkung',
    'status', 'ziel_art', 'ziel_wohnung_id', 'ziel_text', 'umzug_per',
];

function bu_db(): PDO
{
    static $bereit = false;
    $db = bi_db();
    if ($bereit) {
        return $db;
    }

    $db->exec("CREATE TABLE IF NOT EXISTS bi_haushalte (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        schluessel TEXT NOT NULL UNIQUE,
        liegenschaft TEXT NOT NULL DEFAULT '',
        verwaltung TEXT NOT NULL DEFAULT '',
        adresse TEXT NOT NULL DEFAULT '',
        geschoss TEXT NOT NULL DEFAULT '',
        wohnung TEXT NOT NULL DEFAULT '',
        zimmer TEXT NOT NULL DEFAULT '',
        flaeche TEXT NOT NULL DEFAULT '',
        miete TEXT NOT NULL DEFAULT '',
        mieter TEXT NOT NULL DEFAULT '',
        weitere TEXT NOT NULL DEFAULT '',
        personen_vertrag TEXT NOT NULL DEFAULT '',
        telefon TEXT NOT NULL DEFAULT '',
        email TEXT NOT NULL DEFAULT '',
        mieter_seit TEXT NOT NULL DEFAULT '',
        befristet_bis TEXT NOT NULL DEFAULT '',
        gekuendigt_per TEXT NOT NULL DEFAULT '',
        nebenobjekte TEXT NOT NULL DEFAULT '',
        einwendung INTEGER,
        hinweis TEXT NOT NULL DEFAULT '',
        erwachsene INTEGER,
        kinder TEXT NOT NULL DEFAULT '',
        bemerkung TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'offen',
        ziel_art TEXT NOT NULL DEFAULT '',
        ziel_wohnung_id INTEGER,
        ziel_text TEXT NOT NULL DEFAULT '',
        umzug_per TEXT NOT NULL DEFAULT '',
        importiert_at INTEGER NOT NULL DEFAULT 0,
        geaendert_at INTEGER NOT NULL DEFAULT 0,
        geaendert_von TEXT NOT NULL DEFAULT ''
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS bi_zielwohnungen (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        schluessel TEXT NOT NULL UNIQUE,
        liegenschaft TEXT NOT NULL DEFAULT '',
        adresse TEXT NOT NULL DEFAULT '',
        geschoss TEXT NOT NULL DEFAULT '',
        objektart TEXT NOT NULL DEFAULT '',
        zimmer TEXT NOT NULL DEFAULT '',
        flaeche TEXT NOT NULL DEFAULT '',
        miete TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT '',
        frei_ab TEXT NOT NULL DEFAULT '',
        belegt_seit TEXT NOT NULL DEFAULT '',
        importiert_at INTEGER NOT NULL DEFAULT 0
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS bi_einstellungen (
        schluessel TEXT PRIMARY KEY,
        wert TEXT NOT NULL,
        geaendert_at INTEGER NOT NULL,
        geaendert_von TEXT NOT NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS bi_importe (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        zeit INTEGER NOT NULL,
        benutzer TEXT NOT NULL,
        stand TEXT NOT NULL DEFAULT '',
        quelle TEXT NOT NULL DEFAULT '',
        haushalte_neu INTEGER NOT NULL DEFAULT 0,
        haushalte_aktualisiert INTEGER NOT NULL DEFAULT 0,
        wohnungen INTEGER NOT NULL DEFAULT 0
    )");

    $bereit = true;
    return $db;
}

/** Voraussichtlicher Abbruch als ISO-Datum. */
function bu_abbruch(): string
{
    static $wert = null;
    if ($wert === null) {
        $stmt = bu_db()->prepare('SELECT wert FROM bi_einstellungen WHERE schluessel = ?');
        $stmt->execute(['abbruch']);
        $gespeichert = $stmt->fetchColumn();
        $wert = is_string($gespeichert) && bu_datum_iso($gespeichert) !== '' ? $gespeichert : BU_ABBRUCH_STANDARD;
    }
    return $wert;
}

/** Setzt den voraussichtlichen Abbruch. Gibt einen Fehlertext zurück oder null. */
function bu_abbruch_setzen(string $eingabe, string $von): ?string
{
    $iso = bu_datum_iso($eingabe);
    if ($iso === '') {
        return 'Datum als TT.MM.JJJJ angeben.';
    }
    $alt = bu_abbruch();
    if ($iso === $alt) {
        return null;
    }
    bu_db()->prepare('INSERT INTO bi_einstellungen (schluessel, wert, geaendert_at, geaendert_von) VALUES (?, ?, ?, ?)
        ON CONFLICT(schluessel) DO UPDATE SET wert = excluded.wert, geaendert_at = excluded.geaendert_at, geaendert_von = excluded.geaendert_von')
        ->execute(['abbruch', $iso, time(), $von]);
    bi_protokoll($von, 'Abbruchtermin geändert', '', bu_datum_ch($alt) . ' → ' . bu_datum_ch($iso));
    return null;
}

function bu_schluessel(int $id): string
{
    return 'haushalt:' . $id;
}

// --- Hilfen ---------------------------------------------------------------

function bu_jahr(): int
{
    return (int) (new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))->format('Y');
}

/** ISO-Datum (JJJJ-MM-TT) oder leer. Nimmt auch 31.03.2029. */
function bu_datum_iso(string $wert): string
{
    $wert = trim($wert);
    if ($wert === '') {
        return '';
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $wert, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return $wert;
    }
    if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $wert, $m) === 1 && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }
    return '';
}

function bu_datum_ch(string $iso): string
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) === 1 ? $m[3] . '.' . $m[2] . '.' . $m[1] : $iso;
}

/**
 * Kinder als Geburtsjahre. Eingabe mit Komma, Jahre oder Alter gemischt:
 * «2015, 9» wird zu 2015 und dem Jahr von heute minus neun. Gespeichert
 * werden Jahre, damit das Alter in drei Jahren noch stimmt.
 *
 * @return list<int>
 */
function bu_kinder_jahre(string $eingabe): array
{
    $jahr = bu_jahr();
    $jahre = [];
    foreach (preg_split('/[\s,;\/]+/', trim($eingabe)) ?: [] as $teil) {
        if ($teil === '' || preg_match('/^\d{1,4}$/', $teil) !== 1) {
            continue;
        }
        $n = (int) $teil;
        if ($n >= 1900 && $n <= $jahr + 1) {
            $jahre[] = $n;
        } elseif ($n <= 30) {
            $jahre[] = $jahr - $n;
        }
    }
    rsort($jahre);
    return $jahre;
}

/** @return list<int> Alter heute, jüngstes zuerst */
function bu_kinder_alter(string $gespeichert): array
{
    $jahr = bu_jahr();
    return array_map(static fn (int $j): int => max(0, $jahr - $j), bu_kinder_jahre($gespeichert));
}

/** «2 Erwachsene, 2 Kinder (4, 9)» oder leer, wenn nichts erfasst. */
function bu_haushalt_text(array $h): string
{
    $teile = [];
    if ($h['erwachsene'] !== null) {
        $teile[] = $h['erwachsene'] . ($h['erwachsene'] === 1 ? ' Erwachsene/r' : ' Erwachsene');
    }
    $alter = bu_kinder_alter($h['kinder']);
    if ($alter !== []) {
        $teile[] = count($alter) . (count($alter) === 1 ? ' Kind' : ' Kinder') . ' (' . implode(', ', $alter) . ')';
    } elseif ($h['erwachsene'] !== null) {
        $teile[] = 'keine Kinder';
    }
    return implode(', ', $teile);
}

/** Jahre seit einem Datum, ganz. */
function bu_jahre_seit(string $iso): ?int
{
    if ($iso === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($iso))->diff(new DateTimeImmutable('today'))->y;
    } catch (Exception) {
        return null;
    }
}

function bu_vor_abbruch(string $iso): bool
{
    return $iso !== '' && $iso <= bu_abbruch();
}

/** Wörter eines Namens, klein, ohne Akzente — für den Abgleich mit Anmeldungen. */
function bu_namensteile(string $name): array
{
    $name = mb_strtolower(trim($name));
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
    if (is_string($ascii) && $ascii !== '') {
        $name = $ascii;
    }
    $teile = preg_split('/[^a-z0-9]+/', $name) ?: [];
    $teile = array_values(array_filter($teile, static fn (string $t): bool => strlen($t) > 1));
    sort($teile);
    return $teile;
}

/** @return list<string> */
function bu_adressen(string $email): array
{
    $treffer = [];
    foreach (preg_split('/[\s,;]+/', $email) ?: [] as $teil) {
        $teil = mb_strtolower(trim($teil));
        if ($teil !== '' && filter_var($teil, FILTER_VALIDATE_EMAIL)) {
            $treffer[] = $teil;
        }
    }
    return array_values(array_unique($treffer));
}

// --- Lesen ----------------------------------------------------------------

function bu_normalisieren(array $z): array
{
    foreach (['id', 'importiert_at', 'geaendert_at'] as $k) {
        $z[$k] = (int) $z[$k];
    }
    $z['erwachsene'] = $z['erwachsene'] === null ? null : (int) $z['erwachsene'];
    $z['einwendung'] = $z['einwendung'] === null ? null : (int) $z['einwendung'];
    $z['ziel_wohnung_id'] = $z['ziel_wohnung_id'] === null ? null : (int) $z['ziel_wohnung_id'];
    if (!isset(BU_STATUS[$z['status']])) {
        $z['status'] = 'offen';
    }
    $z['personen'] = $z['erwachsene'] === null ? null : $z['erwachsene'] + count(bu_kinder_jahre($z['kinder']));
    return $z;
}

/** Alle Haushalte samt Zielwohnung, nach Adresse und Wohnung. */
function bu_haushalte(): array
{
    $alle = [];
    $sql = 'SELECT h.*, z.adresse AS ziel_adresse, z.zimmer AS ziel_zimmer, z.geschoss AS ziel_geschoss,
            z.liegenschaft AS ziel_liegenschaft, z.schluessel AS ziel_schluessel
        FROM bi_haushalte h LEFT JOIN bi_zielwohnungen z ON z.id = h.ziel_wohnung_id
        ORDER BY h.adresse, h.wohnung, h.id';
    foreach (bu_db()->query($sql) as $z) {
        $alle[] = bu_normalisieren($z);
    }
    return $alle;
}

function bu_haushalt(int $id): ?array
{
    foreach (bu_haushalte() as $h) {
        if ($h['id'] === $id) {
            return $h;
        }
    }
    return null;
}

/** Zielwohnungen samt den Haushalten, die ihnen zugeteilt sind. */
function bu_zielwohnungen(): array
{
    $zuteilung = [];
    foreach (bu_db()->query('SELECT id, mieter, ziel_wohnung_id, status FROM bi_haushalte WHERE ziel_wohnung_id IS NOT NULL') as $h) {
        $zuteilung[(int) $h['ziel_wohnung_id']][] = ['id' => (int) $h['id'], 'mieter' => (string) $h['mieter'], 'status' => (string) $h['status']];
    }

    $alle = [];
    foreach (bu_db()->query('SELECT * FROM bi_zielwohnungen ORDER BY liegenschaft, schluessel') as $z) {
        $z['id'] = (int) $z['id'];
        $z['zugeteilt'] = $zuteilung[$z['id']] ?? [];
        $z['frei_vor_abbruch'] = in_array($z['status'], ['leer'], true) || bu_vor_abbruch((string) $z['frei_ab']);
        $alle[] = $z;
    }
    return $alle;
}

/** Ziel als Text für Listen. */
function bu_ziel_text(array $h): string
{
    switch ($h['ziel_art']) {
        case 'wohnung':
            if (($h['ziel_adresse'] ?? null) !== null) {
                $teile = array_filter([(string) $h['ziel_adresse'], (string) $h['ziel_geschoss'], $h['ziel_zimmer'] !== '' ? $h['ziel_zimmer'] . ' Zi.' : '']);
                return implode(', ', $teile);
            }
            return 'Wohnung Real North' . ($h['ziel_text'] !== '' ? ': ' . $h['ziel_text'] : '');
        case 'birkenhain':
            return 'Im Birkenhain' . ($h['ziel_text'] !== '' ? ': ' . $h['ziel_text'] : '');
        case 'extern':
            return 'Ausserhalb' . ($h['ziel_text'] !== '' ? ': ' . $h['ziel_text'] : '');
        default:
            return $h['ziel_text'];
    }
}

/**
 * Wer von den Haushalten hat sich auch über die Website angemeldet?
 * Sicher über die E-Mail-Adresse, wahrscheinlich über den Namen.
 *
 * @return array<int, array{id: int, art: string, name: string}> Haushalt-ID => Anmeldung
 */
function bu_website_treffer(array $haushalte): array
{
    $proHash = [];
    $proName = [];
    foreach (bi_anmeldungen() as $a) {
        $proHash[$a['hash']] = $a;
        $teile = bu_namensteile($a['vorname'] . ' ' . $a['name']);
        if ($teile !== []) {
            $proName[implode(' ', $teile)] = $a;
        }
    }

    $treffer = [];
    foreach ($haushalte as $h) {
        foreach (bu_adressen($h['email']) as $mail) {
            $a = $proHash[bh_hash_email($mail)] ?? null;
            if ($a !== null) {
                $treffer[$h['id']] = ['id' => $a['id'], 'art' => 'email', 'name' => trim($a['vorname'] . ' ' . $a['name'])];
                continue 2;
            }
        }
        foreach (array_merge([$h['mieter']], explode(',', $h['weitere'])) as $person) {
            $teile = bu_namensteile($person);
            if (count($teile) >= 2 && isset($proName[implode(' ', $teile)])) {
                $a = $proName[implode(' ', $teile)];
                $treffer[$h['id']] = ['id' => $a['id'], 'art' => 'name', 'name' => trim($a['vorname'] . ' ' . $a['name'])];
                continue 2;
            }
        }
    }
    return $treffer;
}

/** Umgekehrt: Anmeldungs-Nr. => Haushalt, für die Interessentenliste. */
function bu_anmeldung_zu_haushalt(): array
{
    try {
        $haushalte = bu_haushalte();
    } catch (Throwable) {
        return [];
    }
    if ($haushalte === []) {
        return [];
    }
    $ergebnis = [];
    $nachId = array_column($haushalte, null, 'id');
    foreach (bu_website_treffer($haushalte) as $haushaltId => $t) {
        $ergebnis[$t['id']] = $nachId[$haushaltId] + ['treffer' => $t['art']];
    }
    return $ergebnis;
}

// --- Filtern --------------------------------------------------------------

function bu_filter(array $q): array
{
    $wert = static fn (string $k): string => is_string($q[$k] ?? null) ? trim($q[$k]) : '';
    $f = [
        'q' => mb_substr($wert('q'), 0, 100),
        'adresse' => mb_substr($wert('adresse'), 0, 100),
        'status' => $wert('status'),
        'ziel' => $wert('ziel'),
        'merkmal' => $wert('merkmal'),
        'sort' => $wert('sort'),
    ];
    if (!isset(BU_STATUS[$f['status']]) && $f['status'] !== 'aktiv') {
        $f['status'] = '';
    }
    if (!isset(BU_ZIEL[$f['ziel']]) && $f['ziel'] !== 'offen') {
        $f['ziel'] = '';
    }
    if (!in_array($f['merkmal'], ['befristet', 'kinder', 'unerfasst', 'website', 'einwendung', 'gemeinde'], true)) {
        $f['merkmal'] = '';
    }
    if (!in_array($f['sort'], ['adresse', 'mieter', 'seit', 'status', 'zimmer'], true)) {
        $f['sort'] = 'adresse';
    }
    return $f;
}

function bu_filter_query(array $f, array $ueberschreiben = []): string
{
    $f = array_merge($f, $ueberschreiben);
    $teile = ['seite' => 'umzug'];
    foreach (['q', 'adresse', 'status', 'ziel', 'merkmal'] as $k) {
        if ($f[$k] !== '') {
            $teile[$k] = $f[$k];
        }
    }
    if ($f['sort'] !== 'adresse') {
        $teile['sort'] = $f['sort'];
    }
    return http_build_query($teile);
}

function bu_filtern(array $alle, array $f, array $website): array
{
    $treffer = array_values(array_filter($alle, static function (array $h) use ($f, $website): bool {
        if ($f['q'] !== '') {
            $heu = implode(' ', [$h['mieter'], $h['weitere'], $h['email'], $h['telefon'], $h['adresse'], $h['wohnung'], $h['bemerkung'], $h['hinweis']]);
            if (mb_stripos($heu, $f['q']) === false) {
                return false;
            }
        }
        if ($f['adresse'] !== '' && $h['adresse'] !== $f['adresse']) {
            return false;
        }
        if ($f['status'] === 'aktiv' && in_array($h['status'], ['umgezogen', 'eigene'], true)) {
            return false;
        }
        if (isset(BU_STATUS[$f['status']]) && $h['status'] !== $f['status']) {
            return false;
        }
        if ($f['ziel'] === 'offen' && $h['ziel_art'] !== '') {
            return false;
        }
        if (isset(BU_ZIEL[$f['ziel']]) && $h['ziel_art'] !== $f['ziel']) {
            return false;
        }
        return match ($f['merkmal']) {
            'befristet' => $h['befristet_bis'] !== '',
            'kinder' => bu_kinder_jahre($h['kinder']) !== [],
            'unerfasst' => $h['erwachsene'] === null,
            'website' => isset($website[$h['id']]),
            'einwendung' => $h['einwendung'] === 1,
            'gemeinde' => str_contains(mb_strtolower($h['mieter']), 'gemeinde'),
            default => true,
        };
    }));

    $reihenfolge = array_flip(array_keys(BU_STATUS));
    usort($treffer, static function (array $x, array $y) use ($f, $reihenfolge): int {
        $c = match ($f['sort']) {
            'mieter' => strcoll(mb_strtolower($x['mieter']), mb_strtolower($y['mieter'])),
            'seit' => [$x['mieter_seit'] === '' ? 1 : 0, $x['mieter_seit']] <=> [$y['mieter_seit'] === '' ? 1 : 0, $y['mieter_seit']],
            'status' => ($reihenfolge[$x['status']] ?? 9) <=> ($reihenfolge[$y['status']] ?? 9),
            'zimmer' => (float) $y['zimmer'] <=> (float) $x['zimmer'],
            default => 0,
        };
        return $c !== 0 ? $c : [$x['adresse'], $x['wohnung'], $x['id']] <=> [$y['adresse'], $y['wohnung'], $y['id']];
    });
    return $treffer;
}

function bu_kennzahlen(array $alle, array $website): array
{
    $kz = [
        'haushalte' => count($alle),
        'erfasst' => 0,
        'personen' => 0,
        'kinder' => 0,
        'befristet' => 0,
        'befristet_vor_abbruch' => 0,
        'mit_ziel' => 0,
        'zugesagt' => 0,
        'website' => count($website),
        'status' => array_fill_keys(array_keys(BU_STATUS), 0),
    ];
    foreach ($alle as $h) {
        $kz['status'][$h['status']]++;
        if ($h['erwachsene'] !== null) {
            $kz['erfasst']++;
            $kz['personen'] += (int) $h['personen'];
        }
        $kz['kinder'] += count(bu_kinder_jahre($h['kinder']));
        if ($h['befristet_bis'] !== '') {
            $kz['befristet']++;
            if (bu_vor_abbruch($h['befristet_bis'])) {
                $kz['befristet_vor_abbruch']++;
            }
        }
        if ($h['ziel_art'] !== '') {
            $kz['mit_ziel']++;
        }
        if (in_array($h['status'], ['zugesagt', 'umgezogen', 'eigene'], true)) {
            $kz['zugesagt']++;
        }
    }
    return $kz;
}

// --- Ändern ---------------------------------------------------------------

/**
 * Speichert die Angaben aus dem Formular. Gibt die Fehler zurück (Feld =>
 * Text); leer heisst gespeichert. Jede Änderung kommt ins Protokoll.
 *
 * @return array<string, string>
 */
function bu_haushalt_speichern(int $id, array $post, string $von): array
{
    $alt = bu_haushalt($id);
    if ($alt === null) {
        return ['_' => 'Haushalt nicht gefunden.'];
    }

    $text = static fn (string $k, int $max = 300): string => mb_substr(trim(bh_strip_control(is_string($post[$k] ?? null) ? $post[$k] : '')), 0, $max);
    $fehler = [];
    $neu = [];

    foreach (['mieter' => 120, 'weitere' => 300, 'telefon' => 200, 'email' => 300, 'ziel_text' => 300] as $k => $max) {
        $neu[$k] = $text($k, $max);
    }
    $neu['bemerkung'] = mb_substr(trim(bh_strip_control(is_string($post['bemerkung'] ?? null) ? $post['bemerkung'] : '')), 0, 4000);
    if (array_key_exists('mieter', $post) && $neu['mieter'] === '') {
        $fehler['mieter'] = 'Bitte den Namen der Mieterin oder des Mieters angeben.';
    }

    foreach (['mieter_seit', 'befristet_bis', 'umzug_per'] as $k) {
        $roh = $text($k, 20);
        $neu[$k] = bu_datum_iso($roh);
        if ($roh !== '' && $neu[$k] === '') {
            $fehler[$k] = 'Datum als TT.MM.JJJJ angeben.';
        }
    }

    $erw = $text('erwachsene', 3);
    if ($erw === '') {
        $neu['erwachsene'] = null;
    } elseif (preg_match('/^\d{1,2}$/', $erw) === 1 && (int) $erw <= 20) {
        $neu['erwachsene'] = (int) $erw;
    } else {
        $fehler['erwachsene'] = 'Eine Zahl angeben, oder leer lassen, wenn unbekannt.';
    }

    $kinderRoh = $text('kinder', 100);
    $jahre = bu_kinder_jahre($kinderRoh);
    $neu['kinder'] = implode(', ', $jahre);
    if ($kinderRoh !== '' && $jahre === [] && !in_array(mb_strtolower($kinderRoh), ['0', 'keine', '-'], true)) {
        $fehler['kinder'] = 'Geburtsjahre oder Alter, mit Komma getrennt.';
    }

    $einw = $text('einwendung', 5);
    $neu['einwendung'] = $einw === '1' ? 1 : ($einw === '0' ? 0 : null);

    $status = $text('status', 20);
    $neu['status'] = isset(BU_STATUS[$status]) ? $status : $alt['status'];

    $zielArt = $text('ziel_art', 20);
    $neu['ziel_art'] = isset(BU_ZIEL[$zielArt]) ? $zielArt : '';
    $zielWohnung = (int) $text('ziel_wohnung_id', 10);
    $neu['ziel_wohnung_id'] = null;
    if ($neu['ziel_art'] === 'wohnung' && $zielWohnung > 0) {
        $stmt = bu_db()->prepare('SELECT 1 FROM bi_zielwohnungen WHERE id = ?');
        $stmt->execute([$zielWohnung]);
        if ($stmt->fetchColumn() !== false) {
            $neu['ziel_wohnung_id'] = $zielWohnung;
        }
    }

    if ($fehler !== []) {
        return $fehler;
    }

    // Nur was das Formular mitschickt, wird gesetzt; ein fehlendes Feld
    // bleibt, wie es ist. Die Zielwohnung hängt am Ziel.
    $neu = array_filter($neu, static fn (string $k): bool => array_key_exists($k, $post)
        || ($k === 'ziel_wohnung_id' && array_key_exists('ziel_art', $post)), ARRAY_FILTER_USE_KEY);

    $aenderungen = [];
    $beschriftung = [
        'mieter' => 'Mieter', 'weitere' => 'Weitere Personen', 'telefon' => 'Telefon', 'email' => 'E-Mail',
        'mieter_seit' => 'Mieter seit', 'befristet_bis' => 'Befristet bis', 'erwachsene' => 'Erwachsene',
        'kinder' => 'Kinder', 'einwendung' => 'Einwendung', 'bemerkung' => 'Bemerkung', 'status' => 'Status',
        'ziel_art' => 'Ziel', 'ziel_wohnung_id' => 'Zielwohnung', 'ziel_text' => 'Ziel, Angabe', 'umzug_per' => 'Umzug per',
    ];
    foreach ($neu as $k => $v) {
        if ($alt[$k] === $v) {
            continue;
        }
        $aenderungen[] = match ($k) {
            'status' => 'Status: ' . BU_STATUS[$alt['status']] . ' → ' . BU_STATUS[$v],
            'ziel_art' => 'Ziel: ' . (BU_ZIEL[$alt['ziel_art']] ?? 'offen') . ' → ' . (BU_ZIEL[$v] ?? 'offen'),
            'bemerkung' => 'Bemerkung geändert',
            'kinder' => 'Kinder: ' . ($v === '' ? 'keine' : 'Jahrgänge ' . $v),
            'ziel_wohnung_id' => 'Zielwohnung: ' . ($v === null ? 'keine' : bu_wohnung_kurz($v)),
            default => $beschriftung[$k] . ': ' . ($v === null || $v === '' ? '–' : (str_ends_with($k, '_bis') || str_ends_with($k, '_seit') || $k === 'umzug_per' ? bu_datum_ch((string) $v) : (string) $v)),
        };
    }
    if ($aenderungen === []) {
        return [];
    }

    $spalten = array_keys($neu);
    $sql = 'UPDATE bi_haushalte SET ' . implode(', ', array_map(static fn (string $s): string => $s . ' = ?', $spalten))
        . ', geaendert_at = ?, geaendert_von = ? WHERE id = ?';
    bu_db()->prepare($sql)->execute([...array_values($neu), time(), $von, $id]);
    bi_protokoll($von, 'Haushalt geändert', bu_schluessel($id), mb_substr(implode(' · ', $aenderungen), 0, 1000));
    return [];
}

function bu_wohnung_kurz(int $id): string
{
    $stmt = bu_db()->prepare('SELECT schluessel, adresse, geschoss, zimmer FROM bi_zielwohnungen WHERE id = ?');
    $stmt->execute([$id]);
    $z = $stmt->fetch();
    if (!is_array($z)) {
        return 'Nr. ' . $id;
    }
    return $z['adresse'] . ', ' . $z['geschoss'] . ($z['zimmer'] !== '' ? ', ' . $z['zimmer'] . ' Zi.' : '') . ' (' . $z['schluessel'] . ')';
}

function bu_notiz(int $id, string $text, string $von): bool
{
    $text = mb_substr(trim(bh_strip_control($text)), 0, BI_NOTIZ_MAX);
    if ($text === '' || bu_haushalt($id) === null) {
        return false;
    }
    bi_db()->prepare('INSERT INTO bi_notizen (email_hash, text, autor, created_at) VALUES (?, ?, ?, ?)')
        ->execute([bu_schluessel($id), $text, $von, time()]);
    return true;
}

function bu_notiz_loeschen(int $notizId, int $id, string $von): bool
{
    $stmt = bi_db()->prepare('DELETE FROM bi_notizen WHERE id = ? AND email_hash = ?');
    $stmt->execute([$notizId, bu_schluessel($id)]);
    if ($stmt->rowCount() === 0) {
        return false;
    }
    bi_protokoll($von, 'Notiz gelöscht', bu_schluessel($id));
    return true;
}

/** Entfernt einen Haushalt samt Notizen und Verlauf, etwa nach dem Auszug. */
function bu_haushalt_loeschen(int $id, string $von): bool
{
    $h = bu_haushalt($id);
    if ($h === null) {
        return false;
    }
    $db = bu_db();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM bi_haushalte WHERE id = ?')->execute([$id]);
        $db->prepare('DELETE FROM bi_notizen WHERE email_hash = ?')->execute([bu_schluessel($id)]);
        $db->prepare('DELETE FROM bi_protokoll WHERE email_hash = ?')->execute([bu_schluessel($id)]);
        bi_protokoll($von, 'Haushalt entfernt', '', $h['adresse'] . ', ' . $h['geschoss']);
        $db->commit();
    } catch (Throwable $fehler) {
        $db->rollBack();
        throw $fehler;
    }
    return true;
}

// --- Import ---------------------------------------------------------------

/**
 * Liest die Importdatei (JSON mit `haushalte` und `zielwohnungen`).
 *
 * Haushalte: neue werden angelegt. Bei bestehenden führt der Import die
 * Angaben aus der Bewirtschaftung nach (Wohnung, Miete, Vertragsparteien,
 * Kündigung) und füllt Kontakt und Vertragsdaten nur, wo im Bereich noch
 * nichts steht. Was das Team erfasst hat — Haushalt, Kinder, Ziel, Status,
 * Bemerkungen — fasst er nie an. Haushalte, die im Import fehlen, bleiben.
 *
 * Zielwohnungen: werden ganz nachgeführt. `zielwohnungen_entfernen` (Liste
 * von Schlüsseln) nimmt Wohnungen heraus, die keinem Haushalt zugeteilt sind.
 *
 * @return array{ok: bool, fehler?: string, neu?: int, aktualisiert?: int, wohnungen?: int}
 */
function bu_import(string $json, string $von): array
{
    $daten = json_decode($json, true);
    if (!is_array($daten) || (!isset($daten['haushalte']) && !isset($daten['zielwohnungen']) && !isset($daten['zielwohnungen_entfernen']))) {
        return ['ok' => false, 'fehler' => 'Keine gültige Importdatei: erwartet wird JSON mit «haushalte», «zielwohnungen» oder «zielwohnungen_entfernen».'];
    }

    $s = static fn (mixed $v, int $max = 300): string => is_scalar($v) ? mb_substr(trim(bh_strip_control((string) $v)), 0, $max) : '';
    $db = bu_db();
    $jetzt = time();
    $neu = 0;
    $aktualisiert = 0;
    $wohnungen = 0;
    $entfernt = 0;
    $behalten = [];

    $db->beginTransaction();
    try {
        foreach (is_array($daten['haushalte'] ?? null) ? $daten['haushalte'] : [] as $h) {
            if (!is_array($h) || $s($h['schluessel'] ?? '') === '') {
                continue;
            }
            $werte = [];
            foreach (array_merge(BU_QUELLFELDER, BU_ERGAENZFELDER) as $k) {
                $werte[$k] = $s($h[$k] ?? '', $k === 'hinweis' || $k === 'personen_vertrag' ? 1000 : 300);
            }
            foreach (['mieter_seit', 'befristet_bis', 'gekuendigt_per'] as $k) {
                $werte[$k] = bu_datum_iso($werte[$k]);
            }
            $einwendung = array_key_exists('einwendung', $h) && $h['einwendung'] !== null ? ($h['einwendung'] ? 1 : 0) : null;

            $stmt = $db->prepare('SELECT * FROM bi_haushalte WHERE schluessel = ?');
            $stmt->execute([$s($h['schluessel'])]);
            $alt = $stmt->fetch();

            if (!is_array($alt)) {
                $spalten = array_keys($werte);
                $db->prepare('INSERT INTO bi_haushalte (schluessel, ' . implode(', ', $spalten) . ', einwendung, importiert_at)
                    VALUES (?' . str_repeat(', ?', count($spalten)) . ', ?, ?)')
                    ->execute([$s($h['schluessel']), ...array_values($werte), $einwendung, $jetzt]);
                $id = (int) $db->lastInsertId();
                bi_protokoll($von, 'Haushalt importiert', bu_schluessel($id));
                $neu++;
                continue;
            }

            $setzen = [];
            foreach (BU_QUELLFELDER as $k) {
                $setzen[$k] = $werte[$k];
            }
            foreach (BU_ERGAENZFELDER as $k) {
                if ((string) $alt[$k] === '' && $werte[$k] !== '') {
                    $setzen[$k] = $werte[$k];
                }
            }
            if ($alt['einwendung'] === null && $einwendung !== null) {
                $setzen['einwendung'] = $einwendung;
            }
            $setzen['importiert_at'] = $jetzt;
            $db->prepare('UPDATE bi_haushalte SET ' . implode(', ', array_map(static fn (string $k): string => $k . ' = ?', array_keys($setzen))) . ' WHERE id = ?')
                ->execute([...array_values($setzen), $alt['id']]);
            $aktualisiert++;
        }

        foreach (is_array($daten['zielwohnungen'] ?? null) ? $daten['zielwohnungen'] : [] as $z) {
            if (!is_array($z) || $s($z['schluessel'] ?? '') === '') {
                continue;
            }
            $status = $s($z['status'] ?? '', 20);
            $werte = [
                'liegenschaft' => $s($z['liegenschaft'] ?? ''),
                'adresse' => $s($z['adresse'] ?? ''),
                'geschoss' => $s($z['geschoss'] ?? '', 40),
                'objektart' => $s($z['objektart'] ?? '', 60),
                'zimmer' => $s($z['zimmer'] ?? '', 10),
                'flaeche' => $s($z['flaeche'] ?? '', 10),
                'miete' => $s($z['miete'] ?? '', 10),
                'status' => isset(BU_WOHNUNG_STATUS[$status]) ? $status : 'belegt',
                'frei_ab' => bu_datum_iso($s($z['frei_ab'] ?? '', 20)),
                'belegt_seit' => bu_datum_iso($s($z['belegt_seit'] ?? '', 20)),
            ];
            $spalten = array_keys($werte);
            $db->prepare('INSERT INTO bi_zielwohnungen (schluessel, ' . implode(', ', $spalten) . ', importiert_at)
                VALUES (?' . str_repeat(', ?', count($spalten)) . ', ?)
                ON CONFLICT(schluessel) DO UPDATE SET ' . implode(', ', array_map(static fn (string $k): string => $k . ' = excluded.' . $k, $spalten)) . ', importiert_at = excluded.importiert_at')
                ->execute([$s($z['schluessel']), ...array_values($werte), $jetzt]);
            $wohnungen++;
        }

        foreach (is_array($daten['zielwohnungen_entfernen'] ?? null) ? $daten['zielwohnungen_entfernen'] : [] as $schluessel) {
            $schluessel = $s($schluessel);
            if ($schluessel === '') {
                continue;
            }
            $stmt = $db->prepare('SELECT z.id, (SELECT COUNT(*) FROM bi_haushalte h WHERE h.ziel_wohnung_id = z.id) AS zugeteilt
                FROM bi_zielwohnungen z WHERE z.schluessel = ?');
            $stmt->execute([$schluessel]);
            $z = $stmt->fetch();
            if (!is_array($z)) {
                continue;
            }
            if ((int) $z['zugeteilt'] > 0) {
                $behalten[] = $schluessel;
                continue;
            }
            $db->prepare('DELETE FROM bi_zielwohnungen WHERE id = ?')->execute([$z['id']]);
            $entfernt++;
        }

        $db->prepare('INSERT INTO bi_importe (zeit, benutzer, stand, quelle, haushalte_neu, haushalte_aktualisiert, wohnungen) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$jetzt, $von, $s($daten['stand'] ?? '', 20), $s($daten['quelle'] ?? '', 500), $neu, $aktualisiert, $wohnungen]);
        bi_protokoll($von, 'Umzugsdaten importiert', '', "{$neu} Haushalte neu, {$aktualisiert} nachgeführt, {$wohnungen} Zielwohnungen"
            . ($entfernt > 0 ? ", {$entfernt} Zielwohnungen entfernt" : ''));
        $db->commit();
    } catch (Throwable $fehler) {
        $db->rollBack();
        throw $fehler;
    }

    return ['ok' => true, 'neu' => $neu, 'aktualisiert' => $aktualisiert, 'wohnungen' => $wohnungen, 'entfernt' => $entfernt, 'behalten' => $behalten];
}

function bu_importe(): array
{
    return bu_db()->query('SELECT * FROM bi_importe ORDER BY id DESC LIMIT 20')->fetchAll();
}

// --- Export ---------------------------------------------------------------

const BU_CSV_SPALTEN = [
    'Liegenschaft', 'Adresse', 'Geschoss', 'Wohnung', 'Zimmer', 'Fläche (m²)', 'Miete brutto (CHF)', 'Verwaltung',
    'Mieter', 'Weitere Personen', 'Vertragsparteien (Jahrgang)', 'Telefon', 'E-Mail', 'Mieter seit', 'Befristet bis',
    'Gekündigt per', 'Erwachsene', 'Kinder (Jahrgänge)', 'Kinder (Alter heute)', 'Personen', 'Nebenobjekte',
    'Einwendung', 'Website-Anmeldung', 'Status', 'Ziel', 'Umzug per', 'Hinweis', 'Bemerkung',
];

function bu_csv(array $haushalte, array $website): string
{
    $h = fopen('php://temp', 'r+');
    fwrite($h, "\u{FEFF}");
    fputcsv($h, BU_CSV_SPALTEN, ';', '"', '\\');
    foreach ($haushalte as $x) {
        $alter = bu_kinder_alter($x['kinder']);
        fputcsv($h, array_map('bi_csv_zelle', [
            $x['liegenschaft'], $x['adresse'], $x['geschoss'], $x['wohnung'], $x['zimmer'], $x['flaeche'], $x['miete'], $x['verwaltung'],
            $x['mieter'], $x['weitere'], $x['personen_vertrag'], $x['telefon'], $x['email'],
            bu_datum_ch($x['mieter_seit']), bu_datum_ch($x['befristet_bis']), bu_datum_ch($x['gekuendigt_per']),
            $x['erwachsene'] === null ? '' : (string) $x['erwachsene'], $x['kinder'], implode(', ', $alter),
            $x['personen'] === null ? '' : (string) $x['personen'], $x['nebenobjekte'],
            $x['einwendung'] === null ? '' : ($x['einwendung'] === 1 ? 'ja' : 'nein'),
            isset($website[$x['id']]) ? ($website[$x['id']]['art'] === 'email' ? 'ja' : 'wahrscheinlich (Name)') : '',
            BU_STATUS[$x['status']], bu_ziel_text($x), bu_datum_ch($x['umzug_per']),
            str_replace(["\r\n", "\r", "\n"], ' ', $x['hinweis']), str_replace(["\r\n", "\r", "\n"], ' ', $x['bemerkung']),
        ]), ';', '"', '\\');
    }
    rewind($h);
    $csv = (string) stream_get_contents($h);
    fclose($h);
    return $csv;
}
