# Architecture Decision Records

Each record captures one decision: the context that forced it, what was chosen, the
alternatives that lost and why, and what the choice costs.

The format is Michael Nygard's original ADR, extended with the "considered options" section
from [MADR](https://adr.github.io/madr/).

A decision that was later revised is not deleted. It is marked as superseded and links to
the record that replaced it, so the history of how the design got here stays readable. A
decision withdrawn without a replacement is marked as deprecated.

Records 0001–0009 were written retroactively, in September 2026, from the code, the git
history and working notes. Their "Alternatives considered" sections list only the options
that were actually weighed — as the history, the notes or the author's own account show.

Records 0010–0014 were written the same way, in October 2026.

Dates come from git history, and every record links the pull request that implemented it.
New records follow [the template](template.md), one decision each, and are written or
updated in the same pull request as the code. "Alternatives considered" lists only the
options that were really weighed. A new record gets a row in the table below.

A later change to a fact of an accepted record, which leaves its decision standing, is a
dated note in place: *Extended on 2026-10-27, in #103: …* or *Withdrawn on 2026-10-08, in
#82: …*. A changed decision is a new record that supersedes the old one.

Statuses:

- **proposed** — written down, not implemented yet
- **accepted** — in force, matches the code
- **deprecated** — withdrawn, nothing replaced it
- **superseded** — replaced by the linked record

| # | Decision | Status | Date |
|---|---|---|---|
| [0001](0001-feature-based-modular-monolith.md) | Organise the code as a feature-based modular monolith | accepted | 2026-02-27 |
| [0002](0002-authentication-inside-the-application.md) | Build authentication inside the application instead of using an identity provider | accepted | 2026-03-03 |
| [0003](0003-jwt-signed-with-hs256.md) | Sign access tokens with HS256 and a shared secret | superseded by [0035](0035-access-tokens-signed-with-rs256.md) | 2026-03-03 |
| [0004](0004-access-token-in-httponly-cookie.md) | Carry the access token in an HttpOnly cookie, not the `Authorization` header | accepted | 2026-03-03 |
| [0005](0005-revocable-sessions.md) | Make sessions revocable: short access tokens, rotating refresh tokens, a logout blocklist | accepted | 2026-03-24 |
| [0006](0006-errors-rendered-by-exception-subscriber.md) | Render API errors in a `kernel.exception` subscriber | superseded by [0007](0007-exception-mapping-and-error-normalizer.md) | 2026-03-26 |
| [0007](0007-exception-mapping-and-error-normalizer.md) | Declare how each exception is answered in configuration, and render errors with a normalizer | accepted | 2026-09-21 |
| [0008](0008-json-api-responses-plain-json-requests.md) | Follow JSON:API for responses and query parameters, keep request bodies plain JSON | accepted | 2026-09-23 |
| [0009](0009-production-logging.md) | Log in production per request: buffer quietly, write on failure, tag every record | accepted | 2026-09-23 |
| [0010](0010-task-identity-uuidv7.md) | Give a task its identity in the application: a UUIDv7 from `TaskIdGenerator` | accepted | 2026-04-06 |
| [0011](0011-foreign-task-answers-404.md) | Answer someone else's task exactly like a missing one: `404` | accepted | 2026-09-30 |
| [0012](0012-synchronous-audit-log-one-transaction.md) | Write the audit log synchronously, in the same transaction as the change — one flush per use case | accepted | 2026-04-07 |
| [0013](0013-task-search-postgresql-full-text.md) | Search tasks with PostgreSQL full-text search over a stored, generated `tsvector` | accepted | 2026-03-27 |
| [0014](0014-task-status-changed-as-part-of-an-update.md) | Change the task status as part of an update, with its invariant kept in the entity | superseded by [0015](0015-task-lifecycle-as-explicit-transitions.md) | 2026-04-02 |
| [0015](0015-task-lifecycle-as-explicit-transitions.md) | Move a task through its lifecycle with explicit transitions, guarded by the entity | accepted | 2026-10-01 |
| [0016](0016-blocked-is-a-status-of-work-in-progress.md) | A blocked task is a status of work in progress, reached and left only from `in_progress` | accepted | 2026-10-03 |
| [0017](0017-audit-log-as-its-own-module.md) | The audit log is a module of its own, and names the actor by id | accepted | 2026-10-04 |
| [0018](0018-modules-meet-through-contracts.md) | Modules meet through contracts, ids and events | accepted | 2026-10-04 |
| [0019](0019-workspaces-members-and-roles.md) | Work is shared in workspaces: members, three roles, at least one owner | accepted | 2026-10-04 |
| [0020](0020-a-task-belongs-to-a-workspace.md) | A task belongs to a workspace, and membership decides who reaches it | accepted | 2026-10-06 |
| [0021](0021-a-task-has-an-assignee-who-can-work.md) | A task has one assignee, and only someone who can work in its workspace | accepted | 2026-10-07 |
| [0022](0022-code-asks-for-a-permission.md) | Code asks for a permission; a role is a named set of them | accepted | 2026-10-08 |
| [0023](0023-facts-announced-after-the-commit.md) | A module announces a fact to the others after its transaction has committed | accepted, superseded in part by [0040](0040-a-fact-is-written-to-the-outbox-in-the-transaction-of-its-change.md) | 2026-10-10 |
| [0024](0024-the-assignee-is-told-by-email-from-the-worker.md) | The assignee is told by email, from the worker, about the task as it is when the email leaves | accepted | 2026-10-11 |
| [0025](0025-refresh-token-families-and-reuse-detection.md) | A sign-in is a family of refresh tokens; a spent token presented again revokes it | accepted | 2026-10-13 |
| [0026](0026-new-passwords-checked-against-known-breaches.md) | A new password is checked against known breaches, and the check never blocks a sign-up | accepted | 2026-10-13 |
| [0027](0027-the-access-token-names-the-user-by-id.md) | The access token names the user by id, not by email | accepted | 2026-10-13 |
| [0028](0028-tasks-filtered-by-assignee-an-id-me-or-none.md) | Tasks are filtered by assignee with one parameter: a user id, `me` or `none` | accepted | 2026-10-13 |
| [0029](0029-an-empty-query-parameter-is-refused.md) | An empty query parameter is refused, not read as absent | accepted | 2026-10-13 |
| [0030](0030-a-task-in-review-goes-back-to-work.md) | A task in review can be sent back to work, without a reason of its own | accepted | 2026-10-27 |
| [0031](0031-billing-on-stripe-by-plan-tiers.md) | A workspace pays on Stripe for a plan sized by its members; Stripe decides the status, the application derives access | accepted | 2026-10-29 |
| [0032](0032-a-workspace-buys-a-plan-through-stripe-checkout.md) | A workspace buys a plan through Stripe Checkout, as its own Stripe customer, and Stripe is asked before a page opens | accepted | 2026-11-09 |
| [0033](0033-a-workspace-has-one-open-checkout-page.md) | A workspace has one open Checkout page: a new one closes the others, and a paid one answers 409 | accepted | 2026-11-11 |
| [0034](0034-meetings-run-in-a-separate-go-service.md) | Meetings run in a separate Go service, Meet, behind the same origin | accepted | 2026-11-16 |
| [0035](0035-access-tokens-signed-with-rs256.md) | Access tokens are signed with RS256, so that Meet can verify them without minting them | accepted | 2026-11-14 |
| [0036](0036-meet-asks-the-monolith-for-permissions-and-limits.md) | Meet asks the monolith, on an internal endpoint, what a user may do and what the plan allows | accepted | 2026-11-16 |
| [0037](0037-a-stripe-webhook-is-a-signal-to-fetch-the-subscription-again.md) | A Stripe webhook is a signal: one consumer fetches the subscription again and is the only one to write it | accepted, superseded in part by [0038](0038-a-payer-keeps-its-subscriptions-and-the-rule-of-one.md) | 2026-11-16 |
| [0038](0038-a-payer-keeps-its-subscriptions-and-the-rule-of-one.md) | A payer is the aggregate of its subscriptions: it syncs them from Stripe and keeps the rule of one | accepted | 2026-11-18 |
| [0039](0039-a-review-bot-reviews-against-the-rules-and-claude-triages-its-findings.md) | A review bot reviews against the project's rules, without the session, and Claude triages its findings | accepted | 2026-11-26 |
| [0040](0040-a-fact-is-written-to-the-outbox-in-the-transaction-of-its-change.md) | A fact is written to the outbox in the transaction of its change, and a relay takes it to the queue | accepted | 2026-11-29 |
| [0041](0041-transcripts-run-in-a-separate-python-service.md) | Transcripts of meetings run in a separate Python service, Transcript, behind the same origin | accepted | 2026-12-23 |
| [0042](0042-transcript-asks-the-meeting-access-endpoint-with-its-own-token.md) | Transcript asks the internal meeting-access endpoint, with a service token of its own | accepted | 2026-12-01 |
| [0043](0043-the-services-keep-a-members-access-for-minutes-instead-of-asking-on-every-request.md) | Meet and Transcript keep a member's access for minutes, instead of asking the monolith on every request | proposed | |
| [0044](0044-a-change-of-access-is-announced-to-the-services-as-a-signal-to-forget.md) | A change of a member's access is announced to the services as a signal to forget what they keep | proposed | |
| [0045](0045-the-meeting-access-endpoint-is-asked-with-the-members-access-token.md) | The meeting-access endpoint is asked with the member's access token, so that a token logged out is refused | proposed | |
| [0046](0046-a-signal-for-the-services-leaves-as-json-under-a-type-name-of-ours.md) | A signal for the services leaves the monolith as JSON under a type name of ours, on a fanout exchange, and its fields are only added | accepted | 2026-12-06 |
| [0047](0047-a-fact-the-worker-handles-is-recorded-in-the-inbox-so-a-second-delivery-sends-nothing.md) | A fact the worker handles is recorded in the inbox of its transport, so a second delivery sends nothing | accepted | 2026-12-11 |
| [0048](0048-a-fact-carries-the-id-of-the-request-it-came-from-into-the-workers-logs.md) | A fact carries the id of the request it came from, so the worker's logs lead back to the request | accepted | 2026-12-11 |
| [0049](0049-facts-and-signals-are-typed-and-routed-by-their-kind-and-the-event-bus-refuses-the-rest.md) | Facts and signals are typed and routed by their kind, and the event bus refuses anything else or anything without a transport | accepted | 2026-12-11 |
| [0050](0050-an-internal-endpoints-answers-have-samples-the-services-fakes-answer-with.md) | An internal endpoint's answers have a schema and samples in `docs/messages`, and the services' fakes answer only with them | accepted | 2026-12-12 |
| [0051](0051-a-mutant-that-survives-on-a-changed-line-is-killed-by-a-test-or-answered.md) | A mutant that survives on a changed line is killed by a test or answered, as a finding of the review | accepted | 2026-12-13 |
| [0052](0052-the-mutation-score-of-main-is-published-from-a-full-run-after-each-merge.md) | The mutation score of `main` is published as a badge, from a run over the whole code after each merge | accepted | 2026-12-13 |
| [0053](0053-a-pull-request-is-audited-only-when-it-changes-the-dependencies.md) | A pull request is audited only when it changes the dependencies, and Dependabot brings the fix every day | accepted | 2026-12-21 |
| [0054](0054-one-s3-storage-serves-the-platform-from-the-monoliths-compose.md) | One S3 storage serves the whole platform, run by the monolith's compose, with a bucket for each kind of file | accepted | 2026-12-23 |
| [0055](0055-a-person-joins-a-workspace-by-accepting-an-invitation-sent-to-their-email.md) | A person joins a workspace by accepting an invitation sent to their email | accepted | 2026-12-26 |
| [0056](0056-an-invitation-holds-a-place-in-the-plan-until-it-ends.md) | An invitation holds a place in the plan until it ends | accepted | 2026-12-26 |
| [0057](0057-the-worker-creates-an-invitations-link-as-it-sends-the-email.md) | The worker creates an invitation's link as it sends the email, and only its hash is kept | accepted | 2026-12-26 |
| [0058](0058-a-user-has-a-name-teammates-see-it-and-only-owners-see-the-email.md) | A user has a name: teammates see it, and only owners see the email | accepted | 2026-12-25 |
| [0059](0059-emails-are-limited-for-people-who-do-not-answer-not-invitations.md) | Emails are limited for people who do not answer, not invitations | accepted | 2026-12-26 |
| [0060](0060-a-waiting-invitation-is-reminded-of-once-and-its-sender-hears-once-a-day.md) | A waiting invitation is reminded of once, and its sender hears once a day of those that failed | proposed | |
| [0061](0061-a-forgotten-password-is-replaced-through-a-link-sent-to-the-users-email.md) | A forgotten password is replaced through a link sent to the user's email | accepted | 2026-12-26 |
| [0062](0062-a-task-keeps-a-reference-to-the-words-it-came-from-never-the-words.md) | A task keeps a reference to the words it came from, never the words | accepted | 2026-12-30 |
