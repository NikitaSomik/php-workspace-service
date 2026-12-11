# 0051. A mutant that survives on a changed line is killed by a test or answered, as a finding of the review

- Status: proposed
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #PR

## Context

`CLAUDE.md` asks that every behaviour have an allowed case and a refused one, each with its
test, and says that line coverage does not show it. Only reading checks that rule: the
`project-review` skill and CodeRabbit. A test that runs a line without pinning what it
decides passes both, and a review that misses it once misses it for good.

Mutation testing checks the rule by machine: it changes the code (a `>` into `>=`, a
condition negated, a call removed) and runs the tests that cover the line; a mutant that no
test kills is a decision no test pins. Infection is the tool for PHP: 0.35.15 on
2026-11-30, PHP `^8.3`. With `--git-diff-lines` it mutates only the lines a branch added or
changed, and runs only the tests that cover each mutant. It reads coverage from Xdebug,
which the app image already has; CI's `setup-php` runs with `coverage: none`.

Some surviving mutants change nothing a caller can see (an equivalent mutant), so a score
alone cannot say whether the rule holds.

## Decision

- **Infection runs on the lines the branch changed against `main`**, in `make verify` and
  in CI, as a dev dependency of the monolith. It is not a gate: it fails only when it cannot
  run.
- **Each mutant that survives on a changed line is a finding of the review**: the
  `implement` skill kills it with a test of the behaviour it breaks, or answers it in the
  report, as for any finding: equivalent, and why, or left for Nikita. CI shows the
  survivors as annotations on the pull request (`--logger-github`).
- **The monolith is the pilot.** After five pull requests that run it, the run time and the
  share of equivalent mutants decide whether Meet (gremlins) and Transcript (mutmut) follow,
  each with a record of its own, and whether a threshold becomes a gate.

## Alternatives considered

- **A gate on the score** (MSI on the diff). Deterministic, but an equivalent mutant would
  fail a correct pull request, and the threshold would have to be tuned down, which the
  rule against loosening a check forbids.
- **A report nobody has to answer.** Costs nothing, and is read as little.
- **In CI only.** `make verify` stays as fast as it is, but `implement` would see the
  mutants after the push, not before its report.
- **All three services at once.** One decision instead of three, but three new dependencies
  at once, and gremlins (0.x, slow on big modules by its own account) and mutmut (no mode
  for a diff) not yet measured on our tests.

## Consequences

- `make verify` and CI take longer, by the time the changed lines' mutants take; the pilot
  measures it.
- CI's PHP setup turns coverage on, for Infection's run.
- A pull request's report grows by a list of surviving mutants, each killed or answered.
- The `implement` and `project-review` skills name the step.
- Revisit after the pilot's five pull requests, or earlier if a run takes longer than the
  rest of `make verify`, or if more than half of the survivors are answered as equivalent.
