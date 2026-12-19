---
name: implement
description: Build a change in php-workspace-service that involves decisions - a new endpoint, a rule, a migration, a fix across modules - in agreed phases - an approved ticket or one plan for Nikita to approve, then tests first, code, verify, reviews and a report. Use when Nikita asks to build or change something. A typo, a rename or a comment is made directly, without it. When the work is in another of the platform's repositories, it hands over to that repository's copy.
argument-hint: "[the ticket to build, or what to build and its ADR]"
---

# Implement a change

**Which repository.** A cloud session may hold several repositories (the monolith, Meet,
Transcript), each with a skill of this name, and only one of them loads. So first find the
repository the work is in: the one the arguments, the ticket or Nikita's request names;
otherwise the repository of the working directory (`git rev-parse --show-toplevel`);
otherwise the one directly under the working directory whose branch has changes against
`origin/main`. When none fits, or more than one, ask Nikita which. When that repository's
`.claude/skills/implement/SKILL.md` is not this file (`${CLAUDE_SKILL_DIR}/SKILL.md`), this is
another project's copy: read that file and follow it instead, with the same arguments,
skipping its own "Which repository" paragraph; its `${CLAUDE_SKILL_DIR}` and relative links
mean that file's folder. Otherwise go on, with every command run in that repository (`cd`
there first) and every path under it.

What to build: $ARGUMENTS (a ticket, or what to build with its ADR; a spec is built
through its tickets)

The phases follow Anthropic's `feature-dev` workflow, cut to this project: its ADRs, its
checks, tests first. Nikita is asked at the plan and at the report.

## 1. Understand

- First `git fetch origin main`, then bring the tickets' folder up to date. A ticket of this
  repository (`Repository: php-workspace-service`) whose `pr:` is merged turns `done`. Merged
  means its number is in the subject of a squash or a merge commit on `origin/main`, not
  only mentioned in a body:
  `git log origin/main --format=%s | grep -E "\(#N\)$|^Merge pull request #N "`.
  A ticket of Meet or Transcript is checked the same way in its own repository, never
  against this one, since pull request numbers repeat across repositories. A spec
  (`kind: spec`) whose tickets are all `done` turns `done` too.
- Read what the change rests on: the ticket and its spec, the ADR, the discussion.
- A ticket of this repository is the approved plan. Take it only while it says
  `status: open` (never `waiting` or a spec) and every ticket in its `blocked-by` is `done`:
  set `status: in-progress` first and read the file again, so that no other session takes it.
  A ticket `in-progress` is taken only when its `branch:` is the branch being continued.
- A ticket that needs a second pull request or a contract it does not name is not taken:
  ask whether to split it, so that "yes" runs `to-tickets` with the ticket.
- Continuing a branch: its plan in `.claude/plans/`, its pull request with the review
  comments and CI, and `git log origin/main..`. Merge a fresh `origin/main` into it; a
  pushed branch is never rebased. The plan then covers only what is left.
- Read the ADRs of the rules it touches, and a neighbouring feature that works the same
  way. For a change across several modules, a subagent may explore the code and report the
  files and flows that matter; read those files yourself before going on.
- Say in a few lines what you understood the change to be.

## 2. Plan (wait)

Skipped when a ticket is the plan: go to phase 3 once phase 1 is through. Otherwise one
message, in this order:

- **Questions** the design leaves open (behaviour at the edges, status codes, names in the
  API, the data model, which module owns what, existing data), each with the suggested
  answer.
- **Approaches**, when there is more than one reasonable way: two or three, each with what
  it costs and what it makes harder later, one recommended. A choice that is a rule worth
  keeping becomes an ADR in this change.
- The plan, built on the suggested answers and the recommended approach:
  - **Cases**, each with its answer: the main path, and those that break such code: someone
    else's resource (`404`), a viewer (`403`), an empty or invalid parameter (`422`), a
    finished task (`409`), two requests at once.
  - **Seams**: where each case is tested.
  - **Files by module**, and any contract, migration or index.
  - **Docs**: ADR, the README rule line, `docs/openapi.json`.
  - **Not in this change.**

Wait. "Ok" accepts the suggested answers and the recommended approach; Nikita's corrections
change the plan, which is shown again only if they change its cases. The approved plan is
the scope: a file outside it needs a reason in the report, another module's contract needs
asking first, and a change of behaviour beyond the plan goes back to Nikita.

## 3. Tests first

- A branch from a fresh `origin/main`, named as `CLAUDE.md` says, unless continuing one.
  When the ticket carries a grill's patch: if the working tree already holds its edits,
  keep them; otherwise `git apply --3way --index` it. A new ADR whose number `main` has
  taken meanwhile is renumbered, with its links. The patch's files are committed with the
  ticket: they are not Nikita's local notes.
- The approved plan saved to `.claude/plans/<branch>.md`, which git ignores, so that a new
  session continues from it and the branch, without this one's history. For a ticket the
  file holds only the ticket's path, and the ticket gets `branch:`: a correction goes into
  the ticket, the one copy.
- The scope holds in this phase and the next: when a ticket turns out to need a second pull
  request or a contract it does not name, stop and ask whether to split it, so that "yes"
  runs `to-tickets` with the ticket, instead of widening it.
- For every case in the plan, a test first, at its seam, shaped like the neighbouring tests.
  The expected value comes from the ticket or the approved plan, the ADR or the provider's
  documentation, never from running the code under test. Run them and show the output: each fails for the right
  reason, not on a typo. No code for a case before its test fails.
- A fake at a boundary (`FakeStripeHttp`, a fake HTTP server) answers only what the real
  dependency can answer: its answer comes from the provider's API reference or SDK types,
  or, for an internal endpoint, from its sample in `docs/messages/` (0050), never from the
  code under test.
- A migration, service wiring, a rename, a refactor under existing tests and docs need no
  new test first; `make verify` covers them.

## 4. Code

- The smallest change that makes the tests pass, in the shape of the neighbouring feature:
  controller, DTO, a use case that owns one `wrapInTransaction()`, events, resource.
- The rules in `CLAUDE.md` hold. A failing check is fixed in the code, never loosened.
- `make verify-fast` as you go. A dead end, as `CLAUDE.md` defines it, goes to the
  `dead-end` skill.

## 5. Finish

- `make verify` green. Its `make mutation` runs Infection on the lines the branch changed
  ([0051](../../../docs/adr/0051-a-mutant-that-survives-on-a-changed-line-is-killed-by-a-test-or-answered.md)).
  Each mutant that survives, that no test covers, or that timed out or was skipped, in
  `var/infection/infection.log` is killed by a test of the behaviour it breaks, written as in phase 3, or answered in the
  report: equivalent, and why, or left for Nikita. A mutant is never killed by a test of
  the mutation itself, such as one that asserts a log line no behaviour needs. An errored
  mutant counts as killed, but its process crashed: read its output, and when the crash
  is not the mutation's, the run proves nothing about it.
- The docs from the plan: ADR, README, `make generate-openapi`, the roadmap if it moved.
  The ADR this change implements turns `accepted`, in the record and in the table, with the
  last ticket that implements it, as the tickets' Docs say; a fact of an older ADR that this
  change makes untrue gets a dated note there. `Date` and `Implemented in` are filled once
  the pull request has its number.
- Commit the work locally, not pushed: `security-review` reads the commits against
  `origin/HEAD`, which a fresh clone may lack (`git remote set-head origin main`).
- `cd` into this repository, and run the `project-review` skill with `repo: <its path>`,
  which reads the plan of the branch, `/code-review`, which hunts the generic bugs that
  `project-review` leaves to it, and the `security-review` skill. Fix what they must;
  answer each "should fix" with a fix or a reason; bring their questions to Nikita.

## 6. Report (wait)

The report, which becomes the pull request description:

- What changed, as behaviour.
- The commands run and their result: the end of `make verify`, not "tests pass".
- How the work went: how often `verify-fast` failed, what each review found and what
  became of it, the mutants on the changed lines (how many, how many survived, and each
  survivor killed or answered) with the time `make mutation` took, and the session's
  tokens, summed from the `usage` of its messages in its log in `~/.claude/projects/`.
- Open questions and what is not done. A question that outlives the change becomes a ticket
  of its own, written as `to-tickets` writes one, with `status: waiting` and its `signal:`,
  and the report names it.

End by asking whether to push and open the pull request, so that "yes" is Nikita's word
(`CLAUDE.md`); it is described with the `pr` skill. A red check on it is fixed on the branch. The ticket gets `pr:` when the pull
request opens; phase 1 of a later session marks it `done` once it is merged.
