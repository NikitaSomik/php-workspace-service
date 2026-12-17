# Review instructions

The checklist a review of php-workspace-service goes through, beyond what CI checks. The
project's rules are `CLAUDE.md`, the ADRs in `docs/adr/` and `GLOSSARY.md`; this file names
what a reviewer looks for in a change against them. `/code-review` reads it from `main`, and
the `project-review` skill and CodeRabbit read it too: it is the one copy of the checklist
([0039](docs/adr/0039-a-review-bot-reviews-against-the-rules-and-claude-triages-its-findings.md)).

## Severity

- **Must fix** is Important: a bug, a broken rule from this checklist, new behaviour
  without a test.
- **Should fix** is a Nit: a missing index, duplication, an unclear name, a missing ADR
  line, a design smell, something beyond the plan.
- A changed or deleted assertion in an existing test, and a design choice, are questions
  for Nikita: report them as a Nit that says so, with the options and what each costs.
- The plan is the approved plan of the branch. A reviewer without it reviews against the
  rules only and reports nothing as beyond the plan.

## Do not report

- What `make verify` checks: code style, `lint:container`, PHPStan level 10, Deptrac, the
  schema against the mapping, the tests, `composer audit`.
- What `docs/openapi.json` says, since `make generate-openapi` writes it; only whether a
  changed endpoint regenerated it.
- A finding that would ask the code to break an ADR. When the ADR itself looks wrong, say
  so once, as a question about that ADR. A defect elsewhere in a change that follows an
  ADR is still reported.

## Checklist

Go through every item that applies to the change. An item that does not apply is skipped
silently.

### Module boundaries ([0018](docs/adr/0018-modules-meet-through-contracts.md))
- Services, events and responses carry another module's ids, never its entities.
- No foreign key across modules, in migrations or in the mapping: all were withdrawn in #82.
- No SQL join across modules, unless in a query class named for it and recorded as coupling.
- Another module's data for a list is fetched through its contract for the whole page at
  once, not per row.

### Transactions and facts ([0012](docs/adr/0012-synchronous-audit-log-one-transaction.md), [0023](docs/adr/0023-facts-announced-after-the-commit.md), [0040](docs/adr/0040-a-fact-is-written-to-the-outbox-in-the-transaction-of-its-change.md))
- A complete use case owns one `wrapInTransaction()` and does not call `flush()` itself; a
  building block used inside another operation never flushes.
- What must hold when the request ends (audit entries, taking tasks off someone) goes
  through the event dispatcher inside the transaction.
- A fact for other modules is a class in `Contract/`, published through `EventPublisher`
  inside the transaction of its change, after the change it announces, and not for a
  change that was refused or changed nothing. The outbox keeps it until the commit; a fact
  that cannot be written fails the change.

### Access ([0011](docs/adr/0011-foreign-task-answers-404.md), [0020](docs/adr/0020-a-task-belongs-to-a-workspace.md), [0022](docs/adr/0022-code-asks-for-a-permission.md))
- Code asks for a `WorkspacePermission` (through a voter or `WorkspaceAccess`), never
  compares roles.
- A resource outside the user's reach answers `404` with the same body as a missing one.
  It is loaded in a value resolver, before the payload is validated, so an invalid body to
  someone else's resource is a `404`, not a `422`. An id that is not a UUID is a `404`.
- No answer reveals which ids exist ([0028](docs/adr/0028-tasks-filtered-by-assignee-an-id-me-or-none.md)).

### API ([0007](docs/adr/0007-exception-mapping-and-error-normalizer.md), [0008](docs/adr/0008-json-api-responses-plain-json-requests.md), [0029](docs/adr/0029-an-empty-query-parameter-is-refused.md))
- Modules throw domain exceptions and know nothing about HTTP; the status is mapped in
  `config/packages/exceptions.yaml`. Only a message written for API clients implements
  `ClientFacingException`.
- Responses are JSON:API: `201` with `Location` for a created resource, errors with
  `status`, `detail` and a `source`.
- A query parameter: empty is a `422` (`#[Assert\NotBlank(allowNull: true)]`), invalid is a
  `422` with `source.parameter`.
- A changed endpoint has `docs/openapi.json` regenerated (`make generate-openapi`).

### Domain ([0015](docs/adr/0015-task-lifecycle-as-explicit-transitions.md), [0021](docs/adr/0021-a-task-has-an-assignee-who-can-work.md))
- A task changes status only through its transitions in the entity; finished work stays
  finished.
- A rule lives in the entity or the use case, not in the controller.

### Database
- An index on a table that can be large is built `CONCURRENTLY`, in a migration with
  `isTransactional(): false`
  ([0028](docs/adr/0028-tasks-filtered-by-assignee-an-id-me-or-none.md)).
- A new filter or sort has an index that serves it.
- `down()` undoes `up()`.
- Two requests racing for the last place (a seat, a limit) are serialised by a lock, as the
  member limit is ([0031](docs/adr/0031-billing-on-stripe-by-plan-tiers.md)).

### Tests
- New behaviour has an application test through HTTP, and the domain rule a unit test.
- The cases that break such code are covered when they apply: someone else's resource
  (`404`), a viewer (`403`), an empty or invalid parameter (`422`), a finished task, a race.
- Every changed or deleted assertion in an existing test is listed under questions: it is
  fine only if the change of behaviour was agreed.

- A fake at a boundary answers only what the real dependency can answer, taken from a
  source of its own: Stripe's API reference or SDK types for `FakeStripeHttp`, and for an
  internal endpoint its sample in `docs/messages/`
  ([0050](docs/adr/0050-an-internal-endpoints-answers-have-samples-the-services-fakes-answer-with.md)).
  A fake answer that contradicts its source, or one written from the code under test, is a
  Must fix: the test passes against a behaviour that does not exist. A fake answer that
  names no source and contradicts none is a Should fix: take it from a source, or name the
  one it follows.

### Logs ([0009](docs/adr/0009-production-logging.md), [0032](docs/adr/0032-a-workspace-buys-a-plan-through-stripe-checkout.md), [0033](docs/adr/0033-a-workspace-has-one-open-checkout-page.md))
- A call to Stripe logs in the `billing` channel: `info` for what it changed at Stripe, with
  Stripe's request id; `warning` when Stripe is unavailable and the client may retry;
  `error` when the refusal is ours.
- A branch decided by a race (a page paid meanwhile, a row another request saved first) has
  an `info` line of its own, so that the race can be found later.
- No line on the ordinary path that only says the code ran, and no email, name, token or
  card detail in a context.

### Decisions and reuse
- A change that adds or alters a rule needs an ADR (`docs/adr/template.md`) and its line in
  the README's rule list. Say which rule, and whether an existing ADR should be amended.
- The README's rule line promises what the ADR decides and no more: a guarantee the ADR
  limits (a race it leaves open, a case caught later) is not stated as absolute.
- Before accepting new code, search for what already does it: a specification, a value
  object, a helper, a factory. Name the existing one.

### Code
- The rules under "Code" in `CLAUDE.md`. Names in the domain's words, as the ADRs use them.
- Every new or renamed class, method, property, array key and event: read it where it is
  used. If knowing what it is or does needs its body, a docblock or a question, that is a
  Should fix with a better name. A word that `GLOSSARY.md` lists under _Avoid_ is one too.
- Beyond what the plan removes, the change removes only what it made unused: an import or
  a function it left without callers, a test of what it removed. Dead code that was there before, a reformat or an
  "improvement" of neighbouring code is a Should fix unless the plan names it; the
  author's report may mention such code instead.

### Design smells (Fowler, _Refactoring_, ch. 3)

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
