# Contributing

## Setup

```bash
make install           # composer install
make test-unit         # pure-PHP tests, no server needed
make test-integration  # starts the fixtures if they aren't running, runs the suite against them
make test              # both of the above
make phpstan           # static analysis at level 6
make lint              # parses every file under PHP 8.1, the floor: catches what PHPStan lets through
make check             # lint, phpstan, arch, test, cross-check, phpt and parity: what CI runs
make fixtures-down     # stops both fixtures
make install-lowest    # re-resolve to the oldest versions composer.json allows
```

Docker or Podman is required from `test-integration` onwards; `docker-compose.yml` describes the same setup for compose tooling, and is where the versions of the two server images are set.

The fixtures stay up after a run, so the next one skips starting them; one is replaced only when its image, its options, its ports, `tests/fixtures/dovecot.conf` or the certificate changed, and `make fixtures-down` stops them. `FILTER` narrows any phpunit target, parity included: `make test-integration FILTER=ImapSavebodyTest`.

`make check` runs its suites in parallel. Each logs in as a user of its own — `testuser` on the host, `parity` in the parity container, `crosscheck` for the run against Dovecot, a fresh `phpt…` user on every run of the extension's suite, whose setup refuses to run over a leftover mailbox — so none sees another's folders; a new suite run alongside them needs a user of its own too.

No `composer.lock` is committed, since it never reaches the projects that depend on this library. `make install` resolves the newest releases `composer.json` allows into a local, gitignored lock (`composer update` refreshes it), and `make install-lowest` rewrites that lock to the oldest ones, which the test targets then pick up.

## The two fixtures

Almost every test runs against **Greenmail** (IMAP on 127.0.0.1:13143, POP3 on 13110, plus imaps and pop3s). A second **Dovecot** fixture (IMAP on 13144, POP3 on 13111) exists for the two commands Greenmail answers `BAD Invalid command` to — THREAD and ACL — and doubles as the second server for `make cross-check`. Those are the ports of a checkout named `ext-imap-polyfill`; any other (a git worktree, say) gets its own containers and moves every port up by a multiple of 100 drawn from its directory name, so two checkouts can run their suites at once. `make test PORT_OFFSET=...` picks another offset when two names draw the same one. Its config lives in `tests/fixtures/dovecot.conf`; note the image is rootless, so inside the container it listens on 31143, not 143.

Bring one up on its own with `make greenmail-up` / `make dovecot-up` (and the matching `-down`). Tests needing Dovecot **skip themselves when it isn't running**, so check the skip count before reading a run as green.

Dovecot is also the fixture that **advertises STARTTLS**, so the upgrade both implementations perform on their own has somewhere to be checked; Greenmail announces nothing on its cleartext port. `make dovecot-up` generates the self-signed certificate it presents (`tests/fixtures/dovecot-ssl/`, gitignored), which is why every spec in `DovecotTestCase` carries `/novalidate-cert` — and why one test opens without it, to prove the certificate is being validated at all.

Those specs also carry **`/tls-sslv23`**, which is not decoration. c-client builds its STARTTLS context with `TLSv1_client_method()` — TLS 1.0 and nothing else (`ssl_unix.c`) — and no current server completes that handshake; `/tls-sslv23` is the switch that makes it negotiate a version instead. Without it every Dovecot test would pass locally and fail under `make parity`, for a reason having nothing to do with what it tests. The fixture meets it halfway with `ssl_min_protocol = TLSv1` and `@SECLEVEL=0`: on a loopback container, that is the price of being able to compare the two implementations at all.

## Pointing the suite elsewhere

Every host, port, credential and connection flag is settable: copy `.env.example` to `.env`, which the test bootstrap loads, or export the same names (an exported variable wins over the file).

That is enough to run the Greenmail suite against a real mailbox somewhere, which is worth doing occasionally — it is how the `imap_timeout()` bug surfaced. Build specs with `mailboxSpec()`/`pop3MailboxSpec()` and seed with `seedClient()` so a new test comes along for free; writing `{host:port/imap/novalidate-cert}` by hand instead means cleartext to a TLS port, which does not fail, it waits.

## Verifying against the real extension

```bash
make parity
```

Runs the exact same integration suite a second time, in a PHP 8.3 container with the genuine `ext-imap` installed from source, against the same two fixtures. This is what makes the tests worth anything: it checks that the shapes and behaviour match the extension being replaced, rather than being internally consistent with themselves. The first run builds `Dockerfile.parity`, which takes a few minutes.

**A new test is expected to pass here.** If it can't — because it asserts something only this polyfill exposes — it belongs in `tests/Unit` with an `extension_loaded('imap')` skip.

## Running the extension's own tests

```bash
make phpt
```

The imap extension's `.phpt` suite, vendored in `tests/phpt` from
php/pecl-mail-imap 1.0.3, run against the polyfill on the Dovecot fixture. It is
the one suite here nobody on this project wrote, which is exactly what makes it
worth keeping: a failure is a divergence from the extension as the people who
wrote it characterised it, not from what we thought it did.

Three of the 89 carry an `--XFAIL--`, where what the test asserts is the thing
this package cannot do. Six others were edited instead, where the differing
bytes were not what the test was asserting — an `--XFAIL--` there would have
switched the whole test off, regressions included. `tests/phpt/README.md` draws
that line and lists every modification. An `--XFAIL--` that starts *passing*
fails the target: run-tests only warns, and a reason gone stale is worth
catching.

## Running the suites of libraries written for ext-imap

```bash
make thirdparty
make thirdparty LIBRARIES=webklex
```

Runs the test suites of ddeboer/imap, Webklex/php-imap and barbushin/php-imap against this checkout, on a PHP without ext-imap. CI runs it once a week, and by hand before a release: `gh workflow run weekly.yml`. Each library is pinned to a commit in `tests/thirdparty/run.sh`.

A failing test is a finding, unless `tests/thirdparty/<library>.excluded` names it with a reason: it fails with ext-imap too, or for a divergence listed in the README. A name there that stops failing turns the run red as well. A bug found this way becomes a small test in the suites that run on every push.

## Comparing sample mail on three servers

```bash
make samples
make samples SERVERS=courier
```

Loads the sample mail of six other mail libraries into Dovecot, Cyrus and Courier, reads it with this package and with ext-imap over IMAP and POP3, and compares the answers. CI runs it once a week, and by hand before a release: `gh workflow run weekly.yml`. The libraries are pinned to a commit in `tests/samples/fetch.sh`.

The questions are those of `make realmail` (`tests/realmail/crawl.php`). `tests/fuzz/compare.php` sets aside the known differences, and `tests/samples/seed.php` leaves out the mail that a server answers differently each time; anything else is a finding. A bug found this way becomes a small test in the suites that run on every push. The answers stay in `tests/samples/run/`.

## Auditing against a second server

```bash
make cross-check
```

Points the Greenmail-targeted suite at Dovecot instead: a failure means a test, or the polyfill itself, has grown attached to one server's behaviour. That is how the POP3 uid bug surfaced — `imap_uid()` returned the server's UIDL string cast to an integer, which happens to be the message number on Greenmail and is nonsense anywhere else.

A test is expected to pass against either fixture. The ones that genuinely cannot carry `#[Group('greenmail-only')]` **and a docblock saying why** — the trailing newline of `BODY[TEXT]`, `\Recent` timing, Dovecot's read-only quota, its preexisting folders. Leaving a new test untagged is the default on purpose: one that quietly depends on a single server should break this audit.

## Writing the code

When implementing or changing an `imap_*` function, don't work from the PHP manual alone. Check `PHP_FUNCTION(...)` in `php_imap.c` for validation, exact `ValueError` messages and return-value quirks, and the c-client sources for wire behaviour. Constant values come from c-client's `mail.h`.

Fidelity to the real extension — down to error-path return values and stdClass property names, casing and *order* — is the whole point of the project. Where behaviour deliberately differs, say so in a comment at that spot and add a row to the README's divergences table.

`CLAUDE.md` documents the architecture and the reasoning behind the testing rules in more depth.
