# The judging chroot is built separately and published as its own image
# (seminar-judgehost-chroot:<hash of its inputs>), see docker/build.sh. Reusing it keeps the
# 3 GB chroot layer identical between releases.
ARG CHROOT_IMAGE=scratch
FROM ${CHROOT_IMAGE} AS chroot

FROM ubuntu:resolute-20261105.1@sha256:d66b366dac61b575bee2aef07e9c26e8070096fbe84a3d4d3eb0da069b5d76db AS judgehost-build
LABEL org.opencontainers.image.authors="DOMjudge team <team@domjudge.org>"

ENV DEBIAN_FRONTEND=noninteractive

# GNU coreutils instead of Ubuntu 26.04's default Rust rewrite (uutils): the scripts expect
# GNU behaviour. The switch replaces an essential package, so it is a step of its own.
RUN apt-get update \
	&& apt-get install -y --allow-remove-essential coreutils-from-gnu coreutils-from-uutils- \
	&& rm -rf /var/lib/apt/lists/*

# Set up user
RUN useradd -m domjudge

# Install required packages for build of judgehost
RUN apt-get update \
	&& apt-get install --no-install-recommends --no-install-suggests -y \
	autoconf automake git pkg-config \
	gcc g++ make zip unzip \
	php-cli php-zip lsb-release debootstrap \
	php-gd php-curl php-mysql php-json \
	php-gmp php-xml php-mbstring composer \
	sudo bsdmainutils libcgroup-dev procps \
	libcurl4-gnutls-dev libjsoncpp-dev libmagic-dev \
	ca-certificates \
	&& rm -rf /var/lib/apt/lists/*

# Add DOMjudge source code and build script.
# docker/build.sh packs the repository with git archive into a domjudge/ directory.
ADD domjudge.tar.gz /domjudge-src
ADD judgehost/build.sh /domjudge-src

# Build and install judgehost
RUN /domjudge-src/build.sh

# docker/build.sh runs this stage as a privileged container to create the judging chroot
# (dj_make_chroot needs /proc, which "docker build" cannot mount).
COPY judgehost/chroot.sh /scripts/chroot.sh

FROM ubuntu:resolute-20261105.1@sha256:d66b366dac61b575bee2aef07e9c26e8070096fbe84a3d4d3eb0da069b5d76db
LABEL org.opencontainers.image.authors="DOMjudge team <team@domjudge.org>"

ENV DEBIAN_FRONTEND=noninteractive \
	CONTAINER_TIMEZONE=Europe/Amsterdam \
	DOMSERVER_BASEURL=http://domserver/ \
	JUDGEDAEMON_USERNAME=judgehost \
	JUDGEDAEMON_PASSWORD=password \
	DAEMON_ID=0 \
	DOMJUDGE_CREATE_WRITABLE_TEMP_DIR=0 \
	RUN_USER_UID_GID=62860

# GNU coreutils instead of Ubuntu 26.04's default Rust rewrite (uutils): the scripts expect
# GNU behaviour. The switch replaces an essential package, so it is a step of its own.
RUN apt-get update \
	&& apt-get install -y --allow-remove-essential coreutils-from-gnu coreutils-from-uutils- \
	&& rm -rf /var/lib/apt/lists/*

# Set up user
RUN useradd -m domjudge

# Install required packages for running of judgehost
RUN apt-get update \
	&& apt-get install --no-install-recommends --no-install-suggests -y \
	dumb-init pkg-config \
	acl lsof zip unzip supervisor sudo procps libcgroup3 \
	php-cli php-zip php-gd php-curl php-mysql php-json \
	php-gmp php-xml php-mbstring python3 \
	gcc g++ default-jre-headless default-jdk-headless ghc fp-compiler \
	&& rm -rf /var/lib/apt/lists/*

# Add the chroot and the judgehost
COPY --from=chroot /chroot /chroot
COPY --from=judgehost-build /opt/domjudge/judgehost /opt/domjudge/judgehost
RUN cp /opt/domjudge/judgehost/etc/sudoers-domjudge /etc/sudoers.d/

# Check that the ownership of some well-known directory is correctly set to "domjudge"
# (the ownership will be incorrect if the UID is different in the build stage)
RUN current_uid="$(id -u domjudge)" \
	&& archive_uid="$(stat -c %u /opt/domjudge/judgehost/run)" \
	&& [ "$current_uid" = "$archive_uid" ] \
	|| { echo "error: expected owner UID of /opt/domjudge/judgehost/run to be $current_uid (domjudge), but it is $archive_uid ($(id -un "$archive_uid" || echo no such user))" >&2; \
		echo "hint: check that the UID of user 'domjudge' is the same in both build stages" >&2; \
		exit 1; }

# Add scripts
COPY judgehost/scripts /scripts/

# Make the scripts available to the root user
ENV PATH="$PATH:/opt/domjudge/judgehost/bin"

# Run customizations
COPY judgehost/configure.sh /configure.sh
RUN chmod 700 /configure.sh && /configure.sh && rm -f /configure.sh

ENTRYPOINT ["/usr/bin/dumb-init", "--"]
CMD ["/scripts/start.sh"]
