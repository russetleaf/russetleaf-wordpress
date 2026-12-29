#!/usr/bin/env bats
# shellcheck source-path=SCRIPTDIR
#
# front-end-test.bats
#
# Tests for front-end-test.sh, with docker stubbed: nothing is seeded, installed
# or run. The docker stub logs every call and fails Playwright or Lighthouse CI when the
# test sets PLAYWRIGHT_FAILS or LIGHTHOUSE_FAILS.
#
# This program is licensed under the terms of the GNU General Public License v3.0.

# shellcheck source=SCRIPTDIR/../../lib/bats-helpers.bash
source "${BATS_TEST_DIRNAME}/../../lib/bats-helpers.bash"

SCRIPT="${BATS_TEST_DIRNAME}/../front-end-test.sh"

function setup() {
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

@test "seeds, installs the pinned packages and runs every check in the pinned image" {
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 0 ]
  [[ "${output}" == *"Every check passed."* ]]
  grep -q -- "exec -T wordpress wp eval-file -" "${DOCKER_LOG}"
  grep -q -- "npm ci --ignore-scripts" "${DOCKER_LOG}"
  grep -q -- "npx playwright test$" "${DOCKER_LOG}"
  grep -q -- "npx lhci autorun --config=./lighthouserc.cjs" "${DOCKER_LOG}"
  # Every run in the image pinned by digest, on the host's network, as the caller
  run grep -c -- "--network host --user $(id -u):$(id -g) .*mcr.microsoft.com/playwright:v[0-9.]*-noble@sha256:[0-9a-f]\{64\}" "${DOCKER_LOG}"
  [ "${output}" = "3" ]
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
  run grep -c -- "eval-file\|lhci" "${DOCKER_LOG}"
  [ "${output}" = "0" ]
}
