# 0040. A fact is written to the outbox in the transaction of its change, and a relay takes it to the queue

- Status: accepted
- Date: 2026-11-29
- Implemented in: #151

## Context

[0023](0023-facts-announced-after-the-commit.md) publishes a fact after `wrapInTransaction`
returns and logs it when it cannot be sent. That leaves two holes it names itself:

- **A fact can be lost.** The commit succeeds, RabbitMQ is unreachable a moment later (a
  restart, a deploy, the network), and only a log line is left. Today that fact is
  `TaskAssigned`, the only message on `event.bus`, and the loss is an assignee who is never
  told.
- **"After it returns" is not "after the commit" inside another transaction.** Doctrine's
  nested `wrapInTransaction` only releases a savepoint; the outer transaction may still roll
  back after the fact has left, and the worker then mails an assignment that never
  happened, or reads the task before the commit and mails nothing. Nothing calls
  `AssignTask` or `ReassignTasks` that way yet, and nothing would warn if something did.

```mermaid
sequenceDiagram
    participant S as AssignTask
    participant DB as PostgreSQL
    participant MQ as RabbitMQ
    S->>DB: wrapInTransaction: the task, its audit entry, COMMIT
    S->>MQ: then EventPublisher: TaskAssigned
    Note over S,MQ: RabbitMQ unreachable: a log line, and the fact is lost
    Note over S,DB: inside an outer transaction the COMMIT was a savepoint:<br/>the fact has left, and the outer transaction can still roll back
```

0023 deferred the transactional outbox because building it by hand meant custom
infrastructure that Symfony 8.2 would replace. 8.2 shipped it: a transport takes an
`outbox` option, Messenger writes the message to a table through the
connection Doctrine uses, so the row joins the open transaction, and a relay is a plain
`messenger:consume <transport>.outbox` that sends the message on and then deletes the row.
A spike on the 8.2 branch confirmed it: a dispatch inside a transaction that then threw left
no row; one that committed left one row and nothing in `async`; one relay cycle moved it to
`async`.

The roadmap tied the outbox to "Plan changes". That item now redirects to Stripe's Customer
Portal, and the subscription is written by `SyncSubscription` from the webhook, which Stripe
retries ([0037](0037-a-stripe-webhook-is-a-signal-to-fetch-the-subscription-again.md)), so it
carries no fact that could be lost. The outbox is weighed on its own.

## Decision

- **The `async` transport has an outbox**, the transport `async.outbox`, on Doctrine's
  transport, in a table of its own, `messenger_outbox`, created by a migration like the one
  of `failed`:
  `doctrine://default?table_name=messenger_outbox&queue_name=outbox&redeliver_timeout=300&auto_setup=0`.
  Everything routed to `async` goes through it; today that is `TaskAssigned`.
- **The outbox does not share `messenger_messages` with `failed`.** Its rows are written
  and deleted for every fact and live seconds; failed messages are rare and wait for days.
  Apart, each table gets its own autovacuum settings and its own numbers.
- **A row the relay took and did not delete is offered again after five minutes**
  (`redeliver_timeout=300`, against Doctrine's default hour). Sending to RabbitMQ takes
  milliseconds, so five minutes cannot catch a relay that is still working.
- **The relay waits out RabbitMQ for about an hour.** `async.outbox` is configured as a
  transport of its own, with retries of its own: 20, from one second, doubling, at most
  five minutes apart (`max_retries: 20, delay: 1000, multiplier: 2, max_delay: 300000`),
  about 63 minutes in all. A restart, a deploy or a short outage of RabbitMQ passes without
  anyone stepping in; a fact still unsent after that goes to `failed`, where `messenger:failed:retry`
  sends it on. `async` keeps Symfony's three retries, one, two and four seconds apart,
  for a failed email.
- **A fact is published inside the transaction of its change**, through `EventPublisher`,
  in `AssignTask` and `ReassignTasks`, and in every service that publishes a fact from now
  on. A rolled-back change takes its fact with it; a committed one cannot lose it.
- **A fact that cannot be written fails the change.** The row goes to the same database in
  the same transaction, so a failure rolls everything back and the request answers `500`;
  a retry is safe, because nothing was kept. `EventPublisher` loses its `try/catch` and its
  logger and stays the one door to `event.bus`.
- **The relay is a process of its own, `worker-outbox`**, running
  `messenger:consume async.outbox`. It calls no handler; it moves the message to RabbitMQ.
  It does not wait behind a slow handler of `worker`, such as an email to a mail server
  that hangs.
- **`stripe_events` has no outbox.** The webhook writes nothing of ours; when RabbitMQ is
  down it answers `500` and Stripe sends the event again.
- **Tests run the outbox on Doctrine too.** In `when@test`, `async` stays `in-memory://`
  and its outbox stays `doctrine://`, inside DAMA's transaction; a helper in `tests/Support`
  runs the relay before a test reads `async`. A test can then show both cases: a change
  rolled back leaves no row, a committed one reaches `async` after the relay.

## Alternatives considered

- **Wait for a fact whose loss someone notices** — billing, an event for Meet or
  Transcript. Nothing to run now. It leaves the lost email and the nested transaction as
  they are, for a price that is now a transport option and one process.
- **Publish after the commit, into the outbox.** It pays for the outbox and keeps both
  holes: the commit can succeed and the insert fail, and the nested case is unchanged.
- **Route facts to a Doctrine transport and let handlers read Postgres.** Possible before
  8.2. Queues, retries and workers would move to the database while RabbitMQ stays for
  everything else, and the services beside the monolith may read RabbitMQ later.
- **Share `messenger_messages` with `failed`**, told apart by `queue_name`, as Doctrine's
  transport does by default. No migration, but autovacuum is set per table, and it is the
  setting a busy outbox needs; the outbox's dead rows would bloat the table of failed
  messages. Moving later means draining the rows that wait in the old table during a
  deploy; today the table is empty.
- **Let the outbox inherit the retries of `async`**, as a DSN in the `outbox` option does.
  Nothing to configure, but three retries in seven seconds: a RabbitMQ down longer sends
  the fact to `failed`, and until there are alerts (ticket 014) nobody knows it must be
  retried. The outbox is there to wait out the broker.
- **Lengthen the retries of `async` itself.** One setting, but the same strategy retries a
  failed email in `worker`, which would then retry for an hour too.
- **Retry for ever**, with a `max_retries` without a practical end. Nothing would ever reach
  `failed`, but a RabbitMQ down for more than an hour is an incident, and its facts are
  easier to see in `failed` than among the rows waiting in the outbox.
- **Keep Doctrine's `redeliver_timeout` of an hour.** A relay that dies between taking a
  row and deleting it would delay that email by an hour.
- **Let `worker` relay as well** (`messenger:consume async.outbox async`). No new process,
  but Messenger reads one transport at a time, so the relay waits for every email.
- **Keep `in-memory://` and the outbox outside tests.** Nothing to change in the tests, but
  the in-memory transport keeps a message dispatched in a transaction that then rolls back,
  so the one property this record is for could not be tested. An in-memory outbox has the
  same hole.
- **An outbox on `stripe_events` too.** The webhook would answer `200` while RabbitMQ is
  down, but Stripe already retries for three days, and a second relay would sit beside the
  rule of one consumer.
- **A transport of its own for facts, `events`, with the outbox, and `async` without.** It
  matters once `async` carries messages that are not born in a transaction; none is today.
- **`EventPublisher` throws when no transaction is open.** It would turn the rule into a
  check, but DAMA wraps every test in a transaction, so it would never fire in a test and
  would fire in production after the commit, answering `500` for a change that was kept.
- **Remove `EventPublisher`** and let services take `event.bus`. One class fewer, and no
  single place left where facts leave a module.
- **Deduplicate emails in the same pull request.** Both holes closed in one deploy, but two
  decisions in one change; see Consequences.

## Consequences

- One more process to run, restart on deploy and watch. `make queue-stats` lists
  `async.outbox` beside the other transports; an alert on its length waits for metrics
  (ticket 014). `make restart-worker` restarts only `worker` and has to restart
  `worker-outbox` too.
  *Extended on 2026-11-29, in #152: `make restart-worker` restarts `worker-outbox` with
  `worker`.*
- `async.outbox` no longer takes the settings of `async`, as an outbox built from a DSN
  does: a `failure_transport` or `sign` given to `async` later has to be given to it too.
- An hour is a setting, not a rule: shorter once an alert on the outbox exists (ticket
  014), longer if RabbitMQ is ever seen down for longer. While RabbitMQ is down, every
  waiting fact is tried again on its own schedule; each attempt fails fast and costs the
  relay one rewritten row.
- The relay polls the table once a second: one query a second, and up to a second more
  before an email leaves. Postgres's `LISTEN/NOTIFY` (`use_notify`) is the answer if either
  starts to matter.
- A fact can still arrive twice: the relay may die between sending and deleting the row,
  as the worker may today between sending the email and acknowledging it
  ([0024](0024-the-assignee-is-told-by-email-from-the-worker.md)). When RabbitMQ is down the
  relay retries and sends nothing twice. "A notification recorded once" is the next item,
  with Messenger 8.2's inbox, a decision of its own.
  *Superseded on 2026-12-10, in #170: the worker records each fact of `async` it handles in
  the inbox and skips a second delivery once the record of the first has committed; a
  worker that dies between the mail server's answer and the commit still sends twice
  ([0047](0047-a-fact-the-worker-handles-is-recorded-in-the-inbox-so-a-second-delivery-sends-nothing.md)).*
- The order in which the relay forwards messages is not guaranteed. The email reads the
  task as it is when it leaves (0024), so order does not change what it says.
- Publishing inside a nested transaction is now safe: the outer rollback deletes the row.
  Publishing after the commit still works, as an insert of its own, but without the
  guarantee; `project-review` checks that facts are published inside the transaction.
- A migration creates `messenger_outbox` with the columns and index of `messenger_messages`.
- `TaskAssigned` now also waits as a row in `messenger_outbox` across a deploy, PHP-
  serialized as before; the rule of 0024 for changing its class covers the outbox too.
- The format of a message that leaves the monolith (JSON for Go or Python) is not decided
  here; it comes with the first event for another service. A Notification moved out of the
  monolith is that signal, and a transport of its own for facts is then worth revisiting.
