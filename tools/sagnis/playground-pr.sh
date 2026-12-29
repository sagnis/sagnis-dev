#!/usr/bin/env bash

set -euo pipefail

REPO="${SAGNIS_REPO:-sagnis/sagnis-dev}"
PORT="9400"
SITE_TITLE="Sagnis Test Site"
INSTALLER_MODE=0
WAIT_FOR_CI=0
PR_NUMBER=""

usage() {
	cat >&2 <<EOF
Usage: bash tools/sagnis/playground-pr.sh <pr-number> [--port PORT] [--site-title TITLE] [--installer] [--wait]

Downloads the latest successful CI package artifact for a pull request and serves
it with WordPress Playground CLI. Requires gh (authenticated), unzip, and npx.

Options:
  --port PORT          Port for Playground (default: 9400)
  --site-title TITLE   Site title (blogname) for auto-installed test runs (default: "Sagnis Test Site")
  --installer          Skip automatic installation so wp-admin/install.php can be tested
                       (you enter the site title yourself on the installer form)
  --wait               Wait for CI to finish if a successful run for the head commit is not ready
EOF
}

while [[ $# -gt 0 ]]; do
	case "$1" in
		--port)
			[[ $# -ge 2 ]] || { usage; exit 1; }
			PORT="$2"
			shift 2
			;;
		--site-title)
			[[ $# -ge 2 ]] || { usage; exit 1; }
			SITE_TITLE="$2"
			shift 2
			;;
		--installer)
			INSTALLER_MODE=1
			shift
			;;
		--wait)
			WAIT_FOR_CI=1
			shift
			;;
		-h|--help)
			usage
			exit 0
			;;
		-*)
			echo "Unknown option: $1" >&2
			usage
			exit 1
			;;
		*)
			if [[ -n "${PR_NUMBER}" ]]; then
				echo "Only one PR number may be specified." >&2
				exit 1
			fi
			PR_NUMBER="$1"
			shift
			;;
	esac
done

if [[ ! "${PR_NUMBER}" =~ ^[0-9]+$ ]]; then
	echo "A numeric pull request number is required." >&2
	usage
	exit 1
fi

for command in gh unzip npx node; do
	if ! command -v "${command}" >/dev/null 2>&1; then
		echo "Required command not found on PATH: ${command}" >&2
		exit 1
	fi
done

HEAD_JSON="$(gh pr view "${PR_NUMBER}" --repo "${REPO}" --json headRefName,headRefOid)"
HEAD_BRANCH="$(node -e 'const d=JSON.parse(process.argv[1]); process.stdout.write(d.headRefName);' "${HEAD_JSON}")"
HEAD_SHA="$(node -e 'const d=JSON.parse(process.argv[1]); process.stdout.write(d.headRefOid);' "${HEAD_JSON}")"

echo "Looking for a successful CI build for PR #${PR_NUMBER} (${HEAD_BRANCH} @ ${HEAD_SHA:0:7})..."

RUN_ID="$(
	gh run list --repo "${REPO}" --branch "${HEAD_BRANCH}" --commit "${HEAD_SHA}" \
		--workflow package.yml --status success --limit 1 --json databaseId \
		--jq '.[0].databaseId // empty'
)"

if [[ -z "${RUN_ID}" && "${WAIT_FOR_CI}" -eq 1 ]]; then
	PENDING_RUN_ID=""
	for _ in {1..12}; do
		PENDING_RUN_ID="$(
			gh run list --repo "${REPO}" --branch "${HEAD_BRANCH}" --commit "${HEAD_SHA}" \
				--workflow package.yml --limit 1 --json databaseId \
				--jq '.[0].databaseId // empty'
		)"
		[[ -n "${PENDING_RUN_ID}" ]] && break
		echo "Waiting for CI run to be created for ${HEAD_SHA:0:7}..."
		sleep 5
	done

	if [[ -n "${PENDING_RUN_ID}" ]]; then
		echo "Watching CI run ${PENDING_RUN_ID} until it completes..."
		if gh run watch "${PENDING_RUN_ID}" --repo "${REPO}" --exit-status --interval 15; then
			RUN_ID="$(
				gh run list --repo "${REPO}" --branch "${HEAD_BRANCH}" --commit "${HEAD_SHA}" \
					--workflow package.yml --status success --limit 1 --json databaseId \
					--jq '.[0].databaseId // empty'
			)"
		else
			echo "CI run ${PENDING_RUN_ID} did not succeed; no package artifact will be used." >&2
			exit 1
		fi
	fi
fi

if [[ -z "${RUN_ID}" ]]; then
	echo "No successful package.yml run found for the current PR head commit yet. Wait for CI or pass --wait." >&2
	exit 1
fi

ARTIFACT_NAME="$(
	gh api "repos/${REPO}/actions/runs/${RUN_ID}/artifacts" \
		--jq '.artifacts[] | select(.name | startswith("sagnis-test-")) | .name' | head -n 1
)"

if [[ -z "${ARTIFACT_NAME}" ]]; then
	echo "Run ${RUN_ID} has no sagnis-test-* artifact available (artifacts expire after 7 days)." >&2
	exit 1
fi

WORK_DIR="$(mktemp -d "${TMPDIR:-/tmp}/sagnis-playground-pr${PR_NUMBER}.XXXXXX")"
trap 'rm -rf "${WORK_DIR}"' EXIT

echo "Downloading ${ARTIFACT_NAME} from run ${RUN_ID}..."
gh run download "${RUN_ID}" --repo "${REPO}" --name "${ARTIFACT_NAME}" --dir "${WORK_DIR}/artifact"

INNER_ZIP="$(find "${WORK_DIR}/artifact" -maxdepth 2 -name 'sagnis-*.zip' -print -quit)"
if [[ -z "${INNER_ZIP}" ]]; then
	echo "Downloaded artifact did not contain a sagnis-*.zip package." >&2
	exit 1
fi

unzip -q "${INNER_ZIP}" -d "${WORK_DIR}/site"

PLAYGROUND_ARGS=(
	"--mount-dir-before-install" "${WORK_DIR}/site/wordpress" "/wordpress"
	"--port=${PORT}"
	"--login"
	"--wordpress-install-mode=do-not-attempt-installing"
)

if [[ "${INSTALLER_MODE}" -eq 1 ]]; then
	echo "Starting Playground in installer test mode at http://127.0.0.1:${PORT}/wp-admin/install.php"
	# Run npx outside the repository so upstream package.json devEngines constraints do not apply to Playground CLI.
	cd "${WORK_DIR}"
	npx --yes @wp-playground/cli server "${PLAYGROUND_ARGS[@]}"
	exit 0
fi

echo "Starting Playground for PR #${PR_NUMBER} (site title: ${SITE_TITLE}) at http://127.0.0.1:${PORT}/wp-admin"
cd "${WORK_DIR}"
npx --yes @wp-playground/cli server "${PLAYGROUND_ARGS[@]}" &
SERVER_PID=$!
trap 'kill "${SERVER_PID}" 2>/dev/null || true' EXIT
trap 'exit 130' INT TERM

ADMIN_PASSWORD="SagnisPR-$(node -e 'process.stdout.write(require("crypto").randomBytes(8).toString("hex"))')"
node - "${PORT}" "${SITE_TITLE}" "${ADMIN_PASSWORD}" <<'EOF'
const port = process.argv[2];
const title = process.argv[3];
const password = process.argv[4];
const base = `http://127.0.0.1:${port}`;
(async () => {
  for (let i = 0; i < 180; i++) {
    try {
      const res = await fetch(`${base}/wp-admin/install.php`);
      const body = await res.text();
      if (res.status === 200) {
        if (body.includes('Already Installed')) process.exit(0);
        if (body.includes('weblog_title')) {
          const install = await fetch(`${base}/wp-admin/install.php?step=2`, {
            method: 'POST',
            headers: { 'content-type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
              weblog_title: title,
              user_name: 'admin',
              admin_password: password,
              admin_password2: password,
              admin_email: 'admin@example.com',
              blog_public: '1',
              pw_weak: '1',
              language: 'en_US',
              Submit: 'Install WordPress',
            }),
          });
          const text = await install.text();
          if (install.status >= 200 && install.status < 400 && (text.includes('Success!') || text.includes('Sagnis has been installed'))) {
            process.exit(0);
          }
          console.error(`Playground install failed (HTTP ${install.status})`);
          process.exit(1);
        }
      }
    } catch {}
    await new Promise((resolve) => setTimeout(resolve, 1500));
  }
  console.error('Timed out waiting for WordPress installer.');
  process.exit(1);
})();
EOF

echo "Installed Multisite Sagnis at http://127.0.0.1:${PORT}/wp-admin (user: admin, password: ${ADMIN_PASSWORD}; auto-login on first browser visit)."
wait "${SERVER_PID}"
