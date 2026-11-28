#!/bin/bash

set -euo pipefail

# Creates the judging chroot in /chroot/domjudge. docker/build.sh runs it in the judgehost
# build stage as a privileged container and turns /chroot into the seminar-judgehost-chroot image.
# Everything that ends up in the chroot must be decided here or in dj_make_chroot: both are
# part of the chroot image's hash.

# Pinned versions of the languages that do not come from Ubuntu packages.
DOTNET_SDK_VERSION=8.0.427
KOTLIN_VERSION=1.9.23
TYPESCRIPT_VERSION=6.0.3

# Usage: https://github.com/DOMjudge/domjudge/blob/main/misc-tools/dj_make_chroot.in#L58-L87
/opt/domjudge/judgehost/bin/dj_make_chroot

/opt/domjudge/judgehost/bin/dj_run_chroot "apt update && apt install mono-mcs mono-devel"
/opt/domjudge/judgehost/bin/dj_run_chroot "apt update && apt install nodejs"
/opt/domjudge/judgehost/bin/dj_run_chroot "\
  apt update \
  && apt install wget \
  && wget -O /tmp/dotnet-install.sh https://dot.net/v1/dotnet-install.sh \
  && chmod +x /tmp/dotnet-install.sh \
  && /tmp/dotnet-install.sh --version ${DOTNET_SDK_VERSION} --install-dir /usr/lib/dotnet-8.0 \
  && ln -s /usr/lib/dotnet-8.0/dotnet /usr/bin/dotnet-8.0 \
  && ln -s /usr/bin/dotnet-8.0 /usr/bin/dotnet \
  && dotnet --info --list-sdks \
  && rm /tmp/dotnet-install.sh \
  && apt remove wget \
"
/opt/domjudge/judgehost/bin/dj_run_chroot "
  apt update \
  && apt install rustc \
  && rustc -V \
"
/opt/domjudge/judgehost/bin/dj_run_chroot "
  apt update \
  && apt install wget unzip \
  && wget -O /tmp/kotlin-compiler.zip https://github.com/JetBrains/kotlin/releases/download/v${KOTLIN_VERSION}/kotlin-compiler-${KOTLIN_VERSION}.zip \
  && unzip /tmp/kotlin-compiler.zip -d /usr/lib/kotlin \
  && ln -s /usr/lib/kotlin/kotlinc/bin/kotlinc /usr/bin/kotlinc \
  && ln -s /usr/lib/kotlin/kotlinc/bin/kotlin /usr/bin/kotlin \
  && kotlinc -version \
  && kotlin -version \
  && rm /tmp/kotlin-compiler.zip \
  && apt remove wget unzip \
"

/opt/domjudge/judgehost/bin/dj_run_chroot "
  apt update \
  && apt install -y lua5.4 \
  && lua -v \
"

/opt/domjudge/judgehost/bin/dj_run_chroot "
  apt update \
  && apt install -y golang-go \
  && go version \
"

/opt/domjudge/judgehost/bin/dj_run_chroot "
  apt update \
  && apt install -y php-cli \
  && php -v \
"

/opt/domjudge/judgehost/bin/dj_run_chroot "
  apt update \
  && apt install -y npm \
  && npm install -g typescript@${TYPESCRIPT_VERSION} \
  && tsc -v \
"
