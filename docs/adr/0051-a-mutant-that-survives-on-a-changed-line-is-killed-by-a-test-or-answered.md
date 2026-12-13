# 0051. A mutant that survives on a changed line is killed by a test or answered, as a finding of the review

- Status: accepted
- Date: 2026-12-13
- Implemented in: #177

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
  survivors as annotations on the pull request (`--logger-github`), and every mutant that
  was not killed, uncovered ones included, in the job's log.
- **A mutant is killed only by a test that fails because of it.** Infection runs the
  covering tests of each mutant in parallel processes, in an order of its own, and sets
  `TEST_TOKEN` for each: the test database and the rate limiter's counters are one per
  token, and a kernel test that uses the database resets it itself (`#[ResetDatabase]`)
  instead of relying on an API test to run first. A mutant's tests get 60 s before it
  counts as timed out, so that a slow set of tests is not skipped. A run with `--noop`,
  whose mutants change nothing, kills, times out and skips none; when it does, the kills
  of that run prove nothing. A changed line no test covers is reported too
  (`--with-uncovered`).

  *Extended on 2026-12-13, in #178: OpenAPI and Doctrine mapping attributes and the methods
  the firewall answers are not mutated, since no test can kill their mutants
  ([0052](0052-the-mutation-score-of-main-is-published-from-a-full-run-after-each-merge.md)).*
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

- `make verify` and CI take longer, by the time the changed lines' mutants take. On the
  diff of #171 (six files, 39 mutants, 2 of them on a line no test covers) a run took
  58 s with four threads, beside 26 s for the whole suite without coverage.
- Before the pilot, 36 of the 37 mutants of that diff counted as killed with `--noop`: the
  processes dropped one shared test database under each other, cleared each other's rate
  limiter counters, and a kernel test that ran before any API test found no database.
  Each process now has its own. With the default timeout of 10 s, 4 more were skipped. Now
  `--noop` on that diff kills, times out and skips none.
- Nothing but a `--noop` run catches a new kernel test that uses the database without
  `#[ResetDatabase]`; a mutant killed with "database does not exist" or "Premature end of
  PHP process" is the signal to look.
- CI's PHP setup turns coverage on, for Infection's run.
- A pull request's report grows by a list of surviving mutants, each killed or answered.
- The `implement` and `project-review` skills name the step.
- Revisit after the pilot's five pull requests, or earlier if a run takes longer than the
  rest of `make verify`, or if more than half of the survivors are answered as equivalent.
