# 0045. The meeting-access endpoint is asked with the member's access token, so that a token logged out is refused

- Status: proposed
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #PR

## Context

Logging out blocklists the access token in the monolith ([0005](0005-revocable-sessions.md)),
but Meet only verifies its signature and does not read the blocklist, so a logged-out token
opens Meet's read endpoints until it expires, at most 15 minutes
([0035](0035-access-tokens-signed-with-rs256.md)). Today the meeting-access endpoint is
asked with a user id and a service token
([0036](0036-meet-asks-the-monolith-for-permissions-and-limits.md)); it cannot tell a
logged-out token from a live one. Once Meet and Transcript keep answers
([0043](0043-the-services-keep-a-members-access-for-minutes-instead-of-asking-on-every-request.md)),
a lookup by user would also let a second device of the same user refill an answer that the
logged-out device then reuses.

## Decision

- **A service asks the meeting-access endpoint with the member's access token** as well as
  its own service token. The monolith takes the user from the token and refuses a token that
  is expired, badly signed or blocklisted, with `401`; the service passes that `401` on.
- **The member's token goes in a `Member-Access-Token` header**, on
  `GET /internal/v1/workspaces/{id}/meeting-access`. `Authorization` keeps the service
  token, as before, so neither service changes how it sends its own; the browser's cookie is
  not forwarded, so that no cookie counts on `/internal`.
- **A refused member token answers `401` with the code `member_access_token_refused`**; a
  refused service token answers `401` without a code. The service passes on the first and
  answers `503` to the second, which is its own misconfiguration, not the member's.
- **A token without `jti` is refused here**, although the public API accepts it: a logout
  blocks a token by its `jti`, so one without it could never be logged out.
- **Services keep answers per access token and workspace**, not per user and workspace,
  for at most the token's remaining life (0043).
- **Logging out publishes a fact, `LoggedOut`, naming the token's `jti`**, through the
  outbox, as a signal like those of [0044](0044-a-change-of-access-is-announced-to-the-services-as-a-signal-to-forget.md);
  a service forgets every answer it keeps for that token. Its name and shape are settled with
  the other messages between services.
- **The service token stays.** Without it, any holder of a user's token on the private
  network could ask the internal endpoint; with both, a leaked service token alone answers
  nothing.

## Alternatives considered

- **Leave logout to the token's expiry, as 0035 accepted.** Nothing to build, but a token
  stolen before logout keeps opening Meet and Transcript for up to 15 minutes.
- **The services read Lexik's blocklist in Redis.** Logout at once, but each service would
  depend on how a PHP library names its keys (0035 turned it down for that).
- **Keep answers per user, and forget all of a user's answers on logout.** Simpler keys, but
  the user's other device refills the answer at once and the logged-out token passes on it.

## Consequences

- A logged-out token stops opening Meet and Transcript within seconds, and at the first miss
  whatever happens to the signal. When implemented, 0035 gets a dated note.
- Misses are one per token and workspace, so a member's answer is asked again after every
  refresh of the access token, every 15 minutes; that is the 11 requests a second per
  instance of 0043.
- The internal endpoint changes its contract: its path stops naming the user, and both
  services change their adapter. Released monolith first, with the old form accepted until
  both services have moved.
