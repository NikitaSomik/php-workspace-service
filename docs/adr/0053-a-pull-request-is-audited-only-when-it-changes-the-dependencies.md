# 0053. A pull request is audited only when it changes the dependencies, and Dependabot brings the fix every day

- Status: accepted
- Date: 2026-12-21
- Implemented in: #190

## Context

CI runs `composer audit --locked` as the first check of every pull request, before the code
style, PHPStan and the tests. Since #181 the same audit also runs on `main` every morning,
so that an advisory published between pushes does not leave `main` vulnerable with nobody
told. Dependabot opens a pull request with version updates once a week; its security
updates wait for the advisory to reach GitHub's own database.

On 2026-12-21 four advisories for `twig/twig` below 3.32.1, one of them high, were published
on Packagist at 08:00 UTC, together with the fixed release. From then on every pull
request failed its first check, whatever it changed, and showed nothing of its tests. A
pull request that does not touch `composer.lock` adds no vulnerability: `main` already had
it, and refusing the pull request made nothing safer, it only stopped the work. GitHub had
no Dependabot alert for these advisories hours later, so no security update came either;
the weekly version update would have come within up to seven days.

`main` has no branch protection, so a red audit does not block the merge, but it hides the
result of the checks that do concern the pull request.

## Decision

- **A pull request is audited only when it changes `composer.json` or `composer.lock`.** A
  step compares the branch with its base and skips the audit when neither file changed. A
  pull request that changes the dependencies, Dependabot's included, is audited as before
  and fails while a locked package has an advisory.
- **A push to `main` is always audited, and so is `main` every morning** (`audit.yml`, #181).
  An advisory that reaches `main` without a dependency change is told by that run, not by
  the next unrelated pull request.
- **Dependabot proposes the version updates of Composer every day**, at 07:00
  Europe/Berlin, after the morning audit. A fix published with its advisory reaches a pull
  request the next morning at the latest, without waiting for GitHub's database.

## Alternatives considered

- **Keep the audit on every pull request.** Every advisory stops all work until its fix is
  merged, and hides the tests of each pull request in the meantime.
- **Move the audit into a job of its own, on every pull request.** The other checks run,
  but each pull request carries a red mark that is not its own; a mark that is red for
  someone else's reason teaches to ignore it, and then the one that matters is missed.
- **Fail the audit only above a severity** (`audit.ignore-severity`). Today's advisories
  included a high one, so it would have stopped the work all the same, and a low advisory
  of a package the branch adds would pass.
- **A daily Dependabot run alone, with the audit on every pull request.** Shortens the
  window from days to hours, but each advisory still stops every pull request until its
  bump is merged.

## Consequences

- Between an advisory and the merge of its fix, only the morning run of `audit.yml` and a
  push to `main` are red. Someone has to see that run fail: GitHub emails it only to the
  account that last changed the schedule, with Actions notifications on.
- Dependabot's grouped pull request is updated almost every day by the patch releases of
  Symfony, Doctrine and the tools, and runs CI each time.
- GitHub turns off a schedule in a public repository after 60 days without activity; the
  morning audit stops with it, and nothing says so.
- Revisit if a vulnerable `main` goes unnoticed for more than a day, or if the daily
  Dependabot pull request is left unmerged for a week: then the version updates go back to
  weekly and an issue opened by the failing audit carries the signal.
