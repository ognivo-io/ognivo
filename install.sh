#!/usr/bin/env bash
set -euo pipefail

# shellcheck disable=SC2034
SCRIPT_VERSION="1.0.0-alpha.3"
MIN_WIZARD_VERSION="1.0.0-alpha.3"

log_info() {
    printf '[ognivo-install] %s\n' "$*"
}

log_error() {
    printf '[ognivo-install] ERROR: %s\n' "$*" >&2
}

has_tty() {
    { : </dev/tty; } 2>/dev/null
}

is_unattended() {
    if [ "${UNATTENDED:-0}" = "1" ] || [ "${ASSUME_YES:-0}" = "1" ]; then
        return 0
    fi
    if ! has_tty; then
        return 0
    fi
    return 1
}

prompt_tty() {
    local prompt_text="$1"
    local default_val="${2:-}"
    local reply=""
    if [ -n "${default_val}" ]; then
        printf '%s [%s]: ' "${prompt_text}" "${default_val}" >/dev/tty
    else
        printf '%s: ' "${prompt_text}" >/dev/tty
    fi
    IFS= read -r reply </dev/tty || true
    if [ -z "${reply}" ]; then
        printf '%s' "${default_val}"
    else
        printf '%s' "${reply}"
    fi
}

semver_lt() {
    local a="$1"
    local b="$2"
    # Strip optional leading 'v'
    a="${a#v}"
    b="${b#v}"
    [ "${a}" = "${b}" ] && return 1

    local a_main="${a%%-*}"
    local b_main="${b%%-*}"
    local a_pre=""
    local b_pre=""
    [ "${a}" != "${a_main}" ] && a_pre="${a#*-}"
    [ "${b}" != "${b_main}" ] && b_pre="${b#*-}"

    local IFS='.'
    read -r a1 a2 a3 <<<"${a_main}"
    read -r b1 b2 b3 <<<"${b_main}"
    a1="${a1:-0}"; a2="${a2:-0}"; a3="${a3:-0}"
    b1="${b1:-0}"; b2="${b2:-0}"; b3="${b3:-0}"

    if [ "${a1}" -ne "${b1}" ]; then [ "${a1}" -lt "${b1}" ]; return; fi
    if [ "${a2}" -ne "${b2}" ]; then [ "${a2}" -lt "${b2}" ]; return; fi
    if [ "${a3}" -ne "${b3}" ]; then [ "${a3}" -lt "${b3}" ]; return; fi

    if [ -z "${a_pre}" ] && [ -n "${b_pre}" ]; then return 1; fi
    if [ -n "${a_pre}" ] && [ -z "${b_pre}" ]; then return 0; fi

    # Simple pre-release comparison (e.g. alpha.1 < alpha.2 < alpha.3)
    local first
    first="$(printf '%s\n%s\n' "${a_pre}" "${b_pre}" | sort -V | head -n 1)"
    [ "${first}" = "${a_pre}" ] && [ "${a_pre}" != "${b_pre}" ]
}

normalize_and_validate_host() {
    local raw="$1"
    local trimmed
    trimmed="$(printf '%s' "${raw}" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//')"

    # Strip scheme if provided
    trimmed="${trimmed#https://}"
    trimmed="${trimmed#http://}"
    trimmed="${trimmed#HTTPS://}"
    trimmed="${trimmed#HTTP://}"
    # Strip single trailing slash
    trimmed="${trimmed%/}"

    if [ -z "${trimmed}" ]; then
        return 1
    fi

    # Reject paths, queries, fragments, userinfo, whitespace, wildcards
    case "${trimmed}" in
        */*|*\?*|*\#*|*@*|*' '*|*$'\t'*|*\**)
            return 1
            ;;
    esac

    # Handle bracketed IPv6 literal (reject [ipv6]:port)
    if [[ "${trimmed}" == \[* ]]; then
        if [[ "${trimmed}" =~ ^\[([0-9a-fA-F:]+)\]$ ]]; then
            trimmed="${BASH_REMATCH[1]}"
        else
            return 1
        fi
    fi

    local lower
    lower="$(printf '%s' "${trimmed}" | tr '[:upper:]' '[:lower:]')"

    # Reject local / placeholder hostnames
    case "${lower}" in
        localhost|*.localhost|ip6-localhost|ip6-loopback|example.com|*.example.com|example.org|*.example.org|example.net|*.example.net)
            return 1
            ;;
    esac

    # Check IPv6 literal
    if [[ "${lower}" == *:* ]]; then
        # Reject loopback/unspecified/link-local IPv6
        case "${lower}" in
            ::1|::|0:0:0:0:0:0:0:1|0:0:0:0:0:0:0:0|fe8*|fe9*|fea*|feb*)
                return 1
                ;;
        esac
        if ! [[ "${lower}" =~ ^[0-9a-f:]+$ ]]; then
            return 1
        fi
        NORM_HOST="${lower}"
        NORM_IS_IP=1
        NORM_IS_IPV6=1
        NORM_ORIGIN="https://[${lower}]"
        NORM_STATEFUL="[${lower}],${lower}"
        return 0
    fi

    # Reject custom ports on hostname/IPv4 (already handled IPv6 above)
    if [[ "${lower}" == *:* ]]; then
        return 1
    fi

    # Check IPv4 literal
    if [[ "${lower}" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})$ ]]; then
        local o1="${BASH_REMATCH[1]}" o2="${BASH_REMATCH[2]}" o3="${BASH_REMATCH[3]}" o4="${BASH_REMATCH[4]}"
        for octet in "${o1}" "${o2}" "${o3}" "${o4}"; do
            if [ "${octet}" -gt 255 ]; then
                return 1
            fi
        done
        if [ "${o1}" -eq 127 ] || [ "${o1}" -eq 0 ]; then
            return 1
        fi
        if [ "${o1}" -eq 169 ] && [ "${o2}" -eq 254 ]; then
            return 1
        fi
        NORM_HOST="${lower}"
        NORM_IS_IP=1
        NORM_IS_IPV6=0
        NORM_ORIGIN="https://${lower}"
        NORM_STATEFUL="${lower}"
        return 0
    fi

    # RFC 1123 hostname validation
    if [ "${#lower}" -gt 253 ]; then
        return 1
    fi
    if ! [[ "${lower}" =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$ ]]; then
        return 1
    fi

    NORM_HOST="${lower}"
    NORM_IS_IP=0
    NORM_IS_IPV6=0
    NORM_ORIGIN="https://${lower}"
    NORM_STATEFUL="${lower}"
    return 0
}

normalize_bool() {
    local val
    val="$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]' | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//')"
    case "${val}" in
        true|1|yes|y) printf 'true' ;;
        false|0|no|n) printf 'false' ;;
        *) return 1 ;;
    esac
}

validate_email() {
    local email="$1"
    if [ -z "${email}" ]; then
        return 1
    fi
    case "${email}" in
        *$'\n'*|*$'\r'*|*' '*|*\"*|*\'*)
            return 1
            ;;
    esac
    [[ "${email}" =~ ^[^@[:space:]]+@[^@[:space:].]+\.[^@[:space:]]+$ ]]
}

validate_locale() {
    case "$1" in
        en|bg) return 0 ;;
        *) return 1 ;;
    esac
}

detect_primary_ip() {
    local ip=""
    if command -v ip >/dev/null 2>&1; then
        ip="$(ip route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); exit}}' || true)"
    fi
    if [ -z "${ip}" ] && command -v hostname >/dev/null 2>&1; then
        ip="$(hostname -I 2>/dev/null | awk '{print $1}' || true)"
    fi
    printf '%s' "${ip}"
}

set_env_key_atomic() {
    local file="$1"
    local key="$2"
    local value="$3"
    local tmp_file
    tmp_file="$(umask 077 && mktemp "${file}.tmp.XXXXXX")"
    chmod 600 "${tmp_file}"

    local found=0
    while IFS= read -r line || [ -n "${line}" ]; do
        if [[ "${line}" == "${key}="* ]] || [[ "${line}" =~ ^#[[:space:]]*${key}= ]]; then
            printf '%s=%s\n' "${key}" "${value}"
            found=1
        else
            printf '%s\n' "${line}"
        fi
    done < "${file}" > "${tmp_file}"

    if [ "${found}" -eq 0 ]; then
        printf '%s=%s\n' "${key}" "${value}" >> "${tmp_file}"
    fi

    chmod 600 "${tmp_file}"
    mv "${tmp_file}" "${file}"
}

read_env_value() {
    local file="$1"
    local key="$2"
    [ -f "${file}" ] || return 0
    awk -F= -v k="${key}" '$1 == k { sub(/^[^=]*=/, ""); print; exit }' "${file}"
}

version_ge() {
    local current="$1"
    local required="$2"
    local first
    first="$(printf '%s\n%s\n' "${required}" "${current}" | sort -V | head -n 1)"
    [ "${first}" = "${required}" ]
}

check_port_free_or_ognivo() {
    local port="$1"
    local install_dir="$2"
    local listeners=""
    if command -v ss >/dev/null 2>&1; then
        listeners="$(ss -H -ltnp "sport = :${port}" 2>/dev/null || true)"
    fi
    [ -z "${listeners}" ] && return 0

    # Allow if resuming in existing INSTALL_DIR and ognivo-nginx is running
    if [ -f "${install_dir}/.env.production" ] && command -v docker >/dev/null 2>&1; then
        if docker ps --format '{{.Names}}' 2>/dev/null | grep -qx 'ognivo-nginx'; then
            return 0
        fi
    fi
    return 1
}

check_already_completed() {
    local install_dir="$1"
    if [ ! -f "${install_dir}/.env.production" ]; then
        return 1
    fi
    if ! command -v docker >/dev/null 2>&1; then
        return 1
    fi
    if ! docker ps --format '{{.Names}}' 2>/dev/null | grep -qx 'ognivo-backend'; then
        return 1
    fi
    local has_admin
    has_admin="$(docker exec ognivo-backend php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $hasRole = Spatie\Permission\Models\Role::where("name", "admin")->where("guard_name", "web")->exists();
        echo ($hasRole && App\Models\User::role("admin")->exists()) ? "yes" : "no";
    ' 2>/dev/null || printf 'no')"

    if [ "${has_admin}" = "yes" ]; then
        local existing_url
        existing_url="$(read_env_value "${install_dir}/.env.production" "APP_URL")"
        log_info "Ognivo is already installed and running (${TARGET_VERSION})."
        if [ -n "${existing_url}" ]; then
            log_info "Panel URL: ${existing_url}"
        fi
        log_info "No changes were made."
        return 0
    fi
    return 1
}

run_preflight() {
    local install_dir="$1"
    local repo_url="$2"
    local target_version="$3"
    local errors=()

    if [ "${EUID}" -ne 0 ] && [ "${SKIP_ROOT_CHECK:-0}" != "1" ]; then
        errors+=("This installer must be run as root (e.g., via sudo bash).")
    fi

    for bin in docker make git openssl curl; do
        if ! command -v "${bin}" >/dev/null 2>&1; then
            errors+=("Required binary '${bin}' is not installed or not in PATH.")
        fi
    done

    if command -v docker >/dev/null 2>&1; then
        if ! docker info >/dev/null 2>&1; then
            errors+=("Docker daemon is not running or not reachable.")
        else
            local docker_ver
            docker_ver="$(docker version --format '{{.Server.Version}}' 2>/dev/null || true)"
            docker_ver="${docker_ver#v}"
            if [ -n "${docker_ver}" ] && ! version_ge "${docker_ver%%-*}" "24.0.0"; then
                errors+=("Docker Engine 24.0+ is required (found ${docker_ver}).")
            fi
        fi

        local compose_ver
        compose_ver="$(docker compose version --short 2>/dev/null || true)"
        compose_ver="${compose_ver#v}"
        if [ -z "${compose_ver}" ]; then
            errors+=("Docker Compose v2 plugin (2.20+) is required.")
        elif ! version_ge "${compose_ver%%-*}" "2.20.0"; then
            errors+=("Docker Compose 2.20+ is required (found ${compose_ver}).")
        fi

        local dev_containers
        dev_containers="$(docker ps --format '{{.Names}}' 2>/dev/null | grep -E '^ognivo-.*-dev$' || true)"
        if [ -n "${dev_containers}" ]; then
            errors+=("Development containers are running (${dev_containers//$'\n'/, }). Stop dev stack before running production installer.")
        fi

        if [ ! -f "${install_dir}/.env.production" ]; then
            if docker volume ls --format '{{.Name}}' 2>/dev/null | grep -qx 'ognivo_db_data'; then
                errors+=("Orphaned Docker volume 'ognivo_db_data' exists without '${install_dir}/.env.production'.")
            fi
        fi
    fi

    if ! check_port_free_or_ognivo 80 "${install_dir}"; then
        errors+=("TCP port 80 is already in use by another process.")
    fi
    if ! check_port_free_or_ognivo 443 "${install_dir}"; then
        errors+=("TCP port 443 is already in use by another process.")
    fi

    if [ -d "${install_dir}" ] && [ -n "$(ls -A "${install_dir}" 2>/dev/null || true)" ]; then
        if [ ! -d "${install_dir}/.git" ]; then
            errors+=("Target directory '${install_dir}' exists and is not empty or a git repository.")
        else
            local dirty
            dirty="$(git -C "${install_dir}" status --porcelain --untracked-files=no 2>/dev/null || true)"
            if [ -n "${dirty}" ]; then
                errors+=("Target directory '${install_dir}' has uncommitted tracked modifications. Clean or move it first.")
            fi
        fi
    fi

    if [ "${target_version}" != "main" ]; then
        if semver_lt "${target_version}" "${MIN_WIZARD_VERSION}"; then
            errors+=("Requested version '${target_version}' predates the Setup Wizard (minimum: ${MIN_WIZARD_VERSION}).")
        elif command -v git >/dev/null 2>&1; then
            if ! git ls-remote --exit-code --tags "${repo_url}" "refs/tags/${target_version}" >/dev/null 2>&1; then
                errors+=("Release tag '${target_version}' was not found on remote '${repo_url}'.")
            fi
        fi
    fi

    if [ "${#errors[@]}" -gt 0 ]; then
        log_error "Preflight checks failed:"
        local e
        for e in "${errors[@]}"; do
            printf '  - %s\n' "${e}" >&2
        done
        return 1
    fi
}

generate_san_certificate() {
    local install_dir="$1"
    local host="$2"
    local is_ip="$3"
    local cert_dir="${install_dir}/docker/certs"
    local cert_file="${cert_dir}/server.crt"
    local key_file="${cert_dir}/server.key"

    if [ -s "${cert_file}" ] && [ -s "${key_file}" ]; then
        log_info "Preserving existing TLS certificate in ${cert_dir}."
        return 0
    fi
    if [ -e "${cert_file}" ] || [ -e "${key_file}" ]; then
        log_error "Partial TLS certificate material found in ${cert_dir}. Provide both server.crt and server.key or remove the partial file."
        return 1
    fi

    mkdir -p "${cert_dir}"
    local san_entry="DNS:${host}"
    if [ "${is_ip}" -eq 1 ]; then
        san_entry="IP:${host}"
    fi

    (
        umask 077
        openssl req -x509 -nodes -days 365 \
            -newkey rsa:2048 \
            -keyout "${key_file}" \
            -out "${cert_file}" \
            -subj "/CN=${host}" \
            -addext "subjectAltName=${san_entry}" >/dev/null 2>&1
    )
    chmod 600 "${key_file}"
    chmod 644 "${cert_file}"
    log_info "Generated 365-day self-signed TLS certificate with SAN (${san_entry})."
}

wait_for_stack_health() {
    local timeout_seconds="${1:-180}"
    local elapsed=0
    local health_checked=(
        ognivo-db
        ognivo-redis
        ognivo-victoriametrics
        ognivo-backend
        ognivo-reverb
        ognivo-frontend
        ognivo-console-proxy
        ognivo-nginx
    )
    local workers=(
        ognivo-queue
        ognivo-queue-heavy
        ognivo-scheduler
        ognivo-incus-events
    )

    log_info "Waiting for stack health (timeout: ${timeout_seconds}s)..."
    while [ "${elapsed}" -lt "${timeout_seconds}" ]; do
        local all_ok=1
        local failed_containers=()
        local c state health

        for c in "${health_checked[@]}"; do
            state="$(docker inspect -f '{{.State.Status}}' "${c}" 2>/dev/null || printf 'missing')"
            health="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "${c}" 2>/dev/null || printf 'missing')"
            if [ "${state}" = "exited" ] || [ "${state}" = "dead" ] || [ "${health}" = "unhealthy" ]; then
                failed_containers+=("${c}")
                all_ok=0
            elif [ "${state}" != "running" ] || [ "${health}" != "healthy" ]; then
                all_ok=0
            fi
        done

        for c in "${workers[@]}"; do
            state="$(docker inspect -f '{{.State.Status}}' "${c}" 2>/dev/null || printf 'missing')"
            if [ "${state}" = "exited" ] || [ "${state}" = "dead" ]; then
                failed_containers+=("${c}")
                all_ok=0
            elif [ "${state}" != "running" ]; then
                all_ok=0
            fi
        done

        if [ "${#failed_containers[@]}" -gt 0 ]; then
            log_error "One or more containers failed during startup: ${failed_containers[*]}"
            docker ps -a --filter name=ognivo- >&2 || true
            for c in "${failed_containers[@]}"; do
                printf '\n--- Logs for %s ---\n' "${c}" >&2
                docker logs --tail 80 "${c}" >&2 || true
            done
            return 1
        fi

        if [ "${all_ok}" -eq 1 ] && curl -kfsS "https://127.0.0.1/up" >/dev/null 2>&1; then
            log_info "All services are healthy and https://127.0.0.1/up responded OK."
            return 0
        fi

        sleep 3
        elapsed=$((elapsed + 3))
    done

    log_error "Timed out after ${timeout_seconds}s waiting for stack health."
    docker ps -a --filter name=ognivo- >&2 || true
    for c in ognivo-backend ognivo-nginx; do
        printf '\n--- Logs for %s ---\n' "${c}" >&2
        docker logs --tail 80 "${c}" >&2 || true
    done
    return 1
}

collect_inputs() {
    local unattended_mode=0
    if is_unattended; then
        unattended_mode=1
    fi

    local errors=()

    # 1. PANEL_HOST
    local raw_host="${PANEL_HOST:-}"
    if [ "${unattended_mode}" -eq 0 ] && [ -z "${raw_host}" ]; then
        local detected_ip
        detected_ip="$(detect_primary_ip)"
        while true; do
            raw_host="$(prompt_tty "Public hostname or IP address of this panel" "${detected_ip}")"
            if normalize_and_validate_host "${raw_host}"; then
                break
            fi
            printf 'Invalid hostname or IP (localhost, loopback, and *.example.com are rejected).\n' >/dev/tty
        done
    else
        if [ -z "${raw_host}" ]; then
            errors+=("PANEL_HOST is required in unattended / non-interactive mode.")
        elif ! normalize_and_validate_host "${raw_host}"; then
            errors+=("PANEL_HOST '${raw_host}' is invalid (localhost, loopback, ports, paths, and *.example.com are rejected).")
        fi
    fi

    # 2. HYPERVISOR_ALLOW_PRIVATE_ENDPOINTS
    local raw_hyp="${HYPERVISOR_ALLOW_PRIVATE_ENDPOINTS:-}"
    if [ "${unattended_mode}" -eq 0 ] && [ -z "${raw_hyp}" ]; then
        raw_hyp="$(prompt_tty "Connect Incus compute nodes on a private / LAN network? (y/N)" "no")"
    fi
    if ! CFG_HYP_PRIVATE="$(normalize_bool "${raw_hyp:-false}")"; then
        errors+=("HYPERVISOR_ALLOW_PRIVATE_ENDPOINTS must be a boolean (true/false/yes/no).")
    fi

    # 3. WEBHOOK_ALLOW_PRIVATE_ENDPOINTS
    local raw_wh="${WEBHOOK_ALLOW_PRIVATE_ENDPOINTS:-}"
    if [ "${unattended_mode}" -eq 0 ] && [ -z "${raw_wh}" ]; then
        raw_wh="$(prompt_tty "Allow outbound webhooks to private / LAN addresses? (y/N)" "no")"
    fi
    if ! CFG_WH_PRIVATE="$(normalize_bool "${raw_wh:-false}")"; then
        errors+=("WEBHOOK_ALLOW_PRIVATE_ENDPOINTS must be a boolean (true/false/yes/no).")
    fi

    # 4. APP_LOCALE
    local raw_locale="${APP_LOCALE:-}"
    if [ "${unattended_mode}" -eq 0 ] && [ -z "${raw_locale}" ]; then
        while true; do
            raw_locale="$(prompt_tty "Default language for emails/background jobs (en or bg)" "en")"
            if validate_locale "${raw_locale}"; then
                break
            fi
            printf 'Please enter en or bg.\n' >/dev/tty
        done
    else
        raw_locale="${raw_locale:-en}"
        if ! validate_locale "${raw_locale}"; then
            errors+=("APP_LOCALE must be 'en' or 'bg' (got '${raw_locale}').")
        fi
    fi
    CFG_LOCALE="${raw_locale}"

    # 5. ADMIN_EMAIL
    local raw_email="${ADMIN_EMAIL:-}"
    if [ "${unattended_mode}" -eq 0 ] && [ -z "${raw_email}" ]; then
        while true; do
            raw_email="$(prompt_tty "Administrator email address")"
            if validate_email "${raw_email}"; then
                break
            fi
            printf 'Please enter a valid email address.\n' >/dev/tty
        done
    else
        if [ -z "${raw_email}" ]; then
            errors+=("ADMIN_EMAIL is required in unattended / non-interactive mode.")
        elif ! validate_email "${raw_email}"; then
            errors+=("ADMIN_EMAIL '${raw_email}' is not a valid email address.")
        fi
    fi
    CFG_ADMIN_EMAIL="${raw_email}"

    # 6. ADMIN_NAME
    local raw_name="${ADMIN_NAME:-}"
    if [ "${unattended_mode}" -eq 0 ] && [ -z "${raw_name}" ]; then
        raw_name="$(prompt_tty "Administrator display name" "Administrator")"
    fi
    CFG_ADMIN_NAME="${raw_name:-Administrator}"
    if [ "${#CFG_ADMIN_NAME}" -gt 255 ]; then
        errors+=("ADMIN_NAME must be 255 characters or fewer.")
    fi

    if [ "${#errors[@]}" -gt 0 ]; then
        log_error "Input validation failed:"
        local e
        for e in "${errors[@]}"; do
            printf '  - %s\n' "${e}" >&2
        done
        return 1
    fi

    if [ "${unattended_mode}" -eq 0 ]; then
        printf '\nInstallation summary:\n' >/dev/tty
        printf '  Directory:                   %s\n' "${INSTALL_DIR}" >/dev/tty
        printf '  Version:                     %s\n' "${TARGET_VERSION}" >/dev/tty
        printf '  Panel URL:                   %s\n' "${NORM_ORIGIN}" >/dev/tty
        printf '  Private Incus endpoints:     %s\n' "${CFG_HYP_PRIVATE}" >/dev/tty
        printf '  Private webhook endpoints:   %s\n' "${CFG_WH_PRIVATE}" >/dev/tty
        printf '  Default locale:              %s\n' "${CFG_LOCALE}" >/dev/tty
        printf '  Administrator:               %s <%s>\n\n' "${CFG_ADMIN_NAME}" "${CFG_ADMIN_EMAIL}" >/dev/tty

        local confirm
        confirm="$(prompt_tty "Proceed with installation? (y/N)" "n")"
        case "$(printf '%s' "${confirm}" | tr '[:upper:]' '[:lower:]')" in
            y|yes) ;;
            *)
                log_info "Installation aborted by user."
                exit 0
                ;;
        esac
    fi
}

main() {
    INSTALL_DIR="${INSTALL_DIR:-/opt/ognivo}"
    REPO_URL="${REPO_URL:-https://github.com/ognivo-io/ognivo.git}"
    TARGET_VERSION="${VERSION:-${SCRIPT_VERSION}}"
    HEALTH_TIMEOUT_SECONDS="${HEALTH_TIMEOUT_SECONDS:-180}"

    NORM_HOST=""
    NORM_IS_IP=0
    NORM_IS_IPV6=0
    NORM_ORIGIN=""
    NORM_STATEFUL=""
    CFG_HYP_PRIVATE="false"
    CFG_WH_PRIVATE="false"
    CFG_LOCALE="en"
    CFG_ADMIN_EMAIL=""
    CFG_ADMIN_NAME="Administrator"

    log_info "Ognivo Production Installer (version: ${TARGET_VERSION})"

    if check_already_completed "${INSTALL_DIR}"; then
        exit 0
    fi

    run_preflight "${INSTALL_DIR}" "${REPO_URL}" "${TARGET_VERSION}"
    collect_inputs

    if [ ! -d "${INSTALL_DIR}/.git" ]; then
        log_info "Cloning Ognivo (${TARGET_VERSION}) into ${INSTALL_DIR}..."
        git clone --branch "${TARGET_VERSION}" --depth 1 "${REPO_URL}" "${INSTALL_DIR}"
    else
        log_info "Updating existing checkout in ${INSTALL_DIR} to ${TARGET_VERSION}..."
        git -C "${INSTALL_DIR}" fetch --tags origin
        git -C "${INSTALL_DIR}" checkout "${TARGET_VERSION}"
    fi

    if [ ! -f "${INSTALL_DIR}/backend/app/Http/Controllers/Api/V1/Admin/SetupWizardController.php" ] \
        || [ ! -f "${INSTALL_DIR}/frontend/src/app/(dashboard)/admin/setup/page.tsx" ]; then
        log_error "Checked-out version '${TARGET_VERSION}' does not include the First-Run Setup Wizard."
        exit 1
    fi

    bash "${INSTALL_DIR}/scripts/gen-secrets.sh" --env production

    local env_file="${INSTALL_DIR}/.env.production"
    set_env_key_atomic "${env_file}" "APP_URL" "${NORM_ORIGIN}"
    set_env_key_atomic "${env_file}" "REVERB_ALLOWED_ORIGINS" "${NORM_ORIGIN}"
    set_env_key_atomic "${env_file}" "CONSOLE_ALLOWED_ORIGINS" "${NORM_ORIGIN}"
    set_env_key_atomic "${env_file}" "SANCTUM_STATEFUL_DOMAINS" "${NORM_STATEFUL}"
    set_env_key_atomic "${env_file}" "HYPERVISOR_ALLOW_PRIVATE_ENDPOINTS" "${CFG_HYP_PRIVATE}"
    set_env_key_atomic "${env_file}" "WEBHOOK_ALLOW_PRIVATE_ENDPOINTS" "${CFG_WH_PRIVATE}"
    set_env_key_atomic "${env_file}" "APP_LOCALE" "${CFG_LOCALE}"
    chmod 600 "${env_file}"

    generate_san_certificate "${INSTALL_DIR}" "${NORM_HOST}" "${NORM_IS_IP}"

    log_info "Building and starting production containers..."
    make -C "${INSTALL_DIR}" build-prod
    make -C "${INSTALL_DIR}" up-prod

    wait_for_stack_health "${HEALTH_TIMEOUT_SECONDS}"

    log_info "Verifying audit subsystem integrity..."
    docker exec ognivo-backend php artisan audit:verify

    log_info "Ensuring initial administrator account exists..."
    docker exec ognivo-backend php artisan admin:create "${CFG_ADMIN_EMAIL}" --name="${CFG_ADMIN_NAME}" --if-none-exists

    printf '\n'
    printf '================================================================\n'
    printf ' Ognivo Installation Completed (%s)\n' "${TARGET_VERSION}"
    printf '================================================================\n'
    printf ' Panel URL: %s\n' "${NORM_ORIGIN}"
    printf ' Next step: Sign in with your administrator credentials to launch\n'
    printf '            the First-Run Setup Wizard (/admin/setup).\n\n'
    printf ' Important backups to keep off-host:\n'
    printf '   - %s/.env.production (APP_KEY, AUDIT_HMAC_KEY, DB passwords)\n' "${INSTALL_DIR}"
    printf '   - %s/docker/certs/\n' "${INSTALL_DIR}"
    printf '   - Docker volume: ognivo_db_data\n'
    printf '================================================================\n'
}

main "$@"
