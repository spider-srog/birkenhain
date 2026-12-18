<?php

/**
 * Baumeister — die Seiten im internen Bereich. Logik in `baumeister.php`.
 */

declare(strict_types=1);

if (!defined('BIRKENHAIN_ENTRY')) {
    http_response_code(404);
    exit;
}

function bb_unternav(string $aktiv): void
{
    $punkte = [
        'baumeister' => ['?seite=baumeister', 'Firmen'],
        'baumeister-import' => ['?seite=baumeister-import', 'Import'],
    ];
    echo '<nav class="unternav" aria-label="Baumeister">';
    foreach ($punkte as $k => [$href, $text]) {
        echo '<a href="' . bi_e($href) . '"' . ($k === $aktiv ? ' aria-current="page"' : '') . '>' . bi_e($text) . '</a>';
    }
    echo '</nav>';
}

function bb_status_marke(string $status): string
{
    return '<span class="status status--b-' . bi_e($status) . '">' . bi_e(BB_STATUS[$status] ?? $status) . '</span>';
}

function bb_aufruf_text(array $f): string
{
    if ($f['aufrufe'] === 0) {
        return '<span class="leise">nicht geöffnet</span>';
    }
    return '<span class="zeile-haupt">' . bi_e(bi_zahl($f['aufrufe'], 'Aufruf', 'Aufrufe')) . '</span>'
        . '<span class="zeile-neben">zuletzt ' . bi_e(bi_zeitpunkt($f['letzter_aufruf'])) . '</span>';
}

/** Antwort aus dem Begrüssungsfenster: Ja, Nein oder noch keine. */
function bb_mitrechnen_text(array $f): string
{
    if ($f['mitrechnen'] === '') {
        return '<span class="leise">' . ($f['aufrufe'] > 0 ? 'keine Antwort' : '—') . '</span>';
    }
    return '<span class="mitrechnen mitrechnen--' . bi_e($f['mitrechnen']) . '">' . bi_e(BB_MITRECHNEN[$f['mitrechnen']]) . '</span>'
        . '<span class="zeile-neben">' . bi_e(bi_zeitpunkt($f['mitrechnen_am'])) . '</span>';
}

// --- Liste ------------------------------------------------------------------

function bb_seite_liste(array $sitzung, array $alle, array $treffer, array $f, array $kz, array $meldungen, int $aussortiert, string $meldung): void
{
    bi_kopf('Baumeister', $sitzung, 'baumeister', $aussortiert);
    $zurueck = bb_filter_query($f);
    $ohne = $meldungen[0] ?? [];
    ?>
  <div class="titelzeile">
    <div>
      <p class="rubrik">Ausschreibung Aushub- und Baumeisterarbeiten · Februar 2027</p>
      <h1>Baumeister</h1>
    </div>
    <?php bb_unternav('baumeister'); ?>
  </div>

  <?php bi_hinweis($meldung); ?>

  <?php if ($alle === [] && $ohne === []) : ?>
    <p class="leer">Noch keine Firmen. Unter <a href="?seite=baumeister-import">Import</a> die Liste der angeschriebenen Baumeister einlesen.</p>
  <?php else : ?>

  <section class="kennzahlen kennzahlen--sechs" aria-label="Kennzahlen">
    <?= bi_registermarken() ?>
    <a class="kennzahl" href="?seite=baumeister">
      <span class="kennzahl__wert"><?= bi_e($kz['firmen']) ?></span>
      <span class="kennzahl__text">Angeschrieben</span>
    </a>
    <a class="kennzahl" href="?seite=baumeister&amp;merkmal=geoeffnet">
      <span class="kennzahl__wert"><?= bi_e($kz['geoeffnet']) ?><span class="kennzahl__von">/<?= bi_e($kz['firmen']) ?></span></span>
      <span class="kennzahl__text">QR-Code geöffnet</span>
    </a>
    <a class="kennzahl" href="?seite=baumeister&amp;merkmal=mitrechnen_ja">
      <span class="kennzahl__wert"><?= bi_e($kz['ja']) ?><span class="kennzahl__von">/<?= bi_e($kz['firmen']) ?></span></span>
      <span class="kennzahl__text">Mitrechnen: Ja · <?= bi_e($kz['nein']) ?> Nein</span>
    </a>
    <a class="kennzahl" href="?seite=baumeister&amp;merkmal=gemeldet">
      <span class="kennzahl__wert"><?= bi_e($kz['gemeldet']) ?><span class="kennzahl__von">/<?= bi_e($kz['firmen']) ?></span></span>
      <span class="kennzahl__text">Interesse gemeldet</span>
    </a>
    <a class="kennzahl" href="?seite=baumeister&amp;status=offerte">
      <span class="kennzahl__wert"><?= bi_e($kz['offerte']) ?></span>
      <span class="kennzahl__text">Offerte erhalten · <?= bi_e($kz['abgesagt']) ?> abgesagt</span>
    </a>
    <a class="kennzahl" href="#ohne-zuordnung">
      <span class="kennzahl__wert"><?= bi_e($kz['ohne']) ?></span>
      <span class="kennzahl__text">Meldungen ohne Code</span>
    </a>
  </section>

  <form class="filter" method="get" action="./" role="search">
    <input type="hidden" name="seite" value="baumeister">
    <p class="feld feld--suche">
      <label for="b-q">Suche</label>
      <input id="b-q" name="q" type="search" value="<?= bi_e($f['q']) ?>" placeholder="Firma, Ort, Code, Ansprechperson">
    </p>
    <?= bu_auswahl('kategorie', $f['kategorie'], BB_KATEGORIE, 'alle', 'Kategorie') ?>
    <?= bu_auswahl('status', $f['status'], ['aktiv' => 'ohne Absagen'] + BB_STATUS, 'alle', 'Status') ?>
    <?= bu_auswahl('merkmal', $f['merkmal'], [
        'geoeffnet' => 'QR-Code geöffnet',
        'nicht_geoeffnet' => 'nicht geöffnet',
        'gemeldet' => 'Ansprechperson gemeldet',
        'mitrechnen_ja' => 'Mitrechnen: Ja',
        'mitrechnen_nein' => 'Mitrechnen: Nein',
        'ohne_antwort' => 'geöffnet, ohne Antwort',
    ], 'alle', 'Merkmal') ?>
    <p class="filter__knoepfe">
      <button type="submit" class="knopf">Filtern</button>
      <?php if ($zurueck !== 'seite=baumeister') : ?><a class="knopf knopf--leise" href="?seite=baumeister">Zurücksetzen</a><?php endif; ?>
    </p>
  </form>

  <p class="zaehler">
    <?= bi_e(bi_zahl(count($treffer), 'Firma', 'Firmen')) ?>
    <a class="zaehler__export" href="?<?= bi_e(str_replace('seite=baumeister', 'seite=baumeister-csv', $zurueck)) ?>">Diese Liste als CSV</a>
  </p>

  <?php if ($treffer === []) : ?>
    <p class="leer">Keine Firma passt zu diesem Filter.</p>
  <?php else : ?>
  <div class="tabellenrahmen">
    <table class="tabelle tabelle--baumeister">
      <thead>
        <tr>
          <th scope="col">Firma</th>
          <th scope="col">Kat.</th>
          <th scope="col">Code</th>
          <th scope="col">QR-Code</th>
          <th scope="col">Mitrechnen</th>
          <th scope="col">Ansprechperson</th>
          <th scope="col">Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($treffer as $x) :
            $href = '?baumeister=' . $x['id'] . '&z=' . rawurlencode($zurueck);
            $m = $meldungen[$x['id']][0] ?? null;
            ?>
          <tr data-href="<?= bi_e($href) ?>"<?= $x['status'] === 'abgesagt' ? ' class="ist-erledigt"' : '' ?>>
            <td class="person">
              <a href="<?= bi_e($href) ?>"><?= bi_e($x['firma']) ?></a>
              <span class="zeile-neben"><?= bi_e(trim($x['plz'] . ' ' . $x['ort'])) ?></span>
            </td>
            <td><?= bi_e($x['kategorie']) ?></td>
            <td class="code"><?= bi_e($x['code']) ?></td>
            <td class="zeit"><?= bb_aufruf_text($x) ?></td>
            <td class="zeit"><?= bb_mitrechnen_text($x) ?></td>
            <td>
              <?php if ($m === null) : ?>
                <span class="leise">—</span>
              <?php else : ?>
                <span class="zeile-haupt"><?= bi_e($m['ansprechperson']) ?></span>
                <span class="zeile-neben"><?= bi_e($m['email']) ?></span>
              <?php endif; ?>
            </td>
            <td><?= bb_status_marke($x['status']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

  <h2 class="rubrik rubrik--abschnitt" id="ohne-zuordnung">Meldungen ohne Code</h2>
  <?php if ($ohne === []) : ?>
    <p class="leise">Keine. Wer über den QR-Code kommt, wird seiner Firma automatisch zugeordnet; hier landet nur, wer die Adresse von Hand eingibt.</p>
  <?php else : ?>
  <div class="tabellenrahmen">
    <table class="tabelle">
      <thead><tr><th scope="col">Eingang</th><th scope="col">Firma laut Meldung</th><th scope="col">Ansprechperson</th><th scope="col">Zuordnen</th></tr></thead>
      <tbody>
        <?php foreach ($ohne as $m) : ?>
          <tr>
            <td class="zeit"><?= bi_e(bi_zeitpunkt($m['created_at'])) ?></td>
            <td><?= bi_e($m['firma']) ?><?= $m['bemerkung'] !== '' ? '<span class="zeile-neben">' . bi_e(mb_strimwidth($m['bemerkung'], 0, 120, ' …')) . '</span>' : '' ?></td>
            <td><span class="zeile-haupt"><?= bi_e($m['ansprechperson']) ?><?= $m['funktion'] !== '' ? ', ' . bi_e($m['funktion']) : '' ?></span>
              <span class="zeile-neben"><a href="mailto:<?= bi_e($m['email']) ?>"><?= bi_e($m['email']) ?></a><?= $m['telefon'] !== '' ? ' · ' . bi_e($m['telefon']) : '' ?></span></td>
            <td>
              <form method="post" action="./?seite=baumeister" class="zuordnen">
                <?= bi_csrf($sitzung) ?>
                <input type="hidden" name="meldung" value="<?= bi_e($m['id']) ?>">
                <label class="visually-hidden" for="z-<?= bi_e($m['id']) ?>">Firma</label>
                <select id="z-<?= bi_e($m['id']) ?>" name="firma" required>
                  <option value="">Firma wählen</option>
                  <?php foreach ($alle as $x) : ?>
                    <option value="<?= bi_e($x['id']) ?>"><?= bi_e($x['firma'] . ', ' . $x['ort']) ?></option>
                  <?php endforeach; ?>
                </select>
                <button type="submit" name="aktion" value="baumeister_zuordnen" class="knopf knopf--leise knopf--klein">Zuordnen</button>
              </form>
              <form method="post" action="./?seite=baumeister" data-bestaetigen="Diese Meldung endgültig löschen?">
                <?= bi_csrf($sitzung) ?>
                <input type="hidden" name="meldung" value="<?= bi_e($m['id']) ?>">
                <button type="submit" name="aktion" value="baumeister_meldung_loeschen" class="textknopf">löschen</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <?php endif; ?>
    <?php
    bi_fuss();
}

// --- Eine Firma -------------------------------------------------------------

function bb_seite_firma(array $sitzung, array $x, array $meldungen, array $verlauf, string $zurueck, int $aussortiert, string $meldung): void
{
    bi_kopf($x['firma'], $sitzung, 'baumeister', $aussortiert);
    $zurueckHref = '?' . ($zurueck !== '' ? $zurueck : 'seite=baumeister');
    $link = bb_link($x['code']);
    ?>
  <p class="brotkrumen"><a href="<?= bi_e($zurueckHref) ?>">← Baumeister</a></p>

  <div class="titelzeile">
    <div>
      <p class="rubrik"><?= bi_e(BB_KATEGORIE[$x['kategorie']] ?? 'ohne Kategorie') ?> · Code <?= bi_e($x['code']) ?></p>
      <h1><?= bi_e($x['firma']) ?></h1>
    </div>
    <span><?= bb_status_marke($x['status']) ?></span>
  </div>

  <?php bi_hinweis($meldung); ?>

  <div class="zweispaltig">
    <div>
      <section class="block">
        <h2 class="rubrik">Interesse</h2>
        <?php if ($meldungen === []) : ?>
          <p class="leise">Noch keine Meldung über die Website.</p>
        <?php else : ?>
          <?php foreach ($meldungen as $m) : ?>
            <dl class="angaben">
              <dt>Eingang</dt><dd><?= bi_e(bi_zeitpunkt($m['created_at'])) ?></dd>
              <dt>Ansprechperson</dt><dd><?= bi_e($m['ansprechperson']) ?><?= $m['funktion'] !== '' ? ', ' . bi_e($m['funktion']) : '' ?></dd>
              <dt>E-Mail</dt><dd><a href="mailto:<?= bi_e($m['email']) ?>"><?= bi_e($m['email']) ?></a></dd>
              <?php if ($m['telefon'] !== '') : ?><dt>Telefon</dt><dd><a href="tel:<?= bi_e(preg_replace('/[^\d+]/', '', $m['telefon'])) ?>"><?= bi_e($m['telefon']) ?></a></dd><?php endif; ?>
              <?php if ($m['firma'] !== $x['firma']) : ?><dt>Firma laut Meldung</dt><dd><?= bi_e($m['firma']) ?></dd><?php endif; ?>
              <?php if ($m['bemerkung'] !== '') : ?><dt>Bemerkung</dt><dd class="bemerkung"><?= nl2br(bi_e($m['bemerkung'])) ?></dd><?php endif; ?>
            </dl>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>

      <section class="block">
        <h2 class="rubrik">Mitrechnen</h2>
        <p>Frage im Begrüssungsfenster auf birkenhain.ch: «Haben Sie Interesse mitzurechnen?»</p>
        <dl class="angaben">
          <dt>Antwort</dt><dd><?= $x['mitrechnen'] !== '' ? bb_mitrechnen_text($x) : '<span class="leise">' . ($x['aufrufe'] > 0 ? 'noch keine' : 'QR-Code noch nicht geöffnet') . '</span>' ?></dd>
        </dl>
      </section>

      <section class="block">
        <h2 class="rubrik">QR-Code</h2>
        <dl class="angaben">
          <dt>Geöffnet</dt><dd><?= $x['aufrufe'] > 0 ? bi_e(bi_zahl($x['aufrufe'], 'Mal', 'Mal')) : '<span class="leise">noch nicht</span>' ?></dd>
          <?php if ($x['aufrufe'] > 0) : ?>
            <dt>Erstmals</dt><dd><?= bi_e(bi_zeitpunkt($x['erster_aufruf'])) ?></dd>
            <dt>Zuletzt</dt><dd><?= bi_e(bi_zeitpunkt($x['letzter_aufruf'])) ?></dd>
          <?php endif; ?>
          <dt>Link</dt><dd><code><?= bi_e($link) ?></code></dd>
          <dt>Brief</dt><dd><?= $x['brief_am'] !== '' ? 'versandt am ' . bi_e(bb_datum_ch($x['brief_am'])) : '<span class="leise">ohne Datum</span>' ?></dd>
        </dl>
      </section>

      <section class="block">
        <h2 class="rubrik">Notiz</h2>
        <form method="post" action="./" class="formular">
          <?= bi_csrf($sitzung) ?>
          <input type="hidden" name="baumeister" value="<?= bi_e($x['id']) ?>">
          <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">
          <p class="feld"><label for="b-notiz" class="visually-hidden">Notiz</label>
            <textarea id="b-notiz" name="text" rows="3" maxlength="<?= BI_NOTIZ_MAX ?>" required placeholder="Telefonat, Rückfrage, Abmachung …"></textarea></p>
          <button type="submit" name="aktion" value="baumeister_notiz" class="knopf knopf--leise">Notiz speichern</button>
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
                      <input type="hidden" name="baumeister" value="<?= bi_e($x['id']) ?>">
                      <input type="hidden" name="notiz" value="<?= bi_e($v['id']) ?>">
                      <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">
                      <button type="submit" name="aktion" value="baumeister_notiz_loeschen" class="textknopf">löschen</button>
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
    </div>

    <div>
      <form method="post" action="./" class="formular">
        <?= bi_csrf($sitzung) ?>
        <input type="hidden" name="baumeister" value="<?= bi_e($x['id']) ?>">
        <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">
        <section class="block block--flaeche">
          <h2 class="rubrik">Status</h2>
          <fieldset class="statuswahl-raster">
            <legend class="visually-hidden">Status</legend>
            <?php foreach (BB_STATUS as $k => $t) : ?>
              <label class="wahl"><input type="radio" name="status" value="<?= bi_e($k) ?>"<?= $k === $x['status'] ? ' checked' : '' ?>><span><?= bi_e($t) ?></span></label>
            <?php endforeach; ?>
          </fieldset>
          <p class="speichern"><button type="submit" name="aktion" value="baumeister_status" class="knopf">Status speichern</button>
            <?php if ($x['geaendert_at'] > 0) : ?><span class="leise">Zuletzt <?= bi_e(bi_zeitpunkt($x['geaendert_at'])) ?> von <?= bi_e($x['geaendert_von']) ?></span><?php endif; ?></p>
        </section>
      </form>

      <section class="block">
        <h2 class="rubrik">Anschrift</h2>
        <p class="anschrift"><?= bi_e($x['firma']) ?><br>
          <?php if ($x['zusatz'] !== '') : ?><?= bi_e($x['zusatz']) ?><br><?php endif; ?>
          <?= bi_e($x['strasse']) ?><br><?= bi_e(trim($x['plz'] . ' ' . $x['ort'])) ?></p>
        <p class="kontaktlinks">
          <?php if ($x['telefon'] !== '') : ?><a href="tel:<?= bi_e(preg_replace('/[^\d+]/', '', $x['telefon'])) ?>"><?= bi_e($x['telefon']) ?></a> <?php endif; ?>
          <?php if ($x['web'] !== '') : ?><a href="https://<?= bi_e(preg_replace('~^https?://~i', '', $x['web'])) ?>" rel="noopener noreferrer" target="_blank"><?= bi_e(preg_replace('~^https?://~i', '', $x['web'])) ?></a><?php endif; ?>
        </p>
        <p class="leise">Stammdaten ändern über den <a href="?seite=baumeister-import">Import</a>.</p>
      </section>
    </div>
  </div>
    <?php
    bi_fuss();
}

// --- Import -----------------------------------------------------------------

function bb_seite_import(array $sitzung, int $aussortiert, string $meldung, string $fehler = ''): void
{
    bi_kopf('Import Baumeister', $sitzung, 'baumeister', $aussortiert);
    ?>
  <div class="titelzeile">
    <div>
      <p class="rubrik">Baumeister</p>
      <h1>Import</h1>
    </div>
    <?php bb_unternav('baumeister-import'); ?>
  </div>

  <?php bi_hinweis($meldung); ?>
  <?php if ($fehler !== '') : ?><p class="fehler" role="alert"><?= bi_e($fehler) ?></p><?php endif; ?>

  <div class="zweispaltig">
    <section class="block">
      <h2 class="rubrik">Datei einlesen</h2>
      <p class="leise">CSV mit Kopfzeile, Semikolon oder Komma. Spalten: <code><?= bi_e(implode(';', BB_IMPORT_SPALTEN)) ?></code>. Pflicht sind <code>code</code> und <code>firma</code>.</p>
      <form method="post" action="./?seite=baumeister-import" enctype="multipart/form-data" class="formular">
        <?= bi_csrf($sitzung) ?>
        <p class="feld"><label for="b-datei">Datei</label><input id="b-datei" name="datei" type="file" accept=".csv,text/csv"></p>
        <p class="feld"><label for="b-daten">oder Inhalt einfügen</label><textarea id="b-daten" name="daten" rows="8" spellcheck="false"></textarea></p>
        <button type="submit" name="aktion" value="baumeister_import" class="knopf">Einlesen</button>
      </form>
    </section>
    <section class="block">
      <h2 class="rubrik">Was der Import tut</h2>
      <ul class="liste">
        <li>Neue Codes legt er als Firma mit Status «Angeschrieben» an.</li>
        <li>Bei bekannten Codes führt er Name, Anschrift, Kategorie, Telefon, Web und Briefdatum nach.</li>
        <li>Status, Aufrufe, Meldungen und Notizen fasst er nie an.</li>
        <li>Wer im Import fehlt, bleibt auf der Liste.</li>
        <li>Der Code ist sechsstellig, aus den Zeichen <code><?= bi_e(BB_CODE_ZEICHEN) ?></code>, und steckt im QR-Code des Briefs. Eingetippt wird er nie.</li>
      </ul>
    </section>
  </div>
    <?php
    bi_fuss();
}
