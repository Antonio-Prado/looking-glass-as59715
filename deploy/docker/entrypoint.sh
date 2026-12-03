#!/bin/bash
# The command of the container image of the looking glass.
#
#   lg start     (default) prepares the site from /config and /data, then runs nginx, PHP-FPM and the refresh loop
#   lg pubkey    prints the public SSH key, for the restricted user on the routers
#   lg keyscan   prints the host keys of the routers of /config/ssh_config: compare them, then put them in /config/known_hosts
#   lg check     the final checks of deploy/README.md (part D) that can be made from inside the container
#   lg refresh   loads AS names, communities and ASPA objects now
#
# The container starts as root, as a server does: nginx and PHP-FPM drop their privileges themselves, the page
# runs as lg-web and only the runner, as lgssh, can read the SSH key.
set -u

SITE=/srv/lg
SITEUSER=lg-web
SHARE=/usr/local/share/lg

say() { echo "lg: $*"; }
die() { echo "lg: $*" >&2; exit 1; }
as_site() { runuser -u "$SITEUSER" -g www-data -- "$@"; }
as_ssh() { runuser -u lgssh -- "$@"; }

prepare() {
    [ "$(id -u)" = 0 ] || die "the container must start as root (it drops its privileges by itself)"

    # --- the data volume: the folders of B2 that are not in the image
    install -d -o lgssh -g lgssh -m 700 /data/ssh || die "/data cannot be written"
    install -d -o "$SITEUSER" -g www-data -m 700 /data/var
    install -d -o "$SITEUSER" -g www-data -m 750 /data/data /data/log
    chown -R lgssh:lgssh /data/ssh
    chown -R "$SITEUSER":www-data /data/var /data/data /data/log
    find "$SITE/run" -mindepth 1 -delete 2>/dev/null   # control sockets and locks of an earlier run

    # --- the configuration: /config, or the example of the image when /config has none
    if [ ! -f /config/config.php ] && [ -d /config ] && [ -w /config ]; then
        for f in config.php about.php ssh_config; do
            [ -e "/config/$f" ] || cp "$SHARE/example/$f" "/config/$f"
        done
        mkdir -p /config/public
        say "/config had no config.php: the example files were written there. Edit them and restart the container."
    fi
    src=/config
    [ -f /config/config.php ] || src="$SHARE/example"
    install -o root -g www-data -m 644 "$src/config.php" "$SITE/app/config.php"
    if [ -f "$src/about.php" ]; then
        install -o root -g www-data -m 644 "$src/about.php" "$SITE/app/about.php"
    else
        rm -f "$SITE/app/about.php"
    fi

    # --- your logo, favicon and robots.txt: the files of /config/public
    if [ -d /config/public ]; then
        for f in /config/public/*; do
            [ -f "$f" ] || continue
            n=$(basename "$f")
            case "$n" in
                .* | *[!A-Za-z0-9._-]*) say "/config/public/$n skipped: letters, digits, dot, dash and underscore only"; continue ;;
            esac
            case "$n" in
                *.png | *.svg | *.jpg | *.webp | *.ico | robots.txt) install -o root -g www-data -m 644 "$f" "$SITE/public_html/$n" ;;
                *) say "/config/public/$n skipped: only png, svg, jpg, webp, ico files and robots.txt" ;;
            esac
        done
    fi

    # --- B4: SSH. Your Host blocks first, then the settings common to all routers.
    {
        [ -f "$src/ssh_config" ] && cat "$src/ssh_config"
        echo
        cat "$SHARE/ssh_defaults"
    } > /data/ssh/config.new
    install -o lgssh -g lgssh -m 600 /data/ssh/config.new /data/ssh/config
    rm -f /data/ssh/config.new
    if [ -f /config/known_hosts ]; then
        install -o lgssh -g lgssh -m 600 /config/known_hosts /data/ssh/known_hosts
    elif [ ! -e /data/ssh/known_hosts ]; then
        as_ssh touch /data/ssh/known_hosts
    fi
    if [ ! -f /data/ssh/id_ed25519 ]; then
        as_ssh ssh-keygen -q -t ed25519 -N '' -C looking-glass -f /data/ssh/id_ed25519 || die "the SSH key could not be made"
        say "a new SSH key was made: its public half is printed below and by 'lg pubkey'"
    fi
    as_ssh ssh -G -F /data/ssh/config lg-syntax-check > /dev/null || die "/config/ssh_config is not a valid SSH configuration"

    # --- B7: whose word nginx takes for the address of the visitor
    hdr=${LG_REAL_IP_HEADER:-X-Forwarded-For}
    case "$hdr" in
        '' | *[!A-Za-z0-9-]*) die "LG_REAL_IP_HEADER must be the name of a header, such as X-Forwarded-For or X-Real-IP" ;;
    esac
    : > /etc/nginx/lg-realip.conf
    trusted=0
    for p in $(echo "${LG_TRUSTED_PROXIES:-}" | tr ',' ' '); do
        case "$p" in
            *[!0-9A-Fa-f.:/]*) die "LG_TRUSTED_PROXIES: '$p' is not an address or a network (examples: 172.18.0.2 or 172.18.0.0/16)" ;;
        esac
        echo "set_real_ip_from $p;" >> /etc/nginx/lg-realip.conf
        trusted=$((trusted + 1))
    done
    if [ "$trusted" -gt 0 ]; then
        { echo "real_ip_header $hdr;"; echo "real_ip_recursive on;"; } >> /etc/nginx/lg-realip.conf
        say "the address of the visitor is read from $hdr when the request comes from: ${LG_TRUSTED_PROXIES}"
    else
        say "LG_TRUSTED_PROXIES is not set: the address of the visitor is the one the connection comes from."
        say "  Behind a reverse proxy that is the proxy, for everyone: limits, log and \"Your IP\" would all name it. Set LG_TRUSTED_PROXIES to its address."
    fi
    echo 'listen 8080;' > /etc/nginx/lg-listen.conf
    [ -f /proc/net/if_inet6 ] && echo 'listen [::]:8080;' >> /etc/nginx/lg-listen.conf
    nginx -t -q || die "nginx does not accept its configuration"

    # --- A4: the check of the configuration. A looking glass with a wrong configuration does not start.
    if ! out=$(as_site php "$SITE/tests/install.php" 2>&1); then
        echo "$out" >&2
        die "the configuration in /config is not valid: see the lines above and deploy/README.md, step A1"
    fi
    echo "$out" | tail -3 | sed 's/^/lg: /'
    if as_site php -r 'require "/srv/lg/app/lg.php"; exit(lg_asn() === 64500 && str_contains((string)lg_cfg()["public_url"], "example.net") ? 0 : 1);' 2>/dev/null; then
        say "THIS IS THE EXAMPLE CONFIGURATION (AS64500, example.net): the page works, the routers do not exist."
        say "  Write your network in /config/config.php, /config/about.php and /config/ssh_config, then restart."
    fi
}

pubkey() {
    [ -f /data/ssh/id_ed25519.pub ] || die "no key yet: it is made at the first start"
    cat /data/ssh/id_ed25519.pub
}

router_hosts() {
    awk 'tolower($1) == "host" { for (i = 2; i <= NF; i++) if ($i !~ /[*?!]/) print $i }' /data/ssh/config | sort -u
}

keyscan() {
    [ -f /data/ssh/config ] || die "no SSH configuration yet: it is made at the first start"
    for h in $(router_hosts); do
        name=$(as_ssh ssh -G -F /data/ssh/config "$h" | awk '$1 == "hostname" { print $2 }')
        port=$(as_ssh ssh -G -F /data/ssh/config "$h" | awk '$1 == "port" { print $2 }')
        echo "# $h: $name port $port"
        keys=$(as_ssh ssh-keyscan -T 10 -p "$port" -t ed25519,ecdsa,rsa "$name" 2>/dev/null)
        if [ -z "$keys" ]; then
            echo "#   no answer"
            continue
        fi
        echo "$keys"
        echo "$keys" | ssh-keygen -lf - | sed 's/^/#   fingerprint: /'
    done
    echo "#"
    echo "# Nothing was saved. Compare each fingerprint with the one the router itself shows, then put the"
    echo "# lines that do not start with # in /config/known_hosts and restart the container."
}

refresh() {
    as_site php "$SITE/app/refresh.php" "$@"
}

check() {
    bad=0
    result() { if [ "$1" = ok ]; then echo "ok    $2"; else echo "FAIL  $2"; bad=$((bad + 1)); fi; }
    if as_site cat /data/ssh/id_ed25519 > /dev/null 2>&1; then result fail "the site user can read the SSH key"; else result ok "the site user cannot read the SSH key"; fi
    if as_site sudo -n -u lgssh /usr/bin/id > /dev/null 2>&1; then result fail "the site user can run other commands as lgssh"; else result ok "through sudo the site user can run the runner only"; fi
    out=$(as_site sudo -n -u lgssh /usr/local/sbin/lg-runner no-such-router summary - 2>&1)
    case "$out" in
        *"Invalid request"*) result ok "the runner answers, and refuses a router that does not exist" ;;
        *) result fail "the runner did not answer as expected: $out" ;;
    esac
    page=$(php -r 'echo (string)@file_get_contents("http://127.0.0.1:8080/", false, stream_context_create(["http" => ["user_agent" => "lg-healthcheck", "timeout" => 5]]));')
    case "$page" in
        *"<title>Looking glass AS"*) result ok "the page answers" ;;
        *) result fail "the page does not answer on port 8080" ;;
    esac
    [ -s /data/data/lg.sqlite ] && result ok "AS names and communities are loaded" || result fail "no data yet: wait for the first refresh, or run 'lg refresh'"
    for h in $(router_hosts); do
        if as_ssh ssh -F /data/ssh/config -o ControlPath=none "$h" "show bgp summary" > /dev/null 2>&1; then
            result ok "router $h: SSH login and \"show bgp summary\""
        else
            result fail "router $h: no answer to \"show bgp summary\" (host key in /config/known_hosts? restricted user with the key of 'lg pubkey'?)"
        fi
    done
    echo "$bad failed"
    [ "$bad" = 0 ]
}

start() {
    prepare
    say "public SSH key, for the restricted user on each router (deploy/README.md, C1):"
    cat /data/ssh/id_ed25519.pub
    if ! grep -qv '^[[:space:]]*\(#\|$\)' /data/ssh/known_hosts; then
        say "no host key of a router yet: queries fail until /config/known_hosts has them. See 'lg keyscan'."
    fi

    php-fpm -F &
    fpm=$!
    nginx -g 'daemon off;' &
    web=$!
    (
        # B8 and B9: what the timer and logrotate do on a server. LG_REFRESH=off stops both (for tests).
        [ "${LG_REFRESH:-on}" = off ] && exec sleep infinity
        sleep 3
        while :; do
            as_site php "$SITE/app/refresh.php" 2>&1 | sed 's/^/lg refresh: /'
            as_site /usr/sbin/logrotate -s /data/log/.logrotate.state /etc/lg-logrotate.conf 2>&1 | sed 's/^/lg logrotate: /'
            sleep 900
        done
    ) &
    loop=$!
    stopping=0
    trap 'stopping=1; kill -QUIT "$web" "$fpm" 2>/dev/null' TERM INT
    wait -n "$fpm" "$web"
    code=$?
    kill "$web" "$fpm" "$loop" 2>/dev/null
    wait
    [ "$stopping" = 1 ] && exit 0
    say "nginx or PHP-FPM stopped: the container stops too"
    exit "$code"
}

cmd=${1:-start}
[ $# -gt 0 ] && shift
case "$cmd" in
    start) start ;;
    pubkey) pubkey ;;
    keyscan) keyscan ;;
    check) check ;;
    refresh) refresh "$@" ;;
    *) die "unknown command '$cmd': start, pubkey, keyscan, check or refresh" ;;
esac
