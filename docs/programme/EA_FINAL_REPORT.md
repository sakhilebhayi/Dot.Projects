# Enterprise readiness audit: final report (Dot.Projects)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, 2026-12-01).

This repository is public. Exploit detail is kept in the owner's private audit folder, and this report describes findings at the level of what
was wrong and what was done.

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0) | **6.0 / 10**, one Critical (account deletion cascading through business data) |
| Independent re-score (EA-8, `c02f28d`) | **7.0 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | The findings code can close are fixed and retested in the EA-8d PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |

No Critical is open. The reviewers found tenant isolation strong across routes and Livewire components, a well-built SSO flow, safe CSV/XLSX/PDF
export handling, and a deploy pipeline with a verified database dump before any change. The full suite also passed on a throwaway PostgreSQL
16 (704 passed). They found two Highs, both fixed in EA-8d: a time-entry page that built a task list from a client-controlled project id, and a
closure rule that ignored open work outside any milestone. A third High (form errors not announced to assistive technology) is also fixed.

**Why the target is not reached.**

1. **Scheduled protection is off by default (N-O1).** `DOT_CRON_ESSENTIAL_ONLY` defaults to true, which pauses the nightly database dump and
   the retention prune unless the host overrides it. The data page tells owners retention is on.
2. **Policy against code (N-S5, N-S6).** The privacy policy says deleting an account removes the data; the code anonymises and keeps time,
   comments, approvals and audit lines. Closing an owner's account purges the whole business with no warning, export or grace period. The policy
   also omits several processors and the audit trail's retention.
3. **Email depends on a forwarder (N-E3).** There is no mail channel of its own. With Dot.Notify unconfigured, email is silently dropped.
4. **Performance at scale is unmeasured on the host (N-P1, N-P2).** A cold cache for a 100-project business is about 2,000 queries, and boards
   and lists are unbounded.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #173 | Baseline 6.0, findings register, plan |
| EA-1 integrity and security | #174 | Account closure keeps business data; security hardening |
| EA-2 communication and scheduler | #185 | Reliable scheduling and an honest health signal |
| EA-3 audit trail | #188 | Business audit trail and log integrity |
| EA-4 functional correctness | #189 | Closure from every path, atomic transitions, AI planner |
| EA-5 performance | #190 | Bounded dashboard, constant-query people and reports |
| EA-6 UX and accessibility | #192 | Keyboard board moves, busy signal, axe gate in CI |
| EA-7 CI and operations | #193 | PostgreSQL CI job, deploy pinned to the tested commit, dump before migrate |
| EA-8a to EA-8c | #196, #195, #197 | Indexes and retention; closure, concurrency and notices; keyboard, focus and deploy safety |
| Deploy fixes and CI reuse | #198, #199, #201 | Focus return, older-host fallback, reuse a green CI run |
| EA-8d independent re-score and fixes | this PR | Re-score by three fresh reviewers; their fixable findings closed |

## 3. Final scorecard

Scores are the independent reviewers' scores on `c02f28d`. The EA-8d fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **7.6** | Security and operations | Global scopes fail closed, policies re-read the project, PKCE/nonce/RS256 SSO with replay protection, safe exports, enforced nonce CSP; deducted for one unscoped list on the time page, non-atomic change decisions, leftover approval rights, no audit on pay-rate changes, policy mismatch |
| Functional correctness | 15% | **6.5** | Functional | Conditional status updates and dependency-cycle protection; closure ignored open work outside milestones and empty milestones blocked it forever |
| UX/UI quality | 15% | **7.3** | UX and code | Coherent, restrained, no slop; clipped assignee on board cards, an empty-looking Gantt first screen, unexplained report figures |
| Accessibility | 10% | **7.0** | UX and code | axe clean on every state the reviewer opened, keyboard moves and focus return work; form errors not announced |
| Email and notifications | 10% | **6.0** | Functional | A solid outbox (idempotency keys, backoff, breaker); no mail channel of its own, no dedupe or digest, overdue milestones never reminded |
| Performance and scalability | 10% | **6.5** | Functional | Per-project pages flat from 3 to 300 tasks; cold-cache cost grows with project count; boards unbounded |
| Code quality and architecture | 10% | **7.0** | UX and code | PHPStan, Pint and audits clean; stale README and wiki; a placeholder test; 615 inline styles |
| Infrastructure and operations | 10% | **7.4** | Security and operations | Pinned manual deploy, verified pg_dump before `down`, locked crontab, restore workflow with a pre-restore dump; dumps stay on the host |
| **Weighted total** | 100% | **7.0** | | 6.0 at baseline |

## 4. Findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| N-S1 | High | A task list on the time page was built from a project id the client could set, not from the person's own projects | **Fixed**: it comes only from a project in the person's own list. Test added |
| N-F1 | High | A project with open work outside every milestone could be proposed for, and confirmed as, closed | **Fixed**: closure needs no open task anywhere. Tests added |
| N-A1 | High | Form errors had no alert role, no link to their field and no focus move | **Fixed** for every `pg-error` through one observer in `app.js`: role, `aria-invalid`, `aria-describedby`, and focus to the first field. Needs the CI accessibility sweep |
| N-F2 | Medium | An empty milestone could never complete, so the project could never close | **Fixed**: a milestone with no tasks neither blocks nor counts. Test added |
| N-F3 | Medium | Adding a task while closure waited for confirmation did not withdraw the proposal | **Fixed** in the task model, so every creation path (board, list, template, automation, palette) is covered. Test added |
| N-S2 | Medium | Two overlapping decisions on one change request could overturn a recorded rejection | **Fixed**: the decision is claimed with a conditional update; withdraw likewise. Test added |
| N-S3 | Medium | A removed or demoted member kept the right to answer pending automation approvals | **Fixed** at the service: the approver must still be able to change the project |
| N-S8 | Low | `WorkList` was the one component whose project was not locked | **Fixed** |
| N-C | Medium | README and wiki called the Gantt and time logging "not yet built" | **Fixed** in the wiki |
| N-S5, N-S6 | Medium | Owner account closure purges the business with no safeguard; the policy does not match the code | **Owner**: grace period and member warning, and the policy wording |
| N-O1 | Medium | The nightly dump and retention prune are paused by default | **Owner**: cron scope; confirm the host `.env` and `php artisan dot:cron-status` |
| N-S4 | Medium | Pay-rate and capacity changes, time-entry edits and document downloads leave no audit line | Open |
| N-F4 | Medium | No business time zone: a day is a UTC day, so a person in South Africa cannot log a day in the early hours | Open: needs a business time-zone setting |
| N-E1 to N-E3 | Medium | Overdue milestones are never reminded; no dedupe or digest; email silently dropped when Notify is unset | Open |
| N-P1 to N-P3 | Medium | Cold-cache cost per project; unbounded boards; the automation sweep | Open |
| N-U1 to N-U5, N-A2 to N-A6 | Low/Med | Card clipping, an empty-looking Gantt, report figures unexplained, no `h1` on the task page, an Escape key on a details element | Open: design work through the design skills |
| Low items | Low | CSP `unsafe-eval`, unencrypted sessions holding the id token, a withdraw permission wider than the requester, workflow pinning, and the rest in the reviewers' reports | Open |

## 5. Regression check

None of the EA-8d changes adds a lock or a long transaction. The change decision and withdraw claims are single conditional UPDATEs inside the
existing transaction. The closure check adds one indexed existence query and one grouped count. The task hook adds one primary-key read per created
task. The full suite (721 tests), PHPStan (zero), Pint and the front-end build pass. The error-annotation observer is browser code with no PHPUnit
coverage; the CI accessibility sweep exercises it.

## 6. What the owner needs to do

1. Confirm the host `.env` and run `php artisan dot:cron-status`: decide whether the nightly dump and the retention prune may run, and copy dumps off the host.
2. Decide the account-closure rule for an owner (grace period, member warning, export) and fix the policy wording to match what the code does.
3. Set the Dot.Notify secrets, or accept that email is not sent.
4. Decide the business time zone and the overdue-milestone reminder rule.
5. Run a screen-reader pass on the board and the time page.
