# Proposal

## Why

`ddev pull` kopiert bisher die komplette Datenbank inklusive personenbezogener Daten (Frontend-Benutzer, Änderungshistorie, Powermail-Einsendungen) auf jeden Entwicklerrechner. Für die meisten lokalen Arbeiten werden diese Daten nicht gebraucht, und nach DSGVO braucht jede Kopie einen Zweck. Wo Daten zum Testen nötig sind (Logins, Benutzergruppen, Powermail-Modul), reichen pseudonymisierte Werte.

## What Changes

- Der Pull lässt standardmäßig die Daten von `sys_history`, `tx_powermail_domain_model_mail` und `tx_powermail_domain_model_answer` weg; `extension:setup` legt die Tabellen lokal leer an
- `fe_users` wird standardmäßig anonymisiert: Benutzername, Namen und E-Mail werden zu Pseudonymen mit der uid, das Passwort wird zu einem bekannten Hash, Adress- und Kontaktfelder werden geleert, MFA wird entfernt
- Die Anonymisierung läuft auf dem Server als Filter im Export-Stream (PHP, zwischen `database:export` und `gzip`). Die Originalwerte verlassen den Server nicht
- Neue Einstellungen in `.ddev/typo3-sync.env`, global oder je Umgebung: `SYNC_PRIVACY_DEFAULTS`, `SYNC_SKIP_TABLES`, `SYNC_KEEP_TABLES`, `SYNC_ANONYMISE`
- Fehlerhafte Einstellungen brechen vor dem Verbindungsaufbau ab; kann der Filter eine Zeile nicht lesen, bricht der Pull ab, statt Daten unverändert durchzulassen
- `sync <env> check` zeigt die wirksamen Einstellungen

## Capabilities

### New Capabilities
- keine

### Modified Capabilities
- `environment-sync`: Datenbank-Pull mit Datenschutz-Voreinstellungen und Anonymisierung

## Impact

- Bestehende Projekte bekommen nach dem Update des Add-ons beim nächsten Pull anonymisierte Frontend-Benutzer und keine Powermail-Einsendungen mehr. Wer die alten Daten braucht, setzt `SYNC_PRIVACY_DEFAULTS=0` oder gezielte Ausnahmen
- Der Server braucht nur `php` (bereits Voraussetzung) und `mktemp`
