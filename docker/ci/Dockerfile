# The image the CI jobs (.github/workflows/ci.yml) run in: the Ubuntu release and PHP version
# production runs, with every build and test tool. Based on upstream DOMjudge's CI image
# (domjudge-packaging, docker-gitlabci), without the PHP versions and the chroot we don't need,
# and with every downloaded tool pinned.
FROM ubuntu:resolute-20261105.1@sha256:d66b366dac61b575bee2aef07e9c26e8070096fbe84a3d4d3eb0da069b5d76db

ENV DEBIAN_FRONTEND=noninteractive

# GNU coreutils instead of Ubuntu 26.04's default Rust rewrite (uutils), as in the other images.
RUN apt-get update \
	&& apt-get install -y --allow-remove-essential coreutils-from-gnu coreutils-from-uutils- \
	&& rm -rf /var/lib/apt/lists/*

# The run users get uids no host user has: a process limit counts all processes of a uid,
# including the host's (the CI runner's own user is 1001).
RUN userdel -r ubuntu 2>/dev/null; \
	useradd -m domjudge \
	&& useradd -u 62860 -d /nonexistent -g nogroup -s /bin/false domjudge-run-0 \
	&& useradd -u 62861 -d /nonexistent -g nogroup -s /bin/false domjudge-run-1 \
	&& groupadd domjudge-run

RUN apt-get update && apt-get install -y --no-install-recommends \
	# Build and judge
	acl make zip unzip bsdmainutils libcurl4-gnutls-dev libjsoncpp-dev libmagic-dev \
	autoconf automake bats sudo debootstrap procps lsb-release \
	gcc g++ default-jre-headless default-jdk-headless libcgroup-dev \
	# Lint
	devscripts shellcheck codespell \
	# Web server and PHP (Ubuntu's PHP, as in production)
	nginx composer \
	php-cli php-bcmath php-gd php-curl php-mysql php-gmp php-zip php-xml php-mbstring php-fpm php-intl \
	# Submit client
	python3-requests python3-magic \
	# Manual
	python3-sphinx python3-sphinx-rtd-theme rst2pdf fontconfig python3-yaml \
	texlive-latex-recommended texlive-latex-extra texlive-fonts-recommended texlive-lang-european \
	latexmk tex-gyre \
	# CI helpers
	mariadb-client mariadb-client-compat curl wget git ca-certificates jq w3m moreutils pv python3-pip locales \
	# The web standards check (pa11y with Chrome, the HTML validator)
	nodejs npm \
	libnss3 libatk1.0-0t64 libatk-bridge2.0-0t64 libcups2t64 libxkbcommon0 libxcomposite1 libxdamage1 \
	libxfixes3 libxrandr2 libgbm1 libpango-1.0-0 libcairo2 libasound2t64 fonts-liberation \
	&& rm -rf /var/lib/apt/lists/*

# pa11y and its Chrome, for the domjudge user (webstandard.sh runs /home/domjudge/node_modules/.bin/pa11y).
RUN su domjudge -c "cd /home/domjudge \
	&& npm install pa11y@10.0.0 \
	&& npx puppeteer browsers install chrome \
	&& npm cache clean --force"

# The HTML/CSS validator (webstandard.sh runs it with java -jar).
RUN mkdir /opt/vnu && cd /opt/vnu \
	&& npm install vnu-jar@26.11.9 \
	&& ln -s /opt/vnu/node_modules/vnu-jar/build/dist/vnu.jar /opt/vnu/vnu.jar \
	&& npm cache clean --force

# PHP_CodeSniffer with PHPCompatibility in /vendor (the Lint job runs /vendor/bin/phpcs).
RUN cd / && export COMPOSER_ALLOW_SUPERUSER=1 \
	&& echo '{}' > composer.json \
	&& composer -n config --no-plugins allow-plugins.dealerdirect/phpcodesniffer-composer-installer true \
	&& composer -n require \
		squizlabs/php_codesniffer:4.0.4 \
		phpcsstandards/phpcsutils:1.2.3 \
		phpcompatibility/php-compatibility:10.0.0-alpha3 \
		justinrainbow/json-schema:6.16.0 \
	&& /vendor/bin/phpcs -i

# The CI jobs run sudo as they please.
RUN echo 'ALL ALL=(ALL) NOPASSWD:ALL' >> /etc/sudoers

# The MariaDB client (11.4+) verifies the server's TLS certificate by default, and a MySQL
# container only has a self-signed one. The database is reached over the private Docker
# network, as before; the old client didn't verify either.
RUN printf '[client]\ndisable-ssl-verify-server-cert\n' > /etc/mysql/mariadb.conf.d/90-domjudge.cnf

RUN mkdir -p /run/php && rm -f /etc/php/*/fpm/pool.d/www.conf
