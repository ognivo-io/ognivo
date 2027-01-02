#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
INSTALL_SH="${ROOT_DIR}/install.sh"
README_MD="${ROOT_DIR}/README.md"

CHECK_README=0
for arg in "$@"; do
    case "${arg}" in
        --check-readme) CHECK_README=1 ;;
        *)
            echo "[version-check] ERROR: Unknown argument '${arg}'." >&2
            exit 1
            ;;
    esac
done

script_version="$(awk -F'"' '/^SCRIPT_VERSION="/ { print $2; exit }' "${INSTALL_SH}")"
if [ -z "${script_version}" ]; then
    echo "[version-check] ERROR: Could not read SCRIPT_VERSION from ${INSTALL_SH}." >&2
    exit 1
fi

if [ "${GITHUB_REF_TYPE:-}" = "tag" ] && [ -n "${GITHUB_REF_NAME:-}" ]; then
    if [ "${GITHUB_REF_NAME}" != "${script_version}" ]; then
        echo "[version-check] ERROR: Git tag '${GITHUB_REF_NAME}' != SCRIPT_VERSION '${script_version}'." >&2
        exit 1
    fi
    CHECK_README=1
fi

if [ "${CHECK_README}" -eq 1 ]; then
    readme_url="$(grep -oE 'https://raw\.githubusercontent\.com/ognivo-io/ognivo/[^/]+/install\.sh' "${README_MD}" | head -n 1 || true)"
    if [ -z "${readme_url}" ]; then
        echo "[version-check] ERROR: Could not find raw install.sh URL in ${README_MD}." >&2
        exit 1
    fi
    readme_version="$(printf '%s' "${readme_url}" | sed -E 's|https://raw\.githubusercontent\.com/ognivo-io/ognivo/([^/]+)/install\.sh|\1|')"
    if [ "${readme_version}" != "${script_version}" ]; then
        echo "[version-check] ERROR: README.md URL version '${readme_version}' != SCRIPT_VERSION '${script_version}'." >&2
        exit 1
    fi
fi

echo "[version-check] OK (SCRIPT_VERSION=${script_version})."
