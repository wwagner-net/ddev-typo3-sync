# Tasks

Sicherheitsregel für alle Tests gegen echte Server: Push-Tests nur gegen **staging**. Auf live laufen ausschließlich lesende Befehle (Pull, `--dry-run`).

## 1. Repo-Grundgerüst

- [x] 1.1 Struktur nach dem offiziellen DDEV-Add-on-Template anlegen (`install.yaml`, `tests/`, `.github/workflows/tests.yml`, LICENSE) und prüfen, dass `ddev add-on get ~/htdocs/ddev-typo3-sync` in einem leeren DDEV-Testprojekt ohne Fehler durchläuft
- [x] 1.2 `composer.json` nur für Entwicklungswerkzeuge (PHPUnit, `symfony/yaml`) anlegen und prüfen, dass `composer install` und ein leerer PHPUnit-Lauf erfolgreich sind
- [x] 1.3 README (British English) mit Zweck, Voraussetzungen (DDEV ab v1.25.5, typo3-console, SSH-Alias, Deployer für das Rezept) und Installationsbefehl anlegen, dazu `CHANGELOG.md` mit `## [Unreleased]`; prüfen, dass der Installationsbefehl aus der README wörtlich funktioniert

## 2. Konfiguration und gemeinsames Skript

- [x] 2.1 `typo3-sync.env.example` und das Einlesen in `bin/sync` umsetzen (inkl. Prüfung fehlender Werte vor jedem Serverkontakt); bats-Test: fehlender `SYNC_LIVE_PATH` bricht mit Meldung ab, ohne SSH-Aufruf
- [x] 2.2 `install.yaml` so gestalten, dass `.ddev/typo3-sync.env` nur angelegt wird, wenn sie fehlt; bats-Test: eine vorhandene Datei bleibt nach erneutem `ddev add-on get` unverändert
- [x] 2.3 Pfad-Umrechnung für `DDEV_FILES_DIRS` (Container-Pfad → Host-Pfad über `DDEV_APPROOT`) umsetzen; bats-Test mit gesetzten Variablen prüft den erwarteten Host-Pfad
- [x] 2.4 Konfiguration in der README dokumentieren (alle `SYNC_<ENV>_*`-Werte, weitere Umgebungen anlegen) und prüfen, dass jede genannte Variable in `bin/sync` verwendet wird

## 3. Pull von Datenbank und fileadmin

- [x] 3.1 Provider `live.yaml` und `staging.yaml` mit `service: host` und `info_command` anlegen; bats-Test mit SSH-Attrappe (`PATH`-Stub für `ssh`/`rsync`) prüft, dass `ddev pull live -y` die erwarteten Befehle in einer SSH-Verbindung absetzt
- [x] 3.2 `db_pull_command` mit `database:export` und den Ausschlüssen umsetzen; Fehler im Export bricht ab, ohne dass DDEV importiert (bats-Test mit fehlschlagender Attrappe: lokale Test-DB bleibt unverändert)
- [x] 3.3 `config.typo3-sync.yaml` mit `post-pull`-Hook (`extension:setup`, MFA-Reset uid 1) anlegen; im TYPO3-Testprojekt prüfen: nach dem Pull existieren Cache- und Session-Tabellen, die Startseite liefert 200, `be_users.mfa` für uid 1 ist leer
- [x] 3.4 `files_import_command` mit direktem rsync nach fileadmin umsetzen (ohne `_processed_/`, `_temp_/`, ohne `--delete`); bats-Test mit lokalem Quellordner als „Server“: lokale Zusatzdatei bleibt, ausgeschlossene Ordner kommen nicht an
- [x] 3.5 Echter Test in `typo3-videotraining`: `ddev snapshot`, dann `ddev pull live -y`; prüfen, dass Pull und Hook durchlaufen und die Seite 200 liefert. Ergebnis und Laufzeit in der README unter „Tested with“ festhalten
- [x] 3.6 Pull-Befehle und die Übersetzung der alten `sync.sh`-Befehle in der README dokumentieren und prüfen, dass jeder dokumentierte Befehl im Testprojekt so läuft

## 4. Push mit Freigabe und Backup

- [x] 4.1 Push-Freigabe `SYNC_<ENV>_ALLOW_PUSH` in `db_push_command` und `files_push_command` umsetzen; bats-Test: `ddev push live -y` ohne Freigabe überträgt nichts und nennt die Variable
- [x] 4.2 DB-Push mit Backup, Prüfung auf nicht-leeres Backup, Import und `cache:flush` in einer SSH-Verbindung umsetzen; bats-Test mit Attrappe: bei leerem Backup wird `database:import` nie aufgerufen
- [x] 4.3 fileadmin-Push mit `--ignore-existing` und Simulationsmodus (`--environment=SYNC_DRY_RUN=1`) umsetzen; bats-Test mit lokalem Ziel: abweichende Zieldatei bleibt unverändert, Simulation ändert nichts
- [x] 4.4 Echter Test gegen **staging** von `typo3-videotraining`: DB-Push, danach Backup-Datei und Staging-Seite prüfen; fileadmin-Push zuerst als Simulation. Live wird dabei nicht berührt
- [x] 4.5 Push, Freigabe, Backup-Ort und Simulationsmodus in der README dokumentieren, inklusive Warnung zu `-y`

## 5. Zusammenführen der Site-Settings

- [x] 5.1 `bin/merge-site-settings.php` umsetzen (flach normalisieren, Merge pro Schlüssel, Ausgabe wie `SiteWriter`, Konfliktliste, Exit-Codes); PHPUnit-Tests für alle Szenarien der Spec „Zusammenführen pro Einstellung“ und „Ergebnis im Format des Backend-Editors“
- [x] 5.2 Formatgleichheit mit dem Backend-Editor prüfen: im TYPO3-Testprojekt eine zusammengeführte Datei im Site-Settings-Editor ohne Änderung speichern und `git diff` auf leer prüfen
- [x] 5.3 Host-Kommando `ddev sync-sites <env>` mit `--dry-run` und `--hook` umsetzen (ein rsync für alle Sites, Merge per `ddev exec php`, Basis aus `HEAD`); bats-Tests: lokale Änderung bleibt erhalten, Konflikt lässt Datei unverändert mit Exit 1, `--hook` endet bei Konflikt und bei Verbindungsfehler mit 0, neue Site wird angelegt
- [ ] 5.4 Echter Test in `typo3-videotraining`: `ddev sync-sites live --dry-run`, danach ohne `--dry-run`; prüfen, dass nur die erwarteten Unterschiede in `git diff` erscheinen
- [x] 5.5 `sync-sites` und den `post-start`-Hook in der README dokumentieren, inklusive Hinweis, dass Kommentare in `settings.yaml` verloren gehen

## 6. Deployer-Rezept

- [x] 6.1 `deployer/site-settings.php` mit Task `typo3:site-settings:merge` vor `deploy:shared` und automatischen `shared_files` für alle Sites umsetzen; prüfen mit `dep tree deploy` in einem Testprojekt, dass die Task vor `deploy:shared` steht
- [x] 6.2 Sonderfälle umsetzen (keine Basis → Git-Fassung als Basis; keine Server-Datei → Git-Fassung; Konflikt → Exception vor `deploy:symlink`); PHPUnit- oder Deployer-Test mit lokalem Host (`localhost`-Host in einer Test-`hosts.yaml`) für alle Szenarien der Spec „Server-Änderungen beim Deployment erhalten“ und „Deployment bricht bei Konflikt ab“
- [ ] 6.3 Echter Test mit **staging** von `typo3-videotraining`: im Staging-Backend eine Einstellung ändern, einen anderen Schlüssel in Git ändern, nach staging deployen; beide Änderungen müssen danach auf staging gelten. Danach absichtlichen Konflikt erzeugen und prüfen, dass das Deployment abbricht und staging unverändert läuft
- [x] 6.4 Einbindung des Rezepts in `deploy.php` (inkl. Entfernen der Einzeleinträge aus `shared_files` und rsync-Excludes) in der README dokumentieren

## 7. Integration und Migration

- [x] 7.1 Migrationsanleitung „von sync.sh umstellen“ in der README schreiben und an `typo3-videotraining` vollständig durchspielen (in einem eigenen Branch, ohne Deployment nach live); prüfen, dass danach weder `sync.sh` noch `config.sh` existieren und alle Befehle laufen
- [ ] 7.2 Skill `typo3-sync-tooling` auf Installation des Add-ons und Ausfüllen von `.ddev/typo3-sync.env` umstellen (DB-Zugangsdaten-Ermittlung entfernen); prüfen, indem der Skill an `cawdprojecttemplate` in einem eigenen Branch ausgeführt wird
- [x] 7.3 GitHub-Actions-Lauf der bats- und PHPUnit-Tests im Add-on-Repo grün; `CHANGELOG.md` um alle Einträge dieses Changes ergänzt

## Workflow follow-up

- Remote-Repository auf GitHub angelegt (wwagner-net/ddev-typo3-sync, öffentlich); erste Version taggen, nachdem Wolfgang zugestimmt hat
- Change archivieren, wenn alle Tasks erledigt und die Umstellung in `typo3-videotraining` live genutzt wurde
