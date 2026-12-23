#!/usr/bin/env bash
# The shared deploy action's quiesce-script (.github/workflows/deploy.yml).
#
# Runs after the action has paused this application's cron and put the old release in
# maintenance, before any database change. Asks queue workers to stop after their current
# job, then waits until no Artisan process of this application (the stable directory or
# any release under .deployments/<deploy-dir>/releases) is left. Fails, and so stops the
# deploy before migrating, if one is still running after the timeout.
#
#   quiesce-workers.sh <candidate-path> <php> <stable-path>
#
# Paths are relative to the account home. The stable path is the deploy directory.
set -euo pipefail

if [ "$#" -ne 3 ]; then
    echo "usage: quiesce-workers.sh <candidate-path> <php> <stable-path>" >&2
    exit 2
fi

candidate_path=$1
php=$2
stable_path=$3

case $stable_path in '' | .* | */* | *[!A-Za-z0-9._-]*) echo "::error::Unsafe stable path '$stable_path'." >&2; exit 2 ;; esac
deploy_dir=$stable_path
candidate_prefix=.deployments/$deploy_dir/releases/
case $candidate_path in "$candidate_prefix"*) ;; *) echo "::error::Unexpected candidate path '$candidate_path'." >&2; exit 2 ;; esac
candidate_release=${candidate_path#"$candidate_prefix"}
case $candidate_release in '' | .* | */* | *[!A-Za-z0-9._-]*) echo "::error::Unsafe candidate release name." >&2; exit 2 ;; esac
case $php in
    /*) ;;
    *) echo "::error::PHP must be an absolute path." >&2; exit 2 ;;
esac
[ -x "$php" ] || { echo "::error::PHP is not executable." >&2; exit 1; }

candidate_root=$(readlink -f -- "$HOME/$candidate_path")
stable_root=$(readlink -f -- "$HOME/$stable_path")
releases_root=$(readlink -f -- "$HOME/.deployments/$deploy_dir/releases")
[ -f "$candidate_root/artisan" ] || { echo "::error::Candidate has no artisan file." >&2; exit 1; }
[ -f "$stable_root/artisan" ] || { echo "::error::Stable release has no artisan file." >&2; exit 1; }
[ -d "$releases_root" ] || { echo "::error::The releases directory is unavailable." >&2; exit 1; }
[[ $candidate_root == "$releases_root/"* ]] || { echo "::error::Candidate is outside the releases directory." >&2; exit 1; }

timeout=${DEPLOY_QUIESCE_TIMEOUT_SECONDS:-330}
interval=${DEPLOY_QUIESCE_INTERVAL_SECONDS:-2}
[[ $timeout =~ ^[0-9]+$ ]] || { echo "::error::Quiescence timeout must be numeric." >&2; exit 2; }
[[ $interval =~ ^[1-9][0-9]*$ ]] || { echo "::error::Quiescence interval must be positive." >&2; exit 2; }

proc_root=${DEPLOY_QUIESCE_PROC_ROOT:-/proc}
expected_uid=${DEPLOY_QUIESCE_UID:-$(id -u)}
[ -d "$proc_root" ] || { echo "::error::Process filesystem is unavailable." >&2; exit 1; }

# /proc entries can disappear between any two reads. Only a vanished process
# or a freshly proved same-user terminal state with no remaining live threads
# can be ignored after inspection fails.
process_has_exited() {
    local process=$1 process_state
    [ -d "$process" ] || return 0
    process_state=$(awk '$1 == "Uid:" { uid = $2 } $1 == "State:" { state = $2 } $1 == "Threads:" { threads = $2 } END { print uid ":" state ":" threads }' "$process/status" 2>/dev/null) || process_state=
    # A zombie group leader can still have running peer threads. Require a
    # single remaining (terminal) thread before considering the process exited.
    case $process_state in "$expected_uid:Z:1" | "$expected_uid:X:1") return 0 ;; esac
    # Reaping can also race the fresh status read itself.
    [ ! -d "$process" ]
}

scan_owned_artisan() {
    owned=()
    local process pid process_uid argument is_artisan artisan_argument artisan_path cwd
    for process in "$proc_root"/[0-9]*; do
        [ -d "$process" ] || continue
        pid=${process##*/}
        [ -r "$process/status" ] || continue
        if ! process_uid=$(awk '$1 == "Uid:" { print $2; exit }' "$process/status" 2>/dev/null); then
            process_has_exited "$process" && continue
            echo "::error::Cannot inspect the user of process $pid." >&2
            return 1
        fi
        [ "$process_uid" = "$expected_uid" ] || continue

        [ -f "$process/cmdline" ] && [ -r "$process/cmdline" ] || {
            process_has_exited "$process" && continue
            echo "::error::Cannot inspect same-user PHP process $pid." >&2
            return 1
        }
        arguments=()
        if ! mapfile -d '' -t arguments <"$process/cmdline"; then
            process_has_exited "$process" && continue
            echo "::error::Cannot read the command line of same-user process $pid." >&2
            return 1
        fi
        if [ "${#arguments[@]}" -eq 0 ]; then
            # A terminated group leader loses cmdline while peer threads can
            # still execute. Empty identity cannot prove the group unrelated.
            process_has_exited "$process" && continue
            echo "::error::Cannot inspect the empty command line of same-user process $pid." >&2
            return 1
        fi
        is_artisan=false
        artisan_argument=
        for argument in "${arguments[@]+"${arguments[@]}"}"; do
            case $argument in
                artisan | */artisan) is_artisan=true; artisan_argument=$argument; break ;;
            esac
        done
        [ "$is_artisan" = true ] || continue

        cwd=$(readlink -f -- "$process/cwd" 2>/dev/null || true)
        [ -n "$cwd" ] || {
            process_has_exited "$process" && continue
            echo "::error::Cannot inspect the working directory of Artisan process $pid." >&2
            return 1
        }
        case $artisan_argument in
            /*) artisan_path=$(readlink -f -- "$artisan_argument" 2>/dev/null || true) ;;
            *) artisan_path=$(readlink -f -- "$cwd/$artisan_argument" 2>/dev/null || true) ;;
        esac
        [ -n "$artisan_path" ] || {
            process_has_exited "$process" && continue
            echo "::error::Cannot resolve the Artisan path of same-user process $pid." >&2
            return 1
        }
        if [ "$cwd" = "$stable_root" ] || [[ $cwd == "$stable_root/"* ]] \
            || [[ $cwd == "$releases_root/"* ]] \
            || [ "$artisan_path" = "$stable_root/artisan" ] \
            || [[ $artisan_path == "$releases_root/"* ]]; then
            owned+=("$pid")
        fi
    done
}

# queue:restart stores its signal in the application's cache, which every release shares
# through storage/ (or a shared cache store). A worker finishes its current job before it
# sees the signal, so the bounded process check below is still required.
(
    cd "$stable_root"
    "$php" artisan queue:restart --no-ansi
)

deadline=$(( $(date +%s) + timeout ))
while true; do
    scan_owned_artisan
    if [ "${#owned[@]}" -eq 0 ]; then
        echo "Queue and scheduled Artisan processes are drained."
        break
    fi
    if [ "$(date +%s)" -ge "$deadline" ]; then
        echo "::error::This application still owns Artisan process(es) after ${timeout}s: ${owned[*]}." >&2
        exit 1
    fi
    sleep "$interval"
done
