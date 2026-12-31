# php-workspace-service

![CI](https://github.com/NikitaSomik/php-workspace-service/actions/workflows/ci.yml/badge.svg)
![PHP](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)
![Symfony](https://img.shields.io/badge/Symfony-8.2-000000?logo=symfony&logoColor=white)
![PHPStan](https://img.shields.io/badge/PHPStan-level%2010-brightgreen)
[![Mutation score](https://img.shields.io/endpoint?style=flat&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2FNikitaSomik%2Fphp-workspace-service%2Fmain)](https://dashboard.stryker-mutator.io/reports/github.com/NikitaSomik/php-workspace-service/main)

The core service of a team workspace platform, built as a modular Symfony monolith. The
domain is small on purpose: the project is about the decisions behind it. Each one is
written down with the alternatives that lost and what the choice costs, and the ones that
were later revised are kept.

## What the application does

A workspace platform for small teams: people share tasks in workspaces, each with a role.

The rules it enforces now:

- **A task belongs to a workspace.** Its members see it, a viewer only reads it, and
  nobody else can read it, change it, or learn that it exists
  ([0020](docs/adr/0020-a-task-belongs-to-a-workspace.md),
  [0011](docs/adr/0011-foreign-task-answers-404.md)).
- **A role is a set of permissions.** An owner manages the workspace, works on tasks,
  deletes them and pays for the plan; a member works on them; both may host a meeting; a viewer reads. Code asks for the permission,
  never for the role, and someone outside the workspace simply has none; a workspace's
  answer lists what its reader may do ([0022](docs/adr/0022-code-asks-for-a-permission.md)).
- **A task is held by someone who can work on it.** It is assigned to an owner or a
  member, never to a viewer, and whoever leaves, is removed or becomes a viewer is taken
  off their unfinished tasks; work is handed over to someone else in one request
  ([0021](docs/adr/0021-a-task-has-an-assignee-who-can-work.md)).
- **Work moves forward, and goes back only from review:** to do → in progress → in review →
  completed. Finished work stays finished — a completed or cancelled task cannot be
  reopened ([0015](docs/adr/0015-task-lifecycle-as-explicit-transitions.md)).
- **Review can send work back.** A task in review that needs more work returns to in
  progress, with the same assignee, and goes to review again when it is ready
  ([0030](docs/adr/0030-a-task-in-review-goes-back-to-work.md)).
- **Cancelling takes an explanation.** A task cannot be dropped silently; the reason stays
  with it.
- **Stuck work is visible.** A task in progress can be blocked, with a reason, and it does
  not move forward until it is unblocked
  ([0016](docs/adr/0016-blocked-is-a-status-of-work-in-progress.md)).
- **Every change leaves a record:** who changed what, from which value to which, and when
  the status moved. The record is written together with the change, so it cannot be
  missing ([0012](docs/adr/0012-synchronous-audit-log-one-transaction.md)).
- **A task is found by what it says.** Search covers the title and the description and
  puts the best match first ([0013](docs/adr/0013-task-search-postgresql-full-text.md)).
- **A task remembers the words it came from.** One created from the transcript of a meeting
  keeps which meeting it was, who spoke and when, never the words themselves, and the tasks
  of a meeting can be listed
  ([0062](docs/adr/0062-a-task-keeps-a-reference-to-the-words-it-came-from-never-the-words.md)).
- **A session can be ended.** Logging out ends the session of that device, and a new
  password ends those the user has on every device, within 15 minutes at most; only a
  sign-in with the old password in the very moment of the change may keep its session
  ([0005](docs/adr/0005-revocable-sessions.md),
  [0025](docs/adr/0025-refresh-token-families-and-reuse-detection.md),
  [0061](docs/adr/0061-a-forgotten-password-is-replaced-through-a-link-sent-to-the-users-email.md)).
- **A forgotten password is replaced through the user's mailbox.** A link lives for an hour
  and works once, the answer never tells whether an email has an account, and the user signs
  in with the new password themselves
  ([0061](docs/adr/0061-a-forgotten-password-is-replaced-through-a-link-sent-to-the-users-email.md)).

- **Whoever gets a task hears about it.** The assignee is told by email, shortly after,
  who assigned it and where it is, unless they assigned it themselves — and not if by then
  the task is gone, held by someone else, or out of their reach
  ([0024](docs/adr/0024-the-assignee-is-told-by-email-from-the-worker.md)).
  The announcement is written with the assignment and leaves only if it commits, so a
  broker that is down a moment later loses nothing: the relay keeps trying for about an
  hour, after which the announcement waits in `failed` to be sent on by hand
  ([0040](docs/adr/0040-a-fact-is-written-to-the-outbox-in-the-transaction-of-its-change.md)).
  A fact delivered twice sends one email, unless the worker dies between sending it and
  committing: the worker records each fact of `async` it handles in the inbox, in the
  transaction of its handler
  ([0047](docs/adr/0047-a-fact-the-worker-handles-is-recorded-in-the-inbox-so-a-second-delivery-sends-nothing.md)).
  The worker's log records of a fact carry the id of the request it came from, the one
  returned in `X-Request-Id`, and the worker logs whether it sent the email or why not
  ([0048](docs/adr/0048-a-fact-carries-the-id-of-the-request-it-came-from-into-the-workers-logs.md)).
- **A message goes where its kind says, or nowhere.** A fact published for the worker
  implements `Fact` and goes to `async`, a signal implements `Signal` and goes to
  `access_signals`; the event bus refuses anything else, and a message without a transport
  fails instead of vanishing
  ([0049](docs/adr/0049-facts-and-signals-are-typed-and-routed-by-their-kind-and-the-event-bus-refuses-the-rest.md)).
- **A change of a member's access is announced to Meet and Transcript.** Removing a member,
  a member leaving, a change of role and a logout with a live access token each publish a
  signal, written with the change and relayed like any fact, to the fanout exchange
  `access_signals`; it names the member and the workspace, or the token, and never the
  permissions. Its type name, JSON body and schema are in [docs/messages](docs/messages).
  The services forget what they keep on it once their consumers of it are built
  ([0044](docs/adr/0044-a-change-of-access-is-announced-to-the-services-as-a-signal-to-forget.md),
  [0045](docs/adr/0045-the-meeting-access-endpoint-is-asked-with-the-members-access-token.md),
  [0046](docs/adr/0046-a-signal-for-the-services-leaves-as-json-under-a-type-name-of-ours.md)).
- **People work together in workspaces.** A workspace has owners, members and viewers,
  always at least one owner, and every user starts with a personal one
  ([0019](docs/adr/0019-workspaces-members-and-roles.md)). Members see each other's names,
  and only owners see the others' emails ([0058](docs/adr/0058-a-user-has-a-name-teammates-see-it-and-only-owners-see-the-email.md)).
- **People join by invitation.** An owner invites an email, registered or not; the person
  joins with the link from the email and an account with that email, within 7 days
  ([0055](docs/adr/0055-a-person-joins-a-workspace-by-accepting-an-invitation-sent-to-their-email.md)).
  An invitation holds a place in the plan while it waits
  ([0056](docs/adr/0056-an-invitation-holds-a-place-in-the-plan-until-it-ends.md)),
  and its link is kept only as a hash
  ([0057](docs/adr/0057-the-worker-creates-an-invitations-link-as-it-sends-the-email.md)).
  Once it has ended it is kept for 30 more days: `app:workspace:purge-ended-invitations`
  deletes it, run by hand until it is on a schedule.
- **Emails are limited for people who do not accept, not invitations.** An email gets at most
  4 messages from one workspace until 7 days pass without one, and a user with 100
  invitations of the last 24 hours not accepted waits before sending another, though may send
  one of those again; both answer `429` with `Retry-After`
  ([0059](docs/adr/0059-emails-are-limited-for-people-who-do-not-answer-not-invitations.md)).
- **An owner buys a plan on Stripe's page.** The API answers `201` with the address of a
  Stripe Checkout page; a workspace that already has a subscription gets `409`
  `already_subscribed`, and when Stripe does not answer the client gets `503`
  `payment_provider_unavailable` with `Retry-After`. The plan changes only once Stripe
  reports the payment ([0032](docs/adr/0032-a-workspace-buys-a-plan-through-stripe-checkout.md),
  [0031](docs/adr/0031-billing-on-stripe-by-plan-tiers.md)). A new page closes the
  workspace's other open ones, so a page left open in another tab can no longer be paid
  ([0033](docs/adr/0033-a-workspace-has-one-open-checkout-page.md)).
- **The plan follows Stripe, not the event.** Every webhook makes the application ask
  Stripe for the subscription again, one event at a time, so a late or repeated event
  cannot roll the plan back; a plan counts once it is paid, and every member sees it at
  `GET /workspaces/{id}/billing` ([0037](docs/adr/0037-a-stripe-webhook-is-a-signal-to-fetch-the-subscription-again.md)).

What comes next ([roadmap](docs/roadmap.md)): review by someone other than the assignee
and a limit on work in progress; then deadlines with consequences.

## Where to look

| Question | Answer | Record |
|---|---|---|
| How is the code organised? | Modules that own their slice end to end and register themselves | [0001](docs/adr/0001-feature-based-modular-monolith.md) |
| How does a browser stay logged in? | Short access token and rotating refresh token, both in HttpOnly cookies; logout revokes the session | [0004](docs/adr/0004-access-token-in-httponly-cookie.md), [0005](docs/adr/0005-revocable-sessions.md) |
| Who can check an access token? | Anyone with the public key can verify its signature, not whether it was logged out; only the monolith holds the private key that signs it (RS256) | [0035](docs/adr/0035-access-tokens-signed-with-rs256.md) |
| Where do video meetings run? | In Meet, a Go service of its own behind the same nginx: `/api/v1/meetings` goes to it with the browser's cookie; it verifies the token itself and asks the monolith, on an endpoint nginx keeps inside, what the member may do and what the plan allows, and keeps the answer for minutes; forgetting it when the monolith signals a change is planned | [0034](docs/adr/0034-meetings-run-in-a-separate-go-service.md), [0036](docs/adr/0036-meet-asks-the-monolith-for-permissions-and-limits.md), [0043](docs/adr/0043-the-services-keep-a-members-access-for-minutes-instead-of-asking-on-every-request.md), [0044](docs/adr/0044-a-change-of-access-is-announced-to-the-services-as-a-signal-to-forget.md) |
| Where are meetings transcribed? | In Transcript, a Python service of its own behind the same nginx, which sends it `/api/v1/meetings/{id}/transcript`; Meet hands it the recording of a meeting whose creator chose one; it asks the same internal endpoint as Meet, with a token of its own | [0041](docs/adr/0041-transcripts-run-in-a-separate-python-service.md), [0042](docs/adr/0042-transcript-asks-the-meeting-access-endpoint-with-its-own-token.md) |
| Where are files kept? | In one S3 storage for the whole platform, which this repository's compose runs, with a bucket for each kind of file; the first is for the recordings of meetings, on their way from Meet to Transcript, which deletes them once their transcription is done or has failed; a bucket is not versioned | [0054](docs/adr/0054-one-s3-storage-serves-the-platform-from-the-monoliths-compose.md) |
| What leaves the monolith for Meet and Transcript? | Three signals to forget a member's access or a logged-out token, as JSON under our own type names, on the fanout exchange `access_signals`; their schemas and samples are in [docs/messages](docs/messages), and their fields are only added; the answers of the meeting-access endpoint have samples there too, which the services' fakes are to answer with | [0044](docs/adr/0044-a-change-of-access-is-announced-to-the-services-as-a-signal-to-forget.md), [0045](docs/adr/0045-the-meeting-access-endpoint-is-asked-with-the-members-access-token.md), [0046](docs/adr/0046-a-signal-for-the-services-leaves-as-json-under-a-type-name-of-ours.md), [0050](docs/adr/0050-an-internal-endpoints-answers-have-samples-the-services-fakes-answer-with.md) |
| How does a failure reach the client? | Exceptions mapped to statuses in configuration, rendered by a serializer normalizer — after a first design that did not hold | [0006](docs/adr/0006-errors-rendered-by-exception-subscriber.md) → [0007](docs/adr/0007-exception-mapping-and-error-normalizer.md) |
| How far does the API follow JSON:API? | Responses and query parameters do, request bodies stay plain JSON — full compliance was built on a branch and measured | [0008](docs/adr/0008-json-api-responses-plain-json-requests.md) |
| What is logged? | Per request: buffered quietly, written on failure, tagged with request and user ids | [0009](docs/adr/0009-production-logging.md) |
| What may modules know about each other? | A module's `Contract/` namespace, ids instead of entities, events to break a cycle — checked by Deptrac | [0018](docs/adr/0018-modules-meet-through-contracts.md) |
| Who reaches a task? | The members of its workspace; a viewer only reads; anyone else gets `404`, exactly like for a missing task | [0020](docs/adr/0020-a-task-belongs-to-a-workspace.md), [0011](docs/adr/0011-foreign-task-answers-404.md) |
| Who may do what? | A role is a set of permissions, kept in one table in code; roles stored in a database were weighed | [0022](docs/adr/0022-code-asks-for-a-permission.md) |
| Can the audit log disagree with the data? | No: it is written in the same transaction, one flush per use case | [0012](docs/adr/0012-synchronous-audit-log-one-transaction.md) |
| Why a stored `tsvector` column for search? | Because results are ranked — measured against an expression index on a million tasks | [0013](docs/adr/0013-task-search-postgresql-full-text.md) |
| Who decides which status may follow which? | The `Task` entity; Symfony Workflow was built on a branch and compared | [0014](docs/adr/0014-task-status-changed-as-part-of-an-update.md) → [0015](docs/adr/0015-task-lifecycle-as-explicit-transitions.md) |
| Is a blocked task a status or a flag? | A status of work in progress, as most teams use it; Jira's flag and task links were weighed | [0016](docs/adr/0016-blocked-is-a-status-of-work-in-progress.md) |

All records: [docs/adr](docs/adr/README.md). C4 diagrams of the system context, the containers
and the modules, the authentication flow and a task transition: [docs/architecture.md](docs/architecture.md).

## Modules

```mermaid
flowchart LR
    Task -->|contract only| Auth
    Task -->|contract only| Workspace
    Task -->|writes and reads its history| AuditLog
    Workspace -->|contract only| Auth
    Workspace -->|writes its history| AuditLog
    Notification -->|contract only| Task
    Notification -->|contract only| Auth
    Notification -->|contract only| Workspace
    Billing -->|contract only| Workspace
    Billing -->|contract only| Auth
```

An arrow reads "depends on". Every module also uses `Shared`, which depends on none. `Auth` — registration, login, refresh, logout. `Task` — tasks, their lifecycle, search and
history. `Workspace` — who works together and in which role. `AuditLog` — who changed what; modules write to it, and it knows none of them
([0017](docs/adr/0017-audit-log-as-its-own-module.md)). `Notification` — tells people what
happened to their work, from the worker; nothing depends on it
([0024](docs/adr/0024-the-assignee-is-told-by-email-from-the-worker.md)). `Billing` — plans,
their limits and buying them on Stripe; it answers `Workspace`'s question of what a plan
allows ([0031](docs/adr/0031-billing-on-stripe-by-plan-tiers.md)). `Shared` — technical code every
module uses: error rendering, JSON:API responses.

## Task lifecycle

```mermaid
stateDiagram-v2
    [*] --> todo
    todo --> in_progress: start
    in_progress --> in_review: submit-for-review
    in_progress --> blocked: block
    blocked --> in_progress: unblock
    in_review --> completed: complete
    in_review --> in_progress: request-changes
    todo --> cancelled: cancel
    in_progress --> cancelled: cancel
    blocked --> cancelled: cancel
    in_review --> cancelled: cancel
    completed --> [*]
    cancelled --> [*]
```

`completed` and `cancelled` are final: nothing leads out of them, and the circle at the
bottom marks the end of a task's life, not a status. A transition is its own endpoint
(`POST /api/v1/tasks/{id}/start`), a refused one answers `409`, and each one writes the
status history and the audit log in one transaction.

## Deliberately not built

| What | Why not | What would change that |
|---|---|---|
| API Platform | It brings its own architecture — state providers and processors in place of the use-case services, specifications and module boundaries this project is built around ([0008](docs/adr/0008-json-api-responses-plain-json-requests.md)) | Many resources with little behaviour of their own, where CRUD generated from the model is the point |
| An identity provider (Keycloak, Auth0, SSO) | Deferred, not rejected: this stage is about building the mechanism ([0002](docs/adr/0002-authentication-inside-the-application.md)) | SSO, MFA, or third-party applications acting on a user's behalf |
| Full JSON:API compliance | About 450 lines of custom infrastructure around Symfony's standard tools, for a CRUD model the project is moving away from; kept on `feature/api-json-api-compliance` | A client that consumes JSON:API generically, through a JSON:API library |
| Symfony Workflow | Same amount of code, but the entity can no longer protect its own status; kept on `feature/task-lifecycle-workflow` | Several transition rules contributed by different modules |
| A search engine | Two columns of one table; measured on a million tasks, PostgreSQL answers in milliseconds for an ordinary user ([0013](docs/adr/0013-task-search-postgresql-full-text.md)) | Typo tolerance, or ranking that outgrows its ceiling — about 300 ms for 29,000 matches |
| Writing the audit log, or keeping data consistent, through the queue | The queue is for side effects that are slow or call another system. The audit log and the rules that keep data consistent, such as taking tasks off a member who left, run in the request's transaction ([0012](docs/adr/0012-synchronous-audit-log-one-transaction.md)) | A rule that may hold a few seconds later without anyone noticing |
| CQRS, a separate read store, event sourcing | One model serves both sides without strain: lists are specifications over the entity, and the one read that needed tuning, search, was solved with an index and a measurement | A read the entity cannot serve, such as a board with counts per status |
| Microservices | One deployable keeps a change and its audit record in one transaction ([0012](docs/adr/0012-synchronous-audit-log-one-transaction.md)) and needs no network between modules | A module with its own scaling or release cadence |
| `Application/Domain/Infrastructure` layers inside a module | Modules are cut by feature, and each owns its slice end to end ([0001](docs/adr/0001-feature-based-modular-monolith.md)) | — |

## Quality gates

Every pull request that changes code runs, against a real PostgreSQL:

- PHP-CS-Fixer and PHPStan level 10
- Deptrac — the allowed dependencies between modules, declared in `deptrac.php`
- `lint:container` for the development and production containers
- migrations, then `doctrine:schema:validate`
- PHPUnit — application tests through HTTP, unit tests for the domain rules
- Infection on the lines the pull request changed: each mutant that survives is annotated on
  the pull request, and with those no test covers is killed by a test or answered in its
  report, not a gate
  ([0051](docs/adr/0051-a-mutant-that-survives-on-a-changed-line-is-killed-by-a-test-or-answered.md))

CodeRabbit then reviews it against `CLAUDE.md`, the ADRs and the glossary, without the
session that wrote it, and each finding is fixed, declined with a reason or left for the
maintainer ([0039](docs/adr/0039-a-review-bot-reviews-against-the-rules-and-claude-triages-its-findings.md)).

After each merge that changes code, Infection runs over all of `src` on `main`, leaving out
the mutants no test can kill, and the badge above shows its mutation score, linked to the
report; the score is not a gate
([0052](docs/adr/0052-the-mutation-score-of-main-is-published-from-a-full-run-after-each-merge.md)).

## Stack

PHP 8.5 · Symfony 8.2 · Doctrine ORM · PostgreSQL 18 · Redis · RabbitMQ · RustFS (S3) · Mailpit · Docker Compose

## Quick start

```sh
make build
make up
docker compose exec app php bin/console lexik:jwt:generate-keypair
make migrate
```

The third line writes the key pair that signs and verifies access tokens to `config/jwt/`,
which git ignores ([0035](docs/adr/0035-access-tokens-signed-with-rs256.md)).

The OpenAPI description is in [docs/openapi.json](docs/openapi.json); `make generate-openapi`
regenerates it. The application tests check the answers it gives a schema for against it.

### With meetings and transcripts

Video meetings run in [go-meet-service](https://github.com/NikitaSomik/go-meet-service),
which describes how Meet, its database and LiveKit run. The two stacks meet on this one's
network, `workspace-network`: nginx sends `/api/v1/meetings` to the `meet` container there
and everything else to PHP ([0034](docs/adr/0034-meetings-run-in-a-separate-go-service.md)).
Transcripts run in [py-transcript-service](https://github.com/NikitaSomik/py-transcript-service),
which joins the same network: nginx sends `/api/v1/meetings/{id}/transcript` to its
`transcript` container ([0041](docs/adr/0041-transcripts-run-in-a-separate-python-service.md)).
`/internal` answers `404` on the published port; Meet and Transcript reach it on port 8080 of
nginx, which only the containers see ([0036](docs/adr/0036-meet-asks-the-monolith-for-permissions-and-limits.md)).

Start this stack first, then Transcript's and Meet's from their repositories, checked out
beside this one, each with `make up-with-monolith` as its README says. Meet's service token
goes to `.env.local` here, and the same value to Meet's:

```sh
echo "MEET_SERVICE_TOKEN=$(openssl rand -hex 32)" >> .env.local
```

Transcript has a token of its own, never Meet's, and the same value goes to Transcript's
`.env.local` ([0042](docs/adr/0042-transcript-asks-the-meeting-access-endpoint-with-its-own-token.md)):

```sh
echo "TRANSCRIPT_SERVICE_TOKEN=$(openssl rand -hex 32)" >> .env.local
```

Without Meet, `/api/v1/meetings` answers `502`, and so do transcripts without Transcript. Stop
both first: this stack's network cannot be removed while they are on it.

Mail sent in development goes to Mailpit and never leaves the machine: read it at
<http://127.0.0.1:8025>.

Messages for background work go to RabbitMQ (<http://127.0.0.1:15672>, `guest` / `guest`) and
are handled by the `worker` container. A fact first waits in the outbox, a PostgreSQL table,
until `worker-outbox` relays it to RabbitMQ ([how it works](docs/outbox.md)). A message that
still fails after its retries is kept in PostgreSQL: `make queue-failed` lists them,
`make queue-stats` counts what is waiting. The worker and the relay run the code they
started with, so `make restart-worker` after changing a handler or a fact's class.

Stripe's events are handled by `worker-stripe-events`, which starts only with the `billing`
profile, since nothing reaches it without `stripe listen`. Set the profile in the shell before
`make up` and keep it for `make down`, so that both see the worker:

```sh
export COMPOSE_PROFILES=billing
```

Without it, a webhook still answers, but the subscription's id waits in the `stripe_events`
queue and the workspace's plan does not change until the worker starts
([0037](docs/adr/0037-a-stripe-webhook-is-a-signal-to-fetch-the-subscription-again.md)). A worker
left over from a start with the profile is removed by `COMPOSE_PROFILES=billing make down`.

The S3 storage for the whole platform's files, RustFS, runs here too: the recordings of
meetings wait there until their transcription is done or has failed. The containers on
`workspace-network` reach it as `http://s3:9000`
([0054](docs/adr/0054-one-s3-storage-serves-the-platform-from-the-monoliths-compose.md)). Its
console is on <http://127.0.0.1:9001/rustfs/console/> (`workspace` / `workspace-secret`);
`S3_HOST_PORT` and `S3_CONSOLE_HOST_PORT` move the published ports, 9000 and 9001. The
`s3-buckets` container creates the buckets and exits; when a bucket is missing after
`make up`, `docker compose logs s3-buckets` says why.

## Commands

```sh
make verify          # everything CI runs
make verify-fast     # quick checks of the changed PHP files
make run-tests
make mutation        # Infection on the lines changed against origin/main
make run-phpstan
make run-cs
make db-reset        # drop all tables and run the migrations
make                 # the full list
```

## Roadmap

What comes next and what is done: [docs/roadmap.md](docs/roadmap.md).
