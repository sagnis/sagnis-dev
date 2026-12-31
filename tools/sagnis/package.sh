#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
VERSION="${1:-test}"
BUILD_DIR="${BUILD_DIR:-${ROOT_DIR}/build}"
DIST_DIR="${DIST_DIR:-${ROOT_DIR}/dist}"
BUILD_DIR="${BUILD_DIR%/}"

if [[ ! "${VERSION}" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]]; then
	echo "Package version may contain only letters, numbers, dots, underscores, and hyphens." >&2
	exit 1
fi

for command in zip unzip; do
	if ! command -v "${command}" >/dev/null 2>&1; then
		echo "Required command not found: ${command}" >&2
		exit 1
	fi
done

required_files=(
	"index.php"
	"wp-config-sample.php"
	"wp-admin/install.php"
	"wp-includes/version.php"
	"wp-includes/sagnis/bootstrap.php"
	"wp-includes/sagnis/brand.php"
	"wp-includes/sagnis/brand-tokens.php"
	"wp-includes/sagnis/i18n.php"
	"wp-includes/sagnis/versioning.php"
	"wp-includes/sagnis/languages/README.txt"
	"wp-includes/sagnis/assets/sagnis-logo.svg"
	"wp-includes/sagnis/assets/login.css"
	"wp-includes/sagnis/assets/sagnis-icon-16.png"
	"wp-includes/sagnis/assets/sagnis-icon-32.png"
	"wp-includes/sagnis/assets/sagnis-icon-48.png"
	"wp-includes/sagnis/assets/sagnis-icon-64.png"
	"wp-includes/sagnis/assets/sagnis-icon-512.png"
	"wp-includes/sagnis/assets/sagnis-favicon.svg"
	"wp-includes/sagnis/assets/sagnis-admin-mark.svg"
	"wp-includes/sagnis/installer.php"
	"wp-includes/sagnis/ms-layout.php"
	"wp-includes/sagnis/multisite-membership.php"
	"wp-includes/sagnis/site-icon.php"
	"wp-content/sagnis/branding/sagnis/theme.json"
	"wp-content/sagnis/branding/stock/theme.json"
	"wp-content/sagnis/branding/sagnis/logo.svg"
	"wp-content/sagnis/branding/sagnis/admin-mark.svg"
	"wp-admin/sagnis/admin-bootstrap.php"
	"wp-admin/sagnis/about.php"
	"wp-admin/sagnis/info-pages.php"
	"wp-includes/sagnis/color-scheme.php"
	"wp-includes/sagnis/release-check.php"
	"wp-admin/sagnis/assets/color-scheme/colors.css"
	"wp-admin/sagnis/assets/color-scheme/colors.min.css"
	"wp-admin/sagnis/assets/color-scheme/colors-rtl.min.css"
)

for file in "${required_files[@]}"; do
	if [[ ! -f "${BUILD_DIR}/${file}" ]]; then
		echo "Build output is missing ${file}. Run 'npm run build' first." >&2
		exit 1
	fi
done

for locale in lt_LT es_ES ar; do
	for domain in sagnis sagnis-admin; do
		file="wp-includes/sagnis/languages/${domain}-${locale}.mo"
		if [[ ! -f "${BUILD_DIR}/${file}" ]]; then
			echo "Build output is missing ${file}. Run 'npm run build' first." >&2
			exit 1
		fi
	done
done

# Version guard: base X.Y.Z or full <base>-build.<UTC> must match SAGNIS_VERSION.
# Channel/prerelease suffixes (for example -alpha.1) are rejected. Non-semver test labels are exempt.
sagnis_version_in_build="$(sed -n "s/.*define( *'SAGNIS_VERSION', *'\([^']*\)' *);.*/\1/p" "${BUILD_DIR}/wp-includes/sagnis/brand.php" | head -n 1)"
if [[ -z "${sagnis_version_in_build}" ]]; then
	echo "Unable to read SAGNIS_VERSION from ${BUILD_DIR}/wp-includes/sagnis/brand.php." >&2
	exit 1
fi

package_base="${sagnis_version_in_build%%-*}"
package_artifact="${sagnis_version_in_build}"
package_build_id="${SAGNIS_BUILD_ID:-dev}"

if [[ "${VERSION}" =~ ^[0-9]+\.[0-9]+\.[0-9]+-build\.[0-9]{14}$ ]]; then
	version_base="${VERSION%%-build.*}"
	build_id_part="${VERSION#*-build.}"
	if [[ "${version_base}" != "${sagnis_version_in_build}" ]]; then
		echo "Package version '${VERSION}' does not match SAGNIS_VERSION '${sagnis_version_in_build}' (base mismatch)." >&2
		exit 1
	fi
	package_build_id="${build_id_part}"
	package_artifact="${VERSION}"
elif [[ "${VERSION}" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
	if [[ "${VERSION}" != "${sagnis_version_in_build}" ]]; then
		echo "Package version '${VERSION}' does not match SAGNIS_VERSION '${sagnis_version_in_build}' in ${BUILD_DIR}/wp-includes/sagnis/brand.php." >&2
		exit 1
	fi
	package_artifact="${VERSION}"
elif [[ "${VERSION}" =~ ^[0-9]+\.[0-9]+\.[0-9]+- ]]; then
	echo "Package version '${VERSION}' must not contain channel/prerelease suffixes; use base X.Y.Z or <base>-build.<UTC>." >&2
	exit 1
elif [[ "${package_build_id}" =~ ^[0-9]{14}$ ]]; then
	package_artifact="${sagnis_version_in_build}-build.${package_build_id}"
fi

if [[ -n "${SAGNIS_ARTIFACT_VERSION:-}" ]]; then
	package_artifact="${SAGNIS_ARTIFACT_VERSION}"
fi

if [[ ! -d "${BUILD_DIR}/wp-content" ]]; then
	echo "Build output is missing wp-content. Run 'npm run build' first." >&2
	exit 1
fi

if [[ -e "${BUILD_DIR}/wp-content/plugins/hello.php" ]]; then
	echo "Build output contains bundled Hello Dolly (hello.php), which Sagnis excludes." >&2
	exit 1
fi

if [[ -e "${BUILD_DIR}/wp-content/plugins/akismet" || -e "${BUILD_DIR}/wp-content/plugins/akismet.php" ]]; then
	echo "Build output contains bundled Akismet (wp-content/plugins/akismet), which Sagnis excludes." >&2
	exit 1
fi

unexpected_build_plugins="$(find "${BUILD_DIR}/wp-content/plugins" -mindepth 1 -maxdepth 1 ! -name 'index.php' -print)"
if [[ -n "${unexpected_build_plugins}" ]]; then
	echo "Build output contains bundled plugins in wp-content/plugins (Sagnis ships zero plugins, expected only index.php): ${unexpected_build_plugins}" >&2
	exit 1
fi

if grep -Eq "^\$wp_version = '[^']*-src';" "${BUILD_DIR}/wp-includes/version.php"; then
	echo "The build still contains a development -src version." >&2
	exit 1
fi

mkdir -p "${DIST_DIR}"
DIST_DIR="$(cd "${DIST_DIR}" && pwd)"
ARCHIVE_NAME="sagnis-${VERSION}.zip"
ARCHIVE_PATH="${DIST_DIR}/${ARCHIVE_NAME}"
CHECKSUM_PATH="${ARCHIVE_PATH}.sha256"

STAGING_DIR="$(mktemp -d "${TMPDIR:-/tmp}/sagnis-package.XXXXXX")"
trap 'rm -rf "${STAGING_DIR}"' EXIT

rm -f "${ARCHIVE_PATH}" "${CHECKSUM_PATH}"
cp -R "${BUILD_DIR}" "${STAGING_DIR}/wordpress"

SAGNIS_PACKAGE_BASE="${package_base}" \
SAGNIS_ARTIFACT_VERSION="${package_artifact}" \
SAGNIS_BUILD_ID="${package_build_id}" \
SAGNIS_BUILD_CHANNEL="${SAGNIS_BUILD_CHANNEL:-}" \
SAGNIS_SOURCE_COMMIT="$(git rev-parse HEAD 2>/dev/null || true)" \
SAGNIS_VERSION_PHP="${STAGING_DIR}/wordpress/wp-includes/version.php" \
php "${ROOT_DIR}/tools/sagnis/write-build-info.php" "${STAGING_DIR}/wordpress/wp-includes/sagnis/build-info.php"

(
	cd "${STAGING_DIR}"
	zip -q -r "${ARCHIVE_PATH}" wordpress
)

unzip -tq "${ARCHIVE_PATH}"
unzip -Z1 "${ARCHIVE_PATH}" | grep '^wordpress/wp-includes/version.php$' >/dev/null
unzip -Z1 "${ARCHIVE_PATH}" | grep '^wordpress/wp-includes/sagnis/build-info.php$' >/dev/null
if unzip -Z1 "${ARCHIVE_PATH}" | grep -E '^wordpress/wp-content/plugins/hello\.php$' >/dev/null; then
	echo "Archive contains excluded Hello Dolly plugin file." >&2
	exit 1
fi

unexpected_zip_plugins="$(unzip -Z1 "${ARCHIVE_PATH}" | grep -E '^wordpress/wp-content/plugins/.' | grep -Ev '^wordpress/wp-content/plugins/index\.php$' || true)"
if [[ -n "${unexpected_zip_plugins}" ]]; then
	echo "Archive contains bundled plugins in wp-content/plugins (expected only index.php): ${unexpected_zip_plugins}" >&2
	exit 1
fi

OUTSIDE_ENTRIES="$(unzip -Z1 "${ARCHIVE_PATH}" | grep -Ev '^wordpress(/|$)' || true)"
if [[ -n "${OUTSIDE_ENTRIES}" ]]; then
	echo "Archive contains files outside its top-level wordpress/ directory." >&2
	exit 1
fi

if command -v sha256sum >/dev/null 2>&1; then
	(
		cd "${DIST_DIR}"
		sha256sum "${ARCHIVE_NAME}" >"${ARCHIVE_NAME}.sha256"
		sha256sum -c "${ARCHIVE_NAME}.sha256"
	)
else
	(
		cd "${DIST_DIR}"
		shasum -a 256 "${ARCHIVE_NAME}" >"${ARCHIVE_NAME}.sha256"
		shasum -a 256 -c "${ARCHIVE_NAME}.sha256"
	)
fi

echo "Created ${ARCHIVE_PATH}"
echo "Created ${CHECKSUM_PATH}"
