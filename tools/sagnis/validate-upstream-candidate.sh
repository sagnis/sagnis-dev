#!/usr/bin/env bash

set -euo pipefail

CANDIDATE_DIR="${1:-}"
EXPECTED_TAG="${2:-}"

if [[ -z "${CANDIDATE_DIR}" || ! -d "${CANDIDATE_DIR}" ]]; then
	echo "Usage: validate-upstream-candidate.sh <candidate-directory> [expected-tag]" >&2
	exit 1
fi

MANIFEST="${CANDIDATE_DIR}/.sagnis-upstream-candidate.json"
[[ -f "${MANIFEST}" ]] || { echo "Missing candidate provenance manifest." >&2; exit 1; }

if [[ -n "${EXPECTED_TAG}" ]]; then
	ACTUAL_TAG="$(php -r '$j=json_decode(file_get_contents($argv[1]), true); echo $j["tag"] ?? "";' "${MANIFEST}")"
	[[ "${ACTUAL_TAG}" == "${EXPECTED_TAG}" ]] || {
		echo "Candidate tag mismatch: expected ${EXPECTED_TAG}, got ${ACTUAL_TAG}" >&2
		exit 1
	}
fi

required_files=(
	"src/index.php"
	"src/_index.php"
	"src/wp-includes/sagnis/bootstrap.php"
	"src/wp-includes/sagnis/legacy-ajax.php"
	"src/wp-includes/version.php"
)
for file in "${required_files[@]}"; do
	[[ -f "${CANDIDATE_DIR}/${file}" ]] || {
		echo "Candidate is missing required file: ${file}" >&2
		exit 1
	}
done

[[ ! -e "${CANDIDATE_DIR}/src/wp-admin/admin-ajax.php" ]] || {
	echo "Candidate still contains the removed admin-ajax.php entrypoint." >&2
	exit 1
}

if grep -R -n -E '^(<<<<<<<|=======|>>>>>>>)' "${CANDIDATE_DIR}/src" >/dev/null 2>&1; then
	echo "Candidate contains unresolved merge conflict markers." >&2
	exit 1
fi

echo "Candidate validation passed: ${CANDIDATE_DIR}"
