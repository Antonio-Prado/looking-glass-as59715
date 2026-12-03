# Installing the looking glass

This guide takes you from a copy of this repository to a working looking glass for your own network. It
describes the installation used in production: Debian, nginx, PHP-FPM 8.5, one folder for the site and two
system users.

If you prefer a container, [`deploy/docker/README.md`](docker/README.md) does part B for you: the image
holds nginx, PHP-FPM and the runner. Parts A (your configuration) and C (your routers) are the same.

Nothing in the code is edited. What belongs to your network (AS number, operator, logo, routers, texts) is
in `app/config.php` and `app/about.php`; what belongs to your server (host name, site user, site folder) is
a placeholder in the files of `deploy/`, filled by `deploy/fill.sh`.

In this page `SITE` stands for the folder of the site (for example `/srv/lg`), `SITEUSER` for the site
user (for example `lg-web`) and `FILLED` for the folder where `deploy/fill.sh` writes its files.

## The steps

Follow them in order. Each one says where it is described and how to check it before going on.

**In your copy of the repository** (no server needed):

| | Step | Check |
|---|---|---|
| A1 | Describe your network in `app/config.php`: AS number, operator, routers (as many as you want) and the rest. See [A1](#a1-appconfigphp-your-network-and-your-routers). | |
| A2 | Write your "Accessibility" and "Privacy" sections in `app/about.php`. See [A2](#a2-appaboutphp). | |
| A3 | Put your logo and favicon in `public_html/` and name the logo in `public_html/robots.txt`. See [A3](#a3-logo-favicon-and-robotstxt). | |
| A4 | Check the three steps above. | `php tests/install.php` ends with `0 failed` and lists your routers |
| A5 | Fill the placeholders of the files in `deploy/`, then set the addresses of your routers in `FILLED/ssh_config`. See [A5](#a5-the-files-of-deploy). | `grep -c '^Host ' FILLED/ssh_config` is the number of your routers plus one |

**On the web server**, as root:

| | Step | Check |
|---|---|---|
| B1 | Install the packages. See [B1](#b1-packages). | `php8.5 -v`, `nginx -v` |
| B2 | Create the two users and the folders. See [B2](#b2-users-and-folders). | `ls -la SITE` matches the table |
| B3 | Copy `app/`, `public_html/` and `vendor/` into `SITE/`. See [B3](#b3-application). | the command of B3 prints your AS number |
| B4 | Create the SSH key, install the SSH configuration and the host keys of the routers. See [B4](#b4-ssh-key-and-configuration). | `ls -la SITE/ssh` |
| B5 | Install the runner and the sudo rule. See [B5](#b5-runner-and-sudo-rule). | the two commands of B5 |
| B6 | Install the PHP-FPM pool. See [B6](#b6-php-fpm-pool). | `php-fpm8.5 -t` |
| B7 | Install the nginx virtual host. See [B7](#b7-nginx). | `nginx -t`, then the `curl` of B7 |
| B8 | Install the refresh timer and load the data once. See [B8](#b8-refresh-timer). | `SITE/data/lg.sqlite` exists |
| B9 | Rotate the query log. See [B9](#b9-query-log). | |

**On each router:**

| | Step | Check |
|---|---|---|
| C1 | Create the restricted user with the public key made in B4. See [C1](#c1-the-restricted-user-on-each-router). | as `lgssh`: `ssh -F SITE/ssh/config <host alias> "show bgp summary"` |

**At the end:** the checks of [D](#d-final-checks).

## A. In your copy of the repository

### A1. `app/config.php`: your network and your routers

The comments in the file explain every key. The file as published holds the values of AS59715, as an
example. Set these:

- **`asn`**: your AS number, an integer. It is required: without it the looking glass stops with an error.
- **`operator`**, **`home_url`**, **`timezone`**: the short name of the operator (`''` shows the AS number
  only), its web site (the link of the logo; `''` for no link) and the time zone of the dates shown.
- **`logo`**: the file in `public_html/`, the size it is shown at and the size of the file (`'src' => ''`
  means no logo). See A3.
- **`texts`**: three optional sentences about the network, in plain text: which sessions `bgp summary`
  shows (below the table and in the guide) and how the routers differ. An empty value gives a generic
  sentence or none.
- **`routers`**: your routers. See below.
- **`public_url`**, **`http_ua`**, **`contact`**, **`author`**: the address of the looking glass, the
  User-Agent of its own requests, the contact address shown in the page and the author in its metadata.
- **`rpki_api`**: your Routinator instance, for ROA validity and ASPA objects. It is the fastest source
  and depends on nobody else.
- **`rpki_public`**: used only when `rpki_api` is empty. Its `url` is the public RPKI validator of
  Cloudflare (the interface of the portal rpki.cloudflare.com): nothing to install, but no published
  documentation, terms or guarantee, and slower answers (`timeout` and `budget` take the place of
  `rpki_timeout` and `enrich_budget`). Your server, not the visitor, sends it the prefix and the origin AS
  of every validity it asks, and reads its list of ASPA objects at every refresh: say so in your Privacy
  section (A2). With `rpki_api` empty and `'url' => ''`, or without the key, there is no validator: the
  looking glass works, `rpki check` says so, routes carry no ROA state and AS paths no ASPA state.
  `php tests/install.php` (A4) names the source in use.
- **`project_url`**: the repository linked at the bottom of the page (`''` removes the three items Release,
  Source and Contribute). If you run a modified copy, point it to your own repository. The release and the
  commit in use are not in the code: they are read from `SITE/build.json` (`build_file`), see "Updating".
- **`cite_doi`**: the DOI of the project, for the item "Cite" of the same line (`''` = no item).
- **`feeds`**, **`manual_feed`**, **`feeds_disabled`**, **`feed_sources`**, **`blackhole_community`**: the
  blackhole service of the network. Without one, set `blackhole_community` to `''` and the lists to `[]`:
  the guide then does not mention blackholes.
- **`summary_ibgp_peers`**, **`summary_show_asn`**, **`summary_labels`**: which internal sessions
  `bgp summary` shows besides the external ones, and with which label. `summary_ibgp_peers` maps the
  address of an internal neighbour to the name shown for it ("iBGP with ..."): one or more entries per
  router, or `[]` to show no internal session.
- `client_limits`, `router_limits`, `heavy_limits`, `cache_ttl` and the timeouts can stay as they are.

The site folder is not written anywhere in this file: it is the folder that contains `app/`.

#### Routers: as many as you want

`routers` is a list with one entry per router. There can be one router or many: nothing in the code
assumes a number.

```php
'routers' => [
    'north' => ['host' => 'rt-north', 'place' => 'Northtown', 'source4' => '192.0.2.1', 'lon' => -74.0, 'lat' => 40.7],
    'south' => ['host' => 'rt-south', 'place' => 'Southport'],
    'lab'   => ['host' => 'rt-lab',   'place' => 'Laboratory', 'driver' => 'junos'],
],
```

- **The key** (`north`) is the value of the `r` parameter in the address of the page and in permanent
  links: letters, digits, dot, dash and underscore. Choose it once: after a change, the links people have
  kept to live queries go to the first router (saved results still open as they were).
- **The order** is the order of the choices in the page. The first router is the one chosen when the
  address names none, and the guide takes its examples from the first and, once, from the second.
- **`host`** (required) is the alias of the router in the SSH configuration: `FILLED/ssh_config` needs a
  `Host` block with the same name (A5). The page shows it next to the place.
- **`place`** (required) is the name of the place, shown as the name of the choice.
- **`driver`** names the file in `app/drivers/` for the router's operating system. Without it, `junos`.
  Routers of different systems can be mixed, each with its driver (`docs/drivers.md`).
- **`source4`** is the routable IPv4 address that ping and traceroute leave from. Without it the router
  chooses the address itself.
- **`lon`** and **`lat`** place the router on the path map of `bgp detail`. Without them that router shows
  no map.

To add a router later: add its entry here, add its `Host` block to `SITE/ssh/config` and its host key to
`SITE/ssh/known_hosts` (B4), create the restricted user on it (C1). To remove one: delete its entry; its
saved results keep opening.

### A2. `app/about.php`

The sections "Accessibility" and "Privacy" of the guide, which the items of the same name at the bottom of
the page lead to. The file as published describes the AS59715 installation: what it logs and for how long,
what has been checked and how. Write what is true for yours. A section that is empty or missing is not
shown, and neither is its item.

### A3. Logo, favicon and `robots.txt`

The page shows two images, both named in `app/config.php` with the real size of their files:

- `logo`, in the header: `public_html/logo-lg.png`, the logo of the project, which the licence covers. Keep
  it, or put your own image in `public_html/` and name it there. `public_html/favicon.ico` is the same
  drawing; `deploy/mkico.py` builds another one from PNG files of 16, 32 and 48 pixels.
- `operator_logo`, in the footer, with the name of the operator and the link to `home_url`:
  `public_html/logo-sbtap.png` is the SBTAP logo, which the licence does not cover. Replace it with your
  own, or set its `src` to `''` (or delete the key) to show none. Without it the image of the header stands
  for the operator: it carries the name of the operator and the link to `home_url`, as it did up to 1.3.1.
- If you change the image of the header, change the last `Allow:` line of `public_html/robots.txt` to its
  name (link previews read it). The comment in the first line of that file names the site: change it too.

The footer can end with a row of credits, `credits` in `app/config.php`: groups with a `label` ("Member
of", "Validated by") and one or more `logos`. A logo is an image in `public_html/` with its sizes, a `name`
and a `url` (an https address); `'text' => true` writes the name beside the image, for logos that are only
a drawing. Images that carry their name are shown on a white background, in the dark theme too. The
repository has the credits of AS59715 (`public_html/credit-*.png`): they are statements about that network
and marks of other people, so write your own, or delete the key to show none. Prefer PNG files twice the size they are shown at (28 pixels high on the page): the page is
served with a content security policy that blocks the styles inside an SVG file.

`public_html/world-v1.svg` is the background of the path map. Saved results embed its coordinates and its
name: do not change the file. A different background needs a new name; `deploy/world_svg.py` generates it
from Natural Earth data.

### A4. Check

```
php tests/install.php
```

It reads `app/config.php` and says which key is missing or of the wrong kind, whether every router has what
it needs, whether the logo exists with the declared size and is allowed in `robots.txt`, and whether the
page can be built. Its last lines are the list of your routers and `0 failed`.

The other tests (`tests/run.php`, `tests/xss.php`, `tests/driver.php`, `tests/identity.php`) do not read
`app/config.php`: they use `tests/config.php`, the network the fixtures come from, and pass whatever your
configuration is.

### A5. The files of `deploy/`

| Placeholder | Meaning | Files |
|---|---|---|
| `@LG_HOST@` | the name the looking glass answers to | `deploy/nginx-site.conf`, `deploy/nginx-proxy.conf` (server name, names of logs and upstreams), `deploy/php-fpm-pool.conf` (name of the pool) |
| `@LG_USER@` | the site user, `SITEUSER` | `deploy/php-fpm-pool.conf`, `deploy/lg-refresh.service`, `deploy/sudoers-lg` |
| `@LG_DIR@` | the site folder, `SITE` | `deploy/lg-runner`, `deploy/lg-refresh.service`, `deploy/php-fpm-pool.conf`, `deploy/ssh_config`, `deploy/nginx-site.conf` |
| `@LG_CERT_DIR@` | the folder with `fullchain.pem` and `privkey.pem` | `deploy/nginx-site.conf`, `deploy/nginx-proxy.conf` |

Fill them all at once. The command writes the filled files into another folder and installs nothing:

```
sh deploy/fill.sh lg.example.net lg-web /srv/lg /etc/ssl/lg.example.net /tmp/lg-deploy
```

The arguments are host name, site user, site folder, certificate folder and output folder (`FILLED`).

Then edit `FILLED/ssh_config`: one `Host` block per router, named as `host` in `routers`, with the address
the web server reaches the router at; and the SSH port in the `Host *` block.

```
Host rt-north
    HostName 198.51.100.1
Host rt-south
    HostName 198.51.100.2
```

What is still written in the files, to change by hand where it differs:

| Value | Files |
|---|---|
| `php8.5` | `deploy/lg-runner` (first line), `deploy/lg-refresh.service` |
| the user `lgssh` | `app/config.php` (`runner_user`), `deploy/sudoers-lg` |
| the group `www-data` | `deploy/php-fpm-pool.conf`, `deploy/lg-refresh.service` |
| the retention of the query log, 12 months | the footer in `app/lg.php`, `app/about.php` |

## B. On the web server

### B1. Packages

On Debian, with PHP 8.5 packaged as `php8.5-*` (Debian 12 needs an additional package archive for it, such
as packages.sury.org):

```
apt-get install nginx sudo openssh-client php8.5-fpm php8.5-cli php8.5-curl php8.5-intl php8.5-mbstring php8.5-sqlite3 php8.5-xml
```

### B2. Users and folders

Two system users:

- the **site user** runs the PHP-FPM pool and the refresh timer. It can write only where the table says.
- **`lgssh`** owns the SSH key and is the only user that talks to the routers. Its home is `SITE/run`.

```
SITE=/srv/lg
SITEUSER=lg-web
useradd --system --home-dir "$SITE" --no-create-home --gid www-data --shell /usr/sbin/nologin "$SITEUSER"
useradd --system --home-dir "$SITE/run" --no-create-home --user-group --shell /usr/sbin/nologin lgssh
install -d -o root -g www-data -m 755 "$SITE"
install -d -o lgssh -g lgssh -m 700 "$SITE/ssh" "$SITE/run"
install -d -o "$SITEUSER" -g www-data -m 700 "$SITE/var"
install -d -o "$SITEUSER" -g www-data -m 750 "$SITE/data" "$SITE/log"
install -d -o "$SITEUSER" -g www-data -m 755 "$SITE/tmp" "$SITE/.socks"
```

| Path | Owner, mode | Content |
|---|---|---|
| `SITE/` | root:www-data, 755 | |
| `SITE/public_html/` | root:www-data, 644 and 755 | the web root, from `public_html/` |
| `SITE/app/` | root:www-data, 644 and 755 | from `app/`; read by the pool and by `lgssh`, written only by root |
| `SITE/vendor/` | root:www-data, 644 and 755 | from `vendor/` |
| `SITE/ssh/` | lgssh, 700 | `config`, the private key (600), `known_hosts` |
| `SITE/run/` | lgssh, 700 | SSH control sockets, locks, per-router limits |
| `SITE/var/` | site user, 700 | cache, per-visitor limits, saved results (`snapshots.sqlite`) |
| `SITE/data/` | site user:www-data, 750 | `lg.sqlite`, written by the timer |
| `SITE/log/` | site user:www-data, 750 | the query log and the PHP error log |
| `SITE/tmp/` | site user, 755 | temporary files of the pool |
| `SITE/.socks/` | site user, 755 | the socket of the pool |

The web process must not be able to rewrite `public_html/` or `app/`, and must not be able to read `ssh/`
or `run/`. That separation is the point of the design: check it at the end (D).

### B3. Application

From your copy of the repository, with the files edited in A:

```
cp -R app public_html vendor "$SITE/"
chown -R root:www-data "$SITE/app" "$SITE/public_html" "$SITE/vendor"
chmod -R u=rwX,go=rX "$SITE/app" "$SITE/public_html" "$SITE/vendor"
```

`tests/`, `fixtures/`, `deploy/` and `docs/` are not installed.

Check that the site user reads the code and your configuration. This prints your AS number:

```
sudo -u "$SITEUSER" php8.5 -r "require '$SITE/app/lg.php'; echo lg_as(), PHP_EOL;"
```

### B4. SSH key and configuration

```
sudo -u lgssh ssh-keygen -t ed25519 -N '' -C looking-glass -f "$SITE/ssh/id_ed25519"
install -o lgssh -g lgssh -m 600 FILLED/ssh_config "$SITE/ssh/config"
```

The public key, `SITE/ssh/id_ed25519.pub`, is the one to put on the routers (C1).

Fill `SITE/ssh/known_hosts` (owner `lgssh`) with the host key of every router, for example with
`ssh-keyscan -p <port> <address>`, and compare the fingerprints with the routers themselves. The SSH
configuration accepts only keys listed there and never adds one by itself.

The looking glass keeps one persistent SSH connection per router and sends one query at a time to each,
because routers usually limit the number and the rate of SSH connections for everybody.

### B5. Runner and sudo rule

```
install -o root -g root -m 755 FILLED/lg-runner /usr/local/sbin/lg-runner
install -o root -g root -m 440 FILLED/sudoers-lg /etc/sudoers.d/lg
visudo -cf /etc/sudoers.d/lg
```

Keep a name without dots for the sudo rule: sudo ignores files in that folder whose name contains one.

The rule lets the site user run the runner as `lgssh`, and nothing else. The runner validates router,
command and address again and builds the router command itself.

Check the chain, from the site user to the runner. The first command must print
`{"error":"Invalid request.","status":400}`: the runner started as `lgssh`, read the configuration and
refused a router that does not exist. The second must be refused by sudo:

```
sudo -u "$SITEUSER" sudo -n -u lgssh /usr/local/sbin/lg-runner no-such-router summary -
sudo -u "$SITEUSER" sudo -n -u lgssh /usr/bin/id
```

### B6. PHP-FPM pool

```
install -o root -g root -m 644 FILLED/php-fpm-pool.conf /etc/php/8.5/fpm/pool.d/lg.conf
php-fpm8.5 -t
systemctl restart php8.5-fpm
```

The socket belongs to `www-data` with mode 0600, so that only nginx can connect, and `open_basedir` is the
site folder.

A reload of PHP-FPM does not change owner and mode of a socket that is already open: after changing
`listen.owner` or `listen.mode`, restart it. Test the configuration (`php-fpm8.5 -t`) before any reload.

### B7. nginx

#### Web server: `FILLED/nginx-site.conf`

The file is the production one and carries three things of the production host. Before installing it:

- **Includes.** `include general_params;` is a server-wide file of the production host that is not in this
  repository: delete the line. It sets `expires 24h`, which is why the virtual host says `expires off`
  where the page is produced: results must not stay in the browser cache. `proxy_params` and
  `fastcgi_params` are the stock files of the Debian package.
- **Log format.** The `access_log` lines end with `main`, a log format defined in the production
  `nginx.conf`. Define a format with that name, or delete the word from the three lines.
- **Visitor address.** `set_real_ip_from` lists the addresses of the reverse proxy: `X-Real-IP` is trusted
  only from there, so that a client that reaches the web server directly cannot choose the address used
  for limits and logs. Put the addresses of your proxy; without a reverse proxy, delete the two
  `set_real_ip_from` lines and the `real_ip_header` line.

The certificate is read from the certificate folder given to `deploy/fill.sh` (`fullchain.pem` and
`privkey.pem`): put your certificate there before starting. The `location` of the logo names
`logo-sbtap.png`: put the name of yours.

```
install -o root -g root -m 644 FILLED/nginx-site.conf /etc/nginx/sites-available/lg.conf
ln -s ../sites-available/lg.conf /etc/nginx/sites-enabled/lg.conf
nginx -t
systemctl reload nginx
```

**Security headers.** The page is produced by the PHP location, through an internal redirect from `/`, and
`add_header` in `location /` does not apply to it: the headers are repeated in both places. After any
change, check that the page carries `content-security-policy` and `cache-control: no-store`:

```
curl -sI -A "Mozilla/5.0" https://<host name>/
```

A missing path is not a valid test: its 404 carries the headers of `location /` even when the page does
not.

#### Reverse proxy: `FILLED/nginx-proxy.conf`

Optional, for a separate host in front of the web server. It limits the page, the only address that
reaches PHP, to 2 requests per second per address with a burst of 20, and leaves static files free. It
includes server-wide files that are not in this repository (`log_dest.conf`, `ssl_params`,
`ssl_hsts_params`, `proxy_params`, `generic_params`) and uses an upstream, `@LG_HOST@_web_cluster`, that
must be defined to point to the web server: the file has an example of it, commented out.

It needs nginx 1.25 or later with HTTP/3: it says `listen ... quic` and `http2 on`. The nginx 1.22 of
Debian 12 refuses both: there, delete the two `quic` lines and the `http2 on` line and write
`listen 443 ssl http2;`.

The page must never be kept in a proxy cache: its last line shows the address of the visitor, and a cached
copy would show it to somebody else. The file says `proxy_no_cache 1`; keep it, and keep the
`cache-control: no-store` of the page.

Run `nginx -t` before every reload.

### B8. Refresh timer

```
install -o root -g root -m 644 FILLED/lg-refresh.service FILLED/lg-refresh.timer /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now lg-refresh.timer
sudo -u "$SITEUSER" php8.5 "$SITE/app/refresh.php" --force
```

The timer runs `app/refresh.php` every 15 minutes as the site user and writes only in `SITE/data/`: ASPA
objects at every run (from `rpki_api`, or from the public validator of `rpki_public`), the RIPE NCC
`asn.txt` once a day, the community dictionary when it changes. The last command loads the data once by
hand; it needs to reach `ftp.ripe.net` and the validator. The log is in the journal of the `lg-refresh` unit.

Until the data is loaded the looking glass works, and its footer says that AS names are not available. If
the validator cannot be reached the command still ends well: AS names and communities are loaded, ASPA
objects are not.

### B9. Query log

The application writes one JSON line per query in `SITE/log/access_queries.log`, and the page tells visitors
that the log is kept for 12 months. Rotation is not part of the application. A logrotate rule such as this
one keeps that promise:

```
SITE/log/access_queries.log {
    daily
    rotate 365
    missingok
    notifempty
    compress
    delaycompress
    nocreate
}
```

With `nocreate` the application creates the new file, so the folder, and not only the file, must be
writable by the site user. If the retention changes, change the sentence in the footer (`app/lg.php`) and
the one in `app/about.php` too.

## C. On each router

### C1. The restricted user on each router

The looking glass logs in as a user that can run only the commands it needs. The steps below are for
Junos, the system of the included driver; for another system write the equivalent together with its driver
(see `docs/drivers.md`).

In `deploy/junos-lg.set`, replace `@PUBKEY@` with the public key made in B4 and apply the lines on each
router. Use `configure exclusive`, `show | compare`, `commit check` and `commit confirmed`, test, then
`commit`. The comments in that file explain what the login class can and cannot forbid.

Then test from the web server, once per router:

```
sudo -u lgssh ssh -F "$SITE/ssh/config" rt-north "show bgp summary"
```

## D. Final checks

- Open the page in a browser and run one query per command and per router.
- From the command line use a browser User-Agent: the looking glass answers 403 to queries from `curl`
  and other declared tools.
- As the site user, try to read the key and to run a command other than the runner through sudo. Both
  must fail:

  ```
  sudo -u "$SITEUSER" cat "$SITE/ssh/id_ed25519"
  sudo -u "$SITEUSER" sudo -n -u lgssh /usr/bin/id
  ```

- A query to a router that cannot be reached must answer with an error in the page, not with a blank page
  or a PHP error: stop one router's SSH access and try.

## Updating

- **Code:** copy `app/*.php` and `app/drivers/*.php` as root, keeping your `app/config.php` and `app/about.php`. A
  new version may add keys to `app/config.php`: the release notes list them, and `php tests/install.php`
  names the ones that are missing. Put the new keys in place before the new code. When `public_html/lg.css`
  or `public_html/lg.js` change, raise the `?v=` number in `app/lg.php`, because browsers and proxies keep
  the old file.
- **Release and commit shown in the page:** the last line of the page starts with "Release · Source · Contribute".
  Release and commit come from `SITE/build.json`, written by hand after each update, readable by the site
  user:

  ```json
  {"release": "1.2.0", "commit": "<the 40 hexadecimal digits of the commit>", "date": "2026-12-03T10:30:00+01:00"}
  ```

  `release` is the version without the `v`, `date` the date of the commit; the page shows it in the
  time zone of `timezone` in `app/config.php`. Every value is optional and is checked: one that is missing
  or not valid hides its item, and without the file "Contribute" is the only one of the three. Update the
  file with the code, or the page will name an old commit.
- **Saved results:** `SITE/var/snapshots.sqlite` uses write-ahead logging. Open it only as the site user:
  side files created by another user would block the application.
- **Routers:** after a change to the BGP configuration that alters the answers (add-path, multipath, path
  protection), capture new fixtures and run the tests again.
