# 0052. The mutation score of `main` is published as a badge, from a run over the whole code after each merge

- Status: accepted
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #178

## Context

[0051](0051-a-mutant-that-survives-on-a-changed-line-is-killed-by-a-test-or-answered.md)
runs Infection only on the lines a pull request changes, so nothing measures the code as a
whole, and the README can show that the code is tested only by line coverage, which
`CLAUDE.md` says does not show it.

Infection sends its result to the Stryker Dashboard, which serves a badge with the score
and a page with the report. It sends only from a CI build that is not a pull request, on
the branch named in its configuration, with the key in `STRYKER_DASHBOARD_API_KEY`. The
repository is public: GitHub-hosted standard runners cost nothing in a public repository,
and the dashboard is free for open source.

A run over all of `src` on 2026-12-13, three threads as on a GitHub runner: 1793 mutants
in 11 min 20 s, 1360 killed, 173 escaped, 260 on lines no test covers, a mutation score
(MSI) of 75%. 211 of the 260 are on the OpenAPI attributes of the controllers
(`#[OA\Parameter(…, default: 1, …)]` made `default: 0`). An attribute's arguments are
evaluated when something reads them, so they never count as covered, and nothing compares
the generated `docs/openapi.json` with the code: no test can kill these mutants. Of the
rest, 13 are on Doctrine mapping attributes (`length: 255` made `256`, `nullable: false`
made `true`): the tables come from the migrations, so no test sees the mapping change, and
CI's `doctrine:schema:validate` is what pins it. 12 are in `AuthController::login` and
`::logout`, whose bodies never run: the firewall answers those routes, and the methods
exist for the route and its documentation. Without those, a run on the same code: 1779
mutants in 8 min 42 s (the two methods are not mutated), 225 ignored and left out of the
score, 1360 killed, 160 escaped, 34 not covered, an MSI of 87%.

## Decision

- **After each push to `main` that changes code, Infection runs over all of `src` and
  sends its full report to the Stryker Dashboard.** It runs in a workflow of its own, one
  run at a time; a newer push cancels the run in progress, and a run that takes an hour is
  stopped. The README shows the badge,
  linked to the report.
- **The score is not a gate and is not answered.** A mutant that survives in code no pull
  request touches is not a finding; [0051](0051-a-mutant-that-survives-on-a-changed-line-is-killed-by-a-test-or-answered.md)
  stays the rule for the lines a pull request changes. The run fails only when Infection
  cannot run. Without the key it ends and says that it sent nothing.
- **A mutant no test can kill is left out**, in this run and in the run of a pull request.
  The two methods the firewall answers instead, `AuthController::login` and `::logout`, are
  not mutated. A mutant on a line that starts with `#[OA\`, `#[ORM\Column(` or
  `#[ORM\JoinColumn(` is ignored: the report lists it, the score leaves it out. Infection
  matches the pattern against the mutated line alone, so an OpenAPI attribute of a method
  it mutates is written on one line. Everything else stays, validation constraints and
  other Doctrine attributes included: a `422` is behaviour, and so is a cascade.

## Alternatives considered

- **A static badge, "mutation testing: Infection".** Says that the tool runs, not what it
  finds.
- **A line coverage badge** (Codecov). Another service and token, for the number
  `CLAUDE.md` says does not show that a behaviour is pinned.
- **Only the score** (`badge` instead of `report`). No source leaves the repository, but
  the badge opens nothing; the source is public anyway.
- **A step in the CI workflow, after the tests.** No second setup, but the CI badge of
  `main` would wait 10 more minutes, and a cancelled mutation run would mark the CI run.
- **A nightly run.** Fewer runs, but the score lags behind `main`, and GitHub turns off a
  schedule in a public repository after 60 days without activity.
- **A badge of our own**, the score written to a gist and shown through a shields.io
  endpoint. No third party, but a token for the gist and a script to keep.
- **Keeping the mutants no test can kill.** They lower the score by about 12 points and
  give each pull request that touches them mutants it can only answer as unkillable.
- **An `@infection-ignore-all` comment in the code.** It keeps the reason next to the
  method, but it is a suppression in `src`, which the project keeps out of the code.
- **Mutating only the domain.** The modules are cut by feature, not by layer, and
  controllers decide too (a `404` instead of a `403`, a `409`).

## Consequences

- Each merge that changes code runs about 10 minutes on a free runner.
- The first score measures code written before 0051, without the survivors answered. A
  ticket may raise it; a threshold would be a new record.
- The badge depends on a service the Stryker community runs. When it is down, the badge
  shows nothing; CI does not depend on it.
- A local run and a pull request's run print that the dashboard report was not sent.
- A new firewall stub or a new kind of declaration no test can reach is added to the list
  in the same pull request, with its reason here.
- Nothing checks the OpenAPI document against the code; a test that compares the generated
  document with `docs/openapi.json` would, and is a ticket of its own.
- Revisit if the run takes longer than 30 minutes, or if the dashboard refuses the full
  report: then only the score is sent.
