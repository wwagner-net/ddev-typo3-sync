#!/usr/bin/env bats

# Integration tests: install the add-on into a throwaway DDEV project.
# Requires bats-core, bats-assert, bats-file, bats-support.
#   bats ./tests/test.bats
# Faster tests without DDEV live in tests/unit.bats.

setup() {
  set -eu -o pipefail


  TEST_BREW_PREFIX="$(brew --prefix 2>/dev/null || true)"
  export BATS_LIB_PATH="${BATS_LIB_PATH}:${TEST_BREW_PREFIX}/lib:/usr/lib/bats"
  bats_load_library bats-assert
  bats_load_library bats-file
  bats_load_library bats-support

  export DIR="$(cd "$(dirname "${BATS_TEST_FILENAME}")/.." >/dev/null 2>&1 && pwd)"
  export PROJNAME="test-typo3-sync"
  mkdir -p "${HOME}/tmp"
  export TESTDIR="$(mktemp -d "${HOME}/tmp/${PROJNAME}.XXXXXX")"
  export DDEV_NONINTERACTIVE=true
  export DDEV_NO_INSTRUMENTATION=true
  export CI=true
  ddev delete -Oy "${PROJNAME}" >/dev/null 2>&1 || true
  cd "${TESTDIR}"
  mkdir -p public/fileadmin
  run ddev config --project-name="${PROJNAME}" --project-type=php --docroot=public --upload-dirs=fileadmin --project-tld=ddev.site
  assert_success
  run ddev start -y
  assert_success
}

teardown() {
  set -eu -o pipefail
  ddev delete -Oy "${PROJNAME}" >/dev/null 2>&1
  if [ -n "${GITHUB_ENV:-}" ]; then
    [ -e "${GITHUB_ENV:-}" ] && echo "TESTDIR=${HOME}/tmp/${PROJNAME}" >> "${GITHUB_ENV}"
  else
    [ "${TESTDIR}" != "" ] && rm -rf "${TESTDIR}"
  fi
}

@test "install from directory creates the project configuration" {
  set -eu -o pipefail
  run ddev add-on get "${DIR}"
  assert_success
  assert_file_exists .ddev/typo3-sync.env
  assert_file_exists .ddev/typo3-sync.env.example
  run grep -c '#ddev-generated' .ddev/typo3-sync.env
  assert_output "0"
}

@test "reinstalling keeps an existing project configuration" {
  set -eu -o pipefail
  run ddev add-on get "${DIR}"
  assert_success
  echo "SYNC_LIVE_HOST=my-own-alias" >.ddev/typo3-sync.env
  run ddev add-on get "${DIR}"
  assert_success
  assert_output --partial "Keeping existing .ddev/typo3-sync.env"
  run cat .ddev/typo3-sync.env
  assert_output "SYNC_LIVE_HOST=my-own-alias"
  assert_file_executable .ddev/typo3-sync/bin/sync
}

# Configure the add-on against a fake server (local directory, ssh/rsync test doubles).
use_fake_server() {
  export REAL_RSYNC="$(command -v rsync)"
  export PATH="${DIR}/tests/stubs:${PATH}"
  export STUB_LOG="${TESTDIR}/stub.log"
  : >"${STUB_LOG}"
  export SERVER="${TESTDIR}/fake-server"
  cp -R "${DIR}/tests/fixtures/server" "${SERVER}"
  mkdir -p "${SERVER}/shared/public/fileadmin"
  echo "from server" >"${SERVER}/shared/public/fileadmin/server.txt"
  cat >.ddev/typo3-sync.env <<ENV
SYNC_LIVE_HOST=testhost
SYNC_LIVE_PATH=${SERVER}
SYNC_LIVE_PHP=${DIR}/tests/stubs/fake-php
SYNC_LIVE_ALLOW_PUSH=${1:-0}
ENV
}

@test "ddev pull live imports database and files from the server" {
  set -eu -o pipefail
  run ddev add-on get "${DIR}"
  assert_success
  use_fake_server
  run ddev pull live -y
  assert_success
  assert_output --partial "received 2 tables"
  assert_output --partial "anonymised 2 rows of fe_users"
  run ddev mysql -N -e "SELECT uid FROM pages"
  assert_output "1"
  run ddev mysql -N -e "SELECT CONCAT_WS(' ', username, email, last_name, IFNULL(mfa, 'no-mfa')) FROM fe_users WHERE uid = 9"
  assert_output "username-9 email-9@example.com last_name-9 no-mfa"
  assert_file_exists public/fileadmin/server.txt
  run grep -c '^ssh ' "${STUB_LOG}"
  assert_output "1"
}

@test "failed export leaves the local database unchanged" {
  set -eu -o pipefail
  run ddev add-on get "${DIR}"
  assert_success
  use_fake_server
  ddev mysql -e "CREATE TABLE keepme (id int); INSERT INTO keepme VALUES (42);"
  FAKE_EXPORT_FAIL=1 run ddev pull live -y --skip-files
  assert_failure
  run ddev mysql -N -e "SELECT id FROM keepme"
  assert_output "42"
}

@test "ddev push live -y without permission changes nothing on the server" {
  set -eu -o pipefail
  run ddev add-on get "${DIR}"
  assert_success
  use_fake_server 0
  echo "local" >public/fileadmin/local.txt
  run ddev push live -y
  assert_failure
  assert_output --partial "SYNC_LIVE_ALLOW_PUSH=1"
  assert_file_not_exists "${SERVER}/imported.sql"
  assert_file_not_exists "${SERVER}/shared/public/fileadmin/local.txt"
  run grep -c '^ssh ' "${STUB_LOG}"
  assert_output "0"
}

@test "ddev push live with permission backs up and imports the local database" {
  set -eu -o pipefail
  run ddev add-on get "${DIR}"
  assert_success
  use_fake_server 1
  ddev mysql -e "CREATE TABLE pushed_table (id int); INSERT INTO pushed_table VALUES (7);"
  echo "local" >public/fileadmin/local.txt
  run ddev push live -y
  assert_success
  assert_output --partial "backup "
  run grep -c 'pushed_table' "${SERVER}/imported.sql"
  refute_output "0"
  assert_file_exists "${SERVER}/flushed"
  assert_file_exists "${SERVER}/shared/public/fileadmin/local.txt"
}

# Project with two sites under Git and a fake server holding the agency's version.
setup_sites() {
  run ddev add-on get "${DIR}"
  assert_success
  use_fake_server
  # symfony/yaml for the merge script inside the container
  if [ -d "${DIR}/vendor/symfony/yaml" ]; then
    cp -R "${DIR}/vendor" vendor
  else
    ddev composer require --no-interaction --quiet symfony/yaml >/dev/null
  fi
  mkdir -p config/sites/main config/sites/other
  printf "page.logo.width: 500\npage.logo.height: 80\npage.color: red\n" >config/sites/main/settings.yaml
  printf "a: 1\n" >config/sites/other/settings.yaml
  git init -q && git add config && git -c user.name=t -c user.email=t@example.com commit -qm base
  mkdir -p "${SERVER}/shared/config/sites/main" "${SERVER}/shared/config/sites/other" "${SERVER}/shared/config/sites/agency-new"
  # agency changed the width on the server
  printf "page.logo.width: 600\npage.logo.height: 80\npage.color: red\n" >"${SERVER}/shared/config/sites/main/settings.yaml"
  printf "a: 1\n" >"${SERVER}/shared/config/sites/other/settings.yaml"
  printf "b: 2\n" >"${SERVER}/shared/config/sites/agency-new/settings.yaml"
  ddev mutagen sync >/dev/null 2>&1 || true
}

@test "sync-sites merges server changes and keeps uncommitted local changes" {
  set -eu -o pipefail
  setup_sites
  # uncommitted local change to another key
  printf "page.logo.width: 500\npage.logo.height: 90\npage.color: red\n" >config/sites/main/settings.yaml
  run ddev sync-sites live --dry-run
  assert_success
  assert_output --partial "would change"
  assert_output --partial "would create config/sites/agency-new/settings.yaml"
  run cat config/sites/main/settings.yaml
  assert_output --partial "page.logo.width: 500"

  run ddev sync-sites live
  assert_success
  run cat config/sites/main/settings.yaml
  assert_output "$(printf 'page.logo.width: 600\npage.logo.height: 90\npage.color: red')"
  assert_file_exists config/sites/agency-new/settings.yaml
  run cat config/sites/other/settings.yaml
  assert_output "a: 1"
}

@test "sync-sites leaves the file alone on a conflict; --hook never fails" {
  set -eu -o pipefail
  setup_sites
  # local change to the same key the agency changed
  printf "page.logo.width: 700\npage.logo.height: 80\npage.color: red\n" >config/sites/main/settings.yaml
  run ddev sync-sites live
  assert_failure
  assert_output --partial "page.logo.width: base=500, server=600, local=700"
  run cat config/sites/main/settings.yaml
  assert_output --partial "page.logo.width: 700"
  assert_dir_not_exists .ddev/.typo3-sync/sites-live

  run ddev sync-sites live --hook
  assert_success
  assert_output --partial "WARNING"

  STUB_SSH_FAIL=1 run ddev sync-sites live
  assert_failure
  STUB_SSH_FAIL=1 run ddev sync-sites live --hook
  assert_success
  assert_output --partial "WARNING"
}

@test "sync-sites reports nothing to do when the server has no shared site settings" {
  set -eu -o pipefail
  run ddev add-on get "${DIR}"
  assert_success
  use_fake_server
  run ddev sync-sites live
  assert_success
  assert_output --partial "has no shared site settings"
}
