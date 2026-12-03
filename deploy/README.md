# Installing the looking glass

This guide describes the production installation. It was written for one site: paths, user names and the
PHP version are written into several files, listed below, and installing elsewhere means editing them.

In the rest of this page `SITE` stands for `/mnt/www/sites/lg.as59715.net`, the folder of the site.

## What is hard-coded, and where

| Value | Files |
|---|---|
| the site folder | `app/config.php` (default of `$base`; the `LG_BASE` environment variable overrides it), `deploy/lg-runner`, `deploy/lg-refresh.service`, `deploy/pool-lg.as59715.net.conf`, `deploy/ssh_config`, `deploy/nginx-lg.as59715.net.conf` |
| `php8.5` | `deploy/lg-runner` (first line), `deploy/lg-refresh.service`, the pool file's folder |
| the site user `lg.as59715.net` | `deploy/pool-lg.as59715.net.conf`, `deploy/lg-refresh.service`, `deploy/sudoers-lg_as59715_net` |
| the user `lgssh` | `app/config.php` (`runner_user`), `deploy/sudoers-lg_as59715_net` |
| the host name `lg.as59715.net` | both nginx files, `app/config.php` (`public_url`, `http_ua`), `public_html/robots.txt` (comment) |
| the time zone `Europe/Rome` | `app/lg.php` |

## 1. Users and folders

Two system users:

- the **site user** runs the PHP-FPM pool and the refresh timer. It can write only where the table says.
- **`lgssh`** owns the SSH key and is the only user that talks to the routers. Its home is `SITE/run`.

| Path | Owner, mode | Content |
|---|---|---|
| `SITE/` | root:www-data, 755 | |
| `SITE/public_html/` | root:www-data, 644 and 755 | the web root, from `public_html/` |
| `SITE/app/` | root:www-data, 644 | from `app/`; read by the pool and by `lgssh`, written only by root |
| `SITE/vendor/` | root, 644 | from `vendor/` |
| `SITE/ssh/` | lgssh, 700 | `config`, the private key (600), `known_hosts` |
| `SITE/run/` | lgssh, 700 | SSH control sockets, locks, per-router limits |
| `SITE/var/` | site user, 700 | cache, per-visitor limits, saved results (`snapshots.sqlite`) |
| `SITE/data/` | site user | `lg.sqlite`, written by the timer |
| `SITE/log/` | site user:www-data, 750 | the query log and the PHP error log |
| `SITE/tmp/` | site user | temporary files of the pool |

The web process must not be able to rewrite `public_html/` or `app/`, and must not be able to read `ssh/`
or `run/`. That separation is the point of the design: check it after installing.

## 2. Routers

1. As `lgssh`, create a key without a passphrase in `SITE/ssh/` (`ssh-keygen -t ed25519`).
2. Create the restricted user on each router. The steps below are for Junos, the system of the included
   driver; for another system write the equivalent together with its driver (see `docs/drivers.md`).
   In `deploy/junos-lg.set`, replace `@PUBKEY@` with the public key and apply the lines on each router.
   Use `configure exclusive`, `show | compare`, `commit check` and `commit confirmed`, test, then `commit`.
   The comments in that file explain what the login class can and cannot forbid.
3. Install `deploy/ssh_config` as `SITE/ssh/config` and set the routers' addresses and SSH port. The names
   after `Host` must be the `host` values of `routers` in `app/config.php`.
4. Fill `SITE/ssh/known_hosts` with the routers' host keys and compare the fingerprints with the routers
   themselves. The SSH configuration accepts only keys listed there and never adds one by itself.
5. Test as `lgssh`: `ssh -F SITE/ssh/config <router alias> "show bgp summary"`.

The looking glass keeps one persistent SSH connection per router and sends one query at a time, because
routers usually limit the number and the rate of SSH connections for everybody.

## 3. Application

1. Copy `app/`, `public_html/` and `vendor/` into `SITE/`.
2. Edit `app/config.php`:
   - `routers`: the key is the value of the `r` parameter; `host` is the alias in the SSH configuration;
     `driver`, when present, names the router's driver in `app/drivers/` (default `junos`);
     `source4` is the public IPv4 source of ping and traceroute; `lon` and `lat` place the router on the map;
   - `client_limits`, `router_limits`, `heavy_limits`, `cache_ttl` and the timeouts;
   - `rpki_api`: the Routinator instance;
   - `public_url`, `contact`, `author`;
   - `project_url`: the repository linked at the bottom of the page (`''` removes the three items Release,
     Source and Contribute). If you run a modified copy, point it to your own repository, and change the
     address in the tests too (`$proj` in `tests/run.php`, `XSS_URL_OK` in `tests/xss.php`). The release and
     the commit in use are not in the code: they are read from `SITE/build.json` (`build_file`), see
     “Updating”;
   - `cite_doi`: the DOI of the project, for the item “Cite” of the same line (`''` = no item);
   - `feeds`, `feeds_disabled`, `feed_sources`, `blackhole_community`, `summary_ibgp_peers`,
     `summary_show_asn` and `summary_labels` describe AS59715 and its blackhole service: empty or replace
     them.
3. Rewrite the sections “Accessibility” and “Privacy” of the guide (`lg_render_about()` in
   `app/commands.php`), which the items of the same name at the bottom of the page lead to: they describe the
   AS59715 installation, what it logs and for how long, what has been checked and how.
4. Replace `public_html/logo-sbtap.png` and `public_html/favicon.ico` with your own: they are the SBTAP
   logo, which the licence does not cover. `deploy/mkico.py` builds a `favicon.ico` from PNG files of 16,
   32 and 48 pixels.

`public_html/world-v1.svg` is the background of the path map. Saved results embed its coordinates and its
name: do not change the file. A different background needs a new name; `deploy/world_svg.py` generates it
from Natural Earth data.

## 4. Runner and sudo rule

- `deploy/lg-runner` goes to `/usr/local/sbin/lg-runner`, root:root, 755.
- `deploy/sudoers-lg_as59715_net` goes to `/etc/sudoers.d/`, root, 440. Check it with `visudo -cf`.

The rule lets the site user run the runner as `lgssh`, and nothing else. The runner validates router,
command and address again and builds the router command itself.

## 5. PHP-FPM pool

`deploy/pool-lg.as59715.net.conf` goes to the pool folder of PHP-FPM. The socket belongs to `www-data` with
mode 0600, so that only nginx can connect, and `open_basedir` is the site folder.

A reload of PHP-FPM does not change owner and mode of a socket that is already open: after changing
`listen.owner` or `listen.mode`, restart it. Test the configuration (`php-fpm8.5 -t`) before any reload.

## 6. nginx

### Web server: `deploy/nginx-lg.as59715.net.conf`

- **Includes that are not in this repository.** `proxy_params` and `general_params` are server-wide files
  of the production host; `fastcgi_params` is the stock nginx file. `general_params` sets `expires 24h`,
  which is why the virtual host says `expires off` where the page is produced: results must not stay in the
  browser cache. Replace or remove the two includes.
- **Visitor address.** `set_real_ip_from` lists the addresses of the reverse proxy: `X-Real-IP` is trusted
  only from there, so that a client that reaches the web server directly cannot choose the address used
  for limits and logs. Without a reverse proxy, remove the three `real_ip` lines.
- **Security headers.** The page is produced by the PHP location, through an internal redirect from `/`,
  and `add_header` in `location /` does not apply to it: the headers are repeated in both places. After
  any change, check that `curl -sI https://<host>/` shows `content-security-policy` and
  `cache-control: no-store`. A missing path is not a valid test: its 404 carries the headers of
  `location /` even when the page does not.
- **Certificates.** Set `ssl_certificate` and `ssl_certificate_key`.

### Reverse proxy: `deploy/nginx-proxy-lg.as59715.net.conf`

Optional. It limits the page, the only address that reaches PHP, to 2 requests per second per address with
a burst of 20, and leaves static files free. It includes server-wide files that are not in this repository
(`log_dest.conf`, `ssl_params`, `ssl_hsts_params`, `proxy_params`, `generic_params`) and uses an upstream,
`lg.as59715.net_web_cluster`, that must be defined to point to the web server.

The page must never be kept in a proxy cache: its last line shows the address of the visitor, and a cached
copy would show it to somebody else. The file says `proxy_no_cache 1`; keep it, and keep the
`cache-control: no-store` of the page.

Run `nginx -t` before every reload.

## 7. Refresh timer

`deploy/lg-refresh.service` and `deploy/lg-refresh.timer` go to `/etc/systemd/system/`. Enable the timer.
It runs `app/refresh.php` every 15 minutes as the site user and writes only in `SITE/data/`: ASPA objects
at every run, the RIPE NCC `asn.txt` once a day, the community dictionary when it changes.

Load the data once by hand, as the site user: `php8.5 SITE/app/refresh.php --force`. The log is in the
journal of the `lg-refresh` unit.

## 8. Query log

The application writes one JSON line per query in `SITE/log/access_queries.log`, and the page tells visitors
that the log is kept for 12 months. Rotation is not part of the application. A logrotate rule such as this
one keeps that promise:

```
/mnt/www/sites/lg.as59715.net/log/access_queries.log {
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
writable by the site user. If the retention changes, change the sentence in the footer (`app/lg.php`) too.

## 9. Checks

- Run the tests (`php tests/run.php`, `php tests/xss.php`, `php tests/driver.php`); they need neither routers nor network.
- Open the page in a browser and run one query per command and per router.
- From the command line use a browser User-Agent: the looking glass answers 403 to queries from `curl`
  and other declared tools.
- As the site user, try to read `SITE/ssh/` and to run a command other than the runner through sudo: both
  must fail.

## Updating

- **Code:** copy `app/*.php` as root. When `public_html/lg.css` or `public_html/lg.js` change, raise the
  `?v=` number in `app/lg.php`, because browsers and proxies keep the old file.
- **Release and commit shown in the page:** the last line of the page starts with “Release · Source · Contribute”.
  Release and commit come from `SITE/build.json`, written by hand after each update, readable by the site
  user:

  ```json
  {"release": "1.2.0", "commit": "<the 40 hexadecimal digits of the commit>", "date": "2026-12-03T10:30:00+01:00"}
  ```

  `release` is the version without the `v`, `date` the date of the commit; the page shows it in the
  Europe/Rome time zone. Every value is optional and is checked: one that is missing or not valid hides
  its item, and without the file “Contribute” is the only one of the three. Update the file with the code, or the
  page will name an old commit.
- **Saved results:** `SITE/var/snapshots.sqlite` uses write-ahead logging. Open it only as the site user:
  side files created by another user would block the application.
- **Routers:** after a change to the BGP configuration that alters the answers (add-path, multipath, path
  protection), capture new fixtures and run the tests again.
