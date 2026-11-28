#!/bin/bash

set -euo pipefail

# Creates the judging chroot in /chroot/domjudge. docker/build.sh runs it in the judgehost
# build stage as a privileged container and turns /chroot into the seminar-judgehost-chroot image.
# Everything that ends up in the chroot must be decided here or in dj_make_chroot: both are
# part of the chroot image's hash.
#
# dj_make_chroot installs the base system of the build stage's Ubuntu release with gcc, g++,
# Java (default-jdk), Python 3 and PyPy 3. The other languages are added below: from Ubuntu
# where its version is current, otherwise downloaded at a pinned version.

# Pinned versions of the languages that do not come from Ubuntu packages.
DOTNET_SDK_VERSION=10.0.404 # .NET 10 LTS
KOTLIN_VERSION=2.4.21
NODE_VERSION=26.13.1        # Node.js 26 LTS
TYPESCRIPT_VERSION=7.0.2

run() { /opt/domjudge/judgehost/bin/dj_run_chroot "$1"; }

# Usage: https://github.com/DOMjudge/domjudge/blob/main/misc-tools/dj_make_chroot.in#L58-L87
/opt/domjudge/judgehost/bin/dj_make_chroot

# GNU coreutils instead of Ubuntu 26.04's default Rust rewrite: the compile and run scripts
# expect GNU behaviour.
run "apt update && apt install --allow-remove-essential coreutils-from-gnu coreutils-from-uutils- && ls --version | head -1"

# From Ubuntu: C# (Mono), Rust, Lua, Go, PHP.
run "apt update && apt install mono-devel rustc lua5.4 golang-go php-cli && rustc -V && lua -v && go version && php -v"

# .NET (C#). Its runtime needs ICU, OpenSSL, Kerberos and zlib from the system.
run "\
  apt update \
  && apt install wget libicu78 libssl3t64 libgssapi-krb5-2 zlib1g ca-certificates \
  && wget -O /tmp/dotnet-install.sh https://dot.net/v1/dotnet-install.sh \
  && chmod +x /tmp/dotnet-install.sh \
  && /tmp/dotnet-install.sh --version ${DOTNET_SDK_VERSION} --install-dir /usr/lib/dotnet \
  && ln -s /usr/lib/dotnet/dotnet /usr/bin/dotnet \
  && dotnet --info --list-sdks \
  && rm /tmp/dotnet-install.sh \
  && apt remove wget \
"

# Kotlin (runs on the chroot's Java)
run "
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

# Node.js (JavaScript) and TypeScript. The JavaScript run script calls it as nodejs.
run "
  apt update \
  && apt install wget xz-utils \
  && wget -O /tmp/node.tar.xz https://nodejs.org/dist/v${NODE_VERSION}/node-v${NODE_VERSION}-linux-x64.tar.xz \
  && tar -xJf /tmp/node.tar.xz -C /usr/local --strip-components=1 --exclude=CHANGELOG.md --exclude=LICENSE --exclude=README.md \
  && ln -s /usr/local/bin/node /usr/bin/nodejs \
  && rm /tmp/node.tar.xz \
  && node --version \
  && npm install -g typescript@${TYPESCRIPT_VERSION} \
  && npm cache clean --force \
  && tsc -v \
  && apt remove wget xz-utils \
"
