<?php
/**
 * Vorlage für die Zugangsdaten des Kontaktformulars (meerweb.ch).
 *
 * NICHT im Repo ausfüllen. Auf dem cyon-Server als
 *   ~/private/meerweb-mail.php
 * anlegen (ausserhalb von public_html), Rechte 600. senden.php liest sie dort.
 */
return [
    'host'       => 'smtp.migadu.com',
    'port'       => 465,
    'encryption' => 'ssl',                   // SSL/TLS (SMTPS)
    'username'   => 'formular@meerweb.ch',
    'password'   => 'HIER-PASSWORT-EINTRAGEN',
    'from'       => 'formular@meerweb.ch',
    'from_name'  => 'meerweb Kontaktformular',
    'to'         => 'hallo@meerweb.ch',
    // Verzeichnis für die Rate-Limitierung (Standard: Ordner dieser Datei)
    // 'limit_dir' => '/home/BENUTZER/private',
];
