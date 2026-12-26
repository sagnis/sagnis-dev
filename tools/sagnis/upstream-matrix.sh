#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
REPOSITORY="${SAGNIS_REPOSITORY:-sagnis/sagnis-dev}"
TAG=""
TARGETS=(main alpha beta stable)

usage() {
	cat >&2 <<'EOF'
Usage:
  upstream-matrix.sh report --tag <stable-wordpress-tag>
  upstream-matrix.sh report --tag <stable-wordpress-tag> --targets main,alpha,beta,stable

The planner is report-only. It never creates branches, commits, pull requests,
merges, tags, or releases.
EOF
	exit 1
}

MODE="${1:-report}"
shift || true
while [[ $# -gt 0 ]]; do
	case "$1" in
	--tag)
		[[ $# -ge 2 ]] || usage
		TAG="$2"
		shift 2
		;;
	--targets)
		[[ $# -ge 2 ]] || usage
		IFS=',' read -r -a TARGETS <<<"$2"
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

[[ "${MODE}" == "report" && -n "${TAG}" ]] || usage
INTAKE_JSON="$(bash "${ROOT_DIR}/tools/sagnis/upstream-intake.sh" probe --tag "${TAG}")"

printf '%s\n' "${INTAKE_JSON}" | TAG="${TAG}" REPOSITORY="${REPOSITORY}" TARGETS="$(IFS=,; echo "${TARGETS[*]}")" php -r '
	$intake = json_decode(stream_get_contents(STDIN), true);
	$targets = array_values(array_filter(explode(",", getenv("TARGETS"))));
	$rows = [];
	foreach ($targets as $target) {
		$command = sprintf(
			"gh pr list --repo %s --base %s --state all --search %s --json number,title,state,url 2>/dev/null",
			escapeshellarg(getenv("REPOSITORY")),
			escapeshellarg($target),
			escapeshellarg("[upstream {$intake["tag"]}]")
		);
		$existing = json_decode((string) shell_exec($command), true);
		$rows[] = [
			"branch" => $target,
			"status" => empty($existing) ? "candidate-needed" : "existing-candidate",
			"existing_prs" => is_array($existing) ? $existing : [],
		];
	}
	echo json_encode([
		"upstream" => $intake,
		"repository" => getenv("REPOSITORY"),
		"targets" => $rows,
		"mutations" => false,
	], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
'
