#!/bin/bash
# End-to-end test of the container image, with a fake router. It needs Docker and nothing else: no router and,
# once the images are built, no service outside this machine. Containers, volumes and the network it makes
# are removed at the end.
#
#   bash tests/container/run.sh            builds the image from this repository and tests it
#   bash tests/container/run.sh <image>    tests an image that already exists
#
# What it checks: the image starts with the example configuration and names no real network; the security
# headers are those of deploy/nginx-site.conf; the site user cannot read the SSH key or run anything but the
# runner; host keys are never accepted by themselves; a query goes from the page to the router over SSH and
# back; saved results and the SSH key survive a new container; the address of the visitor comes from a header
# only when the proxy is trusted; a wrong configuration stops the container with a message.
set -u
cd "$(dirname "$0")/../.." || exit 2

P="lgct$$"
IMG=${1:-}
UA='Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0'
fail=0
n=0

ok() {   # ok <0 = passed> <what>
    n=$((n + 1))
    if [ "$1" = 0 ]; then echo "ok    $2"; else echo "FAIL  $2"; fail=$((fail + 1)); fi
}
has() { case "$1" in *"$2"*) return 0 ;; *) return 1 ;; esac; }
cleanup() {
    docker rm -f "$P-lg" "$P-router" > /dev/null 2>&1
    docker volume rm "$P-config" "$P-data" > /dev/null 2>&1
    docker network rm "$P" > /dev/null 2>&1
    docker rmi "$P-router-img" > /dev/null 2>&1
    [ -n "${BUILT:-}" ] && docker rmi "$BUILT" > /dev/null 2>&1
}
trap cleanup EXIT

# A request from another container of the same network, as a reverse proxy or a visitor would make it.
req() { docker run --rm --network "$P" --entrypoint curl "$IMG" -sS -m 30 "$@"; }
lg_start() {   # lg_start [docker run options]: a new looking glass container on the test volumes
    docker rm -f "$P-lg" > /dev/null 2>&1
    docker run -d --name "$P-lg" --network "$P" -e LG_REFRESH=off -v "$P-config:/config" -v "$P-data:/data" "$@" "$IMG" > /dev/null || return 1
    for _ in $(seq 60); do
        docker exec "$P-lg" php -r 'exit(@file_get_contents("http://127.0.0.1:8080/robots.txt") === false ? 1 : 0);' 2> /dev/null && return 0
        [ "$(docker inspect -f '{{.State.Running}}' "$P-lg" 2> /dev/null)" = true ] || return 1
        sleep 1
    done
    return 1
}

echo "--- images"
if [ -z "$IMG" ]; then
    IMG="$P-img"
    BUILT="$IMG"
    docker build -q -t "$IMG" . > /dev/null || { echo "FAIL  the image does not build"; exit 1; }
fi
docker build -q -t "$P-router-img" -f tests/container/router/Dockerfile . > /dev/null || { echo "FAIL  the fake router does not build"; exit 1; }
docker network create "$P" > /dev/null || exit 1
docker volume create "$P-config" > /dev/null
docker volume create "$P-data" > /dev/null
echo "image: $IMG ($(docker image inspect -f '{{.Architecture}}, {{.Size}}' "$IMG") bytes)"

echo "--- first start: empty /config and /data"
lg_start
ok $? "the container starts with nothing in /config"
logs=$(docker logs "$P-lg" 2>&1)
has "$logs" "THIS IS THE EXAMPLE CONFIGURATION"; ok $? "it says that it runs the example configuration"
has "$logs" "LG_TRUSTED_PROXIES is not set"; ok $? "it warns that no proxy is trusted"
has "$logs" "ssh-ed25519 "; ok $? "it prints the public SSH key"
has "$logs" "RPKI: the public Cloudflare validator"; ok $? "the example configuration uses the public RPKI validator"
files=$(docker exec "$P-lg" sh -c 'ls /config | tr "\n" " "')
[ "$files" = "about.php config.php public ssh_config " ]; ok $? "the example files are written in /config ($files)"

home=$(req -A "$UA" "http://$P-lg:8080/")
has "$home" "<title>Looking glass AS64500</title>"; ok $? "the page answers as the invented network AS64500"
real=$(echo "$home" | grep -c -i -e '59715' -e 'sbtap' -e 'san benedetto' -e 'ascoli' -e 'credit-' -e 'cymru' -e 'prado</')
[ "$real" = 0 ]; ok $? "the page names no real network, operator or credit"
has "$home" "ROA and ASPA: Cloudflare RPKI validator"; ok $? "the footer names the public RPKI validator"
for f in logo-sbtap.png credit-ripe-ncc-member.png credit-team-cymru.png; do
    [ "$(req -o /dev/null -w '%{http_code}' "http://$P-lg:8080/$f")" = 404 ]; ok $? "the image does not carry $f"
done
for f in lg.css lg.js logo-lg.png robots.txt world-v1.svg flags/it.svg; do
    [ "$(req -o /dev/null -w '%{http_code}' "http://$P-lg:8080/$f")" = 200 ]; ok $? "$f is served"
done
robots=$(req "http://$P-lg:8080/robots.txt")
has "$robots" "59715"; [ $? = 1 ]; ok $? "robots.txt names no real network"
found=$(docker run --rm --entrypoint sh "$IMG" -c 'grep -rIli -e "as59715\.net" -e sbtap /srv/lg /usr/local/share/lg /usr/local/sbin /usr/local/bin/lg /etc/nginx /etc/sudoers.d /usr/local/etc/php-fpm.d 2> /dev/null | tr "\n" " "')
[ -z "$found" ]; ok $? "no file of the image holds the addresses or the operator of a real network ($found)"

head=$(req -A "$UA" -o /dev/null -D - "http://$P-lg:8080/" | tr -d '\r')
want=$(grep -o 'add_header [A-Za-z-]* "[^"]*"' deploy/nginx-site.conf | sort -u)
got=$(grep -o 'add_header [A-Za-z-]* "[^"]*"' deploy/docker/nginx.conf | sort -u)
[ -n "$want" ] && [ "$want" = "$got" ]; ok $? "the security headers of the image are those of deploy/nginx-site.conf"
echo "$head" | grep -qi "^content-security-policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'"; ok $? "the page is sent with the Content-Security-Policy"
echo "$head" | grep -qi "^cache-control:.*no-store"; ok $? "the page is sent with no-store"
[ "$(req -A 'curl/8.0' -o /dev/null -w '%{http_code}' "http://$P-lg:8080/?r=r1&t=summary&q=")" = 403 ]; ok $? "a declared tool cannot run a query (403)"

echo "--- the web process and the SSH key"
chk=$(docker exec "$P-lg" lg check 2>&1)
has "$chk" "ok    the site user cannot read the SSH key"; ok $? "the site user cannot read the SSH key"
has "$chk" "ok    through sudo the site user can run the runner only"; ok $? "through sudo the site user can run the runner only"
has "$chk" "ok    the runner answers, and refuses a router that does not exist"; ok $? "the runner refuses a router that does not exist"
has "$chk" "FAIL  router router-1"; ok $? "'lg check' reports the router that cannot be reached"
docker exec "$P-lg" runuser -u lg-web -g www-data -- cat /data/ssh/config > /dev/null 2>&1; [ $? != 0 ]; ok $? "the site user cannot read the SSH configuration either"
perm=$(docker exec "$P-lg" stat -c '%U:%G %a' /data/ssh /data/ssh/id_ed25519 /data/var | tr '\n' ' ')
[ "$perm" = "lgssh:lgssh 700 lgssh:lgssh 600 lg-web:www-data 700 " ]; ok $? "owners and modes of the data volume ($perm)"

echo "--- the address of the visitor"
page=$(req -A "$UA" -H 'X-Forwarded-For: 203.0.113.9' "http://$P-lg:8080/")
has "$page" "203.0.113.9"; [ $? = 1 ]; ok $? "with no trusted proxy, X-Forwarded-For does not choose the address of the visitor"
codes=$(docker exec "$P-lg" sh -c 'for i in $(seq 60); do curl -s -o /dev/null -w "%{http_code}\n" -A Mozilla/5.0 http://127.0.0.1:8080/; done | sort | uniq -c | tr "\n" " "')
has "$codes" " 429"; ok $? "sixty requests in a row meet the limit of 2 per second ($codes)"
has "$codes" " 200"; ok $? "and the first ones are served"

echo "--- a router"
docker run -d --name "$P-router" --network "$P" "$P-router-img" > /dev/null
ok $? "the fake router starts"
docker exec "$P-lg" lg pubkey | docker exec -i "$P-router" sh -c 'cat > /home/lg/.ssh/authorized_keys && chown lg:lg /home/lg/.ssh/authorized_keys && chmod 600 /home/lg/.ssh/authorized_keys'
docker exec "$P-lg" sh -c "sed -i 's/HostName 198.51.100.1/HostName $P-router/' /config/ssh_config && sed -i \"s|'rpki_public'    => \\['url' => 'https://rpki.cloudflare.com/api/graphql'|'rpki_public'    => ['url' => ''|\" /config/config.php"
docker exec "$P-lg" grep -q "'rpki_public'    => \['url' => ''," /config/config.php; ok $? "test configuration: no RPKI validator, so that nothing leaves this machine"
lg_start
ok $? "the container starts again with the changed configuration"
has "$(docker logs "$P-lg" 2>&1)" "RPKI: no validator"; ok $? "it says that there is no RPKI validator"
has "$(docker logs "$P-lg" 2>&1)" "no host key of a router yet"; ok $? "it says that no host key is known"

q="http://$P-lg:8080/?r=r1&t=summary&q="
page=$(req -A "$UA" "$q")
has "$page" 'class="err"'; ok $? "without the host key of the router the query fails with an error in the page"
[ "$(docker exec "$P-lg" sh -c 'grep -vc "^#" /data/ssh/known_hosts')" = 0 ]; ok $? "and no host key was accepted by itself"
scan=$(docker exec "$P-lg" lg keyscan 2>&1)
has "$scan" "fingerprint: "; ok $? "'lg keyscan' prints the keys of the router with their fingerprints"
[ "$(docker exec "$P-lg" sh -c 'grep -vc "^#" /data/ssh/known_hosts')" = 0 ]; ok $? "'lg keyscan' saves nothing"
echo "$scan" | grep -v '^#' | docker exec -i "$P-lg" sh -c 'cat > /config/known_hosts'
key1=$(docker exec "$P-lg" lg pubkey)
lg_start
ok $? "the container starts again with /config/known_hosts"
chk=$(docker exec "$P-lg" lg check 2>&1)
has "$chk" "ok    router router-1"; ok $? "'lg check' reaches the router"
page=$(req -A "$UA" "$q")
has "$page" "Established"; ok $? "bgp summary: the answer of the router is in the page"
has "$page" 'class="err"'; [ $? = 1 ]; ok $? "bgp summary: no error"
id=$(echo "$page" | grep -o '/?id=[A-Za-z0-9]*' | head -1)
[ -n "$id" ]; ok $? "the answer has a permanent link ($id)"
page=$(req -A "$UA" "http://$P-lg:8080/?r=r1&t=detail&q=8.8.8.8")
has "$page" "15169"; ok $? "bgp detail route: the path to 8.8.8.8 is in the page"
has "$page" "not checked"; ok $? "with no validator, ROA is \"not checked\", not \"no ROA\""
cmds=$(docker exec "$P-router" cat /tmp/commands | sort -u | tr '\n' ';')
has "$cmds" "show bgp summary | display json;"; ok $? "the router received the fixed commands ($cmds)"
log=$(docker exec "$P-lg" sh -c 'tail -1 /data/log/access_queries.log')
has "$log" '"summary"' || has "$log" '"detail"'; ok $? "the query is in the query log"

echo "--- a new container on the same volumes, behind a trusted proxy"
net=$(docker network inspect -f '{{(index .IPAM.Config 0).Subnet}}' "$P")
lg_start -e "LG_TRUSTED_PROXIES=$net"
ok $? "a new container starts on the same volumes"
[ "$(docker exec "$P-lg" lg pubkey)" = "$key1" ]; ok $? "the SSH key is the same"
page=$(req -A "$UA" "http://$P-lg:8080$id")
has "$page" "Saved result" && has "$page" "Established"; ok $? "the saved result still opens"
page=$(req -A "$UA" -H 'X-Forwarded-For: 203.0.113.9' "http://$P-lg:8080/")
has "$page" "203.0.113.9"; ok $? "from a trusted proxy ($net), X-Forwarded-For gives the address of the visitor"

echo "--- wrong settings stop the container"
out=$(docker run --rm --network "$P" -e 'LG_TRUSTED_PROXIES=192.0.2.1;include /etc/passwd' "$IMG" 2>&1)
[ $? != 0 ] && has "$out" "is not an address or a network"; ok $? "LG_TRUSTED_PROXIES with anything but addresses is refused"
docker exec "$P-lg" sh -c "sed -i \"s/'asn'      => 64500,/'asn'      => 'x',/\" /config/config.php"
lg_start; [ $? != 0 ]; ok $? "a configuration without a valid AS number does not start"
has "$(docker logs "$P-lg" 2>&1)" "the configuration in /config is not valid"; ok $? "and the log says why"

echo "$n checks, $fail failed."
[ "$fail" = 0 ]
