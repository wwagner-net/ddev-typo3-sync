# Spec Delta

## ADDED Requirements

### Requirement: Personenbezogene Daten beim Pull schützen
`ddev pull <env>` SHALL personenbezogene Daten standardmäßig auslassen oder anonymisieren. Die Anonymisierung MUST auf dem Server geschehen, bevor der Export übertragen wird. Welche Tabellen ohne Daten übertragen und welche Spalten wie anonymisiert werden, SHALL global und je Umgebung in `.ddev/typo3-sync.env` einstellbar sein.

#### Scenario: Voreinstellungen
- **WHEN** `ddev pull live` ohne eigene Datenschutz-Einstellungen läuft
- **THEN** enthält die lokale Datenbank keine Daten aus `sys_history` und den Powermail-Tabellen für Einsendungen und Antworten
- **AND** alle Datensätze aus `fe_users` sind vorhanden, Benutzername, Namen, E-Mail, Passwort, Adress- und Kontaktfelder sowie MFA sind ersetzt

#### Scenario: Originalwerte verlassen den Server nicht
- **WHEN** eine Spalte anonymisiert wird
- **THEN** enthält der übertragene Export den Originalwert dieser Spalte nicht

#### Scenario: Daten für Tests gebraucht
- **WHEN** eine standardmäßig ausgelassene Tabelle in `SYNC_KEEP_TABLES` steht
- **THEN** wird sie mit Daten übertragen, und die Anonymisierungsregeln für ihre Spalten gelten weiterhin

#### Scenario: Fehlerhafte Einstellung
- **WHEN** eine Regel eine unbekannte Methode oder eine Tabelle einen ungültigen Namen hat
- **THEN** bricht der Pull vor jedem Serverkontakt ab und nennt die Einstellung

#### Scenario: Export nicht lesbar
- **WHEN** der Filter eine Zeile einer zu anonymisierenden Tabelle nicht verarbeiten kann
- **THEN** bricht der Pull ab, und die lokale Datenbank bleibt unverändert
