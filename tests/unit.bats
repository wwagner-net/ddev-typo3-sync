#!/usr/bin/env bats

# Fast tests for typo3-sync/bin/sync without DDEV.
# ssh and rsync are replaced by test doubles (tests/stubs) that run the
# "server" side locally in a temporary copy of tests/fixtures/server.
#   bats ./tests/unit.bats

setup() {
  set -eu -o pipefail
  TEST_BREW_PREFIX="$(brew --prefix 2>/dev/null || true)"
  export BATS_LIB_PATH="${BATS_LIB_PATH}:${TEST_BREW_PREFIX}/lib:/usr/lib/bats"
  bats_load_library bats-assert
  bats_load_library bats-file
  bats_load_library bats-support

  export DIR="$(cd "$(dirname "${BATS_TEST_FILENAME}")/.." >/dev/null 2>&1 && pwd)"
  export SYNC="$DIR/typo3-sync/bin/sync"
  export REAL_RSYNC="$(command -v rsync)"
  export PATH="$DIR/tests/stubs:$PATH"

  export WORK="$(mktemp -d)"
  export STUB_LOG="$WORK/stub.log"
  touch "$STUB_LOG"
  export SERVER="$WORK/server"
  cp -R "$DIR/tests/fixtures/server" "$SERVER"
  mkdir -p "$SERVER/shared/public/fileadmin" "$SERVER/shared/config/sites"

  export DDEV_APPROOT="$WORK/project"
  mkdir -p "$DDEV_APPROOT/.ddev" "$DDEV_APPROOT/public/fileadmin"
  export DDEV_FILES_DIRS=/var/www/html/public/fileadmin
  write_config 0
}

teardown() {
  rm -rf "$WORK"
}

write_config() {
  cat >"$DDEV_APPROOT/.ddev/typo3-sync.env" <<EOF
SYNC_LIVE_HOST=testhost
SYNC_LIVE_PATH=$SERVER
SYNC_LIVE_PHP=$DIR/tests/stubs/fake-php
SYNC_LIVE_ALLOW_PUSH=$1
EOF
}

ssh_connections() {
  grep -c '^ssh ' "$STUB_LOG" || true
}

@test "missing value aborts before contacting the server" {
  sed -i.bak '/^SYNC_LIVE_PATH=/d' "$DDEV_APPROOT/.ddev/typo3-sync.env"
  run "$SYNC" live db-pull
  assert_failure
  assert_output --partial "SYNC_LIVE_PATH"
  assert_equal "$(cat "$STUB_LOG")" ""
}

@test "missing configuration file is reported" {
  rm "$DDEV_APPROOT/.ddev/typo3-sync.env"
  run "$SYNC" live info
  assert_failure
  assert_output --partial "configuration file not found"
}

@test "environment name maps to upper-case variables" {
  cat >>"$DDEV_APPROOT/.ddev/typo3-sync.env" <<EOF
SYNC_MY_STAGE_HOST=stagehost
SYNC_MY_STAGE_PATH=/srv/stage
SYNC_MY_STAGE_PHP=php
EOF
  run "$SYNC" my-stage info
  assert_success
  assert_output "stagehost:/srv/stage"
}

@test "invalid environment name is rejected" {
  run "$SYNC" 'live;rm' info
  assert_failure
  assert_output --partial "invalid environment name"
}

@test "upload directories are mapped from container to host paths" {
  export DDEV_FILES_DIRS=/var/www/html/web/uploads
  mkdir -p "$SERVER/shared/web/uploads"
  echo hello >"$SERVER/shared/web/uploads/a.txt"
  run "$SYNC" live files-import
  assert_success
  assert_file_exists "$DDEV_APPROOT/web/uploads/a.txt"
}

@test "db-pull exports with exclusions in one connection" {
  run "$SYNC" live db-pull
  assert_success
  assert_output --partial "received 1 tables"
  assert_equal "$(ssh_connections)" "1"
  run sh -c "gzip -dc '$DDEV_APPROOT/.ddev/.downloads/db.sql.gz'"
  assert_output --partial "CREATE TABLE \`pages\`"
  assert_output --partial "-e cache_* -e cf_* -e [bf]e_sessions -e sys_log -e sys_http_report -e sys_file_processedfile"
}

@test "db-pull failure leaves no dump for DDEV to import" {
  mkdir -p "$DDEV_APPROOT/.ddev/.downloads"
  echo stale | gzip >"$DDEV_APPROOT/.ddev/.downloads/db.sql.gz"
  FAKE_EXPORT_FAIL=1 run "$SYNC" live db-pull
  assert_failure
  assert_output --partial "local database left unchanged"
  assert_file_not_exists "$DDEV_APPROOT/.ddev/.downloads/db.sql.gz"
  assert_file_not_exists "$DDEV_APPROOT/.ddev/.downloads/db.sql.gz.part"
}

@test "db-pull rejects an empty export" {
  FAKE_EXPORT_EMPTY=1 run "$SYNC" live db-pull
  assert_failure
  assert_output --partial "is empty"
  assert_file_not_exists "$DDEV_APPROOT/.ddev/.downloads/db.sql.gz"
}

@test "files-import copies new files, keeps local extras, skips processed files" {
  echo new >"$SERVER/shared/public/fileadmin/new.txt"
  mkdir -p "$SERVER/shared/public/fileadmin/_processed_" "$SERVER/shared/public/fileadmin/_temp_"
  echo x >"$SERVER/shared/public/fileadmin/_processed_/thumb.png"
  echo x >"$SERVER/shared/public/fileadmin/_temp_/tmp.txt"
  echo mine >"$DDEV_APPROOT/public/fileadmin/local-only.txt"
  run "$SYNC" live files-import
  assert_success
  assert_file_exists "$DDEV_APPROOT/public/fileadmin/new.txt"
  assert_file_exists "$DDEV_APPROOT/public/fileadmin/local-only.txt"
  assert_file_not_exists "$DDEV_APPROOT/public/fileadmin/_processed_/thumb.png"
  assert_file_not_exists "$DDEV_APPROOT/public/fileadmin/_temp_/tmp.txt"
}

make_local_dump() {
  mkdir -p "$DDEV_APPROOT/.ddev/.downloads"
  printf 'CREATE TABLE `local` (id int);\n' | gzip >"$DDEV_APPROOT/.ddev/.downloads/db.sql.gz"
}

@test "push without permission transfers nothing and names the setting" {
  make_local_dump
  echo new >"$DDEV_APPROOT/public/fileadmin/new.txt"
  run "$SYNC" live db-push
  assert_failure
  assert_output --partial "SYNC_LIVE_ALLOW_PUSH=1"
  run "$SYNC" live files-push
  assert_failure
  assert_output --partial "SYNC_LIVE_ALLOW_PUSH=1"
  assert_equal "$(cat "$STUB_LOG")" ""
  assert_file_not_exists "$SERVER/imported.sql"
  assert_file_not_exists "$SERVER/shared/public/fileadmin/new.txt"
}

@test "db-push backs up, imports and flushes caches in one connection" {
  write_config 1
  make_local_dump
  run "$SYNC" live db-push
  assert_success
  assert_output --regexp "backup .*/backups/db-backup-[0-9]{8}-[0-9]{6}\.sql\.gz \(.*, 1 tables\)"
  assert_equal "$(ssh_connections)" "1"
  run grep -c 'CREATE TABLE `local`' "$SERVER/imported.sql"
  assert_output "1"
  assert_file_exists "$SERVER/flushed"
  run sh -c "gzip -dc '$SERVER'/backups/db-backup-*.sql.gz"
  assert_output --partial 'CREATE TABLE `pages`'
  refute_output --partial "-e cache_*"
}

@test "db-push imports nothing when the backup is empty" {
  write_config 1
  make_local_dump
  FAKE_EXPORT_EMPTY=1 run "$SYNC" live db-push
  assert_failure
  assert_output --partial "is empty - nothing imported"
  assert_file_not_exists "$SERVER/imported.sql"
  assert_file_not_exists "$SERVER/flushed"
}

@test "db-push imports nothing when the backup fails" {
  write_config 1
  make_local_dump
  FAKE_EXPORT_FAIL=1 run "$SYNC" live db-push
  assert_failure
  assert_output --partial "backup failed - nothing imported"
  assert_file_not_exists "$SERVER/imported.sql"
}

@test "files-push uploads only missing files" {
  write_config 1
  echo local >"$DDEV_APPROOT/public/fileadmin/both.txt"
  echo server >"$SERVER/shared/public/fileadmin/both.txt"
  echo new >"$DDEV_APPROOT/public/fileadmin/new.txt"
  mkdir -p "$DDEV_APPROOT/public/fileadmin/_processed_"
  echo x >"$DDEV_APPROOT/public/fileadmin/_processed_/thumb.png"
  run "$SYNC" live files-push
  assert_success
  assert_equal "$(cat "$SERVER/shared/public/fileadmin/both.txt")" "server"
  assert_file_exists "$SERVER/shared/public/fileadmin/new.txt"
  assert_file_not_exists "$SERVER/shared/public/fileadmin/_processed_/thumb.png"
}

@test "files-push dry run lists files without transferring them" {
  write_config 1
  echo new >"$DDEV_APPROOT/public/fileadmin/new.txt"
  SYNC_DRY_RUN=1 run "$SYNC" live files-push
  assert_success
  assert_output --partial "DRY RUN"
  assert_output --partial "new.txt"
  assert_file_not_exists "$SERVER/shared/public/fileadmin/new.txt"
}

@test "sites-fetch returns only settings.yaml files, and nothing when none are shared" {
  run "$SYNC" live sites-fetch "$WORK/fetched"
  assert_success
  assert_equal "$(find "$WORK/fetched" -type f | wc -l | tr -d ' ')" "0"
  mkdir -p "$SERVER/shared/config/sites/main" "$SERVER/shared/config/system"
  echo "a: 1" >"$SERVER/shared/config/sites/main/settings.yaml"
  echo "base: x" >"$SERVER/shared/config/sites/main/config.yaml"
  echo "<?php" >"$SERVER/shared/config/system/additional.php"
  run "$SYNC" live sites-fetch "$WORK/fetched"
  assert_success
  assert_equal "$(cd "$WORK/fetched" && find . -type f)" "./config/sites/main/settings.yaml"
  assert_equal "$(ssh_connections)" "0"
}
