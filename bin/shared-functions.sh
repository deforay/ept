#!/bin/bash
# shared-functions.sh - Common functions for EPT scripts
# Unified print function for colored output
print() {
    local type=$1
    local message=$2
    local header_char="="

    case $type in
        error)
            printf "\033[1;91m❌ Error:\033[0m %s\n" "$message"
        ;;
        success)
            printf "\033[1;92m✅ Success:\033[0m %s\n" "$message"
        ;;
        warning)
            printf "\033[1;93m⚠️ Warning:\033[0m %s\n" "$message"
        ;;
        info)
            printf "\033[1;96mℹ️ Info:\033[0m %s\n" "$message"
        ;;
        debug)
            printf "\033[1;95m🐛 Debug:\033[0m %s\n" "$message"
        ;;
        header)
            local term_width
            term_width=$( [ -t 1 ] && tput cols 2>/dev/null || echo 80 )
            local msg_length=${#message}
            local padding=$(((term_width - msg_length) / 2))
            ((padding < 0)) && padding=0
            local pad_str
            pad_str=$(printf '%*s' "$padding" '')
            printf "\n\033[1;96m%*s\033[0m\n" "$term_width" '' | tr ' ' "$header_char"
            printf "\033[1;96m%s%s\033[0m\n" "$pad_str" "$message"
            printf "\033[1;96m%*s\033[0m\n\n" "$term_width" '' | tr ' ' "$header_char"
        ;;
        *)
            printf "%s\n" "$message"
        ;;
    esac
}

# Install required packages
install_packages() {
    local required_pkgs=(aria2 wget lsb-release bc pigz gpg fzf zstd gettext)
    # Map package names to their actual command names
    declare -A pkg_to_cmd=(
        ["aria2"]="aria2c"
        ["wget"]="wget"
        ["lsb-release"]="lsb_release"
        ["bc"]="bc"
        ["pigz"]="pigz"
        ["gpg"]="gpg"
        ["fzf"]="fzf"
        ["zstd"]="zstd"
        ["gettext"]="xgettext"
    )
    
    local missing_pkgs=()
    for pkg in "${required_pkgs[@]}"; do
        local cmd="${pkg_to_cmd[$pkg]}"
        if ! command -v "$cmd" &>/dev/null; then
            missing_pkgs+=("$pkg")
        fi
    done

    if [ "${#missing_pkgs[@]}" -gt 0 ]; then
        apt-get update
        apt-get install -y "${missing_pkgs[@]}"
        
        # Re-check all required packages with correct command names
        for pkg in "${required_pkgs[@]}"; do
            local cmd="${pkg_to_cmd[$pkg]}"
            if ! command -v "$cmd" &>/dev/null; then
                print error "Failed to install required package: $pkg (command: $cmd). Exiting."
                exit 1
            fi
        done
    fi
}

prepare_system() {
    install_packages
    check_ubuntu_version "22.04"

    if ! command -v needrestart &>/dev/null; then
        print info "Installing needrestart..."
        apt-get install -y needrestart
    fi

    export NEEDRESTART_MODE=a # Auto-restart services non-interactively

    # Configure needrestart to non-interactive
    local conf_file="/etc/needrestart/needrestart.conf"
    if [ -f "$conf_file" ]; then
        sed -i "s/^\(\$nrconf{restart}\s*=\s*\).*/\1'a';/" "$conf_file" || echo "\$nrconf{restart} = 'a';" >>"$conf_file"
    else
        echo "\$nrconf{restart} = 'a';" >"$conf_file"
    fi

    print success "System preparation complete with non-interactive restarts configured."
}
# capture_commit_sha <src_dir> -- record the deployed commit in <src_dir>/VERSION.txt
#
# The app footer shows this next to the version so a deployed instance can be
# pinned to an exact commit, not just a semver. .git is never rsynced into an
# instance, so the SHA has to be baked into a plain file at deploy time. Reads it
# from the source tree's git metadata when we have it (mirror/clone path), and
# falls back to a best-effort GitHub API lookup for the tarball path. Never fatal:
# an unknown SHA just means the footer shows the version alone.
capture_commit_sha() {
    local src_dir="$1"
    local sha=""

    if [ ! -d "$src_dir" ]; then
        return 0
    fi

    if command -v git &>/dev/null && [ -d "$src_dir/.git" ]; then
        sha=$(git -c safe.directory='*' -C "$src_dir" rev-parse HEAD 2>/dev/null || true)
    fi

    if [ -z "$sha" ] && command -v curl &>/dev/null; then
        sha=$(curl -sS --max-time 15 \
            "https://api.github.com/repos/deforay/ept/commits/master" 2>/dev/null |
            grep -oE '"sha"[[:space:]]*:[[:space:]]*"[0-9a-f]{40}"' |
            head -1 | grep -oE '[0-9a-f]{40}' || true)
    fi

    if [ -n "$sha" ]; then
        printf '%s\n' "$sha" >"$src_dir/VERSION.txt" 2>/dev/null &&
            print info "Deployed commit: ${sha:0:7}"
    else
        print warning "Commit SHA unavailable (no git metadata and no network) - footer will show version only."
    fi
    return 0
}

# human_bytes <bytes> -- compact size string for progress output.
human_bytes() {
    local b="${1:-0}"
    if [ "$b" -ge 1073741824 ]; then
        printf "%d.%01dG" $((b / 1073741824)) $((b % 1073741824 * 10 / 1073741824))
    elif [ "$b" -ge 1048576 ]; then
        printf "%d.%01dM" $((b / 1048576)) $((b % 1048576 * 10 / 1048576))
    elif [ "$b" -ge 1024 ]; then
        printf "%dK" $((b / 1024))
    else
        printf "%dB" "$b"
    fi
}

# wait_with_progress <pid> <message> [watch_file] [stall_timeout] [max_timeout]
#
# Waits on a background child while showing a live activity indicator, and --
# crucially for slow links -- enforces a *stall* timeout instead of a wall-clock
# one. As long as watch_file keeps growing the transfer is considered healthy and
# is given as much time as it needs; only genuine silence (no bytes for
# stall_timeout seconds) gets killed. A wall-clock cap still exists as a last
# resort but is deliberately generous.
#
# Returns the child's exit status, or 124 if we killed it for stalling/timeout.
wait_with_progress() {
    local pid="${1:-}"
    local message="${2:-Working...}"
    local watch_file="${3:-}"
    local stall_timeout="${4:-60}"
    local max_timeout="${5:-0}"

    [[ "$pid" =~ ^[0-9]+$ ]] || {
        print error "$message (invalid pid)"
        return 1
    }

    local is_tty=0
    [ -t 1 ] && is_tty=1

    local frames='|/-\'
    local i=0
    local start=$SECONDS
    local last_size=0 last_change=$SECONDS last_tick=$SECONDS
    local size=0 killed=0

    (( is_tty )) && printf "\033[?25l" # hide cursor

    while kill -0 "$pid" 2>/dev/null; do
        size=0
        if [ -n "$watch_file" ] && [ -f "$watch_file" ]; then
            size=$(wc -c <"$watch_file" 2>/dev/null || echo 0)
            size=${size//[!0-9]/}
            : "${size:=0}"
        fi
        if [ "$size" -gt "$last_size" ]; then
            last_size=$size
            last_change=$SECONDS
        fi

        local elapsed=$((SECONDS - start))
        local idle=$((SECONDS - last_change))

        if (( is_tty )); then
            local detail=""
            if [ -n "$watch_file" ]; then
                local rate=0
                (( elapsed > 0 )) && rate=$((last_size / elapsed))
                detail=" $(human_bytes "$last_size") at $(human_bytes "$rate")/s"
                (( idle >= 10 )) && detail+=" (idle ${idle}s)"
            fi
            printf "\r\033[2K\033[1;96m%s\033[0m %s [%dm%02ds]%s" \
                "${frames:i++%4:1}" "$message" $((elapsed / 60)) $((elapsed % 60)) "$detail"
        elif (( SECONDS - last_tick >= 30 )); then
            # Non-interactive (cron/CI): a heartbeat line every 30s so the log
            # shows the script is alive rather than looking hung.
            last_tick=$SECONDS
            if [ -n "$watch_file" ]; then
                printf "   ... still downloading: %s after %dm%02ds\n" \
                    "$(human_bytes "$last_size")" $((elapsed / 60)) $((elapsed % 60))
            else
                printf "   ... still working, %dm%02ds elapsed\n" $((elapsed / 60)) $((elapsed % 60))
            fi
        fi

        if (( stall_timeout > 0 && idle >= stall_timeout )); then
            killed=1
            break
        fi
        if (( max_timeout > 0 && elapsed >= max_timeout )); then
            killed=1
            break
        fi

        sleep 1
    done

    (( is_tty )) && printf "\r\033[2K\033[?25h"

    if (( killed )); then
        # Drop the job from the table *before* signalling it: bash otherwise
        # prints a "Terminated" job notice for a child we killed on purpose,
        # which reads like a crash in the log.
        disown "$pid" 2>/dev/null || true
        kill -TERM "$pid" 2>/dev/null
        local grace=0
        while kill -0 "$pid" 2>/dev/null && (( grace < 5 )); do
            sleep 1
            ((grace++))
        done
        kill -KILL "$pid" 2>/dev/null
        return 124
    fi

    local rc=0
    wait "$pid" 2>/dev/null || rc=$?
    return "$rc"
}

spinner() {
    # BC signature: spinner <pid> [message]
    local pid="${1:-}"
    local message="${2:-Processing...}"
    local delay=0.2
    local status=1
    local is_tty=0

    # Basic validation
    [[ "$pid" =~ ^[0-9]+$ ]] || {
        printf "[FAIL] %s (invalid pid)\n" "$message"
        return 1
    }

    # TTY check (no locale/tput usage; set -u safe)
    [ -t 1 ] && is_tty=1

    # One-line start
    if (( is_tty )); then
        # Print message and then dots while we wait
        printf "%s " "$message"
    fi

    # First try to 'wait' if it's our child; else fall back to polling
    if wait "$pid" 2>/dev/null; then
        status=0
    else
        status=$?
        if [[ $status -eq 127 ]]; then
            # Not our child → poll existence until it exits
            status=0
            while kill -0 "$pid" 2>/dev/null; do
                (( is_tty )) && printf "."
                sleep "$delay"
            done
            # Can't know true exit code here; treat as success unless caller checks otherwise
        fi
    fi

    # Line end for TTY
    (( is_tty )) && printf "\n"

    # BC: print a clear success/fail line with the same message
    if (( status == 0 )); then
        printf "\033[1;92m✅ Success:\033[0m %s\n" "$message"
    else
        printf "\033[1;91m❌ Error:\033[0m %s (exit code: %d)\n" "$message" "$status"
    fi

    return "$status"
}


# verify_archive_integrity <file> -- returns 0 if the file passes a structural
# integrity check for its type, or if it isn't a recognized archive (nothing to
# verify). Catches the silent-corruption failure mode: a broken/aborted download
# leaves a non-empty but truncated file on disk that passes a bare `-s` test yet
# explodes later with "unexpected end of file" at extraction time.
verify_archive_integrity() {
    local file="$1"
    [ -f "$file" ] || return 1
    case "$file" in
        *.tar.gz | *.tgz | *.gz)
            gzip -t "$file" 2>/dev/null
            ;;
        *.zip)
            if command -v unzip &>/dev/null; then
                unzip -tqq "$file" >/dev/null 2>&1
            else
                return 0 # can't verify, don't reject
            fi
            ;;
        *)
            return 0 # not an archive we know how to check
            ;;
    esac
}

download_file() {
    local output_file="$1"
    local url="$2"
    local default_msg="Downloading $(basename "$output_file")..."
    local message="${3:-$default_msg}"
    local aria_conns="${ARIA2_CONNECTIONS:-8}"

    # Progress-based timeouts. A slow link is not a broken link: what matters is
    # whether bytes are still arriving, not how long the transfer has taken. So
    # the primary limit is a *stall* timeout (no new bytes on disk for N seconds)
    # enforced by wait_with_progress, and the wall-clock cap is only a last-resort
    # backstop. This is what lets a 100MB vendor tarball finish on a 200kbit link
    # instead of being killed mid-flight with exit 124.
    local dl_stall="${DOWNLOAD_STALL_TIMEOUT:-90}"
    local dl_timeout="${DOWNLOAD_TIMEOUT:-7200}"

    # aria2c is the fast path but some endpoints (e.g. codeload's dynamically
    # generated tarballs) don't support the parallel range requests it issues and
    # it stalls outright. Shorter stall leash so we bail to wget/curl quickly in
    # that case -- but still only on real silence, never on slowness.
    local aria_stall="${ARIA2_STALL_TIMEOUT:-45}"

    # Get output directory and filename
    local output_dir
    output_dir=$(dirname "$output_file")
    local filename
    filename=$(basename "$output_file")

    # Create the directory if it doesn't exist
    if [ ! -d "$output_dir" ]; then
        mkdir -p "$output_dir" || {
            print error "Failed to create directory $output_dir"
            return 1
        }
    fi

    # Start clean -- drop any leftover partial so a stale/mismatched file can't
    # corrupt a resumed download. Each tool still resumes its own partial across
    # its internal retries.
    [ -f "$output_file" ] && rm -f "$output_file"

    print info "$message"

    local log_file
    log_file=$(mktemp)

    # Try aria2c first
    if command -v aria2c &>/dev/null; then
        aria2c \
            --max-connection-per-server="$aria_conns" \
            --split="$aria_conns" \
            --min-split-size=1M \
            --file-allocation=none \
            --auto-file-renaming=false \
            --allow-overwrite=true \
            --continue=true \
            --max-tries=8 \
            --retry-wait=3 \
            --timeout=60 \
            --connect-timeout=20 \
            --summary-interval=0 \
            --console-log-level=error \
            --no-conf \
            --conditional-get=false \
            --remote-time=false \
            -d "$output_dir" \
            -o "$filename" \
            "$url" >"$log_file" 2>&1 &
        
        local download_pid=$!
        wait_with_progress "$download_pid" "$message (aria2c)" "$output_file" "$aria_stall" "$dl_timeout"
        local dl_status=$?

        # Accept only a clean exit AND a structurally valid file. A non-empty
        # file alone is not enough -- a broken transfer leaves a truncated
        # archive on disk that later blows up at extraction time.
        if [ "$dl_status" -eq 0 ] && [ -f "$output_file" ] && [ -s "$output_file" ] && verify_archive_integrity "$output_file"; then
            print success "Download completed: $filename ($(human_bytes "$(wc -c <"$output_file")"))"
            rm -f "$log_file"
            return 0
        fi

        # aria2c failed or produced a corrupt/partial file, try wget
        if [ "$dl_status" -eq 124 ]; then
            print warning "aria2c stalled (no data for ${aria_stall}s), retrying with wget..."
        else
            print warning "aria2c download failed or incomplete, retrying with wget..."
        fi
        rm -f "$output_file" "${output_file}.aria2"
    fi

    # Fallback to wget
    if command -v wget &>/dev/null; then
        # Single connection, aggressive in-process retries with resume. On a flaky
        # link wget reconnects and continues from the byte it reached rather than
        # starting over, so progress is never thrown away.
        local wget_attempt=1
        local wget_max_attempts="${DOWNLOAD_ATTEMPTS:-3}"
        while [ "$wget_attempt" -le "$wget_max_attempts" ]; do
            local attempt_msg="$message (wget)"
            [ "$wget_attempt" -gt 1 ] && attempt_msg="$message (wget, attempt $wget_attempt/$wget_max_attempts)"

            wget --progress=dot:giga \
                --tries=20 \
                --waitretry=5 \
                --timeout=60 \
                --read-timeout=60 \
                --retry-connrefused \
                --continue \
                -O "$output_file" \
                "$url" >"$log_file" 2>&1 &

            local download_pid=$!
            wait_with_progress "$download_pid" "$attempt_msg" "$output_file" "$dl_stall" "$dl_timeout"
            local dl_status=$?

            # Check wget exit code and archive integrity (see note above)
            if [ "$dl_status" -eq 0 ] && [ -f "$output_file" ] && [ -s "$output_file" ] && verify_archive_integrity "$output_file"; then
                print success "Download completed: $filename ($(human_bytes "$(wc -c <"$output_file")"))"
                rm -f "$log_file"
                return 0
            fi

            # Keep the partial file: the next wget attempt resumes from it with
            # --continue. Only drop it if it is structurally hopeless (empty).
            [ -f "$output_file" ] && [ ! -s "$output_file" ] && rm -f "$output_file"

            if [ "$wget_attempt" -lt "$wget_max_attempts" ]; then
                local got=0
                [ -f "$output_file" ] && got=$(wc -c <"$output_file")
                print warning "wget interrupted at $(human_bytes "$got"), resuming in 5s..."
                sleep 5
            fi
            ((wget_attempt++))
        done

        print warning "wget download failed or incomplete, trying curl..."
        rm -f "$output_file"
    fi

    # Fallback to curl if wget unavailable or failed
    if command -v curl &>/dev/null; then
        # No --max-time: the stall detector in wait_with_progress decides when a
        # transfer is dead. --speed-limit/--speed-time is curl's own equivalent
        # backstop for a connection that trickles without ever fully stopping.
        local curl_attempt=1
        local curl_max_attempts="${DOWNLOAD_ATTEMPTS:-3}"
        while [ "$curl_attempt" -le "$curl_max_attempts" ]; do
            local attempt_msg="$message (curl)"
            [ "$curl_attempt" -gt 1 ] && attempt_msg="$message (curl, attempt $curl_attempt/$curl_max_attempts)"

            # -sS: we render our own progress; curl's meter would otherwise fill
            # the log with thousands of unusable lines.
            curl -L --fail -sS \
                --retry 20 \
                --retry-delay 5 \
                --connect-timeout 20 \
                --speed-limit 1024 \
                --speed-time 120 \
                --continue-at - \
                -o "$output_file" "$url" >"$log_file" 2>&1 &

            local download_pid=$!
            wait_with_progress "$download_pid" "$attempt_msg" "$output_file" "$dl_stall" "$dl_timeout"
            local dl_status=$?

            if [ "$dl_status" -eq 0 ] && [ -f "$output_file" ] && [ -s "$output_file" ] && verify_archive_integrity "$output_file"; then
                print success "Download completed: $filename ($(human_bytes "$(wc -c <"$output_file")"))"
                rm -f "$log_file"
                return 0
            fi

            # As with wget: keep the partial so --continue-at resumes from it.
            [ -f "$output_file" ] && [ ! -s "$output_file" ] && rm -f "$output_file"

            if [ "$curl_attempt" -lt "$curl_max_attempts" ]; then
                local got=0
                [ -f "$output_file" ] && got=$(wc -c <"$output_file")
                print warning "curl interrupted at $(human_bytes "$got"), resuming in 5s..."
                sleep 5
            fi
            ((curl_attempt++))
        done
        rm -f "$output_file"
    fi

    # Every method exhausted
    print error "Download failed for: $filename"
    print info "URL: $url"
    print info "Last downloader output (tail):"
    tail -n 20 "$log_file"
    rm -f "$log_file"
    return 1
}


# verify_checksum <file> <checksum_file> -- returns 0 if the file's hash matches.
#
# Filename-independent on purpose. The release checksum files bake in the original
# artifact name ("<hash>  vendor.tar.gz"), so `sha256sum -c file.sha256` looks for a
# literal "vendor.tar.gz" in the cwd. When we download the tarball under a different
# name (e.g. /tmp/ept-vendor.tar.gz), that check fails with "vendor.tar.gz: FAILED
# open or read" and the caller wrongly falls back to a slow full composer install.
# Compare the hash *value* directly to avoid that. Only .sha256 checksum files are
# accepted.
verify_checksum() {
    local file="$1"
    local checksum_file="$2"
    [ -f "$file" ] && [ -f "$checksum_file" ] || return 1

    local expected
    expected=$(awk 'NR==1{print $1}' "$checksum_file")
    [ -n "$expected" ] || return 1

    # MD5 is too weak to vouch for a downloaded tarball.
    case "$checksum_file" in
        *.sha256) ;;
        *) return 1 ;;
    esac

    local actual
    actual=$(sha256sum "$file" | awk '{print $1}')

    [ "$expected" = "$actual" ]
}


# Download a file only if the remote version has changed
download_if_changed() {
    local output_file="$1"
    local url="$2"

    local tmpfile
    tmpfile=$(mktemp)

    if ! wget -q -O "$tmpfile" "$url"; then
        print error "Failed to download $(basename "$output_file") from $url"
        rm -f "$tmpfile"
        return 1
    fi

    if [ -f "$output_file" ]; then
        local new_checksum old_checksum
        new_checksum=$(sha256sum "$tmpfile" | awk '{print $1}')
        old_checksum=$(sha256sum "$output_file" | awk '{print $1}')

        if [ "$new_checksum" = "$old_checksum" ]; then
            print info "$(basename "$output_file") is already up-to-date."
            rm -f "$tmpfile"
            return 0
        fi
    fi

    mv "$tmpfile" "$output_file"
    chmod +x "$output_file"
    print success "Downloaded and updated $(basename "$output_file")"
    return 0
}



error_handling() {
    local last_cmd=$1
    local last_line=$2
    local last_error=$3
    echo "Error on or near line ${last_line}; command executed was '${last_cmd}' which exited with status ${last_error}"
    log_action "Error on or near line ${last_line}; command executed was '${last_cmd}' which exited with status ${last_error}"
    exit 1
}

# Ubuntu version check
check_ubuntu_version() {
    local min_version=$1
    local current_version=$(lsb_release -rs)

    # Check if version is greater than or equal to min_version
    if [[ "$(printf '%s\n' "$min_version" "$current_version" | sort -V | head -n1)" != "$min_version" ]]; then
        print error "This script requires Ubuntu ${min_version} or newer."
        exit 1
    fi

    # Check if it's an LTS release
    local description=$(lsb_release -d)
    if ! echo "$description" | grep -q "LTS"; then
        print error "This script requires an Ubuntu LTS release."
        exit 1
    fi

    print success "Ubuntu version check passed: Running Ubuntu ${current_version} LTS."
}

# Validate EPT application path
is_valid_application_path() {
    local path=$1
    if [ -f "$path/application/configs/application.ini" ] && [ -d "$path/public" ]; then
        return 0
    else
        return 1
    fi
}

# Convert to absolute path
to_absolute_path() {
    local p="$1"

    # empty → echo empty (caller decides fallback)
    [ -z "$p" ] && { echo ""; return 0; }

    # expand leading "~" → $HOME
    [[ "$p" == "~"* ]] && p="${p/#\~/$HOME}"

    if command -v realpath >/dev/null 2>&1; then
        # -m: canonicalize even if components don’t exist; "." works too
        realpath -m -- "$p"
        return $?
    fi

    # GNU readlink: prefer -m if available, else -f (requires existing path)
    if readlink -m / >/dev/null 2>&1; then
        readlink -m -- "$p"
        return $?
    fi

    case "$p" in
        /*) printf '%s\n' "$p" ;;
        *)  printf '%s\n' "$(pwd)/$p" ;;
    esac
}


# Set ACL-based permissions (async by default; pass third arg "sync" to wait)
set_permissions() {
    local path=$1
    local mode=${2:-"full"}          # full | quick | minimal
    local wait_mode=${3:-"async"}    # async | sync
    local skip=${4:-""}              # top-level entries under $path to leave out, space-separated

    # Who to grant (robust under sudo/non-interactive)
    local who="${SUDO_USER:-${USER:-root}}"

    if ! command -v setfacl &>/dev/null; then
        print warning "setfacl not found. Falling back to chown/chmod..."
        chown -R "$who":www-data "$path"
        chmod -R u+rwX,g+rwX "$path"
        # setgid on dirs so files created later (e.g. the daily rotating log,
        # first written by root's cron) inherit the www-data group instead of
        # root's — without it the ACL-less fallback hits the same Permission
        # denied on each new day's logfile.
        find "$path" -type d -exec chmod g+s {} +
        return
    fi

    # Tunables
    local PARALLEL=${PARALLEL:-$(nproc)}
    local ACL_TIMEOUT_SEC=${ACL_TIMEOUT_SEC:-3}      # per-file timeout
    local CPU_NICE="nice -n 10"
    local IO_NICE=""
    command -v ionice >/dev/null 2>&1 && IO_NICE="ionice -c3"
    command -v timeout >/dev/null 2>&1 || ACL_TIMEOUT_SEC=0  # if no timeout, disable

    print info "Setting permissions for ${path} (${mode}, ${wait_mode})..."

    # Export env so subshells (xargs sh -c) can use them
    export ACL_TIMEOUT_SEC CPU_NICE IO_NICE who

    # Default-ACL entries (the "d:" prefix) applied to directories so that
    # files created LATER inherit the same access. Without these, only files
    # that exist at run time get the www-data ACL; anything created afterwards
    # (e.g. Monolog's daily {date}-logfile.log, written first by root's cron)
    # is owned root:root 0644 and Apache can no longer append to it — the cause
    # of the recurring "could not be opened in append mode: Permission denied"
    # fatal. setfacl auto-fills the base default entries + mask from these.
    local DIR_ACL="u:${who}:rwx,u:www-data:rwx,d:u:${who}:rwx,d:u:www-data:rwx"
    export DIR_ACL

    # Helper executed in subshell (sh -c), single file per invocation
    _acl_apply_cmd='
        target="$1"; perms="$2";
        if [ -n "$ACL_TIMEOUT_SEC" ] && [ "$ACL_TIMEOUT_SEC" -gt 0 ]; then
            $CPU_NICE $IO_NICE timeout "${ACL_TIMEOUT_SEC}s" setfacl -m "$perms" "$target" 2>/dev/null \
            || printf "%s\t%s\n" "ACL_TIMEOUT_OR_FAIL" "$target" >>/tmp/acl_failures.log
        else
            $CPU_NICE $IO_NICE setfacl -m "$perms" "$target" 2>/dev/null \
            || printf "%s\t%s\n" "ACL_FAIL" "$target" >>/tmp/acl_failures.log
        fi
    '

    # Pruned so the walk never descends into them. upgrade.sh skips vendor/:
    # it is swapped out while this async pass runs, which made find print
    # "No such file or directory" for every package, and it is chowned on its own.
    local prune=()
    local entry
    for entry in $skip; do
        prune+=(-path "${path%/}/${entry}" -prune -o)
    done

    local pids=()

    case "$mode" in
        full)
            # Directories: rwx to user + www-data, plus default ACLs so new files inherit it
            find "$path" "${prune[@]}" -type d -not -path "*/.git*" -not -path "*/node_modules*" -print0 \
            | xargs -0 -P "$PARALLEL" -I{} sh -c "$_acl_apply_cmd" _ {} "$DIR_ACL" &
            pids+=($!)

            # Files: rw to user + www-data
            find "$path" "${prune[@]}" -type f -not -path "*/.git*" -not -path "*/node_modules*" -print0 \
            | xargs -0 -P "$PARALLEL" -I{} sh -c "$_acl_apply_cmd" _ {} "u:${who}:rw,u:www-data:rw" &
            pids+=($!)
        ;;
        quick)
            find "$path" "${prune[@]}" -type d -print0 \
            | xargs -0 -P "$PARALLEL" -I{} sh -c "$_acl_apply_cmd" _ {} "$DIR_ACL" &
            pids+=($!)

            find "$path" "${prune[@]}" -type f -name "*.php" -print0 \
            | xargs -0 -P "$PARALLEL" -I{} sh -c "$_acl_apply_cmd" _ {} "u:${who}:rw,u:www-data:rw" &
            pids+=($!)
        ;;
        minimal)
            find "$path" "${prune[@]}" -type d -print0 \
            | xargs -0 -P "$PARALLEL" -I{} sh -c "$_acl_apply_cmd" _ {} "$DIR_ACL" &
            pids+=($!)
        ;;
      *)
        print warning "Unknown mode '${mode}', using 'full'."
        "$FUNCNAME" "$path" full "$wait_mode"
        return
        ;;
    esac

    if [[ "$wait_mode" == "sync" ]]; then
        for pid in "${pids[@]}"; do wait "$pid"; done
        [[ -s /tmp/acl_failures.log ]] && print warning "Some ACL operations timed out/failed. See /tmp/acl_failures.log"
        print success "Permissions applied (sync)."
    else
        print info "ACLs applying in background (async)."
    fi
}

# Function to restart a service (MySQL or Apache)
restart_service() {
    local service_type=$1

    case "$service_type" in
        apache)
            if systemctl list-unit-files apache2.service >/dev/null 2>&1; then
                print info "Restarting Apache (apache2)..."
                log_action "Restarting apache2"
                systemctl restart apache2 || return 1
            elif systemctl list-unit-files httpd.service >/dev/null 2>&1; then
                print info "Restarting Apache (httpd)..."
                log_action "Restarting httpd"
                systemctl restart httpd || return 1
            else
                print warning "Apache/httpd service not found"
                log_action "Apache/httpd not found"
                return 1
            fi
            ;;
        mysql)
            print info "Restarting MySQL..."
            log_action "Restarting MySQL"
            systemctl restart mysql || return 1
        ;;
      *)
        print error "Unknown service type: $service_type"
        log_action "Unknown service type: $service_type"
        return 1
        ;;
    esac

    print success "$service_type restarted successfully"
    return 0
}


# Function to restart a service (MySQL or Apache)
restart_service() {
    local service_type=$1

    case "$service_type" in
        apache)
            if systemctl list-unit-files apache2.service >/dev/null 2>&1; then
                print info "Restarting Apache (apache2)..."
                log_action "Restarting apache2"
                systemctl restart apache2 || return 1
            elif systemctl list-unit-files httpd.service >/dev/null 2>&1; then
                print info "Restarting Apache (httpd)..."
                log_action "Restarting httpd"
                systemctl restart httpd || return 1
            else
                print warning "Apache/httpd service not found"
                log_action "Apache/httpd not found"
                return 1
            fi
            ;;
        mysql)
            print info "Restarting MySQL..."
            log_action "Restarting MySQL"
            systemctl restart mysql || return 1
        ;;
      *)
        print error "Unknown service type: $service_type"
        log_action "Unknown service type: $service_type"
        return 1
        ;;
    esac

    print success "$service_type restarted successfully"
    return 0
}


# Resolve the MySQL/MariaDB systemd unit name on this host.
mysql_unit_name() {
    local unit
    for unit in mysql mysqld mariadb; do
        if systemctl list-unit-files "${unit}.service" >/dev/null 2>&1; then
            echo "$unit"
            return 0
        fi
    done
    echo "mysql"
}

# Reachability probe. `mysqladmin ping` reports the server alive even on auth
# errors, so this needs no credentials.
mysql_is_up() {
    mysqladmin ping --silent >/dev/null 2>&1
}

# Best-effort recovery: make sure MySQL is running. Safe to call multiple times
# and on hosts without MySQL (returns 0 quietly). Strategy:
#   1) if already reachable, do nothing;
#   2) try to start/restart the unit and wait for the socket;
#   3) if a recent mysqld.cnf backup exists, the live config is probably the
#      culprit (e.g. a removed option that makes mysqld refuse to start) — restore
#      the newest backup and retry once;
#   4) on continued failure, dump recent journal lines to help the operator.
# Returns 0 if MySQL ends up reachable, 1 otherwise.
ensure_mysql_running() {
    local cnf="${1:-/etc/mysql/mysql.conf.d/mysqld.cnf}"
    local unit i newest_bak

    # Nothing to restore if MySQL isn't installed on this host.
    command -v mysqladmin >/dev/null 2>&1 || return 0

    if mysql_is_up; then
        return 0
    fi

    unit="$(mysql_unit_name)"
    print warning "MySQL is not reachable. Attempting to bring it back up (unit: ${unit})..."
    log_action "ensure_mysql_running: MySQL down, attempting recovery"

    # 1) Plain start, then restart as a fallback.
    systemctl start "$unit" 2>/dev/null || systemctl restart "$unit" 2>/dev/null || true
    for ((i = 1; i <= 30; i++)); do
        if mysql_is_up; then
            print success "MySQL is back up."
            log_action "ensure_mysql_running: recovered via start/restart"
            return 0
        fi
        sleep 1
    done

    # 2) Live config may be bad. Restore the newest backup and retry.
    newest_bak="$(ls -1t "${cnf}".bak.* 2>/dev/null | head -1)"
    if [ -n "$newest_bak" ] && [ -f "$newest_bak" ]; then
        print warning "Restoring MySQL config from backup: ${newest_bak}"
        log_action "ensure_mysql_running: restoring config from ${newest_bak}"
        cp "$cnf" "${cnf}.failed.$(date +%Y%m%d%H%M%S)" 2>/dev/null || true
        cp "$newest_bak" "$cnf" 2>/dev/null || true
        systemctl restart "$unit" 2>/dev/null || true
        for ((i = 1; i <= 30; i++)); do
            if mysql_is_up; then
                print success "MySQL recovered after restoring config from backup."
                log_action "ensure_mysql_running: recovered via config restore"
                return 0
            fi
            sleep 1
        done
    fi

    # 3) Give up, but leave breadcrumbs.
    print error "MySQL is still down after recovery attempts. Recent service log:"
    journalctl -u "$unit" -n 30 --no-pager 2>/dev/null | sed 's/^/    /' || true
    log_action "ensure_mysql_running: FAILED to recover MySQL"
    return 1
}


# ===========================================================================
# Questions
#
# Every question setup.sh and upgrade.sh ask goes through the ask_* functions
# below. They speak plain text everywhere, and use gum for menus and input boxes
# when gum is installed. Nothing here depends on gum: a cron-triggered upgrade,
# CI and `bash setup.sh </dev/null` have no terminal, and those runs take each
# question's default without stopping.
#
# Set EPT_UI=plain to force the plain prompts. Set EPT_UNATTENDED=1 to answer
# every question with its default. Set EPT_SKIP_GUM=1 to stop setup and upgrade
# from installing gum.
# ===========================================================================



# Ask user yes/no
# ask_yes_no <question> [default] [timeout-seconds]
#
# There is no timeout unless one is asked for. There used to be a flat 15
# seconds, which could only ever fire when a human WAS at the keyboard —
# a run with no terminal returns the default at the top of this function and
# never reaches the read — so its whole effect was to answer for operators who
# stopped to think. On a question like "reuse your previous answers?" that is
# the machine making the decision the operator came to make.
ask_yes_no() {
    local prompt="$1"
    local default="${2:-no}"
    local timeout="${3:-0}"
    local answer

    # Normalize default
    default=$(echo "$default" | awk '{print tolower($0)}')
    [[ "$default" != "yes" && "$default" != "no" ]] && default="no"

    # With no terminal, or EPT_UNATTENDED set, take the default.
    if ! ui_interactive; then
        [[ "$default" == "yes" ]] && return 0 || return 1
    fi

    # gum confirm has no timeout of its own, so it is only used for the
    # untimed case — which, since the timeout is now opt-in, is nearly all of
    # them. Its exit status is the answer: 0 for yes, 1 for no.
    if [ "$timeout" -eq 0 ] 2>/dev/null && [ "$(ui_renderer)" = "gum" ]; then
        local affirmative="Yes" negative="No" default_flag="--default=true"
        [ "$default" = "no" ] && default_flag="--default=false"
        local rc=0
        gum confirm "$prompt" --affirmative "$affirmative" --negative "$negative" "$default_flag" || rc=$?
        # On a gum failure, fall through to the plain question below.
        if ! _ui_gum_failed "$rc"; then
            # gum clears the buttons, so print the answer under the question.
            if ((rc == 0)); then _ui_answered "$affirmative"; else _ui_answered "$negative"; fi
            return "$rc"
        fi
    fi

    # A typo is asked again. Taking the default on one turned "yse" into a no,
    # and the operator learned that only from what happened next.
    while true; do
        if [ "$timeout" -gt 0 ] 2>/dev/null; then
            echo -n "$prompt (y/n) [default: $default, continues with $default in ${timeout}s]: " >&2
            if ! read -t "$timeout" answer; then
                echo >&2
                print info "No answer in ${timeout} seconds. Continuing with: $default"
                [[ "$default" == "yes" ]] && return 0 || return 1
            fi
        else
            echo -n "$prompt (y/n) [default: $default]: " >&2
            if ! read -r answer; then
                [[ "$default" == "yes" ]] && return 0 || return 1
            fi
        fi

        # Enter on its own chooses the default.
        answer=$(echo "$answer" | awk '{print tolower($0)}' | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')
        if [ -z "$answer" ]; then
            print info "Using default: $default"
            [[ "$default" == "yes" ]] && return 0 || return 1
        fi

        case "$answer" in
            y | yes) return 0 ;;
            n | no)  return 1 ;;
            *) print warning "'$answer' is not an answer. Type y for yes or n for no." ;;
        esac
    done
}

# The keyboard is stdin and every prompt is drawn on stderr. stdout is left
# out, so `sudo ./setup.sh | tee setup.log` still asks its questions.
ui_interactive() {
    ui_unattended && return 1
    [ -t 0 ] && [ -t 2 ]
}

# DEBIAN_FRONTEND is not a sign of an unattended run. upgrade.sh exports it for
# apt, and reading it here made an interactive upgrade skip its backups.
ui_unattended() {
    [ -n "${EPT_UNATTENDED:-}" ] || [ -n "${CI:-}" ]
}

# Every caller runs this as $(ui_renderer), where stdout is the pipe of the
# substitution and never the terminal. It used ui_interactive, whose stdout
# test therefore always failed, so gum was installed on every machine and never
# drawn a single prompt. gum reads the keyboard on stdin and draws on stderr,
# so those are the two that must be the terminal.
ui_renderer() {
    local cols
    if [ "${EPT_UI:-}" = "plain" ] || ui_unattended || ! [ -t 0 ] || ! [ -t 2 ]; then
        printf 'plain'
    elif ! command -v gum >/dev/null 2>&1; then
        printf 'plain'
    else
        # gum 2.0.2 crashes on a terminal that reports no size, which some web
        # consoles and scripted ssh sessions do.
        cols="$(stty size 2>/dev/null | awk '{print $2}')"
        if [[ "$cols" =~ ^[0-9]+$ ]] && ((cols > 0)); then
            printf 'gum'
        else
            printf 'plain'
        fi
    fi
}

# _ui_gum_failed <exit-status>
#
# Handles a gum exit that is not an answer. 0 is an answer, and so is 1: Enter,
# "No" in a confirm, or Esc, which keeps the default. 130 is Ctrl+C, so the
# whole run stops, as Ctrl+C at a plain prompt does. Anything else means gum
# itself failed (a crash exits 2). The rest of the run then uses plain prompts,
# and the caller asks the same question again. Returns 0 when the caller must
# ask again.
_ui_gum_failed() {
    local rc="$1"
    ((rc == 0 || rc == 1)) && return 1
    if ((rc == 130)); then
        printf '\n' >&2
        print info "Stopped." >&2
        kill -INT $$
        exit 130
    fi
    export EPT_UI=plain
    print warning "The gum prompt failed (exit ${rc}). Asking in plain text instead." >&2
    log_action "gum failed with exit ${rc}; switched to plain prompts"
    return 0
}


# Run one quiet step with a live "<label>... 12s" line, so a slow link reads as
# progress rather than a hang. The command runs in the background with its
# output discarded and stdin detached, so nothing it does can wait on the
# terminal. Ctrl-C stops the step as well as the script: an orphaned apt-get
# would otherwise keep the dpkg lock while the operator re-runs setup.
ui_quiet_step() {
    local label="$1"
    shift
    local pid start rc tty=0
    [ -t 1 ] && tty=1
    start=$SECONDS

    "$@" </dev/null >/dev/null 2>&1 &
    pid=$!
    trap 'kill "$pid" 2>/dev/null; trap - INT; kill -INT $$' INT

    if ((tty)); then
        while kill -0 "$pid" 2>/dev/null; do
            printf '\r   \033[2m%s... %ds\033[0m\033[K' "$label" $((SECONDS - start))
            sleep 1
        done
    fi
    wait "$pid"
    rc=$?
    trap - INT

    if ((tty)); then
        if ((rc == 0)); then
            printf '\r   \033[2m%s... done (%ds)\033[0m\033[K\n' "$label" $((SECONDS - start))
        else
            printf '\r   \033[2m%s... gave up after %ds\033[0m\033[K\n' "$label" $((SECONDS - start))
        fi
    fi
    return "$rc"
}

_gum_fetch_key() {
    curl -fsSL --proto =https --max-time 20 https://repo.charm.sh/apt/gpg.key |
        gpg --batch --yes --dearmor -o "$1"
}

# gum is a single static binary and a nicety, never a requirement. A machine on
# a bad link must not have its install blocked by it. Anything that goes wrong here
# leaves the plain renderer in place and says nothing.
#
# Installed from Charm's apt repo rather than a pinned .deb so it upgrades with
# everything else on the machine. The apt update is scoped to just that list
# file: refreshing every index on a slow link costs minutes, and nothing here is
# worth minutes.
ensure_gum() {
    command -v gum >/dev/null 2>&1 && return 0
    ui_interactive || return 1
    [ "${EPT_UI:-}" = "plain" ] && return 1
    [ "${EPT_SKIP_GUM:-}" = "1" ] && return 1
    [ "$(id -u)" -eq 0 ] || return 1

    local keyring="/etc/apt/keyrings/charm.gpg"
    local list="/etc/apt/sources.list.d/charm.list"

    # Say so before going quiet. prepare_system has just finished its own apt
    # work, so the install below routinely waits on the dpkg lock while
    # apt-daily finishes — and a silent wait immediately before the first
    # question is indistinguishable from a hang.
    print info "Preparing the installer (skip with EPT_UI=plain)..."

    # Every apt call is bounded twice: DPkg::Lock::Timeout so it gives up on a
    # held lock instead of blocking forever, and an outer timeout so a stalled
    # transfer cannot hold the install either. Neither failure matters — this is
    # cosmetic, and the plain prompts are already there.
    local apt_opts=(-o DPkg::Lock::Timeout=20)
    # -k: apt-get can sit out a SIGTERM mid-dpkg, and a timeout that only asks
    # politely is not a bound.
    local runner=()
    command -v timeout >/dev/null 2>&1 && runner=(timeout -k 10 90)

    # On failure, only the files this run created are removed. A machine that
    # already used Charm's repository keeps its configuration.
    local made_keyring=false made_list=false
    _gum_undo() {
        $made_list && rm -f "$list"
        $made_keyring && rm -f "$keyring"
        print info "Continuing with plain prompts."
    }

    if [ ! -s "$keyring" ]; then
        made_keyring=true
        mkdir -p /etc/apt/keyrings || return 1
        # --batch --yes: an empty keyring left by an interrupted run otherwise
        # makes gpg ask "Overwrite?" on the tty, with its stderr hidden.
        if ! ui_quiet_step "Fetching the gum signing key" _gum_fetch_key "$keyring"; then
            _gum_undo
            return 1
        fi
        chmod 0644 "$keyring"
    fi

    if [ ! -s "$list" ]; then
        made_list=true
        printf 'deb [signed-by=%s] https://repo.charm.sh/apt/ * *\n' "$keyring" >"$list" || { _gum_undo; return 1; }
    fi

    # The index refresh is scoped to this one list file on purpose: refreshing
    # every index on a slow link costs minutes, and nothing here is worth minutes.
    #
    # On any failure the repo is removed again rather than left behind. An
    # unreachable third-party repo makes every later `apt-get update` on the
    # machine noisy and non-zero — including the ones that run unattended, with
    # nobody there to read the error — and gum is not worth that.
    if ! ui_quiet_step "Reading the gum package list" \
        env DEBIAN_FRONTEND=noninteractive "${runner[@]}" apt-get update "${apt_opts[@]}" \
        -o Dir::Etc::sourcelist="$list" \
        -o Dir::Etc::sourceparts=- \
        -o APT::Get::List-Cleanup=0; then
        _gum_undo
        return 1
    fi

    if ! ui_quiet_step "Installing gum" \
        env DEBIAN_FRONTEND=noninteractive "${runner[@]}" apt-get install -y \
        --no-install-recommends "${apt_opts[@]}" gum; then
        _gum_undo
        return 1
    fi

    command -v gum >/dev/null 2>&1
}

# --- Step header ------------------------------------------------------------
# "Step 3 of 7" is not decoration. It tells an operator part-way through a long
# install whether they are nearly done, which is the difference between reading
# the question and hitting enter to get past it.
ui_step() {
    local current="$1" total="$2" title="$3"
    if [ "$(ui_renderer)" = "gum" ]; then
        gum style --foreground 51 --bold "── Step ${current} of ${total} · ${title} " >&2
    else
        printf '\n\033[1;96m── Step %s of %s · %s\033[0m\n' "$current" "$total" "$title" >&2
    fi
}

# Step numbering, counted rather than hard-coded. Questions that turn out not
# to apply are not asked, so the numbers have to be assigned as the run goes:
# a hard-coded "Step 5 of 6" is a promise the flow cannot keep once a step is
# skipped, and skipping steps is the point.
ui_steps_total() {
    _ui_step_total="$1"
    _ui_step_n=0
}

ui_step_next() {
    _ui_step_n=$((${_ui_step_n:-0} + 1))
    ui_step "$_ui_step_n" "${_ui_step_total:-?}" "$1"
}

# Supporting text under a question. Always shown, never abbreviated: the whole
# point is that the operator learns what the question means without asking.
ui_note() {
    local line
    for line in "$@"; do
        printf '   \033[2m%s\033[0m\n' "$line" >&2
    done
}

# --- Menu -------------------------------------------------------------------
# ask_choice <outvar> <default-key> <question> <key:label:description> ...
#
# Menus exist so that the answer space is closed. A free-text question about
# what kind of machine this is can be answered with a URL; a menu cannot.
ask_choice() {
    local __outvar="$1" default_key="$2" question="$3"
    shift 3

    local keys=() labels=() descs=() entry
    for entry in "$@"; do
        keys+=("${entry%%:*}")
        local rest="${entry#*:}"
        labels+=("${rest%%:*}")
        descs+=("${rest#*:}")
    done

    local count=${#keys[@]} i default_index=1
    for ((i = 0; i < count; i++)); do
        [ "${keys[$i]}" = "$default_key" ] && default_index=$((i + 1))
    done

    if ! ui_interactive; then
        printf -v "$__outvar" '%s' "$default_key"
        log_action "Non-interactive: ${question} -> ${default_key}"
        return 0
    fi

    printf '\n \033[1m%s\033[0m\n\n' "$question" >&2

    if [ "$(ui_renderer)" = "gum" ]; then
        local options=() chosen
        for ((i = 0; i < count; i++)); do
            options+=("${labels[$i]} — ${descs[$i]}")
        done
        local rc=0
        chosen=$(gum choose --height "$((count + 2))" \
            --selected "${labels[$((default_index - 1))]} — ${descs[$((default_index - 1))]}" \
            "${options[@]}") || rc=$?
        if _ui_gum_failed "$rc"; then
            ask_choice "$__outvar" "$default_key" "$question" "$@"
            return $?
        fi
        for ((i = 0; i < count; i++)); do
            if [ "$chosen" = "${labels[$i]} — ${descs[$i]}" ]; then
                _ui_answered "${labels[$i]}"
                printf -v "$__outvar" '%s' "${keys[$i]}"
                log_action "${question} -> ${keys[$i]}"
                return 0
            fi
        done
        _ui_answered "${labels[$((default_index - 1))]}"
        printf -v "$__outvar" '%s' "$default_key"
        log_action "${question} -> ${default_key} (default)"
        return 0
    fi

    for ((i = 0; i < count; i++)); do
        printf '   \033[1;96m%d)\033[0m %s\n' "$((i + 1))" "${labels[$i]}" >&2
        printf '      \033[2m%s\033[0m\n' "${descs[$i]}" >&2
    done
    echo >&2

    # No timeout. A question about what this machine IS must not answer itself
    # because the operator took a minute to think about it.
    local reply
    while true; do
        printf ' Choose 1-%d [%d]: ' "$count" "$default_index" >&2
        read -r reply || reply=""
        reply="${reply// /}"
        if [ -z "$reply" ]; then
            printf -v "$__outvar" '%s' "${keys[$((default_index - 1))]}"
            log_action "${question} -> ${keys[$((default_index - 1))]} (default)"
            return 0
        fi
        if [[ "$reply" =~ ^[0-9]+$ ]] && [ "$reply" -ge 1 ] && [ "$reply" -le "$count" ]; then
            printf -v "$__outvar" '%s' "${keys[$((reply - 1))]}"
            log_action "${question} -> ${keys[$((reply - 1))]}"
            return 0
        fi
        print error "Enter a number between 1 and ${count}."
    done
}

# --- Multiple choice --------------------------------------------------------
# ask_multi <question> <item> ...
#
# Prints the chosen items to stdout one per line; everything it shows the
# operator goes to stderr, so a caller can read the answer straight out of a
# command substitution. Read it with mapfile, since an item may contain spaces.
#
# An empty answer means everything. Both callers already meant that by it, and
# it is the safe reading of "I have not decided": an upgrade of all instances
# is what the same command does without -i.
#
# Typed numbers are validated rather than filtered. The pickers this replaces
# built their list by silently dropping anything out of range, so asking for
# "1,3" of two instances updated instance 1 and said nothing about 3 — the
# operator watched an upgrade run and had no reason to doubt it covered what
# they asked for.
ask_multi() {
    local question="$1"
    shift

    local items=("$@")
    local count=${#items[@]}
    [ "$count" -gt 0 ] || return 0

    if ! _ui_can_ask; then
        printf '%s\n' "${items[@]}"
        return 0
    fi

    local gum_ok=false
    if [ "$(ui_renderer)" = "gum" ]; then
        local chosen rc
        # gum 2 picks with x, not the space bar. Enter on a highlighted item
        # without x picks nothing, which means all, so say so first.
        printf '   \033[2mPress x to pick an item, then enter. Enter with nothing picked means all.\033[0m\n' >&2
        while true; do
            rc=0
            chosen=$(gum choose --no-limit --height "$((count + 2))" \
                --header "$question" "${items[@]}") || rc=$?
            # Esc exits 1 with nothing picked. It reads as "cancel", and must
            # not become "all", so the list is shown again. Ctrl+C stops.
            if ((rc == 1)); then
                print info "Esc does not cancel here. Pick with x and press enter, or press Ctrl+C to stop." >&2
                continue
            fi
            break
        done
        # On a gum failure, fall through to the plain question below.
        _ui_gum_failed "$rc" || gum_ok=true
    fi
    if $gum_ok; then
        printf ' \033[1m%s\033[0m\n' "$question" >&2
        if [ -z "$chosen" ]; then
            _ui_answered "All"
            printf '%s\n' "${items[@]}"
        else
            _ui_answered "$(printf '%s' "$chosen" | paste -sd, - | sed 's/,/, /g')"
            printf '%s\n' "$chosen"
        fi
        return 0
    fi

    printf '\n \033[1m%s\033[0m\n\n' "$question" >&2
    local i
    for ((i = 0; i < count; i++)); do
        printf '   \033[1;96m%d)\033[0m %s\n' "$((i + 1))" "${items[$i]}" >&2
    done
    echo >&2

    # Commas and spaces both separate numbers, so "1 2", "1,2" and "1, 2" mean
    # the same. Stripping the spaces used to turn "1 2" into 12. Numbers are
    # read in base 10, so "08" is 8 and not an octal error.
    local reply nums=() n picked=() bad bad_found seen
    while true; do
        printf ' Numbers separated by commas or spaces, or enter for all: ' >&2
        _ui_read_line reply || reply=""

        # Only an empty answer or "all" means all. Stray commas (",", "1,,3",
        # "1,") are a slip and are asked again, not read as "all" or "1 and 3".
        reply="$(printf '%s' "$reply" | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')"
        if [ -z "$reply" ] || [ "${reply,,}" = "all" ]; then
            printf '%s\n' "${items[@]}"
            return 0
        fi
        if [[ "$reply" =~ ^, || "$reply" =~ ,$ || "$reply" =~ ,[[:space:]]*, ]]; then
            print error "'${reply}' has an empty place between commas. Type numbers such as 1,3 or 1 3." >&2
            continue
        fi
        reply="${reply//,/ }"
        read -ra nums <<< "$reply"

        picked=()
        bad=""
        bad_found=false
        seen=""
        for n in "${nums[@]}"; do
            if [[ "$n" =~ ^[0-9]+$ ]] && ((10#$n >= 1 && 10#$n <= count)); then
                n=$((10#$n))
                # "1,1" is a slip, not a request to do it twice.
                case " ${seen} " in
                    *" ${n} "*) continue ;;
                esac
                seen="${seen} ${n}"
                picked+=("${items[$((n - 1))]}")
            else
                bad="$n"
                bad_found=true
                break
            fi
        done

        # >&2, like every other line this function shows. stdout is the answer
        # here — the caller reads it out of a command substitution — so a
        # complaint printed there would come back as a selected item.
        if $bad_found; then
            print error "'${bad}' is not one of 1-${count}." >&2
            continue
        fi
        if [ ${#picked[@]} -eq 0 ]; then
            print error "Nothing selected." >&2
            continue
        fi

        printf '%s\n' "${picked[@]}"
        return 0
    done
}

# ask_multi is reached from paths the operator asked for explicitly (-i, or
# answering yes to "run maintenance scripts?"), and one of them has to survive
# `curl | bash` — where stdin is the script and ui_interactive is therefore
# false, but a terminal is still right there. The unattended flags still win:
# a cron or remote-triggered run must never stop on a question.
_ui_can_ask() {
    ui_unattended && return 1
    ui_interactive && return 0
    [ -r /dev/tty ] && [ -w /dev/tty ]
}

_ui_read_line() {
    if [ -t 0 ]; then
        read -r "$1"
    else
        read -r "$1" < /dev/tty
    fi
}

# --- Free text --------------------------------------------------------------
# ask_text <outvar> <default> <question> [validator-fn] [placeholder]
#
# The validator is a function name taking the candidate answer; it prints its
# own complaint and returns non-zero to re-ask. An invalid answer is never
# silently swapped for the default — that is how an operator ends up believing
# they configured something they did not.
# What was answered, printed under the question. gum clears its input box and
# menu when enter is pressed, and leaves nothing on screen: the answers looked
# skipped, and the password prompts vanished entirely. The plain prompts keep
# what was typed on screen, so they need none of this.
_ui_answered() {
    printf '   \033[1;96m›\033[0m %s\n' "$1" >&2
}

ask_text() {
    local __outvar="$1" default="$2" question="$3" validator="${4:-}" placeholder="${5:-}"

    if ! ui_interactive; then
        printf -v "$__outvar" '%s' "$default"
        log_action "Non-interactive: ${question} -> ${default}"
        return 0
    fi

    local reply
    while true; do
        if [ "$(ui_renderer)" = "gum" ]; then
            printf '\n \033[1m%s\033[0m\n' "$question" >&2
            # gum draws the placeholder in grey. Operators read it as an example
            # to type over, not as the answer that enter gives. Print the
            # default as well. Skip this hint when the placeholder is a separate
            # example, because the caller's own note explains the default.
            if [ -n "$default" ] && { [ -z "$placeholder" ] || [ "$placeholder" = "$default" ]; }; then
                printf '   \033[2mpress enter for: %s\033[0m\n' "$default" >&2
            fi
            local rc=0
            reply=$(gum input --placeholder "${placeholder:-$default}" --value "") || rc=$?
            if _ui_gum_failed "$rc"; then
                continue
            fi
        else
            printf '\n \033[1m%s\033[0m\n' "$question" >&2
            [ -n "$default" ] && printf '   \033[2mpress enter for: %s\033[0m\n' "$default" >&2
            printf ' > ' >&2
            read -r reply || reply=""
        fi

        reply="$(printf '%s' "$reply" | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')"
        [ -z "$reply" ] && reply="$default"

        if [ -n "$validator" ] && ! "$validator" "$reply"; then
            continue
        fi

        [ "$(ui_renderer)" = "gum" ] && _ui_answered "${reply:-(none)}"
        printf -v "$__outvar" '%s' "$reply"
        return 0
    done
}

# --- Password ---------------------------------------------------------------
# _read_masked <outvar> [timeout-seconds]
#
# Reads a password and prints one * per character. With no echo at all, an
# operator cannot tell whether the keyboard works, and types the password again
# on top of the first attempt. Backspace removes the last character and its *.
# With a timeout, returns 1 when no key arrives for that many seconds.
_read_masked() {
    local __out="$1" __timeout="${2:-}" __pw="" __ch
    local __topt=()
    [ -n "$__timeout" ] && __topt=(-t "$__timeout")
    printf -v "$__out" '%s' ''
    local __rc
    while true; do
        __rc=0
        IFS= read -rs -n1 "${__topt[@]}" __ch || __rc=$?
        if ((__rc != 0)); then
            # A timeout returns more than 128. End of input returns 1.
            ((__rc > 128)) && return 1
            break
        fi
        # Enter arrives as an empty read. Ctrl-D arrives as a byte because
        # read -n1 turns off line mode, so treat it as the end of input too.
        [ -z "$__ch" ] && break
        [ "$__ch" = $'\x04' ] && break
        if [ "$__ch" = $'\x7f' ] || [ "$__ch" = $'\b' ]; then
            if [ -n "$__pw" ]; then
                __pw="${__pw%?}"
                printf '\b \b' >&2
            fi
            continue
        fi
        __pw+="$__ch"
        printf '*' >&2
    done
    printf -v "$__out" '%s' "$__pw"
    return 0
}

# --- Password ---------------------------------------------------------------
# ask_password <outvar> <question> [confirm-question]
#
# Typed twice and compared, because the MySQL root password is being CHOSEN at
# this prompt rather than recalled, and a typo is only discovered later by
# whoever tries to restore a backup.
#
# Pass an empty confirm-question to ask once. That is for the other case: a
# password that already exists and is being RECALLED, where there is nothing to
# protect against — the wrong answer is rejected by MySQL a second later, and
# asking twice only invites the operator to type their typo twice.
ask_password() {
    local __outvar="$1" question="$2" confirm_question="${3-Confirm password}"
    local first second

    if ! ui_interactive; then
        printf -v "$__outvar" '%s' ''
        return 1
    fi

    while true; do
        if [ "$(ui_renderer)" = "gum" ]; then
            printf '\n \033[1m%s\033[0m\n' "$question" >&2
            local rc=0
            first=$(gum input --password) || rc=$?
            if _ui_gum_failed "$rc"; then
                continue
            fi
            _ui_answered "********"
            if [ -n "$confirm_question" ]; then
                printf ' \033[1m%s\033[0m\n' "$confirm_question" >&2
                rc=0
                second=$(gum input --password) || rc=$?
                if _ui_gum_failed "$rc"; then
                    continue
                fi
                _ui_answered "********"
            else
                second="$first"
            fi
        else
            printf '\n \033[1m%s\033[0m\n > ' "$question" >&2
            _read_masked first
            if [ -n "$confirm_question" ]; then
                printf '\n \033[1m%s\033[0m\n > ' "$confirm_question" >&2
                _read_masked second
            else
                second="$first"
            fi
            echo >&2
        fi

        if [ -z "$first" ]; then
            print error "The password cannot be empty. Type a password, then press enter."
            continue
        fi
        if [ "$first" != "$second" ]; then
            print error "The two passwords do not match. Type them again."
            continue
        fi
        [ -n "$confirm_question" ] && print success "The passwords match."

        printf -v "$__outvar" '%s' "$first"
        return 0
    done
}

# --- Recap ------------------------------------------------------------------
# ui_recap "Label: value" ...
#
# Everything collected, on one screen, before the unattended phase starts. This
# is the last moment at which a wrong answer is free to fix, and it is the only
# place the operator sees their answers next to each other.
ui_recap() {
    print header "Check your answers before setup starts"
    local line
    for line in "$@"; do
        printf '   \033[1;96m%-24s\033[0m %s\n' "${line%%:*}" "${line#*: }"
    done
    echo
}

normalize_hostname_input() {
    local raw="$1"
    raw="$(printf '%s' "$raw" | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')"
    raw="$(printf '%s' "$raw" | sed -E 's|^[A-Za-z][A-Za-z0-9+.-]*://||')"
    raw="${raw%%\?*}"
    raw="${raw%%/*}"
    raw="${raw##*@}"
    raw="${raw%%:*}"
    raw="${raw%.}"
    printf '%s' "$raw" | tr '[:upper:]' '[:lower:]'
}

is_valid_hostname() {
    local name="$1"
    [ -n "$name" ] || return 1
    [ ${#name} -le 253 ] || return 1
    [[ "$name" == *..* ]] && return 1
    [[ "$name" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ ]] || return 1
    return 0
}

# Generic INI getter for dotted keys (with section variants + production fallback)
ini_get_value() {
  local config_file="$1" section="${2:-production}" dotted_key="$3"

  if [ -z "$config_file" ] || [ ! -f "$config_file" ]; then
      print error "Config file not found: $config_file"; return 1
  fi

  php -r '
    error_reporting(0);
    $f=$argv[1]; $want=$argv[2]; $key=$argv[3];

    $lines = @file($f, FILE_IGNORE_NEW_LINES);
    if($lines===false){ exit(1); }

    $candidates = [$want, "$want : production", "$want:production", strtolower($want), "production"];
    $current = "";

    foreach($lines as $line){
      $trimmed = trim($line);
      if($trimmed === "" || $trimmed[0] === ";" || $trimmed[0] === "#"){ continue; }

      if(preg_match("/^\\[(.+?)\\]/", $trimmed, $m)){
        $current = trim($m[1]);
        continue;
      }

      if(!in_array($current, $candidates, true)){ continue; }
      if(!preg_match("/^([A-Za-z0-9_.-]+)\\s*=\\s*(.*)$/", $trimmed, $m)){ continue; }
      if($m[1] !== $key){ continue; }

      $v = trim($m[2]);

      // Prefer quoted values as-is (don’t treat ;/# inside quotes as comments).
      if ($v !== "" && ($v[0] === chr(34) || $v[0] === chr(39))) {
        $q = $v[0];
        $len = strlen($v);
        $out = "";
        $escaped = false;
        for ($i = 1; $i < $len; $i++) {
          $ch = $v[$i];
          if ($escaped) { $out .= $ch; $escaped = false; continue; }
          if ($q === chr(34) && $ch === chr(92)) { $escaped = true; continue; }
          if ($ch === $q) { $v = $out; break; }
          $out .= $ch;
        }
      } else {
        // strip inline comments only when preceded by whitespace
        $v = preg_replace("/\\s[;#].*$/", "", $v);
        $v = rtrim($v);

        // remove surrounding single/double quotes (simple case)
        if (strlen($v) >= 2) {
          $dq = chr(34);  // double-quote
          $sq = chr(39);  // single-quote
          if ( ($v[0]===$dq && substr($v,-1)===$dq) || ($v[0]===$sq && substr($v,-1)===$sq) ) {
            $v = substr($v, 1, -1);
          }
        }
      }
      echo $v; exit(0);
    }
    exit(2);
  ' -- "$config_file" "$section" "$dotted_key"
}



extract_mysql_host_from_config()     { ini_get_value "$1" "${2:-production}" "resources.db.params.host"; }
extract_mysql_user_from_config()     { ini_get_value "$1" "${2:-production}" "resources.db.params.username"; }
extract_mysql_dbname_from_config()   { ini_get_value "$1" "${2:-production}" "resources.db.params.dbname"; }
extract_mysql_password_from_config() { ini_get_value "$1" "${2:-production}" "resources.db.params.password"; }

# Strip surrounding quotes from secrets copied from INI files.
sanitize_ini_secret() {
    local val="${1-}"
    val="$(printf '%s' "$val" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//')"
    if [ "${#val}" -ge 2 ]; then
        case "$val" in
            \"*\") val="${val#\"}"; val="${val%\"}" ;;
            \'*\') val="${val#\'}"; val="${val%\'}" ;;
        esac
    fi
    printf '%s' "$val"
}

# ---------------------------------------------------------------------------
# MySQL admin access for setup and upgrade.
#
# The working root password lives in root's ~/.my.cnf (mode 600, root only).
# The mysql client reads that file natively. Scripts ask for the password
# once, save it after MySQL accepts it, and ask again only when MySQL rejects
# the saved one.
# ---------------------------------------------------------------------------
mysql_admin_args=()
mysql_admin_pw=""

mysql_root_cnf_path() {
    local home
    home="$(getent passwd root 2>/dev/null | cut -d: -f6)"
    printf '%s/.my.cnf' "${home:-/root}"
}

# Run mysql or mysqldump with the access that resolve_mysql_admin found.
mysql_admin_run() {
    local bin="$1"
    shift
    if [ -n "$mysql_admin_pw" ]; then
        MYSQL_PWD="$mysql_admin_pw" "$bin" "${mysql_admin_args[@]}" "$@"
    else
        env -u MYSQL_PWD "$bin" "${mysql_admin_args[@]}" "$@"
    fi
}

# try_mysql_admin PASSWORD ARGS... keeps the access if MySQL accepts it.
try_mysql_admin() {
    mysql_admin_pw="$1"
    mysql_admin_args=("${@:2}")
    mysql_admin_run mysql -e "SELECT 1" >/dev/null 2>&1
}

# Save a verified root password to root's ~/.my.cnf. Other sections of an
# existing file are kept. The value is quoted so '#', ';' and spaces survive.
save_mysql_root_cnf() {
    local pw="$1"
    local cnf tmp escaped
    cnf="$(mysql_root_cnf_path)"
    escaped="$(printf '%s' "$pw" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g')"

    tmp="$(umask 077 && mktemp "${cnf}.XXXXXX")" || return 1
    {
        printf '[client]\nuser=root\npassword="%s"\n' "$escaped"
        if [ -f "$cnf" ]; then
            # Drop the old [client] section and keep everything else.
            awk '/^[[:space:]]*\[/{skip=($0 ~ /^[[:space:]]*\[client\]/)} !skip' "$cnf"
        fi
    } >"$tmp" || { rm -f "$tmp"; return 1; }
    chown root:root "$tmp" 2>/dev/null
    chmod 600 "$tmp"
    mv -f "$tmp" "$cnf"
}

# Read the root password from root's ~/.my.cnf [client] section.
read_mysql_root_cnf_password() {
    local cnf val
    cnf="$(mysql_root_cnf_path)"
    [ -r "$cnf" ] || return 1
    val="$(awk '
        /^[[:space:]]*\[/ { in_client = ($0 ~ /^[[:space:]]*\[client\]/); next }
        in_client && /^[[:space:]]*password[[:space:]]*=/ {
            sub(/^[[:space:]]*password[[:space:]]*=[[:space:]]*/, ""); print; exit
        }' "$cnf")"
    case "$val" in
        \"*\") val="${val#\"}"; val="${val%\"}"
               val="$(printf '%s' "$val" | sed -e 's/\\"/"/g' -e 's/\\\\/\\/g')" ;;
        *) val="$(sanitize_ini_secret "$val")" ;;
    esac
    printf '%s' "$val"
}

# resolve_mysql_admin [application.ini ...]
# Finds MySQL admin access without asking when it can. Order:
#   1. MYSQL_ROOT_PASSWORD from the environment
#   2. the password saved in root's ~/.my.cnf
#   3. root over the local socket with no password (auth_socket)
#   4. root credentials in any of the given application.ini files
#   5. /etc/mysql/debian.cnf (Debian maintenance account)
#   6. a prompt on the terminal, with a timeout, when one is attached
# A password from 1, 4 or 6 is saved to ~/.my.cnf once MySQL accepts it.
# Returns 1 when nothing works. mysql_admin_run then has no access.
resolve_mysql_admin() {
    local cnf pw ini ini_user attempt
    cnf="$(mysql_root_cnf_path)"

    # Password checks use --no-defaults. A password in ~/.my.cnf overrides
    # MYSQL_PWD, so a stale saved one would mask the password under test.
    pw="${MYSQL_ROOT_PASSWORD:-}"
    if [ -n "$pw" ] && try_mysql_admin "$pw" --no-defaults -u root; then
        print info "Using MySQL root password from MYSQL_ROOT_PASSWORD"
        save_mysql_root_cnf "$pw"
        return 0
    fi

    pw="$(read_mysql_root_cnf_password 2>/dev/null || true)"
    if [ -n "$pw" ]; then
        if try_mysql_admin "" --defaults-file="$cnf" -u root; then
            print info "Using saved MySQL root password from ${cnf}"
            return 0
        fi
        print warning "MySQL rejected the saved root password in ${cnf}."
    fi

    if try_mysql_admin "" --no-defaults -u root; then
        print info "Using MySQL root over the local socket"
        return 0
    fi

    for ini in "$@"; do
        [ -f "$ini" ] || continue
        ini_user="$(sanitize_ini_secret "$(extract_mysql_user_from_config "$ini" production 2>/dev/null || true)")"
        [ "$ini_user" = "root" ] || continue
        pw="$(sanitize_ini_secret "$(extract_mysql_password_from_config "$ini" production 2>/dev/null || true)")"
        if [ -n "$pw" ] && try_mysql_admin "$pw" --no-defaults -u root; then
            print info "Using MySQL root password from ${ini}"
            save_mysql_root_cnf "$pw"
            return 0
        fi
    done

    if [ -r /etc/mysql/debian.cnf ] && try_mysql_admin "" --defaults-file=/etc/mysql/debian.cnf; then
        print info "Using MySQL maintenance account from /etc/mysql/debian.cnf"
        return 0
    fi

    # Ask on the terminal when there is one. Works under `curl | bash` over
    # ssh. Cron has no terminal, so it skips straight past, and so does a run
    # marked unattended. The prompt gives up after 60 seconds without a key.
    if ! ui_unattended && (exec </dev/tty) 2>/dev/null; then
        for attempt in 1 2; do
            pw=""
            # One * per character, so the operator can see the typing arrive.
            printf 'MySQL root password (saved for next time, Enter to skip): ' >&2
            if ! _read_masked pw 60 </dev/tty; then
                echo >&2
                print warning "No answer in 60 seconds. Continuing without MySQL admin access."
                break
            fi
            echo >&2
            [ -n "$pw" ] || break
            if try_mysql_admin "$pw" --no-defaults -u root; then
                save_mysql_root_cnf "$pw" && print success "MySQL root password saved to ${cnf}"
                return 0
            fi
            print warning "MySQL rejected that password."
        done
    fi

    mysql_admin_args=()
    mysql_admin_pw=""
    return 1
}

# Log action to log file
log_action() {
    local message=$1
    local logfile="${log_file:-/tmp/ept-$(date +'%Y%m%d').log}"

    # Rotate if larger than 10MB
    if [ -f "$logfile" ] && [ $(stat -c %s "$logfile") -gt 10485760 ]; then
        mv "$logfile" "${logfile}.old"
    fi

    echo "$(date +'%Y-%m-%d %H:%M:%S') - $message" >>"$logfile"
}

# Helper for idempotent file writing
write_if_different() {
    local target="$1"
    local tmp
    tmp="$(mktemp)"
    cat >"$tmp"
    if [[ -f "$target" ]] && cmp -s "$tmp" "$target"; then
        rm -f "$tmp"
        return 1  # unchanged
    fi
    install -D -m 0644 "$tmp" "$target"
    rm -f "$tmp"
    return 0  # written/changed
}


# Setup ept cron job (classic crontab, idempotent)
setup_cron() {
    local ept_path="$1"
    local cron_job="* * * * * cd ${ept_path} && ./cron.sh"

    # The path goes into root's crontab unquoted, and cron reads % as a line
    # break. Refuse anything but letters, digits and . _ - / rather than run a
    # command nobody wrote.
    if [[ ! "$ept_path" =~ ^/[A-Za-z0-9._/-]+$ ]]; then
        print error "Cannot add a cron job for '${ept_path}'. The path may hold only letters, digits and . _ - /"
        return 1
    fi

    # Ensure cron.sh is executable
    chmod +x "${ept_path}/cron.sh"

    # Load current root crontab without failing if none exists
    local current_crontab
    current_crontab="$(crontab -l 2>/dev/null || true)"

    # Already present?
    if printf '%s\n' "$current_crontab" | grep -Fxq "$cron_job"; then
        print info "Cron job for EPT already active. Skipping."
        log_action "Cron job for EPT already active. Skipped."
        return 0
    fi

    # Remove any existing (active or commented) similar entry
    local updated_crontab
    updated_crontab="$(
        printf '%s\n' "$current_crontab" |
        sed -E "/^[[:space:]]*#?[[:space:]]*\*[[:space:]]\*[[:space:]]\*[[:space:]]\*[[:space:]]\*[[:space:]]+cd[[:space:]]+$(printf '%s' "${ept_path}" | sed -E 's|[][\\/.^$*+?(){}\|]|\\&|g')[[:space:]]+&&[[:space:]]+\\./cron\\.sh$/d"
    )"

    # Write back crontab with our job appended
    {
        printf '%s\n' "$updated_crontab"
        printf '%s\n' "$cron_job"
    } | crontab -

    print success "Cron job for EPT added/replaced in root's crontab."
    log_action "Cron job for EPT added/replaced in root's crontab."
}



ensure_path() {
    case ":$PATH:" in
        *":/usr/local/bin:"*) ;; # already present
        *) export PATH="/usr/local/bin:$PATH" ;;
    esac
}


ensure_switch_php() {
    if command -v switch-php >/dev/null 2>&1; then
        return 0
    fi
    echo "switch-php not found; installing…"
    download_file "/usr/local/bin/switch-php" "https://raw.githubusercontent.com/deforay/utility-scripts/master/php/switch-php"
    chmod +x /usr/local/bin/switch-php
}


# Lowest PHP release ePT accepts. 8.4.27 fixes PHP2Shell
# (CVE-2026-109618, CVE-2026-109619). Keep in step with "php" in composer.json
# and the 8.5 PHP_VERSION_ID check in constants.php.
EPT_MIN_PHP_VERSION="8.4.27"

# True when apt reads an active packages.sury.org/<component> source for
# <codename>: sury_source_active php|apache2 noble.
#
# Only what apt reads counts: sources.list, sources.list.d/*.list (uncommented
# deb lines) and sources.list.d/*.sources (deb822 stanzas of Types deb, not
# "Enabled: no", with fields that may continue onto following lines). A release
# upgrade comments third-party sources out, leaves .save and .distUpgrade
# copies behind, and keeps the old codename, so none of those count. Missing a
# deb822 source would add a second one with a different Signed-By, which apt
# rejects. The apt directory can be overridden with SURY_APT_DIR, for testing.
# The same function is in vlsm's scripts/shared-functions.sh and in
# utility-scripts' switch-php and lamp-setup.sh.
sury_source_active() {
    local component="$1" codename="$2" dir="${SURY_APT_DIR:-/etc/apt}" f
    local url="packages[.]sury[.]org/${component}([/[:space:]]|$)"

    for f in "$dir/sources.list" "$dir"/sources.list.d/*.list; do
        [ -f "$f" ] || continue
        grep -Eqs "^[[:space:]]*deb[[:space:]].*packages\\.sury\\.org/${component}/?[[:space:]]+${codename}([[:space:]]|$)" "$f" &&
            return 0
    done

    for f in "$dir"/sources.list.d/*.sources; do
        [ -f "$f" ] || continue
        # apt ignores carriage returns, so a file saved with CRLF line endings
        # still has blank lines between its stanzas. Strip them before awk splits.
        tr -d '\r' <"$f" | awk -v url="$url" -v cn="$codename" '
            BEGIN { RS = "" }
            {
                enabled = 1; found = 0; suite = 0; isdeb = 0; field = ""
                n = split($0, lines, "\n")
                for (i = 1; i <= n; i++) {
                    line = lines[i]
                    if (line ~ /^[[:space:]]*#/) continue
                    value = line
                    # A line starting with whitespace continues the field above it.
                    if (line !~ /^[[:space:]]/) {
                        field = tolower(line)
                        sub(/:.*/, "", field)
                        sub(/^[^:]*:/, "", value)
                        if (tolower(line) ~ /^enabled:[[:space:]]*no[[:space:]]*$/) enabled = 0
                    }
                    if (field == "uris" && line ~ url) found = 1
                    if (field == "suites" || field == "types") {
                        m = split(value, words, /[[:space:]]+/)
                        for (j = 1; j <= m; j++) {
                            if (field == "suites" && words[j] == cn) suite = 1
                            if (field == "types" && words[j] == "deb") isdeb = 1
                        }
                    }
                }
                if (enabled && found && suite && isdeb) { hit = 1; exit }
            }
            END { exit hit ? 0 : 1 }
        ' && return 0
    done

    return 1
}

# Removes the frozen ondrej PPA source for <component>. True when one was there.
remove_frozen_ppa() {
    local component="$1" f removed=1
    for f in /etc/apt/sources.list.d/ondrej-ubuntu-"${component}"-*; do
        [[ -e "$f" ]] || continue
        rm -f "$f"
        print info "Removed frozen PPA source $(basename "$f")"
        removed=0
    done
    return "$removed"
}

# Keeps the frozen PPA as the fallback only while it has a build for this
# release. ondrej/apache2 has none for 26.04, and a source with no build for
# the release makes every apt-get update fail. True when it removed one.
remove_frozen_ppa_without_build() {
    local component="$1" codename="$2" f
    for f in /etc/apt/sources.list.d/ondrej-ubuntu-"${component}"-*; do
        [[ -e "$f" ]] || continue
        if [[ "$(curl --proto '=https' --proto-redir '=https' -sSLI -o /dev/null --max-time 20 --retry 3 --retry-delay 2 -w '%{http_code}' \
            "https://ppa.launchpadcontent.net/ondrej/${component}/ubuntu/dists/${codename}/Release" 2>/dev/null)" == "404" ]]; then
            remove_frozen_ppa "$component"
            return
        fi
        return 1
    done
    return 1
}

# Use packages.sury.org/<component> (php or apache2) for this Ubuntu release, and
# retire the frozen ondrej/<component> Launchpad PPA as its notice says. Installed
# packages stay and get their next updates from sury. Only a 404 from sury means
# "no build for this release". Then, or when the signing key cannot be installed,
# the PPA stays while it still has a build for this release, since it serves its
# last packages and removing it would leave only the distro's.
use_sury_repo() {
    local component="$1" codename code keydeb
    local keyring=/usr/share/keyrings/debsuryorg-archive-keyring.gpg
    codename=$(lsb_release -cs)

    if ! sury_source_active "$component" "$codename"; then
        code=$(curl --proto '=https' --proto-redir '=https' -sSLI -o /dev/null --max-time 20 --retry 3 --retry-delay 2 -w '%{http_code}' \
            "https://packages.sury.org/${component}/dists/${codename}/Release" 2>/dev/null) || true
        if [[ "$code" == "404" ]]; then
            print warning "packages.sury.org/${component} has no build for '${codename}'; keeping the current packages."
            remove_frozen_ppa_without_build "$component" "$codename" || true
            return 0
        fi

        if [[ ! -s "$keyring" ]]; then
            # A fresh temp file rather than a fixed /tmp name, which another
            # local account could plant as a symlink before root writes to it.
            keydeb=$(mktemp --suffix=.deb) || return 1
            if ! curl --proto '=https' --proto-redir '=https' -fsSLo "$keydeb" https://packages.sury.org/debsuryorg-archive-keyring.deb ||
                ! dpkg -i "$keydeb" >/dev/null; then
                rm -f "$keydeb"
                print error "Could not install the packages.sury.org signing key."
                remove_frozen_ppa_without_build "$component" "$codename" || true
                return 1
            fi
            rm -f "$keydeb"
        fi

        print info "Adding packages.sury.org/${component} for '${codename}'"
        echo "deb [signed-by=${keyring}] https://packages.sury.org/${component}/ ${codename} main" \
            >"/etc/apt/sources.list.d/sury-${component}.list"
    fi

    # packages.sury.org is in place, so the frozen PPA can go.
    remove_frozen_ppa "$component" || true
}

# How Apache runs PHP now: mod_php, fpm or none. An enabled php<ver>.load means
# mod_php. An enabled php<ver>-fpm conf, or an enabled site that hands PHP to a
# php-fpm socket itself, means fpm. A server with both reports mod_php. The
# same rule is in utility-scripts' switch-php and lamp-setup.sh, which do not
# look at the sites.
php_web_handler() {
    local f
    for f in /etc/apache2/mods-enabled/php*.load; do
        [ -e "$f" ] && { echo mod_php; return 0; }
    done
    for f in /etc/apache2/conf-enabled/php*-fpm.conf; do
        [ -e "$f" ] && { echo fpm; return 0; }
    done
    if [ -n "$(php_fpm_site_branches)" ]; then
        echo fpm
        return 0
    fi
    echo none
}

# The PHP branches that enabled sites hand PHP to themselves, one per line:
# a SetHandler, ProxyPass or ProxyPassMatch (any case) to a
# unix:/run/php/...fpm.sock or /var/run/php/...fpm.sock socket. The unversioned php-fpm.sock link counts as the branch it points
# to. Other lines that mention a socket (ErrorLog, comments) do not count.
# No match is an empty answer, never an error.
php_fpm_site_branches() {
    local sock target
    {
        grep -hiE '^[[:space:]]*(sethandler|proxypass|proxypassmatch)[[:space:]].*unix:(/var)?/run/php/php[0-9.]*-?fpm\.sock([|"[:space:]\]|$)' \
            /etc/apache2/sites-enabled/*.conf 2>/dev/null |
            sed -nE 's#.*unix:((/var)?/run/php/php[0-9.]*-?fpm\.sock)([|"[:space:]\].*)?$#\1#p' |
            while read -r sock; do
                target="$(readlink -f "$sock" 2>/dev/null)" || target="$sock"
                basename "${target:-$sock}" | sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)-fpm\.sock$/\1/p'
            done | sort -u
    } || true
}

# The lamp-setup.sh flag for a setup run that was given neither --fpm nor
# --mod-php. A new machine (Apache runs no PHP, and no mod_php package is
# installed) gets PHP-FPM. Any other machine keeps how it runs PHP now, so the
# flag is empty and lamp-setup.sh keeps it too. Only an explicit flag changes
# the mode of a machine that already runs PHP.
new_install_handler_flag() {
    case "$(php_web_handler)" in
    fpm) echo "--fpm" ;;
    mod_php) echo "" ;;
    *)
        if dpkg-query -W -f='${db:Status-Status} ${Package}\n' 'libapache2-mod-php*' 2>/dev/null |
            grep -q '^installed '; then
            echo ""
        else
            echo "--fpm"
        fi
        ;;
    esac
}

# The PHP branches Apache hands requests to through PHP-FPM, one per line:
# from the enabled php<ver>-fpm confs and from sites that name a php-fpm
# socket themselves. Prints nothing under mod_php, so a php-fpm on a mod_php
# server is never reconfigured or reloaded, as before PHP-FPM support.
php_fpm_branches() {
    local f
    [ "$(php_web_handler)" = "fpm" ] || return 0
    {
        for f in /etc/apache2/conf-enabled/php*-fpm.conf; do
            [ -e "$f" ] || continue
            basename "$f" .conf | sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)-fpm$/\1/p'
        done
        php_fpm_site_branches
    } | sort -u || true
}

# Reload the php-fpm services Apache hands PHP to. PHP-FPM keeps its own
# OPcache and reads php.ini only when it starts or reloads, so an Apache reload
# alone leaves it serving the old code and the old settings. Under mod_php, or
# with no PHP in Apache, nothing is reloaded: a php-fpm that something else on
# the server uses is left alone. A stopped service is started. Returns 1, after
# a warning, when a service could not be reloaded or started.
reload_php_fpm() {
    local ver unit rc=0
    while read -r ver; do
        [ -n "$ver" ] || continue
        unit="php${ver}-fpm"
        if systemctl reload "$unit" 2>/dev/null || systemctl restart "$unit" 2>/dev/null; then
            log_action "Reloaded ${unit}"
        else
            print warning "Could not reload ${unit}, so PHP may still run the old code and settings. Run: sudo systemctl restart ${unit}"
            log_action "Reload of ${unit} failed"
            rc=1
        fi
    done < <(php_fpm_branches)
    return "$rc"
}

# True when the installed switch-php can move Apache to PHP-FPM itself.
# Copies older than that read --fpm as "also install php-fpm" and leave
# Apache on mod_php.
switch_php_supports_fpm() {
    local bin
    bin="$(command -v switch-php 2>/dev/null)" || return 1
    grep -q 'switch_apache_to_fpm' "$bin" 2>/dev/null
}

# Upgrade the installed PHP packages in place when the running PHP is older
# than EPT_MIN_PHP_VERSION. switch-php only checks major.minor, so a box on
# 8.4.x below the floor otherwise stays there.
# Usage: ensure_php_min_version [min_version]
ensure_php_min_version() {
    local min="${1:-$EPT_MIN_PHP_VERSION}"
    local branch="${min%.*}"
    local current pkgs

    current="$(php -r 'echo PHP_VERSION;' 2>/dev/null)"
    if [ -n "$current" ] && dpkg --compare-versions "$current" ge "$min"; then
        print success "PHP ${current} meets the minimum ${min}."
        return 0
    fi

    print info "PHP ${current:-unknown} is below ${min}. Upgrading the PHP ${branch} packages..."
    log_action "Upgrading PHP ${current:-unknown} to at least ${min}"

    pkgs="$(dpkg-query -W -f='${Package} ${Status}\n' "php${branch}*" "libapache2-mod-php${branch}" 2>/dev/null \
        | awk '/ install ok installed$/ {print $1}')"
    if [ -z "$pkgs" ]; then
        print error "No PHP ${branch} packages are installed, so there is nothing to upgrade."
        return 1
    fi

    apt-get update -y
    # shellcheck disable=SC2086
    DEBIAN_FRONTEND=noninteractive apt-get install -y --only-upgrade $pkgs || {
        print error "apt-get could not upgrade the PHP ${branch} packages."
        return 1
    }

    current="$(php -r 'echo PHP_VERSION;' 2>/dev/null)"
    if ! dpkg --compare-versions "${current:-0}" ge "$min"; then
        print error "PHP is still ${current:-unknown} after the upgrade. ePT needs ${min} or later."
        print error "Check that packages.sury.org/php is configured (/etc/apt/sources.list.d/sury-php.list), then run this script again."
        log_action "PHP upgrade stopped at ${current:-unknown}, below ${min}"
        return 1
    fi

    # mod_php and PHP-FPM keep the old binary loaded until they restart.
    restart_service apache || true
    if systemctl is-active --quiet "php${branch}-fpm" 2>/dev/null; then
        systemctl restart "php${branch}-fpm" || true
    fi

    print success "PHP upgraded to ${current}."
    log_action "PHP upgraded to ${current}"
}


ensure_composer() {
    ensure_path

    if command -v composer >/dev/null 2>&1; then
        echo "✓ Composer found: $(command -v composer)"
        return 0
    fi

    echo "Composer not on PATH. Using switch-php to install it…"
    ensure_switch_php

    TARGET_PHP="${TARGET_PHP:-${desired_php_version:-${PHP_VERSION:-8.4}}}"
    switch-php "$TARGET_PHP"

    # Re-check PATH; some cron envs miss /usr/local/bin, so add a safety symlink
    if ! command -v composer >/dev/null 2>&1; then
        if [ -x /usr/local/bin/composer ] && [ -w /usr/bin ]; then
            if [ ! -e /usr/bin/composer ] || [ "$(readlink -f /usr/bin/composer)" != "/usr/local/bin/composer" ]; then
            ln -sf /usr/local/bin/composer /usr/bin/composer
            fi
        fi
    fi

    # Fallback: verified install if still missing after switch-php
    if ! command -v composer >/dev/null 2>&1; then
    print warning "Composer still missing after switch-php; installing verified global composer…"

    sig="$(curl -fsSL --proto '=https' --tlsv1.2 https://composer.github.io/installer.sig)" || {
        print error "Failed to fetch Composer installer signature."; exit 1; }

    installer="$(mktemp)"
    curl -fsSL --proto '=https' --tlsv1.2 https://getcomposer.org/installer -o "$installer" || {
        print error "Failed to download Composer installer."; rm -f "$installer"; exit 1; }

    actual="$(php -r "echo hash_file('sha384', '${installer}');")"
    if [ "$sig" != "$actual" ]; then
        print error "Composer installer signature mismatch."; rm -f "$installer"; exit 1
    fi

    php "$installer" --no-ansi --quiet --install-dir=/usr/local/bin --filename=composer || {
        print error "Composer installation failed."; rm -f "$installer"; exit 1; }
    rm -f "$installer"
    fi
    print success "✓ Composer installed: $(command -v composer)"
    export COMPOSER_ALLOW_SUPERUSER=1
}


setup_mysql_config() {
    local config_file="$1"
    local mysql_cnf="/root/.my.cnf"
    
    if [ ! -f "$mysql_cnf" ] && [ -f "$config_file" ]; then
        local pw=$(php -r "error_reporting(0);\$c=@include '$config_file';echo isset(\$c['database']['password'])?trim(\$c['database']['password']):'';")
        if [ -n "$pw" ]; then
            cat > "$mysql_cnf" << 'EOF'
[client]
user=root
EOF
            printf "password=%s\n" "$pw" >> "$mysql_cnf"
            chmod 600 "$mysql_cnf"
            return 0
        fi
    fi
    return 1
}



# Configure PHP INI settings for production use
# php_memory_limit_mb <total RAM in MB>: the memory_limit for this machine, in MB.
#
# memory_limit is a ceiling for one request, not a reservation. An ordinary page
# peaks at a few tens of MB. The evaluation, report and export paths that need
# more raise their own limit with ini_set. But every PHP worker can reach the
# ceiling at once, and MySQL holds about half the machine, so a small machine
# gets a small ceiling. These are the InteLIS tiers. An unreadable RAM size
# counts as small, because guessing high is the worse mistake.
php_memory_limit_mb() {
    local total_mb="${1:-0}"
    if [ "$total_mb" -ge 16384 ]; then
        echo 2048
    elif [ "$total_mb" -ge 8192 ]; then
        echo 1024
    elif [ "$total_mb" -ge 4096 ]; then
        echo 512
    else
        echo 256
    fi
}

# Usage: configure_php_ini <php_version>
# Example: configure_php_ini 8.4
configure_php_ini() {
    local php_version="${1:-8.4}"

    print header "Configuring PHP ${php_version}"

    # switch-php drops /etc/php/${ver}/mods-available/99-custom-tuning.ini and phpenmods it,
    # which lands in conf.d/ and overrides every matching directive we set in php.ini below
    # (notably opcache.max_accelerated_files=4000 — far below ePT's ~8700-file footprint, causing
    # opcache thrash → slow-over-time → "had to restart Apache"). Disable it for both SAPIs so
    # our php.ini values actually take effect. switch-php re-enables on each run; this re-disables.
    local switch_php_override="/etc/php/${php_version}/mods-available/99-custom-tuning.ini"
    if [ -f "$switch_php_override" ]; then
        print info "Disabling switch-php's 99-custom-tuning.ini (overrides php.ini); settings now live in php.ini..."
        # Only SAPIs this PHP has: for a missing one phpdismod prints its
        # usage on stdout, which reads like an error in the upgrade log.
        local sapi
        for sapi in apache2 cli fpm; do
            [ "$sapi" = "fpm" ] && [ "$(php_web_handler)" != "fpm" ] && continue
            [ -d "/etc/php/${php_version}/${sapi}" ] || continue
            phpdismod -v "$php_version" -s "$sapi" 99-custom-tuning >/dev/null 2>&1 || true
        done
    fi

    local mem_total_kb mem_total_mb mem_limit_mb
    mem_total_kb=$(awk '/^MemTotal:/ {print $2}' /proc/meminfo 2>/dev/null || echo 0)
    mem_total_mb=$((${mem_total_kb:-0} / 1024))
    mem_limit_mb=$(php_memory_limit_mb "$mem_total_mb")
    print info "Detected ${mem_total_mb}MB RAM; setting memory_limit=${mem_limit_mb}M"

    # Define desired PHP settings
    local desired_error_reporting="error_reporting = E_ALL & ~E_DEPRECATED & ~E_STRICT & ~E_NOTICE & ~E_WARNING"
    local desired_display_errors="display_errors = Off"
    local desired_log_errors="log_errors = On"
    local desired_post_max_size="post_max_size = 1G"
    local desired_upload_max_filesize="upload_max_filesize = 1G"
    local desired_max_input_vars="max_input_vars = 10000"
    local desired_max_input_time="max_input_time = 300"
    local desired_max_execution_time="max_execution_time = 300"
    local desired_memory_limit="memory_limit = ${mem_limit_mb}M"
    local desired_session_auto_start="session.auto_start = 0"
    local desired_strict_mode="session.use_strict_mode = 1"
    local desired_sid_length="session.sid_length = 48"
    local desired_sid_bits="session.sid_bits_per_character = 6"
    local desired_gc_maxlifetime="session.gc_maxlifetime = 28800"
    # Blocks the PHP2Shell bypass vector reported on 2026-10-23. ePT does not use upload progress.
    local desired_upload_progress="session.upload_progress.enabled = 0"
    local desired_expose_php="expose_php = Off"
    local desired_opcache_enable="opcache.enable=1"
    local desired_opcache_enable_cli="opcache.enable_cli=0"
    local desired_opcache_memory="opcache.memory_consumption=256"
    local desired_opcache_max_files="opcache.max_accelerated_files=40000"
    local desired_opcache_validate="opcache.validate_timestamps=0"
    local desired_opcache_save_comments="opcache.save_comments=1"
    local desired_opcache_jit="opcache.jit=disable"
    local desired_opcache_interned="opcache.interned_strings_buffer=16"
    local desired_opcache_override="opcache.enable_file_override=1"

    # Inner function to update a single PHP ini file
    _update_php_ini_file() {
        local ini_file=$1
        local timestamp
        timestamp=$(date +%Y%m%d%H%M%S)
        local backup_file="${ini_file}.bak.${timestamp}"
        local changes_needed=false

        print info "Checking PHP settings in $ini_file..."

        # Check which settings are already correctly set
        local er_set de_set le_set pms_set umf_set miv_set mit_set met_set ml_set auto_start_set sm_set sid_len_set sid_bits_set gc_maxlifetime_set upload_progress_set expose_set
        local opcache_enable_set opcache_enable_cli_set opcache_memory_set opcache_max_files_set
        local opcache_validate_set opcache_save_comments_set opcache_jit_set opcache_interned_set opcache_override_set

        er_set=$(grep -q "^${desired_error_reporting}$" "$ini_file" && echo true || echo false)
        de_set=$(grep -q "^${desired_display_errors}$" "$ini_file" && echo true || echo false)
        le_set=$(grep -q "^${desired_log_errors}$" "$ini_file" && echo true || echo false)
        pms_set=$(grep -q "^${desired_post_max_size}$" "$ini_file" && echo true || echo false)
        umf_set=$(grep -q "^${desired_upload_max_filesize}$" "$ini_file" && echo true || echo false)
        miv_set=$(grep -q "^${desired_max_input_vars}$" "$ini_file" && echo true || echo false)
        mit_set=$(grep -q "^${desired_max_input_time}$" "$ini_file" && echo true || echo false)
        met_set=$(grep -q "^${desired_max_execution_time}$" "$ini_file" && echo true || echo false)
        ml_set=$(grep -q "^${desired_memory_limit}$" "$ini_file" && echo true || echo false)
        auto_start_set=$(grep -q "^${desired_session_auto_start}$" "$ini_file" && echo true || echo false)
        sm_set=$(grep -q "^${desired_strict_mode}$" "$ini_file" && echo true || echo false)
        sid_len_set=$(grep -q "^${desired_sid_length}$" "$ini_file" && echo true || echo false)
        sid_bits_set=$(grep -q "^${desired_sid_bits}$" "$ini_file" && echo true || echo false)
        gc_maxlifetime_set=$(grep -q "^${desired_gc_maxlifetime}$" "$ini_file" && echo true || echo false)
        upload_progress_set=$(grep -q "^${desired_upload_progress}$" "$ini_file" && echo true || echo false)
        expose_set=$(grep -q "^${desired_expose_php}$" "$ini_file" && echo true || echo false)
        opcache_enable_set=$(grep -q "^${desired_opcache_enable}$" "$ini_file" && echo true || echo false)
        opcache_enable_cli_set=$(grep -q "^${desired_opcache_enable_cli}$" "$ini_file" && echo true || echo false)
        opcache_memory_set=$(grep -q "^${desired_opcache_memory}$" "$ini_file" && echo true || echo false)
        opcache_max_files_set=$(grep -q "^${desired_opcache_max_files}$" "$ini_file" && echo true || echo false)
        opcache_validate_set=$(grep -q "^${desired_opcache_validate}$" "$ini_file" && echo true || echo false)
        opcache_save_comments_set=$(grep -q "^${desired_opcache_save_comments}$" "$ini_file" && echo true || echo false)
        opcache_jit_set=$(grep -q "^${desired_opcache_jit}$" "$ini_file" && echo true || echo false)
        opcache_interned_set=$(grep -q "^${desired_opcache_interned}$" "$ini_file" && echo true || echo false)
        opcache_override_set=$(grep -q "^${desired_opcache_override}$" "$ini_file" && echo true || echo false)

        # If ANY are missing, we need to rewrite
        if [ "$er_set" = false ] || [ "$de_set" = false ] || [ "$le_set" = false ] || [ "$pms_set" = false ] || [ "$umf_set" = false ] \
            || [ "$miv_set" = false ] || [ "$mit_set" = false ] || [ "$met_set" = false ] || [ "$ml_set" = false ] \
            || [ "$auto_start_set" = false ] || [ "$sm_set" = false ] || [ "$sid_len_set" = false ] || [ "$sid_bits_set" = false ] || [ "$gc_maxlifetime_set" = false ] \
            || [ "$upload_progress_set" = false ] || [ "$expose_set" = false ] \
            || [ "$opcache_enable_set" = false ] || [ "$opcache_enable_cli_set" = false ] || [ "$opcache_memory_set" = false ] \
            || [ "$opcache_max_files_set" = false ] || [ "$opcache_validate_set" = false ] || [ "$opcache_save_comments_set" = false ] || [ "$opcache_jit_set" = false ] \
            || [ "$opcache_interned_set" = false ] || [ "$opcache_override_set" = false ]; then
            changes_needed=true
            cp "$ini_file" "$backup_file"
            print info "Changes needed. Backup created at $backup_file"
        fi

        if [ "$changes_needed" = true ]; then
            local temp_file
            temp_file=$(mktemp)

            # Rewrite file, commenting old keys and inserting desired ones once
            while IFS= read -r line; do
                if [[ "$line" =~ ^[[:space:]]*error_reporting[[:space:]]*= ]] && [ "$er_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_error_reporting" >>"$temp_file"; er_set=true
                elif [[ "$line" =~ ^[[:space:]]*display_errors[[:space:]]*= ]] && [ "$de_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_display_errors" >>"$temp_file"; de_set=true
                elif [[ "$line" =~ ^[[:space:]]*log_errors[[:space:]]*= ]] && [ "$le_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_log_errors" >>"$temp_file"; le_set=true
                elif [[ "$line" =~ ^[[:space:]]*post_max_size[[:space:]]*= ]] && [ "$pms_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_post_max_size" >>"$temp_file"; pms_set=true
                elif [[ "$line" =~ ^[[:space:]]*upload_max_filesize[[:space:]]*= ]] && [ "$umf_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_upload_max_filesize" >>"$temp_file"; umf_set=true
                elif [[ "$line" =~ ^[[:space:]]*max_input_vars[[:space:]]*= ]] && [ "$miv_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_max_input_vars" >>"$temp_file"; miv_set=true
                elif [[ "$line" =~ ^[[:space:]]*max_input_time[[:space:]]*= ]] && [ "$mit_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_max_input_time" >>"$temp_file"; mit_set=true
                elif [[ "$line" =~ ^[[:space:]]*max_execution_time[[:space:]]*= ]] && [ "$met_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_max_execution_time" >>"$temp_file"; met_set=true
                elif [[ "$line" =~ ^[[:space:]]*memory_limit[[:space:]]*= ]] && [ "$ml_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_memory_limit" >>"$temp_file"; ml_set=true
                elif [[ "$line" =~ ^[[:space:]]*session\.auto_start[[:space:]]*= ]] && [ "$auto_start_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_session_auto_start" >>"$temp_file"; auto_start_set=true
                elif [[ "$line" =~ ^[[:space:]]*session\.use_strict_mode[[:space:]]*= ]] && [ "$sm_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_strict_mode" >>"$temp_file"; sm_set=true
                elif [[ "$line" =~ ^[[:space:]]*session\.sid_length[[:space:]]*= ]] && [ "$sid_len_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_sid_length" >>"$temp_file"; sid_len_set=true
                elif [[ "$line" =~ ^[[:space:]]*session\.sid_bits_per_character[[:space:]]*= ]] && [ "$sid_bits_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_sid_bits" >>"$temp_file"; sid_bits_set=true
                elif [[ "$line" =~ ^[[:space:]]*session\.gc_maxlifetime[[:space:]]*= ]] && [ "$gc_maxlifetime_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_gc_maxlifetime" >>"$temp_file"; gc_maxlifetime_set=true
                elif [[ "$line" =~ ^[[:space:]]*session\.upload_progress\.enabled[[:space:]]*= ]] && [ "$upload_progress_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_upload_progress" >>"$temp_file"; upload_progress_set=true
                elif [[ "$line" =~ ^[[:space:]]*expose_php[[:space:]]*= ]] && [ "$expose_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_expose_php" >>"$temp_file"; expose_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.enable[[:space:]]*= ]] && [ "$opcache_enable_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_enable" >>"$temp_file"; opcache_enable_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.enable_cli[[:space:]]*= ]] && [ "$opcache_enable_cli_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_enable_cli" >>"$temp_file"; opcache_enable_cli_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.memory_consumption[[:space:]]*= ]] && [ "$opcache_memory_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_memory" >>"$temp_file"; opcache_memory_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.max_accelerated_files[[:space:]]*= ]] && [ "$opcache_max_files_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_max_files" >>"$temp_file"; opcache_max_files_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.validate_timestamps[[:space:]]*= ]] && [ "$opcache_validate_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_validate" >>"$temp_file"; opcache_validate_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.save_comments[[:space:]]*= ]] && [ "$opcache_save_comments_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_save_comments" >>"$temp_file"; opcache_save_comments_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.jit[[:space:]]*= ]] && [ "$opcache_jit_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_jit" >>"$temp_file"; opcache_jit_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.interned_strings_buffer[[:space:]]*= ]] && [ "$opcache_interned_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_interned" >>"$temp_file"; opcache_interned_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.enable_file_override[[:space:]]*= ]] && [ "$opcache_override_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_override" >>"$temp_file"; opcache_override_set=true
                else
                    echo "$line" >>"$temp_file"
                fi
            done <"$ini_file"

            # Append any directives that were entirely missing
            [ "$er_set" = true ] || echo "$desired_error_reporting" >>"$temp_file"
            [ "$de_set" = true ] || echo "$desired_display_errors" >>"$temp_file"
            [ "$le_set" = true ] || echo "$desired_log_errors" >>"$temp_file"
            [ "$pms_set" = true ] || echo "$desired_post_max_size" >>"$temp_file"
            [ "$umf_set" = true ] || echo "$desired_upload_max_filesize" >>"$temp_file"
            [ "$miv_set" = true ] || echo "$desired_max_input_vars" >>"$temp_file"
            [ "$mit_set" = true ] || echo "$desired_max_input_time" >>"$temp_file"
            [ "$met_set" = true ] || echo "$desired_max_execution_time" >>"$temp_file"
            [ "$ml_set" = true ] || echo "$desired_memory_limit" >>"$temp_file"
            [ "$auto_start_set" = true ] || echo "$desired_session_auto_start" >>"$temp_file"
            [ "$sm_set" = true ] || echo "$desired_strict_mode" >>"$temp_file"
            [ "$sid_len_set" = true ] || echo "$desired_sid_length" >>"$temp_file"
            [ "$sid_bits_set" = true ] || echo "$desired_sid_bits" >>"$temp_file"
            [ "$gc_maxlifetime_set" = true ] || echo "$desired_gc_maxlifetime" >>"$temp_file"
            [ "$upload_progress_set" = true ] || echo "$desired_upload_progress" >>"$temp_file"
            [ "$expose_set" = true ] || echo "$desired_expose_php" >>"$temp_file"
            [ "$opcache_enable_set" = true ] || echo "$desired_opcache_enable" >>"$temp_file"
            [ "$opcache_enable_cli_set" = true ] || echo "$desired_opcache_enable_cli" >>"$temp_file"
            [ "$opcache_memory_set" = true ] || echo "$desired_opcache_memory" >>"$temp_file"
            [ "$opcache_max_files_set" = true ] || echo "$desired_opcache_max_files" >>"$temp_file"
            [ "$opcache_validate_set" = true ] || echo "$desired_opcache_validate" >>"$temp_file"
            [ "$opcache_save_comments_set" = true ] || echo "$desired_opcache_save_comments" >>"$temp_file"
            [ "$opcache_jit_set" = true ] || echo "$desired_opcache_jit" >>"$temp_file"
            [ "$opcache_interned_set" = true ] || echo "$desired_opcache_interned" >>"$temp_file"
            [ "$opcache_override_set" = true ] || echo "$desired_opcache_override" >>"$temp_file"

            # mktemp creates its file 0600, and mv carries that mode onto
            # php.ini. Apache and PHP-FPM read php.ini as root, so pages still
            # work, but every PHP process that runs as www-data (cron jobs,
            # scheduled tasks, other apps on the machine) then skips php.ini
            # and runs on PHP's built-in defaults. Keep the old file's mode
            # and owner.
            chmod --reference="$ini_file" "$temp_file" 2>/dev/null || chmod 0644 "$temp_file"
            chown --reference="$ini_file" "$temp_file" 2>/dev/null || true
            mv "$temp_file" "$ini_file"
            print success "Updated PHP settings in $ini_file"

            # Remove backup once successful
            if [ -f "$backup_file" ]; then
                rm "$backup_file"
                print info "Removed backup file $backup_file"
            fi
        else
            print info "PHP settings are already correctly set in $ini_file"
        fi

        # Earlier versions of this step left php.ini at 600, which copying the
        # mode above would keep. php.ini holds no secrets, and PHP's packages
        # install it 644, so make it readable by every account.
        local ini_mode
        ini_mode="$(stat -L -c '%a' "$ini_file" 2>/dev/null || echo "")"
        if [ -n "$ini_mode" ] && [ $((8#$ini_mode & 8#444)) -ne $((8#444)) ]; then
            if chmod a+r "$ini_file"; then
                print info "Made $ini_file readable by every account (it was ${ini_mode})."
            else
                print warning "Could not make $ini_file readable. Run: sudo chmod 644 $ini_file"
            fi
        fi
    }

    # Apply changes to PHP configuration files: the CLI's, and the web PHP's.
    # Under mod_php that is apache2/php.ini of this version, as it always was.
    # Under PHP-FPM it is fpm/php.ini of each branch Apache hands requests to,
    # which can differ from the CLI's. An fpm/php.ini that Apache does not use
    # is left alone.
    local handler phpini fpm_ver
    local -a ini_files=()
    handler="$(php_web_handler)"
    if [ "$handler" = "fpm" ]; then
        while read -r fpm_ver; do
            [ -n "$fpm_ver" ] && ini_files+=("/etc/php/${fpm_ver}/fpm/php.ini")
        done < <(php_fpm_branches)
    else
        ini_files+=("/etc/php/${php_version}/apache2/php.ini")
    fi
    ini_files+=("/etc/php/${php_version}/cli/php.ini")
    for phpini in "${ini_files[@]}"; do
        if [ -f "$phpini" ]; then
            _update_php_ini_file "$phpini"
        else
            print warning "PHP configuration file not found: $phpini"
        fi
    done
}


# --- Ensure OPcache is installed and enabled for the web PHP (don't rely on php -m) ---
# The web PHP is mod_php (the apache2 SAPI, desired_php_version, as always) or,
# where Apache runs PHP through PHP-FPM, the fpm SAPI of each branch it hands
# requests to. Each SAPI reads its own conf.d.
ensure_opcache() {
    local ver="${desired_php_version:-8.4}" target sapi pkg
    local -a targets=()

    if [ "$(php_web_handler)" = "fpm" ]; then
        while read -r target; do
            [ -n "$target" ] && targets+=("${target} fpm")
        done < <(php_fpm_branches)
    else
        targets+=("${ver} apache2")
    fi

    for target in "${targets[@]}"; do
        ver="${target% *}"
        sapi="${target#* }"
        pkg="php${ver}-opcache"
        if ls /etc/php/"${ver}"/"${sapi}"/conf.d/*opcache.ini >/dev/null 2>&1 &&
            dpkg-query -W -f='${Status}\n' "$pkg" 2>/dev/null | grep -q "install ok installed"; then
            print success "OPcache already installed and enabled for PHP ${ver} (${sapi}); skipping."
            continue
        fi

        # On PHP 8.5 OPcache is built in and there is no package; the enable
        # step still applies.
        if ! dpkg-query -W -f='${Status}\n' "$pkg" 2>/dev/null | grep -q "install ok installed"; then
            print info "Installing OPcache for PHP ${ver}…"
            apt-get update -y
            apt-get install -y "$pkg" || true
        fi

        if ! ls /etc/php/"${ver}"/"${sapi}"/conf.d/*opcache.ini >/dev/null 2>&1; then
            print info "Enabling OPcache for PHP ${ver} (${sapi})…"
            phpenmod -v "$ver" -s "$sapi" opcache 2>/dev/null || phpenmod opcache 2>/dev/null || true
        fi

        print success "OPcache is ready for PHP ${ver} (${sapi})."
    done
}

# Ensure Node.js 22.x is installed (pinned via NodeSource).
#
# Installed system-wide on purpose: chart rendering shells out to a bare `node`
# (proc_open in Pt_Reports_ChartRenderer_ChartJsNode) from www-data under Apache
# and from cron — neither sees a per-user nvm install, so nvm is deliberately
# not used here. Pinning to a major (vs the floating setup_lts.x) keeps the
# version deterministic, and we now upgrade an older major in place instead of
# only installing when node is entirely absent.
ensure_nodejs() {
    local node_major=22
    local current_major=0

    if command -v node &>/dev/null; then
        current_major="$(node -v 2>/dev/null | sed -E 's/^v([0-9]+).*/\1/')"
        if [[ "$current_major" =~ ^[0-9]+$ ]] && [ "$current_major" -ge "$node_major" ]; then
            print success "Node.js $(node -v) is already installed (>= ${node_major}.x)."
            return 0
        fi
        print info "Node.js $(node -v) is older than ${node_major}.x — upgrading..."
    else
        print info "Installing Node.js ${node_major}.x..."
    fi

    if command -v curl &>/dev/null; then
        curl -fsSL --proto '=https' --tlsv1.2 "https://deb.nodesource.com/setup_${node_major}.x" | bash -
        apt-get install -y nodejs
    else
        apt-get install -y nodejs npm
    fi

    if command -v node &>/dev/null; then
        print success "Node.js $(node -v) installed."
        log_action "Node.js $(node -v) installed."
    else
        print warning "Node.js installation failed. Chart rendering will fall back to JPGraph."
        log_action "Node.js installation failed."
        return 1
    fi
}

# Install npm packages for a given application path
install_npm_packages() {
    local app_path="${1:-.}"

    if ! command -v node &>/dev/null; then
        print warning "Node.js not available. Skipping npm install."
        return 1
    fi

    if [ ! -f "${app_path}/package.json" ]; then
        return 0
    fi

    cd "${app_path}"

    # Prefer `npm ci` for reproducible, lockfile-pinned installs: it installs the
    # exact vetted versions and refuses to drift onto a newer (or compromised)
    # release within the package.json caret ranges. Fall back to `npm install`
    # only when no lockfile is present.
    local npm_cmd="install"
    local lockfile="package.json"
    if [ -f "package-lock.json" ]; then
        npm_cmd="ci"
        lockfile="package-lock.json"
    elif [ -f "npm-shrinkwrap.json" ]; then
        npm_cmd="ci"
        lockfile="npm-shrinkwrap.json"
    fi

    # Skip the install entirely when node_modules already reflects the current
    # lockfile. `npm ci` wipes and rebuilds node_modules from scratch on EVERY
    # run, so without this guard every upgrade pays a full reinstall even when
    # nothing changed. We stamp the lockfile's checksum after a successful
    # install and short-circuit while it still matches.
    local stamp="node_modules/.ept-npm-stamp"
    local current_sum=""
    if command -v sha256sum &>/dev/null; then
        current_sum="$(sha256sum "${lockfile}" 2>/dev/null | awk '{print $1}')"
    fi
    if [ -d "node_modules" ] && [ -n "${current_sum}" ] && [ -f "${stamp}" ] \
        && [ "${current_sum}" = "$(cat "${stamp}" 2>/dev/null)" ]; then
        print info "npm packages already up to date (${lockfile} unchanged). Skipping install."
        return 0
    fi

    print info "Installing npm packages in ${app_path}..."
    # Lifecycle scripts stay off. skia-canvas ships its native binary as an
    # optional npm package, so no install script has to run.
    sudo -u www-data sh -c "npm ${npm_cmd} --omit=dev --ignore-scripts" 2>/dev/null \
        || npm "${npm_cmd}" --omit=dev --ignore-scripts

    # Record the lockfile checksum so the next upgrade can skip a no-op install.
    if [ -n "${current_sum}" ] && [ -d "node_modules" ]; then
        echo "${current_sum}" > "${stamp}"
        chown www-data:www-data "${stamp}" 2>/dev/null || true
    fi

    print success "npm packages installed."
    log_action "npm packages installed in ${app_path}."
}
