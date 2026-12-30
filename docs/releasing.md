# Versions and releases

The application has one version, in the file `VERSION` at the root of the project: `1.4.2`, three
numbers ([semantic versioning](https://semver.org)). It is the application's: a package has a version
of its own ([Packages](packages.md)), and so has the REST API (`/api/v1`).

## Which number changes

| Number | When | Example |
|---|---|---|
| The first | Whoever runs or uses the application has something to do, or something stops working: a setting renamed, an API answer changed, a package format no longer read | `1.4.2` → `2.0.0` |
| The second | Something new, all the rest as before | `1.4.2` → `1.5.0` |
| The third | Only corrections | `1.4.2` → `1.4.3` |

A migration alone changes none of them: the stack runs it as it starts.

## Where it shows

| Where | What |
|---|---|
| The footer | `v1.4.2`, to whoever may manage the model (`admin.metadata`) and to the system admins on the console; with the commit on hover. Never to the others, nor before signing in |
| `symfony console system:version` | `1.4.2 (3f2a91c)`, the commit in an image built by `make stack-up`; `--short` for the number alone |
| `/mcp` | `serverInfo.version` |
| A template | `{{ app_version.number }}`, `{{ app_version.commit }}`, or `{{ app_version }}` for both |
| A service | Inject `App\Shared\AppVersion` |
| The configuration | `%app.version%` |

The commit comes from `APP_COMMIT`, set in the image as it is built; `-dirty` at its end tells of
changes not committed, which are in the image. In development it is empty.

## Releasing one

On a branch, as any change:

1. write the new number in `VERSION`;
2. in `CHANGELOG.md`, give the lines under "Unreleased" a heading with that number, and leave an empty
   "Unreleased" above.

Once merged into `main`, tag the merge and push the tag:

```bash
git tag -a "v$(cat VERSION)" -m "Version $(cat VERSION)"
git push origin "v$(cat VERSION)"
```

A server then updates to it with `git fetch --tags && git checkout v1.4.2 && make stack-up`
([Deploying with Docker](deployment.md#updating)).

## The public image

The image anyone can download, `ghcr.io/fedale/telaium`, with the stack of `docker/standalone/compose.yaml`
([Deploying with Docker](deployment.md#from-the-public-image)). **It is not published yet**: the steps, for the day it is.

1. Build it from the tag, for this computer, and try it: `make public-image RELEASE=v1.21.0`, then, in an empty directory
   with a copy of `compose.yaml`, `TELAIUM_VERSION=1.21.0 docker compose up -d --wait`.
2. Publish it for both processors, from the same files (`var/public-image/<commit>`), after a `docker login ghcr.io`:

   ```bash
   docker buildx build --platform linux/amd64,linux/arm64 --target prod --push \
       --build-arg APP_VERSION=1.21.0 --build-arg APP_COMMIT=<commit> \
       -t ghcr.io/fedale/telaium:1.21.0 -t ghcr.io/fedale/telaium:latest var/public-image/<commit>
   ```

The image is built from a commit, never from the working copy, so uncommitted changes and local settings stay out of
it. The committed `.env` goes in, as the defaults: it must hold nothing private. Neither may the history of the
repository, the day that is public too.

Telaium is under the [MIT licence](../LICENSE), and so must everything in the image allow it: a library under the GPL
stays out (`composer licenses --no-dev` lists them). `composer audit --no-dev` must find nothing.
