# 0044. A change of a member's access is announced to the services as a signal to forget what they keep

- Status: proposed
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #PR

## Context

Meet and Transcript keep the monolith's answer about a member for minutes
([0043](0043-the-services-keep-a-members-access-for-minutes-instead-of-asking-on-every-request.md)),
so a member removed from a workspace, or whose role lost a permission, keeps the old answer
in a service until it expires. Inside the monolith those changes are already facts of the
Workspace contract, `MembershipEnded` and `MemberPermissionsChanged`, but they are not
routed to any transport.

Two things that were missing when copies fed by events were weighed in
[0036](0036-meet-asks-the-monolith-for-permissions-and-limits.md) now exist. A fact is
written to the outbox in the transaction of its change and cannot be lost between the
commit and the queue ([0040](0040-a-fact-is-written-to-the-outbox-in-the-transaction-of-its-change.md)).
Symfony 8.2's `InteropSerializer` sends a message as a JSON body with plain headers and a
type name of our choosing (`#[AsMessage(serializedTypeName: ...)]`), without PHP's
serialization or stamps, so Go and Python can read it. The outbox does not keep the order
of facts, and neither side deduplicates.

## Decision

- **`MembershipEnded` and `MemberPermissionsChanged` are published to the services**,
  through the outbox, in the transaction of the change, like every fact.
- **The message is a signal, not the new state.** It names the workspace and the user, and
  nothing about the permissions. A service that receives it forgets the answer it keeps for
  that member in that workspace; the next request asks the monolith again. Order and
  duplicates do not matter: forgetting twice is forgetting once, and the new answer always
  comes from the monolith. It is the pattern of the Stripe webhook
  ([0037](0037-a-stripe-webhook-is-a-signal-to-fetch-the-subscription-again.md)).
- **Every instance of every service receives every signal**: the monolith publishes to a
  fanout exchange, and each instance reads its own queue, created when it connects and
  deleted when it leaves.
- **An instance that lost its connection forgets everything it keeps** when it connects
  again, because it cannot know which signals it missed. While it is disconnected, no
  answer it keeps lives more than 5 minutes, as without signals: a broker down for longer
  leaves that as the bound. It connects again after a random delay, so that the instances
  do not all ask the monolith at once when the broker comes back.
- **The messages use Symfony 8.2's `InteropSerializer`.** Their type names and the shape of
  their bodies, with how they are versioned, are the contract between the services and are
  settled with the other messages between services, in their own record.
- **A signal never removes anyone from a meeting in progress.** A member removed from the
  workspace, or who lost a permission, stays in a meeting already joined until they leave
  it or it ends, as [0035](0035-access-tokens-signed-with-rs256.md) says; the next start,
  read or join is refused. Losing access in the middle of a call is softer for the people
  in it than being cut off, and the access ends with the call.
- **A change of plan sends no signal.** Limits are fixed when a meeting starts (0036), and
  a change of plan applies to the meetings started once the answer a service keeps has
  expired: up to 5 minutes after the change, 15 once signals exist. A meeting started in
  between keeps the old plan's limits until it ends. A change of plan is rare, and a few
  minutes of the old limits cost less than another signal from Billing.
- **Once signals are delivered, an answer lives at most 15 minutes** (0043); the time is a
  bound for a signal that was lost, not the usual delay.

## Alternatives considered

- **No signals, only the lifetime of an answer.** Nothing to build in the monolith, but a
  removed member keeps their access in a service for up to 5 minutes, and the lifetime
  cannot grow without lengthening that.
- **The message carries the new permissions, and services apply it.** One fewer call after
  a change, but the outbox does not keep order, so an older message could overwrite a newer
  answer without a version per member; a forged or replayed message would grant access.
  A signal can at worst cause one extra call.
- **A queue shared by the instances of a service.** One consumer per message, but only one
  instance would forget, and the others would keep the old answer.
- **Remove a member from the meeting they are in when their access ends.** LiveKit can
  remove a participant, and the signal would reach Meet in seconds, but cutting someone off
  mid-sentence, after a role change that may be a mistake, is harsher than letting the call
  end; the room lives at most as long as the plan's minutes.
- **A signal for a change of plan too.** Another fact from Billing for a delay of minutes
  that the rule of 0036 already allows.

## Consequences

- A removed member, or one whose role changed, loses the old access in Meet and Transcript
  within seconds, the time of a relay cycle and a delivery; within 5 minutes while the
  broker is unreachable, and within 15 minutes when a signal is lost otherwise, such as a
  relay that stopped.
- The monolith takes a wave of misses after the broker comes back, one per member and
  workspace in use, spread by the random delay; at 10,000 active users that is about
  170 requests a second for a minute, below today's peak.
- Two facts of the Workspace contract get a type name and a JSON shape that other
  languages read; changing them is a change of a contract between repositories, released
  monolith last when a field goes away.
- Each service runs a consumer of RabbitMQ beside its HTTP server, and its tests cover a
  signal that arrives while a request is asking the monolith (a generation counter keeps
  the older answer from being stored).
- A removed member's connection to LiveKit survives a short network drop, because LiveKit
  renews the token of whoever is in the room; a reload of the page goes through Meet's join
  and is refused.
- Revisit when a removed member must leave a meeting at once, such as someone removed for
  abuse; the signal already reaches Meet, so it is a removal from the room on top of it.
