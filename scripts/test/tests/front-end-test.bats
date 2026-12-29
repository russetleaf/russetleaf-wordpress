#!/usr/bin/env bats
# shellcheck source-path=SCRIPTDIR
#
# front-end-test.bats
#
# Tests for front-end-test.sh, with docker stubbed: nothing is seeded, installed
# or run. The script runs from a copy in a temporary folder laid out as the repository
# (scripts/test/, scripts/lib/, tests/e2e/), so what it removes or writes under
# tests/e2e/ never touches the real checkout. The docker stub logs every call and fails
# Playwright or Lighthouse CI when the test sets PLAYWRIGHT_FAILS or LIGHTHOUSE_FAILS.
#
# This program is licensed under the terms of the GNU General Public License v3.0.

# shellcheck source=SCRIPTDIR/../../lib/bats-helpers.bash
source "${BATS_TEST_DIRNAME}/../../lib/bats-helpers.bash"

function setup() {
  local repo="${BATS_TEST_TMPDIR}/repo"

  mkdir -p "${repo}/scripts/test" "${repo}/scripts/lib" "${repo}/tests/e2e/seed" "${repo}/tests/e2e/reports"
  cp "${BATS_TEST_DIRNAME}/../front-end-test.sh" "${repo}/scripts/test/"
  cp "${BATS_TEST_DIRNAME}/../../lib/common.sh" "${repo}/scripts/lib/"
  echo "<?php // seed" >"${repo}/tests/e2e/seed/seed.php"
  echo "stale" >"${repo}/tests/e2e/reports/axe-summary.md"
  SCRIPT="${repo}/scripts/test/front-end-test.sh"
  E2E_DIR="${repo}/tests/e2e"

  make_isolated_bin
  ln -s "$(command -v rm)" "${BIN}/rm"
  export DOCKER_LOG="${BATS_TEST_TMPDIR}/docker.log"
  # The single quotes are the stub's own code, expanded when the stub runs.
  # shellcheck disable=SC2016
  stub_script docker '
echo "$*" >>"${DOCKER_LOG}"
case "$*" in
  *"eval-file -"*) cat >/dev/null; echo "Success: seed content loaded" ;;
  *"playwright test"*) [[ -z "${PLAYWRIGHT_FAILS:-}" ]] ;;
  *"lhci autorun"*) [[ -z "${LIGHTHOUSE_FAILS:-}" ]] ;;
  *) exit 0 ;;
esac'
}

@test "--help shows the options and exit codes, and exits 0" {
  run "${SCRIPT}" --help
  [ "${status}" -eq 0 ]
  [[ "${output}" == *"Usage: front-end-test.sh"* ]]
  [[ "${output}" == *"--update-snapshots"* ]]
  [[ "${output}" == *"Exit codes:"* ]]
}

@test "an unknown option exits 64" {
  run "${SCRIPT}" --bogus
  [ "${status}" -eq 64 ]
  [[ "${output}" == *"invalid option: --bogus"* ]]
}

@test "gives WordPress its network addresses, seeds, and runs every check in the pinned image" {
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 0 ]
  [[ "${output}" == *"Every check passed."* ]]
  grep -q -- "-f ${E2E_DIR}/compose.e2e.yaml up --wait --detach --no-build wordpress" "${DOCKER_LOG}"
  grep -q -- "-f ${E2E_DIR}/compose.e2e.yaml exec -T wordpress wp eval-file -" "${DOCKER_LOG}"
  grep -q -- "npm ci --ignore-scripts" "${DOCKER_LOG}"
  grep -q -- "npx playwright test$" "${DOCKER_LOG}"
  grep -q -- "npx lhci autorun --config=./lighthouserc.cjs" "${DOCKER_LOG}"
  # Every run in the image pinned by digest, on the Compose network, as the caller,
  # against the site's service name
  run grep -c -- "--network russetleaf-wordpress_default --user $(id -u):$(id -g) .*BASE_URL=http://wordpress:8080 .*mcr.microsoft.com/playwright:v[0-9.]*-noble@sha256:[0-9a-f]\{64\}" "${DOCKER_LOG}"
  [ "${output}" = "3" ]
  # The previous run's accessibility summary is removed, in the copy only
  [ ! -e "${E2E_DIR}/reports/axe-summary.md" ]
}

@test "a failed Playwright run still runs Lighthouse CI, and exits 1" {
  export PLAYWRIGHT_FAILS=1
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 1 ]
  [[ "${output}" == *"FAIL: the visual or accessibility tests"* ]]
  [[ "${output}" == *"pass: Lighthouse CI's budgets"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
}

@test "a failed budget exits 1" {
  export LIGHTHOUSE_FAILS=1
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 1 ]
  [[ "${output}" == *"FAIL: Lighthouse CI's budgets"* ]]
}

@test "--update-snapshots, --no-seed and --no-lighthouse change what runs" {
  run_isolated "${SCRIPT}" --no-color --update-snapshots --no-seed --no-lighthouse
  [ "${status}" -eq 0 ]
  grep -q -- "npx playwright test --update-snapshots" "${DOCKER_LOG}"
  grep -q -- "up --wait --detach --no-build wordpress" "${DOCKER_LOG}"
  run grep -c -- "eval-file\|lhci" "${DOCKER_LOG}"
  [ "${output}" = "0" ]
}
