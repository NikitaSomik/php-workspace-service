# 0057. The worker creates an invitation's link as it sends the email, and only its hash is kept

- Status: proposed
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #PR

## Context

The email is sent by the worker, from a fact that waits in the outbox and the queue
([0024](0024-the-assignee-is-told-by-email-from-the-worker.md),
[0040](0040-a-fact-is-written-to-the-outbox-in-the-transaction-of-its-change.md)). The link
lets its holder into a workspace, so it is a secret. Created in the request, it would have
to travel in the fact and lie readable in the outbox, the queue and `failed`.

## Decision

- **The fact names the invitation, never its link.** `Workspace\Contract\InvitationSent`
  carries ids; sending again publishes it again.
- **`Notification` asks `Workspace` for a new link through a contract while it handles the
  fact.** The link is 256 random bits; the invitation keeps its SHA-256, as refresh tokens
  do. An invitation that is gone or expired gets no link, and nothing is sent.
- **A new link replaces the old one.** After sending again only the newest email works.
- **The secret sits in the fragment of the address**, `…/invitation#…`, which a browser does
  not send to a server. The frontend posts it in a request body, to see the invitation, to
  accept it or to decline it, so it reaches no access log.
- **Seeing an invitation needs the link and no account.** It shows the workspace's name, who
  invites, the role and the invited email, for the registration form.
- **The frontend's address is configuration**, one setting for every link in an email.

## Alternatives considered

- **Create the link in the request and carry it in the fact.** Simpler, and a readable
  secret in three places, one of which keeps messages until someone clears them.
- **Derive the link from the id with a signature, storing nothing.** The worker could repeat
  it at will, but it needs one more key to keep and rotate, and replacing a link still needs
  something stored.
- **Send the email from the request.** No fact, and the request waits for the mail server and
  fails with it.

## Consequences

- If the worker dies after the mail server took the email and before the commit, the email is
  sent again and only the second link works.
- An invitation exists for a moment without a link. If the email fails for good, the message
  waits in `failed`; the owner sees the invitation waiting and can send it again.
- `Notification` changes a row of `Workspace` through its contract. It is the first contract
  method there that writes, and a new dependency in `deptrac.php`: `Notification` may use
  `Workspace`'s contract.
