ARG ARCH=
FROM "${ARCH}ubuntu:resolute-20261105.1@sha256:d66b366dac61b575bee2aef07e9c26e8070096fbe84a3d4d3eb0da069b5d76db"
LABEL maintainer="DOMjudge team <team@domjudge.org>"

ENV DEBIAN_FRONTEND=noninteractive \
  CONTAINER_TIMEZONE=Europe/Amsterdam \
  UID=1000 \
  GID=1000 \
  MYSQL_HOST=mariadb \
  MYSQL_USER=domjudge \
  MYSQL_DATABASE=domjudge \
  MYSQL_PASSWORD=domjudge \
  MYSQL_ROOT_PASSWORD=domjudge \
  FPM_MAX_CHILDREN=40 \
  DJ_SKIP_MAKE=0 \
  DJ_DB_INSTALL_BARE=0 \
  PHPSUPPORTED="8.5" \
  DEFAULTPHPVERSION="8.5" \
  DEFAULTWEBSERVER="nginx" \
  NUMBER_INITIAL_JUDGEDAEMONS="2" \
  APTINSTALL="apt-get install -y -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold"

# GNU coreutils instead of Ubuntu 26.04's default Rust rewrite (uutils): the scripts expect
# GNU behaviour. The switch replaces an essential package, so it is a step of its own.
RUN apt-get update \
    && apt-get install -y --allow-remove-essential coreutils-from-gnu coreutils-from-uutils- \
    && rm -rf /var/lib/apt/lists/*

# Install required packages and clean up afterwards to make this image layer smaller
RUN apt-get update \
    && apt-get install --no-install-recommends --no-install-suggests -y \
    curl dumb-init autoconf automake git acl \
    gcc g++ make zip unzip mariadb-client mariadb-client-compat \
    nginx composer php8.5 php8.5-cli php8.5-fpm php8.5-zip \
    php8.5-gd php8.5-curl php8.5-mysql php8.5-intl \
    php8.5-gmp php8.5-xml php8.5-mbstring php8.5-xdebug php8.5-pcov php8.5-bcmath \
    bsdmainutils lsof \
    linuxdoc-tools linuxdoc-tools-text groff \
    python3-sphinx python3-sphinx-rtd-theme python3-pip fontconfig python3-yaml \
    texlive-latex-recommended texlive-latex-extra \
    texlive-fonts-recommended texlive-lang-european latexmk \
    sudo debootstrap libcgroup-dev procps \
    default-jre-headless default-jdk-headless \
    supervisor apache2 apache2-utils lsb-release \
    libcurl4-gnutls-dev libjsoncpp-dev libmagic-dev \
    enscript lpr ca-certificates less vim pv \
    php-pear php-dev software-properties-common python3-pygments rst2pdf gpg-agent tex-gyre \
    && rm -rf /var/lib/apt/lists/*

# The MariaDB client (11.4+) verifies the server's TLS certificate by default, and a MySQL
# container only has a self-signed one. The database is reached over the private Docker
# network, as before; the old client didn't verify either.
RUN printf '[client]\ndisable-ssl-verify-server-cert\n' > /etc/mysql/mariadb.conf.d/90-domjudge.cnf

# Forward nginx request and error logs to standard output/error. Also create directory for PHP-FPM socket
RUN ln -sf /dev/stdout /var/log/nginx/access.log \
	&& ln -sf /dev/stderr /var/log/nginx/error.log \
  && mkdir -p /run/php

# Remove default ubuntu user
RUN userdel ubuntu && groupdel ubuntu || true
# Set up users
RUN groupadd -g $GID domjudge \
  && useradd -u $UID -g $GID -m domjudge \
  && groupadd domjudge-run \
  && for id in $(seq 0 4); do useradd -d /nonexistent -g nogroup -s /bin/false "domjudge-run-$id"; done

# Only Ubuntu's PHP 8.5, as in production: the ondrej/php PPA the other versions came from has no
# PHP 8.2-8.4 packages for Ubuntu 26.04 yet. To add them back, list them in PHPSUPPORTED and
# install them from the PPA here.
RUN update-alternatives --set php /usr/bin/php${DEFAULTPHPVERSION}

# Set up alternatives for PHP-FPM
RUN for VERSION in $PHPSUPPORTED; do \
        PRIORTIY=$(echo ${VERSION} | tr -d '.'); \
        update-alternatives --install /usr/sbin/php-fpm php-fpm /usr/sbin/php-fpm${VERSION} ${PRIORTIY}; \
    done
RUN update-alternatives --set php-fpm /usr/sbin/php-fpm${DEFAULTPHPVERSION}

# Add PHP configuration
RUN mkdir /php-config
COPY ["php-config", "/php-config"]
RUN for VERSION in $PHPSUPPORTED; do \
        cp -Rf /php-config/* /etc/php/${VERSION}/cli/conf.d; \
        cp -Rf /php-config/* /etc/php/${VERSION}/fpm/conf.d; \
    done; \
    rm -Rf /php-config

# Install blackfire probe
RUN for VERSION in $PHPSUPPORTED; do \
        version=$(php${VERSION} -r "echo PHP_MAJOR_VERSION.PHP_MINOR_VERSION.(PHP_ZTS ? '-zts' : '');") \
        && architecture=$(uname -m) \
        && curl -v -A "Docker" -o /tmp/blackfire-probe.tar.gz -D - -L -s https://blackfire.io/api/v1/releases/probe/php/linux/$architecture/$version \
        && mkdir -p /tmp/blackfire \
        && tar zxpf /tmp/blackfire-probe.tar.gz -C /tmp/blackfire \
        && mv /tmp/blackfire/blackfire-*.so $(php${VERSION} -r "echo ini_get ('extension_dir');")/blackfire.so \
        && printf "extension=blackfire.so\nblackfire.agent_socket=tcp://blackfire:8307\n" > /etc/php/${VERSION}/fpm/conf.d/blackfire.ini \
        && printf "extension=blackfire.so\nblackfire.agent_socket=tcp://blackfire:8307\n" > /etc/php/${VERSION}/cli/conf.d/blackfire.ini \
        && rm -rf /tmp/blackfire /tmp/blackfire-probe.tar.gz; \
    done

# Disable Xdebug by default
RUN phpdismod xdebug

# Add scripts
COPY ["scripts", "/scripts/"]
RUN chmod 755 /scripts/start.sh \
  && chmod 755 /scripts/bin/* \
  && ln -s /scripts/bin/* /usr/bin/
ENTRYPOINT ["/usr/bin/dumb-init", "--"]
CMD ["/scripts/start.sh"]

# Copy supervisor files
COPY ["supervisord.conf", "/etc/supervisor/"]
COPY ["supervisor", "/etc/supervisor/conf.d/"]
COPY ["sudoers-domjudge", "/etc/sudoers.d/domjudge"]
RUN chmod 440 /etc/sudoers.d/domjudge


# Expose HTTP port
EXPOSE 80
