#!/usr/bin/env bash
# shellcheck source-path=SCRIPTDIR
set -Eeuo pipefail

# front-end-test.sh
#
# The front-end quality gates (Phase 1 step 5.11), against the Compose site that
# compose-smoke-test.sh --keep leaves running:
#   - recreates the wordpress service with tests/e2e/compose.e2e.yaml, so the addresses
#     WordPress writes into its pages are the services' names (http://wordpress:8080,
#     http://moto:5000), which the browser reaches from the Compose network;
#   - loads the fixed sample content (tests/e2e/seed/seed.php) through WP-CLI;
#   - installs tests/e2e/'s pinned packages (npm ci) and runs Playwright's visual and
#     accessibility tests, then Lighthouse CI's budgets, all in the pinned Playwright
#     image on the Compose network (the step's Approach 5), the environment the
#     baselines were made in (the step's decision 1).
# Reports go to tests/e2e/reports/.
#
# Needs Docker with Compose on the machine it runs on (a workstation or a CI runner);
# nothing is installed or changed outside Docker and tests/e2e/.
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
  readonly E2E_DIR="${REPO_DIR}/tests/e2e"
  readonly SCRIPT_NAME="${0##*/}"
  # The network compose.yaml's project (name: russetleaf-wordpress) creates, and the
  # site's address on it
  readonly COMPOSE_NETWORK="russetleaf-wordpress_default"
  readonly SITE_URL="http://wordpress:8080"
  # Moves with @playwright/test in one Renovate group (renovate.json). PENDING THE
  # OPERATOR: the step's Approach 8 has CI use step 6.1's mirror,
  # ghcr.io/russetleaf/playwright, which does not exist yet; whether CI pulls
  # mcr.microsoft.com at the same digest until then is a decision brief in the step's
  # spec. Switching changes only the registry name, so the baselines stay valid.
  readonly PLAYWRIGHT_IMAGE="mcr.microsoft.com/playwright:v1.66.1-noble@sha256:6e51ecafc37cbc4a35e851b5610767561f89e7f0de7d2e91032b74a24f854199"

  # Exit codes (any other non-zero code is that of a failed command)
  readonly ERR_CHECK=1  # One or more checks failed
  readonly ERR_USAGE=64 # Invalid option or missing argument

  # Global variables
  no_color="false"
  verbose="false"
  seed="true"
  lighthouse="true"
  update_snapshots="false"
  failures=0
}

########################################
# Parse script parameters
# Globals:
#   no_color, verbose, seed, lighthouse, update_snapshots (set)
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
      --no-lighthouse)
        lighthouse="false"
        ;;
      --no-seed)
        seed="false"
        ;;
      -u | --update-snapshots)
        update_snapshots="true"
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
Usage: ${SCRIPT_NAME} [-h|--help] [-u|--update-snapshots] [--no-seed] [--no-lighthouse]
       [-n|--no-color] [-v|--verbose]

Loads the fixed sample content into the running Compose site, then runs the visual and
accessibility tests and Lighthouse CI's budgets in the pinned Playwright image.
Start the site first with: scripts/test/compose-smoke-test.sh --keep

Available options:
  -h|--help               Display help
  -u|--update-snapshots   Write new baselines for the screenshots that differ
                          (README.md, "Updating the baselines")
  --no-seed               Use the site's content as it is
  --no-lighthouse         Skip Lighthouse CI
  -n|--no-color           Turn off text colors (also off when NO_COLOR is set, or the
                          output is not a terminal)
  -v|--verbose            Trace every command

Exit codes:
  0    Every check passed
  1    One or more checks failed
  64   Invalid option or missing argument
  Any other non-zero code is that of the command that failed.
EOF
}

########################################
# Run a command in the pinned Playwright image, in tests/e2e/, as the calling user
# Globals:
#   E2E_DIR, PLAYWRIGHT_IMAGE, COMPOSE_NETWORK, SITE_URL, SUDO_UID, SUDO_GID (read)
# Arguments:
#   $@ (required): The command and its arguments
# Outputs:
#   The command's output
########################################
function in_playwright() {
  # Under sudo, the files written to tests/e2e/ (node_modules, reports, baselines) still
  # belong to the user who ran sudo. --init and --ipc=host as Playwright's Docker page
  # advises for Chromium.
  docker run --rm --init --ipc=host --network "${COMPOSE_NETWORK}" \
    --user "${SUDO_UID:-$(id -u)}:${SUDO_GID:-$(id -g)}" -e HOME=/tmp -e CI \
    -e BASE_URL="${SITE_URL}" -v "${E2E_DIR}:/e2e" -w /e2e "${PLAYWRIGHT_IMAGE}" "$@"
}

########################################
# Run docker compose on compose.yaml with the front-end checks' override
# Globals:
#   REPO_DIR, E2E_DIR (read)
# Arguments:
#   $@ (required): The compose command and its arguments
########################################
function compose() {
  docker compose --project-directory "${REPO_DIR}" -f "${REPO_DIR}/compose.yaml" \
    -f "${E2E_DIR}/compose.e2e.yaml" "$@"
}

########################################
# Recreate the wordpress service with the services' names as its addresses
# Arguments:
#   None
########################################
function use_network_addresses() {
  log_step "Giving WordPress its addresses on the Compose network"
  compose up --wait --detach --no-build wordpress
}

########################################
# Load the fixed sample content into the Compose site
# Globals:
#   E2E_DIR (read)
# Arguments:
#   None
########################################
function seed_content() {
  log_step "Loading the sample content"
  compose exec -T wordpress wp eval-file - <"${E2E_DIR}/seed/seed.php"
}

########################################
# Install the pinned packages from package-lock.json
# Arguments:
#   None
########################################
function install_packages() {
  log_step "Installing the pinned packages (npm ci)"
  # No package's install script runs: Playwright's browsers are already in the image.
  in_playwright npm ci --ignore-scripts --no-audit --no-fund
}

########################################
# Run the visual and accessibility tests, recording a failure
# Globals:
#   update_snapshots (read), failures (set)
# Arguments:
#   None
########################################
function run_playwright() {
  local -a args=(npx playwright test)

  log_step "Visual and accessibility tests (Playwright)"
  if [[ "${update_snapshots}" == "true" ]]; then
    args+=(--update-snapshots)
  fi
  if in_playwright "${args[@]}"; then
    log_ok "pass: the visual and accessibility tests"
  else
    log_error "FAIL: the visual or accessibility tests (report: tests/e2e/reports/playwright/)"
    failures=$((failures + 1))
  fi
}

########################################
# Run Lighthouse CI's budgets, recording a failure
# Globals:
#   failures (set)
# Arguments:
#   None
########################################
function run_lighthouse() {
  log_step "Budgets (Lighthouse CI)"
  if in_playwright npx lhci autorun --config=./lighthouserc.cjs; then
    log_ok "pass: Lighthouse CI's budgets"
  else
    log_error "FAIL: Lighthouse CI's budgets (reports: tests/e2e/reports/lighthouse/)"
    failures=$((failures + 1))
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

  rm -f "${E2E_DIR}/reports/axe-summary.md"
  use_network_addresses
  if [[ "${seed}" == "true" ]]; then
    seed_content
  fi
  install_packages
  run_playwright
  if [[ "${lighthouse}" == "true" ]]; then
    run_lighthouse
  fi

  if [[ "${failures}" -gt 0 ]]; then
    die "${ERR_CHECK}" "${failures} check(s) failed"
  fi
  log_ok "Every check passed."
}

########################################
# Invoke main function
########################################
main "$@"
