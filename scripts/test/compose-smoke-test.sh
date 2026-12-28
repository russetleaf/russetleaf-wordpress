#!/usr/bin/env bash
# shellcheck source-path=SCRIPTDIR
set -Eeuo pipefail

# compose-smoke-test.sh
#
# The image's smoke test (Phase 1 step 5.1): builds the image, starts compose.yaml
# (WordPress read-only, MariaDB with TLS 1.3 required, Valkey with step 4.5's ACL users,
# Moto as S3 with ACLs disabled), installs WordPress, and checks that:
#   - WordPress connects to MariaDB over TLSv1.3, and refuses a server whose certificate
#     another CA signed;
#   - the object cache is connected, and S3-Uploads and the project's plugins are loaded;
#   - a signed-in editor reaches the users routes the block editor reads;
#   - the Site Editor lock (step 5.10): with WP_ENVIRONMENT_TYPE=production, an
#     administrator's REST writes to templates, template parts, navigation, font families
#     and global styles answer 403 and a read of global styles 200; in compose.yaml's
#     local, the same writes succeed, so the 403s come from the lock;
#   - an upload lands in Moto's bucket with its thumbnails, and deleting it removes them;
#   - the code cannot be written to, and the file manifest matches the plugins;
#   - security.txt, the security headers, the blocked XML-RPC, include-only files, web
#     installer, users and author endpoints, the health and readiness checks (503 before
#     the install, 200 after, 403 through a proxy that sets X-Forwarded-For, as the
#     gateway does), mod_status (local only) and the metrics listener;
#   - Apache's workers run with PHP's memory_limit at 128M, which WordPress cannot raise
#     (php_admin_value; step 5.2's memory budget relies on it);
#   - OpenTelemetry is off by default and records spans once turned on.
# Then it stops the setup and deletes its volumes, unless --keep is given.
#
# Needs Docker with Compose, and curl, on the machine it runs on (a workstation or a CI
# runner); nothing else is installed or changed outside Docker.
#
# This program is licensed under the terms of the GNU General Public License v3.0.

########################################
# Initialize constants, exit codes and global variables
# Arguments:
#   None
########################################
function init_script() {
  # Constants
  SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
  readonly SCRIPT_DIR
  REPO_DIR="$(cd "${SCRIPT_DIR}/../.." && pwd)"
  readonly REPO_DIR
  readonly SCRIPT_NAME="${0##*/}"
  readonly SITE="http://127.0.0.1:8080"
  readonly BUCKET="rl-ci-media-test"

  # Exit codes (any other non-zero code is that of a failed command)
  readonly ERR_USAGE=64 # Invalid option or missing argument
  readonly ERR_CHECK=65 # One or more checks failed

  # Global variables
  no_color="false"
  verbose="false"
  keep="false"
  build="true"
  failures=0
}

########################################
# Parse script parameters
# Globals:
#   no_color, verbose, keep, build (set)
# Arguments:
#   $@ (optional): Options passed to the script
########################################
function parse_params() {
  local param

  while [[ $# -gt 0 ]]; do
    param="$1"
    shift
    case "${param}" in
      -h | --help)
        usage
        exit 0
        ;;
      -k | --keep)
        keep="true"
        ;;
      --no-build)
        build="false"
        ;;
      -n | --no-color)
        no_color="true"
        ;;
      -v | --verbose)
        verbose="true"
        ;;
      *)
        die "${ERR_USAGE}" "invalid option: ${param} (see ${SCRIPT_NAME} --help)"
        ;;
    esac
  done
}

########################################
# Usage
# Arguments:
#   None
# Outputs:
#   Writes usage instructions to stdout
########################################
function usage() {
  cat <<EOF
Usage: ${SCRIPT_NAME} [-h|--help] [-k|--keep] [--no-build] [-n|--no-color] [-v|--verbose]

Builds the WordPress image, starts compose.yaml read-only with MariaDB (TLS 1.3),
Valkey (ACL users) and Moto (S3), installs WordPress, and checks the image.

Available options:
  -h|--help       Display help
  -k|--keep       Leave the setup running afterwards (stop it with
                  docker compose --profile install down -v)
  --no-build      Use the image russetleaf-wordpress:local as it is
  -n|--no-color   Turn off text colors (also off when NO_COLOR is set, or the
                  output is not a terminal)
  -v|--verbose    Trace every command

Exit codes:
  0    Every check passed
  64   Invalid option or missing argument
  65   One or more checks failed
  Any other non-zero code is that of the command that failed.
EOF
}

########################################
# Run docker compose on the repository's compose.yaml
# Globals:
#   REPO_DIR (read)
# Arguments:
#   $@ (required): The compose command and its arguments
########################################
function compose() {
  docker compose --project-directory "${REPO_DIR}" -f "${REPO_DIR}/compose.yaml" "$@"
}

########################################
# Run a command in the WordPress container
# Arguments:
#   $@ (required): The command and its arguments
# Outputs:
#   The command's output
########################################
function in_wordpress() {
  compose exec -T wordpress "$@"
}

########################################
# Record a check's result
# Globals:
#   failures (set)
# Arguments:
#   $1 (required): "true" if the check passed
#   $2 (required): What was checked
# Outputs:
#   Writes the result to stdout, or to stderr for a failure
########################################
function check() {
  local passed="$1" what="$2"

  if [[ "${passed}" == "true" ]]; then
    log_ok "pass: ${what}"
  else
    log_error "FAIL: ${what}"
    failures=$((failures + 1))
  fi
}

########################################
# Whether a text contains a string, as "true" or "false"
# Arguments:
#   $1 (required): The text
#   $2 (required): The string
# Outputs:
#   Writes "true" or "false" to stdout
########################################
function contains() {
  if [[ "$1" == *"$2"* ]]; then
    echo "true"
  else
    echo "false"
  fi
}

########################################
# The HTTP status code of a request to the site, from the machine running the test
# Globals:
#   SITE (read)
# Arguments:
#   $1 (required): The path
# Outputs:
#   Writes the status code to stdout
########################################
function status_of() {
  curl -s -o /dev/null -w '%{http_code}' "${SITE}$1" || true
}

########################################
# Stop the setup and delete its volumes, unless --keep was given (the EXIT trap)
# Globals:
#   keep (read)
# Arguments:
#   None
########################################
function stop_setup() {
  trap - ERR
  if [[ "${keep}" == "true" ]]; then
    log_warn "left running: stop it with docker compose --profile install down -v"
    return
  fi
  compose --profile install down -v >/dev/null 2>&1 || true
}

########################################
# Start the setup and install WordPress
# Globals:
#   build (read)
# Arguments:
#   None
########################################
function start_setup() {
  local -a up_args=(up --wait --detach)

  log_step "Starting the Compose setup"
  if [[ "${build}" == "true" ]]; then
    up_args+=(--build)
  fi
  compose "${up_args[@]}"
  check "$([[ "$(status_of /readyz)" == "503" ]] && echo true || echo false)" \
    "/readyz answers 503 before WordPress is installed"
  log_step "Installing WordPress"
  compose run --rm install
}

########################################
# Check the database connection: TLSv1.3, and a wrong CA refused
# Arguments:
#   None
########################################
function check_database() {
  local version output

  log_step "Database"
  # PHP code, expanded by PHP inside the container, not by bash
  # shellcheck disable=SC2016
  version="$(in_wordpress wp eval 'global $wpdb; echo $wpdb->get_row("SHOW SESSION STATUS LIKE '"'"'Ssl_version'"'"'")->Value;' 2>&1 || true)"
  check "$([[ "${version}" == "TLSv1.3" ]] && echo true || echo false)" "wpdb reports Ssl_version TLSv1.3 (got: ${version})"

  output="$(compose exec -T -e WORDPRESS_DB_SSL_CA=/etc/russetleaf/test-certs/wrong-ca/ca.crt \
    wordpress wp eval 'echo "connected";' 2>&1 || true)"
  check "$([[ "${output}" != *connected* && "${output}" == *"Error establishing a database connection"* ]] && echo true || echo false)" \
    "a server certificate signed by another CA is refused"
}

########################################
# Check the plugins and the object cache
# Arguments:
#   None
########################################
function check_plugins() {
  local loaded status

  log_step "Plugins and object cache"
  loaded="$(in_wordpress wp eval 'echo implode(",", array(class_exists("S3_Uploads\\Plugin") ? "s3-uploads" : "", function_exists("RussetLeaf\\Metrics\\output") ? "metrics" : "", function_exists("RussetLeaf\\HardenUsers\\register") ? "harden-users" : "", function_exists("RussetLeaf\\SecurityHeaders\\register") ? "security-headers" : "", function_exists("RussetLeaf\\XmlrpcOff\\register") ? "xmlrpc-off" : "", function_exists("RussetLeaf\\SmtpSes\\register") ? "smtp-ses" : "", function_exists("RussetLeaf\\PrivacyExports\\register") ? "privacy-exports" : "", function_exists("RussetLeaf\\SiteMeta\\register") ? "site-meta" : "", function_exists("RussetLeaf\\LockSiteEditor\\register") ? "lock-site-editor" : ""));' 2>&1 || true)"
  check "$(contains "${loaded}" "s3-uploads,metrics,harden-users,security-headers,xmlrpc-off,smtp-ses,privacy-exports,site-meta,lock-site-editor")" \
    "S3-Uploads and the project's must-use plugins are loaded (got: ${loaded})"

  status="$(in_wordpress wp redis status 2>&1 || true)"
  check "$(contains "${status}" "Status: Connected")" "Redis Object Cache is connected to Valkey"

  status="$(in_wordpress wp option get stylesheet 2>&1 || true)"
  check "$([[ "${status}" == "russetleaf" ]] && echo true || echo false)" \
    "the russetleaf theme is active, from WP_DEFAULT_THEME (got: ${status})"
}

########################################
# Check that a signed-in editor reaches the users routes the block editor reads
# (/wp/v2/users/me and the author list), through the REST server's dispatch, which
# runs harden-users' rest_pre_dispatch filter
# Arguments:
#   None
########################################
function check_editor_rest() {
  local editor statuses

  log_step "The block editor's users routes, for an editor"
  editor="$(in_wordpress wp user get rl-smoke-editor --field=ID 2>/dev/null ||
    in_wordpress wp user create rl-smoke-editor rl-smoke-editor@example.com --role=editor --porcelain 2>&1 | tail -n 1 || true)"
  # PHP code, expanded by PHP inside the container, not by bash
  # shellcheck disable=SC2016
  statuses="$(in_wordpress wp eval --user="${editor}" 'foreach (array("/wp/v2/users/me", "/wp/v2/users") as $route) { $request = new WP_REST_Request("GET", $route); if ("/wp/v2/users" === $route) { $request->set_param("who", "authors"); } echo rest_do_request($request)->get_status(), " "; }' 2>&1 || true)"
  check "$([[ "${statuses}" == "200 200 " ]] && echo true || echo false)" \
    "an editor reads /wp/v2/users/me and the author list (got: ${statuses})"
}

########################################
# Check the Site Editor lock (lock-site-editor, step 5.10) end to end, through the REST
# server's dispatch as the administrator rl-ci-admin-test: with
# WP_ENVIRONMENT_TYPE=production, the writes to templates, template parts, navigation,
# font families and global styles answer 403 and the read of global styles 200; then, in
# compose.yaml's local, the same writes answer 201 (200 for the global styles update), so
# the 403s come from the lock and not from a malformed request. Production runs first,
# so it finds nothing the local writes created.
# Arguments:
#   None
########################################
function check_site_editor_lock() {
  local code statuses

  log_step "The Site Editor lock, for an administrator"
  # PHP code, expanded by PHP inside the container, not by bash
  # shellcheck disable=SC2016
  code='$id = WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
$requests = array(
  array("POST", "/wp/v2/templates", array("slug" => "rl-lock-test", "title" => "rl-lock-test", "content" => "")),
  array("POST", "/wp/v2/template-parts", array("slug" => "rl-lock-test", "title" => "rl-lock-test", "content" => "", "area" => "uncategorized")),
  array("POST", "/wp/v2/navigation", array("title" => "rl-lock-test", "status" => "publish", "content" => "")),
  array("POST", "/wp/v2/font-families", array("font_family_settings" => wp_json_encode(array("name" => "RL Lock Test", "slug" => "rl-lock-test", "fontFamily" => "RL Lock Test")))),
  array("POST", "/wp/v2/global-styles/" . $id, array("styles" => array())),
  array("GET", "/wp/v2/global-styles/" . $id, array()),
);
foreach ($requests as $r) { $request = new WP_REST_Request($r[0], $r[1]); foreach ($r[2] as $key => $value) { $request->set_param($key, $value); } echo rest_do_request($request)->get_status(), " "; }'

  statuses="$(compose exec -T -e WP_ENVIRONMENT_TYPE=production \
    wordpress wp eval --user=rl-ci-admin-test "${code}" 2>&1 || true)"
  check "$([[ "${statuses}" == "403 403 403 403 403 200 " ]] && echo true || echo false)" \
    "in production, the writes to templates, template parts, navigation, font families and global styles answer 403, the read 200 (got: ${statuses})"

  statuses="$(in_wordpress wp eval --user=rl-ci-admin-test "${code}" 2>&1 || true)"
  check "$([[ "${statuses}" == "201 201 201 201 200 200 " ]] && echo true || echo false)" \
    "in local, the same writes succeed (got: ${statuses})"
}

########################################
# Check an upload: the file and its thumbnails in Moto's bucket, all removed on delete
# Globals:
#   BUCKET (read)
# Arguments:
#   None
########################################
function check_media() {
  local id keys count list_code

  log_step "Media in S3"
  # PHP code, expanded by PHP inside the container, not by bash (only the bucket by bash)
  # shellcheck disable=SC2016
  list_code='$r = S3_Uploads\Plugin::get_instance()->s3()->listObjectsV2(["Bucket" => "'"${BUCKET}"'"]); foreach (($r["Contents"] ?? []) as $o) { echo $o["Key"], "\n"; }'
  in_wordpress wp eval 'imagepng(imagecreatetruecolor(1200, 900), "/tmp/rl-smoke-test.png");'
  id="$(in_wordpress wp media import /tmp/rl-smoke-test.png --porcelain 2>&1 | tail -n 1 || true)"
  check "$([[ "${id}" =~ ^[0-9]+$ ]] && echo true || echo false)" "wp media import creates an attachment (got: ${id})"

  keys="$(in_wordpress wp eval "${list_code}" 2>&1 || true)"
  count="$(grep -c 'rl-smoke-test' <<<"${keys}" || true)"
  check "$([[ "${count}" -ge 3 ]] && echo true || echo false)" \
    "the upload and its thumbnails are in the bucket ${BUCKET} (${count} objects)"

  if [[ "${id}" =~ ^[0-9]+$ ]]; then
    in_wordpress wp post delete "${id}" --force >/dev/null 2>&1 || true
  fi
  keys="$(in_wordpress wp eval "${list_code}" 2>&1 || true)"
  count="$(grep -c 'rl-smoke-test' <<<"${keys}" || true)"
  check "$([[ "${count}" -eq 0 ]] && echo true || echo false)" "deleting the attachment removes its objects (${count} left)"
}

########################################
# Check the read-only code tree and the file manifest
# Arguments:
#   None
########################################
function check_files() {
  local manifest

  log_step "Read-only code and the file manifest"
  if in_wordpress touch /usr/src/wordpress/rl-write-test >/dev/null 2>&1; then
    check "false" "writing to the code tree fails"
  else
    check "true" "writing to the code tree fails"
  fi
  manifest="$(in_wordpress sh -c 'cd /usr/src/wordpress && sha256sum -c --quiet /opt/russetleaf/manifest/plugins.sha256 && echo manifest-ok' 2>&1 || true)"
  check "$(contains "${manifest}" "manifest-ok")" "the file manifest matches the plugins and drop-ins"
}

########################################
# Check what the site serves, from the machine running the test
# Arguments:
#   None
########################################
function check_http() {
  local headers body status

  log_step "HTTP"
  check "$([[ "$(status_of /healthz)" == "200" ]] && echo true || echo false)" "/healthz answers 200"
  check "$([[ "$(status_of /readyz)" == "200" ]] && echo true || echo false)" "/readyz answers 200 once installed"
  status="$(curl -s -o /dev/null -w '%{http_code}' -H 'X-Forwarded-For: 203.0.113.10' "${SITE}/readyz" || true)"
  check "$([[ "${status}" == "403" ]] && echo true || echo false)" \
    "/readyz is refused through a proxy that sets X-Forwarded-For, as the gateway does (403)"

  headers="$(curl -s -D - -o /dev/null "${SITE}/.well-known/security.txt" || true)"
  body="$(curl -s "${SITE}/.well-known/security.txt" || true)"
  check "$(contains "${headers,,}" "content-type: text/plain; charset=utf-8")" "security.txt is text/plain in UTF-8"
  check "$(contains "${body}" "Contact: mailto:security@russetleaf.dev")" "security.txt names the security contact"

  headers="$(curl -s -D - -o /dev/null "${SITE}/" || true)"
  check "$(contains "${headers,,}" "content-security-policy-report-only:")" "the home page sends the report-only Content-Security-Policy"
  check "$(contains "${headers,,}" "x-content-type-options: nosniff")" "the home page sends X-Content-Type-Options"
  body="$(curl -s "${SITE}/" || true)"
  # The theme's URLs are built from WP_HOME (localhost), so only their paths are matched.
  check "$(contains "${body}" '/wp-content/themes/russetleaf/assets/brand/rl-share-1200x630.png">')" \
    "the home page has the Open Graph image from the theme (site-meta)"
  check "$(contains "${body}" '/wp-content/themes/russetleaf/assets/brand/rl-icon.svg" type="image/svg+xml">')" \
    "the home page links the SVG icon from the theme (site-meta)"

  check "$([[ "$(status_of /xmlrpc.php)" == "403" ]] && echo true || echo false)" "xmlrpc.php is refused (403)"
  check "$([[ "$(status_of /wp-includes/version.php)" == "403" ]] && echo true || echo false)" \
    "an include-only file, /wp-includes/version.php, is refused (403)"
  check "$([[ "$(status_of /wp-admin/install.php)" == "403" ]] && echo true || echo false)" \
    "the web installer, /wp-admin/install.php, is refused (403)"
  # The Compose site keeps WordPress's default plain permalinks, so the REST API is
  # reached through ?rest_route= rather than /wp-json/.
  check "$([[ "$(status_of '/?rest_route=/wp/v2/users')" == "401" ]] && echo true || echo false)" "the REST users route is refused to visitors (401)"
  check "$([[ "$(status_of '/?rest_route=/wp/v2/posts')" == "200" ]] && echo true || echo false)" "the REST posts route answers visitors (200)"
  check "$([[ "$(status_of '/?author=1')" == "404" ]] && echo true || echo false)" "?author=1 answers 404"
  check "$([[ "$(status_of '/server-status?auto')" == "403" ]] && echo true || echo false)" "mod_status is refused from outside the container (403)"
}

########################################
# Check mod_status and the metrics listener from inside the container
# Arguments:
#   None
########################################
function check_local_endpoints() {
  local status metrics

  log_step "mod_status and metrics, inside the container"
  status="$(in_wordpress php -r 'echo @file_get_contents("http://127.0.0.1:8080/server-status?auto");' 2>&1 || true)"
  check "$(contains "${status}" "BusyWorkers")" "mod_status answers on localhost"

  metrics="$(in_wordpress php -r 'echo @file_get_contents("http://127.0.0.1:9118/metrics");' 2>&1 || true)"
  check "$(contains "${metrics}" "wordpress_info{")" "the metrics listener serves wordpress_info"
  check "$(contains "${metrics}" "wordpress_cron_overdue_events ")" "the metrics listener serves wordpress_cron_overdue_events"
  # Read from the Apache worker that answers, so php_admin_value applies, as it does for
  # the site's requests (the command line's php does not read Apache's settings).
  check "$(contains "${metrics}" "wordpress_php_memory_limit_bytes 134217728")" \
    "Apache's workers run with PHP's memory_limit at 128M"
  check "$(contains "${metrics}" "wordpress_php_memory_limit_changeable 0")" \
    "WordPress cannot raise memory_limit in Apache's workers (php_admin_value)"
}

########################################
# Check OpenTelemetry: off by default, and spans recorded once turned on (written to
# standard output by the SDK's console exporter, so no collector is needed)
# Arguments:
#   None
########################################
function check_tracing() {
  local code='wp_remote_get("http://127.0.0.1:8080/healthz"); echo "done";' output

  log_step "OpenTelemetry"
  output="$(in_wordpress wp eval "${code}" 2>&1 || true)"
  check "$([[ "${output}" == "done" ]] && echo true || echo false)" "tracing is off by default (no spans written)"

  output="$(compose exec -T -e OTEL_PHP_AUTOLOAD_ENABLED=true -e OTEL_TRACES_EXPORTER=console \
    -e OTEL_METRICS_EXPORTER=none -e OTEL_LOGS_EXPORTER=none -e OTEL_SERVICE_NAME=wordpress \
    wordpress wp eval "${code}" 2>&1 || true)"
  check "$(contains "${output}" '"trace_id"')" "with OTEL_PHP_AUTOLOAD_ENABLED=true, spans are recorded"
}

########################################
# Main function
# Arguments:
#   $@ (optional): Options passed to the script
########################################
function main() {
  init_script
  # shellcheck source=../lib/common.sh
  source "${SCRIPT_DIR}/../lib/common.sh"
  install_traps
  parse_params "$@"
  init_colors "${no_color}"
  if [[ "${verbose}" == "true" ]]; then
    enable_trace
  fi

  trap stop_setup EXIT
  start_setup
  check_database
  check_plugins
  check_editor_rest
  check_site_editor_lock
  check_media
  check_files
  check_http
  check_local_endpoints
  check_tracing

  if [[ "${failures}" -gt 0 ]]; then
    die "${ERR_CHECK}" "${failures} check(s) failed"
  fi
  log_ok "Every check passed."
}

########################################
# Invoke main function
########################################
main "$@"
