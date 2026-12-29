#!/usr/bin/env bats
# shellcheck source-path=SCRIPTDIR
#
# compose-smoke-test.bats
#
# Tests for compose-smoke-test.sh, with docker and curl stubbed: nothing is built,
# started or requested. The docker stub answers each check as a working image would,
# unless the test sets one of its variables, and logs every call.
#
# This program is licensed under the terms of the GNU General Public License v3.0.

# shellcheck source=SCRIPTDIR/../../lib/bats-helpers.bash
source "${BATS_TEST_DIRNAME}/../../lib/bats-helpers.bash"

SCRIPT="${BATS_TEST_DIRNAME}/../compose-smoke-test.sh"

function setup() {
  make_isolated_bin
  ln -s "$(command -v tail)" "${BIN}/tail"
  export DOCKER_LOG="${BATS_TEST_TMPDIR}/docker.log"
  export DELETED_FLAG="${BATS_TEST_TMPDIR}/deleted"
  export INSTALLED_FLAG="${BATS_TEST_TMPDIR}/installed"
  # The single quotes are the stub's own code, expanded when the stub runs.
  # shellcheck disable=SC2016
  stub_script docker '
echo "$*" >>"${DOCKER_LOG}"
case "$*" in
  *wrong-ca*) echo "Error: Error establishing a database connection."; exit 1 ;;
  *"SHOW SESSION STATUS"*) echo "${TLS_VERSION:-TLSv1.3}" ;;
  *S3_Uploads\\\\Plugin*) echo "s3-uploads,metrics,harden-users,security-headers,xmlrpc-off,smtp-ses,privacy-exports" ;;
  *"redis status"*) echo "Status: Connected" ;;
  *"user get rl-smoke-editor"*) exit 1 ;;
  *"user create rl-smoke-editor"*) echo 2 ;;
  *rest_do_request*) echo -n "${EDITOR_STATUSES:-200 200 }" ;;
  *"media import"*) echo 7 ;;
  *listObjectsV2*)
    if [[ ! -f "${DELETED_FLAG}" ]]; then
      printf "uploads/rl-smoke-test.png\nuploads/rl-smoke-test-150x150.png\nuploads/rl-smoke-test-300x225.png\n"
    fi ;;
  *"post delete"*) : >"${DELETED_FLAG}" ;;
  *"run --rm install"*) : >"${INSTALLED_FLAG}" ;;
  *"application-password create rl-ci-admin-test"*) echo "fake app password" ;;
  *"touch /usr/src/wordpress"*) exit 1 ;;
  *sha256sum*) echo manifest-ok ;;
  *server-status*) echo "BusyWorkers: 1" ;;
  *9118/metrics*) printf "wordpress_info{version=\"7.2\"} 1\nwordpress_cron_overdue_events 0\nwordpress_php_memory_limit_bytes 134217728\nwordpress_php_memory_limit_changeable %s\n" "${MEMORY_CHANGEABLE:-0}" ;;
  *OTEL_PHP_AUTOLOAD_ENABLED=true*) echo "done[{\"context\":{\"trace_id\":\"abc\"}}]" ;;
  *wp_remote_get*) echo done ;;
  *) exit 0 ;;
esac'
  # shellcheck disable=SC2016
  stub_script curl '
url="${!#}"
case "$*" in
  *http_code*)
    case "${url}" in
      *healthz) echo 200 ;;
      *readyz)
        if [[ "$*" == *X-Forwarded-For* ]]; then
          echo "${FORWARDED_READYZ_STATUS:-403}"
        elif [[ -f "${INSTALLED_FLAG}" ]]; then
          echo "${READYZ_STATUS:-200}"
        else
          echo 503
        fi ;;
      *xmlrpc.php) echo 403 ;;
      *version.php) echo 403 ;;
      *install.php) echo "${INSTALLER_STATUS:-403}" ;;
      *users) echo 401 ;;
      *posts) echo 200 ;;
      *author=1) echo 404 ;;
      *server-status*) echo 403 ;;
    esac ;;
  *"-D -"*)
    case "${url}" in
      *security.txt) printf "HTTP/1.1 200 OK\r\nContent-Type: text/plain; charset=utf-8\r\n" ;;
      *) printf "HTTP/1.1 200 OK\r\nContent-Security-Policy-Report-Only: default-src\r\nX-Content-Type-Options: nosniff\r\n" ;;
    esac ;;
  *) echo "Contact: mailto:security@russetleaf.dev" ;;
esac'
  # ci/test_site.py, which reads the application password from standard input
  # shellcheck disable=SC2016
  stub_script python3 '
read -r password
echo "$*" >>"${DOCKER_LOG}"
if [[ "${password}" == "fake app password" && -z "${SITE_TEST_FAILS:-}" ]]; then
  echo "All tests passed"
else
  echo "FAIL: the upload is in the bucket rl-ci-media-test: no key found"
  exit 1
fi'
}

@test "--help shows the options and exit codes, and exits 0" {
  run "${SCRIPT}" --help
  [ "${status}" -eq 0 ]
  [[ "${output}" == *"Usage: compose-smoke-test.sh"* ]]
  [[ "${output}" == *"Exit codes:"* ]]
}

@test "an unknown option exits 64" {
  run "${SCRIPT}" --bogus
  [ "${status}" -eq 64 ]
  [[ "${output}" == *"invalid option: --bogus"* ]]
}

@test "every check passes against a working image, and the setup is stopped" {
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 0 ]
  [[ "${output}" == *"Every check passed."* ]]
  [[ "${output}" != *"FAIL"* ]]
  grep -q -- "up --wait --detach --build" "${DOCKER_LOG}"
  grep -q -- "run --rm install" "${DOCKER_LOG}"
  grep -q -- "--profile install down -v" "${DOCKER_LOG}"
  grep -q -- "ci/test_site.py --base-url http://localhost:8080 .*--app-password-file -" "${DOCKER_LOG}"
}

@test "a failing ci/test_site.py fails with exit code 65" {
  export SITE_TEST_FAILS="true"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: ci/test_site.py passes against Compose"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
}

@test "a TLS version other than TLSv1.3 fails with exit code 65" {
  export TLS_VERSION="TLSv1.2"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: wpdb reports Ssl_version TLSv1.3 (got: TLSv1.2)"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
}

@test "an editor refused the users routes fails with exit code 65" {
  export EDITOR_STATUSES="401 401 "
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: an editor reads /wp/v2/users/me and the author list (got: 401 401 )"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
}

@test "a web installer that answers fails with exit code 65" {
  export INSTALLER_STATUS="200"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: the web installer, /wp-admin/install.php, is refused (403)"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
}

@test "a readiness check that stays at 503 after the install fails with exit code 65" {
  export READYZ_STATUS="503"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" != *"FAIL: /readyz answers 503 before WordPress is installed"* ]]
  [[ "${output}" == *"FAIL: /readyz answers 200 once installed"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
}

@test "a readiness check that answers through a proxy fails with exit code 65" {
  export FORWARDED_READYZ_STATUS="200"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: /readyz is refused through a proxy that sets X-Forwarded-For, as the gateway does (403)"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
}

@test "a memory_limit WordPress can raise in Apache's workers fails with exit code 65" {
  export MEMORY_CHANGEABLE="1"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: WordPress cannot raise memory_limit in Apache's workers (php_admin_value)"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
}

@test "--keep leaves the setup running, and --no-build does not build" {
  run_isolated "${SCRIPT}" --no-color --keep --no-build
  [ "${status}" -eq 0 ]
  [[ "${output}" == *"left running"* ]]
  run grep -c -- "down -v" "${DOCKER_LOG}"
  [ "${output}" = "0" ]
  run grep -c -- "--build" "${DOCKER_LOG}"
  [ "${output}" = "0" ]
}
