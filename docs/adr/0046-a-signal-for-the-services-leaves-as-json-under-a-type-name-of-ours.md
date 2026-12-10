# 0046. A signal for the services leaves the monolith as JSON under a type name of ours, on a fanout exchange, and its fields are only added

- Status: accepted
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #163

## Context

[0044](0044-a-change-of-access-is-announced-to-the-services-as-a-signal-to-forget.md) and
[0045](0045-the-meeting-access-endpoint-is-asked-with-the-members-access-token.md) send three
signals to Meet (Go) and Transcript (Python): a membership that ended, a member's
permissions that changed, and a logout. They left the names, the bodies, how the bodies
change and the exchange to "the record on messages between services". No such record exists
yet: the grill on events between services is still open, and these three are the first
messages that leave the monolith for another language.

What there is:

- Every fact today is a PHP class, and the one that leaves the process, `TaskAssigned`, is
  PHP-serialized on `async` ([0040](0040-a-fact-is-written-to-the-outbox-in-the-transaction-of-its-change.md)).
  Go and Python cannot read that.
- Symfony 8.2's `InteropSerializer` (`messenger.transport.interop_serializer`) sends a
  message as a JSON body made by the application's serializer, with a `type` header taken
  from `#[AsMessage(serializedTypeName: ...)]` and a `Content-Type` header, and no stamps. It
  has no versioning of its own.
- The in-process facts `MembershipEnded` and `MemberPermissionsChanged` feed Task's
  `UnassignTasksOfMember` with the actor and, for the second, the member's new permissions.
  0044 forbids the permissions on the wire.
- The outbox's `OutboxStamp` names the transport a message is forwarded to, so one outbox
  transport and one relay can serve several transports.

## Decision

```mermaid
sequenceDiagram
    participant U as RemoveMember / LeaveWorkspace /<br/>ChangeMemberRole / LogOut
    participant DB as PostgreSQL
    participant R as worker-outbox
    participant X as RabbitMQ: access_signals (fanout)
    participant S as each instance of Meet and Transcript
    U->>DB: in one transaction: the change, and the signal as a row of messenger_outbox
    Note over U: Workspace also dispatches its in-process fact, for Task
    R->>DB: takes the row once committed
    R->>X: JSON body, header type=workspace.membership_ended
    X->>S: a copy to the queue of every instance
    S->>S: forgets the answers it keeps for that member, or that token
```

- **A signal is a message class of its own, in the contract of the module that sends it**:
  `App\Workspace\Contract\Signal\MembershipEnded`, `...\Signal\MemberPermissionsChanged`,
  `App\Auth\Contract\Signal\LoggedOut`. It holds the fields of its body and nothing else.
  The in-process fact stays as it is, and the use case publishes both: Task keeps its actor
  and its permissions, and the services' contract does not move when Task's needs do.
- **Its type name is ours, the module and the fact**: `workspace.membership_ended`,
  `workspace.member_permissions_changed`, `auth.logged_out`, set with
  `#[AsMessage(serializedTypeName: ...)]`, never the PHP class.
- **Its body is JSON with snake_case keys**, like the bodies of our requests:
  `{"workspace_id": "<uuid>", "user_id": 42}` for both of Workspace's, `{"jti": "..."}` for
  the logout. No actor and no permissions. The headers are those of `InteropSerializer`,
  `type` and `Content-Type`; no `message_id`: a signal to forget is idempotent.
  *Extended by [0047](0047-a-fact-the-worker-handles-is-recorded-in-the-inbox-so-a-second-delivery-sends-nothing.md)
  and [0048](0048-a-fact-carries-the-id-of-the-request-it-came-from-into-the-workers-logs.md):
  with identity stamps on, a signal also carries `message_id` and `correlation_id` headers,
  and `causation_id` when a handler published it. A consumer may log them and needs none of
  them; a signal stays idempotent.*
- **Fields are only added.** A consumer ignores a field and a type it does not know. A field
  renamed, retyped or removed makes a new type name, which the monolith publishes beside the
  old one until every service reads the new one; the old one goes last. The name carries no
  version until then.
- **Each message has a JSON Schema and a sample in `docs/messages/`**, named after its type.
  A test of the monolith pins the type name and the body against the sample, and the sample
  against the schema. The schema closes the body (`additionalProperties: false`): it
  describes what the monolith sends, so a new field is a change of the schema in the same
  pull request.
- **A service keeps a copy of the schemas and samples it reads, and a step of its CI
  compares the copy with the monolith's `main`.** A drift fails the service's CI the day it
  happens, not the smoke test of a release.
- **The signals go to the transport `access_signals`, on the fanout exchange
  `access_signals`, durable.** The monolith declares no queue (`queues: false`); each
  instance of a service declares its own (0044). The transport shares the outbox of `async`,
  `async.outbox`, and its relay `worker-outbox`, with its hour of retries.

## Alternatives considered

- **Publish the in-process fact itself, with `#[Ignore]` on the actor and the permissions.**
  One class per fact, but the monolith could no longer decode its own message, so its tests
  could not pass it through the transport's serializer, and a field Task needs tomorrow
  would be one attribute away from the wire.
- **A version in every type name from the start** (`workspace.membership_ended.v1`). Clear
  at a glance, but noise in every name for a breaking change that may never come; a new name
  at the first break says the same.
- **A version header or a field in the body.** A consumer would branch on it inside one type,
  and the type name would no longer say what the body holds.
- **Keep the decision for the grill on events between services.** Nothing to decide now, but
  ticket 035 and both consumers wait on it, and these three bodies are two fields each.
- **Schemas under `tests/Support`.** Beside the test that pins them, but they are the
  contract with two other repositories, which the README links and their CI fetches.
- **The services' copy refreshed by a script from a pinned commit.** No CI step to add, but a
  drift stays unseen until someone runs the script.
- **An outbox of its own for the signals.** Their retries could differ from the facts', but
  it is a second relay process for messages that cost the same to send.
- **PHP serialization, as on `async`.** Nothing to configure, and nothing Go or Python reads.

## Consequences

- Each of Workspace's three changes (removing, leaving, changing a role) publishes two
  messages, the in-process fact for Task and the signal for the services; the signals have
  tests of their own beside Task's tests of the fact.
- A new signal is a class in a contract, a type name, a schema, a sample and a route to
  `access_signals`; the wire test grows by one case.
- Changing a body is a change of a contract between three repositories: an added field
  updates the schema, the sample and then each service's copy; a removed one is a new type,
  released monolith first and removed monolith last.
- The schemas use draft-07, which the PHP, Go and Python validators all read.
- The monolith's tests depend on `justinrainbow/json-schema`, as a dev dependency.
- A logout blocks the access token before the transaction that writes its signal, so that a
  service that forgets the token and asks again is refused. If that transaction fails, the
  logout answers `500` with the token already blocked, and a retry signals nothing, since the
  token is already logged out: the services keep what they had for that token until their
  minutes run out, the bound 0043 accepts. Revisit when a logout has to reach the services
  at once, without those minutes.
- Revisit when a consumer needs a signal in order, or once, rather than idempotent: it then
  needs a `message_id` and an inbox, and the grill on events between services decides them.
