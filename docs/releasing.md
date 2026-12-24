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
