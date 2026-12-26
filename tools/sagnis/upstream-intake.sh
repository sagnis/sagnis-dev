#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
UPSTREAM_REPOSITORY="${UPSTREAM_REPOSITORY:-WordPress/wordpress-develop}"
BASELINE_FILE="${ROOT_DIR}/wordpress-baseline.json"
MODE="${1:-probe}"
TAG=""
OUTPUT_DIR=""

usage() {
	cat >&2 <<'EOF'
Usage:
  upstream-intake.sh probe [--tag <stable-tag>]
  upstream-intake.sh report [--tag <stable-tag>]
  upstream-intake.sh prepare-branch --tag <stable-tag> [--branch <name>] [--output-dir <directory>]

The tool only reads upstream data and performs local validation. It never
pushes, merges, creates tags/releases, or invokes the release workflow.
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
	--branch)
		[[ $# -ge 2 ]] || usage
		BRANCH="$2"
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
	probe|report|prepare-branch)
		MODE="$1"
		shift
		;;
	*)
		usage
		;;
	esac
done

if [[ ! -f "${BASELINE_FILE}" ]]; then
	echo "Missing canonical baseline: ${BASELINE_FILE}" >&2
	exit 1
fi

BASELINE_TAG="$(php "${ROOT_DIR}/tools/sagnis/baseline.php" tag)"
BASELINE_VERSION="$(php "${ROOT_DIR}/tools/sagnis/baseline.php" version)"
UPSTREAM_URL="https://github.com/${UPSTREAM_REPOSITORY}.git"

if [[ -n "${TAG}" ]]; then
	if [[ ! "${TAG}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
		echo "Only stable WordPress tags are accepted; got: ${TAG}" >&2
		exit 1
	fi
	TAG_LINES="$(git ls-remote --refs "${UPSTREAM_URL}" "refs/tags/${TAG}")"
else
	TAG_LINES="$(git ls-remote --refs --tags "${UPSTREAM_URL}")"
fi

if [[ -z "${TAG_LINES}" ]]; then
	echo "No matching stable upstream tag was found." >&2
	exit 1
fi

INTAKE_JSON="$(
	BASELINE_TAG="${BASELINE_TAG}" \
	BASELINE_VERSION="${BASELINE_VERSION}" \
	REQUESTED_TAG="${TAG}" \
	php -r '
		$baseline_tag = getenv("BASELINE_TAG");
		$baseline_version = getenv("BASELINE_VERSION");
		$requested_tag = getenv("REQUESTED_TAG");
		$tags = [];
		foreach (file("php://stdin", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
			$parts = preg_split("#[[:space:]]+#", trim($line));
			if (count($parts) !== 2) {
				continue;
			}
			$ref = $parts[1];
			if (!preg_match("#refs/tags/([0-9]+[.][0-9]+[.][0-9]+)$#", $ref, $match)) {
				continue;
			}
			$tags[$match[1]] = $parts[0];
		}
		if (!$tags) {
			fwrite(STDERR, "No stable WordPress tags were found.\n");
			exit(1);
		}
		uksort($tags, "version_compare");
		$tag = $requested_tag !== "" ? $requested_tag : array_key_last($tags);
		if (!isset($tags[$tag])) {
			fwrite(STDERR, "Requested stable tag was not found: {$tag}\n");
			exit(1);
		}
		$version = $tag;
		$change = "unchanged";
		$base_parts = array_pad(array_map("intval", explode(".", $baseline_version)), 3, 0);
		$new_parts = array_pad(array_map("intval", explode(".", $version)), 3, 0);
		if ($new_parts[0] > $base_parts[0]) {
			$change = "major";
		} elseif ($new_parts[1] > $base_parts[1]) {
			$change = "minor";
		} elseif ($new_parts[2] > $base_parts[2]) {
			$change = "patch";
		}
		echo json_encode([
			"repository" => getenv("UPSTREAM_REPOSITORY") ?: "WordPress/wordpress-develop",
			"baseline_tag" => $baseline_tag,
			"baseline_version" => $baseline_version,
			"tag" => $tag,
			"version" => $version,
			"commit" => $tags[$tag],
			"change" => $change,
			"stable" => true,
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
	' <<<"${TAG_LINES}"
)"

case "${MODE}" in
probe)
	echo "${INTAKE_JSON}"
	;;
report)
	echo "${INTAKE_JSON}"
	echo
	echo "No repository or branch changes were made."
	;;
prepare-branch)
	[[ -n "${TAG}" ]] || { echo "prepare-branch requires --tag." >&2; exit 1; }
	WORK_DIR="$(mktemp -d "${TMPDIR:-/tmp}/sagnis-upstream.XXXXXX")"
	if [[ -n "${OUTPUT_DIR}" && -e "${OUTPUT_DIR}" ]]; then
		echo "Candidate output already exists; refusing to overwrite: ${OUTPUT_DIR}" >&2
		exit 1
	fi
	if [[ -z "${OUTPUT_DIR}" ]]; then
		OUTPUT_DIR="${WORK_DIR}/candidate"
	else
		mkdir -p "$(dirname "${OUTPUT_DIR}")"
	fi
	trap 'rm -rf "${WORK_DIR}"' EXIT
	git clone --quiet --filter=blob:none --no-checkout "${UPSTREAM_URL}" "${WORK_DIR}/wordpress-develop"
	git -C "${WORK_DIR}/wordpress-develop" checkout --quiet --detach "refs/tags/${TAG}"
	bash "${ROOT_DIR}/tools/sagnis/patches.sh" prepare-candidate "${WORK_DIR}/wordpress-develop" "${OUTPUT_DIR}"
	printf '%s\n' "${INTAKE_JSON}" > "${OUTPUT_DIR}/.sagnis-upstream-candidate.json"
	echo "${INTAKE_JSON}"
	echo "Generated candidate for ${BRANCH:-local}: ${OUTPUT_DIR}"
	echo "No Git branch changes were made."
	;;
*)
	usage
	;;
esac
