# 0056. An invitation holds a place in the plan until it ends

- Status: proposed
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #PR

## Context

A plan allows a number of members, checked where one is added, under a lock on the
workspace ([0031](0031-billing-on-stripe-by-plan-tiers.md)). With invitations
([0055](0055-a-person-joins-a-workspace-by-accepting-an-invitation-sent-to-their-email.md)) the
owner acts now and the member appears days later. Someone has to hear that the workspace is
full: the owner, who can buy a larger plan, or the person who came by the link, who cannot.

## Decision

- **Members and invitations that have not expired are counted together** when an owner
  invites. Over the limit the answer is `403 plan_limit_exceeded`, as before.
- **Accepting turns a held place into a member**, under the same lock on the workspace, and
  checks the plan again, which may have become smaller since. Here only members count: were
  the other invitations counted too, a full list of them would let nobody in.
- **An expired invitation stops counting at its expiry**, not when it is purged. A declined
  or cancelled one stops at once.
- **Sending again renews the 7 days, and is checked as a new invitation** when the old one
  has expired.
- **The refusal says how many places are taken by members and how many by invitations**, so
  that the owner is offered cancelling as well as a larger plan. The person who accepts is told
  only that the workspace is full: the plan is not their business.
- **Only members decide whether a workspace has outgrown its plan.** Invitations never make
  it read-only.

## Alternatives considered

- **Count members only, check at accepting.** Less to count, and the person invited hears
  that there is no place, while the owner thinks they have joined.
- **Check only at the invitation.** A plan that became smaller in between would be exceeded
  by accepting.

## Consequences

- On Free, two forgotten invitations keep an owner from inviting anyone for a week, so the
  list of invitations and cancelling belong next to the refusal.
- After a move to a smaller plan, an invitation can still be refused at accepting. It
  goes on waiting, and the link works once there is a place.
