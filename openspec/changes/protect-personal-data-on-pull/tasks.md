# Tasks

## 1. Anonymisierung

- [x] 1.1 Filter `typo3-sync/bin/anonymise-dump.php`: liest mysqldump-Ausgabe, ersetzt konfigurierte Spalten in INSERT-Zeilen, bricht bei unlesbaren Zeilen ab
- [x] 1.2 Methoden `pseudonym`, `email`, `password`, `empty`, `null`, `keep`
- [x] 1.3 PHPUnit-Tests für Parser, Methoden, Warnungen und Fehlerfälle

## 2. Pull

- [x] 2.1 Voreinstellungen und Einstellungen `SYNC_PRIVACY_DEFAULTS`, `SYNC_SKIP_TABLES`, `SYNC_KEEP_TABLES`, `SYNC_ANONYMISE` (global und je Umgebung) in `typo3-sync/bin/sync`
- [x] 2.2 Filter auf dem Server zwischen `database:export` und `gzip`, Prüfung der Einstellungen vor dem Verbindungsaufbau
- [x] 2.3 `check` zeigt die wirksamen Einstellungen
- [x] 2.4 bats-Tests

## 3. Dokumentation

- [x] 3.1 README-Abschnitt "Personal data on pull", Beispielkonfiguration, CHANGELOG
- [ ] 3.2 Mit einem echten Projekt prüfen (Pull von live, Login als anonymisierter Frontend-Benutzer)
