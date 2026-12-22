#!/bin/bash

# To use this script:
# sudo wget -O /usr/local/bin/ept-update https://raw.githubusercontent.com/deforay/ept/master/bin/upgrade.sh && sudo chmod +x /usr/local/bin/ept-update
# sudo ept-update
#
# After each upgrade that updates an instance, ept-update replaces itself with the
# upgrade.sh it just deployed, so the wget above is needed only once.
#
# Options:
#   -p PATH   Specify the EPT installation path (e.g., -p /var/www/ept)
#   -A        Auto-detect and update ALL EPT installations in /var/www
#   -i        Interactive instance selection (use with -A to pick specific instances)
#   -s        Skip Ubuntu system updates
#   -b        Skip backup prompts
#   --fpm     Move this server from mod_php to PHP-FPM before the upgrade.
#             Every site Apache serves is tested before and after the switch;
#             if any of them stops working, Apache goes back to mod_php and
#             the upgrade carries on there. Without --fpm the server keeps how
#             it runs PHP now.
#   --php VERSION
#             Move this server to PHP VERSION (8.4 or 8.5) before the upgrade.
#             It is the whole server: every site Apache serves moves with it.
#             The sites are tested after the move. If they stop working, the
#             server goes back to the PHP it ran, and the upgrade carries on
#             there. Without --php a server on 8.4 or 8.5 keeps its PHP.
#
# Examples:
#   sudo ept-update                      # Interactive single instance
#   sudo ept-update -p /var/www/ept      # Specific path
#   sudo ept-update -A                   # Update all instances in /var/www
#   sudo ept-update -A -i                # Detect instances, pick which to update
#   sudo ept-update -A -s -b             # Non-interactive, update all instances
#   sudo ept-update --php 8.5            # Move the server to PHP 8.5, then update
#
# MySQL admin access is found without asking when possible: the password saved
# in root's ~/.my.cnf, socket auth, root in application.ini, or debian.cnf.
# Otherwise the script asks once on the terminal and saves the answer. To
# supply it up front: sudo MYSQL_ROOT_PASSWORD='...' ept-update -A

# Check if running as root
if [ "$EUID" -ne 0 ]; then
    echo "Need admin privileges for this script. Run sudo -s before running this script or run this script with sudo"
    exit 1
fi

# Load shared-functions.sh: refresh from GitHub when we can, otherwise fall back
# to a local copy. Never download straight onto the cached file -- wget -O
# truncates the target before it fetches, so a network failure would destroy the
# only working copy we have.
SHARED_FN_PATH="/usr/local/lib/ept/shared-functions.sh"
SHARED_FN_URL="https://raw.githubusercontent.com/deforay/ept/master/bin/shared-functions.sh"
EPT_UPDATE_URL="https://raw.githubusercontent.com/deforay/ept/master/bin/upgrade.sh"

mkdir -p "$(dirname "$SHARED_FN_PATH")"

# A usable copy is non-empty, parses as bash, and defines the functions we call.
shared_fn_is_valid() {
    local file="$1"
    [ -s "$file" ] || return 1
    # Every helper this script calls, apart from the ones it checks for with
    # declare -F first. A copy that lacks one would stop the upgrade part way.
    local fn
    for fn in print log_action error_handling prepare_system download_file verify_checksum \
        spinner capture_commit_sha set_permissions restart_service configure_php_ini \
        ensure_php_min_version ensure_composer ensure_opcache ensure_nodejs install_npm_packages \
        ensure_mysql_running use_sury_repo is_valid_application_path to_absolute_path setup_cron \
        resolve_mysql_admin mysql_admin_run ensure_gum ui_interactive ui_unattended \
        ask_yes_no ask_text ask_multi; do
        grep -q "^${fn}()" "$file" || return 1
    done
    bash -n "$file" 2>/dev/null
}

# Candidate local copies, best first: the checkout this script was run from, the
# current directory, then any EPT install on the box.
shared_fn_local_candidates() {
    local self_dir=""
    if [ -n "${BASH_SOURCE[0]:-}" ] && [ -f "${BASH_SOURCE[0]}" ]; then
        self_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
        echo "$self_dir/shared-functions.sh"
    fi
    echo "$PWD/bin/shared-functions.sh"
    echo "$PWD/shared-functions.sh"
    local dir
    for dir in /var/www/*/bin/shared-functions.sh; do
        [ -f "$dir" ] && echo "$dir"
    done
}

shared_fn_tmp="$(mktemp)"
if wget -q --https-only --max-redirect=0 -T 15 -t 2 -O "$shared_fn_tmp" "$SHARED_FN_URL" && shared_fn_is_valid "$shared_fn_tmp"; then
    cat "$shared_fn_tmp" >"$SHARED_FN_PATH"
    chmod +x "$SHARED_FN_PATH"
    echo "Downloaded shared-functions.sh."
else
    echo "Could not download shared-functions.sh -- looking for a local copy."
    shared_fn_source=""
    if shared_fn_is_valid "$SHARED_FN_PATH"; then
        shared_fn_source="$SHARED_FN_PATH"
    else
        while read -r candidate; do
            if shared_fn_is_valid "$candidate"; then
                shared_fn_source="$candidate"
                break
            fi
        done < <(shared_fn_local_candidates)
    fi

    if [ -z "$shared_fn_source" ]; then
        echo "No usable shared-functions.sh found. Cannot proceed."
        rm -f "$shared_fn_tmp"
        exit 1
    fi

    if [ "$shared_fn_source" != "$SHARED_FN_PATH" ]; then
        cat "$shared_fn_source" >"$SHARED_FN_PATH"
        chmod +x "$SHARED_FN_PATH"
    fi
    echo "Using local shared-functions.sh from $shared_fn_source"
fi
rm -f "$shared_fn_tmp"

# Source the shared functions
# shellcheck disable=SC1090
source "$SHARED_FN_PATH"

# Belt-and-suspenders: whatever happens — normal completion, an ERR-trap abort, or
# an explicit early exit — make sure MySQL is running before we leave. The MySQL
# config rewrite restarts the server and can occasionally leave it down (a bad/
# removed option, OOM, or a package upgrade restarting it badly), and ePT is
# useless without the DB. ensure_mysql_running is a no-op when MySQL is already up.
on_exit_restore_mysql() {
    local rc=$?
    trap - EXIT ERR
    ensure_mysql_running "/etc/mysql/mysql.conf.d/mysqld.cnf" || true
    exit "$rc"
}
trap on_exit_restore_mysql EXIT

prepare_system

# gum draws the menus and input boxes. Without it the questions are plain text.
# A cron-triggered upgrade has no terminal, so nothing is installed or asked.
ensure_gum || true

DEFAULT_EPT_PATH="/var/www/ept"

# Semver-ish compare using sort -V: version_ge A B  => true if A >= B
version_ge() {
    [ "$(printf '%s\n' "$2" "$1" | sort -V | head -n1)" = "$2" ]
}

resolve_ept_path() {
    local provided="$1"
    if [ -n "$provided" ]; then
        echo "$(to_absolute_path "$provided")"
        return 0
    else
        echo "$DEFAULT_EPT_PATH"
    fi
}

# Detect all valid EPT installations in a directory
detect_ept_installations() {
    local search_dir="${1:-/var/www}"
    local found_paths=()

    for dir in "$search_dir"/*/; do
        [ -d "$dir" ] || continue
        # Remove trailing slash for cleaner paths
        dir="${dir%/}"
        if is_valid_application_path "$dir"; then
            found_paths+=("$dir")
        fi
    done

    # Guard against the empty-array case: `printf '%s\n'` with no arguments
    # still emits a single blank line, which mapfile would read as one empty
    # path — making the caller think it found 1 installation when there are 0.
    if [ ${#found_paths[@]} -gt 0 ]; then
        printf '%s\n' "${found_paths[@]}"
    fi
}

# Initialize flags
skip_ubuntu_updates=false
skip_backup=false
auto_detect=false
interactive_select=false
ept_path=""
declare -a ept_paths=()

log_file="/tmp/ept-upgrade-$(date +'%Y%m%d-%H%M%S').log"

# A shared-functions.sh from before PHP-FPM support (an offline run can fall
# back to one) has no reload_php_fpm. Under PHP-FPM, with
# opcache.validate_timestamps=0, the new code is served only after a reload,
# so a minimal one is defined here: the php-fpm services Apache hands PHP to,
# and nothing under mod_php.
if ! declare -F reload_php_fpm >/dev/null; then
    reload_php_fpm() {
        local conf unit sock rc=0
        for conf in /etc/apache2/mods-enabled/php*.load; do
            [ -e "$conf" ] && return 0
        done
        for unit in $( {
            for conf in /etc/apache2/conf-enabled/php*-fpm.conf; do
                [ -e "$conf" ] && basename "$conf" .conf
            done
            grep -hiE '^[[:space:]]*(sethandler|proxypass|proxypassmatch)[[:space:]].*unix:(/var)?/run/php/php[0-9.]*-?fpm\.sock([|"[:space:]\]|$)' \
                /etc/apache2/sites-enabled/*.conf 2>/dev/null |
                sed -nE 's#.*unix:((/var)?/run/php/php[0-9.]*-?fpm\.sock)([|"[:space:]\].*)?$#\1#p' |
                while read -r sock; do
                    basename "$(readlink -f "$sock" 2>/dev/null || echo "$sock")" .sock | grep -E '^php[0-9]+\.[0-9]+-fpm$'
                done
        } | sort -u || true ); do
            systemctl reload "$unit" 2>/dev/null || systemctl restart "$unit" 2>/dev/null || {
                echo "Could not reload ${unit}. Run: sudo systemctl restart ${unit}"
                rc=1
            }
        done
        return "$rc"
    }
fi

# --fpm and --php are long options, so they are taken out before getopts
# reads the rest.
move_to_fpm=false
requested_php_version=""
declare -a _short_args=()
while [ $# -gt 0 ]; do
    case "$1" in
        --fpm)
            move_to_fpm=true
            shift
            ;;
        --php | --php=*)
            if [ "$1" = "--php" ]; then
                if [ $# -lt 2 ]; then
                    echo "Error: --php needs a version, for example: --php 8.5" >&2
                    exit 2
                fi
                requested_php_version="$2"
                shift 2
            else
                requested_php_version="${1#--php=}"
                shift
            fi
            if [[ ! "$requested_php_version" =~ ^8\.[45]$ ]]; then
                echo "Error: --php takes 8.4 or 8.5 (got '${requested_php_version}')." >&2
                exit 2
            fi
            ;;
        *)
            _short_args+=("$1")
            shift
            ;;
    esac
done
set -- "${_short_args[@]}"

# The PHP branch the php command runs, such as 8.5. -n skips php.ini, so a
# startup warning cannot end up in the answer.
running_php_branch() {
    php -n -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;' 2>/dev/null || true
}

# Parse command-line options
while getopts ":sbAip:" opt; do
    case $opt in
        s) skip_ubuntu_updates=true ;;
        b) skip_backup=true ;;
        A) auto_detect=true ;;
        i) interactive_select=true ;;
        p) ept_path="$OPTARG" ;;
        *) : ;; # ignore
    esac
done

# Error trap
trap 'error_handling "${BASH_COMMAND}" "$LINENO" "$?"' ERR

# Save the current trap settings
current_trap=$(trap -p ERR)

# Disable the error trap temporarily
trap - ERR

# Handle path resolution based on mode
if [ "$auto_detect" = true ]; then
    # Warn if -p was also specified
    if [ -n "$ept_path" ]; then
        print warning "-A flag specified, ignoring -p ${ept_path}"
    fi
    # Auto-detect mode: scan /var/www for all valid installations
    print info "Scanning /var/www for EPT installations..."
    mapfile -t detected_paths < <(detect_ept_installations /var/www)

    if [ ${#detected_paths[@]} -eq 0 ]; then
        print error "No valid EPT installations found in /var/www"
        log_action "Auto-detect found no valid installations"
        exit 1
    fi

    print info "Found ${#detected_paths[@]} installation(s)."

    if [ "$interactive_select" = true ]; then
        # Interactive mode: let user pick which instances to update
        mapfile -t ept_paths < <(ask_multi "Which installations should be updated?" "${detected_paths[@]}")
        if [ ${#ept_paths[@]} -eq 0 ]; then
            print error "No valid instances selected"
            exit 1
        fi
    else
        # Non-interactive: use all detected instances
        ept_paths=("${detected_paths[@]}")
    fi

    print info "Will update ${#ept_paths[@]} instance(s):"
    for p in "${ept_paths[@]}"; do
        print info "  - $p"
    done
    log_action "Selected ${#ept_paths[@]} installations for update: ${ept_paths[*]}"
elif [ -n "$ept_path" ]; then
    # Single path provided via -p flag
    ept_path="$(resolve_ept_path "$ept_path")"
    if ! is_valid_application_path "$ept_path"; then
        print error "The specified path does not appear to be a valid EPT installation. Please check the path and try again."
        log_action "Invalid EPT path specified: $ept_path"
        exit 1
    fi
    ept_paths=("$ept_path")
    print info "EPT path is set to ${ept_path}"
    log_action "EPT path is set to ${ept_path}"
else
    # Interactive prompt for path (existing behavior)
    # No terminal (cron, a web-triggered upgrade): ask_text takes the default.
    ask_text ept_path "$DEFAULT_EPT_PATH" "Installation folder to update" "" "$DEFAULT_EPT_PATH"
    ept_path="$(resolve_ept_path "$ept_path")"
    if ! is_valid_application_path "$ept_path"; then
        print error "The specified path does not appear to be a valid EPT installation. Please check the path and try again."
        log_action "Invalid EPT path specified: $ept_path"
        exit 1
    fi
    ept_paths=("$ept_path")
    print info "EPT path is set to ${ept_path}"
    log_action "EPT path is set to ${ept_path}"
fi

# For single-instance mode, set ept_path for backward compatibility with existing code
if [ ${#ept_paths[@]} -eq 1 ]; then
    ept_path="${ept_paths[0]}"
fi

# Restore the previous error trap
eval "$current_trap"

# Check for MySQL
if ! command -v mysql &>/dev/null; then
    print error "MySQL is not installed. Please first run the setup script."
    log_action "MySQL is not installed. Please first run the setup script."
    exit 1
fi

MYSQL_CONFIG_FILE="/etc/mysql/mysql.conf.d/mysqld.cnf"
backup_timestamp=$(date +%Y%m%d%H%M%S)
# Calculate total system memory in MB
total_mem_kb=$(grep MemTotal /proc/meminfo | awk '{print $2}')
total_mem_mb=$((total_mem_kb / 1024))
total_mem_gb=$((total_mem_mb / 1024))

# InnoDB buffer pool size, in MB, for a machine with this much RAM.
#
# These are not dedicated database servers: Apache, PHP and often several ePT
# instances share the machine. So innodb_dedicated_server (about 75% of RAM) is
# never used. The pool takes half the RAM and leaves at least 1536 MB, or 35%,
# to the rest. Leaving 1024 MB gave a 2 GB machine a 943 MB pool, and the
# kernel then killed mysqld when the instances' cron jobs ran together. These
# are the InteLIS rules.
mysql_buffer_pool_mb() {
    local total_mb="$1" pool reserve max instances
    pool=$((total_mb * 50 / 100))
    reserve=$((total_mb * 35 / 100))
    if [ "$reserve" -lt 1536 ]; then reserve=1536; fi
    max=$((total_mb - reserve))
    if [ "$pool" -gt "$max" ]; then pool=$max; fi
    # MySQL rounds the pool up to a whole number of 128 MB chunks per buffer
    # pool instance, which would eat into the reserve. Round down first.
    instances="$(mysql_buffer_pool_instances "$pool")"
    pool=$((pool / (128 * instances) * 128 * instances))
    # Never below MySQL's own default of 128 MB.
    if [ "$pool" -lt 128 ]; then pool=128; fi
    echo "$pool"
}

# Buffer pool instances for a pool of this many MB: one per GB at most, as a
# power of two, and no more than 8, MySQL 8's own default for a pool of 1 GB
# or more. MySQL uses one instance for a pool under 1 GB whatever is set.
mysql_buffer_pool_instances() {
    local pool_mb="$1" instances=1
    while [ $((instances * 2 * 1024)) -le "$pool_mb" ] && [ "$instances" -lt 8 ]; do
        instances=$((instances * 2))
    done
    echo "$instances"
}

buffer_pool_mb="$(mysql_buffer_pool_mb "$total_mem_mb")"
buffer_pool_size="${buffer_pool_mb}M"
buffer_pool_instances="$(mysql_buffer_pool_instances "$buffer_pool_mb")"

# Calculate other memory-related settings
if [ $total_mem_gb -lt 8 ]; then
    join_buffer="1M"
    sort_buffer="2M"
    read_rnd_buffer="2M"
    read_buffer="1M"
    tmp_table="32M"
    max_heap="32M"
    log_file_size="256M"
    log_buffer="8M"
elif [ $total_mem_gb -lt 16 ]; then
    join_buffer="2M"
    sort_buffer="2M"
    read_rnd_buffer="4M"
    read_buffer="1M"
    tmp_table="64M"
    max_heap="64M"
    log_file_size="512M"
    log_buffer="16M"
elif [ $total_mem_gb -lt 32 ]; then
    join_buffer="4M"
    sort_buffer="4M"
    read_rnd_buffer="8M"
    read_buffer="2M"
    tmp_table="128M"
    max_heap="128M"
    log_file_size="1G"
    log_buffer="32M"
else
    join_buffer="8M"
    sort_buffer="8M"
    read_rnd_buffer="16M"
    read_buffer="4M"
    tmp_table="256M"
    max_heap="256M"
    log_file_size="2G"
    log_buffer="64M"
fi

# Calculate max connections (floor 100, cap at 1000). total_mem_gb rounds down,
# so a box under 1 GB gets 0, which MySQL raises to its minimum of 1.
max_connections=$((total_mem_gb * 100))
[ $max_connections -lt 100 ] && max_connections=100
[ $max_connections -gt 1000 ] && max_connections=1000

# Detect SSD for io_capacity
if [ -d "/sys/block" ]; then
    ssd_detected=false
    for device in /sys/block/*/queue/rotational; do
        if [ -e "$device" ] && [ "$(cat "$device")" = "0" ]; then
            ssd_detected=true
            break
        fi
    done
    if $ssd_detected; then io_capacity=2000; else io_capacity=500; fi
else
    io_capacity=1000
fi

# Create directory for slow query logs
mkdir -p /var/log/mysql
touch /var/log/mysql/mysql-slow.log
chown mysql:mysql /var/log/mysql/mysql-slow.log

# Detect MySQL version (avoid grep -P)
mysql_version=$(mysql -V | awk '{for(i=1;i<=NF;i++) if ($i ~ /^[0-9]+\.[0-9]+(\.[0-9]+)?$/) {print $i; exit}}' | cut -d. -f1-2)
print info "MySQL version detected: ${mysql_version}"

# Detect server/client flavor + version
ver_out="$(mysql -V 2>/dev/null || true)"
is_mariadb=false
echo "$ver_out" | grep -qi 'mariadb' && is_mariadb=true

# First numeric group like 8.0.39 or 10.11.6 → keep major.minor (e.g., 8.0 or 10.11)
ver_num="$(printf '%s\n' "$ver_out" | grep -oE '[0-9]+(\.[0-9]+)+' | head -1 || echo '0.0')"
mysql_version="$(awk -F. '{printf "%d.%d\n",$1,$2}' <<<"$ver_num" 2>/dev/null || echo '0.0')"

print info "MySQL version detected: ${mysql_version} (MariaDB: $is_mariadb)"

# Collation: only MySQL 8.0+ supports utf8mb4_0900_ai_ci; MariaDB does not
if ! $is_mariadb && version_ge "$mysql_version" "8.0"; then
    mysql_collation="utf8mb4_0900_ai_ci"
    print info "Using MySQL 8.0+ optimized collation: utf8mb4_0900_ai_ci"
else
    mysql_collation="utf8mb4_unicode_ci"
    print info "Using utf8mb4_unicode_ci collation"
fi

# Desired MySQL settings
declare -A mysql_settings=(
    ["sql_mode"]=""
    ["innodb_strict_mode"]="0"
    ["character-set-server"]="utf8mb4"
    ["collation-server"]="${mysql_collation}"
    ["max_connect_errors"]="10000"
    ["innodb_buffer_pool_size"]="${buffer_pool_size}"
    ["innodb_file_per_table"]="1"
    ["innodb_flush_method"]="O_DIRECT"
    ["innodb_log_file_size"]="${log_file_size}"
    ["innodb_log_buffer_size"]="${log_buffer}"
    ["innodb_flush_log_at_trx_commit"]="2"
    ["innodb_io_capacity"]="${io_capacity}"
    ["join_buffer_size"]="${join_buffer}"
    ["sort_buffer_size"]="${sort_buffer}"
    ["read_rnd_buffer_size"]="${read_rnd_buffer}"
    ["read_buffer_size"]="${read_buffer}"
    ["tmp_table_size"]="${tmp_table}"
    ["max_heap_table_size"]="${max_heap}"
    ["max_connections"]="${max_connections}"
    ["thread_cache_size"]="16"
    ["slow_query_log"]="1"
    ["slow_query_log_file"]="/var/log/mysql/mysql-slow.log"
    ["long_query_time"]="2"
)

# default_authentication_plugin was deprecated in MySQL 8.0.34 and REMOVED in 8.4.
# Leaving it in the config makes mysqld on 8.4+ refuse to start ("unknown variable"),
# a common reason MySQL "goes away" after an upgrade. This is a MySQL-only variable,
# so we only manage it on MySQL: set it on < 8.4, and on 8.4+ scrub any stale entry
# left by an earlier run so it can't keep mysqld down. MariaDB is left untouched.
if ! $is_mariadb && version_ge "$mysql_version" "8.4"; then
    if grep -qE "^[[:space:]]*default_authentication_plugin[[:space:]]*=" "$MYSQL_CONFIG_FILE"; then
        sed -i "/^[[:space:]]*default_authentication_plugin[[:space:]]*=.*/s/^/#/" "$MYSQL_CONFIG_FILE"
        print info "Commented out removed option 'default_authentication_plugin' (MySQL ${mysql_version})"
    fi
else
    mysql_settings["default_authentication_plugin"]="mysql_native_password"
fi

# Version-specific
if $is_mariadb || ! version_ge "$mysql_version" "8.0"; then
    mysql_settings["query_cache_type"]="0"
    mysql_settings["query_cache_size"]="0"
    # The pool was rounded for this many instances: see mysql_buffer_pool_mb.
    mysql_settings["innodb_buffer_pool_instances"]="${buffer_pool_instances}"
    mysql_settings["innodb_read_io_threads"]="8"
    mysql_settings["innodb_write_io_threads"]="8"
else
    # Do NOT enable innodb_dedicated_server: it assumes the whole box is the DB
    # server and sizes the buffer pool to ~75% of RAM, which OOM-kills mysqld on
    # these shared LAMP boxes. We size innodb_buffer_pool_size explicitly instead,
    # so scrub any innodb_dedicated_server left by an earlier run (otherwise it
    # overrides our explicit sizing and keeps over-allocating).
    if grep -qE "^[[:space:]]*innodb_dedicated_server[[:space:]]*=" "$MYSQL_CONFIG_FILE"; then
        sed -i "/^[[:space:]]*innodb_dedicated_server[[:space:]]*=.*/s/^/#/" "$MYSQL_CONFIG_FILE"
        print info "Disabled innodb_dedicated_server (sizing buffer pool explicitly to avoid OOM)"
    fi
    mysql_settings["innodb_buffer_pool_instances"]="${buffer_pool_instances}"
    mysql_settings["innodb_read_io_threads"]="16"
    mysql_settings["innodb_write_io_threads"]="16"
    mysql_settings["innodb_adaptive_hash_index"]="1"
    mysql_settings["performance_schema"]="1"
    mysql_settings["performance_schema_max_table_instances"]="1000"
fi

print info "RAM detected: ${total_mem_gb}GB - Configuring MySQL with buffer pool: ${buffer_pool_size}"

changes_needed=false
for setting in "${!mysql_settings[@]}"; do
    if ! grep -qE "^[[:space:]]*$setting[[:space:]]*=[[:space:]]*${mysql_settings[$setting]}[[:space:]]*$" "$MYSQL_CONFIG_FILE"; then
        changes_needed=true
        break
    fi
done

if [ "$changes_needed" = true ]; then
    print info "Changes needed. Backing up and updating MySQL config..."
    cp "$MYSQL_CONFIG_FILE" "${MYSQL_CONFIG_FILE}.bak.${backup_timestamp}"

    for setting in "${!mysql_settings[@]}"; do
        if ! grep -qE "^[[:space:]]*$setting[[:space:]]*=[[:space:]]*${mysql_settings[$setting]}[[:space:]]*$" "$MYSQL_CONFIG_FILE"; then
            if grep -qE "^[[:space:]]*$setting[[:space:]]*=" "$MYSQL_CONFIG_FILE"; then
                sed -i "/^[[:space:]]*$setting[[:space:]]*=.*/s/^/#/" "$MYSQL_CONFIG_FILE"
            fi
            echo "$setting = ${mysql_settings[$setting]}" >>"$MYSQL_CONFIG_FILE"
        fi
    done

    print info "Restarting MySQL service to apply changes..."
    restart_service mysql || {
        print error "Failed to restart MySQL. Restoring backup and exiting..."
        mv "${MYSQL_CONFIG_FILE}.bak.${backup_timestamp}" "$MYSQL_CONFIG_FILE"
        restart_service mysql
        exit 1
    }

    print success "MySQL configuration updated successfully."
else
    print success "MySQL configuration already correct. No changes needed."
fi

# --- Prune old MySQL config backups, but KEEP the most recent one ---
# The newest backup is retained so the end-of-run recovery (ensure_mysql_running)
# can restore a known-good config if MySQL disappears later in the run (e.g. an
# apt upgrade restarts it into a bad state).
mysql_cnf_dir="$(dirname "$MYSQL_CONFIG_FILE")"
mysql_cnf_base="$(basename "$MYSQL_CONFIG_FILE")"
newest_cnf_bak="$(ls -1t "${mysql_cnf_dir}/${mysql_cnf_base}".bak.* 2>/dev/null | head -1)"
if [ -n "$newest_cnf_bak" ]; then
    find "$mysql_cnf_dir" -maxdepth 1 -type f -name "${mysql_cnf_base}.bak.*" \
        ! -name "$(basename "$newest_cnf_bak")" -exec rm -f {} \;
    print info "Pruned old MySQL config backups; kept newest for recovery: $(basename "$newest_cnf_bak")"
else
    print info "No MySQL config backups to prune."
fi

print info "Applying SET PERSIST sql_mode='' to override MySQL defaults..."

# Find MySQL admin access (shared-functions.sh). It asks at most once per box
# and only when nothing on the box already grants access.
mysql_admin_ok=false
mysql_admin_inis=()
for p in "${ept_paths[@]}"; do
    mysql_admin_inis+=("${p}/application/configs/application.ini")
done

if resolve_mysql_admin "${mysql_admin_inis[@]}"; then
    mysql_admin_ok=true
    persist_result=$(mysql_admin_run mysql -e "SET PERSIST sql_mode = '';" 2>&1)
    persist_status=$?
    if [ $persist_status -eq 0 ]; then
        print success "Successfully persisted sql_mode=''"
        log_action "Applied SET PERSIST sql_mode = '';"
    else
        print warning "SET PERSIST failed: $persist_result"
        log_action "SET PERSIST sql_mode failed: $persist_result"
    fi
else
    print warning "No MySQL admin access found. Skipping SET PERSIST. mysqld.cnf still sets sql_mode. Set MYSQL_ROOT_PASSWORD to enable it."
    log_action "SET PERSIST sql_mode skipped: no MySQL admin access"
fi

chmod 644 "$MYSQL_CONFIG_FILE"

# Check for Apache
if ! command -v apache2ctl &>/dev/null; then
    print error "Apache is not installed. Please first run the setup script."
    log_action "Apache is not installed. Please first run the setup script."
    exit 1
fi

# Check for PHP
if ! command -v php &>/dev/null; then
    print error "PHP is not installed. Please first run the setup script."
    log_action "PHP is not installed. Please first run the setup script."
    exit 1
fi

# A server on a PHP older than 8.4 moves to 8.5, the version new machines get.
php_version=$(php -v | head -n 1 | grep -oE 'PHP [0-9]+\.[0-9]+' | awk '{print $2}')
desired_php_version="8.5"
ubuntu_release="$(lsb_release -rs 2>/dev/null || echo 0)"
# Never downgrade on its own. A server already on PHP 8.4 or later keeps its
# version unless --php asks for another.
if [ -n "$requested_php_version" ]; then
    desired_php_version="$requested_php_version"
elif [[ -n "${php_version}" ]] && dpkg --compare-versions "${php_version}" ge "8.4"; then
    desired_php_version="${php_version}"
fi

# Download and install switch-php script
download_file "/usr/local/bin/switch-php" "https://raw.githubusercontent.com/deforay/utility-scripts/master/php/switch-php"
chmod u+x /usr/local/bin/switch-php

# --php asks for the whole server, so Apache's PHP counts as well as the php
# command: the two can be on different branches. A failed move goes back to
# the branch Apache ran, which is what the sites were working on.
apache_php_branches() {
    local load
    {
        for load in /etc/apache2/mods-enabled/php*.load; do
            [ -e "$load" ] || continue
            basename "$load" .load | sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)$/\1/p'
        done
        for load in /etc/apache2/conf-enabled/php*-fpm.conf; do
            [ -e "$load" ] || continue
            basename "$load" .conf | sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)-fpm$/\1/p'
        done
        # Sockets a site names itself, such as /run/php/php8.4-fpm.sock.
        # The shared helper also follows the unversioned php-fpm.sock link.
        if declare -F php_fpm_site_branches >/dev/null; then
            php_fpm_site_branches
        else
            grep -hiE '^[[:space:]]*(sethandler|proxypass|proxypassmatch)[[:space:]].*unix:(/var)?/run/php/php[0-9]+\.[0-9]+-fpm\.sock' \
                /etc/apache2/sites-enabled/*.conf 2>/dev/null |
                sed -nE 's#.*unix:(/var)?/run/php/php([0-9]+\.[0-9]+)-fpm\.sock.*#\2#p'
        fi
    } | sort -u
}
# The server runs the version asked for when the php command and every PHP
# Apache runs are on it, Apache runs a PHP at all, and Apache is running.
server_runs_php() {
    systemctl is-active --quiet apache2 &&
        [ "$(running_php_branch)" = "$1" ] &&
        [ -n "$(apache_php_branches)" ] &&
        ! apache_php_branches | grep -qvx "$1"
}
# A site that names its own PHP-FPM socket keeps that PHP whatever
# switch-php does, because switch-php does not read the sites. Such a server
# cannot be moved as a whole, so --php leaves it alone.
if [ -n "$requested_php_version" ] &&
    grep -qiE '^[[:space:]]*(sethandler|proxypass|proxypassmatch)[[:space:]].*unix:[^|"[:space:]]+\|fcgi://' /etc/apache2/sites-enabled/*.conf 2>/dev/null; then
    print warning "The sites on this server name their own PHP-FPM sockets, so --php cannot move them. Change those sites by hand. The upgrade carries on as it does without --php."
    log_action "--php ${requested_php_version} skipped: sites name their own PHP-FPM sockets"
    requested_php_version=""
    desired_php_version="8.5"
    if [[ -n "${php_version}" ]] && dpkg --compare-versions "${php_version}" ge "8.4"; then
        desired_php_version="${php_version}"
    fi
fi
# The PHP that switch-php itself sets for Apache: the enabled mod_php, else
# the enabled php<ver>-fpm conf. Sockets the sites name are not switch-php's
# and are never the branch to go back to.
previous_php_version="${php_version}"
web_php_version="$(for f in /etc/apache2/mods-enabled/php*.load /etc/apache2/conf-enabled/php*-fpm.conf; do
    [ -e "$f" ] && basename "$f" | sed -nE 's/^php([0-9]+\.[0-9]+)(\.load|-fpm\.conf)$/\1/p'
done | head -n 1)"
if [ -n "$requested_php_version" ] && [ -n "$web_php_version" ]; then
    previous_php_version="${web_php_version}"
fi

if [ -n "$requested_php_version" ] && ! server_runs_php "${desired_php_version}"; then
    # --php was asked for. A failed move goes back to the PHP the sites ran
    # and the upgrade carries on there. Under PHP-FPM, switch-php goes back by
    # itself when the sites fail. Under mod_php it only warns, and it stops
    # with an error when Apache does not restart, after the php command has
    # already moved. The previous PHP is still installed, so both cases are
    # switched back here.
    if [ "${previous_php_version}" = "${php_version}" ]; then
        print info "Current PHP version is ${php_version}. Switching to PHP ${desired_php_version}."
    else
        print info "The php command runs PHP ${php_version} and Apache runs PHP ${previous_php_version}. Switching the server to PHP ${desired_php_version}."
    fi
    switch_log="$(mktemp)"
    # No pipefail here, so the pipeline's status is tee's and the ERR trap
    # stays quiet. switch-php's own status is read from PIPESTATUS.
    switch-php "${desired_php_version}" 2>&1 | tee "$switch_log"
    switch_rc=${PIPESTATUS[0]}
    if { ! declare -F php_web_handler >/dev/null || [ "$(php_web_handler)" != "fpm" ]; } &&
        [ "${previous_php_version}" != "${desired_php_version}" ] &&
        { [ "$switch_rc" -ne 0 ] || grep -q 'PHP verification: FAILED' "$switch_log"; }; then
        print warning "The sites did not run PHP ${desired_php_version}. Going back to PHP ${previous_php_version}."
        log_action "--php ${desired_php_version}: switch failed or sites failed the test page; going back to ${previous_php_version}"
        switch-php "${previous_php_version}" || true
    fi
    rm -f "$switch_log"
    if server_runs_php "${desired_php_version}"; then
        print success "The server now runs PHP ${desired_php_version}."
        log_action "Switched PHP ${previous_php_version} -> ${desired_php_version}"
    else
        if ! systemctl is-active --quiet apache2; then
            print error "Apache is not running. Check: sudo systemctl status apache2"
            log_action "Apache not running after the PHP switch"
        fi
        desired_php_version="$(running_php_branch)"
        if [[ ! "$desired_php_version" =~ ^8\.[45]$ ]]; then
            print error "The server runs PHP ${desired_php_version:-unknown}, which ePT does not support. Check the messages above."
            exit 1
        fi
        print warning "The server does not run PHP ${requested_php_version}: the php command is ${desired_php_version}, and Apache runs $(apache_php_branches | paste -sd, - | sed 's/,/, /g' | grep . || echo 'no PHP'). The upgrade carries on with PHP ${desired_php_version}."
        log_action "--php switch failed; server runs ${desired_php_version}"
    fi
elif [[ "${php_version}" != "${desired_php_version}" ]]; then
    print info "Current PHP version is ${php_version}. Switching to PHP ${desired_php_version}."
    switch-php ${desired_php_version}
    if [ $? -ne 0 ]; then
        print error "Failed to switch to PHP ${desired_php_version}. Please check your setup."
        exit 1
    fi
else
    print success "PHP version is already ${desired_php_version}."
fi

# --fpm: move Apache to PHP-FPM. This covers every site on the server, not
# only ePT, so switch-php tests each site before and after and goes back to
# mod_php when one fails. The upgrade then carries on in whichever mode
# Apache runs. Without --fpm nothing here runs, and switch-php above kept the
# mode the server already had.
if [ "$move_to_fpm" = true ]; then
    if ! declare -F php_web_handler >/dev/null || ! declare -F switch_php_supports_fpm >/dev/null; then
        print error "shared-functions.sh is out of date, so the server cannot be moved to PHP-FPM. Apache stays on mod_php."
    elif [ "$(php_web_handler)" = "fpm" ]; then
        print success "Apache already runs PHP through PHP-FPM."
    elif ! switch_php_supports_fpm; then
        print error "The switch-php on this server cannot move Apache to PHP-FPM. Apache stays on mod_php."
        log_action "--fpm skipped: switch-php lacks the FPM switch"
    else
        print header "Moving Apache to PHP-FPM"
        if switch-php "${desired_php_version}" --fpm; then
            print success "Apache now runs PHP ${desired_php_version} through PHP-FPM."
            log_action "Moved Apache to PHP-FPM ${desired_php_version}"
        else
            print warning "Apache could not move to PHP-FPM and runs PHP as $(php_web_handler). The messages above say which site failed. The upgrade carries on."
            log_action "--fpm failed; Apache runs PHP as $(php_web_handler)"
        fi
    fi
fi

# switch-php only checks major.minor. Bring the patch release up to the floor.
# PHP 8.5 from the PHP PPA needs 8.5.12. Ubuntu 26.04's own 8.5.4 carries the fix and
# keeps the default floor (see constants.php).
php_floor="${EPT_MIN_PHP_VERSION}"
if [[ "${desired_php_version}" == "8.5" ]] && dpkg --compare-versions "$ubuntu_release" lt "26.04"; then
    php_floor="8.5.12"
fi
if ! ensure_php_min_version "$php_floor"; then
    log_action "PHP is below the minimum supported version. Upgrade aborted."
    exit 1
fi


# Ensure OPCache is installed and enabled
ensure_opcache

# Ensure Composer is installed
ensure_composer

# An older Composer than the PHP it runs on prints deprecation notices in every
# step and can fail newer package flows. Keep it current, but never let a
# failed self-update stop the upgrade. Composer's own rollback copies are kept.
# It runs from /, because an older Composer runs code from the vendor/ folder
# of the project it starts in, and an instance folder belongs to www-data.
print info "Updating Composer if a newer version is available..."
if (cd / && COMPOSER_ALLOW_SUPERUSER=1 composer self-update --stable); then
    print success "Composer is up to date."
else
    print warning "Composer self-update failed. Continuing with the existing Composer version."
fi

php_version="${desired_php_version}"
configure_php_ini "${php_version}"


# --- Apache: reload it, and know that it survived ---
#
# "systemctl reload apache2" reports success as soon as the signal is sent.
# When the Apache package was updated and the old process kept running, that
# process loads the new modules, dies, and every site on the server goes down
# with the reload still reported as a success.

# True when the running Apache is from a package that has since been replaced.
apache_is_stale() {
    local pid
    pid="$(systemctl show apache2 -p MainPID --value 2>/dev/null)" || return 1
    [ -n "$pid" ] && [ "$pid" != "0" ] || return 1
    case "$(readlink "/proc/${pid}/exe" 2>/dev/null)" in
        *" (deleted)") return 0 ;;
    esac
    return 1
}

# True when apache2 stays active for two seconds. A reload that kills it does
# so just after systemctl returns.
apache_stays_up() {
    local i
    for i in 1 2 3 4; do
        systemctl is-active --quiet apache2 || return 1
        sleep 0.5
    done
    systemctl is-active --quiet apache2
}

# Reload Apache, or restart it when a reload is not enough. Returns 0 only when
# the service is running afterwards. A broken config is never applied: Apache
# keeps running on the config it has.
reload_apache() {
    local i stray_stopped=false
    if ! apache2ctl -t; then
        print error "The Apache config has an error, so Apache was not reloaded. Fix the error shown above, then run: sudo systemctl reload apache2"
        log_action "Apache not reloaded: config test failed"
        return 1
    fi
    if systemctl is-active --quiet apache2; then
        if apache_is_stale; then
            print info "Apache was updated. Restarting it to run the new version..."
            log_action "Apache runs a replaced binary; restarting instead of reloading"
        elif systemctl reload apache2 && apache_stays_up; then
            log_action "Apache reloaded"
            return 0
        else
            print warning "Apache did not survive the reload. Restarting it..."
            log_action "Apache reload failed; restarting"
        fi
    else
        print warning "The Apache service is not running. Starting it..."
        log_action "apache2 service not active; starting it"
    fi
    # An Apache started outside systemd holds port 80, and the service cannot
    # start beside it.
    if ! systemctl is-active --quiet apache2 && apache2ctl -k stop >/dev/null 2>&1; then
        stray_stopped=true
        for i in 1 2 3 4 5 6 7 8 9 10; do
            [ -e /run/apache2/apache2.pid ] || break
            sleep 0.5
        done
    fi
    if systemctl restart apache2 && apache_stays_up; then
        print success "Apache is running."
        log_action "Apache restarted"
        return 0
    fi
    # The service cannot start, but the Apache stopped above was serving the
    # sites. Put it back, and still report the problem.
    if [ "$stray_stopped" = true ] && apache2ctl -k start >/dev/null 2>&1; then
        print error "The Apache service does not start, so Apache was started without it. It may not come back after a reboot. See: sudo systemctl status apache2"
        log_action "apache2 service could not be started; Apache started outside systemd again"
        return 1
    fi
    print error "Apache is not running, so the sites on this server are down. See: sudo systemctl status apache2"
    log_action "Apache could not be started"
    return 1
}

# The address of the site Apache serves from <public folder>, as
# "scheme host port ip". HTTPS wins when there is both, because the plain site
# is then usually only a redirect. Prints nothing when no enabled site has
# that folder. Usage: apache_site_for <public folder> [sites-enabled folder]
apache_site_for() {
    local root dir="${2:-/etc/apache2/sites-enabled}" scheme host port ip docroot
    root="$(readlink -f "$1" 2>/dev/null)" || root="$1"
    cat "$dir"/*.conf 2>/dev/null | awk '
        function clean(v) { gsub(/["\r]/, "", v); return v }
        { key = tolower($1) }
        key ~ /^<virtualhost/ {
            addr = $2; sub(/>.*/, "", addr); name = ""; alias = ""; doc = ""; ssl = 0
            port = addr; sub(/^.*:/, "", port); if (port !~ /^[0-9]+$/) port = 80
            ip = addr; sub(/:[0-9*]+$/, "", ip)
            if (ip !~ /^[0-9.]+$/ && ip !~ /^\[[0-9a-fA-F:.]+\]$/) ip = "127.0.0.1"
            if (ip == "0.0.0.0") ip = "127.0.0.1"
            if (ip == "[::]") ip = "[::1]"
            next
        }
        key == "servername" { name = clean($2); sub(/^[a-z]+:\/\//, "", name); sub(/:.*/, "", name) }
        key == "serveralias" && alias == "" { for (n = 2; n <= NF && alias == ""; n++) if ($n !~ /[*?]/) alias = clean($n) }
        key == "documentroot" { doc = clean($2) }
        key == "sslengine" && tolower($2) == "on" { ssl = 1 }
        key ~ /^<\/virtualhost/ && doc != "" {
            https = (ssl || port == 443)
            if (name == "") name = alias
            print (https ? "https" : "http"), (name == "" ? "localhost" : name), port, ip, doc
        }' | LC_ALL=C sort -r | while read -r scheme host port ip docroot; do
        docroot="$(readlink -f "$docroot" 2>/dev/null || printf '%s' "$docroot")"
        if [ "$docroot" = "$root" ]; then
            printf '%s %s %s %s\n' "$scheme" "$host" "$port" "$ip"
            break
        fi
    done
}

# Ask this server's own Apache for the site's home page. Prints
# "<status> <url>", with status 000 when nothing answered, or nothing when the
# instance has no enabled site. Returns 1 only for a site that is down: no
# answer, or a server error (5xx). A redirect or an "access denied" page is
# still an answer. Usage: check_site <instance folder>
check_site() {
    local site scheme host port ip url code="000" try addr addrs
    site="$(apache_site_for "$1/public")"
    [ -n "$site" ] || return 0
    read -r scheme host port ip <<<"$site"
    url="${scheme}://${host}"
    case "${scheme}:${port}" in http:80 | https:443) ;; *) url="${url}:${port}" ;; esac
    # Apache may listen on one address of the server only ("Listen 10.0.0.5:80").
    addrs="$ip"
    if [ "$ip" = "127.0.0.1" ]; then
        addrs="$ip $(hostname -I 2>/dev/null | tr ' ' '\n' | grep -E '^[0-9.]+$' | head -n 5 | tr '\n' ' ')"
    fi
    # The first page after an upgrade rebuilds the caches, so a slow or failed
    # answer gets another try. -k: only whether the site answers matters here.
    for try in 1 2 3 4 5; do
        for addr in $addrs; do
            code="$(curl -sk -o /dev/null --connect-timeout 3 -m 20 --noproxy '*' --resolve "${host}:${port}:${addr}" -w '%{http_code}' "${url}/" 2>/dev/null)" || code="000"
            [ "$code" = "000" ] || break
        done
        case "$code" in
            [1-4][0-9][0-9]) printf '%s %s/\n' "$code" "$url"; return 0 ;;
        esac
        [ "$try" = 5 ] || sleep 2
    done
    printf '%s %s/\n' "$code" "$url"
    return 1
}

# Validate Apache config and reload to apply PHP INI changes. When Apache
# cannot run here, the upgrade goes on and the last step tries it again.
if apache2ctl -t; then
    grep -q '^ServerName localhost$' /etc/apache2/conf-available/servername.conf 2>/dev/null || \
        { echo 'ServerName localhost' >/etc/apache2/conf-available/servername.conf && a2enconf -q servername; }
    reload_apache || true
    # PHP-FPM reads php.ini only when it starts or reloads.
    reload_php_fpm || true
else
    print warning "apache2 config test failed; NOT reloading. Please fix and reload manually."
fi

# Check for Composer
if ! command -v composer &>/dev/null; then
    echo "Composer is not installed. Please first run the setup script."
    log_action "Composer is not installed. Please first run the setup script."
    exit 1
fi

print success "All system checks passed. Continuing with the update..."

# Ensure Node.js is installed (for Chart.js server-side rendering)
ensure_nodejs

# Update Ubuntu Packages
if [ "$skip_ubuntu_updates" = false ]; then
    print header "Updating Ubuntu packages"
    export DEBIAN_FRONTEND=noninteractive
    export NEEDRESTART_SUSPEND=1

    apt_noprompt=(-o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold")

    # PHP and Apache come from packages.sury.org. The ondrej Launchpad PPAs are frozen,
    # and ondrej/apache2 has no Ubuntu 26.04 build, which breaks every apt-get update.
    use_sury_repo php
    use_sury_repo apache2

    apt-get update --allow-releaseinfo-change </dev/null
    apt-get "${apt_noprompt[@]}" upgrade -y </dev/null

    print info "Configuring any partially installed packages..."
    dpkg --force-confdef --force-confold --configure -a </dev/null
fi

# Clean up
export DEBIAN_FRONTEND=noninteractive
apt-get -y autoremove </dev/null

if [ "$skip_ubuntu_updates" = false ]; then
    print info "Installing basic packages..."
    apt-get "${apt_noprompt[@]}" install -y build-essential software-properties-common gnupg apt-transport-https ca-certificates lsb-release wget vim zip unzip curl acl snapd rsync git gdebi net-tools sed mawk magic-wormhole openssh-server mosh gettext </dev/null
fi

# SSH service enable/start
if ! systemctl is-enabled ssh >/dev/null 2>&1; then
    print info "Enabling SSH service..."
    systemctl enable ssh
else
    print success "SSH service is already enabled."
fi

if ! systemctl is-active ssh >/dev/null 2>&1; then
    print info "Starting SSH service..."
    systemctl start ssh
else
    print success "SSH service is already running."
fi

log_action "Ubuntu packages updated/installed."

# Set initial log permissions for all instances
for p in "${ept_paths[@]}"; do
    set_permissions "$p/logs" "full"
done

# Function to list databases and get the database list. The query runs on its
# own first: inside mapfile's process substitution its failure was invisible,
# and an empty list then "backed up" nothing and reported success.
get_databases() {
    local out
    databases=()
    print info "Fetching available databases..."
    if ! out="$(mysql_admin_run mysql -Ne "SHOW DATABASES;")"; then
        print error "Could not list the databases."
        return 1
    fi
    mapfile -t databases < <(printf '%s\n' "$out" | grep -Ev '^(information_schema|mysql|performance_schema|sys|phpmyadmin)$' || true)
    if [ ${#databases[@]} -eq 0 ]; then
        print error "MySQL lists no databases to back up."
        return 1
    fi
}

# Function to back up selected databases
backup_database() {
    local IFS=$'\n'
    local db_list=("${databases[@]}")
    local timestamp=$(date +%Y%m%d-%H%M%S)
    local failed=0
    for i in "$@"; do
        local db="${db_list[$i]}"
        print info "Backing up database: $db"
        mysql_admin_run mysqldump "$db" | gzip >"${backup_location}/${db}_${timestamp}.sql.gz"
        local dump_status=("${PIPESTATUS[@]}")
        if [[ ${dump_status[0]} -eq 0 && ${dump_status[1]} -eq 0 ]]; then
            print success "Backup of $db completed successfully."
            log_action "Backup of $db completed successfully."
        else
            print error "Failed to backup database: $db"
            log_action "Failed to backup database: $db"
            failed=$((failed + 1))
        fi
    done
    return "$failed"
}

if [ "$skip_backup" = false ]; then
    if [ "$mysql_admin_ok" != true ]; then
        print warning "Skipping database backup: no MySQL admin access."
    elif ask_yes_no "Do you want to backup the database" "no"; then
        ask_text backup_location "/var/ept-backup/db/" "Backup folder" "" "/var/ept-backup/db/"
        backup_location="${backup_location:-/var/ept-backup/db/}"
        if [ ! -d "$backup_location" ]; then
            print info "Backup directory does not exist. Creating it now..."
            mkdir -p "$backup_location" || { print error "Failed to create backup directory."; exit 1; }
        fi
        cd "$backup_location" || exit
        db_backup_ok=false
        if get_databases; then
            mapfile -t selected_databases < <(ask_multi "Which databases should be backed up?" "${databases[@]}")
            selected_indexes=()
            for selected in "${selected_databases[@]}"; do
                for i in "${!databases[@]}"; do
                    if [ "${databases[$i]}" = "$selected" ]; then
                        selected_indexes+=("$i")
                    fi
                done
            done
            if ((${#selected_indexes[@]})) && backup_database "${selected_indexes[@]}"; then
                db_backup_ok=true
            fi
        fi
        if $db_backup_ok; then
            log_action "Database backup completed."
        else
            # The operator asked for a backup and did not get one. Going on
            # is their call, not the script's. With nobody to ask, it stops.
            log_action "Database backup failed or incomplete."
            if ! ask_yes_no "The database backup did not complete. Continue the upgrade without it?" "no"; then
                print info "Stopped before the upgrade. Nothing was updated."
                exit 1
            fi
        fi
    else
        print info "Skipping database backup as per user request."
        log_action "Skipping database backup as per user request."
    fi

    # Ask the user if they want to backup the EPT folder(s)
    backup_prompt="Do you want to backup the EPT folder before updating?"
    if [ ${#ept_paths[@]} -gt 1 ]; then
        backup_prompt="Do you want to backup all ${#ept_paths[@]} EPT folders before updating?"
    fi

    if ask_yes_no "$backup_prompt" "no"; then
        timestamp=$(date +%Y%m%d-%H%M%S)
        for p in "${ept_paths[@]}"; do
            folder_name=$(basename "$p")
            backup_folder="/var/ept-backup/www/${folder_name}-backup-$timestamp"
            print info "Backing up $p..."
            mkdir -p "${backup_folder}"
            rsync -a --delete --exclude "public/temporary/" --inplace --whole-file --info=progress2 "$p/" "${backup_folder}/" &
            rsync_pid=$!
            spinner "${rsync_pid}"
            log_action "EPT folder $p backed up to ${backup_folder}"
        done
    else
        print info "Skipping EPT folder backup as per user request."
        log_action "Skipping EPT folder backup as per user request."
    fi
fi

# Track which instances were updated for summary
declare -a updated_instances=()
# The commit each instance moved from and to, for the summary.
declare -A instance_commit_change=()
declare -a failed_instances=()

# Function to upgrade a single instance
upgrade_instance() {
    local ept_path="$1"
    local instance_num="$2"
    local total_instances="$3"
    local src_dir="$4"

    print header "Upgrading instance ${instance_num}/${total_instances}: ${ept_path}"
    log_action "Starting upgrade for instance: ${ept_path}"

    # The commit this instance runs, read before the new files land. VERSION.txt
    # is stamped from the source mirror and copied into every instance.
    local old_sha="" new_sha="" version_link=0
    # The first line is checked before Bash reads it, because Bash drops NUL
    # bytes and could join two half hashes into one.
    [ -f "${ept_path}/VERSION.txt" ] && old_sha=$(head -n1 "${ept_path}/VERSION.txt" | sed 's/\r$//' | LC_ALL=C grep -axE '[0-9a-f]{40}' || true)
    [ -f "${src_dir}/VERSION.txt" ] && new_sha=$(head -n1 "${src_dir}/VERSION.txt" | sed 's/\r$//' | LC_ALL=C grep -axE '[0-9a-f]{40}' || true)
    # A symlinked VERSION.txt is the operator's. The copy skips it, so it does
    # not say which commit the instance runs.
    if [ -L "${ept_path}/VERSION.txt" ]; then
        version_link=1
        old_sha=""
        new_sha=""
    fi
    # Only a full commit hash counts. Anything else in the file is not shown.
    [[ "$old_sha" =~ ^[0-9a-f]{40}$ ]] || old_sha=""
    [[ "$new_sha" =~ ^[0-9a-f]{40}$ ]] || new_sha=""

    # Remove old run-once directory
    [ -d "${ept_path}/run-once" ] && rm -rf "${ept_path}/run-once"

    # Calculate checksums of current composer files for this instance
    local CURRENT_COMPOSER_JSON_CHECKSUM="none"
    local CURRENT_COMPOSER_LOCK_CHECKSUM="none"

    if [ -f "${ept_path}/composer.json" ]; then
        CURRENT_COMPOSER_JSON_CHECKSUM=$(sha256sum "${ept_path}/composer.json" | awk '{print $1}')
    fi
    if [ -f "${ept_path}/composer.lock" ]; then
        CURRENT_COMPOSER_LOCK_CHECKSUM=$(sha256sum "${ept_path}/composer.lock" | awk '{print $1}')
    fi

    # Build symlink exclude list for this instance
    local exclude_file="$(mktemp)"
    local symlinks_found=0
    while IFS= read -r -d '' symlink; do
        local rel="${symlink#"$ept_path/"}"
        printf '%s\n' "$rel" >>"$exclude_file"
        symlinks_found=$((symlinks_found + 1))
    done < <(find "$ept_path" -type l -not -path "*/.*" -print0 2>/dev/null)

    # find skips paths under hidden folders, so name VERSION.txt here too.
    [ "$version_link" = 1 ] && printf '%s\n' "/VERSION.txt" >>"$exclude_file"

    if [ $symlinks_found -gt 0 ]; then
        print info "Preserving $symlinks_found symlinks."
    fi

    # Rsync source tree into this instance. Exclude .git so the mirror's git
    # metadata is never copied into a deployed instance.
    rsync -a --inplace --whole-file --info=progress2 \
        --exclude='.git' --exclude='.git/' \
        --exclude-from="$exclude_file" \
        "$src_dir/" "$ept_path/" &
    local rsync_pid=$!
    spinner "${rsync_pid}"
    wait ${rsync_pid}
    local rsync_status=$?

    rm -f "$exclude_file"

    if [ $rsync_status -ne 0 ]; then
        print error "Error occurred during rsync for $ept_path"
        log_action "Error during rsync operation. Path was: $ept_path"
        return 1
    fi

    # If this run has no commit, the VERSION.txt left from an earlier run names
    # code the instance no longer runs. Remove it so the next upgrade does not
    # report a change from that older commit.
    # A symlinked VERSION.txt is the operator's, so it is left alone.
    if [ -z "$new_sha" ] && [ "$version_link" = 0 ]; then
        rm -f "${ept_path}/VERSION.txt"
    fi

    print success "Files copied to ${ept_path}."
    log_action "Files copied to ${ept_path}."

    # Set proper permissions. vendor/ is left out: the vendor step below swaps
    # it while this pass runs in the background, and chowns it itself.
    set_permissions "${ept_path}" "quick" "async" "vendor vendor.prev"

    # Run Composer Install as www-data
    print info "Running composer operations..."
    cd "${ept_path}" || return 1

    # --global so it writes www-data's own composer config, not ./composer.json.
    # The rsync'd tree is root-owned and the async "quick" ACL pass only covers
    # dirs + *.php, so a project-level write here fails ("composer.json is not
    # writable") on a fresh mirror deploy. process-timeout is a tooling setting,
    # not a project one, so global is the correct home for it anyway.
    sudo -u www-data composer config --global process-timeout 30000 --no-interaction
    sudo -u www-data composer clear-cache --no-interaction

    local NEED_FULL_INSTALL=false

    if [ ! -d "${ept_path}/vendor" ]; then
        NEED_FULL_INSTALL=true
    else
        local NEW_COMPOSER_JSON_CHECKSUM="none"
        local NEW_COMPOSER_LOCK_CHECKSUM="none"

        if [ -f "${ept_path}/composer.json" ]; then
            NEW_COMPOSER_JSON_CHECKSUM=$(sha256sum "${ept_path}/composer.json" 2>/dev/null | awk '{print $1}')
        else
            NEED_FULL_INSTALL=true
        fi

        if [ -f "${ept_path}/composer.lock" ] && [ "$NEED_FULL_INSTALL" = false ]; then
            NEW_COMPOSER_LOCK_CHECKSUM=$(sha256sum "${ept_path}/composer.lock" 2>/dev/null | awk '{print $1}')
        else
            NEED_FULL_INSTALL=true
        fi

        if [ "$NEED_FULL_INSTALL" = false ]; then
            if [ "$CURRENT_COMPOSER_JSON_CHECKSUM" = "none" ] || [ "$CURRENT_COMPOSER_LOCK_CHECKSUM" = "none" ] ||
                [ "$NEW_COMPOSER_JSON_CHECKSUM" = "none" ] || [ "$NEW_COMPOSER_LOCK_CHECKSUM" = "none" ] ||
                [ "$CURRENT_COMPOSER_JSON_CHECKSUM" != "$NEW_COMPOSER_JSON_CHECKSUM" ] ||
                [ "$CURRENT_COMPOSER_LOCK_CHECKSUM" != "$NEW_COMPOSER_LOCK_CHECKSUM" ]; then
                NEED_FULL_INSTALL=true
            fi
        fi
    fi

    # Download and install vendor if needed
    if [ "$NEED_FULL_INSTALL" = true ]; then
        print info "Installing dependencies..."

        local vendor_url="https://github.com/deforay/ept/releases/download/vendor-latest/vendor.tar.gz"
        local vendor_tar="/tmp/ept-vendor.tar.gz"
        if curl --output /dev/null --silent --head --fail "$vendor_url"; then
            # Download once; the /tmp copy is reused across instances in this run.
            if [ ! -f "$vendor_tar" ]; then
                download_file "$vendor_tar" "$vendor_url" "Downloading vendor packages..."
                download_file "${vendor_tar}.sha256" "${vendor_url}.sha256" "Downloading checksum..."
            fi

            # Verify by sha256 hash value (verify_checksum),
            # not `sum -c` -- the release checksum bakes in the name "vendor.tar.gz",
            # which never matches our /tmp/ept-vendor.tar.gz and silently forced a slow
            # full composer install on every upgrade.
            local vendor_checksum=""
            if [ -f "${vendor_tar}.sha256" ]; then
                vendor_checksum="${vendor_tar}.sha256"
            fi

            if [ -n "$vendor_checksum" ] && verify_checksum "$vendor_tar" "$vendor_checksum"; then
                # Unpack into an empty vendor/. Unpacking over the old one keeps files a
                # package dropped between versions, and a stale file can change which code
                # path a library takes (ZipStream v2's Option/Archive.php left beside v3
                # made every Excel export fail on mtbept). The old vendor/ comes back if
                # the unpack fails.
                local vendor_prev="${ept_path}/vendor.prev"
                rm -rf "$vendor_prev"
                if [ -d "${ept_path}/vendor" ] && ! mv "${ept_path}/vendor" "$vendor_prev"; then
                    # Could not set the old vendor/ aside (a mount point, say): unpacking
                    # over it is the old behaviour, and it must not be deleted on failure
                    print warning "Could not move vendor/ aside; unpacking over it."
                    vendor_prev=""
                fi
                tar -xzf "$vendor_tar" -C "${ept_path}" &
                local vendor_tar_pid=$!
                spinner "${vendor_tar_pid}"
                if wait ${vendor_tar_pid}; then
                    [ -n "$vendor_prev" ] && rm -rf "$vendor_prev"
                elif [ -n "$vendor_prev" ] && [ -d "$vendor_prev" ]; then
                    print warning "Unpacking vendor packages failed; restoring the previous vendor/."
                    rm -rf "${ept_path}/vendor"
                    mv "$vendor_prev" "${ept_path}/vendor"
                else
                    print warning "Unpacking vendor packages failed."
                fi

                chown -R www-data:www-data "${ept_path}/vendor" 2>/dev/null || true
                chmod -R 755 "${ept_path}/vendor" 2>/dev/null || true

                sudo -u www-data composer install --no-scripts --no-autoloader --prefer-dist --no-dev --no-interaction
            else
                print warning "Vendor checksum unavailable or mismatched; running full composer install."
                sudo -u www-data composer install --prefer-dist --no-dev --no-interaction
            fi
        else
            sudo -u www-data composer install --prefer-dist --no-dev --no-interaction
        fi
    fi

    sudo -u www-data composer dump-autoload -o --no-interaction
    print success "Composer operations completed."

    # Install npm packages (for Chart.js server-side rendering)
    install_npm_packages "${ept_path}"

    # Database connectivity and migrations
    print info "Checking database connectivity..."
    php "${ept_path}/vendor/bin/db-tools" db:test --all

    # The web app and run-once scripts write application.ini (timezone, domain, email
    # settings), so www-data must be able to write it before post-update runs them.
    # Group access keeps the owner as is.
    app_ini="${ept_path}/application/configs/application.ini"
    if [ -f "$app_ini" ]; then
        chgrp www-data "$app_ini" 2>/dev/null && chmod g+rw "$app_ini" 2>/dev/null ||
            print warning "Could not make ${app_ini} writable by www-data; email settings cannot be saved from the admin page."
    fi

    # Migrations, salt, then run-once scripts (composer post-update)
    print info "Running database migrations and run-once scripts..."
    sudo -u www-data composer post-update

    # Verify migrations actually brought the DB up to the code's version. Migrations
    # can silently fail to fully apply (a bad statement, an aborted run, a drifted
    # schema), leaving the DB behind the code with no obvious signal. Make it loud.
    print info "Verifying database schema version..."
    if version_output=$(sudo -u www-data php "${ept_path}/bin/check-version-sync.php" 2>&1); then
        print success "${version_output}"
    else
        print warning "${version_output}"
        print warning "Database is NOT fully migrated for ${ept_path}. Re-run: (cd ${ept_path} && sudo -u www-data composer migrate) and review the output."
        log_action "Version mismatch after migration for ${ept_path}: ${version_output}"
    fi

    # Run-once scripts ran as the last step of composer post-update above.

    # Make runner script executable (only for first instance)
    if [ "$instance_num" -eq 1 ]; then
        chmod +x "${ept_path}/runner" 2>/dev/null
        for cmd in ept runner; do
            sudo rm -f "/usr/local/bin/${cmd}" 2>/dev/null || true
            sudo ln -s "${ept_path}/runner" "/usr/local/bin/${cmd}" 2>/dev/null
        done

        if [ -L "/usr/local/bin/ept" ]; then
            print success "ept command installed globally (run 'ept' for the menu)"
        fi
    fi

    # Cron job setup
    setup_cron "${ept_path}"

    local change=""
    if [ -n "$old_sha" ] && [ -n "$new_sha" ]; then
        if [ "$old_sha" = "$new_sha" ]; then
            change="at ${new_sha:0:12} (same commit as before)"
            print info "Same commit as before: ${new_sha:0:12}"
        else
            change="${old_sha:0:12} -> ${new_sha:0:12}"
            print success "Updated commit ${old_sha:0:12} -> ${new_sha:0:12}"
            print info "  Compare: https://github.com/deforay/ept/compare/${old_sha}...${new_sha}"
        fi
    elif [ -n "$new_sha" ]; then
        change="now at ${new_sha:0:12} (previous commit not recorded)"
    else
        change="commit unknown"
    fi
    # An instance picked twice keeps the change from its first pass.
    [ -n "${instance_commit_change[$ept_path]:-}" ] || instance_commit_change["${ept_path}"]="$change"
    log_action "Instance ${ept_path} commit change: ${change}"

    print success "Instance ${ept_path} updated successfully."
    log_action "Instance ${ept_path} update complete."

    return 0
}

# Acquire EPT source ONCE (shared across all instances).
#
# A persistent shallow git mirror is updated with DELTA fetches: after the first
# clone, each run transfers only the changed objects (usually tens of KB) instead
# of a ~20 MB tarball every time -- the difference between seconds and half an
# hour on a slow link. Fallbacks: a fresh shallow clone, then the GitHub tarball.
# The mirror is owned by www-data so the deploy rsync lands instance files
# writable by the web user; .git is never rsynced into instances.
print header "Downloading EPT"

REPO_TARBALL_URL="https://codeload.github.com/deforay/ept/tar.gz/refs/heads/master"
REPO_GIT_URL="https://github.com/deforay/ept.git"
EPT_SRC_DIR="${EPT_SRC_DIR:-/usr/local/lib/ept/src}"

# git wall-clock cap (seconds). Generous so a one-time clone survives a slow
# link; git's own low-speed abort kills a truly dead connection sooner.
git_timeout=1800
git_timeout_cmd=""
command -v timeout &>/dev/null && git_timeout_cmd="timeout --kill-after=15 ${git_timeout}"

# git with a wall-clock cap and a low-speed abort so a dead link fails fast
# instead of hanging the whole upgrade.
run_git() {
    # safe.directory='*' lets root operate the www-data-owned mirror without
    # git's "dubious ownership" refusal.
    $git_timeout_cmd git -c safe.directory='*' -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=60 "$@"
}

temp_dir=$(mktemp -d)
ept_src_dir="" # the tree we deploy from, set once acquired

# --- Attempt 1: update the persistent git mirror via delta fetch -------------
if command -v git &>/dev/null && [ -d "$EPT_SRC_DIR/.git" ]; then
    print info "Updating EPT source mirror (delta fetch -- only changed files)..."
    git_log=$(mktemp)
    if run_git -C "$EPT_SRC_DIR" fetch --depth 1 origin master >"$git_log" 2>&1 &&
        git -c safe.directory='*' -C "$EPT_SRC_DIR" reset --hard FETCH_HEAD >>"$git_log" 2>&1 &&
        git -c safe.directory='*' -C "$EPT_SRC_DIR" clean -fd >>"$git_log" 2>&1; then
        # Shallow fetch/reset orphans the previous tip's objects; --prune=now
        # sweeps them now so the mirror doesn't bloat over many upgrade runs.
        git -c safe.directory='*' -C "$EPT_SRC_DIR" gc --prune=now --quiet >>"$git_log" 2>&1 || true
        ept_src_dir="$EPT_SRC_DIR"
        print success "EPT source mirror updated."
    else
        print warning "Delta fetch failed; will re-clone the mirror. Last output:"
        tail -n 15 "$git_log"
        rm -rf "$EPT_SRC_DIR"
    fi
    rm -f "$git_log"
fi

# --- Attempt 2: fresh shallow clone into the mirror --------------------------
if [ -z "$ept_src_dir" ] && command -v git &>/dev/null; then
    print info "Cloning EPT master into source mirror (shallow)..."
    git_log=$(mktemp)
    for attempt in 1 2 3; do
        rm -rf "$EPT_SRC_DIR"
        if run_git clone --depth 1 --single-branch --branch master \
            "$REPO_GIT_URL" "$EPT_SRC_DIR" >"$git_log" 2>&1; then
            ept_src_dir="$EPT_SRC_DIR"
            print success "EPT source cloned (attempt ${attempt}). Future updates will be delta-only."
            break
        fi
        print warning "git clone attempt ${attempt}/3 failed."
        sleep 3
    done
    if [ -z "$ept_src_dir" ]; then
        print warning "git clone failed. Last output:"
        tail -n 20 "$git_log"
    fi
    rm -f "$git_log"
fi

# --- Attempt 3: tarball (last resort; no mirror, so no future deltas) ---------
if [ -z "$ept_src_dir" ]; then
    print info "Falling back to tarball download..."
    if download_file "master.tar.gz" "$REPO_TARBALL_URL" "Downloading EPT package..." &&
        gzip -t master.tar.gz 2>/dev/null &&
        tar -xzf master.tar.gz -C "$temp_dir" 2>/dev/null && [ -d "$temp_dir/ept-master" ]; then
        ept_src_dir="$temp_dir/ept-master"
        print success "EPT source obtained via tarball."
    else
        print warning "Tarball fallback failed."
    fi
    rm -f master.tar.gz
fi

if [ -z "$ept_src_dir" ]; then
    print error "EPT source could not be obtained (mirror, clone, tarball all failed) - aborting"
    log_action "EPT source acquisition failed via all methods - update aborted"
    rm -rf "$temp_dir"
    exit 1
fi

# Stamp the commit SHA into the tree before deployment; .git is excluded from the
# rsync, so VERSION.txt is how a deployed instance knows which commit it is on.
capture_commit_sha "$ept_src_dir"

# Own the source tree as www-data so the deploy rsync (-a preserves owner) lands
# instance files writable by the web user. The mirror is cloned as root, and a
# root-owned composer.json is unwritable by www-data (the composer config error).
chown -R www-data:www-data "$ept_src_dir" 2>/dev/null || true

print success "EPT package ready for deployment to ${#ept_paths[@]} instance(s)."

# Process each instance
total_instances=${#ept_paths[@]}
for i in "${!ept_paths[@]}"; do
    if upgrade_instance "${ept_paths[$i]}" "$((i+1))" "$total_instances" "$ept_src_dir"; then
        updated_instances+=("${ept_paths[$i]}")
    else
        failed_instances+=("${ept_paths[$i]}")
    fi
done

# Cleanup temp files
if [ -d "$temp_dir" ]; then
    rm -rf "$temp_dir"
fi
if [ -f master.tar.gz ]; then
    rm master.tar.gz
fi
if [ -f "/tmp/ept-vendor.tar.gz" ]; then
    rm /tmp/ept-vendor.tar.gz
fi
if [ -f "/tmp/ept-vendor.tar.gz.sha256" ]; then
    rm /tmp/ept-vendor.tar.gz.sha256
fi
if [ -f "/tmp/ept-vendor.tar.gz.md5" ]; then
    rm /tmp/ept-vendor.tar.gz.md5
fi

# Reload Apache, and PHP-FPM where Apache uses it: its OPcache holds the old
# code (opcache.validate_timestamps=0). A failed reload means the update is
# not being served yet, so it is reported as such.
apache_reload_failed=false
if ! reload_apache; then
    apache_reload_failed=true
fi
fpm_reload_failed=false
if ! reload_php_fpm; then
    fpm_reload_failed=true
    log_action "PHP-FPM reload after the update failed"
fi

# An update counts as a success only when the site answers with the new code.
declare -a working_instances=()
declare -a down_instances=()
declare -A instance_site=()
if [ ${#updated_instances[@]} -gt 0 ]; then
    print info "Checking that the updated site(s) answer..."
fi
for p in "${updated_instances[@]}"; do
    # With no Apache, an answer would come from another program on the port.
    if ! systemctl is-active --quiet apache2 && ! pgrep -x apache2 >/dev/null; then
        down_instances+=("$p")
        instance_site[$p]="Apache is not running"
        continue
    fi
    if site_result="$(check_site "$p")"; then
        working_instances+=("$p")
    else
        down_instances+=("$p")
    fi
    if [ -n "$site_result" ]; then
        instance_site[$p]="${site_result#* } answered ${site_result%% *}"
        [ "${site_result%% *}" = "000" ] && instance_site[$p]="${site_result#* } did not answer"
    else
        instance_site[$p]="site not checked: no enabled Apache site uses ${p}/public"
    fi
    log_action "Site check for ${p}: ${instance_site[$p]}"
done

# Print summary
print header "Upgrade Summary"
if [ ${#working_instances[@]} -gt 0 ]; then
    print success "Successfully updated ${#working_instances[@]} instance(s):"
    for p in "${working_instances[@]}"; do
        print info "  ✓ $p  ${instance_commit_change[$p]:-}"
        print info "      ${instance_site[$p]}"
    done
fi
if [ ${#down_instances[@]} -gt 0 ]; then
    print error "Updated, but the site is not working, for ${#down_instances[@]} instance(s):"
    for p in "${down_instances[@]}"; do
        print error "  ✗ $p  ${instance_commit_change[$p]:-}"
        print error "      ${instance_site[$p]}"
    done
    print info "Look for the cause in /var/log/apache2/ and in the logs folder of the instance."
fi
if [ ${#failed_instances[@]} -gt 0 ]; then
    print error "Failed to update ${#failed_instances[@]} instance(s):"
    for p in "${failed_instances[@]}"; do
        print error "  ✗ $p"
    done
fi

if [ "$apache_reload_failed" = true ]; then
    print error "Apache was not reloaded, or is not running. The messages above say what to do."
fi
if [ "$fpm_reload_failed" = true ]; then
    print error "PHP-FPM could not be reloaded, so the sites may still serve the previous code until it restarts. The messages above name the command."
fi

# PHP 8.4 still works, but 8.5 is where new installs go. Said once at the end,
# never acted on: the move is the operator's choice, made with --php 8.5.
if [ "$(running_php_branch)" = "8.4" ]; then
    if [ "$(date +%Y%m%d)" -le 20261231 ]; then
        print info "This server runs PHP 8.4. PHP 8.4 gets bug fixes until 31 December 2026, then security fixes only."
    elif [ "$(date +%Y%m%d)" -le 20281231 ]; then
        print info "This server runs PHP 8.4. PHP 8.4 gets security fixes only, until 31 December 2028."
    else
        print info "This server runs PHP 8.4. PHP 8.4 gets no more fixes since 31 December 2028."
    fi
    print info "  Move this server to PHP 8.5 with: sudo ept-update --php 8.5"
fi

# Replace the installed ept-update with the upgrade.sh of the code just deployed,
# so the command that deploys always matches the app it deploys. setup.sh
# installs it once and nothing else updates it: a copy from before PHP-FPM
# support kept deploying without reloading PHP-FPM, so the sites served the old
# code. Only a working copy that differs is installed. It is written beside the
# target and moved into place, so this run, which bash reads from the old file
# as it goes, finishes on the old copy. The new one runs next time.
# Usage: refresh_installed_ept_update <downloaded upgrade.sh> [installed command]
refresh_installed_ept_update() {
    local src="$1" dest="${2:-/usr/local/bin/ept-update}" tmp
    [ -f "$src" ] && [ -f "$dest" ] || return 0
    # A symlink is an admin's own setup: replacing it with a file would undo it.
    [ -L "$dest" ] && return 0
    cmp -s "$src" "$dest" && return 0
    if ! bash -n "$src" 2>/dev/null; then
        print warning "The deployed ${src} does not parse, so ${dest} was left as it was."
        log_action "Skipped refreshing ${dest}: ${src} does not parse"
        return 0
    fi
    tmp="$(mktemp "${dest}.new.XXXXXX" 2>/dev/null)" || {
        print warning "Could not write beside ${dest}, so it was left as it was."
        return 0
    }
    if cp "$src" "$tmp" && chmod 755 "$tmp" && mv -f "$tmp" "$dest"; then
        print info "Updated ${dest} to the deployed version. It is used from the next run."
        log_action "Refreshed ${dest} from ${src}"
    else
        rm -f "$tmp"
        print warning "Could not update ${dest}, so it was left as it was."
        log_action "Refreshing ${dest} from ${src} failed"
    fi
    return 0
}

# The new copy comes straight from GitHub, like the first install. The source
# mirror and the instances belong to www-data, so a copy taken from them could
# hand a compromised web app a script that root runs next time.
if [ ${#updated_instances[@]} -gt 0 ]; then
    ept_update_new="$(mktemp 2>/dev/null)" || ept_update_new=""
    if [ -n "$ept_update_new" ] && wget -q --https-only --max-redirect=0 -T 15 -t 2 -O "$ept_update_new" "$EPT_UPDATE_URL" &&
        grep -q '^refresh_installed_ept_update()' "$ept_update_new"; then
        refresh_installed_ept_update "$ept_update_new"
    else
        print warning "Could not download the latest ept-update, so the installed one was kept."
        log_action "ept-update self-refresh skipped: download failed"
    fi
    rm -f "$ept_update_new" 2>/dev/null || true
fi

log_action "Upgrade complete. Updated: ${#updated_instances[@]}, Failed: ${#failed_instances[@]}, Site not working: ${#down_instances[@]}"
if [ "$apache_reload_failed" = true ] || [ "$fpm_reload_failed" = true ] || [ ${#down_instances[@]} -gt 0 ] || [ ${#failed_instances[@]} -gt 0 ]; then
    exit 1
fi
