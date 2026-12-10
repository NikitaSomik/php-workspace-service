# 0047. A fact the worker handles is recorded in the inbox of its transport, so a second delivery sends nothing

- Status: accepted
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #170

## Context

A fact can arrive twice ([0040](0040-a-fact-is-written-to-the-outbox-in-the-transaction-of-its-change.md)),
and for `TaskAssigned` that is a second email to the assignee
([0024](0024-the-assignee-is-told-by-email-from-the-worker.md)):

- the relay sends a row to RabbitMQ and dies before it deletes the row; five minutes later
  (`redeliver_timeout=300`) the row is offered again and sent again, which a restart or a
  deploy of `worker-outbox` at the wrong moment is enough for;
- the worker sends the email and dies before it acknowledges the message; RabbitMQ
  delivers it again, which the worker's restart every hour (`--time-limit=3600`) or a lost
  connection is enough for.

Symfony 8.2 ships the other half of the outbox: the `inbox` option of a transport.
`InboxMiddleware` records the id of a received message in a table (`DoctrineInbox`,
primary key on the consumer and the message id) before the handlers run, in their database
transaction, and skips the handlers of a message it recorded already. It needs a
`MessageIdStamp` on every message (`messenger.identity_stamps`) and a middleware that runs
the handlers in a transaction; without one, recording throws.

The two Doctrine middlewares that open that transaction differ. `doctrine_transaction`
flushes the whole entity manager after the handlers, and `event.bus` is also the bus that
`EventPublisher` dispatches on in the middle of a use case, so it would flush the use case's
entities before the use case is done. `doctrine_dbal_transaction` (8.2) only opens a
transaction, a savepoint inside the use case's own.

## Decision

```mermaid
sequenceDiagram
    participant R as worker-outbox
    participant Q as RabbitMQ: async
    participant W as worker
    participant DB as PostgreSQL
    participant M as mail server
    R->>Q: TaskAssigned, message_id=7f3a…
    Q->>W: delivery
    W->>DB: BEGIN; INSERT messenger_inbox (async, 7f3a…)
    W->>M: the email
    W->>DB: COMMIT
    W->>Q: ack
    R-->>Q: the same row sent again (the relay died before deleting it)
    Q->>W: delivery
    W->>DB: BEGIN; INSERT fails on the primary key; handler skipped
    W->>Q: ack
```

- **Every message carries an id**: `framework.messenger.identity_stamps: true`. The id is
  added when the fact is published, so it is written to the outbox with the fact and every
  copy the relay sends carries the same one.
- **The transport `async` has an inbox**, in the table `messenger_inbox`, kept seven days
  (the default retention, which far exceeds the relay's five minutes and RabbitMQ's
  immediate redelivery). A migration creates the table.
- **`event.bus` runs its handlers in a DBAL transaction**: `doctrine_dbal_transaction`,
  listed after `doctrine_ping_connection` so that the connection is checked before the
  transaction opens. The record of the message and what its handlers write
  commit together, or roll back together so that a retry handles the message again.
- **`stripe_events` has no inbox.** `SyncSubscription` fetches the subscription again each
  time, so handling it twice changes nothing
  ([0037](0037-a-stripe-webhook-is-a-signal-to-fetch-the-subscription-again.md)).
- **A message that arrives without an id gets one when it is received**: Messenger adds a
  `MessageIdStamp` to any envelope that lacks one, before the inbox. The facts already
  waiting in the outbox or the queue on the day of the deploy are handled and recorded
  under that new id.

## Alternatives considered

- **Deduplicate in the handler**, with a table of emails sent per task and assignee. It
  would also tell apart two assignments of the same task to the same person, which are two
  facts and should be two emails; and it is code of ours for what Messenger now does.
- **Send the email after the commit of the record**, so that the record never outlives a
  failed send in the other direction. A worker that dies between the commit and the send
  would then lose the email; a lost assignment email is worse than a second one.
- **`doctrine_transaction` as the middleware.** It is the documented one, but it flushes the
  entity manager on every dispatch, including those `EventPublisher` makes inside a use case.
- **An inbox on every transport.** `stripe_events` is idempotent by design, and a record per
  message would be a write for nothing.

## Consequences

- A message delivered twice is handled once, whichever of the two delivered it twice; two
  workers given the same message wait on the primary key, and the second skips it.
- The email is still sent inside the transaction: a worker that dies after the mail server
  accepted the email and before the commit sends it again on the retry. That window is the
  time of one commit; email has no exactly-once, since the mail server is not part of our
  transaction.
- The worker holds a database transaction while it talks to the mail server, seconds at
  most, on one connection and one row of `messenger_inbox`.
- `worker-outbox` relays on `event.bus` too, so each relay opens an empty transaction around
  its publish to RabbitMQ: two round trips more, held open while RabbitMQ answers or fails.
- `messenger_inbox` gets a row per fact handled; the inbox deletes rows older than seven
  days, on about one write in a thousand.
- A fact written to the outbox before the deploy gets its id from the relay, so a second
  relay of that same row would carry another id and send a second email; the window closes
  with the last row older than the deploy. A fact already in `async` at the deploy has no
  id either: it gets one on each receipt, so a redelivery after a lost acknowledgement
  sends a second email; that window closes when `async` holds nothing older than the
  deploy.
- A message retried from `failed` is recorded for `async`, the transport it failed on; its
  record was rolled back with the failure, so the retry handles it.
- Revisit when a handler of `async` writes to a system outside PostgreSQL that has
  idempotency keys of its own, or when a second consumer of `async` appears on another
  database.
