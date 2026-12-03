# Contributing

Reports and proposals are welcome. This is the code of one network's looking glass, so changes are judged
first by what they mean for that installation; a change that only makes sense elsewhere may be declined.

A driver for another network operating system is welcome: `docs/drivers.md` says what it must contain.
Only Junos can be tested here on real routers, so a new driver needs fixtures taken from real answers,
tests that read them, and a note of the system and release it was tried on.

## Reporting a problem

- Open an issue and say what you did, what you expected and what you got. A saved result link
  (`https://lg.as59715.net/?id=...`) or the exact query helps more than a description.
- For security problems do not open an issue: see `SECURITY.md`.

## Proposing a change

1. Open an issue first if the change is more than a small fix, so that we can agree on it before you
   write it.
2. Keep the change small and explain why it is needed.
3. Run the test suites; they need PHP 8.5 and neither routers nor network:

   ```
   php tests/run.php
   php tests/xss.php
   php tests/driver.php
   php tests/identity.php
   php tests/install.php
   ```

   A change to the page or to the style sheet must also pass the accessibility check (`tests/a11y.py`,
   described in the README); it runs on GitHub for every pull request. So does the test of the container
   image (`bash tests/container/run.sh`, which needs Docker): run it after a change to `Dockerfile`, to
   `deploy/` or to the way the runner is called.
4. Add or update a test for what you changed. Anything that reaches the page from a router, DNS or another
   outside source needs a case in `tests/xss.php`.
5. Open a pull request against `main`.

## Conventions

- The page is in English. Code comments are in Italian; a comment in English is fine too.
- Every value that reaches the page goes through `h()`. No inline script or style: the
  Content-Security-Policy allows only the site's own files.
- The router receives only commands built by the application from validated input. A change that passes
  visitor text to a router will not be accepted.
- What is specific to a network operating system goes in its driver (`app/drivers/`), not in the common
  code.
- What is specific to a network goes in `app/config.php` or `app/about.php`, not in the code: no AS number,
  operator, router or place name in `app/`. `tests/identity.php` runs the code with another network and
  fails when one is left. A new key in `app/config.php` goes in `tests/config.php` too.
- Do not put real internal addresses, keys or visitor addresses in fixtures, tests or examples. Use the
  documentation ranges (`192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24`, `2001:db8::/32`).

## Licence

By contributing you agree that your contribution is licensed under the EUPL-1.2, like the rest of the
code (see `LICENSE`).

Everyone taking part is expected to follow the `CODE_OF_CONDUCT.md`.
