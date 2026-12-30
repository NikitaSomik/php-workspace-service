# Glossary

The words of the team workspace platform, as code, ADRs, the API and conversations use
them. A name in the code takes its words from here; a word under _Avoid_ is not used for
that thing. A new term is added here when it is settled, in the same pull request.

## People and workspaces

**User**:
Someone with an account, who signs in with their email.
_Avoid_: account, customer, identifier (for the email)

**Workspace**:
A group of people who share tasks; every user starts with a personal one.
_Avoid_: team, organisation, project

**Personal workspace**:
The workspace created for a user at registration, marked as such.
_Avoid_: private workspace, default workspace

**Member**:
A user in a workspace, with one role there.
_Avoid_: participant, collaborator

**Invitation**:
An owner's offer to join a workspace with a given role, sent to an email; it waits until it is accepted, declined, cancelled or expires.
_Avoid_: invite (as a noun), pending member

**Place**:
One of the members a plan allows, taken by a member or held by an invitation.
_Avoid_: seat, slot

**Name (of a user)**:
What a person is called on the screen; not unique, and not a way to sign in.
_Avoid_: username, login, display name

**Session**:
One sign-in of a user on one device; it ends with a logout, a new password or its time.
_Avoid_: login (as a noun), refresh token family (outside `Auth`)

**Reset link**:
The secret address sent to a user's email that lets them set a new password once.
_Avoid_: recovery link, magic link

**Role**:
Owner, member or viewer: a named set of permissions in one workspace.
_Avoid_: access level, group

**Permission**:
Something code may ask whether a member can do: `view`, `manage_workspace`, `work_on_tasks`, `delete_tasks`, `manage_billing`, `host_meetings`.
_Avoid_: right, privilege, capability

**Access (of a member)**:
The monolith's answer about one member in one workspace, for Meet and Transcript: their permissions and the plan's limits for a meeting. A service may keep it for minutes and forgets it on a signal; only the monolith decides it.
_Avoid_: authorisation, rights, session (for the kept answer)

**Actor**:
The user who made a change, as an audit entry and an event name them.
_Avoid_: author, initiator

## Tasks

**Task**:
A piece of work in a workspace, moved through its statuses by transitions.
_Avoid_: ticket, issue, todo, item

**Status**:
Where a task stands: to do, in progress, blocked, in review, completed or cancelled.
_Avoid_: state, stage

**Transition**:
A named move between statuses (start, block, submit for review, complete, cancel…); the only way a status changes.
_Avoid_: status update, state change

**Finished**:
A task that is completed or cancelled; it cannot move again. The others are unfinished.
_Avoid_: closed, done, final (for a task)

**Assignee**:
The one member who works on a task; always someone who may work on tasks.
_Avoid_: owner (of a task), responsible, executor

**Origin**:
The words in a meeting that a task was created from: which meeting, who spoke and when. The words themselves are in Transcript.
_Avoid_: source, quote (for the reference)

**Cancellation reason** / **block reason**:
The explanation a task keeps when it is cancelled or blocked.
_Avoid_: comment, note

## History

**Audit log**:
The record of who changed what, from which value to which, and when, written with the change.
_Avoid_: activity log, history, journal

**Audit entry**:
One row of the audit log.
_Avoid_: activity, log line

**Fact**:
Something that happened in a module, announced to the others: written in the transaction of the change, delivered after the commit; its class is named in the past tense. A fact that leaves the process, published through `EventPublisher`, implements `Shared\Contract\Fact` (0049); the events of the in-process event dispatcher, which the audit log and Task listen to, do not.
_Avoid_: notification, message (for the fact itself)

**Signal**:
A message that says something changed and carries none of the new state, so its order and duplicates do not matter; whoever receives it fetches again or forgets. Stripe's webhook is one: the subscription is fetched again (0037). The monolith sends Meet and Transcript one when a member's access changes or a token is logged out, and they forget what they keep: a class of its own in a module's `Contract/Signal/`, JSON under a type name such as `workspace.membership_ended` (0044, 0046). Those classes implement `Shared\Contract\Signal` (0049); Stripe's webhook is a signal too, but not one of those.
_Avoid_: event, notification, sync message

**Outbox**:
The table a fact is written to in the transaction of its change, so that it is kept if and only if the change is. Messenger's `outbox` option of a transport, in `messenger_outbox`.
_Avoid_: event store, queue (for the table)

**Relay**:
The process that takes committed facts from the outbox to RabbitMQ and deletes them: `worker-outbox`. It runs no handler.
_Avoid_: publisher, dispatcher, forwarder

**Inbox**:
The table in which the worker records each message it handles, by id, in the transaction of its handler, so that a message delivered twice is handled once: Messenger's `inbox` option of a transport, in `messenger_inbox` (0047). Not the list of notifications a user reads in the application, which is *in-app notifications*.
_Avoid_: deduplication table, processed messages

**Correlation id**:
The id that ties a fact to where it began: the id of the request it was published in, returned to the client in `X-Request-Id`; from a handler, the correlation id of the message being handled; from a console command, the fact's own id. The worker's log records are to carry it (0048, proposed: not built yet).
_Avoid_: trace id, request id (in the worker)

## Meetings

**Meeting**:
A video call inside one workspace, started by a member and joined by its members; `open` until it ends, then `ended`. It runs in Meet, a service of its own.
_Avoid_: call (in code), conference, room (a room is LiveKit's, one per meeting)

## Billing

**Plan**:
Free, Team or Business: how many members a workspace may have.
_Avoid_: tier (in code), package, product

**Plan limit**:
The number of members a plan allows, the number of team workspaces on Free, and the participants and minutes of a meeting.
_Avoid_: quota, cap, seat limit

**Subscription**:
A workspace's paid plan, as Stripe holds it and we keep a copy.
_Avoid_: membership, contract

**Subscription status**:
Ours, mapped from Stripe's: pending (payment awaited), active, grace (a charge failed, Stripe retries), suspended, canceled.
_Avoid_: state, payment status

**Sync (a subscription)**:
Fetch the subscription from Stripe by its id and bring our copy in line with Stripe's answer, never with the webhook's body.
_Avoid_: refresh (reads as renew), update (for this)

**Payer**:
The one who pays for a workspace: its customer in Stripe, and the holder of the workspace's subscriptions, at most one of them not canceled.
_Avoid_: buyer (for the record), billing account

## Working on the project

These name how the project is built, not the team workspace platform it is.

**Ticket**:
One future pull request, cut by `to-tickets` and built by `implement`; never a Task.
_Avoid_: task, issue, story (for this)

**Spec**:
The design of work that shows a sign in `to-spec`, such as more than one ticket, written after
a grill: the decisions, the flow, the seams to test at. Its tickets name it.
_Avoid_: epic, PRD

**Mutant**:
A copy of the code with one small change (a `>` into `>=`, a condition negated, a call
removed) that Infection runs the tests against. It is killed when a test fails, and
survives when none does: a decision no test pins.
_Avoid_: mutation (for the changed copy)

**Equivalent mutant**:
A mutant that changes nothing a caller can see, so no test can kill it; answered in the
report with why.
_Avoid_: false positive
