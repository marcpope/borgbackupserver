FROM php:8.4-apache

# Refuse to build on a base older than 8.4.29, the release that fixes the
# critical shell escaping and mod_php bugs of December 2026 (CVE-2026-128988,
# CVE-2026-151113). The 8.4-apache tag floats, so this catches a stale cache or a mirror that hasn't caught up.
RUN php -r 'if (version_compare(PHP_VERSION, "8.4.29", "<")) { fwrite(STDERR, "PHP " . PHP_VERSION . " is vulnerable to CVE-2026-128988/151113; need 8.4.29+\n"); exit(1); }'

# Install system dependencies, apply security patches, and clean up in one layer.
# dist-upgrade pulls kernel-abi and other fixes that plain upgrade skips — helps
# reduce Docker Hub CVE scan counts.
RUN apt-get update && apt-get upgrade -y && apt-get dist-upgrade -y && apt-get install -y --no-install-recommends \
    git \
    curl \
    ca-certificates \
    gpgv \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libfuse-dev \
    fuse \
    zip \
    unzip \
    cron \
    sudo \
    tini \
    mariadb-server \
    mariadb-client \
    borgbackup \
    openssh-client \
    openssh-server \
    python3-pip \
    gnupg \
    && rm -rf /var/lib/apt/lists/* /tmp/* /var/tmp/*

# Install rclone from official binary (Debian package ships with outdated Go runtime)
RUN ARCH=$(dpkg --print-architecture) && \
    curl -fsSL "https://downloads.rclone.org/rclone-current-linux-${ARCH}.zip" -o /tmp/rclone.zip && \
    unzip -q /tmp/rclone.zip -d /tmp && \
    cp /tmp/rclone-*/rclone /usr/bin/rclone && \
    chmod 755 /usr/bin/rclone && \
    rm -rf /tmp/*

# Install ClickHouse (catalog engine) and clean up in one layer.
#
# PINNED on purpose. The `stable` channel is unpinned by version, so an image
# rebuild silently pulls whatever is latest. ClickHouse 26.6 raised its CPU
# instruction baseline, and pulling it on a rebuild produced "Illegal
# instruction (core dumped)" on hosts whose CPUs ran 26.5 fine — ClickHouse
# never started, so catalog import / file-level restore broke for everyone on
# those CPUs (#327). 26.5.2.39 is the last known-good build. Bump this ARG
# deliberately and test on an older/baseline CPU before shipping — never let
# it drift implicitly. `apt-mark hold` keeps the dist-upgrade below from
# bumping it again.
ARG CLICKHOUSE_VERSION=26.5.2.39
RUN ARCH=$(dpkg --print-architecture) && \
    curl -fsSL -A 'Mozilla/5.0' 'https://packages.clickhouse.com/rpm/lts/repodata/repomd.xml.key' | \
        gpg --dearmor -o /usr/share/keyrings/clickhouse-keyring.gpg && \
    echo "deb [signed-by=/usr/share/keyrings/clickhouse-keyring.gpg arch=${ARCH}] https://packages.clickhouse.com/deb stable main" \
        > /etc/apt/sources.list.d/clickhouse.list && \
    apt-get update && \
    DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        clickhouse-common-static=${CLICKHOUSE_VERSION} \
        clickhouse-server=${CLICKHOUSE_VERSION} \
        clickhouse-client=${CLICKHOUSE_VERSION} && \
    apt-mark hold clickhouse-common-static clickhouse-server clickhouse-client && \
    apt-get upgrade -y && apt-get dist-upgrade -y && \
    rm -rf /var/lib/apt/lists/* /tmp/* /var/tmp/*

# Disable ClickHouse system log tables (heavy idle disk I/O)
COPY config/clickhouse-server-override.xml /etc/clickhouse-server/config.d/bbs-override.xml

# Install Apprise and wheel in a single pip call to avoid cache between calls
RUN pip3 install --break-system-packages --no-cache-dir apprise wheel>=0.46.2 && \
    rm -rf /root/.cache /usr/lib/python3/dist-packages/wheel*

# Install PHP extensions
RUN docker-php-ext-install pdo pdo_mysql mbstring gd

# PHP configuration: increase max_execution_time (default 30s is too short for
# large backup operations, catalog imports, and API calls under load).
# The base image ships no php.ini, so display_errors defaults to On — turn it
# off so warnings/deprecations are logged instead of rendered into pages (#332).
RUN { echo "max_execution_time = 300"; \
      echo "display_errors = Off"; \
      echo "display_startup_errors = Off"; \
      echo "log_errors = On"; } > /usr/local/etc/php/conf.d/bbs.ini

# Install Composer
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

# Enable Apache modules and configure in one layer
RUN a2enmod rewrite remoteip && \
    echo "ServerName localhost" >> /etc/apache2/apache2.conf && \
    echo '<VirtualHost *:80>\n\
    DocumentRoot /var/www/bbs/public\n\
    <Directory /var/www/bbs/public>\n\
        AllowOverride All\n\
        Require all granted\n\
    </Directory>\n\
    ErrorLog ${APACHE_LOG_DIR}/error.log\n\
    CustomLog ${APACHE_LOG_DIR}/access.log combined\n\
</VirtualHost>' > /etc/apache2/sites-available/000-default.conf

# Configure SSH - disable password auth, only allow key-based
RUN sed -i 's/#PasswordAuthentication yes/PasswordAuthentication no/' /etc/ssh/sshd_config \
    && sed -i 's/#PubkeyAuthentication yes/PubkeyAuthentication yes/' /etc/ssh/sshd_config \
    && echo "PermitRootLogin no" >> /etc/ssh/sshd_config

# Create directories
RUN mkdir -p /var/www/bbs /var/bbs/home /var/bbs/backups /var/bbs/cache /run/mysqld /run/sshd \
    && chown -R www-data:www-data /var/www/bbs /var/bbs \
    && chown mysql:mysql /run/mysqld

# Copy application code, install dependencies, and clean up in one layer
COPY . /var/www/bbs/
RUN cd /var/www/bbs && composer install --no-dev --optimize-autoloader --no-interaction --quiet \
    && rm -rf /root/.composer/cache \
    && chown -R www-data:www-data /var/www/bbs

# Install SSH helper and gate
RUN cp /var/www/bbs/bin/bbs-ssh-helper /usr/local/bin/bbs-ssh-helper \
    && cp /var/www/bbs/bin/bbs-ssh-gate /usr/local/bin/bbs-ssh-gate \
    && chmod 755 /usr/local/bin/bbs-ssh-helper /usr/local/bin/bbs-ssh-gate

# Configure scoped sudoers for www-data
RUN echo "www-data ALL=(root) NOPASSWD: /usr/local/bin/bbs-ssh-helper, /var/www/bbs/bin/bbs-update" > /etc/sudoers.d/bbs-ssh-helper \
    && chmod 440 /etc/sudoers.d/bbs-ssh-helper

# Copy entrypoint script
COPY entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

# Support custom UID/GID mapping for bind mounts
ENV PUID=33
ENV PGID=33

EXPOSE 80 22

# Apache, sshd and MariaDB must all answer; a container where one of them
# is gone while the rest run is the case #440 is about. ClickHouse is left
# out: the server runs without it (catalog features off), so its absence
# isn't a reason to mark the whole container unhealthy.
HEALTHCHECK --interval=60s --timeout=15s --start-period=5m --retries=3 \
    CMD bash -c 'curl -fsS -o /dev/null http://127.0.0.1/health && mysqladmin ping -h localhost --silent && exec 3<>/dev/tcp/127.0.0.1/22'

# tini is PID 1 (#440): it forwards SIGTERM to the entrypoint and reaps
# orphans. The entrypoint then stops each service in order rather than
# letting Docker kill MariaDB and ClickHouse mid-write.
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/bin/tini", "--", "/entrypoint.sh"]
