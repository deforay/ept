#!/bin/bash

# To use this script:
# cd ~;
# wget -O ept-setup.sh https://raw.githubusercontent.com/deforay/ept/master/bin/setup.sh
# sudo chmod u+x ept-setup.sh;
# sudo ./ept-setup.sh;
#
# Options:
#   --fpm | --mod-php   How Apache runs PHP. A new machine gets PHP-FPM unless
#                       --mod-php is given. A machine that already runs PHP
#                       keeps how it runs it, unless --fpm or --mod-php is
#                       given. Switching a machine that serves other sites
#                       covers all of them: each one is tested before and
#                       after, and Apache goes back to mod_php if any of them
#                       stops working.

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

mkdir -p "$(dirname "$SHARED_FN_PATH")"

# A usable copy is non-empty, parses as bash, and defines the functions we call.
shared_fn_is_valid() {
    local file="$1"
    [ -s "$file" ] || return 1
    # Every helper this script calls, apart from the ones it checks for with
    # declare -F first. A copy that lacks one would stop setup part way.
    local fn
    for fn in print log_action error_handling prepare_system check_ubuntu_version \
        download_file verify_checksum spinner capture_commit_sha set_permissions restart_service \
        configure_php_ini ensure_php_min_version ensure_nodejs install_npm_packages setup_cron \
        resolve_mysql_admin mysql_is_up read_mysql_root_cnf_password mysql_root_cnf_path \
        save_mysql_root_cnf ensure_gum ui_interactive ui_unattended ui_steps_total ui_step_next \
        ui_note ui_recap ask_yes_no ask_choice ask_text ask_password \
        normalize_hostname_input is_valid_hostname; do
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

# Nothing is installed before the recap. prepare_system runs after it, so an
# operator who answers No there leaves the machine as it was, apart from gum
# (see below) and a stopped MySQL that the questions start.
# lsb_release may not be installed yet. prepare_system installs it and checks
# the version again after the recap.
if command -v lsb_release >/dev/null 2>&1; then
    check_ubuntu_version "22.04"
fi

log_file="/tmp/ept-setup-$(date +'%Y%m%d-%H%M%S').log"

# Error trap
trap 'error_handling "${BASH_COMMAND}" "$LINENO" "$?"' ERR

# normalize_db_strategy <value>
# Prints rename, use, drop or nothing. Returns 1 for any other value, so a typo
# in --db-strategy stops setup instead of quietly becoming the default.
normalize_db_strategy() {
    case "${1,,}" in
        rename) echo "rename" ;;
        use | keep) echo "use" ;;
        drop) echo "drop" ;;
        "") echo "" ;;
        *) return 1 ;;
    esac
}

# ask_db_strategy <outvar> <db-name>
ask_db_strategy() {
    local __out="$1" db="$2" choice
    ask_choice choice "rename" "What should setup do with the existing '${db}' database?" \
        "rename:Keep a copy, then start fresh:Renamed to ${db}_YYYYMMDD_HHMMSS. Nothing is lost. Safest." \
        "use:Leave it alone and use it:No import. Choose this when reinstalling over live data." \
        "drop:Delete it:The existing data is destroyed permanently."
    case "$choice" in
        rename) print info "Setup keeps a copy of the existing database, then starts fresh." ;;
        use) print info "Setup uses the existing database as it is." ;;
        drop) print warning "Setup deletes the existing database." ;;
    esac
    log_action "DB strategy chosen: ${choice}"
    printf -v "$__out" '%s' "$choice"
}

# import_sql_with_progress <db> <sql-file> [expected-tables]
#
# Loads a .sql, .sql.gz or .zip file into <db>, printing how many tables exist
# so far. Without it, the import is silent for minutes and looks hung.
#
# By default MySQL writes its logs to disk after every statement. init.sql runs
# about 300 table statements, which takes minutes on a slow virtual disk. The
# import turns that off, then restores the old settings. The settings are
# restored on every way out: success, failure, Ctrl-C, a closed ssh session
# (HUP) and kill (TERM). Each setting is restored on its own, so a failure to
# change the second one still restores the first.
import_sql_with_progress() {
    local db="$1" file="$2" total="${3:-}"
    local err pid="" rc start n last_line=0 tty=0 old_flush="" old_sync="" saved_traps
    [ -t 1 ] && tty=1
    err="$(mktemp)" || return 1
    saved_traps="$(trap -p INT TERM HUP EXIT)"

    # Stops the import and its children (cat or gunzip, and mysql), waits for
    # them, then restores the settings. Killing only the subshell would leave
    # mysql writing into the database while the operator starts setup again.
    _import_cleanup() {
        if [ -n "$pid" ]; then
            pkill -TERM -P "$pid" 2>/dev/null
            kill -TERM "$pid" 2>/dev/null
            wait "$pid" 2>/dev/null
            pid=""
        fi
        if [ -n "$old_flush" ]; then
            mysql -e "SET GLOBAL innodb_flush_log_at_trx_commit = ${old_flush}" 2>/dev/null ||
                print warning "Could not restore innodb_flush_log_at_trx_commit=${old_flush}. Restarting MySQL restores it."
            old_flush=""
        fi
        if [ -n "$old_sync" ]; then
            mysql -e "SET GLOBAL sync_binlog = ${old_sync}" 2>/dev/null ||
                print warning "Could not restore sync_binlog=${old_sync}. Restarting MySQL restores it."
            old_sync=""
        fi
    }
    # The handlers are in place before the first setting changes.
    trap '_import_cleanup; rm -f "$err"; trap - INT; kill -INT $$' INT
    trap '_import_cleanup; rm -f "$err"; trap - TERM; kill -TERM $$' TERM
    trap '_import_cleanup; rm -f "$err"; trap - HUP; kill -HUP $$' HUP
    trap '_import_cleanup; rm -f "$err"' EXIT

    # The old value is recorded before the change. Restoring a value that did
    # not change is harmless, and a signal between the two cannot lose it.
    n="$(mysql -Nse "SELECT @@GLOBAL.innodb_flush_log_at_trx_commit" 2>/dev/null || true)"
    if [[ "$n" =~ ^[0-9]+$ ]]; then
        old_flush="$n"
        mysql -e "SET GLOBAL innodb_flush_log_at_trx_commit = 2" 2>/dev/null || true
    fi
    n="$(mysql -Nse "SELECT @@GLOBAL.sync_binlog" 2>/dev/null || true)"
    if [[ "$n" =~ ^[0-9]+$ ]]; then
        old_sync="$n"
        mysql -e "SET GLOBAL sync_binlog = 0" 2>/dev/null || true
    fi

    (
        set -o pipefail
        case "$file" in
            *.gz) gunzip -c "$file" ;;
            *.zip) unzip -p "$file" ;;
            *) cat "$file" ;;
        esac | mysql "$db"
    ) </dev/null >/dev/null 2>"$err" &
    pid=$!

    start=$SECONDS
    while kill -0 "$pid" 2>/dev/null; do
        n="$(mysql -Nse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${db}'" 2>/dev/null || echo "?")"
        if ((tty)); then
            printf '\r   Importing: %s%s tables so far, %ds\033[K' "$n" "${total:+ of ${total}}" $((SECONDS - start))
        elif ((SECONDS - last_line >= 30)); then
            # A log file gets one line every 30 seconds, not a line per poll.
            echo "Importing: ${n}${total:+ of ${total}} tables so far, $((SECONDS - start))s"
            last_line=$SECONDS
        fi
        sleep 2
    done
    rc=0
    wait "$pid" || rc=$?
    pid=""
    ((tty)) && printf '\n'

    _import_cleanup
    trap - INT TERM HUP EXIT
    eval "$saved_traps"

    if ((rc != 0)); then
        print error "The import into '${db}' failed after $((SECONDS - start))s:"
        tail -n 20 "$err"
        rm -f "$err"
        return "$rc"
    fi
    rm -f "$err"
    print success "Imported into '${db}' in $((SECONDS - start))s."
    return 0
}

mysql_exec() { mysql -e "$*"; }

handle_database_setup_and_import() {
    local db_name="$1"
    local sql_file="${2:-}"

    # Detect DB status
    local db_exists db_not_empty
    db_exists=$(mysql -sse "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='${db_name}';")
    db_not_empty=$(mysql -sse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${db_name}';")

    # Helper: move the tables into a dated copy, then start an empty database.
    # Each step is checked, and the original is dropped only once the copy is
    # known to hold every table. MySQL cannot move a table that has triggers
    # into another database, and a view or a routine does not move with the
    # tables. A database that has any of these is refused before anything
    # changes, so nothing is half moved.
    perform_backup_rename() {
        local ts new_db_name rename_sql sep t n_tables n_moved n_left n_other
        local _tables=()
        echo "Backing up and resetting '${db_name}'..."
        log_action "Renaming existing '${db_name}' database to backup and recreating..."

        n_other=$(mysql -Nse "SELECT
                (SELECT COUNT(*) FROM information_schema.views WHERE table_schema='${db_name}')
              + (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='${db_name}')
              + (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema='${db_name}')
              + (SELECT COUNT(*) FROM information_schema.events WHERE event_schema='${db_name}');") || {
            print error "Could not read '${db_name}' from MySQL. Nothing was changed."
            return 1
        }
        if [[ ! "$n_other" =~ ^[0-9]+$ ]] || ((n_other > 0)); then
            print error "'${db_name}' has views, triggers, routines or events. Setup cannot keep a copy of those by renaming."
            print info "Back it up with mysqldump, then run setup again with --db-strategy=drop or --db-strategy=use."
            log_action "Backup rename refused: ${db_name} has ${n_other} views/triggers/routines/events."
            return 1
        fi

        if ! mapfile -t _tables < <(mysql -Nse "SELECT TABLE_NAME FROM information_schema.tables
                                        WHERE table_schema='${db_name}' AND TABLE_TYPE='BASE TABLE';" || echo "__ept_query_failed__") ||
            [[ " ${_tables[*]} " == *" __ept_query_failed__ "* ]]; then
            print error "Could not list the tables in '${db_name}'. Nothing was changed."
            return 1
        fi
        n_tables=${#_tables[@]}

        ts="$(date +%Y%m%d_%H%M%S)"
        new_db_name="${db_name}_${ts}"
        mysql_exec "CREATE DATABASE \`${new_db_name}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;" || {
            print error "Could not create the backup database '${new_db_name}'. Nothing was changed."
            return 1
        }

        if ((n_tables)); then
            rename_sql="RENAME TABLE "
            sep=""
            for t in "${_tables[@]}"; do
                rename_sql+="${sep}\`${db_name}\`.\`${t}\` TO \`${new_db_name}\`.\`${t}\`"
                sep=", "
            done
            # One RENAME TABLE statement is atomic: every table moves, or none.
            # An error from the client does not prove that nothing moved: the
            # rename can succeed and the connection drop before the answer
            # arrives. So the empty copy is removed only once both databases
            # are counted and the original still has every table.
            if ! mysql_exec "SET FOREIGN_KEY_CHECKS=0; ${rename_sql}; SET FOREIGN_KEY_CHECKS=1;"; then
                n_moved=$(mysql -Nse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${new_db_name}';") || n_moved=""
                n_left=$(mysql -Nse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${db_name}';") || n_left=""
                if [[ "$n_moved" == "0" && "$n_left" == "$n_tables" ]]; then
                    mysql_exec "DROP DATABASE IF EXISTS \`${new_db_name}\`;" || true
                    print error "Could not move the tables of '${db_name}' into a copy. '${db_name}' is unchanged."
                else
                    print error "Moving the tables of '${db_name}' into '${new_db_name}' failed part way. Setup stops and deletes neither."
                    print info "'${new_db_name}' has ${n_moved:-?} tables and '${db_name}' has ${n_left:-?}. Check both before you run setup again."
                fi
                log_action "Backup rename failed: moved=${n_moved} left=${n_left} expected=${n_tables}"
                return 1
            fi
        fi

        n_moved=$(mysql -Nse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${new_db_name}';") || n_moved=""
        n_left=$(mysql -Nse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${db_name}';") || n_left=""
        if [[ "$n_moved" != "$n_tables" || "$n_left" != "0" ]]; then
            print error "The copy '${new_db_name}' has ${n_moved:-?} of ${n_tables} tables, and '${db_name}' still has ${n_left:-?}. Setup stops without deleting anything."
            log_action "Backup rename check failed: moved=${n_moved} expected=${n_tables} left=${n_left}"
            return 1
        fi

        mysql_exec "DROP DATABASE \`${db_name}\`;" || return 1
        mysql_exec "CREATE DATABASE \`${db_name}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;" || return 1
        echo "Backup complete: ${new_db_name}"
        log_action "Backup complete: ${new_db_name} (${n_tables} tables)"
    }

    local strategy="$DB_STRATEGY_FLAG"
    if [[ -z "$strategy" && "$db_exists" -eq 1 && "$db_not_empty" -gt 0 ]]; then
        ask_db_strategy strategy "$db_name"
    fi
    echo "Selected strategy: ${strategy:-create}"

    if [[ "$db_exists" -eq 1 && "$db_not_empty" -gt 0 ]]; then
        case "$strategy" in
            drop)
                echo "Dropping existing '${db_name}' database..."
                log_action "Dropping existing '${db_name}' database..."
                mysql_exec "SET FOREIGN_KEY_CHECKS=0; DROP DATABASE IF EXISTS \`${db_name}\`; SET FOREIGN_KEY_CHECKS=1;" || return 1
                mysql_exec "CREATE DATABASE \`${db_name}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;" || return 1
                ;;
            rename)
                perform_backup_rename || return 1
                ;;
            use)
                echo "Using existing '${db_name}' database as-is. Skipping schema import."
                log_action "Using existing ${db_name} database; skipping import."
                return 0
                ;;
            *)
                echo "No database strategy given. Keeping a copy, then starting fresh."
                perform_backup_rename || return 1
                ;;
        esac
    else
        # Ensure DB exists if we got here with empty/non-existent db
        mysql -e "CREATE DATABASE IF NOT EXISTS \`${db_name}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;" || return 1
    fi

    # Import SQL file if provided
    if [[ -n "$sql_file" && -f "$sql_file" ]]; then
        echo "Importing base schema into '${db_name}' from: ${sql_file}"
        import_sql_with_progress "$db_name" "$sql_file" || return 1
        log_action "Database import completed (strategy: ${strategy:-create})."
    elif [[ -f "${ept_path}/sql/init.sql" ]]; then
        echo "No SQL file provided. Using bundled init.sql..."
        # init.sql names the ept database itself. Drop those two lines, so
        # --db-name gets the tables instead of a database called ept.
        local init_copy init_tables
        init_copy="$(mktemp --suffix=.sql)" || return 1
        # A full disk can cut the copy short. Every CREATE TABLE of init.sql
        # must be in it, or the import would run without some tables.
        init_tables="$(grep -c '^CREATE TABLE' "${ept_path}/sql/init.sql")"
        if [[ ! "$init_tables" =~ ^[0-9]+$ ]] || ((init_tables == 0)); then
            print error "${ept_path}/sql/init.sql has no tables. The download may be incomplete. Run setup again."
            return 1
        fi
        if ! sed -e '/^CREATE DATABASE IF NOT EXISTS `ept`/d' -e '/^USE `ept`;/d' "${ept_path}/sql/init.sql" >"$init_copy" ||
            [ "$(grep -c '^CREATE TABLE' "$init_copy")" != "$init_tables" ]; then
            print error "Could not prepare a copy of init.sql in $(dirname "$init_copy"). Is the disk full?"
            rm -f "$init_copy"
            return 1
        fi
        import_sql_with_progress "$db_name" "$init_copy" "$init_tables" || { rm -f "$init_copy"; return 1; }
        rm -f "$init_copy"
        log_action "Database import completed using bundled init.sql (strategy: ${strategy:-create})."
    else
        echo "No SQL file provided and no bundled init.sql found. Database '${db_name}' created empty."
        echo "You can import the base SQL from https://github.com/deforay/ept/releases"
        log_action "Database ${db_name} created empty (no SQL file provided)."
    fi
}


# Initialize variables
ept_sql_file=""
DB_STRATEGY_FLAG=""
ept_db_name="ept"
# --fpm, --mod-php, or empty to let new_install_handler_flag decide.
WEB_HANDLER_FLAG=""

while [[ $# -gt 0 ]]; do
    case "$1" in
        --fpm|--mod-php)
            WEB_HANDLER_FLAG="$1"
            shift
            ;;
        --database=*|--db=*)
            ept_sql_file="${1#*=}"
            shift
            ;;
        --database|--db)
            ept_sql_file="$2"
            shift 2
            ;;
        --db-name=*)
            ept_db_name="${1#*=}"
            shift
            ;;
        --db-name)
            ept_db_name="$2"
            shift 2
            ;;
        --db-strategy=*)
            DB_STRATEGY_FLAG="${1#*=}"
            shift
            ;;
        --db-strategy)
            DB_STRATEGY_FLAG="$2"
            shift 2
            ;;
        *)
            shift
            ;;
    esac
done

# The database name goes into SQL and into application.ini. MySQL allows 64
# characters, and the backup copy adds _YYYYMMDD_HHMMSS (16), so 48 is the most.
if [[ ! "$ept_db_name" =~ ^[A-Za-z0-9_]{1,48}$ ]]; then
    print error "'${ept_db_name}' is not a usable database name."
    print info "Use letters, digits and _ only, up to 48 characters, for example --db-name=ept."
    exit 1
fi

# The flag wins over EPT_DB_STRATEGY. Either one is checked here, before any
# change, so --db-strategy=Use reads as "use" and a typo stops setup.
_strategy_given="${DB_STRATEGY_FLAG:-${EPT_DB_STRATEGY:-}}"
if ! DB_STRATEGY_FLAG="$(normalize_db_strategy "$_strategy_given")"; then
    print error "Unknown database strategy '${_strategy_given}'."
    print info "Use --db-strategy=rename (keep a copy, then start fresh), use (leave it alone) or drop (delete it)."
    exit 1
fi

# Validate the SQL file now. A URL is downloaded after the recap, once the
# download tools are installed.
sql_url=""
if [[ -n "$ept_sql_file" ]]; then
    if [[ "$ept_sql_file" =~ ^https?:// ]]; then
        sql_url="$ept_sql_file"
    else
        if [[ "$ept_sql_file" != /* ]]; then
            ept_sql_file="$(pwd)/$ept_sql_file"
        fi
        if [[ ! -f "$ept_sql_file" ]]; then
            echo "SQL file not found: $ept_sql_file. Please check the path."
            log_action "SQL file not found: $ept_sql_file. Please check the path."
            exit 1
        fi
    fi
fi

# gum draws the menus and input boxes. Without it the questions are plain text.
# It is the one package setup may add before the recap, because the questions
# use it. The flags are checked first, so a typo installs nothing.
gum_was_installed=false
command -v gum >/dev/null 2>&1 && gum_was_installed=true
ensure_gum || true
mysql_was_started=false

# What a stop before the recap leaves behind, for the operator.
_stopped_before_install() {
    local changed=()
    if ! $gum_was_installed && command -v gum >/dev/null 2>&1; then
        changed+=("installed gum for the questions")
    fi
    $mysql_was_started && changed+=("started MySQL")
    if ((${#changed[@]})); then
        print info "Stopped. ePT is not installed. Setup only $(printf '%s' "${changed[0]}")${changed[1]:+ and ${changed[1]}}."
    else
        print info "Stopped. Nothing is installed."
    fi
}

#=============================================================================
# QUESTIONS
#=============================================================================
# Every question is asked here, before anything is installed. Setup then runs
# to the end without stopping, and declining at the recap costs nothing.

# Validator for the install folder, passed to ask_text. A relative path lands
# wherever setup was started, and setup replaces the contents of the folder, so
# a system folder is refused. The check runs on the real folder, after .. and
# symlinks are resolved, so /var/www/../lib is refused as /var/lib. The path
# goes into root's crontab and the Apache config, so it may hold only letters,
# digits and . _ - /. The real folder is left in _validated_install_path.
_validated_install_path=""
_validate_install_path() {
    local candidate="$1"
    _validated_install_path=""
    if [[ "$candidate" != /* ]]; then
        print error "'${candidate}' is not a full path. A full path starts with /"
        print info "To keep the suggested folder, type /var/www/ept or press enter."
        return 1
    fi
    if [[ ! "$candidate" =~ ^/[A-Za-z0-9._/-]+$ ]]; then
        print error "The folder path can hold only letters, digits and . _ - /"
        return 1
    fi
    candidate="$(realpath -m -- "$candidate" 2>/dev/null || true)"
    if [[ ! "$candidate" =~ ^/[A-Za-z0-9._/-]*$ ]]; then
        print error "'${1}' leads to '${candidate}', which holds characters setup cannot use."
        return 1
    fi
    case "$candidate" in
        / | /bin | /boot | /dev | /etc | /home | /lib | /lib64 | /opt | /proc | /root | /run | /sbin | /srv | /sys | /tmp | /usr | /usr/* | /var | /var/www | /var/lib | /var/lib/* | /var/log | /var/log/* | /etc/* | /boot/* | /proc/* | /sys/* | /dev/* | /run/*)
            print error "${candidate} is a system folder or inside one. Setup replaces the contents of the install folder."
            print info "Use a folder of its own, for example /var/www/ept."
            return 1
            ;;
    esac
    [ "$candidate" != "${1%/}" ] && print info "'${1}' is the folder ${candidate}. Setup installs there."
    _validated_install_path="$candidate"
    return 0
}

# Validator for the domain name, passed to ask_text. ask_text hands back what
# was typed, so the cleaned-up name goes in _validated_hostname.
_validated_hostname=""
_validate_domain() {
    local normalized
    normalized="$(normalize_hostname_input "$1")"
    if ! is_valid_hostname "$normalized"; then
        print error "'${1}' is not a valid domain name."
        print info "Type a name such as ept.example.org, or press enter to use ept."
        return 1
    fi
    _validated_hostname="$normalized"
    return 0
}

# A real domain has a dot and is not an IP address. Only a real domain can get a
# Let's Encrypt certificate.
_is_public_domain() {
    [[ "$1" == *.* && "$1" != "localhost" && ! "$1" =~ ^[0-9]+(\.[0-9]+){3}$ ]]
}

# ask_yes_no and friends return non-zero for "no". The ERR trap must not read
# that as a failure, so it is off while the questions run.
current_trap=$(trap -p ERR)
trap - ERR

# --- How setup reaches MySQL ---
# none:     MySQL is not installed. lamp-setup.sh installs it with the root
#           password chosen here.
# socket:   root signs in from the system root account with no password, as on
#           a fresh Ubuntu MySQL. Any password "works" there, so nothing can be
#           checked. The password chosen here becomes root's password.
# password: root needs its password, and MySQL checks every answer.
# An installed MySQL that is stopped is started now. Otherwise the database
# question below could not be asked until after the installs.
#
# A server counts as installed by the same test lamp-setup.sh uses: mysqld,
# its config files, its service unit and its server package. apt remove takes
# the unit and the package away and leaves the binary and /etc/init.d/mysql.
# Such a half-removed MySQL is "broken": lamp-setup.sh reinstalls it, and its
# data folder, with the old root password, may still be there.
#
# MySQL reads ~/.mylogin.cnf even with --no-defaults, and a login path there can
# name another server. MYSQL_TEST_LOGIN_FILE points every mysql call of this
# run, lamp-setup.sh included, at a file that does not exist. A saved login
# path then cannot make a wrong password look right, or send a DROP DATABASE
# to another machine.
export MYSQL_TEST_LOGIN_FILE=/nonexistent/ept-setup-mylogin.cnf
_mysql_server_intact() {
    command -v mysqld >/dev/null 2>&1 &&
        [ -f /etc/mysql/my.cnf ] &&
        [ -f /etc/mysql/mysql.conf.d/mysqld.cnf ] &&
        [ -d /etc/mysql/conf.d ] &&
        { [ -f /lib/systemd/system/mysql.service ] || [ -f /usr/lib/systemd/system/mysql.service ]; } &&
        { _pkg_installed 'mysql-server-*' || _pkg_installed 'mysql-community-server*'; }
}
# The same test as lamp-setup.sh's pkg_installed. It reads the error flag and
# the state, not the selection, so a package on apt-mark hold still counts.
_pkg_installed() {
    grep -qx "ok installed" < <(dpkg-query -W -f='${db:Status-Eflag} ${db:Status-Status}\n' "$1" 2>/dev/null)
}
mysql_state=none
if ! _mysql_server_intact && { command -v mysqld >/dev/null 2>&1 || [ -d /etc/mysql ]; }; then
    mysql_state=broken
elif _mysql_server_intact; then
    if ! mysql_is_up; then
        # Start and wait only. ensure_mysql_running would also put back an old
        # mysqld.cnf backup, and nothing may change before the recap.
        print info "MySQL is installed but not running. Starting it, to check its databases..."
        systemctl start mysql >/dev/null 2>&1 || service mysql start >/dev/null 2>&1 || true
        for _ in $(seq 1 30); do
            mysql_is_up && break
            sleep 1
        done
        mysql_is_up && mysql_was_started=true
        if ! mysql_is_up; then
            print error "MySQL is installed here but does not start. Fix MySQL, then run setup again."
            print info "See: journalctl -u mysql -n 50"
            log_action "Existing MySQL does not start; setup stopped before install."
            exit 1
        fi
    fi
    if env -u MYSQL_PWD mysql --no-defaults -u root -e 'SELECT 1' >/dev/null 2>&1; then
        mysql_state=socket
    else
        mysql_state=password
    fi
fi
log_action "MySQL state: ${mysql_state}"

_root_password_works() {
    [ -n "$1" ] && MYSQL_PWD="$1" mysql --no-defaults -u root -e 'SELECT 1' >/dev/null 2>&1
}

# Runs mysql as root with the access found above.
_mysql_root() {
    if [ "$mysql_state" = "socket" ]; then
        env -u MYSQL_PWD mysql --no-defaults -u root "$@"
    else
        MYSQL_PWD="$mysql_root_password" mysql --no-defaults -u root "$@"
    fi
}

# A saved password is used only once MySQL accepts it. A stale one would
# otherwise pass the questions and make lamp-setup.sh ask in the middle of the
# install, or loop when nobody is there to answer.
_env_password="${MYSQL_ROOT_PASSWORD:-}"
_cnf_password="$(read_mysql_root_cnf_password 2>/dev/null || true)"
mysql_root_password=""
mysql_password_label=""
case "$mysql_state" in
    password)
        if _root_password_works "$_env_password"; then
            mysql_root_password="$_env_password"
            mysql_password_label="from MYSQL_ROOT_PASSWORD, checked"
        elif _root_password_works "$_cnf_password"; then
            mysql_root_password="$_cnf_password"
            mysql_password_label="saved in $(mysql_root_cnf_path), checked"
        elif [ -n "${_env_password}${_cnf_password}" ]; then
            print warning "MySQL rejects the saved root password."
        fi
        ;;
    socket | none | broken)
        if [ -n "$_env_password" ]; then
            mysql_root_password="$_env_password"
            mysql_password_label="new, from MYSQL_ROOT_PASSWORD"
        elif [ -n "$_cnf_password" ]; then
            mysql_root_password="$_cnf_password"
            mysql_password_label="new, from $(mysql_root_cnf_path)"
        fi
        ;;
esac
need_mysql_password=false
[ -z "$mysql_root_password" ] && need_mysql_password=true

# The first admin account is asked for when setup builds a new database from
# init.sql. A database imported with --db brings its own accounts. Values in
# EPT_ADMIN_FIRST_NAME, EPT_ADMIN_LAST_NAME, EPT_ADMIN_EMAIL and
# EPT_ADMIN_PASSWORD are used without asking.
admin_first="${EPT_ADMIN_FIRST_NAME:-}"
admin_last="${EPT_ADMIN_LAST_NAME:-}"
admin_email="${EPT_ADMIN_EMAIL:-}"
admin_password="${EPT_ADMIN_PASSWORD:-}"
admin_from_env=false
[ -n "$admin_first" ] && [ -n "$admin_last" ] && [ -n "$admin_email" ] && [ -n "$admin_password" ] && admin_from_env=true
admin_step=false
if [ -z "$ept_sql_file" ] && ! $admin_from_env && ui_interactive; then
    admin_step=true
fi

# Count the steps that apply, so "Step 2 of 4" stays true.
_steps=2
$need_mysql_password && _steps=$((_steps + 1))
$admin_step && _steps=$((_steps + 1))
ui_steps_total "$_steps"

# --- Install folder ---
ui_step_next "Where to install"
ask_text ept_path "/var/www/ept" "Installation folder" _validate_install_path "/var/www/ept"
# ask_text skips the validator when nobody is there to answer, so check again.
if ! _validate_install_path "$ept_path" >/dev/null; then
    _validate_install_path "$ept_path"
    exit 1
fi
ept_path="$_validated_install_path"
log_action "ePT installation path is set to ${ept_path}."

if [ -f "${ept_path}/composer.json" ] || [ -f "${ept_path}/constants.php" ]; then
    ui_note "ePT is already installed in ${ept_path}." \
        "Setup backs up the current installation, then replaces it."
    if ask_yes_no "Continue and replace the current installation?" "yes"; then
        log_action "User chose to proceed with setup over existing installation"
    else
        _stopped_before_install
        log_action "Setup cancelled - existing installation found"
        exit 0
    fi
fi

# --- Domain name ---
ui_step_next "Domain name"
ui_note "The address people type in a browser to reach ePT, for example ept.example.org." \
    "Its DNS record must point to this machine." \
    "Press enter to use ept, which works only in a browser on this machine."
_validated_hostname=""
_hostname_answer=""
ask_text _hostname_answer "ept" "Domain name" _validate_domain "e.g. ept.example.org"
hostname="${_validated_hostname:-ept}"
log_action "Hostname: $hostname"

# HTTPS needs a real domain and a machine the internet can reach. The public
# IP only helps the operator check the DNS record. curl may not be installed
# yet, so wget is tried too, and the question is asked without the IP.
setup_ssl=false
if _is_public_domain "$hostname"; then
    public_ip=$(curl -s --max-time 5 https://ifconfig.me 2>/dev/null ||
        wget -qO- -T 5 -t 1 https://ifconfig.me 2>/dev/null || true)
    [[ "$public_ip" =~ ^[0-9a-fA-F.:]+$ ]] || public_ip=""
    if [[ -n "$public_ip" ]]; then
        ui_note "This machine's public IP address is ${public_ip}." \
            "Let's Encrypt gives ${hostname} a free certificate if its DNS record points there."
    else
        ui_note "Let's Encrypt gives ${hostname} a free certificate if its DNS record points to this machine" \
            "and the machine can be reached from the internet on port 80."
    fi
    if ask_yes_no "Set up HTTPS for ${hostname} with Let's Encrypt?" "no"; then
        setup_ssl=true
    fi
fi

# --- MySQL root password ---
if $need_mysql_password; then
    ui_step_next "MySQL root password"
    if [ "$mysql_state" = "password" ]; then
        # The password exists and must be recalled. Asking twice only repeats
        # a typo, and MySQL checks it straight away.
        ui_note "MySQL is already installed on this machine." \
            "Enter its current root password." \
            "If you do not know it, ask the person who installed MySQL."
        while true; do
            if ! ask_password mysql_root_password "MySQL root password" ""; then
                print error "MySQL is already installed, and setup has no root password that MySQL accepts."
                print info "Run setup again in a terminal and type the password when asked,"
                print info "or start setup with MYSQL_ROOT_PASSWORD set."
                log_action "Existing MySQL, no working password, and no terminal to ask for it."
                exit 1
            fi
            if _root_password_works "$mysql_root_password"; then
                print success "MySQL accepted the password."
                break
            fi
            print error "MySQL rejected this password. Type it again."
        done
        mysql_password_label="typed, checked"
    else
        if ! ui_interactive; then
            :
        elif [ "$mysql_state" = "broken" ]; then
            ui_note "MySQL is only partly installed here. Setup reinstalls it and keeps its data." \
                "If this MySQL had a root password before, type that one." \
                "Otherwise choose a new one, and write it down."
        elif [ "$mysql_state" = "socket" ]; then
            ui_note "MySQL is installed, and its root account has no password yet." \
                "Choose one now. Setup gives it to root, and ePT signs in with it." \
                "Write it down before you continue. Backups and restores need it."
        else
            ui_note "MySQL is not installed yet. Choose a new root password for it now." \
                "Write it down before you continue. Backups and restores need it."
        fi
        if ask_password mysql_root_password "New MySQL root password" "Type the same password again"; then
            mysql_password_label="new, typed"
        else
            # Nobody is there to choose one. A random password is safer than
            # stopping, and setup saves it in root's .my.cnf.
            mysql_root_password="$(LC_ALL=C tr -dc 'A-Za-z0-9' </dev/urandom 2>/dev/null | head -c 24)"
            if [ "${#mysql_root_password}" -ne 24 ]; then
                print error "Could not generate a MySQL root password. Start setup with MYSQL_ROOT_PASSWORD set."
                exit 1
            fi
            print info "No terminal to ask on. Setup generated a MySQL root password and saves it in $(mysql_root_cnf_path)."
            mysql_password_label="new, generated, saved in $(mysql_root_cnf_path)"
            log_action "Generated a MySQL root password (unattended)."
        fi
    fi
fi
# lamp-setup.sh reads this, so it does not ask a second time.
export MYSQL_ROOT_PASSWORD="$mysql_root_password"

# --- Existing database ---
# MySQL is running here whenever it is installed, so this is known now and not
# discovered after the installs. A failed query stops setup: "no tables" and
# "could not look" must not read the same.
_existing_tables=0
_existing_admins=0
if [ "$mysql_state" = "socket" ] || [ "$mysql_state" = "password" ]; then
    if ! _existing_tables=$(_mysql_root -Nse \
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${ept_db_name}'" 2>/dev/null) ||
        [[ ! "$_existing_tables" =~ ^[0-9]+$ ]]; then
        print error "Setup could not read the list of databases from MySQL."
        log_action "Could not count tables in ${ept_db_name}; setup stopped before install."
        exit 1
    fi
fi
if ((_existing_tables > 0)); then
    if [ -z "$DB_STRATEGY_FLAG" ]; then
        ui_note "MySQL already has a '${ept_db_name}' database with ${_existing_tables} tables."
        ask_db_strategy DB_STRATEGY_FLAG "$ept_db_name"
    fi
    if [ "$DB_STRATEGY_FLAG" = "use" ]; then
        _existing_admins=$(_mysql_root -Nse "SELECT COUNT(*) FROM \`${ept_db_name}\`.system_admin" 2>/dev/null || echo 0)
        [[ "$_existing_admins" =~ ^[0-9]+$ ]] || _existing_admins=0
    fi
fi
case "$DB_STRATEGY_FLAG" in
    rename) _db_label="keep a copy, then start fresh" ;;
    use) _db_label="leave it alone and use it" ;;
    drop) _db_label="delete it" ;;
    *) _db_label="keep a copy, then start fresh" ;;
esac
((_existing_tables > 0)) || _db_label="none found"
if [[ -n "$ept_sql_file" ]]; then
    _import_label="$ept_sql_file"
elif [ "$DB_STRATEGY_FLAG" = "use" ] && ((_existing_tables > 0)); then
    _import_label="none, the existing database is used"
else
    _import_label="new database (bundled init.sql)"
fi

# --- First admin account ---
# The database kept with "use" may already have admins. Then there is nothing
# to ask, and the step count is one too high, which only happens then.
_validate_required() {
    if [ -z "$1" ]; then
        print error "This answer is required."
        return 1
    fi
}
# Close to PHP's FILTER_VALIDATE_EMAIL, which seed-admin.php applies. PHP is
# not installed yet, so it cannot be asked here. This is a little stricter: no
# quotes or other rare characters before the @.
_validate_email() {
    local re='^[A-Za-z0-9_%+-]+(\.[A-Za-z0-9_%+-]+)*@[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+$'
    if [[ ! "$1" =~ $re ]]; then
        print error "'${1}' is not an email address."
        return 1
    fi
}
if $admin_step && ((_existing_admins == 0)); then
    ui_step_next "First admin account"
    ui_note "This person signs in to the admin panel at $($setup_ssl && echo https || echo http)://${hostname}/admin." \
        "ePT asks them to change the password at the first sign-in."
    ask_text admin_first "" "First name" _validate_required
    ask_text admin_last "" "Last name" _validate_required
    ask_text admin_email "" "Email, used to sign in" _validate_email
    while true; do
        if ! ask_password admin_password "Password, at least 6 characters" "Type the same password again"; then
            admin_password=""
            break
        fi
        ((${#admin_password} >= 6)) && break
        print error "The password has ${#admin_password} characters. It needs at least 6."
    done
fi
if ((_existing_admins > 0)); then
    _admin_label="${_existing_admins} already in the database"
elif [ -n "$admin_email" ] && [ -n "$admin_password" ]; then
    _admin_label="${admin_first} ${admin_last} <${admin_email}>"
elif ui_interactive; then
    _admin_label="asked at the end, if the database has none"
else
    _admin_label="none. Create one later with: sudo php ${ept_path}/bin/seed-admin.php"
fi

if ui_interactive; then
    ui_recap \
        "Install folder: ${ept_path}" \
        "Address: $($setup_ssl && echo https || echo http)://${hostname}/" \
        "MySQL root password: ${mysql_password_label:-none}" \
        "Database: ${ept_db_name}" \
        "Existing database: ${_db_label}" \
        "Import: ${_import_label}" \
        "First admin: ${_admin_label}"
    if ! ask_yes_no "Is this correct?" "yes"; then
        _stopped_before_install
        print info "Run the same command again to start over."
        log_action "Operator rejected the recap; setup stopped before install."
        exit 0
    fi
fi

eval "$current_trap"

prepare_system

if [[ -n "$sql_url" ]]; then
    sql_filename=$(basename "$sql_url" | sed 's/[?#].*//')
    # Preserve the original extension (.sql, .sql.gz, .gz, .zip)
    ept_sql_file="/tmp/${sql_filename}"
    print info "Downloading SQL file from: ${sql_url}"
    if ! download_file "$ept_sql_file" "$sql_url" "Downloading SQL file..."; then
        print error "Failed to download SQL file from: ${sql_url}"
        log_action "Failed to download SQL file from: ${sql_url}"
        exit 1
    fi
    print success "SQL file downloaded to: ${ept_sql_file}"
    log_action "SQL file downloaded from ${sql_url} to ${ept_sql_file}"
fi

# New machines get PHP 8.5 on every supported Ubuntu. PHP 8.4 gets bug fixes
# only until the end of 2026, and 8.5 until the end of 2027 (security fixes
# until 2029). Ubuntu 26.04 ships 8.5 itself, and packages.sury.org builds it
# for 22.04 and 24.04.
PHP_VERSION=8.5

#=============================================================================
# PHASE 1: LAMP STACK SETUP
#=============================================================================

print header "Setting up LAMP stack"

download_file "lamp-setup.sh" "https://raw.githubusercontent.com/deforay/utility-scripts/master/lamp/lamp-setup.sh" "Downloading lamp-setup.sh..." || {
    print error "LAMP setup file download failed - cannot continue"
    log_action "LAMP setup file download failed - setup aborted"
    exit 1
}

chmod u+x ./lamp-setup.sh
if [ -z "$WEB_HANDLER_FLAG" ] && declare -F new_install_handler_flag >/dev/null; then
    WEB_HANDLER_FLAG="$(new_install_handler_flag)"
fi
lamp_setup_args=("$PHP_VERSION")
[ -n "$WEB_HANDLER_FLAG" ] && lamp_setup_args+=("$WEB_HANDLER_FLAG")
log_action "lamp-setup.sh ${lamp_setup_args[*]}"
./lamp-setup.sh "${lamp_setup_args[@]}"
rm -f ./lamp-setup.sh

# ensure_php_min_version checks EPT_MIN_PHP_VERSION, an 8.4 release. PHP 8.5
# from the PHP PPA needs 8.5.12, as in upgrade.sh. Ubuntu 26.04's own 8.5.4
# carries the fix and keeps the default (see constants.php).
php_floor="${EPT_MIN_PHP_VERSION}"
if [[ "${PHP_VERSION}" == "8.5" ]] && dpkg --compare-versions "$(lsb_release -rs 2>/dev/null || echo 0)" lt "26.04"; then
    php_floor="8.5.12"
fi
if ! ensure_php_min_version "$php_floor"; then
    log_action "PHP is below the minimum supported version. Setup aborted."
    exit 1
fi

# Configure PHP INI settings (session timeout, opcache, security, etc.)
configure_php_ini "${PHP_VERSION}"

#=============================================================================
# PHASE 2: DOWNLOAD ePT
#=============================================================================

echo "Calculating checksums of current composer files..."
CURRENT_COMPOSER_JSON_CHECKSUM="none"
CURRENT_COMPOSER_LOCK_CHECKSUM="none"

if [ -f "${ept_path}/composer.json" ]; then
    CURRENT_COMPOSER_JSON_CHECKSUM=$(sha256sum "${ept_path}/composer.json" | awk '{print $1}')
    echo "Current composer.json checksum: ${CURRENT_COMPOSER_JSON_CHECKSUM}"
fi

if [ -f "${ept_path}/composer.lock" ]; then
    CURRENT_COMPOSER_LOCK_CHECKSUM=$(sha256sum "${ept_path}/composer.lock" | awk '{print $1}')
    echo "Current composer.lock checksum: ${CURRENT_COMPOSER_LOCK_CHECKSUM}"
fi

# A fresh install (no vendor/ yet) always needs the vendor package, and that's
# knowable up front -- so kick its download off in the BACKGROUND now and let it
# run concurrently with the master download + extract below. The verified tarball
# lands in /tmp for the vendor step to consume. When vendor/ already exists we skip
# the prefetch and let the conditional path further down decide (download only if
# composer.lock actually changed), so no bandwidth is wasted on no-op re-runs.
VENDOR_URL="https://github.com/deforay/ept/releases/download/vendor-latest/vendor.tar.gz"
VENDOR_TAR="/tmp/ept-vendor.tar.gz"
VENDOR_PREFETCH_PID=""
if [ ! -d "${ept_path}/vendor" ] && curl --output /dev/null --silent --head --fail "$VENDOR_URL"; then
    print info "Prefetching vendor packages in parallel with ePT download..."
    rm -f "$VENDOR_TAR" "${VENDOR_TAR}.sha256" "${VENDOR_TAR}.md5"
    (
        download_file "$VENDOR_TAR" "$VENDOR_URL" "Downloading vendor packages..."
        download_file "${VENDOR_TAR}.sha256" "${VENDOR_URL}.sha256" "Downloading checksum..."
    ) >/tmp/ept-vendor-prefetch.log 2>&1 &
    VENDOR_PREFETCH_PID=$!
fi

print header "Downloading ePT"

download_file "master.tar.gz" "https://codeload.github.com/deforay/ept/tar.gz/refs/heads/master" "Downloading ePT package..." || {
    print error "ePT download failed - cannot continue with setup"
    log_action "ePT download failed - setup aborted"
    exit 1
}

# Extract into temporary directory
temp_dir=$(mktemp -d)
print info "Extracting files from master.tar.gz..."

tar -xzf master.tar.gz -C "$temp_dir" &
tar_pid=$!
spinner "${tar_pid}"
wait ${tar_pid}

log_action "ePT downloaded."

# Create installation directory or backup existing installation
if [ ! -d "${ept_path}" ]; then
    mkdir -p "${ept_path}"
    log_action "Created fresh installation directory: ${ept_path}"
elif [ -n "$(ls -A "${ept_path}" 2>/dev/null)" ]; then
    print info "Existing installation detected. Creating selective backup..."
    backup_dir="${ept_path}-$(date +%Y%m%d-%H%M%S)"
    rsync -a \
        --exclude 'vendor/' \
        --exclude 'node_modules/' \
        --exclude 'application/cache/' \
        --exclude 'logs/' \
        --exclude 'public/temporary/' \
        --exclude 'public/uploads/' \
        --exclude 'downloads/' \
        --exclude 'backups/' \
        "${ept_path}/" "${backup_dir}/"
    log_action "Selective backup created: ${backup_dir}"
fi

# Stamp the commit SHA so the app footer can show which commit this install is on.
# The tarball carries no git metadata, so this resolves via the GitHub API.
capture_commit_sha "$temp_dir/ept-master"

# Copy the extracted content to the ePT path
rsync -a --info=progress2 "$temp_dir/ept-master/" "$ept_path/"

# Clean up
rm -rf "$temp_dir"
rm -f master.tar.gz

log_action "ePT copied to ${ept_path}."

# Set proper permissions
set_permissions "${ept_path}" "quick"

#=============================================================================
# PHASE 3: INSTALL DEPENDENCIES
#=============================================================================

print header "Running composer operations"
cd "${ept_path}"

# --global writes www-data's own composer config. The freshly copied tree is root-owned, so
# a project-level write fails with "composer.json is not writable" (upgrade.sh does the same).
sudo -u www-data composer config --global process-timeout 30000 --no-interaction
sudo -u www-data composer clear-cache --no-interaction

echo "Checking if composer dependencies need updating..."
NEED_FULL_INSTALL=false

if [ ! -d "${ept_path}/vendor" ]; then
    echo "Vendor directory doesn't exist. Full installation needed."
    NEED_FULL_INSTALL=true
else
    NEW_COMPOSER_JSON_CHECKSUM="none"
    NEW_COMPOSER_LOCK_CHECKSUM="none"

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
            echo "Composer files have changed. Full installation needed."
            NEED_FULL_INSTALL=true
        else
            echo "Composer files haven't changed. Skipping full installation."
        fi
    fi
fi

if [ "$NEED_FULL_INSTALL" = true ]; then
    print info "Dependency update needed. Checking for vendor packages..."

    # Consume the background prefetch if one was started (fresh install); otherwise
    # vendor/ already existed, so download now -- the conditional case.
    if [ -n "$VENDOR_PREFETCH_PID" ]; then
        print info "Waiting for vendor prefetch to finish..."
        wait "$VENDOR_PREFETCH_PID" 2>/dev/null || true
        VENDOR_PREFETCH_PID=""
    elif curl --output /dev/null --silent --head --fail "$VENDOR_URL"; then
        rm -f "$VENDOR_TAR" "${VENDOR_TAR}.sha256" "${VENDOR_TAR}.md5"
        download_file "$VENDOR_TAR" "$VENDOR_URL" "Downloading vendor packages..."
        download_file "${VENDOR_TAR}.sha256" "${VENDOR_URL}.sha256" "Downloading checksum..."
    fi

    # Verify by sha256 hash value (verify_checksum), not
    # `sum -c` -- the release checksum bakes in the name "vendor.tar.gz", which won't
    # match our /tmp/ept-vendor.tar.gz and would wrongly force a full composer install.
    vendor_checksum=""
    if [ -f "${VENDOR_TAR}.sha256" ]; then
        vendor_checksum="${VENDOR_TAR}.sha256"
    fi

    if [ -f "$VENDOR_TAR" ] && [ -n "$vendor_checksum" ] && verify_checksum "$VENDOR_TAR" "$vendor_checksum"; then
        print success "Checksum verification passed"

        tar -xzf "$VENDOR_TAR" -C "${ept_path}" &
        vendor_tar_pid=$!
        spinner "${vendor_tar_pid}" "Extracting vendor files..."
        wait ${vendor_tar_pid}

        chown -R www-data:www-data "${ept_path}/vendor" 2>/dev/null || true
        chmod -R 755 "${ept_path}/vendor" 2>/dev/null || true

        sudo -u www-data composer install --no-scripts --no-autoloader --prefer-dist --no-dev --no-interaction
    else
        print warning "Vendor package/checksum unavailable or mismatched. Running full composer install..."
        sudo -u www-data composer install --prefer-dist --no-dev --no-interaction
    fi

    rm -f "$VENDOR_TAR" "${VENDOR_TAR}.sha256" "${VENDOR_TAR}.md5"
else
    print info "Dependencies are up to date. Skipping vendor download."
    # Defensive: if we prefetched but deps turned out current, reap + discard it.
    if [ -n "$VENDOR_PREFETCH_PID" ]; then
        wait "$VENDOR_PREFETCH_PID" 2>/dev/null || true
        rm -f "$VENDOR_TAR" "${VENDOR_TAR}.sha256" "${VENDOR_TAR}.md5"
    fi
fi

# Remove the background prefetch log (best-effort; only exists on fresh installs).
rm -f /tmp/ept-vendor-prefetch.log

sudo -u www-data composer dump-autoload -o --no-interaction
print success "Composer operations completed."
log_action "Composer operations completed."

#=============================================================================
# PHASE 3B: NODE.JS SETUP (for Chart.js server-side rendering)
#=============================================================================

print header "Setting up Node.js"
ensure_nodejs
install_npm_packages "${ept_path}"

#=============================================================================
# PHASE 4: APACHE VIRTUAL HOST
#=============================================================================

print header "Configuring Apache"

# Add hostname to /etc/hosts if not already present
if ! grep -q "127.0.0.1 ${hostname}" /etc/hosts; then
    print info "Adding ${hostname} to hosts file..."
    echo "127.0.0.1 ${hostname}" | tee -a /etc/hosts
    log_action "${hostname} entry added to hosts file."
else
    print info "${hostname} entry is already in the hosts file."
fi

# Create virtual host
vhost_file="/etc/apache2/sites-available/${hostname}.conf"

cat > "$vhost_file" <<VHOST
<VirtualHost *:80>
    ServerName ${hostname}
    DocumentRoot ${ept_path}/public

    <Directory ${ept_path}/public>
        AddDefaultCharset UTF-8
        Options -Indexes -MultiViews +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog \${APACHE_LOG_DIR}/ept-error.log
    CustomLog \${APACHE_LOG_DIR}/ept-access.log combined
</VirtualHost>
VHOST

a2ensite "${hostname}.conf"

# Restart Apache
restart_service apache || {
    print error "Failed to restart Apache. Please check the configuration."
    log_action "Failed to restart Apache."
    exit 1
}
# Under PHP-FPM, PHP reads the php.ini written above only when php-fpm
# starts or reloads.
if declare -F reload_php_fpm >/dev/null; then reload_php_fpm || true; fi

# --- Optional SSL setup with Certbot (chosen with the questions) ---
if [ "$setup_ssl" = true ]; then
    print info "Installing Certbot..."
    apt-get install -y certbot python3-certbot-apache >/dev/null 2>&1 || {
        print warning "Failed to install Certbot. Skipping SSL setup."
        setup_ssl=false
    }
fi

if [ "$setup_ssl" = true ]; then
    print info "Requesting SSL certificate for ${hostname}..."
    if certbot --apache -d "${hostname}" --non-interactive --agree-tos --register-unsafely-without-email --redirect; then
        print success "SSL certificate installed for ${hostname}"
        log_action "SSL certificate installed via Certbot for ${hostname}."
    else
        print warning "Certbot failed. You can retry later with: sudo certbot --apache -d ${hostname}"
        log_action "Certbot SSL setup failed for ${hostname}."
    fi
fi

#=============================================================================
# PHASE 5: CONFIGURE ePT
#=============================================================================

print header "Configuring ePT"

config_dir="${ept_path}/application/configs"

# application.ini
if [ ! -f "${config_dir}/application.ini" ]; then
    if [ -f "${config_dir}/application.dist.ini" ]; then
        print info "Creating application.ini from template..."
        cp "${config_dir}/application.dist.ini" "${config_dir}/application.ini"
        log_action "Created application.ini from template."
    else
        print error "application.dist.ini not found. Cannot create configuration."
        exit 1
    fi
else
    print info "application.ini already exists. Skipping."
fi

# .env
if [ ! -f "${config_dir}/.env" ]; then
    print info "Generating .env with FORM_SECRET..."
    echo "FORM_SECRET=$(openssl rand -hex 32)" > "${config_dir}/.env"
    log_action "Generated .env with FORM_SECRET."
else
    print info ".env already exists. Skipping."
fi

# Ensure writable directories exist
mkdir -p "${ept_path}/application/cache"
mkdir -p "${ept_path}/logs"
mkdir -p "${ept_path}/downloads"
mkdir -p "${ept_path}/backups"
mkdir -p "${ept_path}/public/temporary"
mkdir -p "${ept_path}/public/uploads"

#=============================================================================
# PHASE 6: MYSQL SETUP
#=============================================================================

print header "Setting up MySQL"

# Extract MySQL root password or prompt
mysql_root_password="${MYSQL_ROOT_PASSWORD:-}"
if [ -z "$mysql_root_password" ]; then
    mysql_root_password="$(read_mysql_root_cnf_password 2>/dev/null || true)"
fi
if [ -n "$mysql_root_password" ]; then
    print info "Found existing MySQL root password; verifying..."
    if MYSQL_PWD="${mysql_root_password}" mysql --no-defaults -u root -e "SELECT 1" >/dev/null 2>&1; then
        print success "MySQL root password verified."
        save_mysql_root_cnf "$mysql_root_password"
    else
        print warning "The saved MySQL root password does not work. Type the current one."
        mysql_root_password=""
    fi
fi

if [ -z "$mysql_root_password" ]; then
    # MySQL is running now, so the password is checked as it is typed.
    for _attempt in 1 2 3; do
        if ! ask_password mysql_root_password "MySQL root password" ""; then
            print error "There is no terminal to type the MySQL root password in."
            print info "Run setup again in a terminal, or start it with MYSQL_ROOT_PASSWORD set."
            exit 1
        fi
        if MYSQL_PWD="${mysql_root_password}" mysql --no-defaults -u root -e "SELECT 1" >/dev/null 2>&1; then
            break
        fi
        print error "MySQL rejected this password."
        mysql_root_password=""
    done
    if [ -z "$mysql_root_password" ]; then
        print error "MySQL rejected the password 3 times. Check it, then run setup again."
        exit 1
    fi

    save_mysql_root_cnf "$mysql_root_password"
    print success "MySQL root password saved to $(mysql_root_cnf_path)."
fi

# Write <key> = "<value>" into an INI file, so any password character survives.
# sed is unsafe here: its replacement treats & and \ as special. Unquoted INI values
# read ! ( ) ^ & | ~ as operators. Inside double quotes, " \ and $ are escaped.
ini_write_value() {
    INI_FILE="$1" INI_KEY="$2" INI_VALUE="$3" php -r '
        $file = getenv("INI_FILE");
        $key = getenv("INI_KEY");
        $line = $key . " = \"" . addcslashes((string) getenv("INI_VALUE"), "\"\\\$") . "\"";
        $text = file_get_contents($file);
        $text = preg_replace_callback("/^" . preg_quote($key, "/") . "\\s*=.*$/m", fn () => $line, $text, -1, $count);
        if ($count === 0) {
            fwrite(STDERR, "Key " . $key . " not found in " . $file . PHP_EOL);
            exit(1);
        }
        file_put_contents($file, $text);
    '
}

# Update application.ini with database credentials
app_ini="${config_dir}/application.ini"
if [ -f "$app_ini" ]; then
    # Update database settings
    sed -i "s|^resources.db.params.host\s*=.*|resources.db.params.host = 127.0.0.1|" "$app_ini"
    sed -i "s|^resources.db.params.username\s*=.*|resources.db.params.username = root|" "$app_ini"
    ini_write_value "$app_ini" "resources.db.params.password" "$mysql_root_password"
    ini_write_value "$app_ini" "resources.db.params.dbname" "$ept_db_name"

    # Update domain
    if [ "$setup_ssl" = true ]; then
        sed -i "s|^domain\s*=.*|domain = https://${hostname}/|" "$app_ini"
    else
        sed -i "s|^domain\s*=.*|domain = http://${hostname}/|" "$app_ini" # NOSONAR -- plain HTTP only when the admin declined SSL setup
    fi

    # Generate a random security salt if still empty
    current_salt=$(grep "^security.salt" "$app_ini" | sed "s/^security.salt\s*=\s*//;s/^['\"]//;s/['\"]$//" | xargs)
    if [ -z "$current_salt" ]; then
        new_salt=$(openssl rand -hex 32)
        sed -i "s|^security.salt\s*=.*|security.salt = '${new_salt}'|" "$app_ini"
        print info "Generated security salt."
    fi

    print success "application.ini updated with database credentials and domain."
    log_action "application.ini updated."
fi

# Handle database setup and SQL import
if ! handle_database_setup_and_import "$ept_db_name" "$ept_sql_file"; then
    print error "The database step failed. Setup stops here. ePT is copied to ${ept_path}, but its database is not ready."
    log_action "Database setup failed; setup stopped."
    exit 1
fi

# MySQL configuration
mysql_cnf="/etc/mysql/mysql.conf.d/mysqld.cnf"
backup_timestamp=$(date +%Y%m%d%H%M%S)

declare -A mysql_settings=(
    ["sql_mode"]=""
    ["innodb_strict_mode"]="0"
    ["character-set-server"]="utf8mb4"
    ["collation-server"]="utf8mb4_0900_ai_ci"
    ["max_connect_errors"]="10000"
)

# MySQL 8.4 (Ubuntu 26.04) removed default_authentication_plugin and refuses to start
# with it. Set it only below 8.4. On 8.4 and later, comment out a stale entry, as upgrade.sh does.
mysql_server_version="$(mysql -V 2>/dev/null | grep -oE '[0-9]+\.[0-9]+(\.[0-9]+)?' | head -1)"
if dpkg --compare-versions "${mysql_server_version:-0}" ge "8.4"; then
    if grep -qE "^[[:space:]]*default_authentication_plugin[[:space:]]*=" "$mysql_cnf"; then
        sed -i "/^[[:space:]]*default_authentication_plugin[[:space:]]*=.*/s/^/#/" "$mysql_cnf"
        print info "Commented out removed option 'default_authentication_plugin' (MySQL ${mysql_server_version})"
        auth_option_scrubbed=true
    fi
else
    mysql_settings["default_authentication_plugin"]="mysql_native_password"
fi

changes_needed="${auth_option_scrubbed:-false}"
for setting in "${!mysql_settings[@]}"; do
    if ! grep -qE "^[[:space:]]*$setting[[:space:]]*=[[:space:]]*${mysql_settings[$setting]}" "$mysql_cnf"; then
        changes_needed=true
        break
    fi
done

if [ "$changes_needed" = true ]; then
    print info "Changes needed. Backing up and updating MySQL config..."
    cp "$mysql_cnf" "${mysql_cnf}.bak.${backup_timestamp}"

    for setting in "${!mysql_settings[@]}"; do
        if ! grep -qE "^[[:space:]]*$setting[[:space:]]*=[[:space:]]*${mysql_settings[$setting]}" "$mysql_cnf"; then
            if grep -qE "^[[:space:]]*$setting[[:space:]]*=" "$mysql_cnf"; then
                sed -i "/^[[:space:]]*$setting[[:space:]]*=.*/s/^/#/" "$mysql_cnf"
            fi
            echo "$setting = ${mysql_settings[$setting]}" >>"$mysql_cnf"
        fi
    done

    print info "Restarting MySQL service to apply changes..."
    restart_service mysql || {
        print error "Failed to restart MySQL. Restoring backup and exiting..."
        mv "${mysql_cnf}.bak.${backup_timestamp}" "$mysql_cnf"
        restart_service mysql
        exit 1
    }
    print success "MySQL configuration updated successfully."
else
    print success "MySQL configuration already correct. No changes needed."
fi

# Clean up old backup files
find "$(dirname "$mysql_cnf")" -maxdepth 1 -type f -name "$(basename "$mysql_cnf").bak.*" -exec rm -f {} \;

print info "Applying SET PERSIST sql_mode='' to override MySQL defaults..."
# The assignment is the if condition. On its own line, a failure would trip the
# ERR trap and stop setup before the warning below.
if persist_result=$(MYSQL_PWD="${mysql_root_password}" mysql -u root -e "SET PERSIST sql_mode = '';" 2>&1); then
    print success "Successfully persisted sql_mode=''"
    log_action "Applied SET PERSIST sql_mode = '';"
else
    print warning "SET PERSIST failed: $persist_result"
    log_action "SET PERSIST sql_mode failed: $persist_result"
fi

chmod 644 "$mysql_cnf"

#=============================================================================
# PHASE 7: DATABASE MIGRATIONS & POST-INSTALL
#=============================================================================

print header "Running database migrations and post-install tasks"

# MySQL was restarted moments ago. Wait until it accepts connections before testing.
for _ in $(seq 1 30); do
    mysqladmin ping --silent >/dev/null 2>&1 && break
    sleep 1
done

# Test database connectivity
php "${ept_path}/vendor/bin/db-tools" db:test --all

# Run migrations
print info "Running database migrations..."
cd "${ept_path}"
sudo -u www-data composer post-update

# Run one-time scripts
print info "Running run-once scripts..."
sudo -u www-data php "${ept_path}/bin/run-once.php"

# Seed initial admin account (only if system_admin table is empty). The
# details were asked with the questions, so this step does not stop. A run with
# no terminal and no details leaves a note instead of waiting for input.
admin_count=$(mysql -Nse "SELECT COUNT(*) FROM \`${ept_db_name}\`.system_admin WHERE 1;" 2>/dev/null || echo "-1")
[[ "$admin_count" =~ ^-?[0-9]+$ ]] || admin_count=-1
if [ "$admin_count" -eq 0 ]; then
    if [ -n "$admin_email" ] && [ -n "$admin_password" ]; then
        print info "Creating the first admin account..."
        if ! EPT_ADMIN_FIRST_NAME="$admin_first" EPT_ADMIN_LAST_NAME="$admin_last" \
            EPT_ADMIN_EMAIL="$admin_email" EPT_ADMIN_PASSWORD="$admin_password" \
            php "${ept_path}/bin/seed-admin.php"; then
            # Most likely ePT refused the email address. Ask again here when
            # someone is at the keyboard.
            if ui_interactive; then
                print warning "The admin account was not created. Type the details again."
                php "${ept_path}/bin/seed-admin.php" ||
                    print warning "The admin account was not created. Create it with: sudo php ${ept_path}/bin/seed-admin.php"
            else
                print warning "The admin account was not created. Create it with: sudo php ${ept_path}/bin/seed-admin.php"
            fi
        fi
    elif ui_interactive; then
        print info "No admin accounts found. Starting admin setup..."
        php "${ept_path}/bin/seed-admin.php" || print warning "The admin account was not created. Create it with: sudo php ${ept_path}/bin/seed-admin.php"
    else
        print warning "There is no admin account. Create one with: sudo php ${ept_path}/bin/seed-admin.php"
        log_action "No admin account created (unattended, no EPT_ADMIN_* values)."
    fi
    admin_password=""
elif [ "$admin_count" -eq -1 ]; then
    print warning "system_admin table not found. Skipping admin seed."
else
    print info "Admin accounts already exist. Skipping seed."
fi

#=============================================================================
# PHASE 8: CRON & PERMISSIONS
#=============================================================================

print header "Setting up scheduled jobs and permissions"

# Set up cron job
setup_cron "${ept_path}"

# Make runner script executable and install globally
if [ -f "${ept_path}/runner" ]; then
    chmod +x "${ept_path}/runner"
    for cmd in ept runner; do
        rm -f "/usr/local/bin/${cmd}" 2>/dev/null || true
        ln -s "${ept_path}/runner" "/usr/local/bin/${cmd}" 2>/dev/null
    done

    if [ -L "/usr/local/bin/ept" ]; then
        print success "ept command installed globally (run 'ept' for the menu)"
    fi
fi

# Install ept-update command
download_file "/usr/local/bin/ept-update" "https://raw.githubusercontent.com/deforay/ept/master/bin/upgrade.sh" "Installing ept-update command..."
chmod +x /usr/local/bin/ept-update

# Set final permissions
(print info "Setting final permissions in the background..." &&
    set_permissions "${ept_path}" "full" >/dev/null 2>&1) &
disown

restart_service apache

#=============================================================================
# DONE
#=============================================================================

print header "Setup Complete"
print success "ePT has been installed at ${ept_path}"
print info "Access the admin panel at: http://${hostname}/admin"
print info "To upgrade in the future, run: sudo ept-update"
log_action "ePT setup complete."
