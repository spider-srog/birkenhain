<?php

/**
 * /api/baumeister.php — das Begrüssungsfenster auf birkenhain.ch.
 *
 * Wer über den QR-Code im Schreiben an die Baumeister kommt, trägt das
 * Cookie `bh_baumeister` mit dem Code seiner Firma (gesetzt von
 * `/baumeister/`). Das Skript der statischen Seiten fragt nur dann hier an.
 *
 *   GET   → {"ok":true,"firma":"…","antwort":""|"ja"|"nein"} oder 404
 *   POST  {"antwort":"ja"|"nein"} → {"ok":true,"antwort":"…"}
 *
 * Die Antwort steht im internen Bereich unter «Baumeister». Gegen fremde
 * Seiten schützen SameSite=Lax (das Cookie fehlt bei einem POST von
 * aussen) und der Abgleich von Origin und Host.
 */

declare(strict_types=1);

define('BIRKENHAIN_ENTRY', true);

require __DIR__ . '/lib/baumeister.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

function ba_antwort(int $status, array $daten): never
{
    http_response_code($status);
    echo json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Kommt der POST von dieser Website? Ohne Origin-Header (alte Browser) zählt der Host. */
function ba_gleiche_herkunft(): bool
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') === 'same-origin';
    }
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
    $originPort = parse_url($origin, PHP_URL_PORT);
    $vergleich = $originHost . ($originPort !== null ? ':' . $originPort : '');
    return $host !== '' && ($vergleich === $host || $originHost === $host);
}

$methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    $firma = bb_firma_aus_cookie();

    if ($methode === 'GET' || $methode === 'HEAD') {
        if ($firma === null) {
            ba_antwort(404, ['ok' => false]);
        }
        ba_antwort(200, ['ok' => true, 'firma' => $firma['firma'], 'antwort' => $firma['mitrechnen']]);
    }

    if ($methode !== 'POST') {
        header('Allow: GET, POST');
        ba_antwort(405, ['ok' => false]);
    }

    if (!ba_gleiche_herkunft()) {
        ba_antwort(403, ['ok' => false]);
    }

    if (bh_bump('baumeister-antwort:' . bh_client_ip()) > RATE_MAX_IP * 3) {
        ba_antwort(429, ['ok' => false]);
    }

    if ($firma === null) {
        ba_antwort(404, ['ok' => false]);
    }

    $art = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    $daten = str_contains($art, 'application/json')
        ? json_decode((string) file_get_contents('php://input', false, null, 0, 1024), true)
        : $_POST;
    $antwort = is_array($daten) && is_string($daten['antwort'] ?? null) ? strtolower(trim($daten['antwort'])) : '';
    if (!isset(BB_MITRECHNEN[$antwort])) {
        ba_antwort(422, ['ok' => false]);
    }

    bb_mitrechnen($firma, $antwort);
    ba_antwort(200, ['ok' => true, 'antwort' => $antwort]);
} catch (Throwable $fehler) {
    bh_log('Baumeister: ' . $fehler->getMessage());
    ba_antwort(500, ['ok' => false]);
}
