# 0024. The assignee is told by email, from the worker, about the task as it is when the email leaves

- Status: accepted
- Date: 2026-10-11
- Implemented in: #87

## Context

`Task` announces an assignment after its commit since #86
([0023](0023-facts-announced-after-the-commit.md)); nobody listened. The first
notification is the one a team misses most: a task given to someone who does not know it
is theirs.

An email is sent by the worker, seconds or minutes after the assignment. By then the task
may be deleted or handed to someone else, and the assignee may have left the workspace —
and an email carries the task's title out of the application, to someone who may no
longer be allowed to read it ([0011](0011-foreign-task-answers-404.md)).

## Decision

- **A module of its own, `Notification`, listens.** `Task` does not know it is there; it
  reads tasks through `Task\Contract\TaskDirectory` and addresses through
  `Auth\Contract\UserDirectory`, and Deptrac allows it nothing else.
- **`TaskAssigned` goes to the `async` queue**, and the email is sent when the worker
  handles it. The request that assigns does not wait for the mail server.
- **The email is about the task as it is when it is sent.** If the task no longer
  exists, or is no longer assigned to that person, nothing is sent. Whoever left the
  workspace or became a viewer was taken off their tasks
  ([0021](0021-a-task-has-an-assignee-who-can-work.md)), so this one check also keeps the
  title from someone who lost access.
- **Nobody is told what they did themselves.** Assigning a task to oneself sends nothing.
- **One email per task.** Handing ten tasks over sends ten emails.
- **The email does not say who assigned the task.** The API never shows one user
  another's email address, and a user has no other name yet; an email must not reveal more
  than the API does.
  *The reason no longer holds since 2026-12-25, in #198: a user has a name that teammates see
  — [0058](0058-a-user-has-a-name-teammates-see-it-and-only-owners-see-the-email.md). The email
  may now say who assigned the task; it does not yet.*
  *Changed on 2026-12-26, in #211: the email names who assigned the task, by name only, and
  leads to it (`/workspaces/<id>/tasks/<id>`). Someone who has left the workspace
  since is still named; when the account is gone, the email leaves without a name.*
- **Plain text, built in code**, with the sender set once for all mail (`MAILER_FROM`).
- **The worker pings the database before each message** (`doctrine_ping_connection` on
  `event.bus`): it holds its connection for hours, and a database, a pooler or a load
  balancer may have closed it meanwhile.

## Alternatives considered

- **Send from the request, synchronously.** No queue, and the email is certain to describe
  what was just done. The request would wait for the mail server and fail with it, after
  the assignment had already committed.
- **Put everything the email needs into the event** — title, emails of both people. The
  worker would need no lookups, and would send what was true at the commit: a title to
  someone removed a minute later, or to someone the task was taken from.
- **Check the assignee's permissions in the workspace instead of the task's assignee.**
  It answers whether they may read the task, not whether it is still theirs; a task
  handed on would still be announced.
- **A listener inside `Task`.** One module fewer, but `Task` would know about mail, and
  every next channel would grow it further.
- **Symfony Notifier.** It routes a notification to channels — email, SMS, chat — by
  importance. With one channel it adds a layer and no decision; it is the candidate when a
  second channel appears.
- **Twig templates for the email.** Worth it for HTML and several emails; for two lines of
  text, a template file is one more place to look.

## Consequences

- The email can arrive late, never earlier than the assignment and only while it still
  holds. If the mail server fails, Messenger retries three times, then keeps the message
  in the failed transport (`make queue-failed`).
- A message can be handled twice — the worker dies after sending, before acknowledging —
  and the assignee then gets the email twice. Recording each notification once is the
  next step on the roadmap.
  *Superseded on 2026-12-10, in #170: the worker records each fact of `async` it handles in
  the inbox and skips a second delivery once the record of the first has committed; a
  worker that dies between the mail server's answer and the commit still sends twice
  ([0047](0047-a-fact-the-worker-handles-is-recorded-in-the-inbox-so-a-second-delivery-sends-nothing.md)).*
- Handing many tasks over floods the new assignee's inbox. One email listing them is the
  fix when it is asked for; the events already arrive one per task.
- `TaskAssigned` is now a message format. Messenger serializes it with PHP's `serialize`, class
  name and fields included, and messages may wait in the queue across a deploy. Its class is
  renamed or its constructor changed only compatibly — a new field with a default — or after
  the queue has drained.
  *Corrected on 2026-11-29, in #151: a new field with a default is not compatible.
  Unserializing does not run the constructor, so a new promoted property stays
  uninitialized in an old copy and reading it throws. The class changes only after no copy
  waits in the outbox, the queue or `failed`, or together with code that reads the old
  copies.*
- Routing is per message, not per listener: every listener of `TaskAssigned` runs in the
  worker. A listener that must run in the request needs its own message, or the routing
  revisited.
- Naming the one who assigned needs a display name for users, or a decision that members of
  a workspace see each other's email.
- `UserDirectory` grows a method, `findEmailById`, and `Task` a contract for reading a
  task, `TaskDirectory`. `Task` is the first module read by another.
- A test handles the queued message the way the worker does — taken from the in-memory
  queue and dispatched on its bus with a `ReceivedStamp` — so the rules above are checked
  without a broker.
