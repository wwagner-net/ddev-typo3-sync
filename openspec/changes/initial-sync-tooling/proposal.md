# Proposal

## Why

Datenbank und fileadmin werden in den TYPO3-Projekten bisher mit einem kopierten `sync.sh` abgeglichen. Dafür stehen die Live-DB-Zugangsdaten in einer versionierten `config.sh`, und die Kopien sind zwischen den Projekten auseinandergelaufen. Site-Settings, die eine Agentur im Backend pflegt, fließen nur vom Server nach lokal. Committete Änderungen an `settings.yaml` erreichen den Server nie, weil die Datei in Deployer ein Shared File ist. Der `post-start`-Hook mit `fetch-sites` kann außerdem lokale, noch nicht committete Änderungen überschreiben, ohne zu warnen.

## What Changes

- Neues DDEV-Add-on (dieses Repo), installierbar per `ddev add-on get`, mit Providern `live` und `staging` für `ddev pull` und `ddev push`
- Datenbank-Export und -Import laufen auf dem Server über typo3-console (`database:export` / `database:import`). Lokal liegen keine DB-Zugangsdaten mehr
- Der Export lässt Cache-Tabellen, Sessions und `sys_log` weg
- fileadmin wird direkt an den Zielort synchronisiert, ohne `_processed_` und `_temp_`
- Push zur Datenbank legt vorher ein Backup auf dem Server an. Der Push für Dateien überschreibt keine vorhandenen Dateien und hat einen Dry-Run
- Nach dem Pull einer Datenbank laufen projektübliche Nacharbeiten (Extension-Setup, MFA-Reset des lokalen Admins)
- Konfiguration pro Projekt in `.ddev/typo3-sync.env`: SSH-Alias, Basispfad und PHP-Binary je Umgebung, ohne Geheimnisse
- Neues DDEV-Kommando `ddev sync-sites <env>`: holt `config/sites/*/settings.yaml` vom Server und führt sie per Dreiwege-Abgleich mit der Arbeitskopie zusammen, statt sie still zu überschreiben; geeignet für einen `post-start`-Hook
- Deployer-Rezept (ebenfalls in diesem Repo): Beim Deploy werden die Site-Settings per Dreiwege-Abgleich zwischen Server, letztem ausgelieferten Stand und Git zusammengeführt. Bei Konflikten bricht das Deployment ab. Es berücksichtigt alle Sites unter `config/sites/*/`, statt jede einzeln in `shared_files` einzutragen
- **BREAKING** für Projekte, die umstellen: `sync.sh` und `config.sh` entfallen, die Befehle heißen dann `ddev pull …` / `ddev push …` / `ddev sync-sites …`

## Capabilities

### New Capabilities
- `environment-sync`: Abgleich von Datenbank und fileadmin zwischen DDEV und den Server-Umgebungen (Pull, Push, Backup, Dry-Run, Nacharbeiten, Konfiguration ohne Zugangsdaten)
- `site-settings-sync`: Zusammenführen von `config/sites/*/settings.yaml` zwischen Server, Git und lokaler Arbeitskopie, lokal über `ddev sync-sites` und beim Deployment über das Deployer-Rezept

### Modified Capabilities
- keine

## Impact

- Voraussetzungen in jedem Projekt: DDEV, `helhum/typo3-console` und SSH-Zugang per Alias aus `~/.ssh/config`. Für das Rezept zusätzlich ein Deployment mit Deployer über GitHub Actions
- Betroffene Projekte: alle mit `sync.sh` (z. B. `typo3-videotraining`, `cawdprojecttemplate`). Dort werden `sync.sh`, `config.sh`, der Hook `exec-host: ./sync.sh fetch-sites` und die rsync-Excludes dafür ersetzt
- `deploy.php` der Projekte: Das Rezept muss eingebunden werden, und die Site-Settings sollten aus `shared_files` dorthin wandern
- Skill `typo3-sync-tooling`: Er installiert künftig Add-on und Rezept und füllt `.ddev/typo3-sync.env` vor, statt `sync.sh`/`config.sh` zu kopieren und DB-Zugangsdaten auszulesen
- Technische Machbarkeit am 27.11.2026 in `typo3-videotraining` geprüft (Spike, Live nur lesend). Die Befunde stehen in `design.md` unter „Context“
