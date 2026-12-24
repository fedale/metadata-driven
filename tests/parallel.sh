#!/usr/bin/env bash
#
# Runs the test files several at a time, each worker with a TEST_TOKEN of its own: a database
# created here and dropped at the end, a cache, drafts and a temporary directory (tests/bootstrap.php).
#
#   bash tests/parallel.sh [path]     (make test-parallel)
#
# path is a directory or a file under tests/, all of them by default; JOBS is the number of workers.
# DATABASE_URL comes from the environment, else from the Symfony CLI. The output of each file is kept in
# var/test-parallel/, until the next run.

set -u
cd "$(dirname "$0")/.." || exit 1

# One file, in the worker xargs gives it: a line "ok|FAIL <seconds> <file>" in the results.
if [ "${1:-}" = --one ]; then
    file=$2
    log=$LOGS/$(printf %s "$file" | tr / _).log
    start=$SECONDS
    if TEST_TOKEN=${TOKEN}_$((WORKER + 1)) php bin/phpunit --do-not-record-test-run-history --colors=never "$file" > "$log" 2>&1 < /dev/null; then
        result=ok
    else
        result=FAIL
        echo "FAIL $file"
    fi
    echo "$result $((SECONDS - start)) $file" >> "$LOGS/results"
    exit 0
fi

cores=$(nproc 2> /dev/null || echo 4)
JOBS=${JOBS:-$((cores < 8 ? cores : 8))}
if ! [[ $JOBS =~ ^[1-9][0-9]?$ ]]; then
    echo "JOBS is a number of workers, from 1 to 99: \"$JOBS\" is not." >&2
    exit 2
fi
mapfile -t files < <(find "${1:-tests}" -name '*Test.php' | sort)
if [ ${#files[@]} -eq 0 ]; then
    echo "No test file in ${1:-tests}." >&2
    exit 2
fi

export LOGS=$PWD/var/test-parallel
mkdir -p "$LOGS"
exec 9> "$LOGS/lock"
if ! flock -n 9; then
    echo 'Another make test-parallel is running in this checkout.' >&2
    exit 2
fi
: > "$LOGS/results"

# The checkout's own, so that two worktrees on one database server never share a database; the
# same at each run, so that the directories are used again.
TOKEN=$(printf '_p%05x' $(($(printf %s "$PWD" | cksum | cut -d' ' -f1) % 0x100000)))
export TOKEN

console() {
    php bin/console --env=test --no-interaction --quiet "$@" < /dev/null
}

create_database() {
    export TEST_TOKEN=${TOKEN}_$1
    # One left by a run that was killed.
    console doctrine:database:drop --force --if-exists \
        && console doctrine:database:create \
        && console dbal:run-sql 'CREATE SCHEMA IF NOT EXISTS core' \
        && console doctrine:migrations:migrate --allow-no-migration \
        && console dbal:run-sql -- "$(cat tests/default_workspace_schema.sql)" \
        || { echo "Worker $1 has no database." >&2; return 1; }
}

drop_databases() {
    trap - EXIT
    # Interrupted while it creates them: once they are there.
    wait
    for i in $(seq "$JOBS"); do
        TEST_TOKEN=${TOKEN}_$i console doctrine:database:drop --force --if-exists &
    done
    wait
}
trap drop_databases EXIT
trap 'exit 130' INT TERM

# Read, not run under `symfony run`: a Ctrl+C would end the CLI and leave this script running.
if [ -z "${DATABASE_URL:-}" ] && command -v symfony > /dev/null; then
    eval "$(symfony var:export --multiline 2> /dev/null)"
fi

# The Symfony CLI gives REDIS_URL only for a published port, which compose.override.yaml leaves
# out: the container's own address then, where the host reaches it (Linux).
if [ -z "${REDIS_URL:-}" ]; then
    redis=$(docker compose ps -q redis 2> /dev/null)
    address=${redis:+$(docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}' "$redis" 2> /dev/null | cut -d' ' -f1)}
    if [ -n "$address" ]; then
        export REDIS_URL=redis://$address:6379
    fi
fi

echo "Creating $JOBS test databases..."
# Once for all: the workers would build the same container at the same time.
console cache:warmup || exit 1
pids=()
for i in $(seq "$JOBS"); do
    create_database "$i" &
    pids+=($!)
done
for pid in "${pids[@]}"; do
    wait "$pid" || exit 1
done

echo "Running ${#files[@]} test files, $JOBS at a time..."
printf '%s\0' "${files[@]}" | xargs -0 -n1 -P"$JOBS" --process-slot-var=WORKER bash tests/parallel.sh --one

# Each failure in short: its whole output may dump a page, and traces the vendors' code.
while read -r _ _ file; do
    log=$LOGS/$(printf %s "$file" | tr / _).log
    printf '\n%s\n%s\n' "== $file" "   $log"
    { sed -n '/^There w/,$p' "$log" | grep . || tail -n 20 "$log"; } | grep -v "^$PWD/vendor/" | cut -c1-200 | head -n 40
done < <(grep '^FAIL' "$LOGS/results")

# A file with no result, or two, is as much a failure as one that failed.
failed=$(grep -c '^FAIL' "$LOGS/results")
unrun=$(diff <(printf '%s\n' "${files[@]}") <(cut -d' ' -f3- "$LOGS/results" | sort))
if [ -n "$unrun" ]; then
    printf '\nFiles not run (<), or run twice (>):\n%s\n' "$(grep '^[<>]' <<< "$unrun")"
fi

counts=$(for file in "${files[@]}"; do
    grep -hE '^(OK \(|Tests: )' "$LOGS/$(printf %s "$file" | tr / _).log" 2> /dev/null
done | sed -E 's/^OK \(([0-9]+) tests?.*/Tests: \1/' | awk '
    { if (match($0, /Tests: [0-9]+/)) tests += substr($0, RSTART + 7, RLENGTH - 7) }
    { if (match($0, /Skipped: [0-9]+/)) skipped += substr($0, RSTART + 9, RLENGTH - 9) }
    END { printf "%d tests", tests; if (skipped) printf " (%d skipped)", skipped }')
printf '\n%s in %d files, %d failed, in %d s.\n' "$counts" "${#files[@]}" "$failed" "$SECONDS"

[ "$failed" -eq 0 ] && [ -z "$unrun" ]
