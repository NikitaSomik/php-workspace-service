# 0048. A fact carries the id of the request it came from, so the worker's logs lead back to the request

- Status: accepted
- Date: 2026-12-11
- Implemented in: #171

## Context

A request's log records carry its id, and the response returns it in `X-Request-Id`
(`RequestIdProcessor`, `RequestIdListener`), so a reported problem can be found. The email
about an assignment is sent later, by the worker
([0024](0024-the-assignee-is-told-by-email-from-the-worker.md)), and the worker's log
records carry no id at all: "I was assigned a task and got no email" cannot be followed
from the request that assigned it to what the worker did with it.

The inbox needs `messenger.identity_stamps`
([0047](0047-a-fact-the-worker-handles-is-recorded-in-the-inbox-so-a-second-delivery-sends-nothing.md)).
With it, `FlowContextMiddleware` gives every message a `MessageIdStamp`, a
`CorrelationStamp` at the start of a flow and a `CausationStamp` for a message dispatched
while another is handled. A correlation id already on the envelope is kept. By default the
correlation id of a fact published from a request is the fact's own message id, which
nothing in the request's logs mentions.

## Decision

- **A fact published while a request is handled is correlated with that request**:
  `EventPublisher` puts a `CorrelationStamp` with the request's id (`RequestId::of`) on it.
  Published from a console command, it is correlated by its own id; published by a handler,
  it takes the correlation id of the message being handled, as Messenger propagates it.
  `EventPublisher` reads the main request, whose id is the one returned in `X-Request-Id`.
- **The worker's log records carry the message they were written for**: a Monolog processor
  adds `message_id` (the id the inbox records, not the transport's row id Messenger puts in
  the context) and `correlation_id` from the stamps of the message being handled, from the
  moment it is received until the worker turns to the next one, and nothing in between.
- **What the worker decided about a notification is kept in production**: the handler of an
  email logs that it sent it, or why it sent nothing, on a channel `notification` kept at
  `info` in production, as `billing` is: "Assignment email sent" or "Assignment email not
  sent" with `task_id`, `assignee_id` and, when not sent, a `reason`. `self_assigned`,
  `handed_on` and `task_gone` are the work going as designed and are `info`, like "sent";
  `no_address`, an assignee without an address, and `unusable_address`, one that no email can be
  sent to (`a..b@example.com`), should not happen and are a `warning`. `main`
  leaves the channel to its own handler, as it leaves `billing`. A failed send is Messenger's
  `error`, not ours. Ids only, never an email address or a title. Without it, `fingers_crossed` drops the worker's `info` records
  and a quiet "no email" would leave nothing to find.
- **The error of a failed send names no address either.** A mail server repeats the recipient in
  its reply, and Messenger logs that reply. `AddressHidingMailer` keeps the reply and its code,
  and puts `[address]` where an address was, for every email of the application.
- **The request id stays ours to choose.** It comes from a trusted proxy or is generated
  (`RequestId`); a client cannot set what the worker's logs say either.

## Alternatives considered

- **Identity stamps only**, the correlation id being the fact's own message id. The worker's
  records would be tied to one another, not to the request the user reports.
- **A stamp of our own for the request id.** The same link, but a second id beside the
  correlation id Messenger already carries and propagates to the messages a handler
  dispatches.
- **Correlate failures only**, keeping `fingers_crossed` for the worker. Nothing more is
  written, but the question "why did no email come" is about an email that was not sent
  without an error.
- **Log only the code of a failed send.** No address can slip through, and the reply that
  explains the failure is lost.
- **Mask addresses in every log record with a Monolog processor.** Covers more, and the message
  kept in `failed` would still name the address.
- **Leave the worker's logs as they are.** Nothing to build, and the question "why did no
  email come" stays answered by searching the logs around a time.

## Consequences

- An email can be found from the `X-Request-Id` of the response that assigned the task:
  the worker's records of that fact carry it as `correlation_id`.
- `EventPublisher` reads the main request; a fact published from the console has no
  request and is correlated by its own id.
- A record per email decided, at `info`, on stderr in production.
- The trace of a failed send starts at `AddressHidingMailer`: the original exception is not
  chained, because its message would be logged with it.
- Signals leave with the same ids as headers (`message_id`, `correlation_id`, and
  `causation_id` when a handler published the signal), which `InteropSerializer` maps from
  the stamps; see the extension of
  [0046](0046-a-signal-for-the-services-leaves-as-json-under-a-type-name-of-ours.md). Meet
  and Transcript can log the correlation id once their consumers are built.
- Revisit when the logs go to a tracing system with trace ids of its own (OpenTelemetry):
  the correlation id would then follow the trace's.
