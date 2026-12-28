# Docker images

The images the seminar runs on, built from this repository and published to the GitHub
Container Registry:

| Image | Contents |
|---|---|
| `ghcr.io/delta-cs/seminar-domserver` | the web interface and API (nginx, PHP-FPM) |
| `ghcr.io/delta-cs/seminar-judgehost` | the judge daemon with the judging chroot and all the seminar's languages |
| `ghcr.io/delta-cs/seminar-domjudge-contributor` | the development image `docker-compose.yml` uses |
| `ghcr.io/delta-cs/seminar-ci` | the image the CI jobs run in: the same Ubuntu and PHP as production, with the build and test tools |

All of them are based on Ubuntu 26.04 LTS, with PHP 8.5 from Ubuntu.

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
When the domserver and the judgehost are both built, the **Judging test** job then runs them
together (`test/judging.sh`): a "Hello world!" in every language the students can submit, plus
Kotlin, must be judged correct by the judgedaemon, through runguard, in the judging chroot. The
languages are set up as in production; `test/languages/` holds production's run scripts where
they differ from DOMjudge's defaults (Go, C++17, Python on PyPy, JavaScript). `latest` only moves
after that test passed.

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
- `deployment/`: Docker Compose files for production, one folder per machine: `domserver/`
  (the web interface and MySQL) and `judgehost/` (four judge daemons).

## Images on the site

| What | Managed | Kept in |
|---|---|---|
| Blog thumbnails and images in posts | uploaded in the jury blog editor | the database (`blog_media`) |
| Logos of schools, team photos, contest banners | uploaded in the jury interface or the API, as upstream | the database (`asset`), and as files in `webapp/public/images/{affiliations,teams,banners}/`, which DOMjudge serves; every start writes them there from the database (`55-assets.sh`, `bin/console domjudge:assets:restore`) |
| Problem statements, attachments, test case images | uploaded with the problems | the database, as upstream |
| Help screenshots, homepage pictures, logos, flags | in git | built into the image |

So the database backup holds everything uploaded, and no volume besides MySQL's is needed.

## Versions

Everything that would otherwise float is pinned:

- the Ubuntu base image, by dated tag and digest
  (`ubuntu:resolute-20261105.1@sha256:…`) in every Dockerfile
- the .NET SDK, Kotlin, Node.js and TypeScript versions at the top of `judgehost/chroot.sh`
- the tools of the CI image (pa11y, the HTML validator, PHP_CodeSniffer, PHPCompatibility)
- the GitHub Actions, by commit, and the buildx and BuildKit versions in the workflow

Ubuntu packages come from the archive at build time, as before. To update the base image,
pick a newer `resolute-YYYYMMDD` tag from Docker Hub and replace the tag and digest in all
five `FROM` lines.

Ubuntu 26.04 specifics the images deal with:

- Its coreutils are the Rust rewrite (uutils) by default; every image and the judging chroot
  switch back to GNU coreutils, which the judging scripts were written against.
- Its MariaDB client verifies the database's TLS certificate, which a MySQL container only
  has self-signed; the images turn the verification off (the database is only reached over
  the private Docker network). `mariadb-client-compat` keeps the `mysql*` command names.

## Deploying

Production runs on two machines, each with Docker Compose. A folder in `deployment/` holds
each machine's `compose.yml` and a `.env.example` with its settings; copy that to `.env` and fill
in the passwords. The `.env` never goes into git.

| Machine | Folder | Sized for |
|---|---|---|
| Domserver (web interface + MySQL 8.4) | `deployment/domserver/` | 2 vCPU, 4 GB RAM, 40 GB SSD |
| Judge machine (four judge daemons) | `deployment/judgehost/` | 6 dedicated vCPU, 12 GB RAM, 60 GB SSD |

```shell
docker context create <name> --docker "host=ssh://<user>@<host>:<port>"
# copy the folder's compose.yml and the filled-in .env to the server, then in that folder:
docker --context <name> compose up --detach --remove-orphans
```

Domserver settings (`.env`), with defaults for 2 vCPU / 4 GB:

| Setting | Default | |
|---|---|---|
| `FPM_MAX_CHILDREN` | 12 | PHP workers, all always running |
| `FPM_MEMORY_LIMIT` | 512M | per PHP worker |
| `MYSQL_BUFFER_POOL_SIZE` | 1G | MySQL's cache of the database |
| `MYSQL_MAX_CONNECTIONS` | 200 | |
| `MYSQL_PERFORMANCE_SCHEMA` | OFF | ON to diagnose slow queries, about 400 MB more |
| `HTTP_BIND` | 80 | where the web interface listens on the host |
| `MAILER_DSN` | (empty: off) | sending email, for a forgotten password, e.g. `smtp://user:password@smtp.example.com:587` |
| `MAILER_FROM` | | the sender of those emails, e.g. `Seminar <noreply@example.com>` |
| `SENTRY_DSN` | (empty: off) | reporting errors to Sentry or GlitchTip, without who the visitor is or what they sent |

For a 4 vCPU / 8 GB server, double the workers and the buffer pool. MySQL keeps no binary
log: a single server does not need it, and by default it would keep 30 days of every change.

The domserver publishes plain HTTP; put a reverse proxy with TLS in front. Behind the Traefik of
the current servers (external network `proxy`), add the override instead of publishing a port:
`docker compose -f compose.yml -f compose.traefik.yml up --detach --remove-orphans`.

Behind a proxy, DOMjudge believes the `X-Forwarded-For`, `-Proto`, `-Port` and `-Prefix` headers of
the Docker gateway and of the addresses in `TRUSTED_PROXIES`. That gives it the client's address,
`https` for its absolute URLs and secure cookies, and the path prefix: a proxy that serves DOMjudge
under a path (`https://example.com/domjudge/`) and strips it must say so in `X-Forwarded-Prefix`
(Traefik's StripPrefix does; in nginx `proxy_set_header X-Forwarded-Prefix /domjudge;`). A proxy that
strips the path without telling, like Coder's path-based workspace apps, cannot work: links then
point to the root. In Coder, use a subdomain app (`subdomain = true`) instead.

The judge daemons reach the domserver by its URL (`DOMSERVER_BASEURL`), so the judge machine
needs no other connection to it. Each daemon is pinned to its own CPU core (`DAEMON_ID`, cores
1-4), which keeps time limits fair; cores 0 and 5 stay free for the system and Docker. The host
must use cgroup v2 (Debian 12+, Ubuntu 22.04+): `stat -fc %T /sys/fs/cgroup` prints `cgroup2fs`.

The database is MySQL 8.4 LTS (`mysql:8.4.13`). Upgrading an existing 8.0 database is done by
MySQL itself on the first start of 8.4 with the same data volume; take a backup (`mysqldump`)
before, and try it on a copy first.

### Upgrading production from DOMjudge 8.3 (images 0.5.x)

Tested on a copy of the production database (27 November 2026):

1. Back the database up (`mysqldump`), and copy the blog's images: the `media` volume of the old
   domserver (`/opt/domjudge/domserver/webapp/public/media`, with `images/blog/...`).
2. Stop the domserver. Shut MySQL 8.0 down cleanly, slowly for a major upgrade:
   `SET GLOBAL innodb_fast_shutdown = 0;`, then stop the container.
3. Deploy the domserver with the new images. MySQL 8.4 upgrades the data directory on its first
   start (about a minute); the domserver then runs the DOMjudge 9 migrations (about 3 minutes;
   it reports healthy after about 5). Doctrine warns about two migrations of the old 8.3 branch
   that no longer exist; that is expected.
4. Deploy the judgehosts with the new `judgehost/compose.yml`: they need the host's cgroup tree
   writable and `cgroup: host` (DOMjudge 9 also supports cgroup v2). Keep the same `JUDGEDAEMON_PASSWORD`:
   it must match the judgehost user's password in the database.
5. Blog images move into the database by themselves: put the copied `images` directory into the
   new domserver's `media` volume before its first start. At every start, if there are blog images
   in it, the domserver imports what is not in the database yet (`60-blog-media.sh`, which runs
   `bin/console domjudge:blog:import-media`; `--dry-run` shows what it would do). An image it cannot
   find is reported in the container log and its post keeps showing the file. Once everything is
   in, the volume is no longer needed for the blog.
6. Problems with their own run script that write files for the program (`./..$PATH` in
   "Rozbalovač" and "Adresářový strom"): DOMjudge 9 puts the program's root one directory
   higher, so these scripts need `./../..$PATH` (Jury → Executables → edit). DOMjudge 9 also
   gives each test case a clean directory, so rejudging such old submissions can give other
   results than in 2024.

What changes for the students with the new languages (re-judged sample of 162 production
submissions, 90% identical): GCC 15 no longer includes headers like `<cstdint>` and `<vector>`
indirectly, so C++ that forgot an `#include` no longer compiles; Java 25 has the newer APIs
(e.g. `List.getFirst()`); Node.js 26 runs ES modules; Lua's compile check works again (the old
chroot had no `luac`).

The images are public on ghcr.io, so the servers pull them without logging in.
