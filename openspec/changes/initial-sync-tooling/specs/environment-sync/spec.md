# Spec Delta

## Purpose

Gleicht Datenbank und fileadmin eines TYPO3-Projekts zwischen der lokalen DDEV-Umgebung und den Server-Umgebungen (z. B. live, staging) ab, ohne dass DB-Zugangsdaten im Projekt oder auf dem Entwicklerrechner liegen.

## ADDED Requirements

### Requirement: Umgebungen ohne Zugangsdaten konfigurieren
Jede Server-Umgebung SHALL allein über SSH-Alias, Basispfad des Deployments und PHP-Binary in einer Projektdatei konfiguriert werden. Die Datei MUST ohne DB-Zugangsdaten auskommen. Datenbankzugriffe auf dem Server MUST über die TYPO3-Konfiguration des Servers laufen.

#### Scenario: Konfiguration enthält keine Geheimnisse
- **WHEN** ein Projekt für die Umgebungen live und staging eingerichtet ist
- **THEN** enthält die Konfigurationsdatei je Umgebung nur SSH-Alias, Basispfad, PHP-Binary und optional die Push-Freigabe
- **AND** Pull und Push funktionieren ohne DB-Benutzer oder DB-Passwort im Projekt

#### Scenario: Unvollständige Konfiguration
- **WHEN** für die angefragte Umgebung SSH-Alias, Basispfad oder PHP-Binary fehlt
- **THEN** bricht der Befehl vor jedem Serverkontakt ab und nennt den fehlenden Wert

### Requirement: SSH-Alias des Entwicklerrechners verwenden
Alle Verbindungen zum Server MUST über den konfigurierten Alias aus der SSH-Konfiguration des Entwicklerrechners laufen, ohne zusätzlichen Schritt zur Schlüsselweitergabe an DDEV.

#### Scenario: Alias mit eigenem Schlüssel
- **WHEN** der Alias in `~/.ssh/config` einen eigenen Schlüssel und `IdentitiesOnly` festlegt
- **THEN** nutzt der Abgleich genau diesen Schlüssel, ohne vorher `ddev auth ssh` auszuführen

### Requirement: Datenbank vom Server holen
`ddev pull <env>` SHALL die Datenbank der Umgebung auf dem Server exportieren und lokal importieren. Der Export MUST den Server-Betrieb nicht blockieren und MUST Cache-Tabellen, Frontend- und Backend-Sessions, `sys_log`, `sys_http_report` und `sys_file_processedfile` auslassen.

#### Scenario: Erfolgreicher Pull
- **WHEN** `ddev pull live --skip-files` läuft
- **THEN** enthält die lokale Datenbank den Stand der Live-Datenbank
- **AND** auf dem Server wurde nur gelesen

#### Scenario: Sessions werden nicht übernommen
- **WHEN** die Live-Datenbank aktive Backend-Sessions enthält
- **THEN** enthält die lokale Datenbank nach dem Pull keine dieser Sessions

#### Scenario: Export schlägt fehl
- **WHEN** der Export auf dem Server mit einem Fehler endet
- **THEN** bricht der Pull ab, ohne die lokale Datenbank zu verändern

### Requirement: Lokale Umgebung nach dem Datenbank-Pull lauffähig machen
Nach jedem Datenbank-Pull SHALL die lokale Umgebung ohne weiteren Handgriff lauffähig sein: Fehlende Tabellen MUST angelegt und die Zwei-Faktor-Anmeldung des Backend-Benutzers mit uid 1 MUST zurückgesetzt werden.

#### Scenario: Seite nach dem Pull erreichbar
- **WHEN** ein Datenbank-Pull abgeschlossen ist
- **THEN** liefert die lokale Startseite HTTP-Status 200
- **AND** alle Cache- und Session-Tabellen existieren wieder

#### Scenario: Anmeldung ohne Zwei-Faktor
- **WHEN** der Backend-Benutzer mit uid 1 auf dem Server MFA aktiviert hat
- **THEN** kann er sich nach dem Pull lokal ohne zweiten Faktor anmelden

### Requirement: fileadmin vom Server holen
`ddev pull <env>` SHALL fehlende und geänderte Dateien aus dem fileadmin des Servers direkt in das lokale fileadmin übertragen. Verarbeitete und temporäre Dateien (`_processed_`, `_temp_`) MUST ausgelassen werden. Lokale Dateien MUST NOT gelöscht werden.

#### Scenario: Nur Änderungen übertragen
- **WHEN** lokal bereits alle bis auf drei Dateien des Server-fileadmin vorhanden sind
- **THEN** überträgt der Pull nur diese drei Dateien

#### Scenario: Lokale Zusatzdateien bleiben
- **WHEN** lokal eine Datei existiert, die auf dem Server fehlt
- **THEN** ist sie nach dem Pull weiterhin vorhanden

### Requirement: Push nur mit Freigabe
Ein Push zu einer Umgebung MUST abgelehnt werden, solange die Projektkonfiguration ihn für diese Umgebung nicht ausdrücklich freigibt. Bei Freigabe SHALL vor dem Push die Bestätigung angezeigt werden, die das Ziel (Host und Pfad) nennt.

#### Scenario: Push ohne Freigabe
- **WHEN** `ddev push live -y` läuft und die Push-Freigabe für live fehlt
- **THEN** wird weder Datenbank noch fileadmin übertragen
- **AND** die Meldung nennt den Konfigurationswert, der den Push freigibt

#### Scenario: Ziel in der Bestätigung
- **WHEN** `ddev push staging` ohne `-y` läuft und staging freigegeben ist
- **THEN** zeigt die Bestätigungsfrage Host und Pfad der Staging-Umgebung

### Requirement: Datenbank-Push mit Backup
Ein Datenbank-Push SHALL vor dem Import ein vollständiges, komprimiertes Backup der Zieldatenbank im Ordner `backups` unter dem Basispfad ablegen. Der Import MUST nur stattfinden, wenn dieses Backup erfolgreich und nicht leer ist. Nach dem Import MUST der TYPO3-Cache des Ziels geleert werden.

#### Scenario: Erfolgreicher Push
- **WHEN** ein freigegebener Datenbank-Push läuft
- **THEN** liegt danach ein Backup mit Zeitstempel im Backup-Ordner
- **AND** die Ausgabe nennt Pfad und Größe des Backups
- **AND** die Zieldatenbank enthält den lokalen Stand und ihr Cache ist geleert

#### Scenario: Backup schlägt fehl
- **WHEN** das Backup auf dem Server fehlschlägt oder eine leere Datei ergibt
- **THEN** wird nichts importiert und die Zieldatenbank bleibt unverändert

### Requirement: fileadmin-Push ohne Überschreiben
Ein fileadmin-Push SHALL nur Dateien übertragen, die auf dem Ziel fehlen. Vorhandene Dateien MUST NOT überschrieben und keine Dateien gelöscht werden. Ein Simulationsmodus MUST anzeigen, was übertragen würde, ohne etwas zu übertragen.

#### Scenario: Vorhandene Datei bleibt
- **WHEN** eine Datei lokal und auf dem Ziel mit unterschiedlichem Inhalt existiert
- **THEN** bleibt die Datei auf dem Ziel nach dem Push unverändert

#### Scenario: Simulation
- **WHEN** der Push im Simulationsmodus läuft
- **THEN** listet die Ausgabe die Dateien, die übertragen würden
- **AND** auf dem Ziel ändert sich nichts
