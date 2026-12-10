# 0049. Facts and signals are typed and routed by their kind, and the event bus refuses anything else or anything without a transport

- Status: accepted
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #169

## Context

`EventPublisher::publish()` takes any `object`, and `event.bus` sends what it is given to
wherever `framework.messenger.routing` lists its class:

- **A fact without a route is lost without a word.** `event.bus` has `allow_no_handlers`,
  since a fact may have no handler in the monolith; a class missing from the routing has no
  sender and no handler, and Messenger drops it.
- **A message can go to the wrong place.** Each class is routed by hand. A fact routed to
  `access_signals` by mistake would carry, say, a task's title to Meet and Transcript.
- **Any object can be published.** Nothing stops a use case from passing a message of
  another bus, or an entity.

Symfony 8.2 adds the `messages` option of a bus: the classes or interfaces the application
may dispatch on it, checked on each dispatch. Messenger routes by class, parent class and
interface, and its documentation routes by marker interface
(`AsyncMessageInterface: async`). `allow_no_senders` makes a message without a transport
fail at dispatch.

Until this decision, Deptrac let a module's `Contract/` depend on nothing, not even
`Shared`.

## Decision

- **A fact implements `App\Shared\Contract\Fact`; a signal for the services implements
  `App\Shared\Contract\Signal`.** Both are empty interfaces. `TaskAssigned` is a fact; the
  classes of `Contract/Signal/` are signals.
- **Routing is by kind**: `Fact: async`, `Signal: access_signals`. A class gets no route of
  its own; one would add a transport, not replace the one of its kind.
- **`EventPublisher::publish(Fact|Signal $message)`**: PHPStan refuses anything else before
  it runs.
- **`event.bus` accepts only facts and signals** (`messages: [Fact, Signal]`), and
  **`billing.bus` only `SyncSubscription`**: an object of neither kind, or a message of
  another bus, is refused at dispatch, even when it reaches a bus without `EventPublisher`.
- **Neither bus sends a message without a transport** (`allow_no_senders: false`): a fact or
  a signal whose route was removed fails at dispatch, in its first test, instead of
  vanishing. A class of neither kind is refused before that, by `messages`.
- **Deptrac has a layer `SharedContract`, `src/Shared/Contract/`**, which every module's
  contract and every module may use. The rest of `Shared` stays closed to the contracts.

## Alternatives considered

- **Classes listed in `messages` and the routing, with a test that every class of
  `Contract/Signal/` is routed to `access_signals` and nothing else is.** The same
  guarantees without a Deptrac layer, but by a test of ours that redoes what routing by
  interface does, a list in two places for each new message, and nothing PHPStan can check.
- **Interfaces in `App\Shared\Messaging`.** Beside `EventPublisher`, but the contracts would
  then need the whole of `Shared` open to them.
- **Leave the buses open.** Nothing to build; the lost fact and the wrong transport stay
  possible, and are found in production.

## Consequences

- A new fact or signal is routed by what it implements; forgetting the interface fails
  PHPStan at `publish()`, and a class published without it fails at dispatch.
- A fact that must go elsewhere than `async` cannot be routed by class beside its kind; it
  needs a kind of its own, and this record extended.
- `messenger.bus.default`, which Mailer uses, stays open.
- Deptrac's configuration gains one layer and its rules (#168).
- Revisit when a fact needs a transport other than `async`, or a third bus appears.
