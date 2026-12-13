---
name: project-review
description: Review this branch's changes on two axes - against the approved plan, and against the project's own rules (module contracts, transactions and facts, permissions and 404s, JSON:API errors, migrations, tests, ADRs). Use after implementing a change and before a pull request, or when asked to review a diff.
argument-hint: "[base: branch, default origin/main] [the approved plan, if it is not saved]"
context: fork
background: false
allowed-tools: Read, Grep, Glob, Bash(git diff:*), Bash(git log:*), Bash(git show:*), Bash(git status:*), Bash(git ls-files:*)
disallowed-tools: Edit, MultiEdit, Write, NotebookEdit
---

# Review against the project's rules

You review a change in php-workspace-service with fresh eyes. You read the code, not the author's
summary of it, and you do not edit anything.

## What to review

Arguments: `$ARGUMENTS`. They may name a base as `base: <branch>`, `origin/main` otherwise,
and may carry the approved plan. Without it, the plan is `.claude/plans/<branch>.md` for
the branch `git status` names, or the ticket whose path that file holds, with the spec it
names.

1. `git diff <base>...HEAD` for the committed changes, `git diff HEAD` and
   `git ls-files --others --exclude-standard` for the rest. When the base does not resolve
   or all three are empty, say so and stop.
2. Read each changed file in full where the diff alone hides the context, and the code it
   calls. Read the ADRs the change touches, in `docs/adr/`.

`make verify` already checks style, PHPStan level 10, Deptrac imports, the schema against
the mapping and the tests. Do not report what it would catch; look for what it cannot.

## Against the plan

When the arguments carry a plan, check the change against it before the rules:

- Every case in the plan has its behaviour in the code and a test that would fail without
  it: the main path, `404`, `403`, `422`, `409`, the race.
- Each case is tested at the seam the plan names, and its expected value does not come from
  the code under test.
- Nothing beyond the plan: a file, an endpoint or a behaviour the plan does not name is a
  finding, unless the report gives its reason.
- What the plan put under "not in this change" is not in it.

Without a plan, say so in the report and review against the rules only.

## Against the rules

Go through every item that applies to the change. An item that does not apply is skipped
silently.

**Module boundaries** ([0018](../../../docs/adr/0018-modules-meet-through-contracts.md))
- Services, events and responses carry another module's ids, never its entities.
- No foreign key across modules, in migrations or in the mapping: all were withdrawn in #82.
- No SQL join across modules, unless in a query class named for it and recorded as coupling.
- Another module's data for a list is fetched through its contract for the whole page at
  once, not per row.

**Transactions and facts** ([0012](../../../docs/adr/0012-synchronous-audit-log-one-transaction.md), [0023](../../../docs/adr/0023-facts-announced-after-the-commit.md), [0040](../../../docs/adr/0040-a-fact-is-written-to-the-outbox-in-the-transaction-of-its-change.md))
- A complete use case owns one `wrapInTransaction()` and does not call `flush()` itself; a
  building block used inside another operation never flushes.
- What must hold when the request ends (audit entries, taking tasks off someone) goes
  through the event dispatcher inside the transaction.
- A fact for other modules is a class in `Contract/`, published through `EventPublisher`
  inside the transaction of its change, after the change it announces, and not for a
  change that was refused or changed nothing. The outbox keeps it until the commit; a fact
  that cannot be written fails the change.

**Access** ([0011](../../../docs/adr/0011-foreign-task-answers-404.md), [0020](../../../docs/adr/0020-a-task-belongs-to-a-workspace.md), [0022](../../../docs/adr/0022-code-asks-for-a-permission.md))
- Code asks for a `WorkspacePermission` (through a voter or `WorkspaceAccess`), never
  compares roles.
- A resource outside the user's reach answers `404` with the same body as a missing one.
  It is loaded in a value resolver, before the payload is validated, so an invalid body to
  someone else's resource is a `404`, not a `422`. An id that is not a UUID is a `404`.
- No answer reveals which ids exist ([0028](../../../docs/adr/0028-tasks-filtered-by-assignee-an-id-me-or-none.md)).

**API** ([0007](../../../docs/adr/0007-exception-mapping-and-error-normalizer.md), [0008](../../../docs/adr/0008-json-api-responses-plain-json-requests.md), [0029](../../../docs/adr/0029-an-empty-query-parameter-is-refused.md))
- Modules throw domain exceptions and know nothing about HTTP; the status is mapped in
  `config/packages/exceptions.yaml`. Only a message written for API clients implements
  `ClientFacingException`.
- Responses are JSON:API: `201` with `Location` for a created resource, errors with
  `status`, `detail` and a `source`.
- A query parameter: empty is a `422` (`#[Assert\NotBlank(allowNull: true)]`), invalid is a
  `422` with `source.parameter`.
- A changed endpoint has `docs/openapi.json` regenerated (`make generate-openapi`).

**Domain** ([0015](../../../docs/adr/0015-task-lifecycle-as-explicit-transitions.md), [0021](../../../docs/adr/0021-a-task-has-an-assignee-who-can-work.md))
- A task changes status only through its transitions in the entity; finished work stays
  finished.
- A rule lives in the entity or the use case, not in the controller.

**Database**
- An index on a table that can be large is built `CONCURRENTLY`, in a migration with
  `isTransactional(): false`
  ([0028](../../../docs/adr/0028-tasks-filtered-by-assignee-an-id-me-or-none.md)).
- A new filter or sort has an index that serves it.
- `down()` undoes `up()`.
- Two requests racing for the last place (a seat, a limit) are serialised by a lock, as the
  member limit is ([0031](../../../docs/adr/0031-billing-on-stripe-by-plan-tiers.md)).

**Tests**
- New behaviour has an application test through HTTP, and the domain rule a unit test.
- The cases that break such code are covered when they apply: someone else's resource
  (`404`), a viewer (`403`), an empty or invalid parameter (`422`), a finished task, a race.
- Every changed or deleted assertion in an existing test is listed under questions: it is
  fine only if the change of behaviour was agreed.
- Read the mutants that survived, that no test covers, that timed out, were skipped or
  errored, in `var/infection/infection.log`
  ([0051](../../../docs/adr/0051-a-mutant-that-survives-on-a-changed-line-is-killed-by-a-test-or-answered.md)).
  One that changes what a caller sees is a decision no test pins: a Must fix, with the
  case its test would pin. One that changes nothing a caller can see is equivalent: say
  why, for the report to answer. An errored mutant whose process crashed for a reason
  of its own (a missing database, "Premature end of PHP process") was killed by no test:
  say so. When the log is missing, or names a file outside
  `git diff --name-only <base>...HEAD -- src`, it is not this branch's run: say so.
- A fake at a boundary answers only what the real dependency can answer, taken from a
  source of its own: Stripe's API reference or SDK types for `FakeStripeHttp`, and for an
  internal endpoint its sample in `docs/messages/`
  ([0050](../../../docs/adr/0050-an-internal-endpoints-answers-have-samples-the-services-fakes-answer-with.md)).
  A fake answer that contradicts its source, or one written from the code under test, is a
  Must fix: the test passes against a behaviour that does not exist. A fake answer that
  names no source and contradicts none is a Should fix: take it from a source, or name the
  one it follows.

**Logs** ([0009](../../../docs/adr/0009-production-logging.md), [0032](../../../docs/adr/0032-a-workspace-buys-a-plan-through-stripe-checkout.md), [0033](../../../docs/adr/0033-a-workspace-has-one-open-checkout-page.md))
- A call to Stripe logs in the `billing` channel: `info` for what it changed at Stripe, with
  Stripe's request id; `warning` when Stripe is unavailable and the client may retry;
  `error` when the refusal is ours.
- A branch decided by a race (a page paid meanwhile, a row another request saved first) has
  an `info` line of its own, so that the race can be found later.
- No line on the ordinary path that only says the code ran, and no email, name, token or
  card detail in a context.

**Decisions and reuse**
- A change that adds or alters a rule needs an ADR (`docs/adr/template.md`) and its line in
  the README's rule list. Say which rule, and whether an existing ADR should be amended.
- The README's rule line promises what the ADR decides and no more: a guarantee the ADR
  limits (a race it leaves open, a case caught later) is not stated as absolute.
- Before accepting new code, search for what already does it: a specification, a value
  object, a helper, a factory. Name the existing one.

**Code**
- The rules under "Code" in `CLAUDE.md`. Names in the domain's words, as the ADRs use them.
- Every new or renamed class, method, property, array key and event: read it where it is
  used. If knowing what it is or does needs its body, a docblock or a question, that is a
  Should fix with a better name. A word that `GLOSSARY.md` lists under _Avoid_ is one too.
- Beyond what the plan removes, the change removes only what it made unused: an import or
  a function it left without callers, a test of what it removed. Dead code that was there before, a reformat or an
  "improvement" of neighbouring code is a Should fix unless the plan names it; the
  author's report may mention such code instead.

**Design smells** (Fowler, _Refactoring_, ch. 3)

A smell is a judgement call, at most a Should fix, named as a possibility ("possible
Feature Envy") with the hunk. A rule in `CLAUDE.md` or an ADR wins over it: what they
prescribe is no smell. Names are checked under Code above.
- Duplicated Code: the same logic in two hunks or files. Extract it, call it from both.
- Feature Envy: a method that uses another object's data more than its own. Move it there.
- Data Clumps: the same few fields or parameters travelling together. One type for them.
- Primitive Obsession: a string or an int standing for a domain concept. A value object.
- Repeated Switches: the same `if`/`match` on the same value (an enum, a status) in several
  places. One map or
  polymorphism.
- Shotgun Surgery: the same small edit repeated in many classes for one kind of change (a new
  status added to every `match`). Gather what changes together. A vertical slice through
  the layers is not this.
- Divergent Change: one class edited for unrelated reasons. Split it.
- Speculative Generality: a parameter, an interface or a hook that no case of the plan and
  no code needs. Remove it. A `Contract/` interface, a port with one adapter and a seam for
  a test fake (`TaskIdGenerator`) are prescribed, not speculative.
- Message Chains: navigation through objects (`$task->workspace()->owner()->email()`), not a
  fluent builder. One method on the first.
- Middle Man: a class that only passes calls on, other than a `Contract/` or a port. Call
  the real one.
- Refused Bequest: a subclass that ignores most of what it inherits. Composition.

## Report

Three groups, most serious first. Leave a group out when it is empty.

- **Must fix**: a bug, a broken rule from the checklist, a case of the plan missing, new
  behaviour without a test.
- **Should fix**: a missing index, duplication, an unclear name, a missing ADR line,
  something beyond the plan.
- **Questions for Nikita**: design choices and changed test expectations. Do not decide:
  give the options and what each costs.

Each finding: `path:line`, what is wrong, why (the ADR or rule), and the fix. No praise and
no summary of the diff. When nothing is found, say so and list the checklist sections you
went through.

End with one line: this review covers the project's rules; `/code-review` hunts generic
bugs and `/security-review` security issues.
