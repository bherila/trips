#!/usr/bin/env bash
# scripts/deploy/quiesce-workers.sh against a fake /proc: it signals the workers, ignores
# other applications' processes, refuses to proceed while one of this application's
# Artisan processes is alive, and refuses unsafe paths before running anything.
set -euo pipefail

repository=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
script="$repository/scripts/deploy/quiesce-workers.sh"
temporary=$(mktemp -d)
trap 'rm -rf "$temporary"' EXIT

fail() {
    echo "FAIL: $*" >&2
    exit 1
}

make_process() {
    local root=$1 pid=$2 uid=$3 cwd=$4
    shift 4
    mkdir -p "$root/$pid"
    printf 'Name:\tfixture\nUid:\t%s\t%s\t%s\t%s\nState:\tS (sleeping)\nThreads:\t1\n' "$uid" "$uid" "$uid" "$uid" >"$root/$pid/status"
    ln -s "$cwd" "$root/$pid/cwd"
    printf '%s\0' "$@" >"$root/$pid/cmdline"
}

home="$temporary/home"
deploy_dir=example-laravel
candidate_path=.deployments/$deploy_dir/releases/candidate
candidate="$home/$candidate_path"
stable="$home/$deploy_dir"
proc="$temporary/proc"
mkdir -p "$candidate" "$stable" "$proc" "$temporary/other-app"
touch "$candidate/artisan" "$stable/artisan" "$temporary/other-app/artisan"

fake_php="$temporary/php"
cat >"$fake_php" <<'PHP'
#!/usr/bin/env bash
printf '%s|%s\n' "$PWD" "$*" >>"$FAKE_PHP_LOG"
PHP
chmod +x "$fake_php"
export FAKE_PHP_LOG="$temporary/php.log"

quiesce() {
    HOME="$home" DEPLOY_QUIESCE_PROC_ROOT="$proc" DEPLOY_QUIESCE_UID=123 DEPLOY_QUIESCE_TIMEOUT_SECONDS=0 \
        bash "$script" "$@"
}

quiesce "$candidate_path" "$fake_php" "$deploy_dir" >/dev/null || fail 'an idle application was not proved quiet'
grep -qxF "$(cd "$stable" && pwd -P)|artisan queue:restart --no-ansi" "$FAKE_PHP_LOG" || fail 'queue:restart was not run from the stable release'
echo "workers are signalled from the stable release"

make_process "$proc" 201 123 "$temporary/other-app" php artisan queue:work
make_process "$proc" 202 456 "$stable" php artisan queue:work
quiesce "$candidate_path" "$fake_php" "$deploy_dir" >/dev/null \
    || fail "another application's worker, or another user's, blocked the deploy"
echo "other applications' and users' processes are ignored"

for case in stable-cwd absolute-artisan release-cwd; do
    case $case in
        stable-cwd) make_process "$proc" 301 123 "$stable" php artisan queue:work ;;
        absolute-artisan) make_process "$proc" 301 123 "$home" php "$stable/artisan" queue:work ;;
        release-cwd)
            mkdir -p "$home/.deployments/$deploy_dir/releases/previous"
            touch "$home/.deployments/$deploy_dir/releases/previous/artisan"
            make_process "$proc" 301 123 "$home/.deployments/$deploy_dir/releases/previous" php artisan schedule:run
            ;;
    esac
    if quiesce "$candidate_path" "$fake_php" "$deploy_dir" >"$temporary/out" 2>&1; then
        fail "a live worker of this application was accepted ($case)"
    fi
    grep -qF 'still owns Artisan process(es)' "$temporary/out" || fail "unexpected refusal ($case): $(cat "$temporary/out")"
    rm -rf "${proc:?}/301"
done
echo "a live worker of this application stops the deploy"

: >"$FAKE_PHP_LOG"
for args in \
    "../$candidate_path|$fake_php|$deploy_dir" \
    ".deployments/other/releases/candidate|$fake_php|$deploy_dir" \
    ".deployments/$deploy_dir/releases/..|$fake_php|$deploy_dir" \
    "$candidate_path|php|$deploy_dir" \
    "$candidate_path|$fake_php|../$deploy_dir" \
    "$candidate_path|$fake_php|"; do
    IFS='|' read -r a b c <<<"$args"
    if quiesce "$a" "$b" "$c" >/dev/null 2>&1; then
        fail "unsafe arguments were accepted: $args"
    fi
done
[ ! -s "$FAKE_PHP_LOG" ] || fail 'PHP ran before the arguments were validated'
echo "unsafe paths are refused before PHP runs"

echo "quiesce-workers.sh checks passed"
