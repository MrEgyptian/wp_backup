#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_SLUG="wp-backup"
MAIN_FILE="${ROOT_DIR}/${PLUGIN_SLUG}.php"
DIST_DIR="${ROOT_DIR}/dist"

if [[ ! -f "${MAIN_FILE}" ]]; then
	echo "Error: Main plugin file not found at ${MAIN_FILE}" >&2
	exit 1
fi

VERSION="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\([^[:space:]]*\).*$/\1/p' "${MAIN_FILE}" | head -n 1)"
if [[ -z "${VERSION}" ]]; then
	echo "Error: Could not extract plugin version from ${MAIN_FILE}" >&2
	exit 1
fi

# Run PHP syntax check if PHP CLI is available.
if command -v php >/dev/null 2>&1; then
	echo "Running PHP syntax checks..."
	while IFS= read -r -d '' php_file; do
		php -l "${php_file}" >/dev/null
	done < <(find "${ROOT_DIR}" -maxdepth 3 -name '*.php' -not -path '*/dist/*' -not -path '*/vendor/*' -print0)
else
	echo "Warning: php CLI not found; skipping syntax check." >&2
fi

STAGE_ROOT="$(mktemp -d)"
cleanup() {
	rm -rf "${STAGE_ROOT}"
}
trap cleanup EXIT

STAGE_DIR="${STAGE_ROOT}/${PLUGIN_SLUG}"
mkdir -p "${STAGE_DIR}" "${DIST_DIR}"

# Copy distributable plugin files.
for item in "${PLUGIN_SLUG}.php" "README.md" "LICENSE" "readme.txt" "includes" "src" "assets" "languages"; do
	if [[ -e "${ROOT_DIR}/${item}" ]]; then
		cp -R "${ROOT_DIR}/${item}" "${STAGE_DIR}/"
	fi
done

# Remove hidden dotfiles if any were copied inside subdirectories.
find "${STAGE_DIR}" -name '.*' -prune -exec rm -rf {} +

ARCHIVE_NAME="${PLUGIN_SLUG}-${VERSION}.zip"
ARCHIVE_PATH="${DIST_DIR}/${ARCHIVE_NAME}"
rm -f "${ARCHIVE_PATH}"

if ! command -v zip >/dev/null 2>&1; then
	echo "Error: 'zip' command not found. Install it first (e.g., sudo apt install zip)." >&2
	exit 1
fi

echo "Building ${ARCHIVE_PATH}..."
(
	cd "${STAGE_ROOT}"
	zip -rq "${ARCHIVE_PATH}" "${PLUGIN_SLUG}"
)

echo "Done: ${ARCHIVE_PATH}"
ls -lh "${ARCHIVE_PATH}"
