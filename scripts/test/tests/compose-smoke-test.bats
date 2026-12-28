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
  # The single quotes are the stub's own code, expanded when the stub runs.
  # shellcheck disable=SC2016
  stub_script docker '
echo "$*" >>"${DOCKER_LOG}"
case "$*" in
  *wrong-ca*) echo "Error: Error establishing a database connection."; exit 1 ;;
  *"SHOW SESSION STATUS"*) echo "${TLS_VERSION:-TLSv1.3}" ;;
  *S3_Uploads\\\\Plugin*) echo "s3-uploads,metrics,harden-users,security-headers,xmlrpc-off,smtp-ses" ;;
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
  *"touch /usr/src/wordpress"*) exit 1 ;;
  *sha256sum*) echo manifest-ok ;;
  *server-status*) echo "BusyWorkers: 1" ;;
  *9118/metrics*) printf "wordpress_info{version=\"7.2\"} 1\nwordpress_cron_overdue_events 0\n" ;;
  *rl-remoteip*) : ;;
  *"logs --no-log-prefix wordpress"*)
    if [[ -n "${NO_ACCESS_LOG:-}" ]]; then
      echo "AH00558: apache2: Could not reliably determine the server fully qualified domain name"
      exit 0
    fi
    printf "%s - - [28/Dec/2026:12:00:00 +0000] \"GET /healthz?rl-remoteip=untrusted HTTP/1.1\" 200 3 \"-\" \"curl\"\n" "${UNTRUSTED_LOGGED:-172.18.0.1}"
    printf "%s - - [28/Dec/2026:12:00:01 +0000] \"GET /healthz?rl-remoteip=trusted HTTP/1.1\" 200 3 \"-\" \"-\"\n" "${TRUSTED_LOGGED:-198.51.100.7}"
    printf "%s - - [28/Dec/2026:12:00:02 +0000] \"GET /healthz?rl-remoteip=private HTTP/1.1\" 200 3 \"-\" \"-\"\n" "${PRIVATE_LOGGED:-127.0.0.1}" ;;
  *wp_cache_set*) printf "1{\n    \"name\": \"GET\",\n    \"attributes\": {\n        \"db.system.name\": \"%s\"\n    }\n}\n" "${CACHE_SYSTEM:-redis}" ;;
  *OTEL_PHP_AUTOLOAD_ENABLED=true*) printf "done[{\n    \"name\": \"%s\",\n    \"context\": {\n        \"trace_id\": \"abc\"\n    }\n}]\n" "${DB_SPAN:-wpdb.query}" ;;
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

@test "CF-Connecting-IP taken from an untrusted address fails with exit code 65" {
  export UNTRUSTED_LOGGED="198.51.100.7"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: CF-Connecting-IP from an untrusted address is ignored (logged: 198.51.100.7)"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
  grep -q -- "logs --no-log-prefix wordpress" "${DOCKER_LOG}"
}

@test "CF-Connecting-IP not taken from a trusted proxy fails with exit code 65" {
  export TRUSTED_LOGGED="127.0.0.1"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: CF-Connecting-IP from a trusted proxy is logged as the visitor's address (logged: 127.0.0.1)"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
}

@test "a private address taken from CF-Connecting-IP fails with exit code 65" {
  export PRIVATE_LOGGED="10.9.9.9"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: a private address in CF-Connecting-IP is not taken as the visitor's (logged: 10.9.9.9)"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
}

@test "no access log line for the requests fails each address check with exit code 65" {
  export NO_ACCESS_LOG="true"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: CF-Connecting-IP from an untrusted address is ignored (logged: no line)"* ]]
  [[ "${output}" == *"FAIL: CF-Connecting-IP from a trusted proxy is logged as the visitor's address (logged: no line)"* ]]
  [[ "${output}" == *"FAIL: a private address in CF-Connecting-IP is not taken as the visitor's (logged: no line)"* ]]
  [[ "${output}" == *"3 check(s) failed"* ]]
}

@test "no Redis span with tracing on fails with exit code 65" {
  export CACHE_SYSTEM="none"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: the object cache's Redis commands are traced through Predis"* ]]
  [[ "${output}" == *"1 check(s) failed"* ]]
}

@test "no database span with tracing on fails with exit code 65" {
  export DB_SPAN="WP.main"
  run_isolated "${SCRIPT}" --no-color
  [ "${status}" -eq 65 ]
  [[ "${output}" == *"FAIL: WordPress's database queries are traced (wpdb.query spans, through the prepended autoloader)"* ]]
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
