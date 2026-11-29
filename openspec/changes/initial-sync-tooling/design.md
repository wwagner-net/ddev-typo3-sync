# Design

## Context

Motivation und Umfang: siehe `proposal.md`.

Grundlage ist ein Spike vom 27.11.2026 in `typo3-videotraining` (DDEV v1.25.5, TYPO3 14.3, typo3-console 9, WebGo-Server). Auf Live wurde dabei nur gelesen. Befunde:

- **Provider-Stanzas mit `service: host`** laufen alle auf dem Host, auch `db_pull_command`, `files_pull_command`, die Import- und die Push-Stanzas. Arbeitsverzeichnis ist der Projektordner. SSH-Aliase aus `~/.ssh/config` funktionieren direkt, `ddev auth ssh` ist nicht nötig.
- **Umgebungsvariablen auf dem Host:** `DDEV_APPROOT` ist der Host-Pfad. `DDEV_FILES_DIRS` enthält den Container-Pfad (`/var/www/html/public/fileadmin`). Werte aus `ddev pull … --environment=K=V` kommen an. Werte aus `web_environment` in `.ddev/config.*.yaml` kommen **nicht** an.
- **DDEV erwartet nach `db_pull_command`** den Ordner `.ddev/.downloads` und die Datei `db.sql.gz`. Ohne `db_import_command` importiert DDEV diese Datei selbst. Danach räumt DDEV `.ddev/.downloads` auf.
- **`ddev push` fragt von sich aus nach**: „Would you like to continue (not recommended)? [y/N]“. Die Warnung zeigt die Ausgabe von `info_command`. Mit `-y` entfällt die Nachfrage.
- **`database:export`** (typo3-console) ruft mysqldump mit `--opt --single-transaction` auf. Der Dump enthält `DROP TABLE IF EXISTS` je Tabelle, aber kein `CREATE DATABASE` und kein `USE`. Mit `-e` lassen sich Tabellen per Wildcard ausschließen.
- **`database:import`** liest SQL von stdin.
- **Ausgeschlossene Tabellen fehlen nach dem Import ganz.** Lokal lieferte die Seite danach einen 500er. Erst `typo3 extension:setup` legte die 21 Tabellen wieder an, danach kam 200.
- **Laufzeit:** Ein kompletter Pull (27 MB DB als gz, fileadmin-Abgleich über 1,4 GB) dauerte 25 Sekunden.
- **Site-Settings-Editor:** `SiteWriter::writeSettings()` schreibt die ganze Datei per `Yaml::dump($settings, 99, 2, …)`. `SettingsDiff::create()` liefert dafür eine flache Liste mit Punkt-Schlüsseln. Bestehende Schlüssel behalten ihre Reihenfolge, neue kommen ans Ende. Werte, die dem Standard der Site-Sets entsprechen, werden entfernt. Kommentare gehen verloren.
- **Deployer `deploy:shared`** (`recipe/deploy/shared.php`) kopiert eine Shared-Datei nur dann aus dem Release, wenn sie in `shared` noch fehlt. Ist sie zusätzlich vom rsync ausgeschlossen, legt Deployer eine **leere** Datei an.

Befunde aus der Umsetzung:

- **Mutagen:** Was im Container geschrieben wird, sieht der Host erst nach der Synchronisierung (und umgekehrt). `sync-sites` übergibt die Dateien deshalb als base64-Argumente (`--inline`) an `ddev exec` und liest das Ergebnis von stdout, statt Dateien zwischen Host und Container auszutauschen.
- **rsync-Schnellprüfung:** rsync überspringt Dateien mit gleicher Größe und gleichem Zeitstempel. Das Rezept überträgt Site-Settings deshalb mit `--ignore-times`, sonst ginge eine Änderung wie `b: 1` → `b: 2` verloren.
- **Projekte ohne shared Site-Settings:** `shared/config/sites` fehlt dann auf dem Server. Der Abruf startet deshalb bei `shared/` mit Include-Filtern und liefert in diesem Fall ein leeres Ergebnis statt eines Fehlers. Andere Dateien aus `shared/config` (z. B. `additional.php`) werden nie übertragen.
- **Server-DB-Host:** Steht in der TYPO3-Konfiguration des Servers `localhost`, scheitert mysqldump auf WebGo am fehlenden Socket. Das Backup schlägt dann fehl und es wird nichts importiert (so im Staging-Test passiert, danach auf `127.0.0.1` korrigiert).

## Goals / Non-Goals

**Goals:**
- Kein DB-Passwort im Projekt und kein DB-Passwort auf dem Rechner des Entwicklers
- Ein Add-on für alle Projekte; Projektunterschiede nur in einer kleinen Konfigurationsdatei
- Site-Settings gehen weder durch einen Pull noch durch ein Deployment still verloren
- Push nach Live ist möglich, aber nie versehentlich

**Non-Goals:**
- Kein Deployment von Code (bleibt bei Deployer)
- Kein automatischer Commit oder PR für Agentur-Änderungen (bewusst manuell)
- Kein Fallback ohne typo3-console
- Keine weiteren Shared-Konfigurationen außer `config/sites/*/settings.yaml`
- Keine Unterstützung für Datenbanken außer MySQL/MariaDB

## Decisions

### Alle Provider-Stanzas laufen auf dem Host

Jede Stanza setzt `service: host`. So gelten die SSH-Aliase, Keys und `IdentitiesOnly`-Regeln aus `~/.ssh/config` ohne Umweg, und es gibt keine zusätzliche Hürde wie `ddev auth ssh`.
*Alternative:* im Web-Container mit `ddev auth ssh`. Verworfen, weil die Aliase dort fehlen und `HostName`/`User` dann doppelt gepflegt werden müssten.
*Folge:* Auf dem Host werden nur `ssh`, `rsync`, `gzip` und `bash` vorausgesetzt. PHP läuft nie auf dem Host, sondern per `ddev exec` im Container.

### Konfiguration in `.ddev/typo3-sync.env`

Die Datei ist ein Shell-Env-File, die Host-Stanzas lesen sie per `set -a; . "$DDEV_APPROOT/.ddev/typo3-sync.env"` ein. Pro Umgebung `<ENV>` in Großbuchstaben:

```
SYNC_LIVE_HOST=myhost
SYNC_LIVE_PATH=/home/www/example.com/production
SYNC_LIVE_PHP=/usr/bin/php8.4
SYNC_LIVE_ALLOW_PUSH=1        # optional, siehe Push-Schutz
SYNC_STAGING_HOST=myhost
SYNC_STAGING_PATH=/home/www/example.com/staging
SYNC_STAGING_PHP=/usr/bin/php8.4
SYNC_STAGING_ALLOW_PUSH=1
```

*Alternative:* `web_environment` in `.ddev/config.sync.yaml`. Verworfen, weil diese Werte laut Spike nicht bei Host-Stanzas ankommen. *Alternative:* `.hosts.yaml` von Deployer zur Laufzeit lesen. Verworfen, weil es an Deployer bindet, keinen SSH-Alias und kein PHP-Binary enthält und die Dateinamen zwischen den Projekten schwanken.

### Zwei Provider-Dateien mit gemeinsamem Skript

`live.yaml` und `staging.yaml` sind schlank. Jede Stanza ruft dasselbe Skript `.ddev/typo3-sync/bin/sync <env> <action>` auf, die Logik liegt nur dort. Weitere Umgebungen entstehen durch Kopieren einer Provider-Datei und einen neuen Block in `typo3-sync.env`.

### Datenbank-Pull

`db_pull_command` startet eine SSH-Verbindung: `cd <PATH>/current && <PHP> vendor/bin/typo3 database:export -e 'cache_*' -e 'cf_*' -e '[bf]e_sessions' -e sys_log -e sys_http_report -e sys_file_processedfile | gzip` mit Ausgabe nach `.ddev/.downloads/db.sql.gz`. Den Import übernimmt DDEV selbst, ohne `db_import_command`.
*Begründung:* Der Export mit `--single-transaction` blockiert Live nicht, die Ausschlüsse sparen Größe und vermeiden fremde Sessions.

### Nacharbeiten nach dem Pull als Add-on-Hook

Das Add-on liefert `.ddev/config.typo3-sync.yaml` mit einem `post-pull`-Hook: `exec: typo3 extension:setup`, dann `typo3 cache:flush` (auch Datei-Caches unter `var/`), danach der MFA-Reset für Admin-Konten. Der Hook ist **zwingend**, weil die ausgeschlossenen Tabellen sonst fehlen. Bei `--skip-db` schadet er nicht.
*Alternative:* Die ausgeschlossenen Tabellen nur als Struktur mitexportieren (zweiter Export mit `--no-data`). Verworfen: zwei Exporte, mehr SSH-Verbindungen, und `extension:setup` ist ohnehin sinnvoll, weil lokale Extensions vom Live-Stand abweichen können.
Der MFA-Reset betrifft wie bisher in `sync.sh` nur den Backend-Benutzer mit `uid = 1`.

### Dateien direkt an den Zielort

`files_pull_command` macht nichts (`true`). `files_import_command` rsynct `<PATH>/shared/public/fileadmin/` direkt nach `public/fileadmin/`, ohne `_processed_/` und `_temp_/` und ohne `--delete`. Der Zielpfad wird aus `DDEV_APPROOT` und dem Container-Pfad in `DDEV_FILES_DIRS` abgeleitet (Präfix `/var/www/html` gegen `DDEV_APPROOT` tauschen).
*Alternative:* der DDEV-Standard über `.ddev/.downloads/files`. Verworfen wegen doppelter Kopie und Volltransfer bei jedem Lauf.

### Push mit Backup, Cache-Flush und eigener Freigabe

- **Freigabe:** `db_push_command` und `files_push_command` brechen mit einer Erklärung ab, wenn `SYNC_<ENV>_ALLOW_PUSH` nicht `1` ist. Die Nachfrage von DDEV ist die Bestätigung pro Lauf, die Freigabe pro Projekt verhindert, dass ein `-y` aus Gewohnheit Live überschreibt.
  *Alternative:* den Push-Abschnitt in `live.yaml` ganz weglassen. Verworfen, weil der Push nach Live heute gebraucht wird (`sync.sh push-db`).
- **Ablauf DB-Push:** Zuerst lokal `ddev export-db --gzip`. Dann in **einer** SSH-Verbindung: Backup nach `<PATH>/backups/db-backup-<Zeitstempel>.sql.gz` per `database:export | gzip`, ohne Ausschlüsse. Nur wenn das Backup gelang und nicht leer ist, folgen `gunzip | database:import` und `cache:flush`. Der Flush ist nötig, weil ausgeschlossene Cache-Tabellen auf dem Ziel bestehen bleiben.
- **Ablauf Datei-Push:** rsync mit `--ignore-existing`, ohne `_processed_/` und `_temp_/`. Mit `--environment=SYNC_DRY_RUN=1` läuft rsync mit `--dry-run`.

### Site-Settings: Dreiwege-Merge pro Schlüssel

Ein PHP-Skript `.ddev/typo3-sync/bin/merge-site-settings.php` erhält drei YAML-Dateien (Basis, „ihre“ Seite, „unsere“ Seite) und arbeitet so:

1. Jede Datei mit `symfony/yaml` lesen und auf flache Punkt-Schlüssel normalisieren (ältere Dateien mit Baumstruktur werden flachgeklopft)
2. Pro Schlüssel: nur eine Seite geändert → deren Wert; beide gleich geändert → der Wert; beide verschieden geändert → Konflikt. Gelöschte Schlüssel gelten als Änderung
3. Ohne Konflikt das Ergebnis per `Yaml::dump($settings, 99, 2, …)` schreiben, also im Format des Editors, Reihenfolge nach der Server-Datei; Exit 0
4. Bei Konflikt nichts schreiben, die betroffenen Schlüssel mit allen drei Werten ausgeben; Exit 1

*Alternative:* `git merge-file` (zeilenbasiert). Verworfen, weil der Editor die Datei komplett neu schreibt. Benachbarte Zeilen würden Scheinkonflikte erzeugen, Formatierungsunterschiede ebenso. Der Merge pro Schlüssel meldet nur echte Konflikte.
*Folge:* Kommentare in `settings.yaml` gehen beim Merge verloren, genau wie beim Speichern im Editor.

### `ddev sync-sites <env>` (lokal)

Host-Kommando `.ddev/commands/host/sync-sites`:
1. Holt in einer rsync-Verbindung alle `<PATH>/shared/config/sites/*/settings.yaml` in ein temporäres Verzeichnis unter `.ddev/.typo3-sync/`
2. Für jede Site: Basis = `git show HEAD:config/sites/<site>/settings.yaml` (fehlt sie, ist die Basis leer); „unsere“ = Arbeitskopie; „ihre“ = Server
3. Der Merge läuft per `ddev exec php`. Bei Erfolg wird die Arbeitskopie ersetzt und `git diff --stat` gezeigt, bei Konflikt bleibt die Datei unverändert und die Konflikte werden ausgegeben
4. Option `--dry-run` zeigt nur, was sich ändern würde

Im `post-start`-Hook wird es mit `--hook` aufgerufen: Konflikte und fehlende Verbindung geben dann nur eine Warnung aus, der Exit-Code ist 0 und `ddev start` scheitert nicht.

### Deployer-Rezept `site-settings.php`

Das Add-on legt das Rezept unter `.ddev/typo3-sync/deployer/site-settings.php` ab. `deploy.php` bindet es per `require __DIR__ . '/.ddev/typo3-sync/deployer/site-settings.php'` ein. Das funktioniert im GitHub-Runner, weil dort der vollständige Checkout liegt. Dass `.ddev` vom rsync ausgeschlossen ist, spielt keine Rolle.

Task `typo3:site-settings:merge`, vor `deploy:shared`:
1. Für jede Site in `config/sites/*/settings.yaml` des Checkouts: per `download()` die Server-Datei aus `shared/config/sites/<site>/settings.yaml` und die Basis aus `shared/.typo3-sync/site-settings/<site>.yaml` holen
2. Ohne Basis (erster Lauf): Basis = Git-Fassung. Agentur-Änderungen bleiben damit erhalten, Git-Änderungen gelten erst ab dem nächsten Commit
3. Ohne Server-Datei: Server = Git-Fassung. Damit ist der Fall „leere Datei per `touch`“ gelöst
4. Merge per `runLocally()` mit demselben PHP-Skript. Bei Konflikt: Exception mit den Konflikten, das Deployment bricht vor `deploy:symlink` ab, Live bleibt unverändert
5. Ergebnis per `upload()` nach `shared/config/sites/<site>/settings.yaml`, Git-Fassung als neue Basis

Zusätzlich setzt das Rezept `shared_files` für alle gefundenen Sites automatisch, statt sie einzeln in `deploy.php` einzutragen.
*Alternative:* `config/sites/*/settings.yaml` nicht mehr shared, sondern immer aus Git deployen. Verworfen, weil Agentur-Änderungen dann beim nächsten Deployment verloren gehen.

### Verteilung als DDEV-Add-on

`install.yaml` installiert:
- `providers/live.yaml` und `providers/staging.yaml`
- `commands/host/sync-sites`
- `config.typo3-sync.yaml` (Hooks)
- `typo3-sync/bin/*` und `typo3-sync/deployer/site-settings.php`
- `typo3-sync.env.example`

`typo3-sync.env` selbst legt das Add-on nur an, wenn sie fehlt; danach wird sie nie überschrieben. Alle mitgelieferten Dateien tragen `#ddev-generated`, damit DDEV sie bei Updates ersetzt, solange niemand sie angepasst hat.

## Risks / Trade-offs

- [`ddev push live -y` überschreibt Live ohne Nachfrage] → Push nur mit `SYNC_<ENV>_ALLOW_PUSH=1`; das Backup ist Pflicht; der Import folgt nur, wenn das Backup gelungen ist
- [Backup verbraucht auf dem Server Platz] → Die Ausgabe nennt Pfad und Größe des Backups; aufgeräumt wird bewusst manuell (wie bisher)
- [Die WebGo-Firewall sperrt bei vielen SSH-Verbindungen] → Pro Aktion möglichst eine Verbindung; keine Schleifen über Sites mit je eigener Verbindung
- [Konflikt in den Site-Settings blockiert ein dringendes Deployment] → Die Meldung nennt Schlüssel und Werte; mit `ddev sync-sites live` und einem Commit ist der Konflikt lokal schnell gelöst
- [Kommentare in `settings.yaml` gehen verloren] → Dokumentieren; das gilt ohnehin, sobald jemand im Editor speichert
- [Ein Admin-Konto mit MFA kann sich nach dem Pull lokal nicht anmelden, wenn der Reset nicht greift] → Der Hook setzt MFA zurück und meldet, für welche Konten
- [DDEV ändert das Verhalten von Providern auf dem Host] → In der README die getestete DDEV-Version nennen; die Kernbefunde des Spikes als Tests im Repo festhalten

## Migration Plan

Pro Projekt (später über den Skill `typo3-sync-tooling`):
1. `ddev add-on get <repo>`, `.ddev/typo3-sync.env` ausfüllen (Werte aus `.hosts.y(a)ml` und `deploy.php`)
2. `ddev pull live` testen; danach in `.ddev/config.yaml` `exec-host: ./sync.sh fetch-sites` durch `exec-host: ddev sync-sites live --hook` ersetzen
3. `deploy.php`: Rezept einbinden, `config/sites/*/settings.yaml` aus `shared_files` und den rsync-Excludes entfernen (übernimmt das Rezept). Einmal deployen, damit die Basis-Dateien entstehen
4. `sync.sh`, `config.sh`, `config.example.sh` löschen und aus den rsync-Excludes nehmen

Rücknahme: `sync.sh` und `config.sh` liegen in der Git-Historie; `ddev add-on remove` entfernt das Add-on. Die Basis-Dateien unter `shared/.typo3-sync/` stören ein Deployment ohne das Rezept nicht.

## Open Questions

- Ob neben `live` und `staging` auch ein `ddev pull staging` mit Site-Settings vom Staging-Server gebraucht wird, zeigt sich im Betrieb; das Rezept unterstützt beliebige Umgebungen
