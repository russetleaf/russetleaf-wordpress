#!/usr/bin/env bats
# shellcheck source-path=SCRIPTDIR
#
# kind-test.bats
#
# Tests for kind-test.sh, with kubectl, helm and openssl stubbed: no cluster is reached
# and nothing is installed. The kubectl stub answers as a working run would, unless the
# test sets one of its variables, and logs every call.
#
# This program is licensed under the terms of the GNU General Public License v3.0.

# shellcheck source=SCRIPTDIR/../../lib/bats-helpers.bash
source "${BATS_TEST_DIRNAME}/../../lib/bats-helpers.bash"

SCRIPT="${BATS_TEST_DIRNAME}/../kind-test.sh"

function setup() {
  local util

  make_isolated_bin
  for util in mktemp chmod mkdir tr rm sed; do
    ln -s "$(command -v "${util}")" "${BIN}/${util}"
  done
  export KUBECTL_LOG="${BATS_TEST_TMPDIR}/kubectl.log"
  export HELM_LOG="${BATS_TEST_TMPDIR}/helm.log"
  export FAKE_PASSWORD="fake-app-password-not-to-print"
  LOGS="${BATS_TEST_TMPDIR}/logs"
  GITOPS="${BATS_TEST_TMPDIR}/russetleaf-gitops"
  mkdir -p "${GITOPS}/bootstrap/onprem" "${GITOPS}/platform/valkey/overlays/onprem"
  printf '%s\n' "spec:" "  sources:" "    - repoURL: https://valkey.io/valkey-helm/" \
    "      chart: valkey" "      targetRevision: 1.1.1" \
    "    - repoURL: https://github.com/russetleaf/russetleaf-gitops.git" \
    "      targetRevision: main" >"${GITOPS}/bootstrap/onprem/valkey.yaml"
  : >"${GITOPS}/platform/valkey/overlays/onprem/values.yaml"

  # The single quotes are the stubs' own code, expanded when the stubs run.
  # shellcheck disable=SC2016
  stub_script kubectl '
args="$*"
echo "${args//$'"'"'\n'"'"'/ }" >>"${KUBECTL_LOG}"
case "$*" in
  "config view"*) echo "${KUBE_SERVER:-https://127.0.0.1:41234}" ;;
  *"get pod site-test"*) echo "${SITE_TEST_PHASE:-Succeeded}" ;;
  *"get pods -o jsonpath"*) echo "wordpress-0 site-test" ;;
  *"redis status"*) echo "${CACHE_STATUS:-Status: Connected}" ;;
  *"application-password create"*) echo "${FAKE_PASSWORD}" ;;
  *"logs site-test"*) echo "All tests passed" ;;
  *) exit 0 ;;
esac'
  # shellcheck disable=SC2016
  stub_script helm 'echo "$*" >>"${HELM_LOG}"'
  # shellcheck disable=SC2016
  stub_script openssl '
case "$1" in
  rand) echo 0123456789abcdef0123456789abcdef ;;
  *) exit 0 ;;
esac'
}

function run_test() {
  run_isolated "${SCRIPT}" --no-color --gitops-dir "${GITOPS}" --logs-dir "${LOGS}" "$@"
}

@test "--help shows the options and exit codes, and exits 0" {
  run "${SCRIPT}" --help
  [ "${status}" -eq 0 ]
  [[ "${output}" == *"Usage: kind-test.sh"* ]]
  [[ "${output}" == *"Exit codes:"* ]]
}

@test "an unknown option exits 64" {
  run "${SCRIPT}" --bogus
  [ "${status}" -eq 64 ]
  [[ "${output}" == *"invalid option: --bogus"* ]]
}

@test "an option without its value exits 64" {
  run "${SCRIPT}" --cluster
  [ "${status}" -eq 64 ]
  [[ "${output}" == *"--cluster needs a value"* ]]
}

@test "a working run passes, installs Valkey and the chart, and deletes the namespaces" {
  run_test
  [ "${status}" -eq 0 ]
  [[ "${output}" == *"All tests passed"* ]]
  [[ "${output}" != *"FAIL"* ]]
  grep -q -- "install valkey valkey --repo https://valkey.io/valkey-helm/ --version 1.1.1" "${HELM_LOG}"
  grep -q -- "--set metrics.serviceMonitor.enabled=false" "${HELM_LOG}"
  grep -q -- "install wordpress .*/chart .*--set image.tag=ci --wait --wait-for-jobs" "${HELM_LOG}"
  grep -q -- "apply -f .*/ci/manifests/site-test.yaml" "${KUBECTL_LOG}"
  grep -q -- "delete namespace wordpress-test wordpress-deps-test" "${KUBECTL_LOG}"
  [ ! -d "${LOGS}" ]
}

@test "every kubectl and helm call names the kind context" {
  run_test
  [ "${status}" -eq 0 ]
  run grep -vc -- "^--context kind-rl-ci \|^config view" "${KUBECTL_LOG}"
  [ "${output}" = "0" ]
  run grep -vc -- "^--kube-context kind-rl-ci " "${HELM_LOG}"
  [ "${output}" = "0" ]
}

@test "the application password is never printed" {
  run_test
  [ "${status}" -eq 0 ]
  [[ "${output}" != *"${FAKE_PASSWORD}"* ]]
  run grep -c -- "${FAKE_PASSWORD}" "${KUBECTL_LOG}"
  [ "${output}" = "0" ]
}

@test "a context that is not a local kind cluster exits 78 before changing anything" {
  export KUBE_SERVER="https://rl-onprem.example:6443"
  run_test
  [ "${status}" -eq 78 ]
  [[ "${output}" == *"is not a local kind cluster"* ]]
  run grep -c -- "apply\|create\|delete" "${KUBECTL_LOG}"
  [ "${output}" = "0" ]
  [ ! -f "${HELM_LOG}" ]
}

@test "a missing russetleaf-gitops checkout exits 78" {
  run_isolated "${SCRIPT}" --no-color --gitops-dir "${BATS_TEST_TMPDIR}/none"
  [ "${status}" -eq 78 ]
  [[ "${output}" == *"no russetleaf-gitops checkout"* ]]
}

@test "a failed site-test pod exits 1 and collects the logs" {
  export SITE_TEST_PHASE="Failed"
  run_test
  [ "${status}" -eq 1 ]
  [[ "${output}" == *"FAIL: the pod site-test passed (phase: Failed)"* ]]
  [[ "${output}" == *"1 test(s) failed"* ]]
  [ -f "${LOGS}/wordpress-test-events.txt" ]
  [ -f "${LOGS}/wordpress-deps-test-pods.txt" ]
  [ -f "${LOGS}/wordpress-test-site-test.log" ]
  grep -q -- "delete namespace" "${KUBECTL_LOG}"
}

@test "an object cache that is not connected exits 1" {
  export CACHE_STATUS="Status: Not connected"
  run_test
  [ "${status}" -eq 1 ]
  [[ "${output}" == *"FAIL: Redis Object Cache is connected to Valkey"* ]]
}

@test "--keep leaves the namespaces, and --image-tag and --cluster are used" {
  run_test --keep --image-tag pr-12 --cluster other
  [ "${status}" -eq 0 ]
  [[ "${output}" == *"left in place"* ]]
  grep -q -- "--set image.tag=pr-12" "${HELM_LOG}"
  grep -q -- "^--context kind-other " "${KUBECTL_LOG}"
  run grep -c -- "delete namespace" "${KUBECTL_LOG}"
  [ "${output}" = "0" ]
}
