# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Projects)

Brief: `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Run on Dot.Projects on 2026-12-01. The structure is copied
from InfoDot R-72 (`InfoDot/docs/programme/R72_ENTERPRISE_AUDIT.md`) and the Dot.Files and Dot.Design runs; the findings were
measured afresh.

Audited: `main` at `dd680e9`. `gh repo view` confirms `main` is the default branch, and `dd680e9` is also the commit production runs
(deploy run 46056883467, 2026-11-27). Live site: `https://projects.infodot.co.za`. Deploys are manual only (`deploy.yml`,
`workflow_dispatch` with `confirm=deploy`), so merging does not deploy.

How the audit was done:
- Three read-only code audits ran in parallel:
  - security, authorisation and tenant isolation;
  - the integration outbox, email and notifications, and the audit trail;
  - functional correctness, performance, accessibility, code quality and operations.
- The tools: the full PHPUnit suite, PHPStan (level 5), Pint, `composer audit`, `npm audit` and the production frontend build.
- Live checks from a normal client, outside GitHub's runners: status codes, headers, TLS, the SSO hop, the health probes and mail DNS.
- Every Critical and High finding was re-checked against the code. The Critical one (D-01) was also reproduced with a throwaway local
  test, which was then deleted.

The audit changed nothing in production and touched no real data. Because this repository is public, reproduction detail is kept in
the owner's private audit folder, not here.

**Not yet tested** (scored as such): a rendered, signed-in pass of the app at desktop and 375 px in light and dark mode; axe scans;
a manual screen-reader pass. The UX and accessibility scores below come from static review only. A rendered pass is part of EA-6.

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 219 PHP classes in `app/`; 40 Livewire components; 14 policies; 37 migrations; 93 test files; 52 web routes | file counts |
| Tests | **641 pass, 7 skipped, 4,760 assertions**, in 29 s on PHP 8.5 with SQLite. Peak memory is 137 MB, so `php artisan test` crashes on a stock 128 MB `memory_limit` (CI on PHP 8.4 passes). Production uses PostgreSQL, which no test runs against | `phpunit` |
| Static analysis | PHPStan level 5: **11 errors**, all Jetstream typing (Model vs Team), plus one always-true condition. PHPStan is not run in CI | `phpstan analyse` |
| Style | `pint --test` passes | Pint |
| Dependencies | `composer audit`: **14 advisories in 6 packages**: laravel/framework (low), plus unrated advisories in symfony/http-foundation (5), routing (3), http-kernel (2), mailer (2) and yaml (1). `npm audit`: 9 advisories (2 critical, 4 high), all in build-time tooling: `concurrently`/`shell-quote`, `vite`, `browserslist`, `nanoid`. Both audits are informational in CI | audits |
| Build | `npm run build` succeeds. The CI manifest check covers every `@vite` entry | build |
| Live headers | Enforced nonce CSP (`unsafe-eval` kept for Alpine; `style-src 'unsafe-inline'`). HSTS 180 days, nosniff, `X-Frame-Options: SAMEORIGIN`, Referrer-Policy, Permissions-Policy. Session cookie is `secure; httponly; samesite=lax` | `curl -I` |
| Live TLS | TLS 1.2 and 1.3 only (1.1 refused). Let's Encrypt certificate valid to 2027-02-20 | `openssl` |
| Live sign-in | `/login` returns 302 to `/sso/login`, which redirects to InfoDot `/oauth/authorize` with PKCE S256, state and nonce | `curl` |
| Live exposure | `.env`, `.git/config` and `main/.env`, `main/database/…`, `main/storage/logs/…` all return 403. `/api/user` returns 401. `/.well-known/security.txt` returns **404** | `curl` |
| Health | `/up` 200. `/ready` ok: database (0 pending migrations), cache, storage, scheduler (beat 37 s ago), outbox (0 s overdue). `/up/scheduler` ok. The scheduler watchdog workflow is green | `curl`, `gh run list` |
| Mail DNS | SPF `~all`; DMARC `p=none` with no reporting address | `dig` |

The deploy run of 2026-11-27 17:24 (`a21e715`) failed on the application-folder probe ("main/.env answered 200"). Checked from
outside on 2026-12-01, every one of those paths returns 403. The runner probe is a known false positive caused by the host's bot
protection. It was not re-scored.

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **5.0** | **One Critical (D-01): self-service account deletion cascades through the database and destroys the business's projects and other people's work records.** Reproduced locally. Below it, the base is strong. The team scope fails closed, and all ~35 scope bypasses re-filter by team. Child routes use `scopeBindings`. Every Livewire action that takes an id re-scopes it and checks a policy. No cross-team IDOR was found in the routes or components. SSO uses PKCE, nonce, RS256 with a pinned JWKS, and logout-token replay checks. No injection or XSS was found; exports are formula-safe; uploads use an allowlist. Points were lost on: self-approvable change requests (S-01); a CSV formula gap in the time export (S-02); the secure cookie not enforced by config (S-03); an unthrottled ecosystem sign-in (S-04); private-project content reaching business-wide templates (S-05); dependency advisories (S-07); no `security.txt` (S-08); retention choices not applied (D-02); no data export (D-03). |
| Functional correctness and regression stability | 15% | **7.0** | 641 green tests, including a test that requests every record route as another business. Points were lost on: completing the last task anywhere but the board never proposes closure (F-01); the AI planner call uses the wrong auth headers, can 500 and create duplicate projects (F-02; dormant, since production has no AI key); non-atomic board moves and double closure (F-03); a bad drop gives a 500 (F-04); removed members still get milestone reminders (E-03). |
| UX/UI quality and usability | 15% | **6.5** (partially verified) | The Programme design system is coherent in code (DESIGN.md, `pg-` tokens, mobile card layout for the dashboard table, branded error pages). Points were lost on: little loading feedback (U-01); fixed-width popovers likely to overflow at 375 px (U-02); bell items that do not open their target (E-04). Not rendered in this baseline. |
| Accessibility | 10% | **6.0** (partially verified) | Good component base: `lang`, skip link, a dialog drawer with focus trap and Escape, 44 px targets, reduced motion and forced colours. Keyboard alternatives exist for schedule bars and calendar chips. Points were lost on: board status changes are drag-only (X-01); `<details>` menus ignore Escape and outside clicks, and the team switcher is an `href="#"` anchor (X-02); no accessibility checks in CI and no axe or screen-reader pass (X-03). |
| Email and notification reliability | 10% | **4.0** | **No notification reaches anyone by email.** The forwarder to Dot.Notify returns early while its secrets are unset (owner deferred them), and every health check stays green (I-01). Automation notices, escalations and approval expiry are paused by the essential-cron filter (I-02). The outbox's 24-hour overlap lock can stop delivery for a day after a killed run (I-03). Breaker-skipped rows burn retries (I-04). Production mail for claim codes and invitations is unverified (E-01). DMARC is `p=none` (E-02). The outbox design itself is sound: unique key, encrypted payload, backoff, dead-letter state, no PII in logs. |
| Performance and scalability | 10% | **6.5** | A load test exists (R-34 readiness §4: 30 projects, 2,400 tasks). The facts cache cut Portfolio from 1,187 to 162 ms. Workload is batched. Points were lost on: an unbounded dashboard list (P-01); N+1 in `Project::people()` on every Livewire round-trip (P-02); N+1 in risk and issue reports (P-03); unbounded per-project task lists (P-04). Nothing was measured on the live host. |
| Code quality and architecture | 10% | **7.0** | Clear services (`ProjectWork`, `Governance`, `ChangeControl`, `Outbox`), transactions on multi-write paths, enumerated activity values, Pint clean, drift-guarded vendored packages. Points were lost on: PHPStan not in CI, with 11 errors (Q-01); no PostgreSQL test job (Q-02); the board re-implements the task service and has drifted from it (Q-03); untested AI planner, summary, time and team-member components (Q-04). |
| Infrastructure and operational reliability | 10% | **6.0** | A careful deploy: concurrency group, debug forced off, maintenance mode with a recovery trap, crontab written under a lock, folder guard, smoke check, `/ready` and Guardian probes, watchdog. Points were lost on: the deploy resets to `origin/main`, not the SHA CI tested, and does not refuse non-main dispatches (O-01); no database dump before `migrate --force`, since the rollback tar covers files only (O-02); stale `docs/deployment.md` (O-03); `single` log at `debug` level (O-04); an unthrottled `/ready` that writes the cache (O-05). |
| **Weighted total** | 100% | **6.0 / 10** | 1.00 + 1.05 + 0.98 + 0.60 + 0.40 + 0.65 + 0.70 + 0.60 = 5.98. UX and accessibility are only partially verified (static review) |

**Gate:** per the brief, no overall score stands while D-01 (Critical) is open. Fixing it is the first item of EA-1.

Owner decisions, recorded and not scored as defects:
- The essential-only cron order (2026-11-27) pauses the app's own nightly `pg_dump`, `data:prune` and the Analytics snapshot. The
  host-level nightly backup (InfoDot `backups.yml`, `tools/backup-host.sh`, which covers this app's PostgreSQL with `pg_dump`) and the
  daily off-host pull keep running. `integrations:deliver` and `projects:check-milestones-due` are in the essential list and do run.
  Projects #164 checked this, and `EssentialCron` was traced in this audit.
- The integration secrets (Notify, Files, Analytics) are to be set after all platforms are done (owner, 2026-11-03).
- No AI key in production (PRODUCT.md).
- Branch protection is the owner's call.

## 3. Findings register

Severity follows the brief. "Owner" means the item needs the owner's access, credentials, DNS or a decision.

### Security and data protection
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| D-01 | **Critical** | Self-service account deletion (Jetstream, password confirmation only) hard-deletes the user, and every user foreign key cascades. A member who owns projects in someone else's business takes those projects with them, along with their tasks, milestones, risks, issues, budgets, costs, baselines and document rows. Other people's time entries on those projects also go. The member's own time entries, timesheets and comments vanish too, so approved labour-cost history disappears. Nothing reassigns or blocks the deletion, and no test covers it. Reproduced locally | `create_projects_table.php:14` (`owner_id … cascadeOnDelete`), `DeleteUser.php`, `config/jetstream.php:65`; private file |
| S-01 | Medium | Change requests can be approved by the person who submitted them. Segregation of duties is recorded (`self_approved`) but not enforced | `ChangeControl.php:28-31,91` |
| S-02 | Low | Time CSV export writes the person name and task title raw (formula injection). Its `cell()` also misses the `\t`/`\r` prefixes that `ReportExport::csvCell` handles | `ProjectTimeController.php:41,50` |
| S-03 | Low | `SESSION_SECURE_COOKIE` defaults to null. It is correct live today, but only by host configuration, and the deploy does not check it | `config/session.php:172` |
| S-04 | Low | The `/auth/ecosystem` POST (CSRF-exempt with an origin check) has no rate limit, and each call can trigger an outbound redeem | `routes/web.php:27-29` |
| S-05 | Low | Private-project content reaches the wider business in two ways: (a) documents sit in a Dot.Files folder readable by anyone with that folder (the app acknowledges this with a tick-box); (b) any member can capture a private project as a business-wide template | `ProjectDocuments.php:33`, `ProjectTemplates.php:177` |
| S-06 | Low | The create-project description has no length cap (settings caps it at 5,000) | `CreateProject.php:28` |
| S-07 | Medium | 14 composer advisories in 6 packages; npm critical/high advisories in build tooling. CI audits are informational only and there is no Dependabot config | audits, `ci.yml` |
| S-08 | Low | No `/.well-known/security.txt` and no `SECURITY.md` (Dot.Files and Dot.Design have both) | live 404 |
| D-02 | Medium | Per-business retention choices on the Data & Security page are saved but not applied while `data:prune` is paused. The UI does not say so (POPIA purpose limitation). Owner decision | `routes/console.php:24`, `config/dot_cron.php` |
| D-03 | Low | No self-service personal-data export; the policy promises access on request | `resources/markdown/policy.md:50` |
| D-04 | Medium | Outbox rows that are never sent (`given_up`, stale `pending`) are never pruned, and they are not removed when a user is deleted. They hold the recipient's email (encrypted) | `Outbox.php:88-91` |

### Functional correctness
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-01 | High | Closure is proposed only from the board. Marking the last task done from the Work list or the task page (or deleting it) completes every milestone, but the project stays `active` and the owner is never asked to close it | `ProjectBoard.php:109` is the only caller; `ProjectWork.php:84,105` |
| F-02 | Medium | AI planner: sends a Bearer token instead of `x-api-key` plus `anthropic-version`, so it cannot succeed with a key. A transport error is not caught, so the request 500s after the project row is saved and a retry duplicates it. The LLM output is not validated, and there are no tests. Dormant in production (no key) | `AiProjectPlannerService.php:44`, `CreateProject.php:158,186` |
| F-03 | Medium | Board move: the task update, activity, milestone sync and closure proposal are not in one transaction. `confirmClosure` checks then updates, so two approvers can close twice and fire `ProjectClosed` twice | `ProjectBoard.php:87-114`, `Project.php:278-294` |
| F-04 | Low | Dropping something other than a card (text or a link) on a column sends `''` to `moveTask(int)`, which gives a 500 | `project-board.blade.php:81` |
| E-03 | Medium | Milestone reminders go to the owner plus `project_members` with no membership or visibility filter. People removed from the business keep getting daily notices with project and milestone names, and archived and closed projects are included. `RemoveTeamMember` leaves `project_members` rows behind | `CheckMilestonesDueSoon.php:50`, `RemoveTeamMember.php:24` |

### UX/UI and accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| U-01 | Low | 27 of 36 Livewire views have no `wire:loading`. `wire:change` selects and long actions (plan drafting) give no feedback | views |
| U-02 | Low | Fixed-width popovers (340, 320 and 260 px) are likely to overflow at 375 px (to confirm in the rendered pass) | `project-money.blade.php:34`, `schedule-view.blade.php:56`, `project-board.blade.php:10` |
| E-04 | Low | Bell items only mark a notice read; they do not open `data.url`. The unread count never refreshes. `markAllAsRead` listens to a `notifications-refresh` event, so a future refresh would silently mark everything read | `notification-bell.blade.php:14`, `NotificationBell.php:38` |
| X-01 | Medium | Board status changes need dragging (WCAG 2.1.1, 2.5.7). Cards have no keyboard or click move. The unused `$movingTaskId` shows this was planned | `project-board.blade.php:77-87`, `ProjectBoard.php:29` |
| X-02 | Low | `<details>` menu panels do not close on Escape or an outside click. The team switcher is an `href="#"` anchor acting as a submit | `project-money`, `schedule-view`, `switchable-team.blade.php:10` |
| X-03 | Medium | No accessibility or browser tests in CI; no axe scan or screen-reader pass recorded | `ci.yml` |

### Email and notifications
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| I-01 | High | No notice is emailed, and nothing reports it. `ForwardNoticesToNotify` returns early while `NOTIFY_INGEST_*` is unset, so the outbox stays empty and `/ready` and Guardian say "Outbox moving". Approvals, assignments, escalations and reminders are in-app only. The comment in `config/dot_cron.php` ("mentions and approvals are emailed through Dot.Notify") is wrong: nothing is emailed, and Projects has no mention feature (the line came from Dot.Sheet). Secrets: Owner | `ForwardNoticesToNotify.php:26`, `OutboxCheck.php:25-43`, `config/dot_cron.php:19` |
| I-02 | High | `automations:sweep` is not in the essential list, but it sends notifications: dated rules that notify or escalate, resumed waits, and approval expiry. Under the owner's order (keep jobs that send notifications) it should run; today it is paused | `routes/console.php:17`, `Automations.php:363,590,602` |
| I-03 | High | `integrations:deliver` uses `withoutOverlapping()` with Laravel's default 24-hour lock on the database cache. A run killed mid-flight (CPU kill, OOM, deploy) blocks delivery for up to a day. `/ready` alarms after 10 minutes, but nothing self-heals, and the deploy does not clear schedule locks | `routes/console.php:19`, `.env.example:37` |
| I-04 | Medium | When the circuit breaker is open, due rows are marked RETRY without a call but still count an attempt. An outage longer than the full backoff (~5.4 h) gives up every message; recovery is a manual resend per team | `SignedIngestClient.php:51`, `Outbox.php:61-68` |
| I-05 | Low | `deliver` does not claim rows, so a manual run alongside the scheduled one can double-send (safe only if the receivers honour idempotency keys, which is unverified). The Integrations page lists only Notify problems | `Outbox.php:59`, `Status.php:81` |
| E-01 | High | Production mail is unverified. Projects sends SSO claim codes and team invitations synchronously, and `.env.example` uses `log`. The host `MAIL_*` is unknown. Dot.Files and Dot.Design copied InfoDot's SMTP settings with `mail-config.yml`; Projects has no such step. Owner: confirm the host mail settings and approve a controlled test send | `.env.example`, `Sso/ProjectsProvisioner.php:64`, `InviteTeamMember.php:37` |
| E-02 | Medium | DMARC `p=none` with no reporting address; SPF softfail. Owner (DNS) | `dig` |
| E-05 | Low | Timesheet notices use `project_id` 0, so they are never forwarded or pruned. On PostgreSQL, the catch-all around the outbox insert inside callers' transactions does not protect the outer transaction (it needs a savepoint) | `TimeTracking.php:166`, `Outbox.php:48` |
| E-06 | Low | No queue worker is installed, and the `queue:work` entry in the essential list matches nothing. This is harmless today, because nothing is queued, but any future `ShouldQueue` mail would sit unsent | `deploy.yml:392` |

### Audit trail
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| A-01 | Medium | Not recorded: team member add/remove/role change and invitations; timesheet submit/approve/return; automation rule create/edit/activate/delete; integration resends; report and CSV exports; dashboard and portfolio edits; SSO claim/link; prune runs. `Activity::record` needs a project or subject, so team-level events cannot be logged | `app/Actions/Jetstream/*`, `TimeTracking.php:144-188`, `Automations.php:787-818`, `Activity.php:22` |
| A-02 | Medium | Not tamper-resistant: no guard against update or delete. Deleting a team erases its history (cascade). Deleting a user leaves anonymous lines (no actor-name snapshot). Rule-made lines do not record who triggered them. A business admin can shorten retention and so delete evidence | `Activity.php`, `2026_11_14_100000` |

About 90 project-level actions are already recorded with enumerated values (membership, visibility, closure, change control,
gates, money, retention changes), team-scoped and readable only per project. This is credited above.

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | Medium | The dashboard loads every project with all dated milestones (no limit); the search LIKE does not escape `%`/`_` | `DashboardController.php:43-55` |
| P-02 | Medium | `Project::people()` filters every team user through `canBeSeenBy` (Jetstream membership load, then one `project_members` query per user). It feeds computed properties recomputed on every Livewire request on the board and the Work list | `Project.php:86,124-126` |
| P-03 | Medium | Risk and issue reports and exports query per project | `Reporting.php:493-521` |
| P-04 | Low | Board and Work list load every task in a project with five or more relations on each render | `WorkList.php:74`, `ProjectBoard.php:68` |

### Code quality and CI
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| Q-01 | Medium | PHPStan not in CI; 11 level-5 errors | `ci.yml:13`, PHPStan run |
| Q-02 | Medium | Tests run only on SQLite; production is PostgreSQL. The suite needs more than 128 MB | `phpunit.xml`, run |
| Q-03 | Medium | The board re-implements `ProjectWork::updateTask` and has drifted from it (`completed_at` handling, self-assignment notices, which policy is checked) | `ProjectBoard.php:87-179`, `ProjectWork.php:67,88` |
| Q-04 | Low | No tests for `AiProjectPlannerService`, `ProjectSummary`, `ProjectTime`, `TeamMemberManager`; example tests remain | `tests/` |

### Operations
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| O-01 | High | The deploy runs CI on the dispatch ref and builds assets from `github.sha`, but the host does `git reset --hard origin/main`. A dispatch from another branch, or a merge landing mid-run, ships untested PHP with a mismatched manifest | `deploy.yml:88-98,228-241` |
| O-02 | Medium | No database dump before `migrate --force`; the rollback tar covers files (and SQLite), not PostgreSQL. The owner workflow (InfoDot `backups.yml` run then verify before each deploy) covers this by hand | `deploy.yml:14,171,321` |
| O-03 | Medium | `docs/deployment.md` is stale: it says no nightly backup, no scheduler probe, one scheduled command. It does not mention essential-only mode | `docs/deployment.md:37-40` |
| O-04 | Low | `LOG_STACK=single`, `LOG_LEVEL=debug` in `.env.example`; the log never rotates (host value unverified) | `.env.example:15-18` |
| O-05 | Low | `/ready` is unthrottled and writes the database cache on every hit | `ReadyController.php:36` |

## 4. Remediation plan (one PR per phase)

Each phase is one PR on `main`, merged on green CI with the owner's go-ahead, and deployed on its own on the owner's instruction:
never overlapping another Dot deploy, and only after InfoDot `backups.yml` (`mode=run`, then `mode=verify`) for `projects`.

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1** Data integrity and security | Account deletion that never destroys business data: owned projects pass to the business owner, and user foreign keys on business records become `nullOnDelete`, with a name snapshot (migration and regression test; owner to confirm the rule). Change-request self-approval off by default, as a business setting. Formula-safe time CSV. Secure cookie by default. Throttle on `/auth/ecosystem`. Private projects cannot be captured as business templates. Description length cap. Dependency updates, with composer and npm audit as CI gates. `security.txt` and `SECURITY.md`. Outbox rows removed on user deletion and given-up rows pruned | D-01, S-01..S-08, D-04 |
| **EA-2** Communication and scheduler reliability | `automations:sweep` added to the essential list. Overlap lock expiry of 10 minutes, and `schedule:clear-cache` in the deploy. Breaker skips no longer count attempts. Row claiming. An honest health signal: `/ready`, Guardian and `dot:cron-status` warn when Notify is not configured ("0 emails sent"), and the config comment is corrected. Milestone reminders only to current members who can see the project; `project_members` cleaned up on member removal. Bell opens its target, a separate refresh listener, polling. Timesheet notices keyed properly. Savepoint around the outbox insert. `mail-config.yml` (copy InfoDot's `MAIL_*` as on Files and Design), run only with the owner's OK, then one controlled test send | I-01..I-05, I-02, E-01, E-03..E-06 |
| **EA-3** Audit trail | Team-level `Activity::recordTeam` for membership, roles, invitations, timesheets, automation rules, resends, exports, SSO linking and prune runs. Actor-name snapshot and `triggered_by` on rule lines. Model guards against update and delete. Business history kept when a project is deleted. A minimum floor for activity retention (owner to confirm) | A-01, A-02 |
| **EA-4** Functional correctness | Closure check moved into the task service (every path), and the board uses `ProjectWork`. Atomic board moves and a conditional closure update. Drop-handler validation. AI planner: correct headers, caught errors, validated plan, `Http::fake` tests | F-01..F-04, Q-03 |
| **EA-5** Performance | Bounded dashboard with the next milestone only, LIKE escaping. One-query `people()`, memoised. Batched risk/issue reports. Bounded task lists. Measured before and after with `scripts/load-test.sh` on PostgreSQL | P-01..P-04 |
| **EA-6** UX and accessibility | Keyboard and click "Move to…" on board cards. Escape and outside-click on menus. A button for the team switcher. Loading states. Popover widths. A rendered pass, signed in on a local copy (desktop and 375 px, light and dark). axe on every page as a CI gate. Impeccable check before calling it done | X-01..X-03, U-01, U-02 |
| **EA-7** CI and operations | Deploy pinned to the tested `github.sha`, main-only, HEAD asserted before `artisan up`. `pg_dump` before `migrate` (abort on failure). PHPStan job (11 errors fixed). PostgreSQL test job. Memory limit in `phpunit.xml`. Daily log at `warning`. `/ready` throttle. Dependabot. `docs/deployment.md` rewritten | O-01..O-05, Q-01, Q-02, Q-04 |
| **EA-8** Independent re-score | Three fresh reviewers with no access to this plan re-score the merged code against the brief. Their findings are fixed and re-tested (including a check that no fix adds a lock or race, the Dot.Design EA-4 lesson). `EA_FINAL_REPORT.md` | all |

## 5. Owner items (not done by this audit)

1. **Decide the D-01 rule** before EA-1 merges: owned projects pass to the business owner (proposed), or account deletion is refused
   while the person owns projects in another business.
2. **Essential cron list:** confirm `automations:sweep` is added (it sends notifications, so it falls under the 2026-11-27 order).
   Decide whether `data:prune` (retention) and the app's own `projects:backup-database` stay paused.
3. **Mail:** confirm or approve copying InfoDot's `MAIL_*` to the Projects host `.env`, and a controlled test send to an address you
   choose.
4. **Integration secrets** (deferred by you on 2026-11-03): Notify pair, Files pair, Analytics pair. Until the Notify pair is set,
   no Projects notice is emailed.
5. **DNS:** DMARC beyond `p=none` with a reporting address; SPF `-all` when ready.
6. **Host `.env` check:** `SESSION_SECURE_COOKIE=true`, `APP_ENV=production`, `LOG_LEVEL`, `DOT_CRON_ESSENTIAL_ONLY` value.
7. **Uptime monitor** on `https://projects.infodot.co.za/ready`, and the **restore drill on the host** (R-34 readiness §6, still open).
8. **Branch protection** on `main` (require the "Quality gate" check).
9. **AI key and cost cap** (P10), only if you want the planner live; EA-4 fixes it either way.
