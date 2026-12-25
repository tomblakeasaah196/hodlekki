# Household of David Lekki Centre — Church ERP + Public Website

A single-tenant church management platform for Household of David Lekki Centre.
It combines a public-facing website (welcome, connect wizard, sermons,
testimonies, library) with an internal ERP that runs Household Groups,
Finance, a Learning Management System, and structured new-converts follow-up.

## Modules overview

The internal ERP is organised as one directory per module under
`modules/<name>/index.php`, each backed by an endpoint under
`api/<name>_api.php`. High-level groupings:

**Members & structure**
- `congregation` — master member directory and household records.
- `departments`, `roles` — RBAC matrix, department membership, role assignment.
- `security` — Security Centre (Super Admin + Resident Pastor): suspend or
  revoke accounts, reset passwords, change sign-in emails, kill live sessions,
  clear failed-login lockouts, and read the login/audit trails. See
  [`modules/security/how_to_use.md`](modules/security/how_to_use.md).
- `regions`, `tribes` — geographic and small-group segmentation of members.
- `profile`, `member_portal`, `parent_portal` — self-service views for
  members, parents of junior-church kids, and staff.

**Attendance & events**
- `events` — Sunday services, meetings, and one-off events.
- `checkin_qr`, `checkin_monitor`, `event_qr` — door QR posters (one standing
  QR opens today's service), the live check-in monitor, and event posters.
  `checkin.php` is the public check-in page: at a service (Registration link
  off) newcomers are counted as guests and never registered.
- `event_report` — post-event PDF & Excel reports (dompdf, PhpSpreadsheet).

**Public front door & follow-up**
- `Reach` (`modules/reach`) — evangelism logging and outreach follow-up.
- `Embrace` (`modules/embrace`) — new-converts follow-up: 1st-timer capture,
  visitation preferences, prayer requests, invitation source tracking.
- `Assimilation` (`modules/assimilation`) — bringing people who have drifted
  back home: attendance watchlists, volunteer call lists, returned-home
  detection, and the public volunteer page at `/assimilation.php`.
- `announcements`, `testimonies` — publish live ministry notices and public
  testimony wall.

**Ministries & content**
- `bible` — **The Bible**, open to every signed-in member: KJV built in
  (public domain), NKJV / NIV / AMP through API.Bible; exact-word highlights
  in five colours, private notes and a study journal with tags, search,
  reading plans with streaks, a voice reader (follow-along, sleep timer,
  repeat-to-memorise) and verse images for WhatsApp. Member and setup guide:
  [`modules/bible/how_to_use.md`](modules/bible/how_to_use.md).
- `academy` — HOD Academy: build trainings (days, weeks or self-paced; live classes,
  YouTube/Spotify videos, audio, readings, assignments), assign them, mark work and
  confirm graduates. Learners use `trainings` (My trainings and the catalogue).
  See AGENTS.md "Trainings".
- `library` — public sermon audio / video / ebook catalogue.
- `media` — sermon and radio media management.
- `junior_church` — kids' ministry curriculum and service files.
- `pastoral`, `zoe` — pastoral care and intercessory prayer requests.
- `charis` — celebrations (birthdays, weddings, anniversaries) with AWOL
  tracking and event report PDFs.
- `envision`, `river_of_life`, `idi`, `mobilization` — ministry-specific
  workflows.

**Events & experiences**
- `special_events` — the Special Events Studio: create, brand and run a
  one-off event (Chara, karaoke and games nights) end to end. Standalone
  `se_*` tables, a public portal at `/e/<slug>` (with an optional background
  music playlist, started on the guest's first gesture and muteable from a
  two-icon dock), poster-QR check-in, colour
  teams, live games and a guided hand-off to Reach and Embrace. Design and
  build plan: [`docs/engineering_guide.md`](docs/engineering_guide.md); user
  guide: [`modules/special_events/how_to_use.md`](modules/special_events/how_to_use.md).

**Finance & operations**
- `finance` — offerings, tithes, and ledger.
- `requisition` — internal purchase requests with PDF export.
- `assets` — church asset register.

**Communication**
- `sms_studio` — BulkSMS-backed transactional and campaign SMS.
  Credentials are encrypted at rest in the `sms_settings` table with
  AES-256-GCM; the vault key lives in `.env`, never in source.
  Campaigns are queued and sent by `cron/sms_queue_worker.php` (or from
  the open Studio page if that cron job stops). Every status movement of
  every message (queued → sent → delivered / failed, blocked, unknown) is
  stored in `sms_status_events` with its WAT time and shown in the History
  drawer; delivery reports arrive through `api/sms_webhook.php` (needs
  `SMS_WEBHOOK_SECRET`) or are polled by the worker. A number is
  auto-suppressed after 3 carrier-confirmed failures in a row. Deep links:
  `/modules/sms_studio/index.php?phone=0803…`, `?msg=<id>`,
  `?campaign=<ids>`.
- `contact_extractor` — every phone number on file, deduplicated, in
  copy-ready batches for BulkSMS.

**Installable app (PWA) & push notifications**
- The site installs to a phone's home screen as **HOD Lekki**: Android
  shows a one-tap install banner, iPhone gets a guided Add to Home Screen
  sheet (Safari offers no install API), and both get a branded launch
  screen, an offline page and safe-area layout.
- **Every row written to `system_notifications` also arrives as a push
  notification**, with no change to the ~60 places that write one. A cursor
  in `push_config` is fanned out to `push_queue`, encrypted per device
  (VAPID + RFC 8291, pure PHP on `ext-openssl` — no Composer package), and
  posted in parallel. `includes/db.php` sends them after the response has
  already gone to the browser, so delivery is immediate and no page is
  slower; `cron/push_worker.php` is the every-minute safety net.
- Members control it from the gear icon in the notification bell: alerts
  on/off per device, a test alert, and quiet hours (security alerts always
  come through).
- `alerts` — **Alerts Centre** (Super Admin / Resident Pastor). Delivery
  health, device counts, failures by reason, the two kill switches, and a
  broadcast composer that reaches everyone, a department, a role or a region.
  It always shows how many people a broadcast reaches before it will send.
  Setup and troubleshooting: [`docs/pwa_push.md`](docs/pwa_push.md).

## Tech stack

- **Runtime:** PHP 8.3 (cPanel `ea-php83`).
- **Database:** MySQL / MariaDB, accessed via PDO with native prepared
  statements (`PDO::ATTR_EMULATE_PREPARES = false`).
- **PHP packages** (`composer.json`):
  - `dompdf/dompdf ^3.1` — PDF export for requisitions, event reports,
    AWOL letters.
  - `phpoffice/phpspreadsheet ^5.7` — Excel export for attendance and
    event reports.
- **Front-end:** Tailwind CSS (CDN in most pages, plus a local
  `tailwindcss-linux-x64` binary + `tailwind.config.js` for
  ahead-of-time builds), jQuery 3.7, Toastify.
- **Third-party services:**
  - Geoapify Geocoder Autocomplete — client-side address search.
  - BulkSMS — SMS delivery (server-side).
  - Google Gemini — LLM helpers (server-side).
- **Server:** Apache / LiteSpeed on cPanel with `.htaccess` +
  `.user.ini` overrides (128 MB memory, 300 s max exec, 128 MB uploads).

## Local setup

Requires PHP 8.1+ (8.3 recommended), MySQL 8, and Composer.

1. Clone the repository:
   ```bash
   git clone https://github.com/tomblakeasaah196/hodlekki.git
   cd hodlekki
   ```
2. Install PHP dependencies:
   ```bash
   composer install
   ```
3. Create your local environment file:
   ```bash
   cp .env.example .env
   ```
   Fill in `DB_*`, `SMS_VAULT_KEY`, `GEMINI_API_KEY`, `GEOAPIFY_API_KEY`.
   Generate a vault key with:
   ```bash
   php -r "echo bin2hex(random_bytes(32));"
   ```
4. Create the database and import the schema (schema files are not stored
   in this repo — request a fresh dump from the maintainer).
5. Point Apache / XAMPP / LiteSpeed at the project root so `/index.php`
   resolves to the site root. On XAMPP, place the folder under
   `htdocs/` and browse to `http://localhost/hodlekki/`.
6. Log in through `/auth/login.php`. First user is provisioned directly
   in the `users` table with `active_role = 'Super_Admin'`.

Tailwind is served via CDN in every page. To rebuild the local bundle
instead, run:

```bash
./tailwindcss-linux-x64 -i input.css -o assets/css/style.css --watch
```

## Deployment

Production runs on a cPanel shared host with MultiPHP set to `ea-php83`
and LiteSpeed. Deploys are automated: every push to `main` triggers a
GitHub Actions workflow (`.github/workflows/deploy.yml`) that lints the
tree, then POSTs (with an `X-Deploy-Token` header) to a webhook on the
live site (`https://hodlekki.org/webhook/deploy.php`). The webhook runs
[`bin/deploy.sh`](bin/deploy.sh), which does the `git pull`, copies the
repo into the docroot with `tar` (honouring `.deployignore`, and never
deleting), runs `composer install --no-dev`, and applies any pending
migrations from `db/migrations/`.

The same `bin/deploy.sh` is what cPanel's `.cpanel.yml` runs when you
click **Deploy HEAD Commit** manually, so both automatic and manual
deploys share one code path.

Full pipeline description, first-time wiring steps (webhook secret,
GitHub Secrets / Variables), and rollback instructions live in
[DEPLOY.md](DEPLOY.md).

**Cron (once, in cPanel → Cron Jobs):**
```
* * * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/sms_queue_worker.php >> /home/smartqaq/sms_worker.log 2>&1
0 7 * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/reach_lost_souls.php >/dev/null 2>&1
15 7 * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/assimilation_watchlists.php >/dev/null 2>&1
10 0 * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/permissions_daily.php >/dev/null 2>&1
*/5 * * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/special_events.php >/dev/null 2>&1
* * * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/push_worker.php >/dev/null 2>&1
* * * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/monitor.php >/dev/null 2>&1
* * * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/email_worker.php >> /home/smartqaq/logs/hod-email.log 2>&1
*/5 * * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/automation_tick.php >> /home/smartqaq/logs/hod-email.log 2>&1
30 3 * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/email_worker.php --prune >> /home/smartqaq/logs/hod-email.log 2>&1
*/10 * * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/email_bounces.php >> /home/smartqaq/logs/hod-email.log 2>&1
30 6 * * * /usr/local/bin/ea-php83 /home/smartqaq/public_html/hodlekki/cron/trainings_daily.php >/dev/null 2>&1
```

`email_worker.php` sends what is due in the email outbox (confirm links and
password resets first, then alerts, automations and campaigns) under the
domain's hourly sending budget, which it shares with the ERP mailboxes;
church news waits for the 07:00–20:00 window. `automation_tick.php` runs the
Embrace / Assimilation / Charis automations that are switched on (each
occasion once, each person once per step), and sends Junior Church its Sunday
reminder to take attendance. Both are safe to overlap and do
nothing until `db/migrate.php` has created their tables. `--status` on either
prints where things stand; `automation_tick.php --dry-run` lists who would get
what without sending anything. `email_bounces.php` reads system@'s inbox:
addresses that hard-bounce or are reported as spam stop getting mail, soft
bounces are counted, and the reports are filed in INBOX.Bounces (`--dry-run`
reads and changes nothing). Guide: [docs/EMAIL.md](docs/EMAIL.md).

`monitor.php` is the system monitor ([docs/monitor.md](docs/monitor.md)): it
reads the error logs, runs the health checks (including whether every job
above ran on time), sends the alerts and the 08:00 morning summary, and
refreshes the live wall. If it stops, ordinary page visits notice and alert.

`sms_queue_worker.php` sends queued SMS for ~55 s (about one per second),
then fetches delivery reports for messages still awaiting one. Overlapping
runs are safe (a MySQL named lock lets one run at a time) and a run that
dies mid-send is recovered without texting anyone twice. SMS Studio's
status bar turns red when this job has not completed a run for 3 minutes,
and says "fires but does not finish" when the job is firing but every run
fails (the reason is in the status bar, `includes/error_log` and the cron
log). Keep the `>> /home/smartqaq/sms_worker.log 2>&1` redirect: with
`>/dev/null` a worker that dies every minute leaves no trace anywhere.

`special_events.php` is the Special Events housekeeper: it creates the
event reminders that are due (each one exactly once, however often the job
fires), releases karaoke song holds that nobody turned up to claim, clears
expired tokens, devices and rate-limit rows, and purges imported AI source
files. Overlapping runs are safe — a MySQL named lock lets one run at a
time — and the Studio's **Health** page turns amber when it has not run for
ten minutes.

`assimilation_watchlists.php` re-runs every active Assimilation watchlist,
sends managers one in-app digest per watchlist naming only the people who
are newly drifted, and detects anyone who has come back to church. It is
safe to run more than once a day — nobody is announced twice.

`permissions_daily.php` (00:10) handles seat and role end dates: 14 days
before, the holder and their pastor are told (pastors get a one-click Renew
link); the Resident Pastor and Super Admins get a year-end summary at 14 and
3 days; then what ended is closed. Access ends on the day even without it
(`can()` checks the dates); `--dry-run` prints the counts.

**Runtime files preserved across deploys (via `.deployignore`):**
`.env`, `.htaccess`, `.user.ini`, `php.ini`, `uploads/`,
`assets/uploads/`, and any `error_log` files. `vendor/` is regenerated
by `composer install` on the server.

## Database migrations

Every schema change ships as a plain SQL file in `db/migrations/`. The
runner at `db/migrate.php` tracks applied files in a `schema_migrations`
table and executes only new ones during each deploy. Pre-existing prod
schema is preserved via a one-time `0000_baseline` row; nothing that
existed before the first run is re-executed.

Filename convention: `YYYYMMDDhhmmss_short_description.sql`. See
[db/migrations/README.md](db/migrations/README.md) for full rules and
examples.

Locally:

```bash
php db/migrate.php --status    # see applied vs pending
php db/migrate.php --dry-run   # print what would run
php db/migrate.php             # apply pending
```

## Environment variables

Only variable **names** live in git (see `.env.example`). Values live in
the untracked `.env` file.

| Key                | Purpose                                              |
| ------------------ | ---------------------------------------------------- |
| `DB_HOST`          | MySQL host (usually `localhost`).                    |
| `DB_NAME`          | MySQL database name.                                 |
| `DB_USER`          | MySQL user.                                          |
| `DB_PASS`          | MySQL password.                                      |
| `GEMINI_API_KEY`   | Google Gemini API key (server-side LLM calls).       |
| `SMS_VAULT_KEY`    | 64-hex AES-256-GCM key for the SMS Studio vault.     |
| `SMS_WEBHOOK_SECRET` | Shared secret for BulkSMS delivery callbacks (`api/sms_webhook.php?token=…`). Optional; without it the worker polls for delivery reports. |
| `GEOAPIFY_API_KEY` | Client-side address-autocomplete key (domain-lock in the Geoapify dashboard). |
| `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` | Web Push identity (`php bin/generate_vapid_keys.php`). Optional — a pair is generated into `push_config` on first use. **Rotating them invalidates every subscription.** |
| `VAPID_SUBJECT`    | `mailto:` or `https:` contact a push service can reach (RFC 8292). |
| `SITE_URL`         | Absolute origin, e.g. `https://hodlekki.org`. Optional; learned from the first web request. |
| `BIBLE_API_KEY`    | API.Bible key for NKJV / NIV / AMP in The Bible. Optional — without it only the built-in KJV is offered. Related optional keys: `BIBLE_API_BASE`, `BIBLE_API_MONTHLY_CAP`, `BIBLE_API_ID_NKJV/NIV/AMP`, `BIBLE_FUMS_URL` (see `.env.example`). |


### Special Events (`se_*`)

| Key | Required | Default | Purpose |
|---|---|---|---|
| `SE_HASH_PEPPER` | **yes** | — | HMAC key for manage-link tokens, device cookies and IP/UA hashing. 64 hex characters. Without it the module refuses to issue tokens. |
| `SE_AI_MODEL_TEXT` | no | `gemini-2.5-flash` | Model for text AI tasks (`se_ai()`); the key is the existing `GEMINI_API_KEY`. |
| `SE_AI_MODEL_VISION` | no | `gemini-2.5-flash` | Model for image and PDF AI tasks. |
| `SE_REALTIME_DRIVER` | no | `poll` | `poll` (static JSON snapshots) or `ably` (reserved). |
| `ABLY_API_KEY` | only for `ably` | — | Push driver; unused in v1. |
| `SE_BIBLE_API_BASE` | no | `https://bible-api.com` | KJV verse lookup for welcome cards and game content. |

Generate the pepper with:

```bash
php -r "echo bin2hex(random_bytes(32));"
```

## Directory structure

```
api/            JSON endpoints, one file per module (auth_api.php, ...).
assets/         Static CSS / JS / images shipped to the browser.
auth/           Login, logout, first-time password setup.
cron/           CLI jobs (sms_queue_worker.php, reach_lost_souls.php 07:00,
                assimilation_watchlists.php 07:15, permissions_daily.php 00:10,
                trainings_daily.php 06:30 (and Trainings reminders, also sent
                from automation_tick.php every 5 minutes),
                special_events.php and automation_tick.php every 5 min,
                email_bounces.php */10, push_worker.php, email_worker.php
                and monitor.php every minute).
includes/       Shared PHP: db.php, header.php, functions.php, PDF helpers,
                sms_functions.php, sms_vault_key.php, push_*.php, pwa_*.php.
modules/        One folder per ERP module; each has index.php as the view.
uploads/        Runtime member/media uploads (git-ignored).
assets/uploads/ Public event banners and minister photos (git-ignored).
assets/pwa/     Generated home-screen icons and iOS launch images (committed).
vendor/         Composer dependencies (git-ignored).
```

`manifest.php`, `sw.js` and `offline.html` at the root are the installable
app: the manifest, the service worker (root scope) and the offline fallback.

Top-level PHP files (`index.php`, `connect.php`, `register.php`,
`sermons.php`, `testimonies.php`, `verify.php`, `parent_portal.php`,
`live_radio.php`, `checkin.php`, `idi_mobilization.php`, `reach.php`,
`assimilation.php`) are the public
entry points.

## Contributing

- Branch naming:
  - `feature/<slug>` — new features.
  - `fix/<slug>` — bug fixes.
  - `chore/<slug>` — refactors, tooling, docs.
  - `claude/<slug>` — branches created by AI agents (Claude Code).
- Commit style: short imperative subject (`fix: correct reach lead
  filter`, `feat: add Zoe intercession queue`).
- Never commit `.env`, live database dumps, member uploads, or anything
  matching `.gitignore`.
- Run a manual smoke of the module you touched before opening the PR.

### Checks you can run without a database

There is no full test suite, but these run anywhere and are worth doing
before a PR:

```bash
php tests/security_helpers_test.php      # password policy, device/IP parsing
php tests/pwa/run.php                    # Web Push crypto (RFC 8291 vectors), PWA wiring
php tests/bible/run.php                  # The Bible: references, KJV data, highlights, notes, plans, API.Bible cache (SQLite)
python3 tests/modal_contract_test.py     # shared modal contract
python3 tests/php_structure_check.py .   # brace/quote sanity when php is absent
```

The push fan-out has its own suite that needs a real database (run it on
both engines — the production one is unconfirmed):

```bash
php tests/pwa/integration/run.php --host=127.0.0.1 --user=root --pass=root --db=push_it
```

The PWA's JavaScript is not bundled, so a syntax error ships as a blank
surface. Parse it before pushing:

```bash
node --experimental-default-type=module --check assets/js/pwa.js
node --experimental-default-type=module --check sw.js
```

CI additionally runs `php -l` over the whole tree plus a secret sweep.

## License

Proprietary. All rights reserved by Household of David Lekki Centre.
Licence terms to be finalised — placeholder pending owner decision.
