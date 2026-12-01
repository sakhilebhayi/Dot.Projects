# Deploying Dot.Projects

Production is `https://projects.infodot.co.za`, on the shared cPanel host that also runs the other Dot apps. Everything goes through GitHub Actions; nothing is uploaded by hand any more.

| Workflow | Runs | What it does |
|---|---|---|
| `ci.yml` | every PR and push to `main`; called by `deploy.yml` | Pint, the PHP suite on SQLite **and on PostgreSQL 16** (production's engine), PHPStan level 5, the frontend build and Vite manifest check, `composer audit` and `npm audit` (high and critical), and the accessibility sweep (`scripts/a11y/ci.sh`: axe on every page, desktop light and phone dark). One required check: **Quality gate**, which needs all of them (EA-1, EA-6, EA-7). |
| `mail-config.yml` | manual: `status`, `copy`, `test` | Shows the MAIL_* names in force; `copy` puts InfoDot's SMTP settings in this app's `.env` (owner's go-ahead); `test` sends one message to `MAIL_TEST_TO` (EA-2). |
| `drift.yml` | manual, **read-only** | Compares every tracked file of `main` with the host's copy (sha256) and prints counts and paths. Run it before the takeover. |
| `deploy.yml` | manual, `confirm=adopt` once, then `confirm=deploy` | See below. |
| `server-logs.yml` | manual, read-only | Tails the newest Laravel log. |

## Why there is a takeover step

The app folder on the host was uploaded by hand. It is not a git checkout, its code version was unknown, and `public/build` (gitignored) was never uploaded, so `/login`, `/register` and `/forgot-password` answered 500 (`Vite manifest not found`). The host has no Node, so the frontend is built on the runner and synced over.

## First time (once)

1. Set the repository secrets: `DEPLOY_HOST` (`projects.infodot.co.za`), `DEPLOY_USER` (`infodotc`), `DEPLOY_SSH_KEY`, `DEPLOY_KNOWN_HOSTS`. `DEPLOY_PATH` is optional: left unset, the app folder is the one `artisan` found under the docroot.
2. Run **Drift Report**. It says how many files differ and lists them. Read it.
3. Run **Deploy to Production** with `confirm=adopt`. It makes a rollback copy, turns the folder into a checkout of `main` without deleting anything untracked (`.env`, `storage/`, `database/`), installs dependencies, ships the build, forces `APP_DEBUG=false`, lists pending migrations (it does **not** run them unless you also pass `migrate=migrate`), rebuilds the caches and checks the site.
4. Check the pending-migrations list, then run `confirm=deploy` to apply them.

## Every release after that

Run **Deploy to Production** with `confirm=deploy` (`gh workflow run deploy.yml -f confirm=deploy`), from `main` only. It runs the CI gate on that commit, builds the frontend from it, and puts **exactly that commit** on the host (`git reset --hard <sha>`, checked to be on `main` and checked again before `artisan up`), never whatever `main` has moved to since (EA-7).

Before every release: take and verify a backup from the InfoDot repository (`gh workflow run backups.yml -f mode=run -f keys=projects`, then `-f mode=verify -f keys=projects`), and never run two Dot deploys at once.

## Safety nets

- A rollback copy of the app folder (without `vendor/`, `node_modules/`, logs and the build) is written to `~/dot-projects-<mode>-<time>.tgz`; the newest three are kept. To restore: stop writes, `tar xzf` it over the app folder, `php artisan up`.
- A failure after maintenance mode starts **leaves the site down** and says so, with the copy's name. A failure before it says the site is untouched.
- `APP_DEBUG` is forced to `false` on every run, because with it on any error prints a ~840 KB debug page to every visitor. `APP_ENV=local` and an `http://` `APP_URL` are reported as warnings, not changed.
- Database: `projects:backup-database` (pg_dump) runs **before** maintenance mode on every release; a failure stops the deploy with the site still up. The dump is the way back from a bad migration (EA-7).
- Cron: one line, `schedule:run` every minute, through the same locked, verified crontab block as the other Dot apps (`== crontab: 1 line(s) for # dot-projects installed, M other line(s) preserved`; M must not shrink). No queued jobs, so no queue worker. The deploy clears schedule overlap locks (`schedule:clear-cache`), and every lock expires on its own in 10 to 60 minutes (EA-2).
- **Essential-only cron (owner order, 2026-11-27):** with `DOT_CRON_ESSENTIAL_ONLY` true (the default), only `integrations:deliver` (and its nightly prune), `projects:check-milestones-due`, `automations:sweep` and the scheduler heartbeat run. Paused: `data:prune` (retention), `integrations:analytics-snapshots` and the app's own 02:45 `projects:backup-database`; the host-level nightly backup (InfoDot `backups.yml`, 02:40, encrypted, pulled off the host daily) still runs. `php artisan dot:cron-status` lists what runs and whether email is on.
- Email: notices are emailed through Dot.Notify only when `NOTIFY_INGEST_URL` and `NOTIFY_INGEST_SECRET` are set; until then `/ready` shows `email_configured: false`, the Guardian outbox check warns, and `dot:cron-status` says `email: OFF`.
- The smoke check requests `/`, `/login`, `/up`, the built CSS and a harmless `POST /up`, and fails the run if any is wrong or if a debug page is served.

## Not covered yet

- A restore drill on the host itself (locally proven; R-34 readiness §3).
- An outside uptime monitor on `/ready` (owner).
- Logs: `.env.example` now uses `daily` at `warning`, kept 14 days; the host `.env` is the owner's to change.

## Monitoring (Dot.Brain guardian)

| What | Where | Auth |
|---|---|---|
| Scheduler liveness | `GET /up/scheduler`: 200 while the minute heartbeat is fresh, 503 when stale | none |
| Guardian report | `GET /guardian/health` (`dot-guardian/v1`, platform `dot-projects`) | `Authorization: Bearer <GUARDIAN_TOKEN>`; 503 when no token is configured, 401 when wrong |
| Alarm | `scheduler-watchdog.yml` asks `/up/scheduler` every 15 minutes (three tries) and fails the run, which GitHub emails | none |

One-time provisioning, after the release that ships this is deployed:

1. Generate a long random token and store it as the repository secret `GUARDIAN_TOKEN`.
2. Run **Provision Guardian Token** (`confirm=provision`). It writes the token to the production `.env` and refreshes the config; the value is never printed. It then calls `/guardian/health` and expects 200.
3. Enrolling the platform in Dot.Brain (registry entry and `DOT_PROJECTS_GUARDIAN_TOKEN`) is a separate change in that repository.

Checks in the report: database, cache, scheduler, error rate. A missing heartbeat is `unknown`, never a claim of health.


### Nightly database backup (PostgreSQL)

Production runs on PostgreSQL (`DB_CONNECTION=pgsql`), so the SQLite file copy the other Dot apps use does not apply. `php artisan projects:backup-database` runs `pg_dump --format=custom --compress=9` and writes `storage/backups/projects-YYYY-MM-DD.dump` (mode 0640, outside the web root), keeps the newest 14 (`--keep=N`, labelled and nightly copies counted together), and is scheduled daily at 02:45 server time through the same `schedule:run` cron line.

- It **fails loudly** (non-zero, message in `storage/logs/cron-scheduler.log`) when `pg_dump` is missing or the dump is bad, instead of skipping quietly. A written dump is checked with `pg_restore --list`; if `pg_restore` itself is absent the dump is kept and flagged "not verified".
- The password goes to `pg_dump` in `PGPASSWORD`, never on the command line, and is scrubbed from error text.
- Check the host has the tools before relying on it: `which pg_dump pg_restore && pg_dump --version`.
- The copy the deploy takes before each release is `projects:backup-database --label=deploy`: the time is in the name (`projects-YYYY-MM-DD-HHMMSS-deploy.dump`), so a second deploy the same day does not replace it (EA-8, O-3).
- One-command restore: Actions, **Restore Database** (`restore-db.yml`). Inputs: the dump file name, `target` (`scratch` restores into the drill database and compares it with live; `live` replaces the live database after a `pre-restore` copy and maintenance mode) and a typed `confirm` (`restore` or `restore-live`). Both finish with `projects:verify-restore`. A failed live restore leaves the site down on purpose, with the pre-restore copy named.
- Restore into a fresh, empty database: `pg_restore --no-owner --dbname=<database> storage/backups/projects-YYYY-MM-DD.dump` (add `--clean --if-exists` to overwrite an existing schema). Try a restore into a scratch database once, so the first time is not during an incident.
- The copy sits on the same host as the database server. It covers a bad migration or deletion, not a lost host; the host-level backup (InfoDot `backups.yml`) is encrypted and pulled off the host daily. The release rollback tarballs include `storage/backups`.
- While essential-only cron is on, the 02:45 schedule is paused; the copy taken before each release still runs (see Safety nets).


### Central sign-in through InfoDot (R-54), off until the owner turns it on

The shared client package (`packages/dot-sso-client`, copied from InfoDot by `sync.sh`) is in the app but does nothing while `DOTSSO_ENABLED` is false. The old `/auth/ecosystem` receiver keeps working as the fallback.

1. Deploy (migrations add `users.infodot_user_uuid`, `dotsso_revocations`, `dotsso_claims`).
2. On the InfoDot host: `php artisan sso:platform register projects --name="Dot.Projects" --domain=https://projects.infodot.co.za --redirect=https://projects.infodot.co.za/sso/callback --post-logout=https://projects.infodot.co.za/ --backchannel=https://projects.infodot.co.za/sso/backchannel-logout` (the secret is printed once).
3. In this app's `.env`: `DOTSSO_ISSUER=https://infodot.co.za`, `DOTSSO_CLIENT_ID`, `DOTSSO_CLIENT_SECRET`, `SESSION_SECURE_COOKIE=true`, then `DOTSSO_ENABLED=true`.
4. Check: sign in from the landing page, create an account, a second visit, sign out at InfoDot, one API call. Rollback: `DOTSSO_ENABLED=false`. Emergency local sign-in while enabled: `DOTSSO_ALLOW_LOCAL_LOGIN=true`.
