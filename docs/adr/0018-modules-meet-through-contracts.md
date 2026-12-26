# 0018. Modules meet through contracts, ids and events

- Status: accepted
- Date: 2026-10-04
- Implemented in: #76

## Context

Deptrac checks which module imports which ([0001](0001-feature-based-modular-monolith.md)).
It also showed how wide the contact between modules is: `Task` reaches into `Auth` for
its `User` entity in 33 places and into `AuditLog` for eight different classes. A
dependency was allowed or forbidden as a whole; no module said which of its classes the
others may rely on.

A third module, `Workspace`, needs users, is needed by tasks, and has to appear when a
user registers — which would make `Auth` and `Workspace` depend on each other.

## Decision

Rules for every new dependency between modules. Existing code moves to them when it is
touched, not for its own sake.

- **A module's `Contract/` namespace is its public face.** Other modules may import only
  that. In `deptrac.php` a module with a contract is two layers — `AuthContract` and
  `Auth` — and only the first appears in another module's rule.
- **Another module's data is referenced by id.** Services, events and responses carry a
  user's id, never the `User` entity. The JSON:API response already speaks that way: a
  relationship is a type and an id.
- **A cycle is broken with an event.** `Auth` dispatches `Contract\UserRegistered` inside
  the registration transaction; `Workspace` listens and creates the personal workspace.
  `Auth` still knows nothing about `Workspace`, and a failure rolls the registration
  back.
- **No SQL join across modules by default.** Foreign data is fetched through the
  contract, for a page of rows at once. A join is allowed in a query class named for it,
  when a list has to be sorted or filtered by another module's field; that is coupling
  to the other module's schema and is recorded as such. There is none today.
- **A foreign key across modules only where the child means nothing without the
  parent.** A membership of a user that is gone means nothing, so `workspace_members.user_id`
  has one. The entity then holds a relation to the other module's contract interface,
  `Auth\Contract\AuthenticatedUser`, and Doctrine's `resolve_target_entities` names the
  entity behind it. A record that has to outlive its parent holds a plain id and has no
  key: an audit record states a fact ([0017](0017-audit-log-as-its-own-module.md)).
  *Withdrawn on 2026-10-08, in #82: no foreign key crosses modules any more — see the
  last consequence.*

## Alternatives considered

- **Keep allowing whole modules.** The cheapest, and what Deptrac checked until now. The
  contact grows with every feature, and nothing shows a module's author what others
  depend on.
- **Doctrine relations between modules.** The usual Symfony way: `$membership->getUser()`.
  It ties one module's entity to another's, and the entity becomes part of everything
  that touches it — the 33 places in `Task` are that.
- **A strict version: no foreign key and no join across modules, ever.** What a team
  preparing to split a module into a service does. With one database and no such plan it
  would cost database integrity and simple list queries, and buy an option nobody asked
  for.
- **A plain id with the foreign key added by a schema listener.** Built first: a listener
  on `ToolEvents::postGenerateSchema` added the key, so the entity held only an `int`. It
  was custom code on Doctrine's internals for something the framework does by
  configuration, and its first version, on the per-table event, lost the keys of real
  relations.
- **`Auth` calling `Workspace` on registration.** Direct and easy to follow, but it makes
  the two modules depend on each other.

## Consequences

- A membership holds an object again, but one that offers only `id()`. A service turns
  the id it was given into that object with `getReference()`, which runs no query.
- PHPStan's Doctrine extension reports such a relation as a type mismatch — the property
  is the interface, the mapping resolves to the entity — and the line is ignored by its
  identifier.
- DQL can join through the relation and read `Auth`'s columns, and Deptrac does not read
  query strings. The rule about joins is kept by review, not by a check.
- Fetching through a contract is one more query where a join would be none.
- Showing a member's email takes a call to `Auth`'s contract.
- Since #81 a relation points at `Auth\Contract\UserReference`, a user a record names,
  and `AuthenticatedUser` is only the one who made the request: a member of a workspace
  is not "authenticated". The two are separate interfaces that `User` implements with one
  method; neither extends the other, because who is asking and whom a row points at are
  different things.
- More events cross modules since #79: `Workspace` announces `Contract\MembershipEnded`
  and `Contract\MemberPermissionsChanged`, and `Task` takes someone who can no longer work
  off their tasks ([0021](0021-a-task-has-an-assignee-who-can-work.md)).
- `Task` uses `Workspace` through its contract as well since #78: `WorkspaceAccess` for a
  member's role and `WorkspaceReference` for the relation.
- `Task` moved to `Auth`'s contract in #77: it keeps its creator as an id, and Deptrac
  no longer lets it import `Auth`'s internals. It still imports eight `AuditLog` classes;
  no planned work changes that.
- Registration now flushes twice in one transaction: the event carries the user's id,
  and the id comes from the database.
- Since #82 the rule is one line: between modules an id, and a foreign key only inside a
  module. `Membership` holds `int $userId` and `Task` holds `Uuid $workspaceId`; the keys
  `workspace_members.user_id → users` and `tasks.workspace_id → workspaces` are dropped.
  The relation existed only to produce the key, and its object offered nothing but an
  id. It cost two interfaces (`UserReference`, `WorkspaceReference`), a `reference()`
  method on two contracts, two `resolve_target_entities` lines and two ignored PHPStan
  errors — all removed, so the first three consequences above no longer hold, and DQL
  cannot join into another module through a relation because there is none. The price:
  the database no longer refuses a membership of a user that does not exist or a task in
  a workspace that does not exist. The application does: a member is added by an email
  looked up through `UserDirectory`, and a task is created only after the caller's
  permissions in the workspace were found. Nothing deletes a user or a workspace today;
  when something does, it has to announce it through a contract event, as the end of a
  membership already is. *Since 2026-12-26, in #205, no member is looked up by email: the
  signed-in user becomes one by accepting an invitation
  ([0055](0055-a-person-joins-a-workspace-by-accepting-an-invitation-sent-to-their-email.md)).*
