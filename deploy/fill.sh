#!/bin/sh
# Fills the placeholders of the files in deploy/ and writes the result into another folder.
#
#   sh deploy/fill.sh <host name> <site user> <site folder> <certificate folder> <output folder>
#
#   sh deploy/fill.sh lg.example.net lg-web /srv/lg /etc/ssl/lg.example.net /tmp/lg-deploy
#
# @LG_HOST@      the name the looking glass answers to (nginx server_name, names of logs and upstreams, pool name)
# @LG_USER@      the system user of the site: runs the PHP-FPM pool and the refresh timer, may call the runner
# @LG_DIR@       the folder of the site (SITE in deploy/README.md), without the final slash
# @LG_CERT_DIR@  the folder with fullchain.pem and privkey.pem, used by the two nginx files
#
# Nothing is installed: read the files in the output folder, then copy them as deploy/README.md says.
set -eu
if [ $# -ne 5 ]; then
    echo "usage: sh deploy/fill.sh <host name> <site user> <site folder> <certificate folder> <output folder>" >&2
    exit 2
fi
here=$(dirname "$0")
host=$1 user=$2 dir=$3 cert=$4 out=$5
for v in "$host" "$user" "$dir" "$cert"; do
    case $v in
        '' | *[!A-Za-z0-9._/-]*) echo "not usable as a value (letters, digits, dot, dash, underscore and slash only): '$v'" >&2; exit 2 ;;
    esac
done
case $host$user in */*) echo "host name and site user cannot contain a slash" >&2; exit 2 ;; esac
case $dir in /*[!/]) ;; *) echo "the site folder must be an absolute path without the final slash: '$dir'" >&2; exit 2 ;; esac
case $cert in /*[!/]) ;; *) echo "the certificate folder must be an absolute path without the final slash: '$cert'" >&2; exit 2 ;; esac
mkdir -p "$out"
for f in nginx-site.conf nginx-proxy.conf php-fpm-pool.conf sudoers-lg ssh_config lg-runner lg-refresh.service lg-refresh.timer; do
    sed -e "s|@LG_HOST@|$host|g" -e "s|@LG_USER@|$user|g" -e "s|@LG_DIR@|$dir|g" -e "s|@LG_CERT_DIR@|$cert|g" "$here/$f" > "$out/$f"
    if grep -n '@LG_[A-Z_]*@' "$out/$f" >&2; then
        echo "a placeholder was left in $out/$f" >&2
        exit 1
    fi
done
echo "written in $out: nginx-site.conf nginx-proxy.conf php-fpm-pool.conf sudoers-lg ssh_config lg-runner lg-refresh.service lg-refresh.timer"
