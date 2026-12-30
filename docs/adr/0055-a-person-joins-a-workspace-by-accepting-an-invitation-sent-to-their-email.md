# 0055. A person joins a workspace by accepting an invitation sent to their email

- Status: accepted
- Date: 2026-12-26
- Implemented in: #199, #201, #203, #204, #205

## Context

An owner adds a member by the email of a registered user, and an unknown email answers
`422` ([0019](0019-workspaces-members-and-roles.md)). So an owner who has just bought a plan
cannot bring in a team that has no accounts yet, a person becomes a member without being
asked, and the answer tells the owner whether an email is registered. 0019 deferred
invitations for their tokens, expiry and email; the frontend's first launch needs them.

Registration does not check that an email belongs to whoever registers with it. An account
with the right email therefore proves nothing by itself.

## Decision

- **An invitation is the only way to join someone else's workspace**, with or without an
  account. `POST /workspaces/{id}/members` is removed. The answer to an owner is the same
  for a registered email and an unknown one.
- **An invitation is an email, a role and an expiry, in one workspace.** `Workspace` owns
  it. An email has at most one waiting invitation in a workspace; a second one answers `409`, and so
  does the email of someone who is already a member, which an owner can see anyway.
  *Extended on 2026-12-28, in #213:* the two answers have the codes `already_invited` and
  `already_member`, so that a client need not read the sentence to tell them apart.
- **Only who may `manage_workspace` invites, lists, sends again and cancels.** The role is
  chosen at the invitation, any of the three.
- **Accepting takes both the link from the email and a signed-in account with that email.**
  The link proves the mailbox, the account says who joins. Another account gets `403` with
  the code `invitation_for_another_email`.
- **An invitation belongs to the workspace, not to who sent it.** When that owner leaves, is
  removed or gets another role, their invitations go on waiting and still name them. Any owner
  who is there may cancel them.
- **An invitation lives 7 days and is accepted once.** Unknown, expired, declined, cancelled
  and already accepted links get one and the same `404`.
- **The link is also enough to decline**, without an account: whoever does not want to join
  should not have to register to say so.
- **An invitation waits, then ends once:** accepted, declined, cancelled or expired. An ended
  one is kept for 30 days, so that an owner sees who declined or never answered, and then
  purged. The audit log keeps what happened, without the email.
  *Extended on 2026-12-30, in #218:* the list shows the latest invitation of each email: one
  invited again after it was declined or expired is replaced there by its new invitation, even
  when that one is cancelled, and is still kept and purged as before.
- **The number of invitations is not limited**, except by the places in the plan
  ([0056](0056-an-invitation-holds-a-place-in-the-plan-until-it-ends.md)). What
  is limited is email to people who do not answer
  ([0059](0059-emails-are-limited-for-people-who-do-not-answer-not-invitations.md)).

## Alternatives considered

- **Add registered people at once, invite only the others.** One click fewer for them, and
  two ways to join, a membership nobody agreed to, and an answer that reveals who is
  registered.
- **Whoever has the link may accept.** Works for someone who uses another email here, and
  lets in whoever the email was forwarded to.
- **Join by registering with the invited email, without the link.** No link to lose, but
  registration does not verify the email: anyone who guesses it would get in.

## Consequences

- The API breaks: `feat(workspace)!`. Nothing outside the monolith calls the removed endpoint.
- Someone whose account has another email needs a new invitation to that email.
- A test or a script that needs a second member goes through an invitation, or through the
  fixtures.
- An owner may invite a second email of their own as an owner and, once removed, come back with
  it within 7 days. The other owners see the invitation in the list. Revisit when owners remove
  one another in a dispute: only the invitations to be an owner would then need cancelling.
- Invitations carry a workspace's name and a person's name to a stranger's mailbox, so they
  can carry an advertisement. [0059](0059-emails-are-limited-for-people-who-do-not-answer-not-invitations.md)
  bounds it.
- Registration still does not verify an email. Revisit when something other than an
  invitation starts to trust it.
