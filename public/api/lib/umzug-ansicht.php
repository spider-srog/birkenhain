<?php

/**
 * Umzugsplanung — die Seiten. Logik in `umzug.php`.
 */

declare(strict_types=1);

if (!defined('BIRKENHAIN_ENTRY')) {
    http_response_code(404);
    exit;
}

function bu_unternav(string $aktiv, array $kz = []): void
{
    $punkte = [
        'umzug' => ['?seite=umzug', 'Haushalte'],
        'zielwohnungen' => ['?seite=zielwohnungen', 'Zielwohnungen'],
        'umzug-import' => ['?seite=umzug-import', 'Import'],
    ];
    echo '<nav class="unternav" aria-label="Umzugsplanung">';
    foreach ($punkte as $k => [$href, $text]) {
        echo '<a href="' . bi_e($href) . '"' . ($k === $aktiv ? ' aria-current="page"' : '') . '>' . bi_e($text) . '</a>';
    }
    echo '</nav>';
}

function bu_status_marke(string $status): string
{
    return '<span class="status status--u-' . bi_e($status) . '">' . bi_e(BU_STATUS[$status] ?? $status) . '</span>';
}

/** Vertrag: befristet oder gekündigt, hervorgehoben. */
function bu_vertrag_marke(array $h): string
{
    $html = '';
    if ($h['befristet_bis'] !== '') {
        $vor = bu_vor_abbruch($h['befristet_bis']);
        $html .= '<span class="befristet' . ($vor ? ' befristet--vor' : '') . '" title="'
            . bi_e($vor ? 'Läuft vor dem voraussichtlichen Abbruch aus' : 'Läuft erst nach dem voraussichtlichen Abbruch aus') . '">'
            . 'befristet bis ' . bi_e(bu_datum_ch($h['befristet_bis'])) . '</span>';
    }
    if ($h['gekuendigt_per'] !== '') {
        $html .= ' <span class="marke marke--stark">gekündigt per ' . bi_e(bu_datum_ch($h['gekuendigt_per'])) . '</span>';
    }
    return $html;
}

function bu_website_marke(?array $t): string
{
    if ($t === null) {
        return '';
    }
    $text = $t['art'] === 'email' ? 'angemeldet' : 'Name gleich';
    $titel = $t['art'] === 'email'
        ? 'Über die Website angemeldet (gleiche E-Mail-Adresse)'
        : 'Eine Anmeldung auf denselben Namen — wahrscheinlich, nicht sicher';
    return '<a class="marke marke--link" href="?id=' . bi_e($t['id']) . '" title="' . bi_e($titel) . '">' . bi_e($text) . '</a>';
}

function bu_auswahl(string $name, string $wert, array $optionen, string $leer, string $label): string
{
    $html = '<p class="feld feld--filter"><label for="u-' . bi_e($name) . '">' . bi_e($label) . '</label>'
        . '<select id="u-' . bi_e($name) . '" name="' . bi_e($name) . '" data-sofort><option value="">' . bi_e($leer) . '</option>';
    foreach ($optionen as $k => $t) {
        $html .= '<option value="' . bi_e((string) $k) . '"' . ((string) $k === $wert ? ' selected' : '') . '>' . bi_e($t) . '</option>';
    }
    return $html . '</select></p>';
}

// --- Haushalte -----------------------------------------------------------

function bu_seite_liste(array $sitzung, array $alle, array $treffer, array $f, array $kz, array $website, int $aussortiert, string $meldung): void
{
    bi_kopf('Umzug', $sitzung, 'umzug', $aussortiert);
    $adressen = [];
    foreach ($alle as $h) {
        $adressen[$h['adresse']] = $h['adresse'];
    }
    ksort($adressen, SORT_NATURAL);
    $zurueck = bu_filter_query($f);
    ?>
  <div class="titelzeile">
    <div>
      <p class="rubrik">Abbruch Islerenstrasse · voraussichtlich <?= bi_e(bu_datum_ch(bu_abbruch())) ?></p>
      <h1>Umzugsplanung</h1>
    </div>
    <?php bu_unternav('umzug'); ?>
  </div>

  <form class="abbruch" method="post" action="./?seite=umzug">
    <?= bi_csrf($sitzung) ?>
    <label for="u-abbruch">Abbruch voraussichtlich</label>
    <input id="u-abbruch" name="abbruch" inputmode="numeric" placeholder="TT.MM.JJJJ" value="<?= bi_e(bu_datum_ch(bu_abbruch())) ?>">
    <button type="submit" name="aktion" value="abbruch" class="knopf knopf--leise knopf--klein">Übernehmen</button>
    <span class="leise">Massgebend für «endet vor dem Abbruch» und «frei vor dem Abbruch».</span>
  </form>

  <?php bi_hinweis($meldung); ?>

  <?php if ($alle === []) : ?>
    <p class="leer">Noch keine Haushalte. Unter <a href="?seite=umzug-import">Import</a> die Mieterliste einlesen.</p>
  <?php else : ?>

  <section class="kennzahlen kennzahlen--fuenf" aria-label="Kennzahlen">
    <?= bi_registermarken() ?>
    <a class="kennzahl" href="?seite=umzug">
      <span class="kennzahl__wert"><?= bi_e($kz['haushalte']) ?></span>
      <span class="kennzahl__text">Haushalte</span>
    </a>
    <a class="kennzahl" href="?seite=umzug&amp;merkmal=unerfasst">
      <span class="kennzahl__wert"><?= bi_e($kz['erfasst']) ?><span class="kennzahl__von">/<?= bi_e($kz['haushalte']) ?></span></span>
      <span class="kennzahl__text">Haushalt erfasst · <?= bi_e($kz['personen']) ?> Personen, <?= bi_e($kz['kinder']) ?> Kinder</span>
    </a>
    <a class="kennzahl" href="?seite=umzug&amp;merkmal=befristet">
      <span class="kennzahl__wert"><?= bi_e($kz['befristet']) ?></span>
      <span class="kennzahl__text">Befristet · <?= bi_e($kz['befristet_vor_abbruch']) ?> enden vorher</span>
    </a>
    <a class="kennzahl" href="?seite=umzug&amp;merkmal=website">
      <span class="kennzahl__wert"><?= bi_e($kz['website']) ?></span>
      <span class="kennzahl__text">Auf der Website angemeldet</span>
    </a>
    <a class="kennzahl" href="?seite=umzug&amp;status=zugesagt">
      <span class="kennzahl__wert"><?= bi_e($kz['zugesagt']) ?><span class="kennzahl__von">/<?= bi_e($kz['haushalte']) ?></span></span>
      <span class="kennzahl__text">Lösung gefunden · <?= bi_e($kz['mit_ziel']) ?> mit Ziel</span>
    </a>
  </section>

  <form class="filter" method="get" action="./" role="search">
    <input type="hidden" name="seite" value="umzug">
    <p class="feld feld--suche">
      <label for="u-q">Suche</label>
      <input id="u-q" name="q" type="search" value="<?= bi_e($f['q']) ?>" placeholder="Name, Telefon, E-Mail, Bemerkung">
    </p>
    <?= bu_auswahl('adresse', $f['adresse'], $adressen, 'alle', 'Haus') ?>
    <?= bu_auswahl('status', $f['status'], ['aktiv' => 'noch ohne Lösung'] + BU_STATUS, 'alle', 'Status') ?>
    <?= bu_auswahl('ziel', $f['ziel'], ['offen' => 'noch offen'] + BU_ZIEL, 'alle', 'Ziel') ?>
    <?= bu_auswahl('merkmal', $f['merkmal'], [
        'befristet' => 'befristeter Vertrag',
        'kinder' => 'mit Kindern',
        'unerfasst' => 'Haushalt nicht erfasst',
        'website' => 'auf der Website angemeldet',
        'einwendung' => 'Einwendung unterschrieben',
        'gemeinde' => 'Mieterin Gemeinde',
    ], 'alle', 'Merkmal') ?>
    <?= bu_auswahl('sort', $f['sort'] === 'adresse' ? '' : $f['sort'], ['mieter' => 'Name', 'seit' => 'Mieter seit', 'zimmer' => 'Zimmer', 'status' => 'Status'], 'Adresse', 'Sortierung') ?>
    <p class="filter__knoepfe">
      <button type="submit" class="knopf">Filtern</button>
      <?php if ($zurueck !== 'seite=umzug') : ?><a class="knopf knopf--leise" href="?seite=umzug">Zurücksetzen</a><?php endif; ?>
    </p>
  </form>

  <p class="zaehler">
    <?= bi_e(bi_zahl(count($treffer), 'Haushalt', 'Haushalte')) ?>
    <a class="zaehler__export" href="?<?= bi_e(str_replace('seite=umzug', 'seite=umzug-csv', $zurueck)) ?>">Diese Liste als CSV</a>
  </p>

  <?php if ($treffer === []) : ?>
    <p class="leer">Kein Haushalt passt zu diesem Filter.</p>
  <?php else : ?>
  <div class="tabellenrahmen">
    <table class="tabelle tabelle--umzug">
      <thead>
        <tr>
          <th scope="col">Wohnung heute</th>
          <th scope="col">Mieter</th>
          <th scope="col">Haushalt</th>
          <th scope="col">Mieter seit</th>
          <th scope="col">Vertrag</th>
          <th scope="col">Website</th>
          <th scope="col">Ziel</th>
          <th scope="col">Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($treffer as $h) :
            $href = '?haushalt=' . $h['id'] . '&z=' . rawurlencode($zurueck);
            $haushalt = bu_haushalt_text($h);
            $jahre = bu_jahre_seit($h['mieter_seit']);
            $klassen = array_filter([
                $h['befristet_bis'] !== '' ? 'ist-befristet' : '',
                in_array($h['status'], ['umgezogen', 'eigene'], true) ? 'ist-erledigt' : '',
            ]);
            ?>
          <tr data-href="<?= bi_e($href) ?>"<?= $klassen !== [] ? ' class="' . bi_e(implode(' ', $klassen)) . '"' : '' ?>>
            <td>
              <span class="zeile-haupt"><?= bi_e($h['adresse']) ?>, <?= bi_e($h['geschoss']) ?></span>
              <span class="zeile-neben"><?= bi_e(implode(' · ', array_filter([
                  $h['zimmer'] !== '' ? $h['zimmer'] . ' Zi.' : '',
                  $h['flaeche'] !== '' ? $h['flaeche'] . ' m²' : '',
                  $h['miete'] !== '' ? 'CHF ' . number_format((float) $h['miete'], 0, '.', "'") : '',
              ]))) ?></span>
            </td>
            <td class="person">
              <a href="<?= bi_e($href) ?>"><?= bi_e($h['mieter']) ?></a>
              <?php if ($h['weitere'] !== '') : ?><span class="zeile-neben"><?= bi_e($h['weitere']) ?></span><?php endif; ?>
              <?php if ($h['einwendung'] === 1) : ?><span class="marke" title="Einwendung gegen den Gestaltungsplan unterschrieben">Einwendung</span><?php endif; ?>
            </td>
            <td><?= $haushalt !== '' ? bi_e($haushalt) : '<span class="leise">nicht erfasst</span>' ?></td>
            <td class="zeit"><?= $h['mieter_seit'] !== '' ? bi_e(bu_datum_ch($h['mieter_seit'])) . '<span class="zeile-neben">' . bi_e($jahre === 0 ? 'unter 1 Jahr' : ($jahre === 1 ? '1 Jahr' : $jahre . ' Jahre')) . '</span>' : '<span class="leise">unbekannt</span>' ?></td>
            <td><?= bu_vertrag_marke($h) ?></td>
            <td><?= bu_website_marke($website[$h['id']] ?? null) ?></td>
            <td class="ziel"><?= bi_e(bu_ziel_text($h)) ?><?= $h['umzug_per'] !== '' ? '<span class="zeile-neben">per ' . bi_e(bu_datum_ch($h['umzug_per'])) . '</span>' : '' ?></td>
            <td><?= bu_status_marke($h['status']) ?></td>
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

// --- Ein Haushalt ---------------------------------------------------------

function bu_seite_haushalt(array $sitzung, array $h, array $wohnungen, array $verlauf, ?array $website, string $zurueck, int $aussortiert, string $meldung, array $fehler = [], array $eingabe = []): void
{
    bi_kopf($h['mieter'], $sitzung, 'umzug', $aussortiert);
    $zurueckHref = '?' . ($zurueck !== '' ? $zurueck : 'seite=umzug');
    $w = static function (string $k) use ($h, $eingabe): string {
        if (array_key_exists($k, $eingabe)) {
            return is_string($eingabe[$k]) ? $eingabe[$k] : '';
        }
        $v = $h[$k];
        if (in_array($k, ['mieter_seit', 'befristet_bis', 'umzug_per'], true)) {
            return bu_datum_ch((string) $v);
        }
        return $v === null ? '' : (string) $v;
    };
    $fehltext = static fn (string $k): string => isset($fehler[$k]) ? '<span class="fehler">' . bi_e($fehler[$k]) . '</span>' : '';
    $alter = bu_kinder_alter($h['kinder']);
    $nachLiegenschaft = [];
    foreach ($wohnungen as $z) {
        $nachLiegenschaft[$z['liegenschaft']][] = $z;
    }
    ?>
  <p class="brotkrumen"><a href="<?= bi_e($zurueckHref) ?>">← Umzugsplanung</a></p>

  <div class="titelzeile">
    <div>
      <p class="rubrik"><?= bi_e($h['adresse']) ?>, <?= bi_e($h['geschoss']) ?> · <?= bi_e($h['wohnung']) ?></p>
      <h1><?= bi_e($h['mieter']) ?></h1>
    </div>
    <span><?= bu_vertrag_marke($h) ?> <?= bu_status_marke($h['status']) ?></span>
  </div>

  <?php bi_hinweis($meldung); ?>
  <?php if ($fehler !== []) : ?><p class="fehler" role="alert">Nicht gespeichert: bitte die markierten Felder prüfen.</p><?php endif; ?>

  <div class="zweispaltig">
    <div>
      <section class="block">
        <h2 class="rubrik">Wohnung heute</h2>
        <dl class="angaben">
          <dt>Liegenschaft</dt><dd><?= bi_e($h['liegenschaft']) ?> <span class="leise">· <?= bi_e($h['verwaltung']) ?></span></dd>
          <dt>Adresse</dt><dd><?= bi_e($h['adresse']) ?>, <?= bi_e($h['geschoss']) ?></dd>
          <dt>Wohnung</dt><dd><?= bi_e(implode(' · ', array_filter([$h['wohnung'], $h['zimmer'] !== '' ? $h['zimmer'] . ' Zimmer' : '', $h['flaeche'] !== '' ? $h['flaeche'] . ' m²' : '']))) ?></dd>
          <dt>Miete brutto</dt><dd><?= $h['miete'] !== '' ? 'CHF ' . bi_e(number_format((float) $h['miete'], 0, '.', "'")) : '<span class="leise">unbekannt</span>' ?></dd>
          <dt>Nebenobjekte</dt><dd><?= $h['nebenobjekte'] !== '' ? bi_e($h['nebenobjekte']) : '<span class="leise">keine</span>' ?></dd>
        </dl>
      </section>

      <section class="block<?= $h['befristet_bis'] !== '' ? ' block--befristet' : '' ?>">
        <h2 class="rubrik">Vertrag</h2>
        <dl class="angaben">
          <dt>Mieter seit</dt><dd><?php $j = bu_jahre_seit($h['mieter_seit']); ?><?= $h['mieter_seit'] !== '' ? bi_e(bu_datum_ch($h['mieter_seit'])) . ' <span class="leise">(' . bi_e($j === 0 ? 'unter 1 Jahr' : ($j === 1 ? '1 Jahr' : $j . ' Jahre')) . ')</span>' : '<span class="leise">unbekannt</span>' ?></dd>
          <dt>Befristet</dt><dd><?= $h['befristet_bis'] !== '' ? '<strong>bis ' . bi_e(bu_datum_ch($h['befristet_bis'])) . '</strong>' . (bu_vor_abbruch($h['befristet_bis']) ? ' — läuft vor dem Abbruch aus' : ' — läuft länger als bis zum Abbruch') : 'nein' ?></dd>
          <?php if ($h['gekuendigt_per'] !== '') : ?><dt>Gekündigt</dt><dd><strong>per <?= bi_e(bu_datum_ch($h['gekuendigt_per'])) ?></strong></dd><?php endif; ?>
          <dt>Vertragsparteien</dt><dd><?= $h['personen_vertrag'] !== '' ? bi_e($h['personen_vertrag']) : '<span class="leise">nicht bekannt</span>' ?></dd>
          <dt>Einwendung</dt><dd><?= $h['einwendung'] === null ? '<span class="leise">unbekannt</span>' : ($h['einwendung'] === 1 ? 'unterschrieben' : 'nein') ?></dd>
        </dl>
      </section>

      <section class="block">
        <h2 class="rubrik">Website</h2>
        <?php if ($website === null) : ?>
          <p class="leise">Keine Anmeldung über birkenhain.ch gefunden — weder mit einer der E-Mail-Adressen noch auf denselben Namen.</p>
        <?php else : ?>
          <p><a href="?id=<?= bi_e($website['id']) ?>"><?= bi_e($website['name']) ?></a> hat sich auf die Interessentenliste gesetzt<?= $website['art'] === 'name' ? ' — erkannt am Namen, nicht an der E-Mail-Adresse; bitte prüfen' : '' ?>.</p>
        <?php endif; ?>
      </section>

      <?php if ($h['hinweis'] !== '') : ?>
      <section class="block">
        <h2 class="rubrik">Hinweis aus der Liste</h2>
        <p class="bemerkung"><?= nl2br(bi_e($h['hinweis'])) ?></p>
      </section>
      <?php endif; ?>

      <section class="block">
        <h2 class="rubrik">Notiz</h2>
        <form method="post" action="./" class="formular">
          <?= bi_csrf($sitzung) ?>
          <input type="hidden" name="haushalt" value="<?= bi_e($h['id']) ?>">
          <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">
          <p class="feld"><label for="h-notiz" class="visually-hidden">Notiz</label>
            <textarea id="h-notiz" name="text" rows="3" maxlength="<?= BI_NOTIZ_MAX ?>" required placeholder="Gespräch, Wunsch, Abmachung …"></textarea></p>
          <button type="submit" name="aktion" value="haushalt_notiz" class="knopf knopf--leise">Notiz speichern</button>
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
                      <input type="hidden" name="haushalt" value="<?= bi_e($h['id']) ?>">
                      <input type="hidden" name="notiz" value="<?= bi_e($v['id']) ?>">
                      <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">
                      <button type="submit" name="aktion" value="haushalt_notiz_loeschen" class="textknopf">löschen</button>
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
        <input type="hidden" name="haushalt" value="<?= bi_e($h['id']) ?>">
        <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">

        <section class="block block--flaeche">
          <h2 class="rubrik">Umzug</h2>
          <fieldset class="statuswahl-raster">
            <legend class="visually-hidden">Status</legend>
            <?php foreach (BU_STATUS as $k => $t) : ?>
              <label class="wahl"><input type="radio" name="status" value="<?= bi_e($k) ?>"<?= $k === ($eingabe['status'] ?? $h['status']) ? ' checked' : '' ?>><span><?= bi_e($t) ?></span></label>
            <?php endforeach; ?>
          </fieldset>
          <p class="feld"><label for="h-zielart">Ziel</label>
            <select id="h-zielart" name="ziel_art">
              <option value="">noch offen</option>
              <?php foreach (BU_ZIEL as $k => $t) : ?>
                <option value="<?= bi_e($k) ?>"<?= $k === $w('ziel_art') ? ' selected' : '' ?>><?= bi_e($t) ?></option>
              <?php endforeach; ?>
            </select></p>
          <p class="feld"><label for="h-zielwohnung">Zielwohnung (bei Wohnung der Real North AG)</label>
            <select id="h-zielwohnung" name="ziel_wohnung_id">
              <option value="">keine gewählt</option>
              <?php foreach ($nachLiegenschaft as $liegenschaft => $liste) : ?>
                <optgroup label="<?= bi_e($liegenschaft) ?>">
                  <?php foreach ($liste as $z) :
                      $andere = array_filter($z['zugeteilt'], static fn (array $x): bool => $x['id'] !== $h['id']);
                      $stand = match ($z['status']) {
                          'leer' => 'leer',
                          'gekuendigt', 'befristet' => 'frei ab ' . bu_datum_ch($z['frei_ab']),
                          'vermietet_ab' => 'neu vermietet ab ' . bu_datum_ch($z['frei_ab']),
                          default => 'belegt',
                      };
                      $text = $z['adresse'] . ', ' . $z['geschoss'] . ' · ' . ($z['zimmer'] !== '' ? $z['zimmer'] . ' Zi.' : $z['objektart'])
                          . ($z['flaeche'] !== '' ? ', ' . $z['flaeche'] . ' m²' : '') . ' · ' . $stand
                          . ($andere !== [] ? ' · zugeteilt: ' . implode(', ', array_column($andere, 'mieter')) : '');
                      ?>
                    <option value="<?= bi_e($z['id']) ?>"<?= (string) $z['id'] === $w('ziel_wohnung_id') ? ' selected' : '' ?>><?= bi_e($text) ?></option>
                  <?php endforeach; ?>
                </optgroup>
              <?php endforeach; ?>
            </select></p>
          <p class="feld"><label for="h-zieltext">Ziel, Angabe</label>
            <input id="h-zieltext" name="ziel_text" maxlength="300" value="<?= bi_e($w('ziel_text')) ?>" placeholder="z. B. Haus 03, 3.5 Zimmer · oder: zieht nach Bremgarten"></p>
          <p class="feld"><label for="h-umzug">Umzug per</label>
            <input id="h-umzug" name="umzug_per" inputmode="numeric" placeholder="TT.MM.JJJJ" value="<?= bi_e($w('umzug_per')) ?>"><?= $fehltext('umzug_per') ?></p>
        </section>

        <section class="block">
          <h2 class="rubrik">Haushalt</h2>
          <div class="raster raster--zwei">
            <p class="feld"><label for="h-erw">Erwachsene</label>
              <input id="h-erw" name="erwachsene" inputmode="numeric" maxlength="2" value="<?= bi_e($w('erwachsene')) ?>" placeholder="leer = unbekannt"><?= $fehltext('erwachsene') ?></p>
            <p class="feld"><label for="h-kinder">Kinder: Jahrgang oder Alter</label>
              <input id="h-kinder" name="kinder" value="<?= bi_e($w('kinder')) ?>" placeholder="z. B. 2015, 2019 oder 7, 11"><?= $fehltext('kinder') ?>
              <?php if ($alter !== []) : ?><span class="feld__hilfe">heute <?= bi_e(implode(', ', $alter)) ?> Jahre alt; beim Abbruch etwa <?= bi_e(implode(', ', array_map(static fn (int $a): int => $a + (int) substr(bu_abbruch(), 0, 4) - bu_jahr(), $alter))) ?></span><?php endif; ?></p>
          </div>
          <p class="feld"><label for="h-einw">Einwendung gegen den Gestaltungsplan</label>
            <select id="h-einw" name="einwendung">
              <option value="">unbekannt</option>
              <option value="1"<?= $w('einwendung') === '1' ? ' selected' : '' ?>>unterschrieben</option>
              <option value="0"<?= $w('einwendung') === '0' ? ' selected' : '' ?>>nein</option>
            </select></p>
          <p class="feld"><label for="h-bem">Bemerkung</label>
            <textarea id="h-bem" name="bemerkung" rows="4" maxlength="4000" placeholder="Wünsche, Einschränkungen, Haustiere, Arbeitsweg, Schule …"><?= bi_e($w('bemerkung')) ?></textarea></p>
        </section>

        <section class="block">
          <h2 class="rubrik">Kontakt und Vertrag</h2>
          <p class="feld"><label for="h-mieter">Mieterin / Mieter</label><input id="h-mieter" name="mieter" required maxlength="120" value="<?= bi_e($w('mieter')) ?>"><?= $fehltext('mieter') ?></p>
          <p class="feld"><label for="h-weitere">Weitere Personen im Vertrag</label><input id="h-weitere" name="weitere" maxlength="300" value="<?= bi_e($w('weitere')) ?>"></p>
          <p class="feld"><label for="h-tel">Telefon</label><input id="h-tel" name="telefon" maxlength="200" value="<?= bi_e($w('telefon')) ?>"></p>
          <p class="feld"><label for="h-mail">E-Mail</label><input id="h-mail" name="email" maxlength="300" value="<?= bi_e($w('email')) ?>"></p>
          <div class="raster raster--zwei">
            <p class="feld"><label for="h-seit">Mieter seit</label><input id="h-seit" name="mieter_seit" placeholder="TT.MM.JJJJ" value="<?= bi_e($w('mieter_seit')) ?>"><?= $fehltext('mieter_seit') ?></p>
            <p class="feld"><label for="h-befr">Befristet bis</label><input id="h-befr" name="befristet_bis" placeholder="TT.MM.JJJJ" value="<?= bi_e($w('befristet_bis')) ?>"><?= $fehltext('befristet_bis') ?></p>
          </div>
          <?php if ($h['telefon'] !== '' || $h['email'] !== '') : ?>
            <p class="kontaktlinks">
              <?php foreach (bu_adressen($h['email']) as $mail) : ?><a href="mailto:<?= bi_e($mail) ?>"><?= bi_e($mail) ?></a> <?php endforeach; ?>
              <?php foreach (preg_split('/\s*,\s*/', $h['telefon']) ?: [] as $tel) : if ($tel === '') { continue; } ?><a href="tel:<?= bi_e(preg_replace('/[^\d+]/', '', $tel)) ?>"><?= bi_e($tel) ?></a> <?php endforeach; ?>
            </p>
          <?php endif; ?>
        </section>

        <p class="speichern"><button type="submit" name="aktion" value="haushalt_speichern" class="knopf">Speichern</button>
          <?php if ($h['geaendert_at'] > 0) : ?><span class="leise">Zuletzt geändert <?= bi_e(bi_zeitpunkt($h['geaendert_at'])) ?> von <?= bi_e($h['geaendert_von']) ?></span><?php endif; ?></p>
      </form>

      <section class="block block--gefahr">
        <h2 class="rubrik">Entfernen</h2>
        <p class="leise">Nimmt den Haushalt mit Notizen und Verlauf aus der Planung, etwa nach dem Auszug. Ein neuer Import legt ihn wieder an, solange er im Mieterspiegel steht.</p>
        <form method="post" action="./">
          <?= bi_csrf($sitzung) ?>
          <input type="hidden" name="haushalt" value="<?= bi_e($h['id']) ?>">
          <input type="hidden" name="zurueck" value="<?= bi_e($zurueck) ?>">
          <label class="wahl"><input type="checkbox" name="bestaetigt" value="1" required><span>Ja, entfernen</span></label>
          <button type="submit" name="aktion" value="haushalt_loeschen" class="knopf knopf--gefahr">Haushalt entfernen</button>
        </form>
      </section>
    </div>
  </div>
    <?php
    bi_fuss();
}

// --- Zielwohnungen --------------------------------------------------------

function bu_seite_zielwohnungen(array $sitzung, array $alle, array $f, int $aussortiert): void
{
    bi_kopf('Zielwohnungen', $sitzung, 'umzug', $aussortiert);
    $liegenschaften = [];
    $zimmer = [];
    foreach ($alle as $z) {
        $liegenschaften[$z['liegenschaft']] = $z['liegenschaft'];
        if ($z['zimmer'] !== '') {
            $zimmer[$z['zimmer']] = $z['zimmer'] . ' Zimmer';
        }
    }
    ksort($zimmer, SORT_NUMERIC);
    $treffer = array_values(array_filter($alle, static function (array $z) use ($f): bool {
        if ($f['liegenschaft'] !== '' && $z['liegenschaft'] !== $f['liegenschaft']) {
            return false;
        }
        if ($f['zimmer'] !== '' && $z['zimmer'] !== $f['zimmer']) {
            return false;
        }
        return match ($f['frei']) {
            'vorher' => $z['frei_vor_abbruch'],
            'zugeteilt' => $z['zugeteilt'] !== [],
            'frei' => $z['zugeteilt'] === [],
            default => true,
        };
    }));
    $kz = ['total' => count($alle), 'leer' => 0, 'vorher' => 0, 'zugeteilt' => 0];
    foreach ($alle as $z) {
        $kz['leer'] += $z['status'] === 'leer' ? 1 : 0;
        $kz['vorher'] += $z['frei_vor_abbruch'] ? 1 : 0;
        $kz['zugeteilt'] += $z['zugeteilt'] !== [] ? 1 : 0;
    }
    ?>
  <div class="titelzeile">
    <div>
      <p class="rubrik">Wohnungen der übrigen Liegenschaften · Stand GaraioREM</p>
      <h1>Zielwohnungen</h1>
    </div>
    <?php bu_unternav('zielwohnungen'); ?>
  </div>

  <?php if ($alle === []) : ?>
    <p class="leer">Noch keine Zielwohnungen. Unter <a href="?seite=umzug-import">Import</a> einlesen.</p>
  <?php else : ?>
  <section class="kennzahlen" aria-label="Kennzahlen">
    <?= bi_registermarken() ?>
    <a class="kennzahl" href="?seite=zielwohnungen"><span class="kennzahl__wert"><?= bi_e($kz['total']) ?></span><span class="kennzahl__text">Wohnungen</span></a>
    <a class="kennzahl" href="?seite=zielwohnungen&amp;frei=vorher"><span class="kennzahl__wert"><?= bi_e($kz['vorher']) ?></span><span class="kennzahl__text">Frei vor dem Abbruch · <?= bi_e($kz['leer']) ?> leer</span></a>
    <a class="kennzahl" href="?seite=zielwohnungen&amp;frei=zugeteilt"><span class="kennzahl__wert"><?= bi_e($kz['zugeteilt']) ?></span><span class="kennzahl__text">Einem Haushalt zugeteilt</span></a>
    <a class="kennzahl" href="?seite=zielwohnungen&amp;frei=frei"><span class="kennzahl__wert"><?= bi_e($kz['total'] - $kz['zugeteilt']) ?></span><span class="kennzahl__text">Ohne Zuteilung</span></a>
  </section>
  <p class="leise schmal">«Frei vor dem Abbruch» heisst: heute leer, oder gekündigt bzw. befristet bis spätestens <?= bi_e(bu_datum_ch(bu_abbruch())) ?>. Alle übrigen Wohnungen sind unbefristet vermietet; sie werden frei, wenn die Mieterschaft kündigt. Den neuen Stand bringt ein neuer Import aus GaraioREM.</p>

  <form class="filter" method="get" action="./">
    <input type="hidden" name="seite" value="zielwohnungen">
    <?= bu_auswahl('liegenschaft', $f['liegenschaft'], $liegenschaften, 'alle', 'Liegenschaft') ?>
    <?= bu_auswahl('zimmer', $f['zimmer'], $zimmer, 'alle', 'Zimmer') ?>
    <?= bu_auswahl('frei', $f['frei'], ['vorher' => 'frei vor dem Abbruch', 'frei' => 'ohne Zuteilung', 'zugeteilt' => 'zugeteilt'], 'alle', 'Belegung') ?>
    <p class="filter__knoepfe"><button type="submit" class="knopf">Filtern</button></p>
  </form>

  <p class="zaehler"><?= bi_e(bi_zahl(count($treffer), 'Wohnung', 'Wohnungen')) ?></p>
  <div class="tabellenrahmen">
    <table class="tabelle">
      <thead>
        <tr>
          <th scope="col">Objekt</th>
          <th scope="col">Liegenschaft</th>
          <th scope="col">Adresse</th>
          <th scope="col">Geschoss</th>
          <th scope="col" class="zahl">Zimmer</th>
          <th scope="col" class="zahl">Fläche</th>
          <th scope="col" class="zahl">Miete brutto</th>
          <th scope="col">Belegung</th>
          <th scope="col">Zugeteilt</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($treffer as $z) : ?>
          <tr<?= $z['frei_vor_abbruch'] ? ' class="ist-frei"' : '' ?>>
            <td class="nowrap"><?= bi_e($z['schluessel']) ?><?= $z['objektart'] !== 'Wohnung' ? '<span class="zeile-neben">' . bi_e($z['objektart']) . '</span>' : '' ?></td>
            <td><?= bi_e($z['liegenschaft']) ?></td>
            <td><?= bi_e($z['adresse']) ?></td>
            <td class="nowrap"><?= bi_e($z['geschoss']) ?></td>
            <td class="zahl"><?= bi_e($z['zimmer']) ?></td>
            <td class="zahl"><?= $z['flaeche'] !== '' ? bi_e($z['flaeche']) . ' m²' : '' ?></td>
            <td class="zahl"><?= $z['miete'] !== '' ? bi_e(number_format((float) $z['miete'], 0, '.', "'")) : '' ?></td>
            <td class="nowrap"><?php
              echo match ($z['status']) {
                  'leer' => '<span class="befristet befristet--vor">leer</span>',
                  'gekuendigt' => '<span class="befristet' . ($z['frei_vor_abbruch'] ? ' befristet--vor' : '') . '">gekündigt, frei ab ' . bi_e(bu_datum_ch($z['frei_ab'])) . '</span>',
                  'befristet' => '<span class="befristet' . ($z['frei_vor_abbruch'] ? ' befristet--vor' : '') . '">befristet, frei ab ' . bi_e(bu_datum_ch($z['frei_ab'])) . '</span>',
                  'vermietet_ab' => 'neu vermietet ab ' . bi_e(bu_datum_ch($z['frei_ab'])),
                  default => 'belegt' . ($z['belegt_seit'] !== '' ? '<span class="zeile-neben">seit ' . bi_e(bu_datum_ch($z['belegt_seit'])) . '</span>' : ''),
              };
            ?></td>
            <td><?php foreach ($z['zugeteilt'] as $x) : ?><a href="?haushalt=<?= bi_e($x['id']) ?>"><?= bi_e($x['mieter']) ?></a> <span class="leise">(<?= bi_e(BU_STATUS[$x['status']] ?? '') ?>)</span><br><?php endforeach; ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
    <?php
    bi_fuss();
}

// --- Import ---------------------------------------------------------------

function bu_seite_import(array $sitzung, array $importe, int $aussortiert, string $meldung, string $fehler = ''): void
{
    bi_kopf('Import Umzugsplanung', $sitzung, 'umzug', $aussortiert);
    ?>
  <div class="titelzeile">
    <div>
      <p class="rubrik">Umzugsplanung</p>
      <h1>Import</h1>
    </div>
    <?php bu_unternav('umzug-import'); ?>
  </div>

  <?php bi_hinweis($meldung); ?>
  <?php if ($fehler !== '') : ?><p class="fehler" role="alert"><?= bi_e($fehler) ?></p><?php endif; ?>

  <div class="zweispaltig">
    <section class="block">
      <h2 class="rubrik">Datei einlesen</h2>
      <p class="leise">JSON mit den Listen <code>haushalte</code> und <code>zielwohnungen</code>, aufbereitet aus GaraioREM, dem Mieterspiegel und der Liste der Islerenstrasse 18/20.</p>
      <form method="post" action="./?seite=umzug-import" enctype="multipart/form-data" class="formular">
        <?= bi_csrf($sitzung) ?>
        <p class="feld"><label for="i-datei">Datei</label><input id="i-datei" name="datei" type="file" accept=".json,application/json"></p>
        <p class="feld"><label for="i-daten">oder Inhalt einfügen</label><textarea id="i-daten" name="daten" rows="6" spellcheck="false"></textarea></p>
        <button type="submit" name="aktion" value="umzug_import" class="knopf">Einlesen</button>
      </form>
    </section>
    <section class="block">
      <h2 class="rubrik">Was der Import tut</h2>
      <ul class="liste">
        <li>Neue Haushalte und Zielwohnungen legt er an.</li>
        <li>Bei bestehenden Haushalten führt er Wohnung, Miete, Vertragsparteien, Nebenobjekte und Kündigung nach.</li>
        <li>Kontakt, «Mieter seit» und «Befristet bis» füllt er nur, wo noch nichts steht.</li>
        <li>Haushalt, Kinder, Status, Ziel und Bemerkungen fasst er nie an.</li>
        <li>Wer im Import fehlt, bleibt in der Planung, bis ihn jemand entfernt.</li>
      </ul>
    </section>
  </div>

  <?php if ($importe !== []) : ?>
  <h2 class="rubrik">Bisherige Importe</h2>
  <div class="tabellenrahmen">
    <table class="tabelle">
      <thead><tr><th scope="col">Zeit</th><th scope="col">Wer</th><th scope="col">Stand</th><th scope="col" class="zahl">Haushalte neu</th><th scope="col" class="zahl">nachgeführt</th><th scope="col" class="zahl">Zielwohnungen</th><th scope="col">Quelle</th></tr></thead>
      <tbody>
        <?php foreach ($importe as $i) : ?>
          <tr>
            <td class="zeit"><?= bi_e(bi_zeitpunkt((int) $i['zeit'])) ?></td>
            <td><?= bi_e($i['benutzer']) ?></td>
            <td class="zeit"><?= bi_e(bu_datum_ch((string) $i['stand'])) ?></td>
            <td class="zahl"><?= bi_e($i['haushalte_neu']) ?></td>
            <td class="zahl"><?= bi_e($i['haushalte_aktualisiert']) ?></td>
            <td class="zahl"><?= bi_e($i['wohnungen']) ?></td>
            <td><?= bi_e($i['quelle']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
    <?php
    bi_fuss();
}
