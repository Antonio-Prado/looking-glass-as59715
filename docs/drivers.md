# Drivers: using the looking glass with another network operating system

Everything the looking glass knows about a network operating system is in one file, its *driver*. A
driver turns a question ("the routes to this prefix", "ping this address") into the commands of that
system, and turns the answers into plain rows that the rest of the code shows without knowing where they
come from.

One driver is included: `app/drivers/junos.php`, for Junos. It is the one that runs in production and the
only one tested on real routers. This page explains how to write another.

## What the looking glass expects from a router

- **SSH with a key, one command per call.** The runner executes `ssh <host> "<command>"` over one
  persistent connection per router and reads what the command prints. A system that only offers an
  interactive session, or an API instead of a command line, needs changes outside the driver.
- **A read-only user limited to the commands of the driver.** The driver decides what is sent; the router
  must refuse everything else. For Junos this is the login class in `deploy/junos-lg.set`. Write the
  equivalent for your system and keep it with the driver.
- **Commands for the questions you want to offer.** A driver declares which of the seven router questions
  it supports (`types`); the others answer "This command is not available on this router."

## Choosing the driver

In `app/config.php`, per router or for all of them:

```php
'driver'  => 'junos',                 // default for every router; 'junos' when absent
'routers' => [
    'a' => ['host' => 'edge-a', 'place' => '…'],                        // uses the default
    'b' => ['host' => 'edge-b', 'place' => '…', 'driver' => 'myos'],    // uses app/drivers/myos.php
],
```

A driver name is lower case letters, digits and `_`, and is the name of its file. A missing file or a
missing key of the contract stops the looking glass with an error instead of running a query.

The help text of the AS path search and its paragraph in the guide come from the default driver, because
the page shows one form for all routers.

## The contract

`app/drivers/<name>.php` returns an array with these keys. `$t` is the validated argument: `ip`, `len`
(prefix length or null) and `af` (4 or 6) for route, ping, trace and mtr; `re` for aspath; `asn` for asn.
`$router` is the router's entry in `app/config.php`.

| Key | Type | Meaning |
|---|---|---|
| `name` | string | name of the system |
| `types` | string[] | questions supported, among `summary`, `route`, `aspath`, `asn`, `ping`, `trace`, `mtr` |
| `aspath_help` | [string, string] | description and example of the AS path expression (plain text) |
| `aspath_syntax` | string | sentence of the guide about the expression syntax (HTML written in the driver) |
| `table` | fn(int $af): string | name of the routing table, for "No route … in table …" |
| `commands` | fn(string $type, array $t, array $router): string[] | commands to run, in order, as an operator would type them |
| `wire` | fn(string $type, string $cmd): string | the form sent to the router, for example with a machine-readable output format |
| `display` | fn(string $type, array $t, array $router): string | command line shown above the result |
| `refused` | fn(string $out): bool | the router refused the command |
| `parse_route` | fn(string $out): ?array | `route`: prefixes with their paths; null when the answer is not valid |
| `parse_summary` | fn(string $out): ?array | `summary`: one row per BGP session; null when the answer is not valid |
| `parse_paths` | fn(string $out): array | `aspath`, `asn` and the AS lookup of mtr hops: one row per path |
| `mtr_addresses` | fn(string $out): string[] | hop addresses of an mtr report, as printed |
| `mtr_lookup` | fn(array $hops): ?string | one command line that returns the covering route of every hop, read with `parse_paths`; null for none |
| `parse_mtr` | fn(string $report): array | `mtr`: one row per hop; an empty array shows the report as text |
| `trace_enrich` | fn(string $escaped, callable $asn): string | traceroute text, already escaped: replaces AS numbers with `$asn(int)` |

Ping and traceroute are shown as the router prints them.

### Rows

`parse_route` returns a list of prefixes, each with its paths:

```php
[['prefix' => '8.8.8.0/24', 'entries' => [[
    'active'   => true,             // the path in use
    'proto'    => 'BGP',
    'aspath'   => '6762 15169 I',   // see below
    'lp'       => '100',            // local preference, or null
    'med'      => '10',             // or null
    'pref'     => '170',            // route preference of the system, or null
    'discard'  => false,            // the router drops this traffic
    'inactive' => null,             // why the path is not in use, or null
    'rpki'     => 'valid',          // validation state computed by the router, or null
    'age'      => '1w2d 03:04:05',  // or null
    'comms'    => ['6762:30'],      // communities, as text
    'peer_as'  => 6762,             // neighbor AS, or null
    'nexthop'  => '192.0.2.1',      // BGP next hop, or null; shown only for external neighbors with a routable address
    'peer'     => '192.0.2.1',      // address of the neighbor, or null; never shown
    'flags'    => [],               // other markers of the system, as text
]]]]
```

`parse_summary` returns every session; the common code decides which ones the page shows and never shows
the address:

```php
[['as' => 6762, 'addr' => '192.0.2.1', 'af' => 4, 'state' => 'Established', 'up' => '3w1d',
  'received' => '1040000', 'accepted' => '1039000', 'active' => '520000']]
```

`addr` is in canonical form, `state` is `Established` for a session that is up, the three counters are
strings of digits or null.

`parse_paths`:

```php
[['table' => 'inet.0', 'prefix' => '8.8.8.0/24', 'active' => true, 'v' => 'V', 'proto' => 'B', 'aspath' => '6762 15169 I']]
```

`v` is the validation state computed by the router: `V` valid, `I` invalid, `N` unknown, anything else
unverified.

`parse_mtr`:

```php
[['n' => 1, 'host' => '192.0.2.1', 'loss' => 0.0, 'sent' => 10,
  'last' => '1.2', 'avg' => '1.3', 'best' => '1.1', 'worst' => '1.9', 'stdev' => '0.2']]
```

`host` is null when nobody answered at that hop; `loss` is a percentage; times are strings in
milliseconds.

**AS paths** are always the AS numbers separated by spaces, from the neighbor to the origin, followed by
the BGP origin code (`I`, `E` or `?`), as in `6762 15169 I`. An empty path, or `I` alone, is a route of
the network itself.

## Rules for a driver

1. **Check again everything you put in a command.** The common validation guarantees the alphabet of a
   value: a canonical routable address, a number, an expression made of digits, spaces and
   `^ $ . * + ? ( ) [ ] | -`. It does not know how your system reads those characters or how it quotes
   an argument. The Junos driver repeats the checks before building each command; do the same, and throw
   an exception rather than send something you are not sure of. The runner refuses any command that is
   not one line of printable ASCII, whatever the driver returns.
2. **Translate the expression, do not widen it.** If your system writes AS path expressions differently,
   translate the validated expression in the driver. The alphabet accepted from visitors is in the common
   code and applies to all drivers.
3. **Return only what may be published.** Keep interface names, internal addresses and anything not in
   the rows above out of the result. The page does not filter what it does not know.
4. **Do not produce HTML.** The page escapes every field of the rows. The two exceptions are
   `aspath_syntax`, which is your own text, and `trace_enrich`, which receives escaped text and may only
   insert what `$asn()` returns.
5. **Keep to the same limits as the guide.** The guide on the page says what ping, traceroute and mtr
   send (five echo requests, twenty hops, ten rounds). Use the same values, or change the guide.

## Writing one

1. Copy `app/drivers/junos.php` to `app/drivers/<name>.php` and rename its functions.
2. Capture real answers of your routers for each question and put them in `fixtures/`, without internal
   addresses (see `fixtures/README.md`).
3. Rewrite the commands and the parsers, one question at a time; leave out of `types` the questions you
   do not support.
4. Add tests that read your fixtures through the views, as `tests/driver.php` does for a second driver
   written for an invented system, and hostile cases for every value that reaches a command.
5. Write the restricted user for your system and put it in `deploy/`.
6. Set `driver` in `app/config.php` and run all the tests.

## What a driver does not change

The driver is about the router. What is about the network is in the configuration, not in the code: the AS
number (which decides which sessions are internal and which communities are the network's own), the
operator, the logo, the routers, the blackhole community and the list of its feeds are in `app/config.php`,
and the operator's notes in `app/about.php`. They are set for another network whatever its routers are; see
"Installing it for your own network" in the README. The places of the path map are in `app/map.php` and are
those declared by the communities of AS6762.
