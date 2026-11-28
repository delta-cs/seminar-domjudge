# Docker images

The images the seminar runs on, built from this repository and published to the GitHub
Container Registry:

| Image | Contents |
|---|---|
| `ghcr.io/delta-cs/seminar-domserver` | the web interface and API (nginx, PHP-FPM) |
| `ghcr.io/delta-cs/seminar-judgehost` | the judge daemon with the judging chroot and all the seminar's languages |
| `ghcr.io/delta-cs/seminar-domjudge-contributor` | the development image `docker-compose.yml` uses |

They used to be built in the separate `delta-cs/seminar-domjudge-packaging` repository and
pushed to Docker Hub as `deltacs/seminar-*`. The runtime behaviour is unchanged: the same
base system and packages, environment variables, ports, volumes, entrypoints and
healthcheck, so existing compose and stack files only need the new image name.

Image tags follow the fork's own release numbers (`0.5.4`, `0.6.0`, …).

## Building with GitHub Actions

Actions → **Docker images** → **Run workflow**:

- **ref**: the commit, branch or tag to build (empty builds the branch selected in the form)
- **version**: the image tag, e.g. `0.6.0`
- which images to build, and whether to move `latest`
- **rebuild_chroot**: build the judging chroot even if it is unchanged, e.g. to pick up
  Ubuntu security updates in it

Each ticked image is built, smoke-tested (`build.sh --test`: the domserver must start against
MySQL and answer the API, the judgehost chroot must contain every language) and only then pushed.

### Caching

- **Build cache:** BuildKit keeps it in the registry as `<image>:buildcache`, so unchanged
  steps (the package installs, the TeX Live of the manual) are not redone on the next run.
  The images are pushed by BuildKit itself, so unchanged layers keep their digests and the
  servers only pull the layers that changed.
- **Judging chroot:** it is its own image, `seminar-judgehost-chroot:<hash>`. The hash covers
  what the chroot is made from: `misc-tools/dj_make_chroot.in`, `misc-tools/dj_run_chroot.in`,
  `judgehost/chroot.sh` and the build stage of `judgehost/Dockerfile` (base image and packages).
  When an image with that hash exists, it is reused; otherwise it is built (about 20 minutes)
  and pushed. A release that does not touch those files therefore ships the same 3 GB chroot
  layer, which the judgehosts already have. Ubuntu packages in the chroot are only updated
  when the chroot is rebuilt: change one of those files or tick **rebuild_chroot**.

A release with an unchanged chroot builds in a few minutes; the very first build, or one with
a new chroot, takes about 35 minutes.

## Building locally

```shell
docker/build.sh 0.6.0                                    # domserver + judgehost from HEAD
docker/build.sh --test 0.6.0                             # ... and smoke-test them
docker/build.sh --ref 9.0.2 --images judgehost 0.6.0     # one image from another ref
docker/build.sh --images contributor 0.6.0               # the development image
docker/build.sh --push --latest 0.6.0                    # push (after: docker login ghcr.io)
```

The script packs the chosen commit with `git archive`, so only committed files go into an
image; local secrets and uncommitted changes never do. Building the judging chroot runs a
privileged container, because `dj_make_chroot` needs `/proc`. Locally the chroot image is
reused when it exists locally or can be pulled; `--rebuild-chroot` forces a new one, and
`--cache` uses the registry build cache as the workflow does (it needs a `docker-container`
buildx builder).

## What is where

- `domserver/`: two-stage build. The first stage configures and builds DOMjudge and its
  manual; the second is the runtime with nginx, PHP-FPM and supervisor. `scripts/start.d/`
  runs at start-up (timezone, database set-up, Symfony cache).
- `judgehost/`: the `judgehost-build` stage of `Dockerfile` builds the judgehost. Run as a
  privileged container, its `chroot.sh` creates the judging chroot with `dj_make_chroot` and
  adds the extra languages (.NET, Node, Rust, Kotlin, Lua, Go, PHP, TypeScript); `build.sh`
  turns the result into the chroot image. The final stage copies in the chroot image and
  the built judgehost.
- `contributor/`: the development image; it mounts the repository and installs DOMjudge in
  maintainer mode.
- `deployment/`: templates for the production swarm stack (domserver and database) and the
  judgehosts (compose).

## Versions

Everything that would otherwise float is pinned:

- the Ubuntu base image, by dated tag and digest
  (`ubuntu:noble-20261024.1@sha256:…`) in every Dockerfile
- the .NET SDK, Kotlin and TypeScript versions at the top of `judgehost/chroot.sh`
- the GitHub Actions, by commit, and the buildx and BuildKit versions in the workflow

Ubuntu packages come from the archive at build time, as before. To update the base image,
pick a newer `noble-YYYYMMDD` tag from Docker Hub and replace the tag and digest in all four
`FROM` lines.

## Deploying

The production stack (`deployment/stack.yml.template`) and judgehosts
(`deployment/compose.yml.template`):

```shell
docker context create <name> --docker "host=ssh://<user>@<host>:<port>"
docker --context <name> stack deploy --compose-file stack.yml --prune --with-registry-auth pardubicky-hacker
docker --context <name> compose --file compose.yml --project-name pardubicky-hacker up --detach --remove-orphans
```

If the packages on ghcr.io are private, log in on the servers first with
`docker login ghcr.io` (a token with `read:packages`), or make the packages public in the
organisation's package settings.
