<?php

/**
 * /baumeister/ — Ziel des QR-Codes im Schreiben an die Baumeister.
 *
 * GET mit `?c=<Code>` aus dem QR-Code zählt den Aufruf bei der
 * angeschriebenen Firma, legt den Code ins Cookie `bh_baumeister` und
 * leitet auf die Startseite von birkenhain.ch weiter. Dort begrüsst ein
 * Fenster die Firma und fragt, ob sie mitrechnen will (Skript in
 * `src/components/BaumeisterGruss.astro`, Antwort über
 * `api/baumeister.php`).
 *
 * Ohne Code zeigt die Seite das Formular für die Ansprechperson; das
 * Cookie füllt den Namen der Firma vor. Eingetippt wird der Code nie.
 * Mails gibt es keine: Scans, Antworten und Meldungen stehen im internen
 * Bereich unter «Baumeister». POST nimmt die Meldung an und leitet mit
 * 303 auf die Dankesseite (Post/Redirect/Get).
 *
 * Keine IP in der Datenbank, kein Skript auf dieser Seite. Logik in
 * `api/lib/baumeister.php`.
 */

declare(strict_types=1);

define('BIRKENHAIN_ENTRY', true);

require __DIR__ . '/../api/lib/baumeister.php';

header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'none'; font-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");

function bp_e(string|int|null $wert): string
{
    return htmlspecialchars((string) $wert, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Datei aus /baumeister/ mit Version, damit ein Deploy am Browsercache vorbeikommt. */
function bp_asset(string $datei): string
{
    $pfad = __DIR__ . '/' . $datei;
    return bp_e($datei . '?v=' . (is_file($pfad) ? (string) filemtime($pfad) : '0'));
}

/** Vorschau-Abrufer von Messengern und Suchmaschinen zählen nicht als Aufruf. */
function bp_ist_abrufer(): bool
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return $ua === '' || preg_match('~bot|crawl|spider|preview|facebookexternalhit|slack|whatsapp|telegram|skype|curl|wget|python|httpclient~i', $ua) === 1;
}

function bp_seite(?array $firma, string $code, array $werte, array $fehler, string $zustand): void
{
    $briefAm = $firma !== null && $firma['brief_am'] !== '' ? bb_datum_lang($firma['brief_am']) : '';
    $wert = static fn (string $k): string => bp_e(is_string($werte[$k] ?? null) ? $werte[$k] : '');
    $fehltext = static fn (string $k): string => isset($fehler[$k]) ? '<span class="fehlertext" id="f-' . bp_e($k) . '">' . bp_e($fehler[$k]) . '</span>' : '';
    $aria = static fn (string $k): string => isset($fehler[$k]) ? ' aria-invalid="true" aria-describedby="f-' . bp_e($k) . '"' : '';
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!doctype html>
<html lang="de-CH">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>Ausschreibung Aushub- und Baumeisterarbeiten · Im Birkenhain</title>
<link rel="stylesheet" href="<?= bp_asset('baumeister.css') ?>">
</head>
<body>
<header class="kopf">
  <div class="rahmen kopf__innen">
    <span class="kopf__projekt">Im Birkenhain · Rudolfstetten-Friedlisberg</span>
    <img class="kopf__marke" src="wortmarke.svg" alt="realnorth" width="166" height="22">
  </div>
</header>

<main class="rahmen">
  <p class="rubrik">Wohnüberbauung Im Birkenhain</p>
  <h1>Ausschreibung Aushub- und Baumeisterarbeiten</h1>
  <span class="linie" aria-hidden="true"></span>

  <?php if ($zustand === 'gesendet') : ?>
    <section class="danke" role="status">
      <h2>Danke für Ihre Meldung</h2>
      <p>Wir haben Ihre Angaben erhalten und nehmen Ihre Firma in die Ausschreibung im Februar 2027 auf. Die Unterlagen schicken wir an die angegebene E-Mail-Adresse.</p>
      <p><a href="https://birkenhain.ch/">Zum Projekt auf birkenhain.ch</a></p>
    </section>
  <?php else : ?>
    <p class="lead">
      <?php if ($firma !== null) : ?>
        Guten Tag. Diese Seite gehört zu unserem Schreiben an <strong><?= bp_e($firma['firma']) ?></strong><?= $briefAm !== '' ? ' vom ' . bp_e($briefAm) : '' ?>.
      <?php endif; ?>
      Die Real North AG schreibt die Aushub- und Baumeisterarbeiten für die Wohnüberbauung «Im Birkenhain» im Februar 2027 aus. Wir würden uns über eine Eingabe freuen. Melden Sie uns hier, wer bei Ihnen die Ausschreibung bearbeitet.
    </p>
  <?php endif; ?>

  <div class="spalten">
    <section class="fakten" aria-labelledby="fakten-titel">
      <h2 class="rubrik" id="fakten-titel">Das Projekt</h2>
      <dl>
        <dt>Bauherrschaft</dt><dd>Real North AG, Baar</dd>
        <dt>Areal</dt><dd>Islerenstrasse, 8964 Rudolfstetten-Friedlisberg</dd>
        <dt>Wohnungen</dt><dd>insgesamt 300, davon 278 Mietwohnungen der Real North AG in den Häusern 1 bis 16</dd>
        <dt>Geschäftsflächen</dt><dd>Bistro, Büro, Gym und weitere</dd>
        <dt>Tiefgarage</dt><dd>340 Parkplätze, 12&#8239;400 m²</dd>
        <dt>Bauvolumen</dt><dd>209&#8239;000 m³ gesamt</dd>
        <dt>1. Etappe</dt><dd>157 Wohnungen im nördlichen und östlichen Teil des Areals</dd>
        <dt>2. Etappe</dt><dd>frühestens ab 2030, nach dem Rückbau der bestehenden Bauten</dd>
        <dt>Ausschreibung</dt><dd>Februar 2027; Teileingaben und Arbeitsgemeinschaften berücksichtigen wir ebenfalls</dd>
        <dt>Baubeginn</dt><dd>voraussichtlich Sommer 2027</dd>
        <dt>Ansprechpersonen</dt><dd>Stephan Rogger, CEO<br>Christian Peterhans, Gesamtprojektleiter<br>+41 41 552 53 63 · <a href="mailto:verwaltung@realnorth.ch">verwaltung@realnorth.ch</a></dd>
      </dl>
      <p><a href="https://birkenhain.ch/">Pläne und Bilder auf birkenhain.ch</a></p>
    </section>

    <?php if ($zustand !== 'gesendet') : ?>
    <section class="formular" aria-labelledby="formular-titel">
      <h2 class="rubrik" id="formular-titel">Interesse melden</h2>
      <?php if ($zustand === 'fehler') : ?>
        <p class="fehler" role="alert">Nicht gesendet: bitte die markierten Felder prüfen.</p>
      <?php elseif ($zustand === 'zuviel') : ?>
        <p class="fehler" role="alert">Zu viele Versuche aus diesem Netz. Bitte in einer Stunde erneut oder per E-Mail an verwaltung@realnorth.ch.</p>
      <?php elseif ($zustand === 'server') : ?>
        <p class="fehler" role="alert">Das hat nicht funktioniert. Bitte melden Sie sich per E-Mail an verwaltung@realnorth.ch.</p>
      <?php endif; ?>
      <form method="post" action="./" novalidate>
        <p class="feld">
          <label for="firma">Firma *</label>
          <input id="firma" name="firma" type="text" autocomplete="organization" required maxlength="<?= BB_LIMITS['firma'] ?>" value="<?= $wert('firma') ?>"<?= $aria('firma') ?>>
          <?= $fehltext('firma') ?>
        </p>
        <p class="feld">
          <label for="ansprechperson">Ansprechperson *</label>
          <input id="ansprechperson" name="ansprechperson" type="text" autocomplete="name" required maxlength="<?= BB_LIMITS['ansprechperson'] ?>" value="<?= $wert('ansprechperson') ?>"<?= $aria('ansprechperson') ?>>
          <?= $fehltext('ansprechperson') ?>
        </p>
        <p class="feld">
          <label for="funktion">Funktion</label>
          <input id="funktion" name="funktion" type="text" autocomplete="organization-title" maxlength="<?= BB_LIMITS['funktion'] ?>" value="<?= $wert('funktion') ?>"<?= $aria('funktion') ?>>
          <?= $fehltext('funktion') ?>
        </p>
        <p class="feld">
          <label for="email">E-Mail *</label>
          <input id="email" name="email" type="email" autocomplete="email" required maxlength="<?= BB_LIMITS['email'] ?>" value="<?= $wert('email') ?>"<?= $aria('email') ?>>
          <?= $fehltext('email') ?>
        </p>
        <p class="feld">
          <label for="telefon">Telefon</label>
          <input id="telefon" name="telefon" type="tel" autocomplete="tel" maxlength="<?= BB_LIMITS['telefon'] ?>" value="<?= $wert('telefon') ?>"<?= $aria('telefon') ?>>
          <?= $fehltext('telefon') ?>
        </p>
        <p class="feld">
          <label for="bemerkung">Bemerkung</label>
          <textarea id="bemerkung" name="bemerkung" rows="4" maxlength="<?= BB_LIMITS['bemerkung'] ?>" placeholder="z. B. Interesse an der 1. Etappe oder an Teillosen"><?= $wert('bemerkung') ?></textarea>
        </p>
        <?php if ($firma !== null) : ?>
          <input type="hidden" name="code" value="<?= bp_e($firma['code']) ?>">
        <?php endif; ?>
        <p class="honig" aria-hidden="true">
          <label for="website">Website</label>
          <input id="website" name="website" type="text" tabindex="-1" autocomplete="off">
        </p>
        <p><button type="submit" class="knopf">Interesse melden</button></p>
        <p class="hinweis">Wir verwenden diese Angaben nur für die Ausschreibung der Aushub- und Baumeisterarbeiten Im Birkenhain.</p>
      </form>
    </section>
    <?php endif; ?>
  </div>
</main>

<footer class="fuss">
  <div class="rahmen">Real North AG · Unternehmer-Park 3 · 6340 Baar · +41 41 552 53 63 · <a href="mailto:verwaltung@realnorth.ch">verwaltung@realnorth.ch</a></div>
</footer>
</body>
</html>
    <?php
}

// --- Ablauf -------------------------------------------------------------------

$methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($methode === 'POST') {
        // Honigtopf: still verwerfen, Erfolg melden. Kein Bot soll lernen, woran es lag.
        if (trim((string) ($_POST['website'] ?? '')) !== '') {
            header('Location: /baumeister/?gesendet=1', true, 303);
            exit;
        }

        if (bh_bump('baumeister:' . bh_client_ip()) > RATE_MAX_IP) {
            http_response_code(429);
            bp_seite(null, '', $_POST, [], 'zuviel');
            exit;
        }

        $ergebnis = bb_validieren($_POST);
        $value = $ergebnis['value'];
        $firma = $value['code'] !== '' ? bb_firma_nach_code($value['code']) : bb_firma_aus_cookie();
        if ($value['code'] === '' && $firma !== null) {
            $value['code'] = $firma['code'];
        }
        if (!$ergebnis['ok']) {
            http_response_code(422);
            bp_seite($firma, $value['code'], $value, $ergebnis['fields'], 'fehler');
            exit;
        }

        $abgelegt = bb_meldung_ablegen($value);

        $query = ($abgelegt['firma'] !== null ? 'c=' . rawurlencode($abgelegt['firma']['code']) . '&' : '') . 'gesendet=1';
        header('Location: /baumeister/?' . $query, true, 303);
        exit;
    }

    if ($methode !== 'GET' && $methode !== 'HEAD') {
        header('Allow: GET, POST', true, 405);
        exit;
    }

    $roh = is_string($_GET['c'] ?? null) ? $_GET['c'] : '';
    $code = bb_code_normalisieren($roh);
    $firma = $code !== '' ? bb_firma_nach_code($code) : null;
    $gesendet = ($_GET['gesendet'] ?? '') === '1';

    // Aus dem QR-Code: zählen, Code mitgeben, weiter auf die Website.
    // Vorschau-Abrufer von Messengern zählen nicht, werden aber genauso
    // weitergeleitet — ihre Vorschau zeigt dann birkenhain.ch.
    if ($firma !== null && !$gesendet) {
        if ($methode === 'GET' && !bp_ist_abrufer()) {
            bb_aufruf($firma);
            bb_cookie_setzen($firma['code']);
        }
        header('Location: /?willkommen=1', true, 303);
        exit;
    }

    // Ohne Code im Link: die Firma aus dem Cookie, falls sie über den
    // QR-Code kam. Ein unbekannter Code zeigt die Seite ohne Firma.
    if ($firma === null && $code === '') {
        $firma = bb_firma_aus_cookie();
    }

    bp_seite($firma, '', $firma !== null ? ['firma' => $firma['firma']] : [], [], $gesendet ? 'gesendet' : '');
} catch (Throwable $fehler) {
    bh_log('Baumeister: ' . $fehler->getMessage());
    http_response_code(500);
    bp_seite(null, '', [], [], 'server');
}
