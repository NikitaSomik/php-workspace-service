# 0061. A forgotten password is replaced through a link sent to the user's email

- Status: accepted
- Date: 2026-12-26
- Implemented in: #209, #210

## Context

Whoever forgets their password loses their account: nothing here replaces one
([0002](0002-authentication-inside-the-application.md) names it among what a provider would
have given us). The only proof of who someone is that we can ask for is their mailbox. The
way back in is also a way to break in, so it must not tell a stranger who has an account,
flood a mailbox, or leave a thief signed in.

## Decision

- **Asking for a link always answers `202`**, whether the email has an account or not. The
  text on the screen says that a letter comes if there is an account.
- **The link follows [0057](0057-the-worker-creates-an-invitations-link-as-it-sends-the-email.md).**
  The fact names the user; the worker creates the link as it sends the email; only its
  SHA-256 is kept; the secret sits in the fragment of the address.
- **A link lives for an hour from the moment it was asked for and works once.** A letter
  that is late by more than that, or than the letter of a later request, is not sent. A user
  has at most one link: a new one replaces the old one. A used link keeps its row until
  then, so that the letter of an older request is still found late. A link that is unknown,
  used, replaced or expired answers `404`; a password that is refused (`422`) does not spend
  it.
- **About 3 letters an hour go to one user.** Beyond that the answer is still `202`,
  nothing is sent, and the last link keeps working. Requests from one IP are limited too,
  and answer `429`, which says nothing about an account. A new password starts the user's
  count anew: an owner told of a change they did not make can ask for a link at once.
- **The new password passes the checks of registration**
  ([0026](0026-new-passwords-checked-against-known-breaches.md)).
- **A new password ends every session of the user**, on all devices, in the same
  transaction. An access token already issued lives out its 15 minutes at most, as
  [0005](0005-revocable-sessions.md) accepts.
- **It does not sign the user in.** They sign in with the new password, as always.
- **The user gets a letter that their password was changed**, so that an owner who did not
  do it learns of it.

## Alternatives considered

- **Answer that the email has no account.** Someone who mistyped it would see it at once.
  Lost because anyone could check who is registered. Registration already gives that away
  with its `409`; this would be a second place, and without a password to invent.
- **End the access tokens at once as well.** A stolen one would stop within seconds. It
  takes a column, a check in every request and a new signal for Meet and Transcript, for the
  last 15 minutes of a rare case.
- **Leave the other sessions alone.** Nobody is signed out of their phone, and neither is
  whoever stole the password.
- **Sign the user in with the link.** One step less, and a second way to sign in that needs
  the same limits and logs as the first. The
  [OWASP cheat sheet](https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html)
  advises against it.
- **`symfonycasts/reset-password-bundle`.** Maintained, and it hashes its tokens and expires
  them. It covers the token only: the answer that hides the account, the worker, the
  sessions and the letters would still be ours, and the link would work differently from an
  invitation's.
- **Change the password in the profile, by the old one, in the same work.** Not needed now:
  a signed-in user can go through the link. Revisit when users ask for it, or together with
  the list of sessions.

## Consequences

- Whoever reads the user's mailbox can take the account over. A second factor would be the
  answer; it is not built.
- Someone who registered with another person's email loses the account when that person
  resets the password: their mailbox decides.
- Someone who mistyped their email waits for a letter that does not come.
- A request for an existing account does slightly more work than one for an unknown email.
  Timing it tells no more than registration already does.
- A stranger can make us send a user 3 letters an hour. Revisit the number if users complain.
- The limit is Symfony's sliding window without a lock: it lets a fourth letter through now
  and then. It guards a mailbox, not money.
- A sign-in with the old password in the very moment it is replaced may keep its session: it
  checked the password before the change and stored its session after. Closing it takes a lock
  in every sign-in. It cannot bring the old password back: a sign-in renews an outdated hash
  only while the stored one is the one it checked.
- `Notification` changes a row of `Auth` through its contract, as it does with an
  invitation's link.
- Revisit the 15 minutes left to an access token with the first stolen account, or when the
  list of sessions is built.
