#!/bin/bash
# Build the DOMjudge Docker images from this repository.
#
#   docker/build.sh [options] <version>
#
#   <version>              image tag, e.g. 0.6.0 (the contributor image is tagged with it too)
#   --ref <git ref>        commit, branch or tag to build (default: HEAD); uncommitted changes are never included
#   --images "<list>"      images to build, from: domserver judgehost contributor ci (default: domserver judgehost)
#   --registry <prefix>    image name prefix (default: ghcr.io/delta-cs)
#   --test                 smoke-test each image after building it (and before pushing it); with both
#                          domserver and judgehost, also judge a submission in every language (test/judging.sh)
#   --push                 push the images after building (and testing)
#   --latest               also tag (and with --push, push) them as latest
#   --cache                build with docker buildx and a registry build cache (<image>:buildcache);
#                          needs a docker-container builder and a registry login (used by GitHub Actions)
#   --rebuild-chroot       build the judging chroot even if an image of it already exists
#
# Images: <registry>/seminar-domserver, <registry>/seminar-judgehost, <registry>/seminar-domjudge-contributor,
# <registry>/seminar-ci (the image the CI jobs run in).
#
# The judging chroot is its own image, <registry>/seminar-judgehost-chroot:<hash>, where the hash
# covers everything that goes into it (dj_make_chroot, judgehost/chroot.sh, the build stage).
# It is reused when it exists (locally, or in the registry), so a release that does not touch
# the chroot neither rebuilds it nor ships a new 3 GB layer. Building it runs a privileged
# container, because dj_make_chroot needs /proc.

set -euo pipefail

cd "$(dirname "$0")"
DOCKER_DIR=$(pwd)
REPO_DIR=$(git rev-parse --show-toplevel)

REF=HEAD
IMAGES="domserver judgehost"
REGISTRY=ghcr.io/delta-cs
PUSH=0
TEST=0
LATEST=0
CACHE=0
REBUILD_CHROOT=0
VERSION=

while [ "$#" -gt 0 ]; do
	case "$1" in
		--ref) REF="$2"; shift 2 ;;
		--images) IMAGES="$2"; shift 2 ;;
		--registry) REGISTRY="$2"; shift 2 ;;
		--push) PUSH=1; shift ;;
		--test) TEST=1; shift ;;
		--latest) LATEST=1; shift ;;
		--cache) CACHE=1; shift ;;
		--rebuild-chroot) REBUILD_CHROOT=1; shift ;;
		-h|--help) sed -n '2,26p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
		-*) echo "Unknown option $1" >&2; exit 1 ;;
		*) VERSION="$1"; shift ;;
	esac
done
if [ -z "$VERSION" ]; then
	echo "Usage: $0 [--ref <git ref>] [--images \"domserver judgehost contributor\"] [--registry <prefix>] [--test] [--push] [--latest] [--cache] [--rebuild-chroot] <version>" >&2
	exit 1
fi

# Group log lines on GitHub Actions.
section() { if [ -n "${GITHUB_ACTIONS-}" ]; then echo "::endgroup::"; echo "::group::$1"; else echo "[..] $1"; fi; }

REVISION=$(git -C "$REPO_DIR" rev-parse --verify "$REF^{commit}")
LABELS=(
	--label "org.opencontainers.image.source=https://github.com/delta-cs/seminar-domjudge"
	--label "org.opencontainers.image.revision=$REVISION"
	--label "org.opencontainers.image.version=$VERSION"
	--label "org.opencontainers.image.created=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
)
BUILT=()
BUILDER=seminar-judgehost-build-$$

# shellcheck disable=SC2317,SC2329 # called by the trap
cleanup() {
	rm -f "$DOCKER_DIR/domjudge.tar.gz"
	docker rm -f "$BUILDER" >/dev/null 2>&1 || true
	docker rmi "$BUILDER" >/dev/null 2>&1 || true
}
trap cleanup EXIT

source_tarball() {
	# Committed files only, under a domjudge/ directory, as the Dockerfiles expect.
	# git archive output only depends on the commit, so the build cache can reuse it.
	if [ ! -f "$DOCKER_DIR/domjudge.tar.gz" ]; then
		section "Packing $REF ($REVISION) with git archive"
		git -C "$REPO_DIR" archive --format=tar.gz --prefix=domjudge/ -o "$DOCKER_DIR/domjudge.tar.gz" "$REVISION"
	fi
}

# Smoke tests, run against <image>:<version>.
test_domserver() {
	local image="$1" net="seminar-smoke-$$"
	# shellcheck disable=SC2064 # expand now: the names are local
	trap "docker rm -f $net-db $net-domserver >/dev/null 2>&1; docker network rm $net >/dev/null 2>&1; cleanup" EXIT
	docker network create "$net" >/dev/null
	docker run -d --name "$net-db" --network "$net" -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=domjudge \
		-e MYSQL_USER=domjudge -e MYSQL_PASSWORD=domjudge mysql:8.4.13 --max-connections=1000 >/dev/null
	docker run -d --name "$net-domserver" --network "$net" -e MYSQL_HOST="$net-db" \
		-e MYSQL_ROOT_PASSWORD=root -e MYSQL_PASSWORD=domjudge "$image:$VERSION" >/dev/null
	local status=starting
	for _ in $(seq 1 60); do
		status=$(docker inspect -f '{{.State.Health.Status}}' "$net-domserver")
		[ "$status" = healthy ] && break
		sleep 5
	done
	docker logs "$net-domserver" 2>&1 | tail -30
	[ "$status" = healthy ] || { echo "[!!] The domserver did not become healthy" >&2; return 1; }
	# The API answers with the version, and the public pages render.
	docker exec "$net-domserver" curl --fail --silent http://localhost/api/v4/info
	echo
	docker exec "$net-domserver" curl --fail --silent -o /dev/null http://localhost/public
	docker rm -f "$net-db" "$net-domserver" >/dev/null
	docker network rm "$net" >/dev/null
	trap cleanup EXIT
}

test_judgehost() {
	# Every language the seminar offers must be in the judging chroot.
	docker run --rm --entrypoint bash "$1:$VERSION" -c '
		set -e
		for tool in gcc g++ python3 java javac dotnet mcs node tsc rustc kotlinc lua go php; do
			chroot /chroot/domjudge sh -c "command -v $tool" >/dev/null || { echo "missing in the chroot: $tool" >&2; exit 1; }
		done
		chroot /chroot/domjudge gcc --version | head -1
		chroot /chroot/domjudge python3 --version
		chroot /chroot/domjudge dotnet --list-sdks
		# No /proc in this bare chroot (judging mounts one), which tsc 7 and Java need: versions from files.
		grep -m1 version /chroot/domjudge/usr/local/lib/node_modules/typescript/package.json
		chroot /chroot/domjudge node --version
		chroot /chroot/domjudge rustc --version
		test -x /opt/domjudge/judgehost/bin/judgedaemon'
}

# build_image <name> <dockerfile> <context> [docker build arguments...]
# Builds <registry>/seminar-<name>:<version> (and :latest), tests it with --test and pushes it with --push.
build_image() {
	local name="$1" dockerfile="$2" context="$3"
	shift 3
	local image="$REGISTRY/seminar-$name"
	local args=("${LABELS[@]}" -t "$image:$VERSION" "$@" -f "$dockerfile")
	[ "$LATEST" = 1 ] && args+=(-t "$image:latest")
	# BuildKit pushes its own layer blobs, so unchanged layers keep their digests across releases.
	local cache=(--cache-from "type=registry,ref=$image:buildcache" --cache-to "type=registry,ref=$image:buildcache,mode=max")

	section "Building $image:$VERSION"
	if [ "$CACHE" = 0 ]; then
		docker build "${args[@]}" "$context"
	elif [ "$TEST" = 1 ] || [ "$PUSH" = 0 ]; then
		docker buildx build "${args[@]}" "${cache[@]}" --load "$context"
	fi
	if [ "$TEST" = 1 ]; then
		section "Testing $image:$VERSION"
		case "$name" in
			domserver) test_domserver "$image" ;;
			judgehost) test_judgehost "$image" ;;
			*) echo "[..] No smoke test for $name" ;;
		esac
	fi
	if [ "$PUSH" = 1 ]; then
		section "Pushing $image:$VERSION"
		if [ "$CACHE" = 1 ]; then
			# Everything comes from the cache by now; this only pushes.
			docker buildx build "${args[@]}" "${cache[@]}" --push "$context"
		else
			docker push "$image:$VERSION"
			[ "$LATEST" = 1 ] && docker push "$image:latest"
		fi
	fi
	BUILT+=("$image:$VERSION")
	[ "$LATEST" = 1 ] && BUILT+=("$image:latest")
	return 0
}

image_exists_locally() { docker image inspect "$1" >/dev/null 2>&1; }
image_exists_remotely() { docker buildx imagetools inspect "$1" >/dev/null 2>&1; }

chroot_hash() {
	# Everything the chroot is made from: the scripts that create it and the build stage they run in.
	{
		git -C "$REPO_DIR" rev-parse "$REVISION:misc-tools/dj_make_chroot.in" "$REVISION:misc-tools/dj_run_chroot.in" "$REVISION:docker/judgehost/chroot.sh"
		git -C "$REPO_DIR" show "$REVISION:docker/judgehost/Dockerfile" | sed -n '/ AS judgehost-build$/,/^COPY judgehost\/chroot.sh/p'
	} | sha256sum | cut -c1-16
}

# Makes sure the chroot image exists where the judgehost build can use it, building it if needed.
ensure_chroot() {
	local chroot="$1"
	if [ "$REBUILD_CHROOT" = 0 ]; then
		if [ "$CACHE" = 1 ] && image_exists_remotely "$chroot"; then
			echo "[ok] Reusing $chroot"; return
		fi
		if [ "$CACHE" = 0 ] && { image_exists_locally "$chroot" || image_exists_remotely "$chroot"; }; then
			echo "[ok] Reusing $chroot"; return
		fi
	fi
	if [ "$REBUILD_CHROOT" = 1 ] || ! image_exists_locally "$chroot"; then
		section "Building the judgehost build stage"
		if [ "$CACHE" = 1 ]; then
			docker buildx build --target judgehost-build -t "$BUILDER" --load \
				--cache-from "type=registry,ref=$REGISTRY/seminar-judgehost:buildcache" -f judgehost/Dockerfile .
		else
			docker build --target judgehost-build -t "$BUILDER" -f judgehost/Dockerfile .
		fi
		section "Building the judging chroot $chroot (privileged container)"
		docker rm -f "$BUILDER" >/dev/null 2>&1 || true
		docker run --name "$BUILDER" --privileged "$BUILDER" /scripts/chroot.sh
		# Stream /chroot straight into a single-layer image: no archive on disk, no compression.
		docker cp "$BUILDER:/chroot" - | docker import \
			--change "LABEL org.opencontainers.image.source=https://github.com/delta-cs/seminar-domjudge" \
			--change "LABEL org.opencontainers.image.revision=$REVISION" \
			- "$chroot"
		docker rm -f "$BUILDER" >/dev/null
		docker rmi "$BUILDER" >/dev/null
	fi
	# A docker-container builder (--cache) only sees registry images.
	if [ "$CACHE" = 1 ] || [ "$PUSH" = 1 ]; then
		section "Pushing $chroot"
		docker push "$chroot"
	fi
}

for image in $IMAGES; do
	case "$image" in
		domserver)
			source_tarball
			build_image domserver domserver/Dockerfile .
			;;
		judgehost)
			source_tarball
			chroot="$REGISTRY/seminar-judgehost-chroot:$(chroot_hash)"
			ensure_chroot "$chroot"
			build_image judgehost judgehost/Dockerfile . --build-arg "CHROOT_IMAGE=$chroot"
			;;
		contributor)
			build_image domjudge-contributor contributor/Dockerfile contributor
			;;
		ci)
			build_image ci ci/Dockerfile ci
			;;
		*) echo "Unknown image '$image'" >&2; exit 1 ;;
	esac
done

if [ "$TEST" = 1 ] && [[ " $IMAGES " == *" domserver "* ]] && [[ " $IMAGES " == *" judgehost "* ]]; then
	section "Judging a submission in every language"
	test/judging.sh "$REGISTRY/seminar-domserver:$VERSION" "$REGISTRY/seminar-judgehost:$VERSION"
fi

[ -n "${GITHUB_ACTIONS-}" ] && echo "::endgroup::"

echo "[ok] Built: ${BUILT[*]}"
[ "$PUSH" = 1 ] && echo "[ok] Pushed."
exit 0
