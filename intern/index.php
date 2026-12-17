<?php

/**
 * /intern/ — Interessentenliste für die Vermietung.
 *
 * Ein Einstiegspunkt für alle Seiten. GET zeigt, POST ändert und leitet
 * danach mit 303 weiter (Post/Redirect/Get), damit ein Neuladen nichts
 * doppelt abschickt. Ausnahmen sind die beiden Antworten, die ein frisch
 * erzeugtes Passwort zeigen: das soll nirgends zwischengespeichert werden.
 *
 * Logik in `api/lib/intern.php`, `api/lib/umzug.php` und
 * `api/lib/baumeister.php`, Ausgabe in den gleichnamigen `-ansicht.php`.
 */

declare(strict_types=1);

define('BIRKENHAIN_ENTRY', true);
define('BI_WEB', __DIR__);

require __DIR__ . '/../api/lib/intern.php';
require __DIR__ . '/../api/lib/intern-ansicht.php';
require __DIR__ . '/../api/lib/umzug.php';
require __DIR__ . '/../api/lib/umzug-ansicht.php';
require __DIR__ . '/../api/lib/baumeister.php';
require __DIR__ . '/../api/lib/baumeister-ansicht.php';

header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; font-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");

/** Weiter nach einem POST. Nur Abfrageteile, nie eine fremde Adresse. */
function bi_weiter(string $query = ''): never
{
    $query = bi_sichere_query($query);
    header('Location: ' . ($query === '' ? './' : '?' . $query), true, 303);
    exit;
}

function bi_sichere_query(string $query): string
{
    return preg_match('/^[A-Za-z0-9=&%._~+\-]*$/', $query) === 1 ? $query : '';
}

/** Zurück zur Liste, mit dem Filter, aus dem man kam. */
function bi_zurueck(): string
{
    return bi_sichere_query(is_string($_POST['zurueck'] ?? null) ? $_POST['zurueck'] : '');
}

function bi_detail_query(int $id, string $zurueck): string
{
    return 'id=' . $id . ($zurueck !== '' ? '&z=' . rawurlencode($zurueck) : '');
}

/** Die markierten Anmeldungen, in der Reihenfolge der Liste. */
function bi_markierte(): array
{
    $ids = $_POST['ids'] ?? [];
    if (!is_array($ids)) {
        return [];
    }
    $ids = array_flip(array_map('intval', $ids));
    return array_values(array_filter(bi_anmeldungen(), static fn (array $a): bool => isset($ids[$a['id']])));
}

function bi_csv_senden(array $anmeldungen, string $name): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '-' . date('Y-m-d') . '.csv"');
    echo bi_csv($anmeldungen);
    exit;
}

/** Fehlversuche in der laufenden Stunde, ohne mitzuzählen. */
function bi_fehlversuche(string $bucket): int
{
    $stmt = bi_db()->prepare('SELECT hits FROM rate_limit WHERE bucket = ? AND window_start = ?');
    $stmt->execute([$bucket, intdiv(time(), RATE_WINDOW)]);
    return (int) ($stmt->fetchColumn() ?: 0);
}

// --- Ablauf ---------------------------------------------------------------

// Gepuffert: scheitert eine Seite mittendrin, ersetzt die Fehlerseite sie
// ganz, statt an eine halbe Tabelle angehängt zu werden.
ob_start();
$sitzung = null;

try {
    $methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $aktion = is_string($_POST['aktion'] ?? null) ? $_POST['aktion'] : '';
    $sitzung = bi_sitzung();

    // --- ohne Sitzung: nur die Anmeldung ---------------------------------
    if ($sitzung === null) {
        $weiter = bi_sichere_query((string) ($_SERVER['QUERY_STRING'] ?? ''));

        if ($methode === 'POST' && $aktion === 'anmelden') {
            $weiter = bi_sichere_query(is_string($_POST['weiter'] ?? null) ? $_POST['weiter'] : '');
            $email = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
            $passwort = is_string($_POST['passwort'] ?? null) ? $_POST['passwort'] : '';
            // Zwei Sperren: pro IP und pro Konto. Die zweite hält gezieltes
            // Raten auf ein Konto auch über wechselnde Adressen auf.
            $proIp = 'intern:' . bi_client_ip();
            $proKonto = 'intern-konto:' . hash('sha256', mb_strtolower(trim($email)));

            if (bi_fehlversuche($proIp) >= RATE_MAX_IP || bi_fehlversuche($proKonto) >= RATE_MAX_IP) {
                http_response_code(429);
                bi_seite_login('Zu viele Fehlversuche. Bitte in einer Stunde erneut.', $weiter, $email);
                exit;
            }

            $konto = bi_zugang_pruefen($email, $passwort);
            if ($konto === null) {
                bh_bump($proIp);
                bh_bump($proKonto);
                http_response_code(403);
                bi_seite_login('E-Mail oder Passwort stimmt nicht.', $weiter, $email);
                exit;
            }

            bi_sitzung_starten($konto);
            bi_weiter($weiter);
        }

        if ($methode === 'POST') {
            // Abgelaufene Sitzung mitten in einer Änderung.
            bi_seite_login('Die Sitzung ist abgelaufen. Bitte erneut anmelden; die letzte Änderung wurde nicht gespeichert.', '');
            exit;
        }

        bi_seite_login('', $weiter);
        exit;
    }

    $von = $sitzung['name'];

    // --- Änderungen -------------------------------------------------------
    if ($methode === 'POST') {
        if (!bi_post_ok($sitzung)) {
            bi_seite_fehler(400, 'Nicht gespeichert', 'Das Formular war veraltet oder kam nicht von dieser Seite. Bitte die Seite neu laden und erneut versuchen.', $sitzung);
            exit;
        }

        $id = (int) ($_POST['id'] ?? 0);
        $zurueck = bi_zurueck();

        switch ($aktion) {
            case 'abmelden':
                bi_protokoll($von, 'Abgemeldet');
                bi_abmelden($sitzung);
                bi_weiter();

            case 'status':
                $status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
                $n = bi_status_setzen([$id], $status, $von);
                bi_meldung($sitzung, $n > 0 ? 'Status gespeichert: ' . (BI_STATUS[$status] ?? '') . '.' : 'Status unverändert.');
                bi_weiter(bi_detail_query($id, $zurueck));

            case 'notiz':
                $ok = bi_notiz($id, is_string($_POST['text'] ?? null) ? $_POST['text'] : '', $von);
                bi_meldung($sitzung, $ok ? 'Notiz gespeichert.' : 'Leere Notiz, nichts gespeichert.');
                bi_weiter(bi_detail_query($id, $zurueck));

            case 'notiz_loeschen':
                $ok = bi_notiz_loeschen((int) ($_POST['notiz'] ?? 0), $id, $von);
                bi_meldung($sitzung, $ok ? 'Notiz gelöscht.' : 'Notiz nicht gefunden.');
                bi_weiter(bi_detail_query($id, $zurueck));

            case 'loeschen':
                if (($_POST['bestaetigt'] ?? '') !== '1') {
                    bi_meldung($sitzung, 'Nicht gelöscht: bitte «Ja, endgültig löschen» anhaken.');
                    bi_weiter(bi_detail_query($id, $zurueck));
                }
                $ok = bi_loeschen($id, $von);
                bi_meldung($sitzung, $ok ? 'Anmeldung Nr. ' . $id . ' gelöscht.' : 'Anmeldung nicht gefunden.');
                bi_weiter($zurueck);

            case 'mehrere_status':
            case 'mehrere_adressen':
            case 'mehrere_csv':
                $auswahl = bi_markierte();
                if ($auswahl === []) {
                    bi_meldung($sitzung, 'Keine Anmeldung markiert.');
                    bi_weiter($zurueck);
                }
                if ($aktion === 'mehrere_csv') {
                    bi_protokoll($von, 'Export', '', count($auswahl) . ' markierte');
                    bi_csv_senden($auswahl, 'interessenten-auswahl');
                }
                if ($aktion === 'mehrere_adressen') {
                    bi_seite_adressen($sitzung, $auswahl, $zurueck, bi_spam_anzahl());
                    exit;
                }
                $status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
                $n = bi_status_setzen(array_column($auswahl, 'id'), $status, $von);
                bi_meldung($sitzung, bi_zahl($n, 'Anmeldung', 'Anmeldungen') . ' auf «' . (BI_STATUS[$status] ?? '') . '» gesetzt.');
                bi_weiter($zurueck);

            case 'erfassen':
                $ergebnis = bi_erfassen($_POST, $von);
                if (!$ergebnis['ok']) {
                    http_response_code(422);
                    bi_seite_erfassen($sitzung, $_POST, $ergebnis['fields'], bi_spam_anzahl());
                    exit;
                }
                bi_meldung($sitzung, $ergebnis['neu'] ? 'Auf die Liste genommen.' : 'Die Adresse war schon auf der Liste; Angaben ersetzt.');
                bi_weiter('id=' . $ergebnis['id']);

            case 'spam_uebernehmen':
                $neueId = bi_spam_uebernehmen((int) ($_POST['spam'] ?? 0), $von);
                if ($neueId > 0) {
                    bi_meldung($sitzung, 'Aus der Spamabwehr übernommen.');
                    bi_weiter('id=' . $neueId);
                }
                bi_meldung($sitzung, 'Nicht übernommen: Eintrag fehlt oder ohne gültige E-Mail-Adresse.');
                bi_weiter('seite=aussortiert');

            case 'spam_loeschen':
                $ok = bi_spam_loeschen((int) ($_POST['spam'] ?? 0), $von);
                bi_meldung($sitzung, $ok ? 'Aussortierte Anmeldung gelöscht.' : 'Eintrag nicht gefunden.');
                bi_weiter('seite=aussortiert');

            case 'konto_anlegen':
                $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
                $email = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
                $ergebnis = bi_benutzer_anlegen($name, $email, $von);
                if (!$ergebnis['ok']) {
                    http_response_code(422);
                    bi_seite_konten($sitzung, bi_benutzer(), bi_spam_anzahl(), '', [], $ergebnis['fehler'], ['name' => $name, 'email' => $email]);
                    exit;
                }
                bi_seite_konten($sitzung, bi_benutzer(), bi_spam_anzahl(), 'Konto angelegt.', [
                    'name' => trim($name), 'email' => mb_strtolower(trim($email)), 'passwort' => $ergebnis['passwort'],
                ]);
                exit;

            case 'konto_zuruecksetzen':
                $neu = bi_benutzer_zuruecksetzen((int) ($_POST['konto'] ?? 0), $von);
                if ($neu === null) {
                    bi_meldung($sitzung, 'Konto nicht gefunden.');
                    bi_weiter('seite=konten');
                }
                if ((int) ($_POST['konto'] ?? 0) === $sitzung['benutzer_id']) {
                    // Das eigene Passwort zurückgesetzt: die Sitzung ist damit zu.
                    bi_cookie('', time() - 3600);
                }
                bi_seite_konten($sitzung, bi_benutzer(), bi_spam_anzahl(), 'Neues Passwort erzeugt; bestehende Sitzungen des Kontos sind beendet.', $neu);
                exit;

            case 'konto_loeschen':
                $ok = bi_benutzer_loeschen((int) ($_POST['konto'] ?? 0), $sitzung);
                bi_meldung($sitzung, $ok ? 'Konto gelöscht.' : 'Nicht gelöscht. Das eigene Konto lässt sich hier nicht löschen.');
                bi_weiter('seite=konten');

            case 'passwort_aendern':
                $fehler = bi_passwort_aendern(
                    $sitzung,
                    is_string($_POST['alt'] ?? null) ? $_POST['alt'] : '',
                    is_string($_POST['neu'] ?? null) ? $_POST['neu'] : '',
                    is_string($_POST['neu2'] ?? null) ? $_POST['neu2'] : '',
                );
                if ($fehler !== null) {
                    http_response_code(422);
                    bi_seite_konten($sitzung, bi_benutzer(), bi_spam_anzahl(), '', [], '', [], $fehler);
                    exit;
                }
                bi_meldung($sitzung, 'Passwort geändert.');
                bi_weiter('seite=konten');

            // --- Umzugsplanung ---
            case 'haushalt_speichern':
                $hid = (int) ($_POST['haushalt'] ?? 0);
                $fehler = bu_haushalt_speichern($hid, $_POST, $von);
                if (isset($fehler['_'])) {
                    bi_seite_fehler(404, 'Haushalt nicht gefunden', $fehler['_'], $sitzung);
                    exit;
                }
                if ($fehler !== []) {
                    http_response_code(422);
                    $h = bu_haushalt($hid);
                    bu_seite_haushalt($sitzung, $h, bu_zielwohnungen(), bi_verlauf(bu_schluessel($hid)),
                        bu_website_treffer([$h])[$hid] ?? null, $zurueck, bi_spam_anzahl(), '', $fehler, $_POST);
                    exit;
                }
                bi_meldung($sitzung, 'Gespeichert.');
                bi_weiter('haushalt=' . $hid . ($zurueck !== '' ? '&z=' . rawurlencode($zurueck) : ''));

            case 'haushalt_notiz':
                $hid = (int) ($_POST['haushalt'] ?? 0);
                $ok = bu_notiz($hid, is_string($_POST['text'] ?? null) ? $_POST['text'] : '', $von);
                bi_meldung($sitzung, $ok ? 'Notiz gespeichert.' : 'Leere Notiz, nichts gespeichert.');
                bi_weiter('haushalt=' . $hid . ($zurueck !== '' ? '&z=' . rawurlencode($zurueck) : ''));

            case 'haushalt_notiz_loeschen':
                $hid = (int) ($_POST['haushalt'] ?? 0);
                $ok = bu_notiz_loeschen((int) ($_POST['notiz'] ?? 0), $hid, $von);
                bi_meldung($sitzung, $ok ? 'Notiz gelöscht.' : 'Notiz nicht gefunden.');
                bi_weiter('haushalt=' . $hid . ($zurueck !== '' ? '&z=' . rawurlencode($zurueck) : ''));

            case 'haushalt_loeschen':
                $hid = (int) ($_POST['haushalt'] ?? 0);
                if (($_POST['bestaetigt'] ?? '') !== '1') {
                    bi_meldung($sitzung, 'Nicht entfernt: bitte «Ja, entfernen» anhaken.');
                    bi_weiter('haushalt=' . $hid);
                }
                $ok = bu_haushalt_loeschen($hid, $von);
                bi_meldung($sitzung, $ok ? 'Haushalt aus der Planung entfernt.' : 'Haushalt nicht gefunden.');
                bi_weiter($zurueck !== '' ? $zurueck : 'seite=umzug');

            case 'abbruch':
                $fehler = bu_abbruch_setzen(is_string($_POST['abbruch'] ?? null) ? $_POST['abbruch'] : '', $von);
                bi_meldung($sitzung, $fehler ?? 'Abbruchtermin gespeichert.');
                bi_weiter('seite=umzug');

            case 'umzug_import':
                $json = '';
                $datei = $_FILES['datei'] ?? null;
                if (is_array($datei) && ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) $datei['tmp_name'])) {
                    $json = (string) file_get_contents((string) $datei['tmp_name']);
                } elseif (is_string($_POST['daten'] ?? null)) {
                    $json = $_POST['daten'];
                }
                $json = preg_replace('/^\xEF\xBB\xBF/', '', trim($json)) ?? '';
                if ($json === '') {
                    http_response_code(422);
                    bu_seite_import($sitzung, bu_importe(), bi_spam_anzahl(), '', 'Keine Datei und kein Inhalt.');
                    exit;
                }
                $ergebnis = bu_import($json, $von);
                if (!$ergebnis['ok']) {
                    http_response_code(422);
                    bu_seite_import($sitzung, bu_importe(), bi_spam_anzahl(), '', $ergebnis['fehler']);
                    exit;
                }
                bi_meldung($sitzung, "Eingelesen: {$ergebnis['neu']} Haushalte neu, {$ergebnis['aktualisiert']} nachgeführt, {$ergebnis['wohnungen']} Zielwohnungen."
                    . ($ergebnis['entfernt'] > 0 ? " {$ergebnis['entfernt']} Zielwohnungen entfernt." : '')
                    . ($ergebnis['behalten'] !== [] ? ' Nicht entfernt, weil einem Haushalt zugeteilt: ' . implode(', ', $ergebnis['behalten']) . '.' : ''));
                bi_weiter('seite=umzug');

            // --- Baumeister ---
            case 'baumeister_status':
                $bid = (int) ($_POST['baumeister'] ?? 0);
                $status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
                $ok = bb_status_setzen($bid, $status, $von);
                bi_meldung($sitzung, $ok ? 'Status gespeichert: ' . BB_STATUS[$status] . '.' : 'Status unverändert.');
                bi_weiter('baumeister=' . $bid . ($zurueck !== '' ? '&z=' . rawurlencode($zurueck) : ''));

            case 'baumeister_notiz':
                $bid = (int) ($_POST['baumeister'] ?? 0);
                $ok = bb_notiz($bid, is_string($_POST['text'] ?? null) ? $_POST['text'] : '', $von);
                bi_meldung($sitzung, $ok ? 'Notiz gespeichert.' : 'Leere Notiz, nichts gespeichert.');
                bi_weiter('baumeister=' . $bid . ($zurueck !== '' ? '&z=' . rawurlencode($zurueck) : ''));

            case 'baumeister_notiz_loeschen':
                $bid = (int) ($_POST['baumeister'] ?? 0);
                $ok = bb_notiz_loeschen((int) ($_POST['notiz'] ?? 0), $bid, $von);
                bi_meldung($sitzung, $ok ? 'Notiz gelöscht.' : 'Notiz nicht gefunden.');
                bi_weiter('baumeister=' . $bid . ($zurueck !== '' ? '&z=' . rawurlencode($zurueck) : ''));

            case 'baumeister_zuordnen':
                $ok = bb_meldung_zuordnen((int) ($_POST['meldung'] ?? 0), (int) ($_POST['firma'] ?? 0), $von);
                bi_meldung($sitzung, $ok ? 'Meldung zugeordnet.' : 'Nicht zugeordnet: Meldung oder Firma nicht gefunden.');
                bi_weiter('seite=baumeister');

            case 'baumeister_meldung_loeschen':
                $ok = bb_meldung_loeschen((int) ($_POST['meldung'] ?? 0), $von);
                bi_meldung($sitzung, $ok ? 'Meldung gelöscht.' : 'Meldung nicht gefunden.');
                bi_weiter('seite=baumeister');

            case 'baumeister_import':
                $csv = '';
                $datei = $_FILES['datei'] ?? null;
                if (is_array($datei) && ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) $datei['tmp_name'])) {
                    $csv = (string) file_get_contents((string) $datei['tmp_name']);
                } elseif (is_string($_POST['daten'] ?? null)) {
                    $csv = $_POST['daten'];
                }
                if (trim($csv) === '') {
                    http_response_code(422);
                    bb_seite_import($sitzung, bi_spam_anzahl(), '', 'Keine Datei und kein Inhalt.');
                    exit;
                }
                $ergebnis = bb_import($csv, $von);
                if (!$ergebnis['ok']) {
                    http_response_code(422);
                    bb_seite_import($sitzung, bi_spam_anzahl(), '', $ergebnis['fehler']);
                    exit;
                }
                bi_meldung($sitzung, "Eingelesen: {$ergebnis['neu']} Firmen neu, {$ergebnis['aktualisiert']} nachgeführt."
                    . ($ergebnis['uebersprungen'] !== [] ? ' Übersprungen (ohne gültigen Code oder Firma): ' . implode(', ', $ergebnis['uebersprungen']) . '.' : ''));
                bi_weiter('seite=baumeister');

            default:
                bi_seite_fehler(400, 'Unbekannte Aktion', 'Diese Aktion gibt es nicht.', $sitzung);
                exit;
        }
    }

    // --- Seiten -----------------------------------------------------------
    $meldung = bi_meldung_abholen($sitzung);
    $seite = is_string($_GET['seite'] ?? null) ? $_GET['seite'] : '';
    $id = (int) ($_GET['id'] ?? 0);

    $haushaltId = (int) ($_GET['haushalt'] ?? 0);
    if ($haushaltId > 0) {
        $h = bu_haushalt($haushaltId);
        if ($h === null) {
            bi_seite_fehler(404, 'Haushalt nicht gefunden', 'Diesen Haushalt gibt es in der Planung nicht mehr.', $sitzung);
            exit;
        }
        $zurueck = '';
        if (is_string($_GET['z'] ?? null)) {
            parse_str($_GET['z'], $z);
            $zurueck = bu_filter_query(bu_filter($z));
        }
        bu_seite_haushalt($sitzung, $h, bu_zielwohnungen(), bi_verlauf(bu_schluessel($haushaltId)),
            bu_website_treffer([$h])[$haushaltId] ?? null, $zurueck, bi_spam_anzahl(), $meldung);
        exit;
    }

    $baumeisterId = (int) ($_GET['baumeister'] ?? 0);
    if ($baumeisterId > 0) {
        $x = bb_firma($baumeisterId);
        if ($x === null) {
            bi_seite_fehler(404, 'Firma nicht gefunden', 'Diese Firma steht nicht auf der Baumeister-Liste.', $sitzung);
            exit;
        }
        $zurueck = '';
        if (is_string($_GET['z'] ?? null)) {
            parse_str($_GET['z'], $z);
            $zurueck = bb_filter_query(bb_filter($z));
        }
        bb_seite_firma($sitzung, $x, bb_meldungen()[$x['id']] ?? [], bi_verlauf(bb_schluessel($x['id'])), $zurueck, bi_spam_anzahl(), $meldung);
        exit;
    }

    if ($id > 0) {
        $a = bi_anmeldung($id);
        if ($a === null) {
            bi_seite_fehler(404, 'Anmeldung nicht gefunden', 'Diese Anmeldung gibt es nicht mehr. Vielleicht wurde sie gelöscht.', $sitzung);
            exit;
        }
        $zurueck = '';
        if (is_string($_GET['z'] ?? null)) {
            parse_str($_GET['z'], $z);
            $zurueck = bi_filter_query(bi_filter($z));
        }
        bi_seite_anmeldung($sitzung, $a, bi_verlauf($a['hash']), $zurueck, bi_spam_anzahl(), $meldung, bu_anmeldung_zu_haushalt()[$a['id']] ?? null);
        exit;
    }

    switch ($seite) {
        case 'csv':
            $treffer = bi_filtern(bi_anmeldungen(), bi_filter($_GET));
            bi_protokoll($von, 'Export', '', bi_zahl(count($treffer), 'Anmeldung', 'Anmeldungen'));
            bi_csv_senden($treffer, 'interessenten');

        case 'erfassen':
            bi_seite_erfassen($sitzung, [], [], bi_spam_anzahl());
            exit;

        case 'umzug':
        case 'umzug-csv':
            $alle = bu_haushalte();
            $website = bu_website_treffer($alle);
            $f = bu_filter($_GET);
            $treffer = bu_filtern($alle, $f, $website);
            if ($seite === 'umzug-csv') {
                bi_protokoll($von, 'Export Umzugsplanung', '', bi_zahl(count($treffer), 'Haushalt', 'Haushalte'));
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="umzugsplanung-' . date('Y-m-d') . '.csv"');
                echo bu_csv($treffer, $website);
                exit;
            }
            bu_seite_liste($sitzung, $alle, $treffer, $f, bu_kennzahlen($alle, $website), $website, bi_spam_anzahl(), $meldung);
            exit;

        case 'zielwohnungen':
            $zf = [
                'liegenschaft' => is_string($_GET['liegenschaft'] ?? null) ? $_GET['liegenschaft'] : '',
                'zimmer' => is_string($_GET['zimmer'] ?? null) ? $_GET['zimmer'] : '',
                'frei' => in_array($_GET['frei'] ?? '', ['vorher', 'frei', 'zugeteilt'], true) ? $_GET['frei'] : '',
            ];
            bu_seite_zielwohnungen($sitzung, bu_zielwohnungen(), $zf, bi_spam_anzahl());
            exit;

        case 'umzug-import':
            bu_seite_import($sitzung, bu_importe(), bi_spam_anzahl(), $meldung);
            exit;

        case 'baumeister':
        case 'baumeister-csv':
            $alle = bb_firmen();
            $meldungen = bb_meldungen();
            $f = bb_filter($_GET);
            $treffer = bb_filtern($alle, $f, $meldungen);
            if ($seite === 'baumeister-csv') {
                bi_protokoll($von, 'Export Baumeister', '', bi_zahl(count($treffer), 'Firma', 'Firmen'));
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="baumeister-' . date('Y-m-d') . '.csv"');
                echo bb_csv($treffer, $meldungen);
                exit;
            }
            bb_seite_liste($sitzung, $alle, $treffer, $f, bb_kennzahlen($alle, $meldungen), $meldungen, bi_spam_anzahl(), $meldung);
            exit;

        case 'baumeister-import':
            bb_seite_import($sitzung, bi_spam_anzahl(), $meldung);
            exit;

        case 'auswertung':
            bi_seite_auswertung($sitzung, bi_kennzahlen(bi_anmeldungen()), bi_spam_anzahl());
            exit;

        case 'aussortiert':
            bi_seite_aussortiert($sitzung, bi_spam(), $meldung);
            exit;

        case 'konten':
            bi_seite_konten($sitzung, bi_benutzer(), bi_spam_anzahl(), $meldung);
            exit;

        case 'protokoll':
            bi_seite_protokoll($sitzung, bi_protokoll_liste(), bi_spam_anzahl());
            exit;

        default:
            $alle = bi_anmeldungen();
            $f = bi_filter($_GET);
            bi_seite_liste($sitzung, $alle, bi_filtern($alle, $f), $f, bi_kennzahlen($alle), bi_spam_anzahl(), $meldung, bu_anmeldung_zu_haushalt());
            exit;
    }
} catch (BhConfigError $fehler) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    bh_log('Intern: Konfiguration unbrauchbar: ' . $fehler->getMessage());
    bi_seite_fehler(500, 'Konfiguration', 'Der Server findet seine Konfiguration oder sein Datenverzeichnis nicht (' . $fehler->hinweis . ').', null);
} catch (Throwable $fehler) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    bh_log('Intern: ' . $fehler->getMessage() . ' in ' . $fehler->getFile() . ':' . $fehler->getLine());
    bi_seite_fehler(500, 'Serverfehler', 'Das hat nicht funktioniert. Die Ursache steht im Fehlerprotokoll des Servers.', null);
}
