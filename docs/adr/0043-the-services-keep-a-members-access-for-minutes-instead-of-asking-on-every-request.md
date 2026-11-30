# 0043. Meet and Transcript keep a member's access for minutes, instead of asking the monolith on every request

- Status: proposed — supersedes in part [0036](0036-meet-asks-the-monolith-for-permissions-and-limits.md)
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #PR

## Context

Meet asks the monolith's meeting-access endpoint on every start, read and join, and keeps
no answer for the next request ([0036](0036-meet-asks-the-monolith-for-permissions-and-limits.md));
Transcript asks it on every read of a transcript. The monolith's load then grows with every
request the services take, not with the people using them. A load model of 10,000 active
users, two requests a minute each and a fivefold peak when meetings start on the hour puts
about 333 requests a second on PHP on average and 1,700 at the peak, each 10–20 ms of a
PHP-FPM worker (an estimate, not a measurement). The monolith's latency at the 99th
percentile also becomes the services'.

Who a member is, what they may do in a workspace and what its plan allows stay the
monolith's to decide ([0019](0019-workspaces-members-and-roles.md), [0022](0022-code-asks-for-a-permission.md),
[0031](0031-billing-on-stripe-by-plan-tiers.md)). The browser keeps only the HttpOnly
`access_token` cookie ([0004](0004-access-token-in-httponly-cookie.md)), and no token that
an XSS could read may be added to it. The services' independence is bounded anyway: only
the monolith refreshes the access token, so without it a user loses every service within
15 minutes, whatever the services keep.

## Decision

- **A service keeps the monolith's answer about a member in its own memory and reuses it**
  until it expires. The answer is the same as today: the member's permissions in the
  workspace and the plan's limits for a meeting.
- **It is kept for at most 5 minutes**, and, once it is kept per access token
  ([0045](0045-the-meeting-access-endpoint-is-asked-with-the-members-access-token.md)),
  never past that token's expiry. Once the monolith signals changes of access
  ([0044](0044-a-change-of-access-is-announced-to-the-services-as-a-signal-to-forget.md)),
  the time grows to 15 minutes, which only bounds an answer whose signal was lost.
- **A refusal (not a member, or no permission) is kept for 30 seconds**, so that someone
  trying workspace ids one after another does not turn each try into a request to PHP.
- **The monolith is still the only one that decides.** A service keeps no table of members,
  roles or plans, and never derives a permission from a role.
- **A miss with no answer is still refused.** When the monolith does not answer within the
  service's timeout, or answers an error, the request is refused with `503`, as 0036 says;
  answers already kept go on serving.
- **The endpoint does not change** for this decision: the same path, the same service token,
  the same JSON.

## Alternatives considered

- **Ask on every request (0036 as it is).** Revocation at once and nothing to keep, but the
  monolith's load and latency follow every request to Meet and Transcript.
- **Permissions of every workspace in the access token.** No call at all, but the cookie
  holding one entry per workspace passes the browser's 4 KB limit at about twenty
  workspaces, and the map is stale for the token's 15 minutes.
- **A pass for one workspace issued by the monolith and sent by the client** (token
  exchange). No call from the services, but the pass has to live in JavaScript as a Bearer
  token, which an XSS can read; in an HttpOnly cookie it would be one cookie per workspace,
  all sent on every request, because `/api/v1/meetings/{id}` does not name the workspace.
- **A copy of members, roles and plans in each service, fed by events.** No call at all and
  revocation in seconds, but two tables to load from a snapshot, keep in order without an
  ordered outbox, and reconcile when they drift; a drift would go unnoticed. The
  independence it buys stops at the access token's 15 minutes.
- **The monolith writes access into a Redis that the services read.** Integration through a
  shared store: key names become a contract without a version, and every service can read
  every user's access.
- **A gateway that asks the monolith before Meet or Transcript.** It does not know which
  workspace a meeting belongs to; Meet does. It would carry identity, which the RS256
  token already does.
- **A relationship-based permission service (SpiceDB, OpenFGA) or OPA with data bundles.**
  A new critical cluster, written twice from the monolith, for three roles per workspace;
  OPA's bundles would be a copy of all memberships in every sidecar.

## Consequences

- The monolith's load follows active users, not requests: with the model above and one
  workspace per active user, at most about 33 requests a second per instance of a service
  while answers live 5 minutes, about 11 once they live 15; each further workspace a user
  works in at the same time adds as many again.
- A role changed or a member removed takes effect in a service within 5 minutes until the
  signals of 0044 exist. A meeting already joined is not ended, as before
  ([0035](0035-access-tokens-signed-with-rs256.md)).
- While the monolith is down, members whose answer is kept go on for up to its lifetime;
  a member without one gets `503`, as everyone does today.
- Each instance has its own memory, so a deploy starts empty and misses multiply with
  instances. Revisit with a cache owned by the service (its own Redis, not the
  monolith's) at more than five instances of one service or more than 300 misses a second
  on the monolith.
- Revisit the whole approach when access is given per meeting or transcript rather than
  per workspace, such as a guest invited to one meeting.
