#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PATCH_DIR="${ROOT_DIR}/patches/core"
MODE="${1:-verify}"

patches=()
while IFS= read -r -d '' patch_file; do
	patches+=("${patch_file}")
done < <(find "${PATCH_DIR}" -maxdepth 1 -type f -name '*.patch' -print0 | sort -z)

if [[ ${#patches[@]} -eq 0 ]]; then
	echo "No core patches found in ${PATCH_DIR}." >&2
	exit 1
fi

cd "${ROOT_DIR}"

case "${MODE}" in
apply)
	for patch_file in "${patches[@]}"; do
		if git apply --reverse --check "${patch_file}" >/dev/null 2>&1; then
			echo "Already applied: $(basename "${patch_file}")"
			continue
		fi
		git apply --check "${patch_file}"
		git apply "${patch_file}"
		echo "Applied: $(basename "${patch_file}")"
	done
	;;
verify)
	STAGING_DIR="$(mktemp -d "${TMPDIR:-/tmp}/sagnis-patches.XXXXXX")"
	trap 'rm -rf "${STAGING_DIR}"' EXIT

	while IFS= read -r -d '' tracked_file; do
		if [[ -f "${tracked_file}" ]]; then
			mkdir -p "${STAGING_DIR}/$(dirname "${tracked_file}")"
			cp "${tracked_file}" "${STAGING_DIR}/${tracked_file}"
		fi
	done < <(
		for patch_file in "${patches[@]}"; do
			git apply --numstat "${patch_file}" | cut -f3
		done | sort -u | while IFS= read -r file; do printf '%s\0' "${file}"; done
	)

	(
		cd "${STAGING_DIR}"
		for (( i=${#patches[@]}-1 ; i>=0 ; i-- )); do
			git apply -R "${patches[i]}"
		done
		for patch_file in "${patches[@]}"; do
			git apply --check "${patch_file}"
			git apply "${patch_file}"
		done
		for (( i=0 ; i<${#patches[@]} ; i++ )); do
			while IFS= read -r target; do
				if [[ ! -e "${ROOT_DIR}/${target}" && ! -e "${STAGING_DIR}/${target}" ]]; then
					continue
				fi
				if [[ ! -e "${ROOT_DIR}/${target}" && ! -e "${STAGING_DIR}/${target}" ]]; then
					continue
				fi
				if [[ -f "${ROOT_DIR}/${target}" && -f "${STAGING_DIR}/${target}" ]] && cmp "${ROOT_DIR}/${target}" "${STAGING_DIR}/${target}" >/dev/null; then
					continue
				fi
				echo "Patched output differs for ${target}" >&2
				exit 1
			done < <(git apply --numstat "${patches[i]}" | cut -f3)
		done
	)

		PATCHED_FILES="$(
		for patch_file in "${patches[@]}"; do
			git apply --numstat "${patch_file}" | cut -f3
		done
	)"
	for required_patched_file in src/readme.html wp-config-sample.php; do
		if ! grep -Fxq "${required_patched_file}" <<<"${PATCHED_FILES}"; then
			echo "Upstream file ${required_patched_file} must be modified only via a patch in ${PATCH_DIR}." >&2
			exit 1
		fi
	done

	echo "Verified ${#patches[@]} core patches apply cleanly to the baseline and reproduce the current tree."
	;;
check-apply)
	CLEAN_DIR="${2:-}"
	EXACT_FLAG="${3:-}"
	if [[ -z "${CLEAN_DIR}" || ! -d "${CLEAN_DIR}" || ! -d "${CLEAN_DIR}/src" ]]; then
		echo "Usage: bash tools/sagnis/patches.sh check-apply <clean-upstream-wordpress-develop-dir> [--exact]" >&2
		exit 1
	fi

	STAGING_DIR="$(mktemp -d "${TMPDIR:-/tmp}/sagnis-check-apply.XXXXXX")"
	trap 'rm -rf "${STAGING_DIR}"' EXIT

	while IFS= read -r target; do
		if [[ ! -f "${CLEAN_DIR}/${target}" ]]; then
			echo "Baseline directory is missing patch target: ${target}" >&2
			exit 1
		fi
		mkdir -p "${STAGING_DIR}/$(dirname "${target}")"
		cp "${CLEAN_DIR}/${target}" "${STAGING_DIR}/${target}"
	done < <(
		for patch_file in "${patches[@]}"; do
			git apply --numstat "${patch_file}" | cut -f3
		done | sort -u
	)

	(
		cd "${STAGING_DIR}"
		for patch_file in "${patches[@]}"; do
			if ! git apply --check "${patch_file}"; then
				echo "Patch does NOT apply forward to baseline: $(basename "${patch_file}")" >&2
				exit 1
			fi
			git apply "${patch_file}"
			echo "Applied cleanly forward: $(basename "${patch_file}")"
		done
	)

	if [[ "${EXACT_FLAG}" == "--exact" ]]; then
		while IFS= read -r target; do
			if [[ ! -e "${ROOT_DIR}/${target}" && ! -e "${STAGING_DIR}/${target}" ]]; then
				continue
			fi
			if [[ ! -f "${ROOT_DIR}/${target}" || ! -f "${STAGING_DIR}/${target}" ]] || ! cmp "${ROOT_DIR}/${target}" "${STAGING_DIR}/${target}" >/dev/null; then
				echo "Forward-applied patch output differs from repo file: ${target}" >&2
				exit 1
			fi
		done < <(
			for patch_file in "${patches[@]}"; do
				git apply --numstat "${patch_file}" | cut -f3
			done | sort -u
		)
		echo "Forward-applied baseline output matches repository files byte-for-byte."
	fi

	echo "Verified ${#patches[@]} core patches apply forward cleanly and in order to pristine upstream tree (${CLEAN_DIR})."
	;;
rebase-probe)
	PROBE_DIR="${2:-}"
	if [[ -z "${PROBE_DIR}" || ! -d "${PROBE_DIR}" || ! -d "${PROBE_DIR}/src" ]]; then
		echo "Usage: bash tools/sagnis/patches.sh rebase-probe <newer-upstream-wordpress-tree-dir>" >&2
		exit 1
	fi

	STAGING_DIR="$(mktemp -d "${TMPDIR:-/tmp}/sagnis-rebase-probe.XXXXXX")"
	trap 'rm -rf "${STAGING_DIR}"' EXIT

	while IFS= read -r target; do
		if [[ ! -f "${PROBE_DIR}/${target}" ]]; then
			echo "Upstream tree is missing patch target: ${target}" >&2
			exit 1
		fi
		mkdir -p "${STAGING_DIR}/$(dirname "${target}")"
		cp "${PROBE_DIR}/${target}" "${STAGING_DIR}/${target}"
	done < <(
		for patch_file in "${patches[@]}"; do
			git apply --numstat "${patch_file}" | cut -f3
		done | sort -u
	)

	echo "Rebase probe (reporting only) against: ${PROBE_DIR}"
	ok_count=0
	for patch_file in "${patches[@]}"; do
		name="$(basename "${patch_file}")"
		if ( cd "${STAGING_DIR}" && git apply --check "${patch_file}" >/dev/null 2>&1 && git apply "${patch_file}" ); then
			echo "  [OK] ${name} (cumulative apply clean)"
			ok_count=$((ok_count + 1))
		else
			echo "  [CONFLICT] ${name} (needs manual refresh against this upstream snapshot)"
		fi
	done
	echo "Rebase probe result: ${ok_count}/${#patches[@]} patches applied cumulatively cleanly (non-gating report)."
	;;
prepare-candidate)
	CLEAN_DIR="${2:-}"
	OUTPUT_DIR="${3:-}"
	if [[ -z "${CLEAN_DIR}" || ! -d "${CLEAN_DIR}" || ! -d "${CLEAN_DIR}/src" || -z "${OUTPUT_DIR}" ]]; then
		echo "Usage: bash tools/sagnis/patches.sh prepare-candidate <clean-upstream-dir> <output-dir>" >&2
		exit 1
	fi
	if [[ -e "${OUTPUT_DIR}" ]]; then
		echo "Candidate output already exists; refusing to overwrite: ${OUTPUT_DIR}" >&2
		exit 1
	fi
	mkdir -p "${OUTPUT_DIR}"
	git -C "${CLEAN_DIR}" archive --format=tar HEAD | tar -xf - -C "${OUTPUT_DIR}"
	if [[ -d "${ROOT_DIR}/src/wp-includes/sagnis" ]]; then
		mkdir -p "${OUTPUT_DIR}/src/wp-includes"
		cp -R "${ROOT_DIR}/src/wp-includes/sagnis" "${OUTPUT_DIR}/src/wp-includes/"
	fi
	(
		cd "${OUTPUT_DIR}"
		for patch_file in "${patches[@]}"; do
			if ! git apply --check "${patch_file}"; then
				echo "Patch conflict while generating candidate: $(basename "${patch_file}")" >&2
				exit 1
			fi
			git apply "${patch_file}"
			echo "Applied to candidate: $(basename "${patch_file}")"
		done
	)
	echo "Generated patched candidate tree: ${OUTPUT_DIR}"
	;;
*)
	echo "Usage: $0 {apply|verify|check-apply <clean-upstream-dir> [--exact]|rebase-probe <upstream-tree-dir>|prepare-candidate <clean-upstream-dir> <output-dir>}" >&2
	exit 1
	;;
esac
