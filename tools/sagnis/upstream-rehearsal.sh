#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TAG=""
TARGETS="main,alpha,beta,stable"
OUTPUT_DIR=""

usage() {
	cat >&2 <<'EOF'
Usage:
  upstream-rehearsal.sh --tag <stable-wordpress-tag> [--targets main,alpha,beta,stable]
                        [--output-dir <directory>]

The rehearsal runs candidate generation, matrix planning, and validation only.
It never creates branches, pull requests, releases, tags, or published artifacts.
EOF
	exit 1
}

while [[ $# -gt 0 ]]; do
	case "$1" in
	--tag)
		[[ $# -ge 2 ]] || usage
		TAG="$2"
		shift 2
		;;
	--targets)
		[[ $# -ge 2 ]] || usage
		TARGETS="$2"
		shift 2
		;;
	--output-dir)
		[[ $# -ge 2 ]] || usage
		OUTPUT_DIR="$2"
		shift 2
		;;
	-h|--help)
		usage
		;;
	*)
		usage
		;;
	esac
done

[[ "${TAG}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || usage

if [[ -z "${OUTPUT_DIR}" ]]; then
	WORK_DIR="$(mktemp -d "${TMPDIR:-/tmp}/sagnis-upstream-rehearsal.XXXXXX")"
	OUTPUT_DIR="${WORK_DIR}/candidate"
	trap 'rm -rf "${WORK_DIR}"' EXIT
else
	[[ ! -e "${OUTPUT_DIR}" ]] || {
		echo "Rehearsal output already exists; refusing to overwrite: ${OUTPUT_DIR}" >&2
		exit 1
	}
	mkdir -p "$(dirname "${OUTPUT_DIR}")"
fi

MATRIX_JSON="$(bash "${ROOT_DIR}/tools/sagnis/upstream-matrix.sh" report --tag "${TAG}" --targets "${TARGETS}")"
bash "${ROOT_DIR}/tools/sagnis/upstream-intake.sh" prepare-branch \
	--tag "${TAG}" --branch rehearsal --output-dir "${OUTPUT_DIR}" >/dev/null
bash "${ROOT_DIR}/tools/sagnis/validate-upstream-candidate.sh" "${OUTPUT_DIR}" "${TAG}"

MATRIX_JSON="${MATRIX_JSON}" TAG="${TAG}" TARGETS="${TARGETS}" OUTPUT_DIR="${OUTPUT_DIR}" php -r '
$matrix = json_decode(getenv("MATRIX_JSON"), true);
echo json_encode([
	"tag" => getenv("TAG"),
	"targets" => array_values(array_filter(explode(",", getenv("TARGETS")))),
	"candidate" => getenv("OUTPUT_DIR"),
	"candidate_validated" => true,
	"matrix" => $matrix,
	"mutations" => false,
	"published" => false,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
'
