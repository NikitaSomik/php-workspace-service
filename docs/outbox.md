# The outbox: how a fact leaves a module

A **fact** is something that happened in a module and that other modules react to, such as
`TaskAssigned`. This page explains how a fact gets from the request that caused it to the
code that reacts to it, why it goes through a table called the **outbox**, what that costs,
and when to use it. The decision itself is
[ADR 0040](adr/0040-a-fact-is-written-to-the-outbox-in-the-transaction-of-its-change.md).

## The problem: two systems, one change

Assigning a task does two things that live in two different systems:

- it changes the task in **PostgreSQL**;
- it tells the assignee, which happens later, in the `worker`, through a message on
  **RabbitMQ**.

These two writes cannot be committed together: there is no transaction that spans a database
and a message broker. (Two-phase commit across them exists on paper, but RabbitMQ does not
take part in it, and it would tie every request to the broker being up.) Whatever order the
code picks, one of them can happen without the other:

| The code | What can go wrong |
|---|---|
| Sends the message, then commits | The commit fails after the message has left: the assignee is told about an assignment that never happened |
| Commits, then sends the message | RabbitMQ is unreachable for a moment after the commit: the change is kept, the message is lost, the assignee is never told |

This is often called the **dual-write problem**. Before the outbox, this application
committed first and sent second, and logged the message when RabbitMQ refused it:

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

The second note is a subtler hole. When a service that publishes is called from inside
another transaction, Doctrine's inner `wrapInTransaction` does not commit: it only releases
a savepoint. The message leaves anyway, and if the outer transaction then rolls back, the
worker acts on a change that is not in the database.

## The idea: write the message where the change is

The **transactional outbox** turns two writes into one. The message is not sent to RabbitMQ
during the request. It is written as a row into a table in the same database, in the same
transaction as the change. That row is kept if and only if the change is kept: a rollback
removes both, a commit keeps both.

A separate process, the **relay**, then reads committed rows, sends each one to RabbitMQ,
and deletes it. Sending can fail and be retried as long as it takes, because the row waits
in the table until it has been sent.

Symfony Messenger 8.2 provides this out of the box: a transport gets an `outbox` option, and
consuming the outbox transport is the relay. This application uses it on the `async`
transport:

```yaml
async:
    dsn: '%env(MESSENGER_TRANSPORT_DSN)%'   # RabbitMQ
    outbox: async.outbox
async.outbox:
    dsn: 'doctrine://default?table_name=messenger_outbox&queue_name=outbox&redeliver_timeout=300&auto_setup=0'
    retry_strategy: {max_retries: 20, delay: 1000, multiplier: 2, max_delay: 300000}
```

## How it works now

The path of `TaskAssigned`, from the request that assigns a task to the email:

```mermaid
sequenceDiagram
    autonumber
    participant C as Client
    participant S as AssignTask<br/>(php-fpm)
    participant DB as PostgreSQL
    participant R as worker-outbox
    participant MQ as RabbitMQ
    participant W as worker
    participant M as Mail server

    C->>S: PUT /tasks/{id}/assignee
    Note right of S: before the transaction: 404, 403, 422
    Note over S,DB: one transaction
    S->>S: assign the task, TaskUpdated → audit entry
    S->>DB: EventPublisher → INSERT INTO messenger_outbox
    S->>DB: flush, COMMIT: the task, its audit entry and the fact
    S-->>C: 200 + the task
    R->>DB: every second: SELECT … FOR UPDATE SKIP LOCKED
    R->>MQ: publish TaskAssigned to the async queue
    R->>DB: DELETE the row
    MQ->>W: TaskAssigned
    W->>DB: read the task, the assignee's email and the assigner's name
    W->>M: "Anna Müller assigned you …"
    W->>MQ: ack
```

Who does what:

1. **php-fpm, `AssignTask`** checks that the caller may assign the task, before any
   transaction, as every endpoint does.
2. **php-fpm, inside `wrapInTransaction`**: the task is assigned, `TaskUpdated` reaches the
   audit log through the event dispatcher, and, when the assignee changed, `EventPublisher`
   dispatches `TaskAssigned` on `event.bus`. Messenger routes it to `async`; because `async`
   has an outbox, Messenger does not talk to RabbitMQ but inserts a row into
   `messenger_outbox`, on the same database connection, so inside the open transaction.
   Nothing has left PostgreSQL yet.
3. **PostgreSQL** commits the task, the audit entry and the row together. A failure anywhere
   before the commit rolls all three back and the request answers `500`: no email can tell
   of an assignment that did not happen, and the client can safely try again.
   `ReassignTasks`, the hand-over, does the same with one row per task.
4. **`worker-outbox`**, the relay, runs `messenger:consume async.outbox`. Once a second it
   takes committed rows with `SELECT … FOR UPDATE SKIP LOCKED`, so that a second relay would
   never take the same row, publishes each to RabbitMQ's `async` queue, then deletes it.
   Uncommitted rows are invisible to it. It calls no handler: it only moves messages.
5. **`worker`** runs `messenger:consume async`. In one database transaction it records the
   message's id in `messenger_inbox`, skipping a message recorded already, and hands it to
   `SendTaskAssignedEmail`, which reads the task as it is now: nothing to oneself, nothing for
   a task deleted, handed on or out of the assignee's reach. Otherwise it sends the email; the
   transaction commits and the message is acknowledged ([0047](adr/0047-a-fact-the-worker-handles-is-recorded-in-the-inbox-so-a-second-delivery-sends-nothing.md)).

When something fails:

| Fails | What happens |
|---|---|
| The flush, the commit, or the insert into the outbox | Everything is rolled back, the fact with it; `500`, and a retry is safe |
| RabbitMQ is down | Requests are not affected. Facts wait in the outbox; the relay retries each 20 times, from 1 s, doubling, at most 5 min apart, about an hour; then it goes to `failed`, and `messenger:failed:retry` sends it on |
| `worker-outbox` is not running | Facts wait in the outbox, nothing is lost; `make queue-stats` shows `async.outbox` growing |
| The relay dies after taking a row, before sending it | The row is offered again after 5 minutes (`redeliver_timeout`) |
| The relay dies after sending, before deleting | The fact is sent twice; the inbox of `async` skips the second copy. A row written before the inbox was deployed has no id: each relay gives it a new one, so the second copy sends a second email (0047) |
| `worker` dies after the email, before the commit | The message is delivered again and the email goes twice; the window is one commit (0047) |
| The mail server | `worker` retries 3 times, after 1, 2 and 4 s; then the message goes to `failed` |

## What it gives

- **A committed change always announces itself.** Once the transaction commits, the fact is
  stored next to the change and will reach RabbitMQ, however long RabbitMQ is away.
- **A rolled-back change never announces itself**, including when the service runs inside
  someone else's transaction: the outer rollback deletes the row too.
- **Requests no longer depend on RabbitMQ.** A request writes one row to the database it is
  already using; it does not open a connection to the broker. RabbitMQ being slow or down
  neither fails nor slows an assignment.
- **No custom infrastructure.** It is one transport option, one table, one process, all
  from the framework. There is no hand-written relay or polling loop to maintain.
- **It can be tested.** A test makes the change fail after the fact is written and checks
  that the outbox is empty; another checks that a committed fact waits until the relay runs.
- **It is ready for other consumers.** Anything that reads RabbitMQ later, such as another
  service, gets the same guarantee without changes on the publishing side.

## What it costs

- **One more process** to run, restart on deploy and watch: `worker-outbox`.
- **A little latency.** The relay polls once a second, so a fact can wait up to a second
  before it leaves, plus one more hop. Fine for an email; not for something a user waits for
  on screen.
- **More database writes.** Each fact is an insert, an update when the relay takes it, and a
  delete. The outbox has its own table so that this churn does not bloat the table of failed
  messages, and so it can get its own autovacuum settings if needed.
- **At-least-once delivery.** A fact is never lost, but it can arrive twice (see the failure
  table). Whatever reacts to a fact must cope with a duplicate, or deduplicate it: the
  inbox of `async` does that for the worker ([0047](adr/0047-a-fact-the-worker-handles-is-recorded-in-the-inbox-so-a-second-delivery-sends-nothing.md)).
- **No ordering guarantee.** Two facts may reach the worker in a different order than they
  were committed. A handler should read the current state rather than trust the order.
- **A failed write fails the request.** If the row cannot be written, the change is rolled
  back and the client gets a `500`. Since the outbox lives in the same database, this
  happens only when the database itself is failing, when the change could not be saved
  anyway.
- **Stuck facts are quiet.** A fact waiting in the outbox or sitting in `failed` hurts nobody
  loudly; someone has to look (`make queue-stats`, `make queue-failed`) until there is an
  alert.
- **A fact's class is a stored format.** Facts are PHP-serialized and may wait across a
  deploy in the outbox, in the queue, or in `failed`. Unserializing does not run the
  constructor, so even a new promoted property with a default is left uninitialized in an
  old copy, and reading it throws. A fact's class is renamed or its fields changed only
  after the outbox, `async` and `failed` hold none of it, or together with code that reads
  the old copies ([ADR 0024](adr/0024-the-assignee-is-told-by-email-from-the-worker.md)).

## Why it is the right choice here

- The message announces a change that is already in the database, and losing it has a
  visible cost: an assignee who is never told.
- The change and the outbox are in one PostgreSQL database, so one local transaction covers
  both: no distributed transaction is needed.
- The framework provides it, so the price is a setting, a migration and a process, not code
  to own.
- The load is small for the pattern: a few small queries per fact against a database that
  already serves every request. The signals that it is not enough are known: the outbox
  growing while the relay runs (start a second relay, the `SKIP LOCKED` makes it safe), or
  the second of delay starting to matter (Postgres `LISTEN/NOTIFY`, `use_notify`, instead of
  polling).

## When to use it

Use the outbox when all of these hold:

- the message is born from a change that the same request writes to the database;
- something acts on the message outside the request: another module's worker, another
  service, an email, a search index, a billing system;
- losing the message, or sending one for a change that was rolled back, would be wrong.

In this application that means: every fact a module publishes for others goes through
`EventPublisher`, inside the transaction of its change, to a transport with an outbox.

## When not to use it

- **The message is not born in a transaction of ours.** The Stripe webhook writes nothing of
  ours: it queues the subscription's id on `stripe_events`. When RabbitMQ is down, the
  endpoint answers `500` and Stripe sends the event again, so the sender's retry already
  covers it ([ADR 0037](adr/0037-a-stripe-webhook-is-a-signal-to-fetch-the-subscription-again.md)).
- **The reaction must hold when the request ends.** The audit log is written in the same
  transaction through the event dispatcher, not through a queue at all
  ([ADR 0012](adr/0012-synchronous-audit-log-one-transaction.md)).
- **The caller needs the result now.** Call the code synchronously; a queue cannot answer.
- **Losing the message is harmless**: a cache warm-up, a metric, a log shipment. A plain
  transport is enough.
- **The queue already lives in the same database.** With Messenger's Doctrine transport as
  the queue, the message is already written in the transaction; an outbox in front of it
  adds nothing.
- **Thousands of facts a second.** Polling a table becomes the bottleneck; reading the
  database's write-ahead log (change data capture, for example Debezium) is the usual answer
  at that scale.

## Adding a new fact

1. A class in the publishing module's `Contract/`, named in the past tense, `final readonly`,
   carrying ids rather than entities (`TaskAssigned`).
2. Route it to `async` under `framework.messenger.routing` in `config/packages/messenger.yaml`.
3. Publish it with `EventPublisher::publish()` **inside** `wrapInTransaction`, after the
   change it announces, and only when something changed.
4. React to it in the consuming module, in `Handler/<PublishingModule>/`, named after what it
   does. Read the current state, and make a second delivery harmless.
5. In application tests, call `OutboxRelay::relayEverythingWaiting()` before reading the
   `async` transport, and cover a change that fails after its fact is written
   (`FlushFailureToggle`): the outbox must be empty afterwards.

## Running it

- **Deploy:** run the migrations, start `worker-outbox` with the new code. Facts written
  before it starts wait in the outbox; nothing is lost if it starts a little later.
- **After changing a fact's class, a handler or the relay's settings in `messenger.yaml`:**
  `make restart-worker`, which restarts `worker` and `worker-outbox`. A change to their
  services in `docker-compose.yml`, such as `--time-limit`, needs
  `docker compose up -d worker worker-outbox` instead: a restart keeps the container as it
  was created.
- **Looking:** `make queue-stats` counts what is ready to go in each transport,
  `async.outbox` included; a fact waiting for its next retry is not ready, so it is not
  counted. Every row still in the outbox, ready or not:
  `docker compose exec app bin/console dbal:run-sql 'SELECT count(*) FROM messenger_outbox'`.
  `make queue-failed` lists what failed for good.
- **Before dropping the outbox**, when reverting: stop what writes to it first, then wait
  until `messenger_outbox` has no rows at all, not until `make queue-stats` shows zero, and
  check that `failed` holds no fact the old code could not read.
- **Sending failed facts on:** `docker compose exec app bin/console messenger:failed:retry`.
  A fact the relay could not send is forwarded to RabbitMQ by it, not handled in place.
