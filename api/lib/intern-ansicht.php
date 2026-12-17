<?php

/**
 * Interner Bereich — die Seiten. Nur Ausgabe; was sie anzeigen, holt
 * `public/intern/index.php` aus `intern.php`.
 *
 * Alles, was aus der Datenbank kommt, geht durch `bi_e()`. Die Einträge
 * stammen aus einem öffentlichen Formular.
 */

declare(strict_types=1);

if (!defined('BIRKENHAIN_ENTRY')) {
    http_response_code(404);
    exit;
}

function bi_e(string|int|float|null $wert): string
{
    return htmlspecialchars((string) $wert, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Datei aus /intern/ mit Version, damit ein Deploy am Browsercache vorbeikommt. */
function bi_asset(string $datei): string
{
    $pfad = BI_WEB . '/' . $datei;
    $v = is_file($pfad) ? (string) filemtime($pfad) : '0';
    return bi_e($datei . '?v=' . $v);
}

function bi_csrf(array $sitzung): string
{
    return '<input type="hidden" name="csrf" value="' . bi_e($sitzung['csrf']) . '">';
}

function bi_registermarken(): string
{
    return '<i class="rm rm--ol" aria-hidden="true"></i><i class="rm rm--or" aria-hidden="true"></i>'
        . '<i class="rm rm--ul" aria-hidden="true"></i><i class="rm rm--ur" aria-hidden="true"></i>';
}

function bi_status_marke(string $status): string
{
    return '<span class="status status--' . bi_e($status) . '">' . bi_e(BI_STATUS[$status] ?? $status) . '</span>';
}

function bi_zahl(int $n, string $eins, string $mehr): string
{
    return number_format($n, 0, '.', "\u{2009}") . ' ' . ($n === 1 ? $eins : $mehr);
}

// --- Rahmen ---------------------------------------------------------------

function bi_kopf(string $titel, ?array $sitzung = null, string $aktiv = '', int $aussortiert = 0, string $koerper = ''): void
{
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!doctype html>
<html lang="de-CH">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title><?= bi_e($titel) ?> · Im Birkenhain intern</title>
<link rel="stylesheet" href="<?= bi_asset('intern.css') ?>">
<script src="<?= bi_asset('intern.js') ?>" defer></script>
</head>
<body class="<?= bi_e($koerper) ?>">
<?php if ($sitzung !== null) : ?>
<header class="kopf">
  <a class="kopf__marke" href="./" aria-label="Zur Interessentenliste">
    <img src="wortmarke.svg" alt="realnorth" width="150" height="20">
  </a>
  <span class="kopf__projekt">Im Birkenhain</span>
  <nav class="kopf__nav" aria-label="Bereiche">
    <?php
    $punkte = [
        'liste' => ['./', 'Interessenten'],
        'umzug' => ['?seite=umzug', 'Umzug'],
        'baumeister' => ['?seite=baumeister', 'Baumeister'],
        'erfassen' => ['?seite=erfassen', 'Erfassen'],
        'auswertung' => ['?seite=auswertung', 'Auswertung'],
        'aussortiert' => ['?seite=aussortiert', 'Aussortiert' . ($aussortiert > 0 ? ' (' . $aussortiert . ')' : '')],
        'konten' => ['?seite=konten', 'Konten'],
        'protokoll' => ['?seite=protokoll', 'Protokoll'],
    ];
    foreach ($punkte as $schluessel => [$href, $text]) : ?>
      <a href="<?= bi_e($href) ?>"<?= $schluessel === $aktiv ? ' aria-current="page"' : '' ?>><?= bi_e($text) ?></a>
    <?php endforeach; ?>
  </nav>
  <form class="kopf__konto" method="post" action="./">
    <?= bi_csrf($sitzung) ?>
    <span><?= bi_e($sitzung['name']) ?></span>
    <button type="submit" name="aktion" value="abmelden" class="knopf knopf--leise knopf--klein">Abmelden</button>
  </form>
</header>
<?php endif; ?>
<main class="inhalt">
    <?php
}

function bi_fuss(): void
{
    ?>
</main>
<footer class="fuss">Real North AG · Unternehmer-Park 3, 6340 Baar · +41 41 552 53 63</footer>
</body>
</html>
    <?php
}

function bi_hinweis(string $text): void
{
    if ($text === '') {
        return;
    }
    echo '<p class="hinweis" role="status">' . bi_e($text) . '</p>';
}

// --- Anmeldung am Bereich -------------------------------------------------

function bi_seite_login(string $fehler, string $weiter, string $email = ''): void
{
    bi_kopf('Anmelden', null, '', 0, 'login');
    ?>
  <section class="tor">
    <?= bi_registermarken() ?>
    <img class="tor__marke" src="wortmarke.svg" alt="realnorth" width="160" height="21">
    <p class="rubrik">Im Birkenhain</p>
    <h1>Interessenten</h1>
    <form method="post" action="./" class="formular">
      <input type="hidden" name="aktion" value="anmelden">
      <input type="hidden" name="weiter" value="<?= bi_e($weiter) ?>">
      <p class="feld">
        <label for="email">E-Mail</label>
        <input id="email" name="email" type="email" autocomplete="username" value="<?= bi_e($email) ?>">
      </p>
      <p class="feld">
        <label for="passwort">Passwort</label>
        <input id="passwort" name="passwort" type="password" autocomplete="current-password" required autofocus>
      </p>
      <?php if ($fehler !== '') : ?>
        <p class="fehler" role="alert"><?= bi_e($fehler) ?></p>
      <?php endif; ?>
      <button type="submit" class="knopf">Anmelden</button>
      <p class="leise">Hauptzugang: E-Mail leer lassen.</p>
    </form>
  </section>
  <div class="baer" aria-hidden="true"><img src="baer.svg" alt=""></div>
    <?php
    bi_fuss();
}

// --- Liste ----------------------------------------------------------------

function bi_sortierlink(array $f, string $spalte, string $text): string
{
    $aktiv = $f['sort'] === $spalte;
    $richtung = $aktiv
        ? ($f['richtung'] === 'ab' ? 'auf' : 'ab')
        : ($spalte === 'eingang' ? 'ab' : 'auf');
    $query = bi_filter_query($f, ['sort' => $spalte, 'richtung' => $richtung, 'nr' => 1]);
    $pfeil = $aktiv ? ($f['richtung'] === 'ab' ? ' ↓' : ' ↑') : '';

    return '<a href="?' . bi_e($query) . '">' . bi_e($text) . $pfeil . '</a>';
}

function bi_auswahl(string $name, string $wert, array $optionen, string $leer, string $label): string
{
    $html = '<p class="feld feld--filter"><label for="f-' . bi_e($name) . '">' . bi_e($label) . '</label>'
        . '<select id="f-' . bi_e($name) . '" name="' . bi_e($name) . '" data-sofort>'
        . '<option value="">' . bi_e($leer) . '</option>';
    foreach ($optionen as $k => $t) {
        $html .= '<option value="' . bi_e((string) $k) . '"' . ((string) $k === $wert ? ' selected' : '') . '>' . bi_e($t) . '</option>';
    }
    return $html . '</select></p>';
}

function bi_seite_liste(array $sitzung, array $alle, array $treffer, array $f, array $kz, int $aussortiert, string $meldung, array $mieter = []): void
{
    bi_kopf('Interessenten', $sitzung, 'liste', $aussortiert);

    $gesamt = count($treffer);
    $seiten = max(1, (int) ceil($gesamt / BI_PRO_SEITE));
    $nr = min($f['nr'], $seiten);
    $sichtbar = array_slice($treffer, ($nr - 1) * BI_PRO_SEITE, BI_PRO_SEITE);
    $zurueck = bi_filter_query($f);

    $zimmer = array_combine(BI_ZIMMER, BI_ZIMMER);
    foreach ($alle as $a) {
        if ($a['zimmer'] !== '' && !isset($zimmer[$a['zimmer']])) {
            $zimmer[$a['zimmer']] = $a['zimmer'];
        }
    }
    ksort($zimmer, SORT_NUMERIC);
    $zimmer['offen'] = 'noch offen';

    $flaeche = [];
    foreach (BI_FLAECHE as $m) {
        $flaeche[$m] = 'ab ' . $m . ' m²';
    }
    $flaeche['offen'] = 'noch offen';
    ?>
  <div class="titelzeile">
    <div>
      <p class="rubrik">Im Birkenhain · Vermietung</p>
      <h1>Interessenten</h1>
    </div>
    <a class="knopf knopf--leise" href="?seite=erfassen">Von Hand erfassen</a>
  </div>

  <?php bi_hinweis($meldung); ?>

  <section class="kennzahlen" aria-label="Kennzahlen">
    <?= bi_registermarken() ?>
    <a class="kennzahl" href="./">
      <span class="kennzahl__wert"><?= bi_e(number_format($kz['total'], 0, '.', "\u{2009}")) ?></span>
      <span class="kennzahl__text">Anmeldungen</span>
    </a>
    <a class="kennzahl" href="?status=neu">
      <span class="kennzahl__wert"><?= bi_e($kz['neu']) ?></span>
      <span class="kennzahl__text">Neu, unbearbeitet</span>
    </a>
    <a class="kennzahl" href="?sort=eingang">
      <span class="kennzahl__wert"><?= bi_e($kz['woche']) ?></span>
      <span class="kennzahl__text">In den letzten 7 Tagen</span>
    </a>
    <a class="kennzahl" href="?status=offen">
      <span class="kennzahl__wert"><?= bi_e($kz['total'] - $kz['status']['mietvertrag'] - $kz['status']['abgesagt']) ?></span>
      <span class="kennzahl__text">Offen</span>
    </a>
  </section>

  <form class="filter" method="get" action="./" role="search">
    <p class="feld feld--suche">
      <label for="f-q">Suche</label>
      <input id="f-q" name="q" type="search" value="<?= bi_e($f['q']) ?>" placeholder="Name, E-Mail, Telefon, Bemerkung">
    </p>
    <?= bi_auswahl('status', $f['status'], ['offen' => 'offen (ohne Vertrag, ohne Absage)'] + BI_STATUS, 'alle', 'Status') ?>
    <?= bi_auswahl('zimmer', $f['zimmer'], $zimmer, 'alle', 'Zimmer') ?>
    <?= bi_auswahl('flaeche', $f['flaeche'], $flaeche, 'alle', 'Fläche') ?>
    <?= bi_auswahl('bezug', $f['bezug'], BI_BEZUG + ['offen' => 'noch offen'], 'alle', 'Bezug') ?>
    <?= bi_auswahl('wunsch', $f['wunsch'], BI_WUENSCHE, 'alle', 'Wunsch') ?>
    <?= bi_auswahl('parkplatz', $f['parkplatz'], BI_PARKPLATZ + ['offen' => 'noch offen'], 'alle', 'Einstellplatz') ?>
    <?php if ($f['sort'] !== 'eingang' || $f['richtung'] !== 'ab') : ?>
      <input type="hidden" name="sort" value="<?= bi_e($f['sort']) ?>">
      <input type="hidden" name="richtung" value="<?= bi_e($f['richtung']) ?>">
    <?php endif; ?>
    <p class="filter__knoepfe">
      <button type="submit" class="knopf">Filtern</button>
      <?php if (bi_filter_aktiv($f)) : ?>
        <a class="knopf knopf--leise" href="./">Zurücksetzen</a>
      <?php endif; ?>
    </p>
  </form>

  <p class="zaehler">
    <?= bi_e(bi_zahl($gesamt, 'Anmeldung', 'Anmeldungen')) ?><?= bi_filter_aktiv($f) ? ' gefunden' : '' ?>
    <a class="zaehler__export" href="?<?= bi_e(bi_filter_query($f, ['nr' => 1]) . ($zurueck !== '' ? '&' : '') . 'seite=csv') ?>">Diese Liste als CSV</a>
  </p>

  <?php if ($gesamt === 0) : ?>
    <p class="leer"><?= $alle === [] ? 'Noch keine Anmeldung.' : 'Keine Anmeldung passt zu diesem Filter.' ?></p>
  <?php else : ?>
  <form method="post" action="./" class="auswahl">
    <?= bi_csrf($sitzung) ?>
    <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">
    <div class="tabellenrahmen">
      <table class="tabelle">
        <thead>
          <tr>
            <th scope="col" class="spalte-wahl"><input type="checkbox" data-alle aria-label="Alle auf dieser Seite markieren"></th>
            <th scope="col"><?= bi_sortierlink($f, 'eingang', 'Eingang') ?></th>
            <th scope="col"><?= bi_sortierlink($f, 'name', 'Name') ?></th>
            <th scope="col">E-Mail</th>
            <th scope="col">Telefon</th>
            <th scope="col" class="zahl"><?= bi_sortierlink($f, 'zimmer', 'Zimmer') ?></th>
            <th scope="col" class="zahl"><?= bi_sortierlink($f, 'flaeche', 'Fläche ab') ?></th>
            <th scope="col"><?= bi_sortierlink($f, 'bezug', 'Bezug') ?></th>
            <th scope="col">Wünsche</th>
            <th scope="col"><?= bi_sortierlink($f, 'status', 'Status') ?></th>
            <th scope="col" class="zahl" title="Notizen">Notizen</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($sichtbar as $a) :
              $href = '?id=' . $a['id'] . ($zurueck !== '' ? '&z=' . rawurlencode($zurueck) : '');
              $wuensche = bi_wuensche_text($a['wuensche']);
              if ($a['parkplatz'] !== '') {
                  $wuensche = ltrim($wuensche . ', Einstellplatz ' . bi_parkplatz_text($a['parkplatz']), ', ');
              }
              ?>
            <tr data-href="<?= bi_e($href) ?>"<?= $a['status'] === 'neu' ? ' class="ist-neu"' : '' ?>>
              <td class="spalte-wahl"><input type="checkbox" name="ids[]" value="<?= bi_e($a['id']) ?>" aria-label="<?= bi_e($a['vorname'] . ' ' . $a['name']) ?> markieren"></td>
              <td class="zeit"><?= bi_e(bi_datum($a['eingang_ts'])) ?></td>
              <td class="person"><a href="<?= bi_e($href) ?>"><?= bi_e(trim($a['name'] . ' ' . $a['vorname'])) ?></a><?= $a['quelle'] === 'manuell' ? ' <span class="marke" title="von Hand erfasst">Hand</span>' : '' ?><?= $a['sprache'] === 'en' ? ' <span class="marke" title="Formular auf Englisch">EN</span>' : '' ?><?= isset($mieter[$a['id']]) ? ' <a class="marke marke--link" href="?haushalt=' . bi_e($mieter[$a['id']]['id']) . '" title="Wohnt heute in einem der Abbruchhäuser">Mieter</a>' : '' ?></td>
              <td><a href="mailto:<?= bi_e($a['email']) ?>"><?= bi_e($a['email']) ?></a></td>
              <td class="nowrap"><?= $a['telefon'] !== '' ? '<a href="tel:' . bi_e(preg_replace('/[^\d+]/', '', $a['telefon'])) . '">' . bi_e($a['telefon']) . '</a>' : '' ?></td>
              <td class="zahl"><?= bi_e($a['zimmer']) ?></td>
              <td class="zahl"><?= $a['flaeche'] !== '' ? bi_e($a['flaeche']) . ' m²' : '' ?></td>
              <td class="nowrap"><?= bi_e(bi_bezug_text($a['bezug'])) ?></td>
              <td class="wuensche"><?= bi_e($wuensche) ?></td>
              <td><?= bi_status_marke($a['status']) ?></td>
              <td class="zahl"><?= $a['notizen'] > 0 ? bi_e($a['notizen']) : '' ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="massen">
      <span class="massen__titel">Markierte</span>
      <label class="visually-hidden" for="massen-status">Status für die markierten Anmeldungen</label>
      <select id="massen-status" name="status">
        <?php foreach (BI_STATUS as $k => $t) : ?>
          <option value="<?= bi_e($k) ?>"<?= $k === 'kontaktiert' ? ' selected' : '' ?>><?= bi_e($t) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="knopf knopf--leise" name="aktion" value="mehrere_status">Status setzen</button>
      <button type="submit" class="knopf knopf--leise" name="aktion" value="mehrere_adressen">E-Mail-Adressen</button>
      <button type="submit" class="knopf knopf--leise" name="aktion" value="mehrere_csv">Als CSV</button>
    </div>
  </form>

    <?php if ($seiten > 1) : ?>
    <nav class="blaettern" aria-label="Seiten">
      <?php for ($i = 1; $i <= $seiten; $i++) : ?>
        <?php if ($i === $nr) : ?>
          <span aria-current="page"><?= $i ?></span>
        <?php else : ?>
          <a href="?<?= bi_e(bi_filter_query($f, ['nr' => $i])) ?>"><?= $i ?></a>
        <?php endif; ?>
      <?php endfor; ?>
    </nav>
    <?php endif; ?>
  <?php endif; ?>
    <?php
    bi_fuss();
}

// --- Einzelne Anmeldung ---------------------------------------------------

function bi_seite_anmeldung(array $sitzung, array $a, array $verlauf, string $zurueck, int $aussortiert, string $meldung, ?array $haushalt = null): void
{
    bi_kopf(trim($a['vorname'] . ' ' . $a['name']), $sitzung, 'liste', $aussortiert);
    $zurueckHref = $zurueck !== '' ? '?' . $zurueck : './';
    $selbst = '?id=' . $a['id'] . ($zurueck !== '' ? '&z=' . rawurlencode($zurueck) : '');
    ?>
  <p class="brotkrumen"><a href="<?= bi_e($zurueckHref) ?>">← Interessenten</a></p>

  <div class="titelzeile">
    <div>
      <p class="rubrik">Anmeldung Nr. <?= bi_e($a['id']) ?></p>
      <h1><?= bi_e(trim($a['vorname'] . ' ' . $a['name'])) ?></h1>
    </div>
    <?= bi_status_marke($a['status']) ?>
  </div>

  <?php bi_hinweis($meldung); ?>

  <?php if ($haushalt !== null) : ?>
    <p class="hinweis">Wohnt heute an der <?= bi_e($haushalt['adresse']) ?>, <?= bi_e($haushalt['geschoss']) ?> — einem der Abbruchhäuser<?= $haushalt['treffer'] === 'name' ? ' (erkannt am Namen, bitte prüfen)' : '' ?>.
      <a href="?haushalt=<?= bi_e($haushalt['id']) ?>">Zur Umzugsplanung</a></p>
  <?php endif; ?>

  <div class="zweispaltig">
    <div>
      <section class="block">
        <h2 class="rubrik">Kontakt</h2>
        <dl class="angaben">
          <dt>E-Mail</dt>
          <dd><a href="mailto:<?= bi_e($a['email']) ?>"><?= bi_e($a['email']) ?></a></dd>
          <dt>Telefon</dt>
          <dd><?= $a['telefon'] !== '' ? '<a href="tel:' . bi_e(preg_replace('/[^\d+]/', '', $a['telefon'])) . '">' . bi_e($a['telefon']) . '</a>' : '<span class="leise">keine Angabe</span>' ?></dd>
          <dt>Sprache</dt>
          <dd><?= bi_e(bi_sprache_text($a['sprache'])) ?></dd>
        </dl>
      </section>

      <section class="block">
        <h2 class="rubrik">Wohnungswunsch</h2>
        <dl class="angaben">
          <dt>Zimmer</dt>
          <dd><?= $a['zimmer'] !== '' ? bi_e($a['zimmer']) : '<span class="leise">noch offen</span>' ?></dd>
          <dt>Fläche</dt>
          <dd><?= $a['flaeche'] !== '' ? 'ab ' . bi_e($a['flaeche']) . ' m²' : '<span class="leise">noch offen</span>' ?></dd>
          <dt>Bezug</dt>
          <dd><?= $a['bezug'] !== '' ? bi_e(bi_bezug_text($a['bezug'])) : '<span class="leise">noch offen</span>' ?></dd>
          <dt>Einstellplatz</dt>
          <dd><?= $a['parkplatz'] !== '' ? bi_e(bi_parkplatz_text($a['parkplatz'])) : '<span class="leise">noch offen</span>' ?></dd>
          <dt>Weitere Wünsche</dt>
          <dd><?= $a['wuensche'] !== [] ? bi_e(bi_wuensche_text($a['wuensche'])) : '<span class="leise">keine</span>' ?></dd>
        </dl>
      </section>

      <section class="block">
        <h2 class="rubrik">Bemerkung</h2>
        <?php if ($a['bemerkung'] !== '') : ?>
          <p class="bemerkung"><?= nl2br(bi_e($a['bemerkung'])) ?></p>
        <?php else : ?>
          <p class="leise">Keine Bemerkung.</p>
        <?php endif; ?>
      </section>

      <section class="block">
        <h2 class="rubrik">Eingang</h2>
        <dl class="angaben">
          <dt>Zuletzt abgeschickt</dt>
          <dd><?= bi_e(bi_zeitpunkt($a['eingang_ts'])) ?></dd>
          <dt>Quelle</dt>
          <dd><?= $a['quelle'] === 'manuell' ? 'von Hand erfasst' . ($a['erfasst_von'] !== '' ? ' durch ' . bi_e($a['erfasst_von']) : '') : 'Formular birkenhain.ch' ?></dd>
          <dt>Status seit</dt>
          <dd><?= $a['status_at'] > 0 ? bi_e(bi_zeitpunkt($a['status_at'])) : '<span class="leise">unverändert</span>' ?></dd>
        </dl>
      </section>
    </div>

    <div>
      <section class="block block--flaeche">
        <h2 class="rubrik">Status</h2>
        <form method="post" action="./" class="statuswahl">
          <?= bi_csrf($sitzung) ?>
          <input type="hidden" name="id" value="<?= bi_e($a['id']) ?>">
          <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">
          <fieldset>
            <legend class="visually-hidden">Status wählen</legend>
            <?php foreach (BI_STATUS as $k => $t) : ?>
              <label class="wahl">
                <input type="radio" name="status" value="<?= bi_e($k) ?>"<?= $k === $a['status'] ? ' checked' : '' ?>>
                <span><?= bi_e($t) ?></span>
              </label>
            <?php endforeach; ?>
          </fieldset>
          <button type="submit" name="aktion" value="status" class="knopf">Status speichern</button>
        </form>
      </section>

      <section class="block">
        <h2 class="rubrik">Notiz</h2>
        <form method="post" action="./" class="formular">
          <?= bi_csrf($sitzung) ?>
          <input type="hidden" name="id" value="<?= bi_e($a['id']) ?>">
          <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">
          <p class="feld">
            <label for="notiz" class="visually-hidden">Notiz</label>
            <textarea id="notiz" name="text" rows="4" maxlength="<?= BI_NOTIZ_MAX ?>" required placeholder="Telefonat, Rückmeldung, Abmachung …"></textarea>
          </p>
          <button type="submit" name="aktion" value="notiz" class="knopf knopf--leise">Notiz speichern</button>
        </form>
      </section>

      <section class="block">
        <h2 class="rubrik">Verlauf</h2>
        <?php if ($verlauf === []) : ?>
          <p class="leise">Noch kein Eintrag.</p>
        <?php else : ?>
          <ol class="verlauf">
            <?php foreach ($verlauf as $v) : ?>
              <li class="verlauf__eintrag verlauf__eintrag--<?= bi_e($v['art']) ?>">
                <p class="verlauf__kopf">
                  <span><?= bi_e(bi_zeitpunkt($v['zeit'])) ?> · <?= bi_e($v['wer']) ?></span>
                  <?php if ($v['art'] === 'notiz') : ?>
                    <form method="post" action="./" data-bestaetigen="Diese Notiz löschen?">
                      <?= bi_csrf($sitzung) ?>
                      <input type="hidden" name="id" value="<?= bi_e($a['id']) ?>">
                      <input type="hidden" name="notiz" value="<?= bi_e($v['id']) ?>">
                      <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">
                      <button type="submit" name="aktion" value="notiz_loeschen" class="textknopf">löschen</button>
                    </form>
                  <?php endif; ?>
                </p>
                <?php if ($v['art'] === 'notiz') : ?>
                  <p class="verlauf__text"><?= nl2br(bi_e($v['text'])) ?></p>
                <?php else : ?>
                  <p class="verlauf__aktion"><?= bi_e($v['aktion']) ?><?= $v['text'] !== '' ? ': ' . bi_e($v['text']) : '' ?></p>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ol>
        <?php endif; ?>
      </section>

      <section class="block block--gefahr">
        <h2 class="rubrik">Löschen</h2>
        <p class="leise">Entfernt die Anmeldung mit Status, Notizen und Verlauf. Für den Fall, dass die Person die Löschung verlangt. Nicht rückgängig zu machen.</p>
        <form method="post" action="./">
          <?= bi_csrf($sitzung) ?>
          <input type="hidden" name="id" value="<?= bi_e($a['id']) ?>">
          <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">
          <label class="wahl">
            <input type="checkbox" name="bestaetigt" value="1" required>
            <span>Ja, endgültig löschen</span>
          </label>
          <button type="submit" name="aktion" value="loeschen" class="knopf knopf--gefahr">Anmeldung löschen</button>
        </form>
      </section>
    </div>
  </div>
  <p class="brotkrumen"><a href="<?= bi_e($zurueckHref) ?>">← Interessenten</a> · <a href="<?= bi_e($selbst) ?>">Neu laden</a></p>
    <?php
    bi_fuss();
}

// --- Adressen der Auswahl -------------------------------------------------

function bi_seite_adressen(array $sitzung, array $auswahl, string $zurueck, int $aussortiert): void
{
    bi_kopf('E-Mail-Adressen', $sitzung, 'liste', $aussortiert);
    $adressen = implode('; ', array_map(static fn (array $a): string => $a['email'], $auswahl));
    ?>
  <p class="brotkrumen"><a href="<?= bi_e($zurueck !== '' ? '?' . $zurueck : './') ?>">← Interessenten</a></p>
  <p class="rubrik">Auswahl</p>
  <h1><?= bi_e(bi_zahl(count($auswahl), 'E-Mail-Adresse', 'E-Mail-Adressen')) ?></h1>
  <p class="leise">Mit Semikolon getrennt, zum Einfügen in Outlook. Für Rundmails ins Feld «Bcc», damit niemand die Adressen der anderen sieht.</p>
  <p class="feld">
    <label for="adressen" class="visually-hidden">Adressen</label>
    <textarea id="adressen" rows="8" readonly class="adressen"><?= bi_e($adressen) ?></textarea>
  </p>
  <button type="button" class="knopf" data-kopieren="adressen" hidden>In die Zwischenablage</button>
    <?php
    bi_fuss();
}

// --- Erfassen -------------------------------------------------------------

function bi_seite_erfassen(array $sitzung, array $werte, array $fehler, int $aussortiert): void
{
    bi_kopf('Von Hand erfassen', $sitzung, 'erfassen', $aussortiert);
    $w = static fn (string $k): string => is_string($werte[$k] ?? null) ? $werte[$k] : '';
    $extras = is_array($werte['extras'] ?? null) ? $werte['extras'] : [];
    $meldungen = [
        'firstName' => 'Bitte Vornamen angeben.',
        'lastName' => 'Bitte Nachnamen angeben.',
        'email' => 'Bitte eine gültige E-Mail-Adresse angeben.',
        'consent' => 'Ohne Einverständnis darf die Anmeldung nicht auf die Liste.',
    ];
    $fehltext = static fn (string $k): string => isset($fehler[$k])
        ? '<span class="fehler">' . bi_e($meldungen[$k] ?? 'Bitte prüfen.') . '</span>'
        : '';
    $auswahl = static function (string $name, array $optionen) use ($w): string {
        $html = '<option value="">noch offen</option>';
        foreach ($optionen as $k => $t) {
            $html .= '<option value="' . bi_e((string) $k) . '"' . ((string) $k === $w($name) ? ' selected' : '') . '>' . bi_e($t) . '</option>';
        }
        return $html;
    };
    $flaeche = [];
    foreach (BI_FLAECHE as $m) {
        $flaeche[$m] = 'ab ' . $m . ' m²';
    }
    ?>
  <p class="rubrik">Im Birkenhain · Vermietung</p>
  <h1>Von Hand erfassen</h1>
  <p class="leise schmal">Für Interessentinnen und Interessenten, die anrufen, schreiben oder vorbeikommen. Ist die Adresse schon auf der Liste, werden ihre Angaben ersetzt.</p>

  <?php if ($fehler !== []) : ?>
    <p class="fehler" role="alert">Bitte die markierten Felder prüfen.</p>
  <?php endif; ?>

  <form method="post" action="./" class="formular erfassen">
    <?= bi_csrf($sitzung) ?>
    <fieldset class="block">
      <legend class="visually-hidden">Kontakt</legend>
      <p class="rubrik" aria-hidden="true">Kontakt</p>
      <div class="raster">
      <p class="feld"><label for="e-vorname">Vorname</label><input id="e-vorname" name="firstName" required maxlength="<?= LIMITS['name'] ?>" value="<?= bi_e($w('firstName')) ?>"><?= $fehltext('firstName') ?></p>
      <p class="feld"><label for="e-name">Name</label><input id="e-name" name="lastName" required maxlength="<?= LIMITS['name'] ?>" value="<?= bi_e($w('lastName')) ?>"><?= $fehltext('lastName') ?></p>
      <p class="feld"><label for="e-email">E-Mail</label><input id="e-email" name="email" type="email" required maxlength="<?= LIMITS['email'] ?>" value="<?= bi_e($w('email')) ?>"><?= $fehltext('email') ?></p>
      <p class="feld"><label for="e-telefon">Telefon</label><input id="e-telefon" name="phone" type="tel" maxlength="<?= LIMITS['phone'] ?>" value="<?= bi_e($w('phone')) ?>"></p>
      <p class="feld"><label for="e-sprache">Sprache</label>
        <select id="e-sprache" name="locale">
          <option value="de">Deutsch</option>
          <option value="en"<?= $w('locale') === 'en' ? ' selected' : '' ?>>Englisch</option>
        </select>
      </p>
      </div>
    </fieldset>

    <fieldset class="block">
      <legend class="visually-hidden">Wohnungswunsch</legend>
      <p class="rubrik" aria-hidden="true">Wohnungswunsch</p>
      <div class="raster">
      <p class="feld"><label for="e-zimmer">Zimmer</label><select id="e-zimmer" name="rooms"><?= $auswahl('rooms', array_combine(BI_ZIMMER, BI_ZIMMER)) ?></select></p>
      <p class="feld"><label for="e-flaeche">Fläche</label><select id="e-flaeche" name="area"><?= $auswahl('area', $flaeche) ?></select></p>
      <p class="feld"><label for="e-bezug">Bezug</label><select id="e-bezug" name="moveIn"><?= $auswahl('moveIn', BI_BEZUG) ?></select></p>
      <p class="feld"><label for="e-park">Einstellplatz</label><select id="e-park" name="parking"><?= $auswahl('parking', BI_PARKPLATZ) ?></select></p>
      <div class="feld feld--breit">
        <span class="label">Weitere Wünsche</span>
        <span class="wahlreihe">
        <?php foreach (BI_WUENSCHE as $k => $t) : ?>
          <label class="wahl"><input type="checkbox" name="extras[]" value="<?= bi_e($k) ?>"<?= in_array($k, $extras, true) ? ' checked' : '' ?>><span><?= bi_e($t) ?></span></label>
        <?php endforeach; ?>
        </span>
      </div>
      <p class="feld feld--breit"><label for="e-bemerkung">Bemerkung</label><textarea id="e-bemerkung" name="message" rows="4" maxlength="<?= LIMITS['message'] ?>"><?= bi_e($w('message')) ?></textarea></p>
      </div>
    </fieldset>

    <label class="wahl">
      <input type="checkbox" name="consent" value="1" required<?= isset($werte['consent']) ? ' checked' : '' ?>>
      <span>Die Person ist einverstanden, dass die Real North AG sie zu diesem Projekt kontaktiert.</span>
    </label>
    <?= $fehltext('consent') ?>
    <p><button type="submit" name="aktion" value="erfassen" class="knopf">Auf die Liste</button></p>
  </form>
    <?php
    bi_fuss();
}

// --- Auswertung -----------------------------------------------------------

/**
 * Eine Verteilung als waagrechte Balken. Eine Reihe, eine Farbe — darum
 * keine Legende; Beschriftung und Zahl stehen an jedem Balken.
 */
function bi_balken(string $titel, array $werte, array $beschriftung, int $offen = -1, string $offenText = 'noch offen'): void
{
    if ($offen >= 0) {
        $werte['__offen'] = $offen;
        $beschriftung['__offen'] = $offenText;
    }
    $max = max(1, ...array_values($werte));
    $summe = array_sum($werte);
    ?>
  <section class="diagramm">
    <h2 class="rubrik"><?= bi_e($titel) ?></h2>
    <table class="balken">
      <caption class="visually-hidden"><?= bi_e($titel) ?></caption>
      <tbody>
        <?php foreach ($werte as $k => $n) :
            $anteil = $summe > 0 ? (int) round($n / $summe * 100) : 0;
            $text = $beschriftung[$k] ?? (string) $k; ?>
          <tr<?= $k === '__offen' ? ' class="balken--offen"' : '' ?>>
            <th scope="row"><?= bi_e($text) ?></th>
            <td class="balken__spur" title="<?= bi_e($text . ': ' . $n . ' (' . $anteil . ' %)') ?>">
              <span class="balken__wert" style="width: <?= bi_e(number_format($n / $max * 100, 2, '.', '')) ?>%"></span>
            </td>
            <td class="zahl"><?= bi_e($n) ?></td>
            <td class="zahl leise"><?= bi_e($anteil) ?> %</td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </section>
    <?php
}

function bi_seite_auswertung(array $sitzung, array $kz, int $aussortiert): void
{
    bi_kopf('Auswertung', $sitzung, 'auswertung', $aussortiert);

    $zimmer = array_combine(BI_ZIMMER, array_map(static fn (string $z): string => $z . ' Zimmer', BI_ZIMMER));
    $flaeche = [];
    foreach (BI_FLAECHE as $m) {
        $flaeche[$m] = 'ab ' . $m . ' m²';
    }
    $wochen = $kz['wochen'];
    $max = max(1, ...array_map(static fn (array $w): int => $w['anzahl'], array_values($wochen)));
    ?>
  <p class="rubrik">Im Birkenhain · Vermietung</p>
  <h1>Auswertung</h1>
  <p class="leise"><?= bi_e(bi_zahl($kz['total'], 'Anmeldung', 'Anmeldungen')) ?>, Stand <?= bi_e(bh_zeit(time())) ?>. Anteile in Prozent der Anmeldungen; bei den Wünschen sind mehrere pro Person möglich.</p>

  <?php if ($kz['total'] === 0) : ?>
    <p class="leer">Noch keine Anmeldung.</p>
  <?php else : ?>

  <section class="diagramm diagramm--breit">
    <h2 class="rubrik">Eingänge pro Woche, letzte 12 Wochen</h2>
    <table class="saeulen">
      <caption class="visually-hidden">Anmeldungen pro Kalenderwoche</caption>
      <tbody>
        <tr class="saeulen__flaeche">
          <?php foreach ($wochen as $w) : ?>
            <td title="<?= bi_e('Woche ab ' . $w['von']->format('d.m.Y') . ': ' . $w['anzahl']) ?>">
              <span class="saeulen__spalte">
                <span class="saeulen__wert" style="height: <?= bi_e(number_format($w['anzahl'] / $max * 100, 2, '.', '')) ?>%">
                  <span class="saeulen__zahl"><?= bi_e($w['anzahl']) ?></span>
                </span>
              </span>
            </td>
          <?php endforeach; ?>
        </tr>
        <tr class="saeulen__achse">
          <?php foreach ($wochen as $w) : ?>
            <th scope="col">KW <?= bi_e($w['von']->format('W')) ?><br><span class="leise"><?= bi_e($w['von']->format('d.m.')) ?></span></th>
          <?php endforeach; ?>
        </tr>
      </tbody>
    </table>
  </section>

  <div class="diagramme">
    <?php
    bi_balken('Status', $kz['status'], BI_STATUS);
    bi_balken('Zimmer', $kz['zimmer'], $zimmer + ['andere' => 'andere'], $kz['offen']['zimmer']);
    bi_balken('Fläche', $kz['flaeche'], $flaeche + ['andere' => 'andere'], $kz['offen']['flaeche']);
    bi_balken('Bezug', $kz['bezug'], BI_BEZUG + ['andere' => 'Monatsangabe'], $kz['offen']['bezug']);
    bi_balken('Einstellplatz', $kz['parkplatz'], BI_PARKPLATZ + ['andere' => 'andere'], $kz['offen']['parkplatz']);
    bi_balken('Weitere Wünsche', $kz['wuensche'], BI_WUENSCHE);
    bi_balken('Sprache des Formulars', $kz['sprache'], ['de' => 'Deutsch', 'en' => 'Englisch']);
    ?>
  </div>
  <?php endif; ?>
    <?php
    bi_fuss();
}

// --- Aussortiert ----------------------------------------------------------

function bi_seite_aussortiert(array $sitzung, array $zeilen, string $meldung): void
{
    bi_kopf('Aussortiert', $sitzung, 'aussortiert', count($zeilen));
    ?>
  <p class="rubrik">Spamabwehr</p>
  <h1>Aussortiert</h1>
  <p class="leise schmal">Diese Anmeldungen hat die Spamabwehr zurückgehalten. Sie stehen nicht auf der Liste und erhalten keine Antwort. Steht jemand zu Unrecht hier: «Übernehmen». Nach 90 Tagen verschwinden sie von selbst.</p>

  <?php bi_hinweis($meldung); ?>

  <?php if ($zeilen === []) : ?>
    <p class="leer">Nichts aussortiert.</p>
  <?php else : ?>
    <div class="tabellenrahmen">
      <table class="tabelle">
        <thead>
          <tr>
            <th scope="col">Eingang</th>
            <th scope="col">Name</th>
            <th scope="col">E-Mail</th>
            <th scope="col" class="zahl">Punkte</th>
            <th scope="col">Gründe</th>
            <th scope="col">Bemerkung</th>
            <th scope="col"><span class="visually-hidden">Aktionen</span></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($zeilen as $z) : ?>
            <tr>
              <td class="zeit"><?= bi_e(bi_zeitpunkt($z['zeit'])) ?></td>
              <td><?= bi_e(trim($z['vorname'] . ' ' . $z['name'])) ?></td>
              <td><?= bi_e($z['email']) ?></td>
              <td class="zahl"><?= bi_e($z['punkte']) ?></td>
              <td class="gruende"><?= bi_e($z['gruende']) ?></td>
              <td class="bemerkung-kurz"><?= bi_e(mb_strimwidth(str_replace(["\r", "\n"], ' ', $z['bemerkung']), 0, 140, ' …')) ?></td>
              <td class="aktionen">
                <form method="post" action="./">
                  <?= bi_csrf($sitzung) ?>
                  <input type="hidden" name="spam" value="<?= bi_e($z['id']) ?>">
                  <button type="submit" name="aktion" value="spam_uebernehmen" class="knopf knopf--leise knopf--klein">Übernehmen</button>
                </form>
                <form method="post" action="./" data-bestaetigen="Diese aussortierte Anmeldung endgültig löschen?">
                  <?= bi_csrf($sitzung) ?>
                  <input type="hidden" name="spam" value="<?= bi_e($z['id']) ?>">
                  <button type="submit" name="aktion" value="spam_loeschen" class="textknopf">löschen</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
    <?php
    bi_fuss();
}

// --- Konten ---------------------------------------------------------------

function bi_seite_konten(array $sitzung, array $konten, int $aussortiert, string $meldung, array $neu = [], string $fehler = '', array $eingabe = [], string $pwFehler = ''): void
{
    bi_kopf('Konten', $sitzung, 'konten', $aussortiert);
    ?>
  <p class="rubrik">Zugang</p>
  <h1>Konten</h1>
  <p class="leise schmal">Jede Person mit eigenem Konto meldet sich mit ihrer E-Mail-Adresse an. Das Protokoll hält fest, wer was geändert hat. Der Hauptzugang (E-Mail leer lassen) bleibt daneben bestehen.</p>

  <?php bi_hinweis($meldung); ?>

  <?php if ($neu !== []) : ?>
    <section class="neues-passwort" role="status">
      <?= bi_registermarken() ?>
      <p class="rubrik">Passwort für <?= bi_e($neu['name']) ?></p>
      <p class="passwort"><code><?= bi_e($neu['passwort']) ?></code></p>
      <p class="leise">Wird nur jetzt angezeigt. Persönlich oder per Telefon weitergeben, nicht in derselben Mail wie die Adresse <?= bi_e($neu['email']) ?>. Anmelden unter dieser Adresse: <?= bi_e(bh_origin()) ?>/intern/</p>
    </section>
  <?php endif; ?>

  <div class="tabellenrahmen">
    <table class="tabelle">
      <thead>
        <tr>
          <th scope="col">Name</th>
          <th scope="col">E-Mail</th>
          <th scope="col">Angelegt</th>
          <th scope="col">Zuletzt angemeldet</th>
          <th scope="col"><span class="visually-hidden">Aktionen</span></th>
        </tr>
      </thead>
      <tbody>
        <?php if ($konten === []) : ?>
          <tr><td colspan="5" class="leise">Noch kein persönliches Konto.</td></tr>
        <?php endif; ?>
        <?php foreach ($konten as $k) : ?>
          <tr>
            <td><?= bi_e($k['name']) ?><?= (int) $k['id'] === $sitzung['benutzer_id'] ? ' <span class="marke">Sie</span>' : '' ?></td>
            <td><?= bi_e($k['email']) ?></td>
            <td class="zeit"><?= bi_e(bi_datum((int) $k['created_at'])) ?></td>
            <td class="zeit"><?= (int) $k['letzte_anmeldung'] > 0 ? bi_e(bi_zeitpunkt((int) $k['letzte_anmeldung'])) : '<span class="leise">noch nie</span>' ?></td>
            <td class="aktionen">
              <form method="post" action="./?seite=konten" data-bestaetigen="Neues Passwort für <?= bi_e($k['name']) ?> erzeugen? Das bisherige gilt danach nicht mehr.">
                <?= bi_csrf($sitzung) ?>
                <input type="hidden" name="konto" value="<?= bi_e($k['id']) ?>">
                <button type="submit" name="aktion" value="konto_zuruecksetzen" class="knopf knopf--leise knopf--klein">Neues Passwort</button>
              </form>
              <?php if ((int) $k['id'] !== $sitzung['benutzer_id']) : ?>
                <form method="post" action="./?seite=konten" data-bestaetigen="Konto von <?= bi_e($k['name']) ?> löschen?">
                  <?= bi_csrf($sitzung) ?>
                  <input type="hidden" name="konto" value="<?= bi_e($k['id']) ?>">
                  <button type="submit" name="aktion" value="konto_loeschen" class="textknopf">löschen</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="zweispaltig zweispaltig--gleich">
    <section class="block">
      <h2 class="rubrik">Konto hinzufügen</h2>
      <form method="post" action="./?seite=konten" class="formular">
        <?= bi_csrf($sitzung) ?>
        <p class="feld"><label for="k-name">Name</label><input id="k-name" name="name" required maxlength="80" value="<?= bi_e($eingabe['name'] ?? '') ?>"></p>
        <p class="feld"><label for="k-email">E-Mail</label><input id="k-email" name="email" type="email" required value="<?= bi_e($eingabe['email'] ?? '') ?>"></p>
        <?php if ($fehler !== '') : ?><p class="fehler" role="alert"><?= bi_e($fehler) ?></p><?php endif; ?>
        <button type="submit" name="aktion" value="konto_anlegen" class="knopf">Konto anlegen</button>
        <p class="leise">Das Passwort erzeugt der Server; es erscheint einmal hier oben.</p>
      </form>
    </section>

    <section class="block">
      <h2 class="rubrik">Eigenes Passwort</h2>
      <?php if ($sitzung['benutzer_id'] === 0) : ?>
        <p class="leise">Angemeldet mit dem Hauptzugang. Sein Passwort steht in der Serverkonfiguration (<code>list_password_hash</code> in <code>birkenhain-data/config.php</code>) und lässt sich hier nicht ändern.</p>
      <?php else : ?>
        <form method="post" action="./?seite=konten" class="formular">
          <?= bi_csrf($sitzung) ?>
          <input type="text" name="benutzername" autocomplete="username" value="" hidden>
          <p class="feld"><label for="p-alt">Bisheriges Passwort</label><input id="p-alt" name="alt" type="password" autocomplete="current-password" required></p>
          <p class="feld"><label for="p-neu">Neues Passwort</label><input id="p-neu" name="neu" type="password" autocomplete="new-password" minlength="<?= BI_PASSWORT_MIN ?>" required></p>
          <p class="feld"><label for="p-neu2">Neues Passwort wiederholen</label><input id="p-neu2" name="neu2" type="password" autocomplete="new-password" minlength="<?= BI_PASSWORT_MIN ?>" required></p>
          <?php if ($pwFehler !== '') : ?><p class="fehler" role="alert"><?= bi_e($pwFehler) ?></p><?php endif; ?>
          <button type="submit" name="aktion" value="passwort_aendern" class="knopf knopf--leise">Passwort ändern</button>
        </form>
      <?php endif; ?>
    </section>
  </div>
    <?php
    bi_fuss();
}

// --- Protokoll ------------------------------------------------------------

function bi_seite_protokoll(array $sitzung, array $zeilen, int $aussortiert): void
{
    bi_kopf('Protokoll', $sitzung, 'protokoll', $aussortiert);
    ?>
  <p class="rubrik">Nachvollziehbarkeit</p>
  <h1>Protokoll</h1>
  <p class="leise schmal">Die letzten 300 Einträge. Wird eine Anmeldung gelöscht, verschwinden ihre Zeilen mit; es bleibt nur der Vermerk der Löschung.</p>

  <?php if ($zeilen === []) : ?>
    <p class="leer">Noch kein Eintrag.</p>
  <?php else : ?>
    <div class="tabellenrahmen">
      <table class="tabelle">
        <thead>
          <tr>
            <th scope="col">Zeit</th>
            <th scope="col">Wer</th>
            <th scope="col">Was</th>
            <th scope="col">Betrifft</th>
            <th scope="col">Detail</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($zeilen as $z) : ?>
            <tr>
              <td class="zeit"><?= bi_e(bi_zeitpunkt($z['zeit'])) ?></td>
              <td><?= bi_e($z['benutzer']) ?></td>
              <td><?= bi_e($z['aktion']) ?></td>
              <td><?php if ($z['id'] > 0) : ?><a href="?id=<?= bi_e($z['id']) ?>"><?= bi_e($z['person'] !== '' ? $z['person'] : 'Nr. ' . $z['id']) ?></a><?php elseif (($z['haushalt'] ?? 0) > 0) : ?><a href="?haushalt=<?= bi_e($z['haushalt']) ?>"><?= bi_e($z['person'] !== '' ? $z['person'] : 'Haushalt') ?></a><?php endif; ?></td>
              <td><?= bi_e($z['detail']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
    <?php
    bi_fuss();
}

// --- Fehler ---------------------------------------------------------------

function bi_seite_fehler(int $code, string $titel, string $text, ?array $sitzung = null): void
{
    http_response_code($code);
    bi_kopf($titel, $sitzung);
    ?>
  <p class="rubrik">Fehler <?= bi_e($code) ?></p>
  <h1><?= bi_e($titel) ?></h1>
  <p class="schmal"><?= bi_e($text) ?></p>
  <p><a class="knopf knopf--leise" href="./">Zur Interessentenliste</a></p>
    <?php
    bi_fuss();
}
