# Fixtures

Answers of the two routers, which run Junos, captured from production and used by `tests/run.php`:

- `*.json`: `show route ... detail | display json` and `show bgp summary | display json`;
- `aspath*.txt`, `asn*.txt`, `mtr4-lookup.txt`: `show route ... terse`;
- `p*.txt`, `t*.txt`, `mtr*.txt`: ping, traceroute and `traceroute monitor`.

They are real, with these exceptions: addresses of internal systems, router ids, the addresses of BGP
sessions that the page does not show and the software release of the routers were replaced with example
values (`198.51.100.0/24`, `203.0.113.0/24`, `2001:db8::/32`). The tests were changed in the same way, so
they still check that none of those values reaches the page.

After a change to the routers' BGP configuration, capture new answers and run the tests again.

`rpki-public/` holds answers of the public RPKI validator of Cloudflare (the interface of its portal
rpki.cloudflare.com), captured on 3 December 2026 and unchanged: five validity answers, one error that the
service sends with a 200 status, and ten ASPA objects out of its list. `tests/run.php` reads them to check
how the looking glass understands that service, without asking it anything.
