# Spec Delta

## Purpose

Hält die Site-Settings (`config/sites/*/settings.yaml`) zwischen Server, Git und lokaler Arbeitskopie konsistent, wenn sie sowohl im TYPO3-Backend auf dem Server als auch im Repository geändert werden.

## ADDED Requirements

### Requirement: Zusammenführen pro Einstellung
Site-Settings SHALL im Dreiwege-Verfahren pro Einstellungsschlüssel zusammengeführt werden. Hat nur eine Seite einen Schlüssel gegenüber der Basis geändert oder entfernt, gilt deren Stand. Haben beide Seiten denselben Schlüssel unterschiedlich geändert, MUST das als Konflikt gelten.

#### Scenario: Verschiedene Schlüssel geändert
- **WHEN** auf dem Server `page.logo.width` und in Git `page.theme.googleFont.font` geändert wurde
- **THEN** enthält das Ergebnis beide Änderungen ohne Konflikt

#### Scenario: Gleiche Änderung auf beiden Seiten
- **WHEN** beide Seiten denselben Schlüssel auf denselben Wert gesetzt haben
- **THEN** enthält das Ergebnis diesen Wert ohne Konflikt

#### Scenario: Echter Konflikt
- **WHEN** beide Seiten denselben Schlüssel auf unterschiedliche Werte gesetzt haben
- **THEN** wird nichts geschrieben
- **AND** die Meldung nennt den Schlüssel mit Basiswert, Server-Wert und Git- bzw. lokalem Wert

#### Scenario: Schlüssel entfernt
- **WHEN** eine Seite einen Schlüssel entfernt und die andere ihn unverändert gelassen hat
- **THEN** fehlt der Schlüssel im Ergebnis

### Requirement: Ergebnis im Format des Backend-Editors
Zusammengeführte Site-Settings SHALL im selben Format geschrieben werden, das der Site-Settings-Editor des TYPO3-Backends erzeugt, damit ein späteres Speichern im Editor keine reinen Formatänderungen verursacht. Dateien im älteren verschachtelten Format MUST beim Zusammenführen als gleichwertig zum flachen Format behandelt werden.

#### Scenario: Speichern ohne Änderung im Editor
- **WHEN** eine zusammengeführte Datei im Backend geöffnet und ohne Änderung gespeichert wird
- **THEN** ist die Datei danach inhaltlich und textlich unverändert

#### Scenario: Verschachtelte Basis
- **WHEN** die Basis verschachtelt und die Server-Fassung flach gespeichert ist, mit gleichen Werten
- **THEN** erkennt das Zusammenführen keine Änderung auf der Server-Seite

### Requirement: Server-Stand lokal übernehmen
`ddev sync-sites <env>` SHALL die Site-Settings aller Sites vom Server holen und mit der lokalen Arbeitskopie zusammenführen. Basis ist der Stand des letzten Commits. Lokale, noch nicht committete Änderungen MUST NOT verloren gehen.

#### Scenario: Agentur-Änderung übernehmen
- **WHEN** die Agentur auf dem Server eine Farbe geändert hat und lokal nichts geändert ist
- **THEN** enthält die Arbeitskopie danach die neue Farbe
- **AND** die Ausgabe zeigt, welche Dateien sich geändert haben

#### Scenario: Lokale Änderung bleibt erhalten
- **WHEN** lokal ein anderer Schlüssel geändert, aber noch nicht committet ist
- **THEN** enthält die Arbeitskopie danach die lokale und die Server-Änderung

#### Scenario: Konflikt lokal
- **WHEN** lokal und auf dem Server derselbe Schlüssel unterschiedlich geändert wurde
- **THEN** bleibt die lokale Datei unverändert und der Befehl endet mit einem Fehler

#### Scenario: Neue Site auf dem Server
- **WHEN** auf dem Server Settings einer Site existieren, die es lokal noch nicht gibt
- **THEN** wird die Server-Datei lokal angelegt

#### Scenario: Simulation
- **WHEN** `ddev sync-sites live --dry-run` läuft
- **THEN** zeigt die Ausgabe die Änderungen, ohne Dateien zu schreiben

### Requirement: Abgleich beim Start ohne Blockade
Im Start-Modus SHALL `ddev sync-sites` Konflikte und Verbindungsfehler nur als Warnung melden und erfolgreich enden, damit der Start der lokalen Umgebung nicht scheitert.

#### Scenario: Server nicht erreichbar beim Start
- **WHEN** `ddev start` den Abgleich im Start-Modus ausführt und der Server nicht erreichbar ist
- **THEN** erscheint eine Warnung und die Umgebung startet trotzdem

### Requirement: Server-Änderungen beim Deployment erhalten
Beim Deployment SHALL für jede Site die Server-Fassung mit der Git-Fassung zusammengeführt werden. Basis ist die Git-Fassung des vorigen Deployments. Änderungen aus Git MUST danach auf dem Server gelten, Änderungen aus dem Backend MUST erhalten bleiben.

#### Scenario: Commit erreicht den Server
- **WHEN** ein Commit einen Schlüssel ändert, den das Backend seit dem letzten Deployment nicht geändert hat
- **THEN** gilt nach dem Deployment der Wert aus Git auf dem Server

#### Scenario: Backend-Änderung überlebt das Deployment
- **WHEN** die Agentur seit dem letzten Deployment eine Einstellung geändert hat und Git sie nicht berührt
- **THEN** gilt diese Einstellung nach dem Deployment weiterhin

#### Scenario: Erstes Deployment nach der Umstellung
- **WHEN** für eine Site noch keine Basis vom vorigen Deployment existiert
- **THEN** gilt die Git-Fassung als Basis und alle Server-Werte bleiben erhalten

#### Scenario: Site neu in Git
- **WHEN** eine Site in Git existiert, für die auf dem Server noch keine Settings liegen
- **THEN** liegt nach dem Deployment die Git-Fassung auf dem Server, nicht eine leere Datei

### Requirement: Deployment bricht bei Konflikt ab
Ergibt das Zusammenführen beim Deployment einen Konflikt, MUST das Deployment abbrechen, bevor das neue Release aktiv wird. Server-Settings und aktives Release MUST unverändert bleiben.

#### Scenario: Konflikt beim Deployment
- **WHEN** Git und Backend seit dem letzten Deployment denselben Schlüssel unterschiedlich geändert haben
- **THEN** schlägt das Deployment fehl, die Meldung nennt Site, Schlüssel und Werte
- **AND** die Live-Seite läuft unverändert mit dem bisherigen Release und den bisherigen Settings

### Requirement: Alle Sites ohne Einzeleintrag
Das Deployment SHALL jede Site unter `config/sites/` mit `settings.yaml` erfassen, ohne dass sie einzeln im Deployment eingetragen werden muss.

#### Scenario: Neue Site hinzugefügt
- **WHEN** im Repository eine neue Site mit `settings.yaml` angelegt und deployt wird
- **THEN** wird sie beim Deployment wie alle anderen Sites zusammengeführt und auf dem Server als gemeinsame Datei verwaltet
