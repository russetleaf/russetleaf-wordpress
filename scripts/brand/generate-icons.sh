#!/usr/bin/env bash
# shellcheck source-path=SCRIPTDIR
set -Eeuo pipefail

# generate-icons.sh
#
# Generates the site's icons and share image from the logo's SVG sources in brand/
# (Phase 1 step 5.10), into brand/web/, the folder the image build copies into the
# russetleaf theme (the theme refers to these files and never inlines the logo):
#   rl-logo.svg, rl-logo-mark.svg   the logo and the mark, copied unchanged
#   rl-icon.svg                     the SVG icon (the mark)
#   rl-icon-<size>.png              32, 180, 192, 270 and 512 pixels square
#   favicon.ico                     16, 32 and 48 pixels, for browsers without SVG icons
#   rl-share-1200x630.png           the Open Graph image (Meta's recommended size)
# The generated files are committed, so the image build only copies them. The logo and
# every file derived from it are reserved, not GPL (brand/README.md, ADR 1049); this
# script is GPL like the rest of the repo, which is why it lives outside brand/.
#
# Needs rsvg-convert (librsvg) and ImageMagick (magick, or convert for ImageMagick 6),
# both open source; their versions are printed, to be recorded in brand/README.md.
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
  readonly SCRIPT_NAME="${0##*/}"
  readonly PNG_SIZES=(32 180 192 270 512)
  readonly ICO_SIZES=(16 32 48)
  readonly SHARE_WIDTH=1200
  readonly SHARE_HEIGHT=630
  # The logo's width on the share image, leaving a margin on each side
  readonly SHARE_LOGO_WIDTH=840
  # The share image's background: the palette's light "base" color (brand/README.md)
  readonly SHARE_BACKGROUND="#FBF7F2"

  # Exit codes (any other non-zero code is that of a failed command)
  readonly ERR_USAGE=64    # Invalid option or missing argument
  readonly ERR_NO_INPUT=66 # A source SVG is missing
  readonly ERR_NO_TOOL=69  # rsvg-convert or ImageMagick is not installed

  # Global variables
  no_color="false"
  verbose="false"
  brand_dir="${SCRIPT_DIR}/../../brand"
  magick_cmd=""
}

########################################
# Parse script parameters
# Globals:
#   no_color, verbose, brand_dir (set)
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
      --brand-dir)
        if [[ $# -eq 0 || -z "$1" ]]; then
          die "${ERR_USAGE}" "--brand-dir needs a value (see ${SCRIPT_NAME} --help)"
        fi
        brand_dir="$1"
        shift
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
Usage: ${SCRIPT_NAME} [-h|--help] [--brand-dir DIR] [-n|--no-color] [-v|--verbose]

Generates the icons and the share image from brand/rl-logo.svg and
brand/rl-logo-mark.svg into brand/web/, replacing the files there.

Available options:
  -h|--help        Display help
  --brand-dir DIR  The brand folder (default: the repo's brand/)
  -n|--no-color    Turn off text colors (also off when NO_COLOR is set, or the
                   output is not a terminal)
  -v|--verbose     Trace every command

Exit codes:
  0    Success
  64   Invalid option or missing argument
  66   A source SVG is missing
  69   rsvg-convert or ImageMagick is not installed
  Any other non-zero code is that of the command that failed.
EOF
}

########################################
# Check the tools and the sources, and print the tools' versions
# Globals:
#   brand_dir (read), magick_cmd (set)
# Arguments:
#   None
# Outputs:
#   Writes the tools' versions to stdout
########################################
function check_inputs() {
  local source

  log_step "Checking the tools and the sources"
  if ! command -v rsvg-convert >/dev/null 2>&1; then
    die "${ERR_NO_TOOL}" "rsvg-convert is not installed (librsvg)"
  fi
  if command -v magick >/dev/null 2>&1; then
    magick_cmd="magick"
  elif command -v convert >/dev/null 2>&1; then
    magick_cmd="convert"
  else
    die "${ERR_NO_TOOL}" "ImageMagick is not installed (magick or convert)"
  fi
  for source in rl-logo.svg rl-logo-mark.svg; do
    if [[ ! -f "${brand_dir}/${source}" ]]; then
      die "${ERR_NO_INPUT}" "${brand_dir}/${source} is missing"
    fi
  done
  log_ok "rsvg-convert: $(rsvg-convert --version | head -n 1)"
  log_ok "ImageMagick: $("${magick_cmd}" -version | head -n 1)"
}

########################################
# Generate every file in brand/web/
# Globals:
#   brand_dir, magick_cmd, PNG_SIZES, ICO_SIZES, SHARE_* (read)
# Arguments:
#   None
########################################
function generate() {
  local web="${brand_dir}/web" work size ico_inputs=()

  log_step "Generating ${web}"
  work="$(mktemp -d)"
  mkdir -p "${web}"

  cp "${brand_dir}/rl-logo.svg" "${brand_dir}/rl-logo-mark.svg" "${web}/"
  cp "${brand_dir}/rl-logo-mark.svg" "${web}/rl-icon.svg"

  for size in "${PNG_SIZES[@]}"; do
    rsvg-convert --width "${size}" --height "${size}" --keep-aspect-ratio \
      --output "${web}/rl-icon-${size}.png" "${brand_dir}/rl-logo-mark.svg"
  done

  for size in "${ICO_SIZES[@]}"; do
    rsvg-convert --width "${size}" --height "${size}" --keep-aspect-ratio \
      --output "${work}/ico-${size}.png" "${brand_dir}/rl-logo-mark.svg"
    ico_inputs+=("${work}/ico-${size}.png")
  done
  "${magick_cmd}" "${ico_inputs[@]}" "${web}/favicon.ico"

  rsvg-convert --width "${SHARE_LOGO_WIDTH}" --keep-aspect-ratio \
    --output "${work}/share-logo.png" "${brand_dir}/rl-logo.svg"
  "${magick_cmd}" -size "${SHARE_WIDTH}x${SHARE_HEIGHT}" "xc:${SHARE_BACKGROUND}" \
    "${work}/share-logo.png" -gravity center -composite -strip \
    "${web}/rl-share-${SHARE_WIDTH}x${SHARE_HEIGHT}.png"
  rm -rf "${work}"

  log_ok "Generated $(find "${web}" -maxdepth 1 -type f | wc -l) files in ${web}"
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

  check_inputs
  generate
}

########################################
# Invoke main function
########################################
main "$@"
