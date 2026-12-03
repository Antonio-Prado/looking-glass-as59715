<p align="center"><img src="docs/logo/logo.svg" width="96" height="96" alt="The logo of the project: a magnifying glass with a command prompt in its lens"></p>

# The ultimate looking glass

A looking glass for network operators: BGP with RPKI and ASPA validation, path map, ping, traceroute and
MTR, with a permanent link for every answer.

It runs at **https://lg.as59715.net/**, the public looking glass of AS59715 (SBTAP, San Benedetto del
Tronto and Ascoli Piceno, Italy). This repository holds the code that runs there, published so that anyone
can read how the answers are produced, reuse what is useful and adapt it to their own routers.

The commands sent to a router and the reading of its answers are in one file, a driver. The Junos driver
is included and is the one used in production; for another system you write your own, following
`docs/drivers.md`.

What belongs to the network is not in the code: AS number, operator, logo, routers and the sentences
about them are in `app/config.php`, the privacy and accessibility notes in `app/about.php`, and the files
in `deploy/` carry placeholders for host name, user and folder. Using it for another network means editing
those, not the code: see "Installing it for your own network" below.

The page is in English. Code comments and the notes in `deploy/` are in Italian.

![The looking glass: choice of router and command, and the argument field](docs/screenshots/home.png)

## What it does

Eight commands, each sent to one of the two border routers:

| Command | What the router runs |
|---|---|
| bgp summary | `show bgp summary`: eBGP sessions with public AS numbers, the iBGP session between the two routers, AS112, Team Cymru |
| bgp detail route | `show route <address or prefix> detail`, every path with its attributes |
| bgp route as-path-regex | `show route aspath-regex "<regex>" terse` |
| bgp route as-path-number | the same search for one AS number |
| ping | `ping` to an address or host name |
| udp traceroute | `traceroute`, with AS numbers and without reverse DNS |
| icmp traceroute (mtr) | `traceroute monitor`, with loss and timings for each hop |
| rpki check | ROA validity of a prefix and origin AS, asked to a Routinator instance, without the routers |

Around the answers:

- **AS names, flags, ROA and ASPA.** Each AS number shows its name and country of registration (RIPE NCC
  `asn.txt`), the ROA validity of the route and whether the AS has an ASPA object. A check that fails is
  shown as "not checked", never as "no ROA" or "no ASPA".
- **BGP communities.** Named from the network's own list, the well-known ones and the NLNOG dictionary.
- **Path map.** For the active path of a route, a small map shows the router and the place where the
  upstream says it learned the route, taken only from the upstream's own location community. No address
  geolocation.
- **Saved results.** Every successful answer gets a permanent link (`/?id=...`) kept for 365 days. Opening
  it does not query the routers.
- **Guide.** A collapsed "How to use this looking glass" box explains the commands, the markers and the
  limits, which it reads from the configuration.

The page works without JavaScript; the only script shows the waiting notice and the copy button. A visit
makes no request to third parties. Accessibility is checked with axe-core at every commit, in the light and
dark themes and at 420 pixels of width (see Tests); the few contrasts that axe-core cannot compute, such as
the numbers on the path map, were checked by hand against WCAG 2.2 AA.

## Screenshots

Saved results of the production site, taken on 2 December 2026. Select an image to see it full size.

<table>
<tr>
<td width="50%" valign="top">
<a href="docs/screenshots/bgp-detail.png"><img src="docs/screenshots/bgp-detail.png" alt="bgp detail route for 8.8.8.8: the active path with AS path, flags, ASPA and ROA markers, communities, and the path map from San Benedetto del Tronto to Milano"></a>
<br><b>bgp detail route</b>: every path with its attributes; for the active one, the map of where the upstream says it learned the route.
</td>
<td width="50%" valign="top">
<a href="docs/screenshots/bgp-summary.png"><img src="docs/screenshots/bgp-summary.png" alt="bgp summary: one row per BGP session with neighbor AS, address family, state, time up and received, accepted and active prefixes"></a>
<br><b>bgp summary</b>: the sessions the page is allowed to show, without neighbor addresses.
</td>
</tr>
<tr>
<td width="50%" valign="top">
<a href="docs/screenshots/mtr.png"><img src="docs/screenshots/mtr.png" alt="icmp traceroute (mtr) to one.one.one.one: five hops with AS number, loss and round-trip times, and the permanent link to the result"></a>
<br><b>icmp traceroute (mtr)</b>: loss and timings for each hop, with the AS of the covering route.
</td>
<td width="50%" valign="top">
Every answer ends with its permanent link. A saved result says when and where it was measured, and shows the answer as it was then.
</td>
</tr>
</table>

## How a query reaches a router

```
browser → reverse proxy → nginx → PHP-FPM pool (site user)
        → sudo -n -u lgssh /usr/local/sbin/lg-runner <router> <type> <address>
        → ssh (one persistent connection per router) → router, restricted user "lg"
```

- **Fixed commands.** `app/lg.php` validates the input (public addresses only, canonical form) and the
  router's driver builds one of a fixed set of commands, checking again every value it puts in them. Host
  names are resolved by the page; the runner receives only an address.
- **The web process cannot read the SSH key.** The key belongs to a separate system user, `lgssh`. The site
  user can only ask the runner through one sudo rule, and the runner validates everything again. Code
  running as the site user gets those commands and nothing else.
- **Restricted Junos user.** The login class in `deploy/junos-lg.set` denies configuration, shell, file,
  request, ssh, telnet and every `show` other than `show route` and `show bgp summary`. A Junos class
  cannot limit values and options or the `| save` pipes, which is why the key is kept away from the web
  process. The notes in that file record what the class can and cannot do.
- **One query at a time per router.** The routers limit SSH connections, so the looking glass keeps one
  persistent connection per router and queues the queries.
- **Limits.** 10 uncached queries per minute and 100 per hour per visitor (IPv6 counted per /64), 20 per
  minute per router, 3 per minute and 30 per hour for AS path searches, a 60 second cache.
- **Output is escaped.** Everything that comes from routers, DNS, RIPE, NLNOG, Routinator or the visitor is
  escaped before it reaches the page, and the page is served with a Content-Security-Policy that allows
  only the site's own script and style sheet. `tests/xss.php` puts hostile data in every such field and
  reads the page with an HTML5 parser.
- **Robots and AI.** Queries are for people. Clients that declare themselves as robots, crawlers or scripts
  in their User-Agent can read the page and saved results but get a 403 when they try to run a query. AI
  crawlers, assistants and agents get a 403 on every page. See `public_html/robots.txt`, `LG_ROBOT_RE` and
  `LG_AI_NAMES` in `app/lg.php`. A client that presents itself as a browser passes; the limits above still
  apply to it.
- **Logging.** One JSON line per query: time, visitor address, router, command, argument, outcome. The page
  says so, and the log is kept for 12 months.

## Other network operating systems

The commands sent to a router and the reading of its answers are in a driver, `app/drivers/<name>.php`,
chosen per router in `app/config.php`. A driver returns plain rows (paths, sessions, hops) and the common
code turns them into the page, so the views, the limits, the saved results and the checks are the same for
every system.

- `app/drivers/junos.php` is the included driver, used in production.
- `docs/drivers.md` describes the contract, the rows, the rules a driver must follow and the steps to
  write one.
- `tests/driver.php` checks the contract and runs a second driver, written for an invented system with
  answers in another format, through the same views.

No other driver is included: only Junos has been tested on real routers.

## Layout

| Path | Content |
|---|---|
| `app/` | the application: `lg.php` (requests, limits, runner, page), `commands.php` (commands, validation, rendering, guide), `driver.php` (driver contract and loader) and `drivers/` (one file per network operating system), `enrich.php` and `data.php` (AS names, ROA, ASPA, communities), `map.php`, `snapshots.php` (saved results), `refresh.php` (timer job); `config.php` (the configuration: network, routers, limits) and `about.php` (the operator's privacy and accessibility notes) |
| `public_html/` | web root: `index.php`, style sheet, script, `robots.txt`, flags, map background |
| `deploy/` | the installation guide (`deploy/README.md`) and the files installed outside the site folder, with placeholders that `deploy/fill.sh` fills: nginx virtual hosts (web server and reverse proxy), PHP-FPM pool, sudo rule, runner, systemd timer, SSH client configuration; and the Junos login class |
| `tests/` | `run.php` (parsing, validation, limits, cache, runner, page), `xss.php` (HTML injection), `driver.php` (driver contract), `identity.php` (the code with another network), `install.php` (your `app/config.php`) and `a11y.py` (accessibility); `config.php`, `about.php` and `assets/` are the configuration the tests use |
| `fixtures/` | router answers used by the tests (see `fixtures/README.md`) |
| `vendor/` | third-party data and licences |
| `docs/` | the driver guide (`docs/drivers.md`), the drawing of the logo of the project (`docs/logo/logo.svg`) and the screenshots shown on this page |

## Requirements

- PHP 8.5 (CLI and FPM) with the ctype, curl, intl, mbstring and PDO SQLite extensions. The tests also
  need dom, for `Dom\HTMLDocument`.
- nginx, sudo, an OpenSSH client and systemd on the web server.
- Routers reachable over SSH, running a system that has a driver. The Junos driver is included; for
  another system see `docs/drivers.md`.
- A Routinator instance for ROA validity and ASPA objects (`rpki_api` in `app/config.php`).

## Installing it for your own network

Nothing in the code is edited. `deploy/README.md` is the guide: one list of steps, from your copy of this
repository to a working page, each with the command that checks it. In short:

1. **Your network**, in your copy of the repository: `app/config.php` (AS number, operator, logo, texts and
   your routers), `app/about.php` (your privacy and accessibility notes), your logo in `public_html/`.
   `php tests/install.php` checks the result and lists your routers.
2. **Your server**: `sh deploy/fill.sh <host name> <site user> <site folder> <certificate folder> <output folder>`
   fills the placeholders of the files in `deploy/` (nginx, PHP-FPM pool, sudo rule, runner, timer, SSH
   configuration). Then two system users, one folder for the site, and those files installed.
3. **Your routers**: a restricted user on each, with the public key made on the server
   (`deploy/junos-lg.set` for Junos).

**Routers: as many as you want.** `routers` in `app/config.php` has one entry per router, one or many,
in the order you want them in the page; each can have its own driver, source address and place on the map.
Adding one later is an entry there, a `Host` block in the SSH configuration and the restricted user on
the router.

The site lives in one folder, wherever you put it: the application takes it from its own position.

```
public_html/   web root, written only by root
app/           read by the PHP pool and by lgssh, written only by root
ssh/           owned by lgssh, mode 700: config, private key (600), known_hosts
run/           owned by lgssh, mode 700: SSH control sockets, locks, per-router limits
var/           owned by the site user, mode 700: cache, per-visitor limits, saved results
data/          owned by the site user: lg.sqlite, written by the timer
log/           query log
vendor/        community dictionary and licences
```

The tests other than `tests/install.php` keep passing whatever your configuration is: they do not read
`app/config.php` but `tests/config.php`, the network the fixtures were captured from. `tests/identity.php`
runs the code with an invented network (another AS number, operator, logo and texts, and one, three, eight
and twenty routers) and fails if a name of the fixture network appears in a page.

What this does not cover: a router that is not Junos needs a driver (`docs/drivers.md`); the places of the
path map (`app/map.php`) are those that AS6762 declares with its communities; the examples of the guide
name well-known addresses and one path through AS6762.

## Tests

All five run without routers and without network access:

```
php tests/run.php
php tests/xss.php
php tests/driver.php
php tests/identity.php
php tests/install.php
```

The first four test the code with the configuration in `tests/`; the last one checks `app/config.php`,
`app/about.php` and the logo of the installation.

A sixth check is about accessibility. It opens the pages that `tests/run.php` builds from the fixtures in
headless Chrome, in the light theme, in the dark theme and at 420 pixels of width, and runs axe-core on
each one: any violation fails. What axe-core reports as "needs review" is listed and does not fail. It
needs Python 3, Chrome and `axe.min.js` from axe-core 4.14 (MPL-2.0, not included in this repository):

```
php tests/run.php fixtures /tmp/lg-pages
python3 tests/a11y.py /tmp/lg-pages /path/to/axe.min.js
```

All six run on GitHub at every push and pull request (`.github/workflows/tests.yml`).

## What differs from production

- Addresses of internal systems, router ids and the addresses of BGP sessions that the page does not show
  were replaced with documentation ranges (`198.51.100.0/24`, `203.0.113.0/24`, `2001:db8::/32`) in the
  configuration, the fixtures, the tests and the files in `deploy/`; so was the software release of the
  routers. Addresses that the page shows to any visitor (traceroute hops, next hops of external
  neighbours, the link between the two routers) are real. The fixtures are otherwise real answers from
  the two routers.
- The SSH client configuration in `deploy/ssh_config` carries example addresses and port.
- The files in `deploy/` have generic names and placeholders where the production ones have the name of the
  site, of its user and of its folder; `deploy/fill.sh` puts the values back.
- The tests use a neutral image as logo (`tests/assets/logo-test.png`), not the logo of the operator.
- `deploy/nginx-site.conf` reads the certificate from the certificate folder given to `deploy/fill.sh`; the
  production file names one certificate file of the server.
- The operations notes of the production installation are not included.

## Licence

Copyright © 2026 Antonio Prado.

Licensed under the European Union Public Licence, version 1.2 (EUPL-1.2): see `LICENSE`.

Third-party material keeps its own licence: see `THIRD-PARTY-NOTICES.md`.

The SBTAP logo (`public_html/logo-sbtap.png`, shown in the footer) is not covered by the licence: it
identifies AS59715 and must be replaced or removed in any other installation (`operator_logo` in
`app/config.php`).

The logo of the project (`public_html/logo-lg.png`, `public_html/favicon.ico` and the drawing in
`docs/logo/logo.svg`) is covered by the licence like the code: an installation may keep it in the header.

The logos of the credits in the footer (`public_html/credit-*.png`, named in `credits` in `app/config.php`)
are not covered by the licence: RIPE NCC member, Routinator, Fort, OpenBGPD, BIRD and Team Cymru are marks
of their owners, and ASPA Explorer is the logo of another project of the same author. They are the credits
of AS59715 and say things about that network (a membership, the software it runs, who gives it BGP
sessions): any other installation must replace them with its own or delete the key. See
`THIRD-PARTY-NOTICES.md`.

## Contributing and contact

Reports and proposals are welcome: see `CONTRIBUTING.md` and `CODE_OF_CONDUCT.md`. For security problems
see `SECURITY.md`.

Contact: noc@as59715.net
