# The addresses of the Docker services the tests need, those the environment does not give.
# Sourced by make test and by tests/parallel.sh, from the root of the project: plain sh.

# The services of this checkout; a git worktree has none of its own, and uses the main checkout's.
main_checkout=$(git worktree list --porcelain 2> /dev/null | sed -n '1s/^worktree //p')
for checkout in . "$main_checkout"; do
    [ -d "$checkout" ] || continue

    # Read from the Symfony CLI, for what does not run under it. Never evaluated: the CLI does not
    # quote the values, and a shell would cut a URL at its first "&".
    if { [ -z "${DATABASE_URL:-}" ] || [ -z "${REDIS_URL:-}" ]; } && command -v symfony > /dev/null; then
        exports=$(cd "$checkout" && symfony var:export --multiline 2> /dev/null)
        for name in DATABASE_URL REDIS_URL; do
            [ -z "$(printenv "$name")" ] || continue
            value=$(printf '%s\n' "$exports" | sed -n "s/^export $name=//p")
            [ -z "$value" ] || export "$name=$value"
        done
    fi

    # The CLI gives REDIS_URL only for a published port, which compose.override.yaml leaves out: the
    # container's own address then, where the host reaches it (Linux). Without one the tests try
    # 127.0.0.1:6379.
    if [ -z "${REDIS_URL:-}" ]; then
        redis=$(cd "$checkout" && docker compose ps -q redis 2> /dev/null)
        address=${redis:+$(docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}' "$redis" 2> /dev/null | cut -d' ' -f1)}
        [ -z "$address" ] || export REDIS_URL="redis://$address:6379"
    fi
done
unset main_checkout checkout exports name value redis address
