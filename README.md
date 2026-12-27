# ddev-typo3-sync

A DDEV add-on that keeps a local TYPO3 project in step with its server environments:

- `ddev pull live` fetches the database and fileadmin, with personal data left out or anonymised on the server
- `ddev push staging` sends them the other way, with a remote backup first
- `ddev sync-sites live` merges site settings edited in the TYPO3 backend into your working copy
- a Deployer recipe merges those site settings again on every deployment, so backend edits and committed changes both survive

No database credentials are stored in the project or on your machine. All database access on the server goes through TYPO3's own configuration via typo3-console.

## Requirements

- DDEV v1.25.5 or later
- A Composer-based TYPO3 project with `helhum/typo3-console` installed on the server
- Deployment with Deployer (the layout `<deploy_path>/current` and `<deploy_path>/shared` is assumed)
- An SSH alias in `~/.ssh/config` for each server that works without a password
- `ssh`, `rsync`, `gzip` and `bash` on your machine; `bash` on the server
- For the Deployer recipe: Deployer 7

## Installation

```bash
ddev add-on get wwagner-net/ddev-typo3-sync
```

This installs the latest release. To try an unreleased state, install from a local clone instead: `ddev add-on get /path/to/ddev-typo3-sync`.

This copies the add-on into `.ddev/` and creates `.ddev/typo3-sync.env` from the example if it does not exist yet. An existing `.ddev/typo3-sync.env` is never overwritten.

## Configuration

All settings live in `.ddev/typo3-sync.env`. Commit it: it contains no secrets. One block per environment, where `<ENV>` is the provider name in upper case (`live` → `LIVE`, `my-stage` → `MY_STAGE`):

| Variable | Meaning |
|---|---|
| `SYNC_<ENV>_HOST` | SSH alias from `~/.ssh/config`, e.g. `myhost` |
| `SYNC_<ENV>_PATH` | Deployer `deploy_path` on the server, the directory that contains `current/` and `shared/` |
| `SYNC_<ENV>_PHP` | PHP binary on the server, e.g. `/usr/bin/php8.4` or just `php` |
| `SYNC_<ENV>_ALLOW_PUSH` | `1` allows `ddev push <env>`; any other value refuses it (default `0`) |

Example:

```bash
SYNC_LIVE_HOST=myhost
SYNC_LIVE_PATH=/home/www/example.com/production
SYNC_LIVE_PHP=/usr/bin/php8.4
SYNC_LIVE_ALLOW_PUSH=0

SYNC_STAGING_HOST=myhost
SYNC_STAGING_PATH=/home/www/example.com/staging
SYNC_STAGING_PHP=/usr/bin/php8.4
SYNC_STAGING_ALLOW_PUSH=1
```

The values usually come from the project's Deployer files: `hostname`/`remote_user` and `deploy_path` in `.hosts.yaml`, `bin/php` in `deploy.php`. Use the SSH alias rather than hostname and user, so that the key and options from `~/.ssh/config` apply.

The add-on ships providers for `live` and `staging`. For another environment, copy `.ddev/providers/staging.yaml` to `.ddev/providers/<name>.yaml`, replace `staging` with `<name>` in the copy, remove its `#ddev-generated` line and add a `SYNC_<NAME>_*` block.

Missing values are reported before any connection is made.

Which personal data is left out or anonymised on pull is configured in the same file, see [Personal data on pull](#personal-data-on-pull).

## Pulling from a server

```bash
ddev pull live                 # database and fileadmin, asks for confirmation
ddev pull live -y              # without confirmation
ddev pull live --skip-files    # database only
ddev pull live --skip-db       # fileadmin only
ddev pull staging              # same for staging
```

What happens:

- **Database:** `typo3 database:export` runs on the server (mysqldump with `--single-transaction`, so the site is not blocked) and is streamed back in one SSH connection. Cache tables (`cache_*`, `cf_*`), `be_sessions`, `fe_sessions`, `sys_log`, `sys_http_report` and `sys_file_processedfile` are left out. The processed-file records would only point to `_processed_` files that are not copied; TYPO3 creates them again locally when needed. DDEV imports the dump. If the export fails or comes back empty, the pull stops and the local database stays as it was. Personal data is left out or anonymised on the server, see [Personal data on pull](#personal-data-on-pull).
- **fileadmin:** new and changed files are copied straight into the local upload directory (`public/fileadmin`). `_processed_` and `_temp_` are skipped, and local files are never deleted.
- **Afterwards** (`post-pull` hook): `typo3 extension:setup` recreates the tables that were left out and adapts the schema to the local code, `typo3 cache:flush` empties all caches (including file caches under `var/`), and multi-factor authentication of backend user uid 1 is reset so you can log in locally. Without this step the site would answer with HTTP 500.

### Replacing the old `sync.sh`

| Old | New |
|---|---|
| `./sync.sh fetch-db` | `ddev pull live --skip-files` |
| `./sync.sh fetch-files` | `ddev pull live --skip-db` |
| `./sync.sh sync-all` | `ddev pull live` |
| `./sync.sh fetch-sites` | `ddev sync-sites live` |
| `./sync.sh push-db` | `ddev push live --skip-files` |
| `./sync.sh push-files` | `ddev push live --skip-db` |
| `./sync.sh push-files --dry-run` | `ddev push live --skip-db --environment=SYNC_DRY_RUN=1` |
| `./sync.sh push-db-staging` | `ddev push staging --skip-files` |

## Personal data on pull

A production database holds personal data: frontend users, form submissions, the change history of records. Most local work does not need it, and under the GDPR a copy on every developer's laptop needs a reason. The add-on therefore protects it by default, and it does so **on the server**: tables left out are never exported, and anonymised columns are replaced in the export stream before it is compressed and sent. The original values never leave the server.

There are two ways to treat a table:

- **Without data:** the table is not exported. After the pull, `typo3 extension:setup` creates it again, empty. Use this for anything you do not need locally.
- **Anonymised:** the table is exported, but the configured columns are replaced row by row. Records, relations and uids stay intact, so logins, user groups and listings keep working.

### Defaults

| Table | Treatment |
|---|---|
| `sys_log`, `be_sessions`, `fe_sessions`, `sys_http_report` (and caches, processed files) | without data (always, see [Pulling from a server](#pulling-from-a-server)) |
| `sys_history` | without data |
| `tx_powermail_domain_model_mail`, `tx_powermail_domain_model_answer` | without data |
| `fe_users` | anonymised (see below) |

Anonymised columns of `fe_users`:

| Column | Becomes |
|---|---|
| `username` | `username-<uid>` |
| `password` | a hash of the password `password` |
| `email` | `email-<uid>@example.com` |
| `name`, `first_name`, `middle_name`, `last_name` | `<column>-<uid>`, e.g. `last_name-42` |
| `title`, `company`, `address`, `zip`, `city`, `country`, `telephone`, `fax`, `www` | empty |
| `mfa` | `NULL` (multi-factor authentication off) |

So you can log in locally as any frontend user, e.g. `username-42` with the password `password`.

Log files under `var/log` are not part of the pull at all; only fileadmin is copied.

### Methods

| Method | Value written | Example |
|---|---|---|
| `pseudonym` | `<column>-<id>` | `last_name-42` |
| `email` | `<column>-<id>@example.com` | `email-42@example.com` |
| `password` | TYPO3 bcrypt hash of `password` | |
| `empty` | empty string | |
| `null` | `NULL` (only for columns that allow it) | |
| `keep` | original value; removes a default rule | |

`<id>` is the record's `uid`, so values stay unique (unique keys on `username` still work) and you can tell records apart. Tables without a `uid` column are numbered in dump order.

### Configuration

In `.ddev/typo3-sync.env`, for all environments, or per environment as `SYNC_<ENV>_<SETTING>` (the per-environment value replaces the global one, also when it is empty):

| Variable | Meaning |
|---|---|
| `SYNC_PRIVACY_DEFAULTS` | `1` (default) applies the defaults above; `0` turns them off, so only your own settings apply |
| `SYNC_SKIP_TABLES` | further tables to pull without data, separated by spaces; wildcards as in `typo3 database:export -e` (`tx_lux_*`) |
| `SYNC_KEEP_TABLES` | tables to transfer although the defaults or `SYNC_SKIP_TABLES` leave their data out; anonymisation rules for them still apply |
| `SYNC_ANONYMISE` | further rules `<table>.<column>=<method>`, separated by spaces; a rule for a column that already has one replaces it |

Examples:

```bash
# Leave out the data of more tables
SYNC_SKIP_TABLES="tx_lux_* tx_myext_log"

# Logins with the real usernames (e-mail addresses are still replaced)
SYNC_ANONYMISE="fe_users.username=keep"

# Test addresses from tt_address, anonymised
SYNC_ANONYMISE="tt_address.name=pseudonym tt_address.first_name=pseudonym tt_address.last_name=pseudonym tt_address.email=email tt_address.phone=empty tt_address.mobile=empty tt_address.address=empty"

# Powermail submissions are needed to test the module: transfer them anonymised
SYNC_KEEP_TABLES="tx_powermail_domain_model_mail tx_powermail_domain_model_answer"

# Staging only holds test data: pull it completely
SYNC_STAGING_PRIVACY_DEFAULTS=0
```

With `SYNC_KEEP_TABLES` for Powermail, the default rules replace sender name, sender and receiver address and subject by pseudonyms and empty the body, IP address, user agent and marketing fields of `tx_powermail_domain_model_mail`; every answer `value` becomes `value-<uid>`. Answers of multi-value fields (checkboxes) are stored as JSON and become plain text then.

To see what applies to an environment without pulling anything:

```bash
.ddev/typo3-sync/bin/sync live check
```

### What to keep in mind

- **Wrong settings stop the pull before anything is transferred.** An unknown method or an invalid table name is reported before the connection is made. If a row cannot be parsed during anonymisation, the pull stops and the local database stays as it was; data that could not be anonymised is never passed on.
- **Missing columns are reported, not fatal.** A rule for a column that a table does not have (e.g. an older extension version) prints a warning and is skipped. Check the warnings when you add your own rules.
- **Only what is configured is protected.** Personal data in other tables (`be_users`, `tt_address`, `tx_news` authors, data of your own extensions) is transferred as it is, unless you add rules or leave the table out. Review the tables of your project once.
- **Files are not anonymised.** fileadmin is copied as it is, including uploads such as profile pictures or Powermail attachments stored there.
- **Never push an anonymised database to live.** `ddev push` replaces the whole server database, which would overwrite real users with pseudonyms. Keep `SYNC_LIVE_ALLOW_PUSH=0`.
- **Earlier pulls:** DDEV replaces the whole local database on every pull, so the next pull also removes clear data from earlier ones. Old dumps in your own backups or snapshots (`ddev snapshot`) are not touched.
- The filter needs `php` on the server (`SYNC_<ENV>_PHP`, already required) and a place for a temporary file: the system temp directory, or the deploy path where `/tmp` is closed to the SSH user. It adds a little CPU time on the server for the anonymised tables only.

## Pushing to a server

Pushing replaces the server's database with your local one. It is refused unless `SYNC_<ENV>_ALLOW_PUSH=1` is set for that environment, so a habitual `-y` cannot overwrite production by accident. Leave it at `0` for live unless pushing there is part of your workflow.

```bash
ddev push staging                     # database and fileadmin, asks for confirmation
ddev push staging --skip-files        # database only
ddev push staging --skip-db           # fileadmin only
ddev push staging --skip-db --environment=SYNC_DRY_RUN=1   # list files that would be uploaded
```

> **Warning:** `ddev push <env> -y` skips DDEV's confirmation prompt. With `ALLOW_PUSH=1` nothing else stands between that command and the server.

What happens:

- **Database:** DDEV exports the local database. In one SSH connection the server then
  1. writes a full backup to `<deploy_path>/backups/db-backup-YYYYMMDD-HHMMSS.sql.gz`,
  2. checks that the backup contains tables (otherwise nothing is imported),
  3. imports the local dump with `typo3 database:import`,
  4. flushes all caches with `typo3 cache:flush`.

  The output names the backup file and its size. Old backups are not removed automatically.
- **fileadmin:** only files missing on the server are uploaded. Existing files are never overwritten and nothing is deleted. `_processed_` and `_temp_` are skipped.

## Site settings edited on the server

In some projects an agency changes colours, logos and the like in the TYPO3 backend (*Site Management → Settings*). TYPO3 stores that in `config/sites/<site>/settings.yaml`, which is then a Deployer shared file on the server. The same file is also in Git, where developers change it on purpose.

`ddev sync-sites <env>` brings the server's version into your working copy without losing your own changes:

```bash
ddev sync-sites live            # merge and write
ddev sync-sites live --dry-run  # only show what would change
```

For every site found under `shared/config/sites/` on the server, it compares three versions setting by setting: the last commit (`HEAD`), the server, and your working copy.

- A setting changed only on the server → the server value is taken.
- A setting changed only locally (committed or not) → your value stays.
- Both changed the same setting to different values → **conflict**: the file is left untouched, the command fails and prints the setting with all three values. Decide, edit the file, commit, and run again.
- A site that exists only on the server is created locally.

Afterwards `git diff` shows the agency's changes, ready to commit. Only `settings.yaml` files are fetched, never other server configuration.

To pull them automatically on every `ddev start`, add a hook in `.ddev/config.yaml`:

```yaml
hooks:
  post-start:
    - exec-host: ddev sync-sites live --hook
```

With `--hook`, conflicts and connection problems are shown as a warning and never stop `ddev start`.

> **Note:** The files are written in exactly the format the backend editor produces (flat keys, its quoting). Comments in `settings.yaml` are lost — just as they are whenever someone saves in the editor.

If a project's site settings are not shared on the server (they are deployed from Git instead), `sync-sites` reports that there is nothing to do.

### Keeping both sides on deployment (Deployer recipe)

Without help, a shared `settings.yaml` means a committed change never reaches the server: Deployer only copies a shared file from the release when it does not exist in `shared/` yet. If the file is also excluded from rsync, the first deployment even leaves an *empty* file. The recipe fixes both.

Include it in `deploy.php` (it is part of the add-on, so the deployment runner has it in its checkout):

```php
require __DIR__ . '/.ddev/typo3-sync/deployer/site-settings.php';
```

Then remove the site settings from your own configuration — the recipe handles them:

```php
// before
set('shared_files', ['config/system/additional.php', 'config/sites/main/settings.yaml']);
// after
set('shared_files', ['config/system/additional.php']);
```

and take them out of the rsync `exclude` list as well, if they were in it (often via `array_merge($sharedDirectories, $sharedFiles, ...)`, in which case removing them from `shared_files` is enough).

On every deployment, before `deploy:shared`, the task `typo3:site-settings:merge`:

1. finds every `config/sites/<site>/settings.yaml` in the checkout and makes it a shared file — new sites need no extra entry,
2. merges the server version with the Git version setting by setting, using the Git version of the previous deployment (kept in `shared/.typo3-sync/site-settings/`) as the base,
3. uploads the result only if it differs, and stores the current Git version as the next base.

If the backend and Git changed the same setting differently, the deployment **stops before anything on the server changes** and names site, setting and both values. Resolve it locally with `ddev sync-sites <env>`, commit, and deploy again.

On the first deployment with the recipe there is no base yet. Git is used as the base then, so every value that differs on the server is treated as a backend change and kept. Differences that came from Git take effect from the next commit that changes them.

The runner needs `php`, `rsync` and the project's `vendor/` (for `symfony/yaml`, which every TYPO3 project has). Options: `typo3_sync_local_php` (PHP binary on the runner, default `php`) and `typo3_sync_project_root`.

## Migrating from `sync.sh`

1. Install the add-on: `ddev add-on get wwagner-net/ddev-typo3-sync`.
2. Fill in `.ddev/typo3-sync.env` (see [Configuration](#configuration)); keep `ALLOW_PUSH=0` for live unless you really push there.
3. Try it: `ddev pull live --skip-db` (files only, harmless), then `ddev pull live`.
4. If the project used `exec-host: ./sync.sh fetch-sites` as a `post-start` hook in `.ddev/config.yaml`, replace it with `exec-host: ddev sync-sites live --hook`.
5. If site settings are shared on the server (edited in the backend), include the [Deployer recipe](#keeping-both-sides-on-deployment-deployer-recipe) and remove the site settings from `shared_files` in `deploy.php`. Deploy once so the base files are created.
6. Delete `sync.sh`, `config.sh` and `config.example.sh`, and remove them from the rsync `exclude` list in `deploy.php`. `config.sh` held database passwords; consider changing them if the repository was ever shared.
7. Commit `.ddev/typo3-sync.env`, `.ddev/providers/{live,staging}.yaml`, `.ddev/config.typo3-sync.yaml`, `.ddev/commands/host/sync-sites`, `.ddev/typo3-sync/` and `.ddev/addon-metadata/typo3-sync/` so the whole team gets the same setup.

To go back, restore the old files from Git history and run `ddev add-on remove typo3-sync`. The base files under `shared/.typo3-sync/` on the server do no harm without the recipe.

## Tested with

- DDEV v1.25.5 on macOS (Apple Silicon), TYPO3 14.3, typo3-console 9, shared hosting with PHP 8.4
- Real pull of a production site (98 tables, 27 MB compressed; fileadmin of 1.4 GB with 81 new files): 27 seconds
- Real database push to a staging site, including a 23 MB backup: about 4 minutes, almost all of it the import on the server

The database host in the server's TYPO3 configuration must work for command-line tools too. On some shared hosts `localhost` makes mysqldump look for a socket that does not exist; use `127.0.0.1` there.

## Development

```bash
composer install
vendor/bin/phpunit        # merge logic, anonymisation filter
bats tests/unit.bats      # scripts, no DDEV needed
bats tests/test.bats      # add-on inside a throwaway DDEV project
```

## Licence

Apache License 2.0, see [LICENSE](LICENSE).
