#!/usr/bin/env bats
# shellcheck source-path=SCRIPTDIR
#
# generate-icons.bats
#
# Tests for generate-icons.sh, with rsvg-convert and ImageMagick stubbed: the stubs log
# their arguments and create the output file they are given, so nothing is rendered and
# the real brand/ folder is never touched (each test uses a copy in its own folder).
#
# This program is licensed under the terms of the GNU General Public License v3.0.

# shellcheck source=SCRIPTDIR/../../lib/bats-helpers.bash
source "${BATS_TEST_DIRNAME}/../../lib/bats-helpers.bash"

SCRIPT="${BATS_TEST_DIRNAME}/../generate-icons.sh"

function setup() {
  make_isolated_bin
  local util
  for util in cp find mkdir mktemp rm wc; do
    ln -s "$(command -v "${util}")" "${BIN}/${util}"
  done
  export TOOL_LOG="${BATS_TEST_TMPDIR}/tools.log"
  BRAND="${BATS_TEST_TMPDIR}/brand"
  mkdir -p "${BRAND}"
  echo '<svg>logo</svg>' >"${BRAND}/rl-logo.svg"
  echo '<svg>mark</svg>' >"${BRAND}/rl-logo-mark.svg"
  # The single quotes are the stubs' own code, expanded when the stubs run.
  # shellcheck disable=SC2016
  stub_script rsvg-convert '
if [[ "$1" == "--version" ]]; then echo "rsvg-convert version 2.58.0"; exit 0; fi
echo "rsvg-convert $*" >>"${TOOL_LOG}"
while [[ $# -gt 0 ]]; do
  if [[ "$1" == "--output" ]]; then echo png >"$2"; fi
  shift
done'
  # shellcheck disable=SC2016
  stub_script magick '
if [[ "$1" == "-version" ]]; then echo "Version: ImageMagick 7.1.1"; exit 0; fi
echo "magick $*" >>"${TOOL_LOG}"
echo image >"${!#}"'
}

@test "--help shows the options and exit codes, and exits 0" {
  run "${SCRIPT}" --help
  [ "${status}" -eq 0 ]
  [[ "${output}" == *"Usage: generate-icons.sh"* ]]
  [[ "${output}" == *"Exit codes:"* ]]
}

@test "an unknown option exits 64" {
  run "${SCRIPT}" --bogus
  [ "${status}" -eq 64 ]
  [[ "${output}" == *"invalid option: --bogus"* ]]
}

@test "--brand-dir without a value exits 64" {
  run "${SCRIPT}" --brand-dir
  [ "${status}" -eq 64 ]
  [[ "${output}" == *"--brand-dir needs a value"* ]]
}

@test "it generates every icon, the favicon and the share image" {
  run_isolated "${SCRIPT}" --brand-dir "${BRAND}"
  [ "${status}" -eq 0 ]
  local file
  for file in rl-logo.svg rl-logo-mark.svg rl-icon.svg rl-icon-32.png rl-icon-180.png \
    rl-icon-192.png rl-icon-270.png rl-icon-512.png favicon.ico rl-share-1200x630.png; do
    [ -f "${BRAND}/web/${file}" ]
  done
  [[ "${output}" == *"Generated 10 files"* ]]
}

@test "the SVG files are exact copies of the sources" {
  run_isolated "${SCRIPT}" --brand-dir "${BRAND}"
  [ "${status}" -eq 0 ]
  [ "$(cat "${BRAND}/web/rl-logo.svg")" = '<svg>logo</svg>' ]
  [ "$(cat "${BRAND}/web/rl-icon.svg")" = '<svg>mark</svg>' ]
}

@test "the icons are rendered square from the mark, the share image from the logo" {
  run_isolated "${SCRIPT}" --brand-dir "${BRAND}"
  [ "${status}" -eq 0 ]
  grep -q -- "--width 512 --height 512 --keep-aspect-ratio --output ${BRAND}/web/rl-icon-512.png ${BRAND}/rl-logo-mark.svg" "${TOOL_LOG}"
  grep -q -- "--width 840 --keep-aspect-ratio --output .*share-logo.png ${BRAND}/rl-logo.svg" "${TOOL_LOG}"
  grep -q -- "magick -size 1200x630 xc:#FBF7F2 .*-gravity center -composite -strip ${BRAND}/web/rl-share-1200x630.png" "${TOOL_LOG}"
  grep -q -- "magick .*ico-16.png .*ico-32.png .*ico-48.png ${BRAND}/web/favicon.ico" "${TOOL_LOG}"
}

@test "it prints the tools' versions, to be recorded" {
  run_isolated "${SCRIPT}" --brand-dir "${BRAND}"
  [ "${status}" -eq 0 ]
  [[ "${output}" == *"rsvg-convert version 2.58.0"* ]]
  [[ "${output}" == *"ImageMagick 7.1.1"* ]]
}

@test "ImageMagick 6's convert is used when magick is missing" {
  rm "${BIN}/magick"
  # shellcheck disable=SC2016
  stub_script convert '
if [[ "$1" == "-version" ]]; then echo "Version: ImageMagick 6.9.12"; exit 0; fi
echo "convert $*" >>"${TOOL_LOG}"
echo image >"${!#}"'
  run_isolated "${SCRIPT}" --brand-dir "${BRAND}"
  [ "${status}" -eq 0 ]
  grep -q "^convert .*favicon.ico" "${TOOL_LOG}"
}

@test "a missing rsvg-convert exits 69 and writes nothing" {
  rm "${BIN}/rsvg-convert"
  run_isolated "${SCRIPT}" --brand-dir "${BRAND}"
  [ "${status}" -eq 69 ]
  [[ "${output}" == *"rsvg-convert is not installed"* ]]
  [ ! -d "${BRAND}/web" ]
}

@test "a missing ImageMagick exits 69" {
  rm "${BIN}/magick"
  run_isolated "${SCRIPT}" --brand-dir "${BRAND}"
  [ "${status}" -eq 69 ]
  [[ "${output}" == *"ImageMagick is not installed"* ]]
}

@test "a missing source SVG exits 66" {
  rm "${BRAND}/rl-logo-mark.svg"
  run_isolated "${SCRIPT}" --brand-dir "${BRAND}"
  [ "${status}" -eq 66 ]
  [[ "${output}" == *"rl-logo-mark.svg is missing"* ]]
}
