# Slotledger

Production teams can hold time on an artist’s calendar, confirm a booking and release it when plans change. If two coordinators attempt to reserve the same artist at once, the second receives a conflict and the first reservation stays intact.

[![An overlapping reservation is refused while the original booking stays in place](docs/media/slotledger.gif)](docs/media/slotledger.mp4)

[Watch the 16-second film with sound · 1080p](docs/media/slotledger.mp4)

![French scheduling desk with four fictional artists](docs/planning.png)

[Mobile schedule](docs/mobile.png) · [Booking rules](src/Service/Planner.php) · [Race test](tests/verify.php)

## A working session

1. Open **/schedule?lang=fr** or **/schedule?lang=en**. Each artist has a local time zone.
2. On the freshly seeded calendar, try tomorrow at 09:30–12:00. The existing 09:00–11:00 booking blocks that request. A booking starting exactly at 11:00 is allowed.
3. Choose **Place hold**. The option lasts ten minutes or until the booking starts, whichever comes first. Use the three-dot menu to confirm or cancel.
4. Export the visible week as an iCalendar file. Only confirmed intervals are included. The event summary is always Busy. Project names, artist names and account details stay out of the file.

This work sample uses fictional schedules. It includes a French and English interface, separate viewing and booking permissions, session authentication, CSRF checks, expiring holds and a database record of each transition.

## Install on Drupal

Requires Drupal 11, PHP 8.3 or newer and PostgreSQL 16 or newer. The database administrator needs to enable the btree_gist extension in the target database before module installation. Copy the slotledger.* files and the src, templates and assets directories into modules/custom/slotledger. Enable the module, rebuild Drupal caches and assign authenticated staff the permissions below.

| Permission | Scope |
| --- | --- |
| View artist availability | View occupied intervals and download a redacted calendar |
| Place holds and manage own bookings | Also create, confirm and cancel own reservations |
| Manage all schedules and artists | Add artists and manage bookings across the roster |

Grant the view permission alongside either write permission. Managers can see all project names. Other accounts only see titles for their own bookings. Each site represents a single agency. The calendar is a standalone Drupal route. Interface language defaults to the Drupal request language. The booking form uses JavaScript and the browser’s native time controls.

## Run a private preview

Use a fresh checkout with Docker Compose v2 and OpenSSL.

```sh
./preview/start.sh
docker compose exec -T web php /checks/verify.php
```

The script creates random local credentials in a gitignored .env and a dedicated demo database. Sign in at http://127.0.0.1:8961/user/login with the preview administrator director and the value named SITE_PASS. Visit http://127.0.0.1:8961/schedule. Use an SSH tunnel for a remote installation.

```sh
ssh -N -L 8961:127.0.0.1:8961 dhia
```

The containers bind only to loopback. Use the preview for synthetic data only. Deploy the module through your maintained Drupal installation for real schedules. Configure HTTPS, backups, approved roles, clock synchronisation and retention of historical data. Uninstalling the module removes its tables.

## What prevents double bookings

- The database enforces a GiST exclusion constraint over the artist ID and a half-open UTC interval. Held and confirmed bookings participate. Adjacent intervals are valid.
- Each new request locks its artist row for the transaction. Identical retries use an account-scoped idempotency key and return the original booking. Reusing the key with a changed payload fails.
- A competing confirmation or cancellation locks the booking before checking ownership and state. Expired holds stop appearing immediately and are retired by the next hold or Drupal cron.
- The service rejects nonexistent or repeated local minutes during daylight saving changes. Sessions can cross midnight and last up to 24 elapsed hours.
- A calendar export is a point-in-time download. Changes after export require a fresh download.

## Verification

The integration test starts six independent Drupal processes behind a shared barrier. It expects one successful hold and five rejected overlaps. It also checks adjacency, ownership, cancellation, idempotency, expiry and daylight saving boundaries. Run tests against the isolated preview only.

The optional browser check uses Python Playwright and installed Chrome. Run it on a freshly seeded preview.

```sh
set -a
. ./.env
set +a
python3 tests/browser.py
```

It visits both languages, checks a collision, creates and confirms an adjacent hold, cancels it and verifies mobile page width. Dates in the sample data are relative to installation day.
