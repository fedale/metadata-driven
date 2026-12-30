#!/usr/bin/env bash
#
# Builds the public image from a commit (git archive), for this computer's processor:
#
#   docker/standalone/build.sh <tag, branch or commit>     (make public-image RELEASE=v1.21.0)
#
# It is tagged with the version of that commit, and published nowhere: docs/releasing.md.
set -euo pipefail
cd "$(dirname "$0")/../.."

release=${1:?the release, a tag or a commit}
image=${PUBLIC_IMAGE:-ghcr.io/fedale/telaium}
commit=$(git rev-parse --verify --quiet "$release^{commit}") || { echo "No release \"$release\"." >&2; exit 1; }
version=$(git show "$commit:VERSION")

# Kept in var/, one per commit: building again starts from the same files.
context=var/public-image/${commit:0:12}
mkdir -p "$context"
git archive "$commit" | tar -x -C "$context"

docker build --target prod --build-arg APP_COMMIT="${commit:0:8}" --build-arg APP_VERSION="$version" \
    --tag "$image:$version" "$context"
echo "Built $image:$version from $release (${commit:0:8})."
