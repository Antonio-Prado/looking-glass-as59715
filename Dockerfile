# The ultimate looking glass in one container: nginx, PHP-FPM and the runner, with the same separation between
# the web process and the SSH key as the installation described in deploy/README.md.
# How to use the image: deploy/docker/README.md. How it is tested: tests/container/run.sh.
FROM php:8.5-fpm-trixie

# nginx, sudo and the SSH client as in deploy/README.md (B1); logrotate keeps the query log for 12 months (B9);
# tini is the first process. The intl extension is built here; the others the code needs are in the base image.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends nginx sudo openssh-client logrotate tini; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get install -y --no-install-recommends libicu-dev; \
    docker-php-ext-install -j"$(nproc)" intl; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark > /dev/null; \
    ldd "$(php -r 'echo ini_get("extension_dir");')"/*.so \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); print so }' \
        | sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual > /dev/null; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    echo 'expose_php = Off' > "$PHP_INI_DIR/conf.d/lg.ini"; \
    php -r 'foreach (["ctype", "curl", "dom", "intl", "mbstring", "pdo_sqlite"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "missing extension: $e\n"); exit(1); } }'

# The two users of B2, with fixed numbers: the files of the data volume keep their owner from one image to the next.
RUN set -eux; \
    useradd --system --uid 950 --gid www-data --home-dir /srv/lg --no-create-home --shell /usr/sbin/nologin lg-web; \
    groupadd --system --gid 951 lgssh; \
    useradd --system --uid 951 --gid lgssh --home-dir /srv/lg/run --no-create-home --shell /usr/sbin/nologin lgssh

COPY app/ /srv/lg/app/
COPY public_html/ /srv/lg/public_html/
COPY vendor/ /srv/lg/vendor/
COPY tests/install.php /srv/lg/tests/
COPY deploy/ /tmp/deploy/

RUN set -eux; \
    SITE=/srv/lg; \
    # the files of deploy/, with their placeholders filled as deploy/README.md says (A5)
    sh /tmp/deploy/fill.sh lg lg-web "$SITE" /etc/ssl/lg /tmp/filled; \
    # the configuration, the notes and the marks of AS59715 do not belong in the image: an invented network takes their place
    install -d -m 755 /usr/local/share/lg/example; \
    install -m 644 /tmp/deploy/docker/example/config.php /tmp/deploy/docker/example/about.php /tmp/deploy/docker/example/ssh_config /usr/local/share/lg/example/; \
    cp /usr/local/share/lg/example/config.php /usr/local/share/lg/example/about.php "$SITE/app/"; \
    # tests/install.php takes the list of the keys and their types from tests/config.php, which in the repository is
    # the network of the fixtures: here the example takes its place, with an AS number that no installation has, so
    # that the checks reserved to the network of the fixtures never apply
    sed "s/^\( *'asn' *=> *\)64500,/\10,    /" /usr/local/share/lg/example/config.php > "$SITE/tests/config.php"; \
    grep -q "^ *'asn' *=> *0," "$SITE/tests/config.php"; \
    rm -f "$SITE/public_html/logo-sbtap.png" "$SITE"/public_html/credit-*.png; \
    sed -i '1s|^# Looking glass AS59715 - https://lg.as59715.net/$|# Looking glass|' "$SITE/public_html/robots.txt"; \
    if grep -q -i -e 59715 -e sbtap "$SITE/public_html/robots.txt"; then echo "robots.txt still names a network" >&2; exit 1; fi; \
    # the settings common to all routers: the "Host *" block of deploy/ssh_config
    sed -n '/^Host \*/,$p' /tmp/filled/ssh_config > /usr/local/share/lg/ssh_defaults; \
    grep -q 'StrictHostKeyChecking yes' /usr/local/share/lg/ssh_defaults; \
    # B2 and B3: folders and owners. ssh/, var/, data/ and log/ are in the data volume.
    install -d -o root -g www-data -m 755 "$SITE"; \
    chown -R root:www-data "$SITE/app" "$SITE/public_html" "$SITE/vendor" "$SITE/tests"; \
    chmod -R u=rwX,go=rX "$SITE/app" "$SITE/public_html" "$SITE/vendor" "$SITE/tests"; \
    install -d -o lgssh -g lgssh -m 700 "$SITE/run"; \
    install -d -o lg-web -g www-data -m 755 "$SITE/tmp" "$SITE/.socks"; \
    install -d -m 755 /data /config; \
    for d in ssh var data log; do ln -s "/data/$d" "$SITE/$d"; done; \
    # B5: runner and sudo rule
    ln -s /usr/local/bin/php /usr/bin/php8.5; \
    install -o root -g root -m 755 /tmp/filled/lg-runner /usr/local/sbin/lg-runner; \
    install -o root -g root -m 440 /tmp/filled/sudoers-lg /etc/sudoers.d/lg; \
    visudo -cf /etc/sudoers.d/lg; \
    # B6: the PHP-FPM pool of deploy/, with what a container changes: errors go to the log of the container,
    # no access log of its own, and the data volume is inside open_basedir (the four folders are links to it)
    rm -f /usr/local/etc/php-fpm.d/*; \
    printf '[global]\nerror_log = /proc/self/fd/2\nlog_limit = 8192\ndaemonize = no\n' > /usr/local/etc/php-fpm.d/00-global.conf; \
    sed -e '/^access\./d' -e '/php_admin_value\[error_log\]/d' \
        -e "s|^php_admin_value\[open_basedir\] = .*|php_admin_value[open_basedir] = $SITE/:/data/:/dev/null|" \
        /tmp/filled/php-fpm-pool.conf > /usr/local/etc/php-fpm.d/lg.conf; \
    printf 'catch_workers_output = yes\ndecorate_workers_output = no\n' >> /usr/local/etc/php-fpm.d/lg.conf; \
    grep -q "open_basedir\] = $SITE/:/data/:/dev/null" /usr/local/etc/php-fpm.d/lg.conf; \
    php-fpm -t; \
    # B7: nginx
    install -m 644 /tmp/deploy/docker/nginx.conf /etc/nginx/nginx.conf; \
    : > /etc/nginx/lg-realip.conf; \
    echo 'listen 8080;' > /etc/nginx/lg-listen.conf; \
    rm -f /etc/nginx/sites-enabled/default; \
    nginx -t; \
    # B9: the rule of deploy/README.md for the query log
    printf '/data/log/access_queries.log {\n    daily\n    rotate 365\n    missingok\n    notifempty\n    compress\n    delaycompress\n    nocreate\n}\n' > /etc/lg-logrotate.conf; \
    install -m 755 /tmp/deploy/docker/entrypoint.sh /usr/local/bin/lg; \
    rm -rf /tmp/deploy /tmp/filled

# Release and commit shown at the bottom of the page: given when the image is built for a release.
ARG LG_RELEASE=""
ARG LG_COMMIT=""
ARG LG_DATE=""
RUN if [ -n "$LG_RELEASE" ] && [ -n "$LG_COMMIT" ]; then \
        printf '{"release":"%s","commit":"%s","date":"%s"}\n' "$LG_RELEASE" "$LG_COMMIT" "$LG_DATE" > /srv/lg/build.json; \
        chmod 644 /srv/lg/build.json; \
    fi

LABEL org.opencontainers.image.title="The ultimate looking glass" \
      org.opencontainers.image.description="A looking glass for network operators: BGP with RPKI and ASPA validation, path map, ping, traceroute and MTR" \
      org.opencontainers.image.source="https://github.com/Antonio-Prado/ultimate-looking-glass" \
      org.opencontainers.image.licenses="EUPL-1.2"

# /config: your configuration (read at every start). /data: the SSH key, saved results, data and the query log.
VOLUME ["/config", "/data"]
EXPOSE 8080
WORKDIR /srv/lg
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/", false, stream_context_create(["http" => ["user_agent" => "lg-healthcheck", "timeout" => 4]])) === false ? 1 : 0);'
ENTRYPOINT ["tini", "--", "/usr/local/bin/lg"]
CMD ["start"]
