<p align="center">
  <a href="https://lg.as59715.net/"><img src="docs/logo/logo.svg" width="112" height="112" alt="The logo of the project: a magnifying glass with a command prompt in its lens"></a>
</p>

<h1 align="center">The ultimate looking glass</h1>

<p align="center">
  <b>Ask a border router what it sees, and get an answer you can read and share.</b><br>
  BGP with RPKI and ASPA validation, a map of the path, ping, traceroute and MTR,<br>
  with a permanent link for every answer.
</p>

<p align="center">
  <a href="https://github.com/Antonio-Prado/ultimate-looking-glass/releases/latest"><img src="https://img.shields.io/github/v/release/Antonio-Prado/ultimate-looking-glass?label=release&color=1f5fbf" alt="Latest release"></a>
  <a href="https://github.com/Antonio-Prado/ultimate-looking-glass/actions/workflows/tests.yml"><img src="https://github.com/Antonio-Prado/ultimate-looking-glass/actions/workflows/tests.yml/badge.svg" alt="Tests"></a>
  <a href="https://github.com/Antonio-Prado/ultimate-looking-glass/pkgs/container/ultimate-looking-glass"><img src="https://img.shields.io/badge/container-ghcr.io-1f5fbf" alt="Container image on the GitHub Container Registry"></a>
  <a href="https://hub.docker.com/r/antoniopradoit/ultimate-looking-glass"><img src="https://img.shields.io/badge/Docker%20Hub-antoniopradoit-1f5fbf" alt="Container image on Docker Hub"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/licence-EUPL--1.2-1f5fbf" alt="Licence: EUPL-1.2"></a>
  <img src="https://img.shields.io/badge/PHP-8.5-777bb4" alt="PHP 8.5">
  <img src="https://img.shields.io/badge/accessibility-axe--core%20at%20every%20commit-1d7a43" alt="Accessibility: checked with axe-core at every commit">
</p>

<p align="center">
  <a href="https://lg.as59715.net/"><b>Try it live</b></a> &nbsp;·&nbsp;
  <a href="#screenshots">Screenshots</a> &nbsp;·&nbsp;
  <a href="#installing-it-for-your-own-network">Install it for your network</a> &nbsp;·&nbsp;
  <a href="#run-it-in-a-container">Run it in a container</a> &nbsp;·&nbsp;
  <a href="docs/drivers.md">Write a driver</a> &nbsp;·&nbsp;
  <a href="#contributing-and-contact">Say hello</a>
</p>

<p align="center">
  <a href="https://lg.as59715.net/"><img src="docs/screenshots/home.png" width="820" alt="The home page: the logo and the title, the form with router, command and argument, and the footer with the logo of the operator, the sources of the data, the release in use and the row of credits"></a>
</p>

## Hello

This is the code behind **[lg.as59715.net](https://lg.as59715.net/)**, the public looking glass of AS59715
(SBTAP, San Benedetto del Tronto and Ascoli Piceno, Italy). It is published so that anyone can read how the
answers are produced, reuse what is useful, and run it for their own network.

Go and try it: pick a router, pick a command, press Run. Nothing to install, nothing to sign up for.

## Why you might like it

- 🔎 **Eight commands, two clicks.** BGP summary, routes, AS path searches, ping, traceroute, MTR and an RPKI
  check, each sent to the border router you choose.
- ✅ **Validation you can read.** Every AS number comes with its name, its flag, the ROA validity of the
  route and whether the AS has an ASPA object. A check that fails says "not checked", never a wrong "no".
- 🗺️ **A map of the path.** Where the upstream itself says it learned the route. No address geolocation.
- 🔗 **A link for every answer.** Each result gets a permanent address, kept for 365 days: paste it in a
  ticket or in a chat, and the other person sees what you saw.
- 🔒 **Made to face the Internet.** Fixed commands, a web process that cannot read the SSH key, limits per
  visitor and per router, every output escaped.
- ♿ **Light and accessible.** It works without JavaScript, makes no request to third parties and is checked
  with axe-core at every commit, in light, dark and narrow.
- 📦 **In a container, if you prefer.** One image with nginx, PHP and the runner, ready to download: give it
  your configuration, put your reverse proxy in front, and it runs. No RPKI validator of your own? It can ask a public one.
- 🧩 **Yours in a few files.** Your AS number, your routers, your logo and your credits are configuration,
  not code. The Junos driver is included; for another system you write one, with a guide and a test that
  checks it.

## Screenshots

Three saved results of the production site, measured on 2 December 2026. Select an image to see it full size; the
home page is at the top of this page.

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

## What it does

Eight commands, each sent to one of the border routers (two, at AS59715):

| Command | What the router runs |
|---|---|
| bgp summary | `show bgp summary`: eBGP sessions with public AS numbers, the iBGP session between the two routers, AS112, Team Cymru |
| bgp detail route | `show route <address or prefix> detail`, every path with its attributes |
| bgp route as-path-regex | `show route aspath-regex "<regex>" terse` |
| bgp route as-path-number | the same search for one AS number |
| ping | `ping` to an address or host name |
| udp traceroute | `traceroute`, with AS numbers and without reverse DNS |
| icmp traceroute (mtr) | `traceroute monitor`, with loss and timings for each hop |
| rpki check | ROA validity of a prefix and origin AS, asked to the RPKI validator, without the routers |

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

## Run it in a container

The quickest way to see it running. Each release is published as a container image, for amd64 and arm64,
among the [packages of this repository](https://github.com/Antonio-Prado/ultimate-looking-glass/pkgs/container/ultimate-looking-glass) and, the same image, on
[Docker Hub](https://hub.docker.com/r/antoniopradoit/ultimate-looking-glass):

```
ghcr.io/antonio-prado/ultimate-looking-glass
antoniopradoit/ultimate-looking-glass
```

With Docker and Compose, two commands start it:

```
curl -fsSLO https://raw.githubusercontent.com/Antonio-Prado/ultimate-looking-glass/main/deploy/docker/compose.yaml
docker compose up -d
```

Open http://127.0.0.1:8080/ and you see the looking glass of an invented network, AS64500. Then make it
yours: your configuration, the restricted user on your routers, your reverse proxy in front.
**[`deploy/docker/README.md`](deploy/docker/README.md) is the guide.**

The tags are the version (such as `1.6.0`), the minor version (`1.6`) and `latest`. To get the image alone:
`docker pull antoniopradoit/ultimate-looking-glass`. It is built from the `Dockerfile` of this
repository, and published only after `tests/container/run.sh` has passed on it.

## Installing it for your own network

You are welcome to run it for your own network, and you edit nothing in the code. There are two ways: in
a container, as above, or on a server of yours, described here. The configuration is the same in both.

For a server, **[`deploy/README.md`](deploy/README.md) is the guide**: one list of steps, from your copy of this repository to a working page, each with the command
that checks it. In short:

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

Three things do not follow your configuration:

- **Routers that are not Junos.** They need a driver, which is code to write: `docs/drivers.md` says how.
- **The path map.** The descriptions of communities work for any network: they come from your own list, from
  the well-known ones and from the NLNOG dictionary. The map needs one thing more, the coordinates of each
  place, and no dictionary has them. They are in a table in `app/map.php`, which today lists only the
  location communities of AS6762, the upstream of AS59715 that says where it learned a route. With other
  upstreams no map is drawn, until you add their location communities and the coordinates to that table.
- **The examples in the guide of the page.** They are fixed text in the code: addresses and names of Google
  (`8.8.8.8`, `dns.google`, AS15169) and one AS path through AS6762. The addresses work from any network;
  the path finds something only where AS6762 is an upstream.

### What you need

- PHP 8.5 (CLI and FPM) with the ctype, curl, intl, mbstring and PDO SQLite extensions. The tests also
  need dom, for `Dom\HTMLDocument`.
- nginx, sudo, an OpenSSH client and systemd on the web server.
- Routers reachable over SSH, running a system that has a driver. The Junos driver is included; for
  another system see `docs/drivers.md`.
- An RPKI validator for ROA validity and ASPA objects: your own Routinator (`rpki_api` in `app/config.php`)
  or, if you have none, the public one of Cloudflare (`rpki_public`). The public one needs nothing installed,
  is slower, has no published guarantee, and receives from your server the prefix and the origin AS of each
  validity asked. With neither, the page shows ROA and ASPA as "not checked".

## Credits

The footer of the page can end with a row of credits (`credits` in `app/config.php`): logos with a label,
each a link to the site of who is named. These are the credits of the AS59715 installation, which the
repository carries as an example:

<table>
<tr><td>Member of</td><td><a href="https://www.ripe.net/"><img src="docs/credits/ripe-ncc-member.png" width="132" height="36" alt="RIPE NCC member"></a></td></tr>
<tr><td>RPKI validation by</td><td><a href="https://nlnetlabs.nl/projects/routinator/"><img src="public_html/credit-routinator.png" width="28" height="28" alt="" align="middle"> <b>Routinator</b></a> &nbsp;and&nbsp; <a href="https://nicmx.github.io/FORT-validator/"><img src="docs/credits/fort.png" width="78" height="36" alt="Fort"></a></td></tr>
<tr><td>Blackholing by</td><td><a href="https://www.openbgpd.org/"><img src="docs/credits/openbgpd.png" width="96" height="36" alt="OpenBGPD"></a> &nbsp;and&nbsp; <a href="https://bird.nic.cz/"><img src="docs/credits/bird.png" width="76" height="36" alt="BIRD"></a></td></tr>
<tr><td>Bogon and UTRS sessions by</td><td><a href="https://www.team-cymru.com/"><img src="docs/credits/team-cymru.png" width="129" height="36" alt="Team Cymru"></a></td></tr>
<tr><td>See also</td><td><a href="https://aspa.ping6.it/"><img src="public_html/credit-aspa-explorer.png" width="28" height="28" alt="" align="middle"> <b>ASPA Explorer</b></a></td></tr>
</table>

They are marks of their owners and statements about that network: another installation writes its own
credits or removes the key (see [Licence](#licence)).

## Under the hood

For those who want to know how it is made before trusting it with their routers.

### How a query reaches a router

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
- **Output is escaped.** Everything that comes from routers, DNS, RIPE, NLNOG, the RPKI validator or the visitor is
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

### Other network operating systems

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

### Layout

| Path | Content |
|---|---|
| `app/` | the application: `lg.php` (requests, limits, runner, page), `commands.php` (commands, validation, rendering, guide), `driver.php` (driver contract and loader) and `drivers/` (one file per network operating system), `enrich.php` and `data.php` (AS names, ROA, ASPA, communities), `map.php`, `snapshots.php` (saved results), `refresh.php` (timer job); `config.php` (the configuration: network, routers, limits) and `about.php` (the operator's privacy and accessibility notes) |
| `public_html/` | web root: `index.php`, style sheet, script, `robots.txt`, flags, map background |
| `deploy/` | the installation guide (`deploy/README.md`) and the files installed outside the site folder, with placeholders that `deploy/fill.sh` fills: nginx virtual hosts (web server and reverse proxy), PHP-FPM pool, sudo rule, runner, systemd timer, SSH client configuration; the Junos login class; and `deploy/docker/`, the container image with its own guide (`deploy/docker/README.md`) |
| `tests/` | `run.php` (parsing, validation, limits, cache, runner, page), `xss.php` (HTML injection), `driver.php` (driver contract), `identity.php` (the code with another network), `install.php` (your `app/config.php`), `a11y.py` (accessibility) and `container/run.sh` (the container image, with a fake router); `config.php`, `about.php` and `assets/` are the configuration the tests use |
| `fixtures/` | router answers used by the tests (see `fixtures/README.md`) |
| `vendor/` | third-party data and licences |
| `docs/` | the driver guide (`docs/drivers.md`), the drawing of the logo of the project (`docs/logo/logo.svg`) and the screenshots shown on this page |

The page is in English. Code comments and the notes in `deploy/` are in Italian.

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

A seventh is about the container image. It builds the image, starts it next to a fake router that answers
over SSH with two of the captured answers, and follows a query from the page to the router and back; it also
checks that the site user cannot read the SSH key, that host keys are not accepted by themselves and that
saved results survive a new container. It needs Docker; apart from what the build downloads, it asks
nothing outside your machine:

```
bash tests/container/run.sh
```

All seven run on GitHub at every push and pull request (`.github/workflows/tests.yml`); the test of the
container runs on amd64 and on arm64. At each release `.github/workflows/image.yml` builds the image, runs
that test on it and publishes it only if it passes.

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
- The published configuration names no author in the metadata of the page (`author` is empty); production
  names its own.
- `deploy/nginx-site.conf` reads the certificate from the certificate folder given to `deploy/fill.sh`; the
  production file names one certificate file of the server.
- The container image (`Dockerfile`, `deploy/docker/`) is not what production runs: production is the
  installation of `deploy/README.md`. The image starts with the configuration of an invented network and
  carries none of the logos of AS59715.
- Production asks its own validator: the public one (`rpki_public`) is written in the configuration and not
  used there.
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

Reports, questions and proposals are welcome: open an [issue](https://github.com/Antonio-Prado/ultimate-looking-glass/issues), or read
[`CONTRIBUTING.md`](CONTRIBUTING.md) and [`CODE_OF_CONDUCT.md`](CODE_OF_CONDUCT.md) first if you want to send
code. For security problems see [`SECURITY.md`](SECURITY.md).

If you run it for your network, a line to say so would be a pleasure to read: noc@as59715.net
