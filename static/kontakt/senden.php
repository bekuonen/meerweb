<?php
/**
 * meerweb.ch — Kontaktformular
 *
 * Nimmt das Formular von /kontakt/ entgegen, prüft die Eingaben und versendet
 * die Nachricht per SMTP über Migadu (formular@meerweb.ch → hallo@meerweb.ch).
 *
 * Zugangsdaten liegen NICHT hier, sondern ausserhalb des Web-Verzeichnisses:
 *   ~/private/meerweb-mail.php   (Vorlage: server/meerweb-mail.example.php im Repo)
 * Abweichender Pfad über die Umgebungsvariable MEERWEB_MAIL_CONFIG.
 *
 * Läuft ab PHP 7.4. Bibliothek: PHPMailer (LGPL 2.1) in _lib/PHPMailer/.
 */

declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailerException;

const MIN_SEKUNDEN   = 3;      // Mindestzeit zwischen Seitenaufruf und Absenden
const MAX_NAME       = 100;
const MAX_EMAIL      = 254;
const MAX_NACHRICHT  = 5000;
const LIMIT_ANZAHL   = 5;      // höchstens so viele Nachrichten …
const LIMIT_FENSTER  = 3600;   // … pro IP-Adresse und Stunde

function weiter(string $ziel): void
{
    header('Location: ' . $ziel, true, 303);
    header('Cache-Control: no-store');
    exit;
}

function fehler(string $grund): void
{
    weiter('/kontakt-fehler/?grund=' . rawurlencode($grund));
}

function laenge(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

function feld(string $name): string
{
    $wert = $_POST[$name] ?? '';
    return is_string($wert) ? trim($wert) : '';
}

/** Einfache Rate-Limitierung pro IP-Adresse (gespeichert wird nur ein Hash). */
function limit_erreicht(string $verzeichnis): bool
{
    if ($verzeichnis === '' || !is_dir($verzeichnis) || !is_writable($verzeichnis)) {
        return false; // ohne beschreibbares Verzeichnis keine Sperre statt Ausfall
    }
    $datei = rtrim($verzeichnis, '/') . '/meerweb-formular-limit.json';
    $ip    = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $schluessel = hash('sha256', $ip . '|' . __FILE__);
    $jetzt = time();

    $fh = @fopen($datei, 'c+');
    if ($fh === false) {
        return false;
    }
    flock($fh, LOCK_EX);
    $inhalt = stream_get_contents($fh);
    $daten  = json_decode($inhalt !== false && $inhalt !== '' ? $inhalt : '{}', true);
    if (!is_array($daten)) {
        $daten = [];
    }
    // Abgelaufene Einträge entfernen
    foreach ($daten as $k => $zeiten) {
        $daten[$k] = array_values(array_filter((array) $zeiten, function ($t) use ($jetzt) {
            return is_int($t) && $t > $jetzt - LIMIT_FENSTER;
        }));
        if ($daten[$k] === []) {
            unset($daten[$k]);
        }
    }
    $gesperrt = count($daten[$schluessel] ?? []) >= LIMIT_ANZAHL;
    if (!$gesperrt) {
        $daten[$schluessel][] = $jetzt;
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, (string) json_encode($daten));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $gesperrt;
}

// ---------------------------------------------------------------------------

date_default_timezone_set('Europe/Zurich');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    weiter('/kontakt/');
}

// Spamschutz 1: Honeypot. Menschen sehen das Feld nicht; Bots füllen es aus.
// Kein Hinweis an den Absender, damit der Bot nichts lernt.
if (feld('website') !== '') {
    weiter('/danke/');
}

// Spamschutz 2: Mindestzeit. Das Feld «dauer» setzt das Skript auf /kontakt/
// beim Absenden (Sekunden seit dem Laden der Seite).
$dauer = feld('dauer');
if ($dauer === '' || !ctype_digit($dauer) || (int) $dauer < MIN_SEKUNDEN) {
    fehler('zeit');
}

$name      = feld('name');
$email     = feld('email');
$nachricht = str_replace(["\r\n", "\r"], "\n", feld('nachricht'));

// Validierung und Schutz vor Header-Injection (keine Zeilenumbrüche in Kopfzeilen)
if ($name === '' || laenge($name) > MAX_NAME || preg_match('/[\r\n\0]/', $name)) {
    fehler('eingabe');
}
if ($email === '' || laenge($email) > MAX_EMAIL || preg_match('/[\r\n\0]/', $email)
    || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fehler('eingabe');
}
if ($nachricht === '' || laenge($nachricht) > MAX_NACHRICHT || strpos($nachricht, "\0") !== false) {
    fehler('eingabe');
}

// Konfiguration laden
$pfad = getenv('MEERWEB_MAIL_CONFIG') ?: dirname(__DIR__, 3) . '/private/meerweb-mail.php';
if (!is_file($pfad)) {
    error_log('meerweb-formular: Konfiguration fehlt: ' . $pfad);
    fehler('versand');
}
$cfg = require $pfad;
if (!is_array($cfg) || empty($cfg['username']) || empty($cfg['password'])) {
    error_log('meerweb-formular: Konfiguration unvollständig');
    fehler('versand');
}

// Spamschutz 3: Rate-Limitierung
if (limit_erreicht((string) ($cfg['limit_dir'] ?? dirname($pfad)))) {
    fehler('limit');
}

require __DIR__ . '/_lib/PHPMailer/src/Exception.php';
require __DIR__ . '/_lib/PHPMailer/src/PHPMailer.php';
require __DIR__ . '/_lib/PHPMailer/src/SMTP.php';

$mail = new PHPMailer(true);
try {
    $mail->isSMTP();
    $mail->Host       = (string) ($cfg['host'] ?? 'smtp.migadu.com');
    $mail->Port       = (int) ($cfg['port'] ?? 465);
    $mail->SMTPAuth   = true;
    $mail->Username   = (string) $cfg['username'];
    $mail->Password   = (string) $cfg['password'];
    $verschluesselung = (string) ($cfg['encryption'] ?? 'ssl');
    if ($verschluesselung === 'ssl') {
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
    } elseif ($verschluesselung === 'tls') {
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    } else {
        $mail->SMTPSecure  = '';
        $mail->SMTPAutoTLS = false; // nur für lokale Tests
    }
    $mail->Timeout  = 15;
    $mail->CharSet  = PHPMailer::CHARSET_UTF8;
    $mail->XMailer  = ' '; // keine Versionsangabe im Header

    $mail->setFrom((string) ($cfg['from'] ?? $cfg['username']), (string) ($cfg['from_name'] ?? 'meerweb Kontaktformular'));
    $mail->addAddress((string) ($cfg['to'] ?? 'hallo@meerweb.ch'));
    if (!$mail->addReplyTo($email, $name)) {
        fehler('eingabe');
    }

    $mail->isHTML(false);
    $mail->Subject = 'Neue Anfrage via meerweb.ch – ' . $name;
    $mail->Body    = "Neue Nachricht über das Kontaktformular auf meerweb.ch\n\n"
                   . "Name:   {$name}\n"
                   . "E-Mail: {$email}\n"
                   . 'Zeit:   ' . date('d.m.Y H:i') . "\n\n"
                   . "Nachricht:\n{$nachricht}\n\n"
                   . "--\nAntworten geht direkt an die Absenderin bzw. den Absender (Reply-To).\n";

    $mail->send();
} catch (MailerException $e) {
    error_log('meerweb-formular: Versand fehlgeschlagen: ' . $mail->ErrorInfo);
    fehler('versand');
}

weiter('/danke/');
