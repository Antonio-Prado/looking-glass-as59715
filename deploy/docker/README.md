# The looking glass in a container

One image with everything the looking glass needs on the server side: nginx, PHP-FPM 8.5, the runner and
the refresh job. You give it your configuration and it gives you the page. It is the installation of
[`deploy/README.md`](../README.md) done for you, with the same separation between the web process and the
SSH key.

What stays yours to do: a reverse proxy with a certificate in front of it, and the restricted user on each
router.

## Try it

You need Docker with Compose. The image is published with each release, from 1.6.0, for amd64 and arm64:
[`ghcr.io/antonio-prado/ultimate-looking-glass`](https://github.com/Antonio-Prado/ultimate-looking-glass/pkgs/container/ultimate-looking-glass),
and the same image on Docker Hub as [`antoniopradoit/ultimate-looking-glass`](https://hub.docker.com/r/antoniopradoit/ultimate-looking-glass).
Get [`compose.yaml`](compose.yaml) in a folder of its own
and start it there:

```
curl -fsSLO https://raw.githubusercontent.com/Antonio-Prado/ultimate-looking-glass/main/deploy/docker/compose.yaml
docker compose up -d
```

`:latest` follows the releases; write a version in `compose.yaml`, such as `:1.6.0`, to stay on one.

If you would rather build the image yourself, from a copy of this repository:

```
docker build -t ultimate-looking-glass .
LG_IMAGE=ultimate-looking-glass docker compose -f deploy/docker/compose.yaml up -d
```

The commands of this page are written for the first way, run in the folder of `compose.yaml`; with a copy
of the repository add `-f deploy/docker/compose.yaml`.

Open http://127.0.0.1:8080/. You see the looking glass of an invented network, AS64500, with two routers
that do not exist: the page, the guide and `rpki check` work, the other queries end with an error. Nothing
in the image belongs to a real network.

The log of the container says what it found and what it is waiting for:

```
docker compose logs lg
```

## Make it yours

At the first start the container writes its example files in the folder `config/` next to `compose.yaml`. Edit them, then
restart the container: the configuration is read at every start, and a looking glass with a wrong
configuration does not start but says what is wrong.

| File | What it is |
|---|---|
| `config.php` | your network and your routers: AS number, operator, addresses, `routers`. Every key is explained in [`deploy/README.md`, step A1](../README.md#a1-appconfigphp-your-network-and-your-routers) |
| `about.php` | the "Accessibility" and "Privacy" sections of the guide: the example says what is true for the image as published, change what differs in your installation |
| `ssh_config` | one `Host` block per router, with its management address. The settings common to all routers are added by the container |
| `known_hosts` | the host keys of your routers (see below). You create this file |
| `public/` | your logo, favicon and `robots.txt`: files copied into the web root (png, svg, jpg, webp, ico and `robots.txt` only) |

```
docker compose restart lg
```

The container writes the example files as root, so on a Linux host you edit them as root. If the folder
`config/` does not appear next to `compose.yaml`, your Docker does not share that path with the host, as
some desktop installations do: replace `./config` in `compose.yaml` with a named volume and copy your files
in with `docker compose cp`.

In the commands below, `lg` after `exec` is the name of the service and the second `lg` is the command of
the image.

## Your routers

1. **The key.** The container makes an SSH key at the first start and keeps it in its data volume. The
   public half is in the log, and here:

   ```
   docker compose exec lg lg pubkey
   ```

2. **The restricted user**, on each router, with that key: [`deploy/README.md`, step C1](../README.md#c1-the-restricted-user-on-each-router)
   and `deploy/junos-lg.set` for Junos.

3. **The host keys.** The container never accepts the key of a router by itself. This prints the keys the
   routers present, with their fingerprints, and saves nothing:

   ```
   docker compose exec lg lg keyscan
   ```

   Compare each fingerprint with the one the router itself shows, put the lines that do not start with `#`
   in `config/known_hosts`, and restart.

4. **Check.**

   ```
   docker compose exec lg lg check
   ```

   It tries what part D of `deploy/README.md` asks: the site user cannot read the key, sudo lets it run
   the runner only, the page answers, and each router accepts the login and answers `show bgp summary`.

## The reverse proxy and the address of the visitor

The container speaks plain HTTP on port 8080. Put your reverse proxy in front of it, with your certificate,
and do not publish port 8080 to the Internet: the example publishes it on `127.0.0.1` only.

The looking glass limits and logs queries by the address of the visitor, and shows it at the bottom of the
page. Behind a proxy every request comes from the proxy, so the container must be told whose word to take:

- `LG_TRUSTED_PROXIES`: the address of your proxy as the container sees it, or its network. Several values
  are separated by a space or a comma. Empty, the default, means that no header is believed.
- `LG_REAL_IP_HEADER`: the header your proxy writes the address in. `X-Forwarded-For` by default;
  `X-Real-IP` if that is what your proxy sends.

With the example `compose.yaml`, a proxy on the same host that connects to `127.0.0.1:8080` is seen as
`172.30.64.1`: the network of the example has fixed addresses for this reason. In any other arrangement,
open the page once through the proxy and read the address at the start of the line in the log of the
container. Then check: "Your IP" at the bottom of the page must be your own address,
not the one of the proxy. Until it is, every visitor shares one limit and the query log names the proxy.

The container already limits the page to 2 requests per second per address, with 20 in reserve, as the
reverse proxy of `deploy/nginx-proxy.conf` does. The limits per visitor and per router of `config.php` come
on top of that.

## RPKI: your validator or the public one

ROA validity and ASPA objects come from an RPKI validator.

- **Yours**: put the https address of your Routinator in `rpki_api`. It is the fastest and depends on
  nobody else.
- **The public one of Cloudflare**: with `rpki_api` empty, the example configuration uses `rpki_public`,
  the interface of the portal rpki.cloudflare.com. It needs nothing installed. Know what it is: that
  interface has no published documentation, terms or guarantee, and it may change or stop. Your server, not
  the visitor, sends it the prefix and the origin AS of each validity it asks, and reads its list of ASPA
  objects every 15 minutes. The example `about.php` says so in the Privacy section.
- **None**: with `rpki_api` empty and `'url' => ''` in `rpki_public`, ROA and ASPA are shown as "not
  checked".

Whichever you choose, an answer that does not arrive is shown as "not checked", never as "no ROA".

## Data and logs

The volume `/data` holds what must survive the container:

| Folder | Content |
|---|---|
| `ssh/` | the SSH key and the host keys in use. Only the runner can read it |
| `var/` | saved results (the permanent links, kept 365 days), the cache and the counters of the limits |
| `data/` | AS names, communities and ASPA objects, loaded every 15 minutes |
| `log/` | the query log: one JSON line per query, rotated every day and kept for 365 days |

Keep a copy of `ssh/` and `var/`: without the first you need a new key on every router, without the second
the permanent links people have kept stop working.

The access log of nginx and the errors of PHP go to the log of the container: how long they are kept is a
setting of Docker on your host, and belongs in your Privacy section.

## Updating

Get the new image and start again; with a version written in `compose.yaml`, change it first:

```
docker compose pull
docker compose up -d
```

A new version may add keys to `config.php`: the release notes list them, and the container names the ones
that are missing when it starts. The published image shows its release and its commit at the bottom of the
page. An image you build shows them when it is built with the arguments `LG_RELEASE`, `LG_COMMIT` and
`LG_DATE`; without them the page shows "Contribute" only.

## What is different from the installation on a server

- No TLS in the container, and no HTTP to HTTPS redirect: both belong to your proxy.
- No systemd: the refresh job and the rotation of the query log run in a loop inside the container.
- The four folders with data are links to the volume `/data`.
- The container starts as root, as a server does; nginx and PHP-FPM drop their privileges, the page runs as
  `lg-web`, and the runner runs as `lgssh` through one sudo rule. Options that forbid sudo inside a container,
  such as `no-new-privileges`, stop the queries.
- Routers other than Junos need a driver, here as anywhere: `docs/drivers.md`.

## How it is tested

The image of a release is published only after this test has passed on it, on each architecture.
`tests/container/run.sh` builds the image, starts it next to a fake router that answers over SSH with the
captured answers of `fixtures/`, and checks what this page promises: the example names no real network, the
security headers are those of `deploy/nginx-site.conf`, the site user cannot read the key, host keys are not
accepted by themselves, a query reaches the router and comes back, saved results and the key survive a new
container, the address of the visitor is taken from a header only when the proxy is trusted, and a wrong
configuration stops the container with a message. It needs Docker; once the base images and the packages
of the build are downloaded, it asks nothing outside your machine:

```
bash tests/container/run.sh
```
