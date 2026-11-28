#!/bin/bash
# Build the DOMjudge Docker images from this repository.
#
#   docker/build.sh [options] <version>
#
#   <version>              image tag, e.g. 0.6.0 (the contributor image is tagged with it too)
#   --ref <git ref>        commit, branch or tag to build (default: HEAD); uncommitted changes are never included
#   --images "<list>"      images to build, from: domserver judgehost contributor (default: domserver judgehost)
#   --registry <prefix>    image name prefix (default: ghcr.io/delta-cs)
#   --push                 push the images after building
#   --latest               also tag (and with --push, push) them as latest
#   --cache                build with docker buildx and a registry build cache (<image>:buildcache);
#                          needs a docker-container builder and a registry login (used by GitHub Actions)
#   --rebuild-chroot       build the judging chroot even if an image of it already exists
#
# Images: <registry>/seminar-domserver, <registry>/seminar-judgehost, <registry>/seminar-domjudge-contributor.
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
		--latest) LATEST=1; shift ;;
		--cache) CACHE=1; shift ;;
		--rebuild-chroot) REBUILD_CHROOT=1; shift ;;
		-h|--help) sed -n '2,22p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
		-*) echo "Unknown option $1" >&2; exit 1 ;;
		*) VERSION="$1"; shift ;;
	esac
done
if [ -z "$VERSION" ]; then
	echo "Usage: $0 [--ref <git ref>] [--images \"domserver judgehost contributor\"] [--registry <prefix>] [--push] [--latest] [--cache] [--rebuild-chroot] <version>" >&2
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

# shellcheck disable=SC2317 # called by the trap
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

# build_image <image> <dockerfile> <context> [docker build arguments...]
# Builds <image>:<version> (and :latest), and pushes it with --push.
build_image() {
	local image="$1" dockerfile="$2" context="$3"
	shift 3
	local tags=(-t "$image:$VERSION")
	[ "$LATEST" = 1 ] && tags+=(-t "$image:latest")
	if [ "$CACHE" = 1 ]; then
		# BuildKit pushes its own layer blobs, so unchanged layers keep their digest across releases.
		local output=--load
		[ "$PUSH" = 1 ] && output=--push
		docker buildx build "${LABELS[@]}" "${tags[@]}" "$@" \
			--cache-from "type=registry,ref=$image:buildcache" \
			--cache-to "type=registry,ref=$image:buildcache,mode=max" \
			"$output" -f "$dockerfile" "$context"
	else
		docker build "${LABELS[@]}" "${tags[@]}" "$@" -f "$dockerfile" "$context"
		if [ "$PUSH" = 1 ]; then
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
			section "Building $REGISTRY/seminar-domserver:$VERSION"
			build_image "$REGISTRY/seminar-domserver" domserver/Dockerfile .
			;;
		judgehost)
			source_tarball
			chroot="$REGISTRY/seminar-judgehost-chroot:$(chroot_hash)"
			ensure_chroot "$chroot"
			section "Building $REGISTRY/seminar-judgehost:$VERSION"
			build_image "$REGISTRY/seminar-judgehost" judgehost/Dockerfile . --build-arg "CHROOT_IMAGE=$chroot"
			;;
		contributor)
			section "Building $REGISTRY/seminar-domjudge-contributor:$VERSION"
			build_image "$REGISTRY/seminar-domjudge-contributor" contributor/Dockerfile contributor
			;;
		*) echo "Unknown image '$image'" >&2; exit 1 ;;
	esac
done

[ -n "${GITHUB_ACTIONS-}" ] && echo "::endgroup::"

echo "[ok] Built: ${BUILT[*]}"
[ "$PUSH" = 1 ] && echo "[ok] Pushed."
exit 0
