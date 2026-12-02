# Security

## Reporting a problem

If you find a security problem in this code or in the looking glass at https://lg.as59715.net/, please
write to **noc@as59715.net** and do not open a public issue.

Say what you found and how to reproduce it. A saved result link (`/?id=...`) or the exact query is often
enough.

## Testing the live site

The live looking glass runs commands on production routers. Please test with the queries a visitor would
run, within the limits the page states, and do not try to exhaust them or to load the routers. The code and
the tests in this repository run without routers: use them for anything heavier.

## What the design relies on

`README.md` describes the security model: fixed commands, input validated twice, an SSH key that the web
process cannot read, a restricted login class on the routers, limits, escaped output and a
Content-Security-Policy. Reports that show one of these not holding are the most useful.
