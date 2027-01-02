#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
INSTALL_SH="${ROOT_DIR}/install.sh"
GEN_SECRETS="${ROOT_DIR}/scripts/gen-secrets.sh"

PASS_COUNT=0
FAIL_COUNT=0

assert_eq() {
    local name="$1"
    local actual="$2"
    local expected="$3"
    if [ "${actual}" = "${expected}" ]; then
        printf 'PASS: %s\n' "${name}"
        PASS_COUNT=$((PASS_COUNT + 1))
    else
        printf 'FAIL: %s (expected=%q actual=%q)\n' "${name}" "${expected}" "${actual}" >&2
        FAIL_COUNT=$((FAIL_COUNT + 1))
    fi
}

assert_true() {
    local name="$1"
    shift
    if "$@"; then
        printf 'PASS: %s\n' "${name}"
        PASS_COUNT=$((PASS_COUNT + 1))
    else
        printf 'FAIL: %s\n' "${name}" >&2
        FAIL_COUNT=$((FAIL_COUNT + 1))
    fi
}

assert_false() {
    local name="$1"
    shift
    if ! "$@"; then
        printf 'PASS: %s\n' "${name}"
        PASS_COUNT=$((PASS_COUNT + 1))
    else
        printf 'FAIL: %s\n' "${name}" >&2
        FAIL_COUNT=$((FAIL_COUNT + 1))
    fi
}

TMP_ROOT="$(mktemp -d)"
trap 'rm -rf "${TMP_ROOT}"' EXIT

# (a) Truncated script prefix executes nothing
head -n 80 "${INSTALL_SH}" > "${TMP_ROOT}/truncated.sh"
trunc_out="$(bash "${TMP_ROOT}/truncated.sh" 2>&1 || true)"
assert_eq "truncated script produces no output" "${trunc_out}" ""

# (b) Unattended missing required env vars fails before touching INSTALL_DIR
target_missing="${TMP_ROOT}/should-not-exist"
set +e
UNATTENDED=1 SKIP_ROOT_CHECK=1 VERSION=main INSTALL_DIR="${target_missing}" bash "${INSTALL_SH}" </dev/null >"${TMP_ROOT}/missing.out" 2>&1
missing_rc=$?
set -e
assert_true "missing required env vars exits non-zero" test "${missing_rc}" -ne 0
assert_false "missing required env vars does not create INSTALL_DIR" test -e "${target_missing}"

# (c) Source helpers for unit tests of host normalization & SAN cert generation
# shellcheck source=/dev/null
eval "$(sed '$d' "${INSTALL_SH}")"

assert_true "normalizes https://panel.acme.io/ cleanly" normalize_and_validate_host "https://panel.acme.io/"
assert_eq "normalized origin has no doubled https://" "${NORM_ORIGIN}" "https://panel.acme.io"
assert_eq "normalized stateful domain has no scheme" "${NORM_STATEFUL}" "panel.acme.io"

assert_false "rejects localhost" normalize_and_validate_host "localhost"
assert_false "rejects 127.0.0.1" normalize_and_validate_host "127.0.0.1"
assert_false "rejects ::1" normalize_and_validate_host "::1"
assert_false "rejects panel.example.com" normalize_and_validate_host "panel.example.com"
assert_false "rejects custom port" normalize_and_validate_host "panel.acme.io:8443"
assert_false "rejects path" normalize_and_validate_host "panel.acme.io/admin"

assert_true "accepts IPv4 literal" normalize_and_validate_host "203.0.113.10"
assert_eq "IPv4 origin" "${NORM_ORIGIN}" "https://203.0.113.10"
assert_true "accepts IPv6 literal" normalize_and_validate_host "2001:db8::10"
assert_eq "IPv6 origin bracketed" "${NORM_ORIGIN}" "https://[2001:db8::10]"

# (d) gen-secrets.sh --env production creates .env.production (0600) only and preserves custom keys
sec_dir="${TMP_ROOT}/secrets-repo"
mkdir -p "${sec_dir}/scripts" "${sec_dir}/backend"
cp "${GEN_SECRETS}" "${sec_dir}/scripts/gen-secrets.sh"
cat > "${sec_dir}/.env.production.example" <<'EOF'
APP_KEY=CHANGE_ME
DB_PASSWORD=CHANGE_ME
DB_ROOT_PASSWORD=CHANGE_ME
REDIS_PASSWORD=CHANGE_ME
REVERB_APP_KEY=CHANGE_ME
REVERB_APP_SECRET=CHANGE_ME
NEXT_PUBLIC_REVERB_APP_KEY=CHANGE_ME
AUDIT_DB_PASSWORD=CHANGE_ME
AUDIT_MAINT_DB_PASSWORD=CHANGE_ME
DB_MIGRATION_PASSWORD=CHANGE_ME
AUDIT_HMAC_KEY=CHANGE_ME
AUDIT_PSEUDONYM_SALT=CHANGE_ME
VICTORIAMETRICS_HTTP_PASSWORD=CHANGE_ME
CUSTOM_OPERATOR_KEY=keep_me
EOF

bash "${sec_dir}/scripts/gen-secrets.sh" --env production >/dev/null
assert_true "gen-secrets creates .env.production" test -f "${sec_dir}/.env.production"
assert_false "gen-secrets --env production does not create .env.development" test -e "${sec_dir}/.env.development"
assert_false "gen-secrets --env production does not create backend/.env symlink" test -L "${sec_dir}/backend/.env"
perm="$(stat -c '%a' "${sec_dir}/.env.production")"
assert_eq ".env.production permissions are 600" "${perm}" "600"

first_app_key="$(awk -F= '$1=="APP_KEY"{print $2}' "${sec_dir}/.env.production")"
bash "${sec_dir}/scripts/gen-secrets.sh" --env production >/dev/null
second_app_key="$(awk -F= '$1=="APP_KEY"{print $2}' "${sec_dir}/.env.production")"
custom_val="$(awk -F= '$1=="CUSTOM_OPERATOR_KEY"{print $2}' "${sec_dir}/.env.production")"
assert_eq "gen-secrets preserves existing APP_KEY on rerun" "${second_app_key}" "${first_app_key}"
assert_eq "gen-secrets preserves unknown custom key" "${custom_val}" "keep_me"

# (e) SAN certificate generation
cert_root="${TMP_ROOT}/cert-test"
mkdir -p "${cert_root}"
generate_san_certificate "${cert_root}" "panel.acme.io" 0 >/dev/null
san_text="$(openssl x509 -in "${cert_root}/docker/certs/server.crt" -noout -ext subjectAltName)"
assert_true "SAN cert includes DNS:panel.acme.io" grep -q "DNS:panel.acme.io" <<<"${san_text}"

# (f) Preflight aggregates multiple failures
mock_bin="${TMP_ROOT}/mock-bin"
mkdir -p "${mock_bin}"
cat > "${mock_bin}/docker" <<'EOF'
#!/usr/bin/env bash
case "$1" in
    info) exit 0 ;;
    version) echo "23.0.1" ;;
    compose) echo "2.18.0" ;;
    ps) echo "ognivo-backend-dev" ;;
    volume) echo "ognivo_db_data" ;;
    *) exit 0 ;;
esac
EOF
chmod +x "${mock_bin}/docker"
set +e
preflight_out="$(PATH="${mock_bin}:${PATH}" SKIP_ROOT_CHECK=1 run_preflight "${TMP_ROOT}/pf-empty" "https://github.com/ognivo-io/ognivo.git" "1.0.0-alpha.2" 2>&1)"
preflight_rc=$?
set -e
assert_true "preflight exits non-zero on failures" test "${preflight_rc}" -ne 0
assert_true "preflight reports docker version error" grep -q "Docker Engine 24.0+" <<<"${preflight_out}"
assert_true "preflight reports compose version error" grep -q "Docker Compose 2.20+" <<<"${preflight_out}"
assert_true "preflight reports dev container running" grep -q "Development containers are running" <<<"${preflight_out}"
assert_true "preflight reports pre-wizard tag" grep -q "predates the Setup Wizard" <<<"${preflight_out}"

# (g) Health-wait timeout dumps logs and exits non-zero
cat > "${mock_bin}/docker" <<'EOF'
#!/usr/bin/env bash
case "$1" in
    inspect) echo "starting" ;;
    ps) echo "ognivo-backend starting" ;;
    logs) echo "sample backend log" ;;
    *) exit 0 ;;
esac
EOF
chmod +x "${mock_bin}/docker"
set +e
timeout_out="$(PATH="${mock_bin}:${PATH}" wait_for_stack_health 1 2>&1)"
timeout_rc=$?
set -e
assert_true "health wait timeout exits non-zero" test "${timeout_rc}" -ne 0
assert_true "health wait timeout dumps logs" grep -q "sample backend log" <<<"${timeout_out}"

# (h) Completed install rerun exits 0 without mutations
done_dir="${TMP_ROOT}/done-install"
mkdir -p "${done_dir}"
printf 'APP_URL=https://panel.acme.io\n' > "${done_dir}/.env.production"
cat > "${mock_bin}/docker" <<'EOF'
#!/usr/bin/env bash
case "$1" in
    ps) echo "ognivo-backend" ;;
    exec) echo "yes" ;;
    *) exit 0 ;;
esac
EOF
chmod +x "${mock_bin}/docker"
PATH="${mock_bin}:${PATH}" TARGET_VERSION="1.0.0-alpha.3" check_already_completed "${done_dir}" >"${TMP_ROOT}/rerun.out"
assert_true "completed rerun reports already installed" grep -q "already installed" "${TMP_ROOT}/rerun.out"

printf '\nSummary: %d passed, %d failed\n' "${PASS_COUNT}" "${FAIL_COUNT}"
[ "${FAIL_COUNT}" -eq 0 ]
