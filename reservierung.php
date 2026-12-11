<?php
declare(strict_types=1);

/**
 * Rahmi's Café & Lounge, Reservierungsanfrage
 * 1. Prüft das Formular (POST)
 * 2. Schickt die Anfrage an das Café (Text-E-Mail, Antworten gehen direkt an den Gast)
 * 3. Schickt dem Gast eine Eingangsbestätigung im Stil der Website (HTML + Text)
 * Hosting: IONOS (PHP 8). Antwort immer als JSON: {"ok": true} oder {"ok": false, "error": "..."}.
 */

// ── Konfiguration ──────────────────────────────────────────────
$empfaenger   = 'info@rahmiscafe.de';          // Café: bekommt die Anfragen, ist auch Absender
$website      = 'https://rahmiscafe.de';
$logoUrl      = $website . '/assets/logo/rahmis-logo-mail.png';
$telefonAnz   = '01590 6787517';
$telefonLink  = '+4915906787517';
$whatsapp     = 'https://wa.me/4915906787517';
$maxProStunde = 5;                              // Schutz vor Missbrauch: Anfragen pro IP und Stunde
// ───────────────────────────────────────────────────────────────

ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function antwort(int $status, array $daten): never
{
    http_response_code($status);
    echo json_encode($daten, JSON_UNESCAPED_UNICODE);
    exit;
}

function anzeigename(string $name): string
{
    return '=?UTF-8?B?' . base64_encode($name) . '?=';
}

function feld(string $name, int $maxLaenge = 200): string
{
    $wert = isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
    $wert = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $wert) ?? '';
    return mb_substr($wert, 0, $maxLaenge);
}

function h(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

// Einfache Begrenzung pro IP (ohne Datenbank, IP wird nur als Hash gespeichert)
function zuVieleAnfragen(int $max): bool
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unbekannt';
    $datei = sys_get_temp_dir() . '/rahmis_res_' . hash('sha256', $ip . __FILE__) . '.json';
    $jetzt = time();
    $zeiten = [];
    if (is_file($datei)) {
        $gelesen = json_decode((string)@file_get_contents($datei), true);
        if (is_array($gelesen)) {
            $zeiten = array_values(array_filter($gelesen, fn($t) => is_int($t) && $t > $jetzt - 3600));
        }
    }
    if (count($zeiten) >= $max) {
        return true;
    }
    $zeiten[] = $jetzt;
    @file_put_contents($datei, json_encode($zeiten), LOCK_EX);
    return false;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    antwort(405, ['ok' => false, 'error' => 'Nur POST-Anfragen sind erlaubt.']);
}

// Honeypot: für Menschen unsichtbar. Ausgefüllt = Bot. Erfolg melden, nichts senden.
if (feld('website') !== '') {
    antwort(200, ['ok' => true]);
}

$vorname   = feld('vorname', 60);
$nachname  = feld('nachname', 60);
$email     = feld('email', 160);
$telefon   = feld('telefon', 40);
$datum     = feld('datum', 10);
$uhrzeit   = feld('uhrzeit', 5);
$personen  = feld('personen', 2);
$anmerkungen = isset($_POST['anmerkungen']) && is_string($_POST['anmerkungen'])
    ? mb_substr(trim(preg_replace('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $_POST['anmerkungen']) ?? ''), 0, 1000)
    : '';

$fehler = [];
if ($vorname === '')  { $fehler[] = 'vorname'; }
if ($nachname === '') { $fehler[] = 'nachname'; }
if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) { $fehler[] = 'email'; }

$tz = new DateTimeZone('Europe/Berlin');
$tag = DateTimeImmutable::createFromFormat('!Y-m-d', $datum, $tz);
$heute = new DateTimeImmutable('today', $tz);
if ($tag === false || $tag->format('Y-m-d') !== $datum || $tag < $heute) { $fehler[] = 'datum'; }

$erlaubteZeiten = [];
for ($minuten = 9 * 60; $minuten <= 19 * 60; $minuten += 30) {
    $erlaubteZeiten[] = sprintf('%02d:%02d', intdiv($minuten, 60), $minuten % 60);
}
if (!in_array($uhrzeit, $erlaubteZeiten, true)) { $fehler[] = 'uhrzeit'; }

if (!ctype_digit($personen) || (int)$personen < 1 || (int)$personen > 8) { $fehler[] = 'personen'; }

if ($fehler) {
    antwort(400, ['ok' => false, 'error' => 'Bitte prüfen Sie Ihre Angaben.', 'felder' => $fehler]);
}

if (filter_var($empfaenger, FILTER_VALIDATE_EMAIL) === false) {
    antwort(500, ['ok' => false, 'error' => 'Das Formular ist noch nicht eingerichtet.']);
}

if (zuVieleAnfragen($maxProStunde)) {
    antwort(429, ['ok' => false, 'error' => 'Zu viele Anfragen. Bitte rufen Sie uns an: ' . $telefonAnz]);
}

$name = $vorname . ' ' . $nachname;
$wochentage = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
$datumDeutsch = $tag->format('d.m.Y');
$datumLang = $wochentage[(int)$tag->format('w')] . ', ' . $datumDeutsch;
$personenText = $personen . ($personen === '1' ? ' Person' : ' Personen');

// ═══════════════════════════════════════════════════════════════
// 1) E-Mail an das Café
// ═══════════════════════════════════════════════════════════════
$betreffCafe = 'Reservierungsanfrage: ' . $name . ', ' . $datumDeutsch . ', ' . $uhrzeit . ' Uhr, ' . $personen . ' Pers.';

$textCafe = "Neue Reservierungsanfrage über die Website\n"
          . "==========================================\n\n"
          . "Name:        $name\n"
          . "E-Mail:      $email\n"
          . "Telefon:     " . ($telefon !== '' ? $telefon : 'nicht angegeben') . "\n"
          . "Datum:       $datumLang\n"
          . "Uhrzeit:     $uhrzeit Uhr\n"
          . "Personen:    $personen\n\n"
          . "Anmerkungen:\n" . ($anmerkungen !== '' ? $anmerkungen : 'keine') . "\n\n"
          . "--\nDer Gast hat automatisch eine Eingangsbestätigung bekommen.\n"
          . "Antworten Sie direkt auf diese E-Mail, um die Reservierung zu bestätigen.\n";

$kopfCafe = [
    'MIME-Version'              => '1.0',
    'Content-Type'              => 'text/plain; charset=UTF-8',
    'Content-Transfer-Encoding' => '8bit',
    'From'                      => anzeigename("Website Rahmi's Café") . " <$empfaenger>",
    'Reply-To'                  => anzeigename($name) . " <$email>",
    'X-Mailer'                  => 'PHP/' . PHP_MAJOR_VERSION,
];

$gesendet = mail(
    $empfaenger,
    mb_encode_mimeheader($betreffCafe, 'UTF-8', 'B'),
    $textCafe,
    $kopfCafe,
    '-f' . $empfaenger
);

if (!$gesendet) {
    antwort(500, ['ok' => false, 'error' => 'Die E-Mail konnte nicht gesendet werden.']);
}

// ═══════════════════════════════════════════════════════════════
// 2) Eingangsbestätigung an den Gast (Fehler hier stoppen nichts:
//    die Anfrage ist beim Café angekommen)
// ═══════════════════════════════════════════════════════════════
$betreffGast = "Ihre Reservierungsanfrage bei Rahmi's Café";

$textGast = "Hallo $vorname,\n\n"
          . "vielen Dank für Ihre Reservierungsanfrage. Wir haben sie erhalten und melden uns innerhalb von 24 Stunden bei Ihnen, um Ihre Reservierung zu bestätigen.\n\n"
          . "Ihre Anfrage\n"
          . "Datum:     $datumLang\n"
          . "Uhrzeit:   $uhrzeit Uhr\n"
          . "Personen:  $personenText\n\n"
          . "Bitte beachten Sie: Ihre Reservierung ist erst nach unserer Bestätigung verbindlich.\n\n"
          . "Sie möchten etwas ändern? Antworten Sie einfach auf diese E-Mail, schreiben Sie uns per WhatsApp ($whatsapp) oder rufen Sie uns an: $telefonAnz.\n\n"
          . "Wir freuen uns auf Ihren Besuch!\n"
          . "Ihr Team von Rahmi's Café & Lounge\n\n"
          . "Hauptstraße 55, 77704 Oberkirch\n"
          . "Täglich 09:00 bis 20:00 Uhr\n"
          . "$website\n\n"
          . "Impressum: $website/impressum\n"
          . "Datenschutz: $website/datenschutz\n";

$hVorname = h($vorname);
$hDatum   = h($datumLang);
$hZeit    = h($uhrzeit);
$hPers    = h($personenText);

$htmlGast = <<<HTML
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>Ihre Reservierungsanfrage bei Rahmi's Café</title>
</head>
<body style="margin:0;padding:0;background:#E8D9C3;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">Wir haben Ihre Anfrage erhalten und melden uns innerhalb von 24 Stunden.</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#E8D9C3;">
<tr><td align="center" style="padding:32px 12px;">

  <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#FDF0E6;">

    <!-- Logo -->
    <tr><td align="center" style="padding:40px 32px 8px;">
      <img src="{$logoUrl}" width="260" alt="Rahmi's Café &amp; Lounge" style="display:block;width:260px;max-width:80%;height:auto;border:0;">
    </td></tr>

    <!-- Titel -->
    <tr><td align="center" style="padding:24px 32px 0;font-family:Arial,Helvetica,sans-serif;font-size:13px;font-weight:bold;letter-spacing:2px;text-transform:uppercase;color:#6B5444;">
      Reservierungsanfrage erhalten
    </td></tr>
    <tr><td align="center" style="padding:10px 32px 0;font-family:Georgia,'Times New Roman',serif;font-size:34px;line-height:1.2;color:#3B2A20;">
      Vielen Dank, {$hVorname}!
    </td></tr>
    <tr><td align="center" style="padding:16px 0 0;">
      <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td style="width:40px;height:1px;background:#3B2A20;font-size:0;line-height:0;">&nbsp;</td></tr></table>
    </td></tr>

    <!-- Text -->
    <tr><td style="padding:24px 40px 0;font-family:Arial,Helvetica,sans-serif;font-size:17px;line-height:1.65;color:#3B2A20;text-align:center;">
      Wir haben Ihre Reservierungsanfrage erhalten und melden uns <strong>innerhalb von 24&nbsp;Stunden</strong> bei Ihnen, um Ihre Reservierung zu bestätigen.
    </td></tr>

    <!-- Zusammenfassung -->
    <tr><td style="padding:28px 40px 0;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#FFFCF9;border:1px solid #E1CFB5;">
        <tr><td colspan="2" style="padding:20px 24px 8px;font-family:Arial,Helvetica,sans-serif;font-size:13px;font-weight:bold;letter-spacing:2px;text-transform:uppercase;color:#6B5444;">Ihre Anfrage</td></tr>
        <tr>
          <td style="padding:8px 24px;font-family:Arial,Helvetica,sans-serif;font-size:16px;color:#6B5444;border-top:1px solid #EFE3D2;width:110px;">Datum</td>
          <td style="padding:8px 24px 8px 0;font-family:Arial,Helvetica,sans-serif;font-size:16px;font-weight:bold;color:#3B2A20;border-top:1px solid #EFE3D2;">{$hDatum}</td>
        </tr>
        <tr>
          <td style="padding:8px 24px;font-family:Arial,Helvetica,sans-serif;font-size:16px;color:#6B5444;border-top:1px solid #EFE3D2;">Uhrzeit</td>
          <td style="padding:8px 24px 8px 0;font-family:Arial,Helvetica,sans-serif;font-size:16px;font-weight:bold;color:#3B2A20;border-top:1px solid #EFE3D2;">{$hZeit} Uhr</td>
        </tr>
        <tr>
          <td style="padding:8px 24px 20px;font-family:Arial,Helvetica,sans-serif;font-size:16px;color:#6B5444;border-top:1px solid #EFE3D2;">Personen</td>
          <td style="padding:8px 24px 20px 0;font-family:Arial,Helvetica,sans-serif;font-size:16px;font-weight:bold;color:#3B2A20;border-top:1px solid #EFE3D2;">{$hPers}</td>
        </tr>
      </table>
    </td></tr>

    <tr><td style="padding:20px 40px 0;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.6;color:#6B5444;text-align:center;">
      Bitte beachten Sie: Ihre Reservierung ist erst nach unserer Bestätigung verbindlich.
    </td></tr>

    <!-- Kontakt -->
    <tr><td style="padding:32px 40px 0;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#3B2A20;text-align:center;">
      Sie möchten etwas ändern? Antworten Sie einfach auf diese E-Mail oder melden Sie sich direkt bei uns.
    </td></tr>
    <tr><td align="center" style="padding:20px 32px 0;">
      <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
        <td style="padding:0 6px 10px;">
          <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
            <td bgcolor="#25D366" style="background:#25D366;padding:16px 22px;font-family:Arial,Helvetica,sans-serif;font-size:14px;font-weight:bold;letter-spacing:1px;white-space:nowrap;">
              <a href="{$whatsapp}" style="color:#FFFFFF;text-decoration:none;text-transform:uppercase;">WhatsApp</a>
            </td>
          </tr></table>
        </td>
        <td style="padding:0 6px 10px;">
          <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
            <td bgcolor="#3B2A20" style="background:#3B2A20;padding:16px 22px;font-family:Arial,Helvetica,sans-serif;font-size:14px;font-weight:bold;letter-spacing:1px;white-space:nowrap;">
              <a href="tel:{$telefonLink}" style="color:#FFFFFF;text-decoration:none;">{$telefonAnz}</a>
            </td>
          </tr></table>
        </td>
      </tr></table>
    </td></tr>

    <tr><td align="center" style="padding:28px 32px 40px;font-family:Georgia,'Times New Roman',serif;font-size:22px;font-style:italic;color:#3B2A20;">
      Wir freuen uns auf Ihren Besuch!
    </td></tr>

    <!-- Fuß -->
    <tr><td style="background:#3B2A20;padding:28px 32px;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.7;color:#E8D9C3;text-align:center;">
      <strong style="color:#FFFFFF;">Rahmi's Café &amp; Lounge</strong><br>
      Hauptstraße 55 · 77704 Oberkirch<br>
      Täglich 09:00 bis 20:00 Uhr<br>
      <a href="{$website}" style="color:#FFFFFF;">rahmiscafe.de</a>
      <br><br>
      <a href="{$website}/impressum" style="color:#E8D9C3;">Impressum</a> &nbsp;·&nbsp;
      <a href="{$website}/datenschutz" style="color:#E8D9C3;">Datenschutz</a>
    </td></tr>

  </table>

  <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;">
    <tr><td style="padding:16px 24px 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;color:#6B5444;text-align:center;">
      Diese E-Mail wurde automatisch versendet, weil über rahmiscafe.de eine Reservierungsanfrage mit dieser Adresse gestellt wurde.
    </td></tr>
  </table>

</td></tr>
</table>
</body>
</html>
HTML;

$grenze = 'rahmis_' . bin2hex(random_bytes(12));
$koerperGast = "This is a multi-part message in MIME format.\r\n\r\n"
    . "--$grenze\r\n"
    . "Content-Type: text/plain; charset=UTF-8\r\n"
    . "Content-Transfer-Encoding: base64\r\n\r\n"
    . chunk_split(base64_encode($textGast)) . "\r\n"
    . "--$grenze\r\n"
    . "Content-Type: text/html; charset=UTF-8\r\n"
    . "Content-Transfer-Encoding: base64\r\n\r\n"
    . chunk_split(base64_encode($htmlGast)) . "\r\n"
    . "--$grenze--\r\n";

$kopfGast = [
    'MIME-Version'   => '1.0',
    'Content-Type'   => "multipart/alternative; boundary=\"$grenze\"",
    'From'           => anzeigename("Rahmi's Café & Lounge") . " <$empfaenger>",
    'Reply-To'       => anzeigename("Rahmi's Café & Lounge") . " <$empfaenger>",
    'Auto-Submitted' => 'auto-replied',
    'X-Mailer'       => 'PHP/' . PHP_MAJOR_VERSION,
];

@mail(
    $email,
    mb_encode_mimeheader($betreffGast, 'UTF-8', 'B'),
    $koerperGast,
    $kopfGast,
    '-f' . $empfaenger
);

antwort(200, ['ok' => true]);
