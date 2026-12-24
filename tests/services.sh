# The addresses of the Docker services the tests need, those the environment does not give.
# Sourced by make test and by tests/parallel.sh, from the root of the project: plain sh.

# Read from the Symfony CLI, for what does not run under it.
if [ -z "${DATABASE_URL:-}" ] && command -v symfony > /dev/null; then
    eval "$(symfony var:export --multiline 2> /dev/null)"
fi

# The CLI gives REDIS_URL only for a published port, which compose.override.yaml leaves out: the
# container's own address then, where the host reaches it (Linux). Without one the tests try
# 127.0.0.1:6379.
if [ -z "${REDIS_URL:-}" ]; then
    redis=$(docker compose ps -q redis 2> /dev/null)
    address=${redis:+$(docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}' "$redis" 2> /dev/null | cut -d' ' -f1)}
    if [ -n "$address" ]; then
        export REDIS_URL="redis://$address:6379"
    fi
    unset redis address
fi
