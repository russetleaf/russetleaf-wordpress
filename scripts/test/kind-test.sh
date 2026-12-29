#!/usr/bin/env bash
# shellcheck source-path=SCRIPTDIR
set -Eeuo pipefail

# kind-test.sh
#
# The chart's integration tests in kind (Phase 1 step 5.4), run by ci-kind.yml and by
# hand. In the kind cluster rl-ci, with the image already loaded
# (kind load docker-image ghcr.io/russetleaf/russetleaf-wordpress:ci --name rl-ci), it:
#   - creates the namespaces wordpress-test and wordpress-deps-test (restricted Pod
#     Security), a test CA with MariaDB's server certificate, and every Secret the chart
#     and the stand-ins mount, with passwords generated for the run (never printed);
#   - starts the stand-ins (ci/manifests/deps.yaml): Moto for S3, with the bucket
#     rl-ci-media-test, and MariaDB with production's TLS settings;
#   - installs Valkey from production's chart and values (russetleaf-gitops), then the
#     chart with chart/ci/kind-values.yaml, whose Job installs WordPress;
#   - checks the object cache is connected, creates an application password for the
#     test administrator, and runs ci/test_site.py as the pod site-test;
#   - on a failure, writes every pod's logs, the events and the pods' descriptions to the
#     logs folder and prints the events;
#   - deletes both namespaces, unless --keep is given.
#
# It only ever talks to the kind cluster: every kubectl and helm call names the context
# kind-<cluster>, and the script stops unless that context's API server is on 127.0.0.1,
# where kind publishes it.
#
# Needs kubectl, helm and openssl, and a checkout of russetleaf-gitops (for Valkey's
# chart version and values).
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
  readonly MANIFESTS="${REPO_DIR}/ci/manifests"
  readonly NS_TEST="wordpress-test"
  readonly NS_DEPS="wordpress-deps-test"
  readonly BUCKET="rl-ci-media-test"
  readonly ADMIN_USER="rl-ci-admin-test"
  readonly DB_USER="wordpress_a"
  readonly DB_HOST="mariadb.${NS_DEPS}.svc.cluster.local"
  readonly SITE_TEST_TIMEOUT=300

  # Exit codes (any other non-zero code is that of a failed command)
  readonly ERR_CHECK=1        # One or more tests failed
  readonly ERR_USAGE=64       # Invalid option or missing argument
  readonly ERR_UNSUPPORTED=69 # A required tool is missing
  readonly ERR_CONFIG=78      # The cluster or the russetleaf-gitops checkout is not as expected

  # Global variables
  no_color="false"
  verbose="false"
  keep="false"
  cluster="rl-ci"
  gitops_dir="${REPO_DIR}/../russetleaf-gitops"
  image_tag="ci"
  logs_dir="${REPO_DIR}/kind-logs"
  work_dir=""
  failures=0
}

########################################
# Parse script parameters
# Globals:
#   no_color, verbose, keep, cluster, gitops_dir, image_tag, logs_dir (set)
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
      -c | --cluster | -g | --gitops-dir | --image-tag | --logs-dir)
        if [[ $# -eq 0 || -z "$1" ]]; then
          die "${ERR_USAGE}" "${param} needs a value (see ${SCRIPT_NAME} --help)"
        fi
        case "${param}" in
          -c | --cluster) cluster="$1" ;;
          -g | --gitops-dir) gitops_dir="$1" ;;
          --image-tag) image_tag="$1" ;;
          --logs-dir) logs_dir="$1" ;;
        esac
        shift
        ;;
      -k | --keep)
        keep="true"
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
Usage: ${SCRIPT_NAME} [-h|--help] [-c|--cluster <name>] [-g|--gitops-dir <dir>]
       [--image-tag <tag>] [--logs-dir <dir>] [-k|--keep] [-n|--no-color] [-v|--verbose]

Installs the stand-ins, Valkey and the chart into the kind cluster, and runs the site's
integration tests (ci/test_site.py) as the pod site-test.

Available options:
  -h|--help            Display help
  -c|--cluster <name>  The kind cluster (default: rl-ci; the context kind-<name>)
  -g|--gitops-dir <dir>
                       A checkout of russetleaf-gitops, for Valkey's chart and values
                       (default: ../russetleaf-gitops beside this repo)
  --image-tag <tag>    The tag of ghcr.io/russetleaf/russetleaf-wordpress loaded into
                       kind (default: ci)
  --logs-dir <dir>     Where a failed run writes the pods' logs and the events
                       (default: kind-logs in this repo)
  -k|--keep            Leave the namespaces in place afterwards
  -n|--no-color        Turn off text colors (also off when NO_COLOR is set, or the
                       output is not a terminal)
  -v|--verbose         Trace every command

Exit codes:
  0    Every test passed
  1    One or more tests failed
  64   Invalid option or missing argument
  69   kubectl, helm or openssl is missing
  78   The kind cluster's context or the russetleaf-gitops checkout is not as expected
  Any other non-zero code is that of the command that failed.
EOF
}

########################################
# Run kubectl against the kind cluster's context only
# Globals:
#   cluster (read)
# Arguments:
#   $@ (required): kubectl's arguments
########################################
function k() {
  kubectl --context "kind-${cluster}" "$@"
}

########################################
# Run helm against the kind cluster's context only
# Globals:
#   cluster (read)
# Arguments:
#   $@ (required): helm's arguments
########################################
function h() {
  helm --kube-context "kind-${cluster}" "$@"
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
# Check the tools, the kind context and the russetleaf-gitops checkout
# Globals:
#   cluster, gitops_dir (read)
# Arguments:
#   None
########################################
function check_prerequisites() {
  local tool server

  for tool in kubectl helm openssl; do
    if ! command -v "${tool}" >/dev/null 2>&1; then
      die "${ERR_UNSUPPORTED}" "${tool} is not installed (mise install)"
    fi
  done
  # Only the server address is read from the kubeconfig, never its credentials.
  server="$(kubectl config view -o "jsonpath={.clusters[?(@.name==\"kind-${cluster}\")].cluster.server}")"
  if [[ "${server}" != https://127.0.0.1:* ]]; then
    die "${ERR_CONFIG}" "the context kind-${cluster} is not a local kind cluster (API server '${server}'): create it with kind create cluster --config ci/kind.yaml"
  fi
  if [[ ! -f "${gitops_dir}/bootstrap/onprem/valkey.yaml" || ! -f "${gitops_dir}/platform/valkey/overlays/onprem/values.yaml" ]]; then
    die "${ERR_CONFIG}" "no russetleaf-gitops checkout at ${gitops_dir} (see --gitops-dir)"
  fi
}

########################################
# Make the run's test CA, MariaDB's server certificate and the generated credentials,
# in a private temporary folder deleted at the end
# Globals:
#   work_dir (set); DB_HOST, DB_USER (read)
# Arguments:
#   None
########################################
function make_credentials() {
  local name

  log_step "Making the test CA, MariaDB's certificate and the run's credentials"
  work_dir="$(mktemp -d)"
  chmod 700 "${work_dir}"
  mkdir -p "${work_dir}/salts" "${work_dir}/valkey"

  printf '[ca]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = critical, keyCertSign, cRLSign\n[server]\nbasicConstraints = critical, CA:FALSE\nkeyUsage = critical, digitalSignature\nextendedKeyUsage = serverAuth\nsubjectAltName = DNS:%s\n' \
    "${DB_HOST}" >"${work_dir}/ext.cnf"
  openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 \
    -subj "/CN=rl-ci test CA" -keyout "${work_dir}/ca.key" -out "${work_dir}/ca.crt" \
    -extensions ca -config <(printf '[req]\ndistinguished_name = dn\n[dn]\n' && cat "${work_dir}/ext.cnf") 2>/dev/null
  openssl req -new -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes \
    -subj "/CN=${DB_HOST}" -keyout "${work_dir}/server.key" -out "${work_dir}/server.csr" 2>/dev/null
  openssl x509 -req -in "${work_dir}/server.csr" -CA "${work_dir}/ca.crt" -CAkey "${work_dir}/ca.key" \
    -set_serial "0x$(openssl rand -hex 16)" -days 2 -sha256 \
    -extfile "${work_dir}/ext.cnf" -extensions server -out "${work_dir}/server.crt" 2>/dev/null

  printf '%s' "${DB_USER}" >"${work_dir}/db-username"
  openssl rand -hex 24 | tr -d '\n' >"${work_dir}/db-password"
  for name in AUTH_KEY SECURE_AUTH_KEY LOGGED_IN_KEY NONCE_KEY AUTH_SALT SECURE_AUTH_SALT LOGGED_IN_SALT NONCE_SALT; do
    openssl rand -hex 32 | tr -d '\n' >"${work_dir}/salts/${name}"
  done
  for name in default wordpress exporter admin; do
    openssl rand -hex 24 | tr -d '\n' >"${work_dir}/valkey/${name}"
  done
  # Moto accepts any key; these are not in AWS's key format, so no scanner takes them
  # for a real one.
  printf 'rl-ci-test-access-key' >"${work_dir}/media-access-key-id"
  printf 'rl-ci-test-secret-key' >"${work_dir}/media-secret-access-key"
}

########################################
# Create the namespaces, the Secrets and ConfigMaps, and start the stand-ins
# Globals:
#   work_dir, NS_TEST, NS_DEPS, MANIFESTS, REPO_DIR (read)
# Arguments:
#   None
########################################
function start_stand_ins() {
  log_step "Creating the namespaces and starting the stand-ins (Moto, MariaDB)"
  k apply -f "${MANIFESTS}/namespaces.yaml"

  k -n "${NS_DEPS}" create secret generic wordpress-db-active \
    --from-file=username="${work_dir}/db-username" --from-file=password="${work_dir}/db-password"
  k -n "${NS_DEPS}" create secret generic mariadb-certs --from-file=ca.crt="${work_dir}/ca.crt" \
    --from-file=server.crt="${work_dir}/server.crt" --from-file=server.key="${work_dir}/server.key"
  k -n "${NS_DEPS}" create configmap mariadb-tls \
    --from-file=russetleaf-tls.cnf="${REPO_DIR}/tests/compose/mariadb-tls.cnf"
  k apply -f "${MANIFESTS}/deps.yaml"

  k -n "${NS_TEST}" create secret generic wordpress-db-active \
    --from-file=username="${work_dir}/db-username" --from-file=password="${work_dir}/db-password"
  k -n "${NS_TEST}" create secret generic wordpress-salts --from-file="${work_dir}/salts"
  k -n "${NS_TEST}" create secret generic valkey-users --from-file="${work_dir}/valkey"
  k -n "${NS_TEST}" create secret generic wordpress-media-access-key \
    --from-file=access_key_id="${work_dir}/media-access-key-id" \
    --from-file=secret_access_key="${work_dir}/media-secret-access-key"
  k -n "${NS_TEST}" create configmap internal-ca-bundle --from-file=ca.crt="${work_dir}/ca.crt"

  k -n "${NS_DEPS}" rollout status deployment/moto --timeout=5m
  k -n "${NS_DEPS}" rollout status deployment/mariadb --timeout=5m
}

########################################
# Create the media bucket in Moto with ACLs disabled (BucketOwnerEnforced, as
# production's bucket), from inside Moto's pod
# Globals:
#   NS_DEPS, BUCKET (read)
# Arguments:
#   None
########################################
function create_bucket() {
  local code

  log_step "Creating the bucket ${BUCKET} in Moto"
  code="import urllib.request
r = urllib.request.Request('http://127.0.0.1:5000/${BUCKET}', method='PUT', data=b'',
    headers={'x-amz-object-ownership': 'BucketOwnerEnforced'})
print('bucket ${BUCKET}:', urllib.request.urlopen(r, timeout=10).status)"
  k -n "${NS_DEPS}" exec deployment/moto -- python -c "${code}"
}

########################################
# Install Valkey from production's chart version and values (russetleaf-gitops), with
# the ServiceMonitor off (kind has no Prometheus Operator CRDs)
# Globals:
#   gitops_dir, NS_TEST (read)
# Arguments:
#   None
########################################
function install_valkey() {
  local app="${gitops_dir}/bootstrap/onprem/valkey.yaml" repo version

  # The Application's first source is the chart: its repoURL and targetRevision come
  # before the values source's.
  repo="$(grep -m 1 -E '^\s*- repoURL:' "${app}" | sed -E 's/.*repoURL:\s*//')"
  version="$(grep -m 1 -E '^\s*targetRevision:' "${app}" | sed -E 's/.*targetRevision:\s*//')"
  if [[ ! "${repo}" =~ ^https:// || ! "${version}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    die "${ERR_CONFIG}" "cannot read Valkey's chart from ${app} (got '${repo}' '${version}')"
  fi
  log_step "Installing Valkey ${version} from ${repo}, with production's values"
  h install valkey valkey --repo "${repo}" --version "${version}" --namespace "${NS_TEST}" \
    --values "${gitops_dir}/platform/valkey/overlays/onprem/values.yaml" \
    --set metrics.serviceMonitor.enabled=false --wait --timeout 5m
}

########################################
# Install the chart with the kind values; its Job installs WordPress, and --wait holds
# until the Job has completed and the Deployment is ready (/readyz)
# Globals:
#   image_tag, NS_TEST, REPO_DIR (read)
# Arguments:
#   None
########################################
function install_chart() {
  log_step "Installing the chart (image tag ${image_tag})"
  h install wordpress "${REPO_DIR}/chart" --namespace "${NS_TEST}" \
    --values "${REPO_DIR}/chart/ci/kind-values.yaml" --set "image.tag=${image_tag}" \
    --wait --wait-for-jobs --timeout 10m
}

########################################
# Check the object cache, from inside the WordPress pod
# Globals:
#   NS_TEST (read)
# Arguments:
#   None
########################################
function check_cache() {
  local status

  log_step "Object cache"
  status="$(k -n "${NS_TEST}" exec deployment/wordpress -c wordpress -- wp redis status 2>&1 || true)"
  check "$([[ "${status}" == *"Status: Connected"* ]] && echo true || echo false)" \
    "Redis Object Cache is connected to Valkey"
}

########################################
# Run ci/test_site.py as the pod site-test, with an application password created for
# the test administrator (written only to the private folder and the Secret site-test)
# Globals:
#   work_dir, NS_TEST, ADMIN_USER, MANIFESTS, REPO_DIR, SITE_TEST_TIMEOUT (read)
# Arguments:
#   None
########################################
function run_site_test() {
  local phase="" waited=0

  log_step "The site's integration tests (pod site-test)"
  k -n "${NS_TEST}" exec deployment/wordpress -c wordpress -- \
    wp user application-password create "${ADMIN_USER}" site-test --porcelain >"${work_dir}/app-password"
  k -n "${NS_TEST}" create secret generic site-test --from-file=app-password="${work_dir}/app-password"
  k -n "${NS_TEST}" create configmap site-test --from-file=test_site.py="${REPO_DIR}/ci/test_site.py"
  k apply -f "${MANIFESTS}/site-test.yaml"

  while [[ "${waited}" -lt "${SITE_TEST_TIMEOUT}" ]]; do
    phase="$(k -n "${NS_TEST}" get pod site-test -o 'jsonpath={.status.phase}')"
    if [[ "${phase}" == "Succeeded" || "${phase}" == "Failed" ]]; then
      break
    fi
    sleep 5
    waited=$((waited + 5))
  done
  k -n "${NS_TEST}" logs site-test || true
  check "$([[ "${phase}" == "Succeeded" ]] && echo true || echo false)" \
    "the pod site-test passed (phase: ${phase:-none})"
}

########################################
# Write the pods' logs and descriptions and the events of both namespaces to the logs
# folder, and print the events
# Globals:
#   logs_dir, NS_TEST, NS_DEPS (read)
# Arguments:
#   None
# Outputs:
#   Writes the events to stdout
########################################
function collect_logs() {
  local ns pod

  log_step "Collecting the logs in ${logs_dir}"
  mkdir -p "${logs_dir}"
  for ns in "${NS_TEST}" "${NS_DEPS}"; do
    k -n "${ns}" get events --sort-by=.lastTimestamp >"${logs_dir}/${ns}-events.txt" 2>&1 || true
    cat "${logs_dir}/${ns}-events.txt"
    k -n "${ns}" get all -o wide >"${logs_dir}/${ns}-objects.txt" 2>&1 || true
    k -n "${ns}" describe pods >"${logs_dir}/${ns}-pods.txt" 2>&1 || true
    for pod in $(k -n "${ns}" get pods -o 'jsonpath={.items[*].metadata.name}' 2>/dev/null || true); do
      k -n "${ns}" logs "${pod}" --all-containers --prefix >"${logs_dir}/${ns}-${pod}.log" 2>&1 || true
    done
  done
}

########################################
# At exit: collect the logs after a failure, delete the namespaces unless --keep was
# given, and delete the private folder (the EXIT trap)
# Globals:
#   keep, work_dir, failures, NS_TEST, NS_DEPS (read)
# Arguments:
#   $1 (required): The script's exit code
########################################
function finish() {
  local code="$1"

  trap - ERR
  if [[ "${code}" -ne 0 || "${failures}" -gt 0 ]]; then
    collect_logs
  fi
  if [[ "${keep}" == "true" ]]; then
    log_warn "left in place: delete them with kubectl --context kind-${cluster} delete namespace ${NS_TEST} ${NS_DEPS}"
  else
    k delete namespace "${NS_TEST}" "${NS_DEPS}" --ignore-not-found --wait=false >/dev/null 2>&1 || true
  fi
  if [[ -n "${work_dir}" ]]; then
    rm -rf "${work_dir}"
  fi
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

  check_prerequisites
  trap 'finish "$?"' EXIT
  make_credentials
  start_stand_ins
  create_bucket
  install_valkey
  install_chart
  check_cache
  run_site_test

  if [[ "${failures}" -gt 0 ]]; then
    die "${ERR_CHECK}" "${failures} test(s) failed"
  fi
  log_ok "All tests passed"
}

########################################
# Invoke main function
########################################
main "$@"
