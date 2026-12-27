# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.3.1] - 2026-12-27

### Fixed

- Pull with anonymisation no longer fails on hosts where the SSH user cannot write to `/tmp`; the temporary filter then goes into the deploy path and is removed afterwards

## [0.3.0] - 2026-12-07

### Added

- Personal data protected on pull by default: `sys_history` and Powermail submissions are pulled without data, frontend users are anonymised. Anonymisation runs on the server, so the original values never leave it
- Settings `SYNC_PRIVACY_DEFAULTS`, `SYNC_SKIP_TABLES`, `SYNC_KEEP_TABLES` and `SYNC_ANONYMISE`, globally or per environment, with the methods `pseudonym`, `email`, `password`, `empty`, `null` and `keep`
- `sync <env> check` lists the tables pulled without data and the anonymisation rules

## [0.2.0] - 2026-11-29

### Changed

- Pull also leaves out processed-file records and HTTP reports; processed images are created again locally when needed
- All caches are flushed after a pull, file caches included

## [0.1.0] - 2026-11-27

### Added

- Add-on skeleton with installation that creates the project configuration once and never overwrites it
- Per-project configuration of server environments without any database credentials
- Pull of database and fileadmin from live and staging, with cache and session tables left out
- Local site made usable again automatically after a pull, including a reset of multi-factor authentication for the main admin
- Push of database and fileadmin, refused unless explicitly allowed per environment
- Full remote backup before every database push; nothing is imported if the backup fails or is empty
- Upload of new files only, never overwriting files on the server, with a dry-run mode
- Merge of site settings edited in the backend into the working copy, setting by setting, keeping uncommitted local changes and stopping on real conflicts
- Hook mode for that merge that never blocks starting the project
- Deployer recipe that merges site settings from the backend and from Git on every deployment, makes every site a shared file automatically and stops the deployment on conflicting changes before anything on the server changes

[Unreleased]: https://github.com/wwagner-net/ddev-typo3-sync/compare/v0.3.1...HEAD
[0.3.1]: https://github.com/wwagner-net/ddev-typo3-sync/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/wwagner-net/ddev-typo3-sync/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/wwagner-net/ddev-typo3-sync/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/wwagner-net/ddev-typo3-sync/releases/tag/v0.1.0
