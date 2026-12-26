# 0059. Emails are limited for people who do not answer, not invitations

- Status: accepted
- Date: 2026-12-26
- Implemented in: #204

## Context

An invitation is an email to someone who did not ask for it, sent in our name and carrying
text its sender wrote. A person who sets out to send advertisements can invite, cancel and
invite again without ever filling a plan. A plain cap on invitations stops them and also
stops a company where sixty people leave and sixty others come: that is ordinary work.

What tells the two apart is the answer. Slack limits those who
[sent many invites of which few were accepted](https://slack.com/help/articles/201330256-Invite-new-members-to-your-workspace);
GitHub has [a plain number a day](https://docs.github.com/en/organizations/managing-membership-in-your-organization/inviting-users-to-join-your-organization).

## Decision

- **A user may have 100 invitations sent or sent again in the last 24 hours that were not
  accepted**, over all workspaces; the next one answers `429 unanswered_invitations`. Accepted
  ones never count, and cancelled ones do, so cancelling does not reset the limit. An
  invitation counts once, for whoever sent it last, so sending again one that already counts
  is not refused.
- **An email gets at most 4 messages from one workspace until 7 days pass without one**:
  the invitation and those an owner sends again, over all invitations of that email there.
  Accepting starts the count anew. Beyond that, `429 invitation_emails_exhausted`.
- **Both say in `Retry-After` when there is room again.**

## Alternatives considered

- **A number of invitations an hour or a day.** One counter, and a real change of a team hits
  it.
- **No limit, only a log.** Nothing in anyone's way, and the mail provider would find the
  abuse before we do.

## Consequences

- The numbers are estimates, not measured. One team hardly reaches 100: the largest plan
  has 50 places, so at most 49 invitations wait at once, and the rest would have to be
  cancelled or declined the same day. An owner filling three large workspaces in a day could.
  With `BILLING_LIMITS` off nothing bounds the places, and the limit is all there is.
- Several requests at once may pass the first limit by a few. It guards a mailbox, not money,
  so it takes no lock.
- An owner whose email was lost has two more tries before the week is over. Revisit when the
  mail provider's reports show how many messages never arrive.
