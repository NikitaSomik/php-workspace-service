# 0050. An internal endpoint's answers have a schema and samples in `docs/messages`, and the services' fakes answer only with them

- Status: accepted
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #174

## Context

Meet and Transcript ask one endpoint of the monolith,
`GET /internal/v1/workspaces/{id}/meeting-access`
([0036](0036-meet-asks-the-monolith-for-permissions-and-limits.md),
[0042](0042-transcript-asks-the-meeting-access-endpoint-with-its-own-token.md),
[0045](0045-the-meeting-access-endpoint-is-asked-with-the-members-access-token.md)). Their
tests replace the monolith with a fake HTTP server, and each fake's answers are JSON written
by hand: `fakeMonolith` in Meet's `internal/httpapi/stand_test.go`, the inline servers of
its `internal/monolith/access_test.go`, `FakeMonolith` in Transcript's `tests/monolith.py`.
Nothing ties them to what the monolith answers. The only link is a comment in Transcript
naming `MeetingAccessOfMemberTokenTest`.

The endpoint is not in `docs/openapi.json`, which documents the public API. What it answers
is pinned only by the monolith's own tests:

- `200` with `{"permissions": [...], "limits": {"participants": ..., "minutes": ...}}` for a
  member, and `"limits": null` while the limits are switched off (`BILLING_LIMITS=off`);
- `200` with `{"permissions": [], "limits": null}` for someone who is not a member, and for a
  workspace that does not exist;
- `401` with the code `member_access_token_refused` for a member's token logged out,
  expired or badly signed;
- `401` without a code for a service token the monolith does not hold. Meet tells this one
  from the one before: the first is told to the member, the second is Meet's
  misconfiguration.

If the monolith renamed a key, changed the shape of `limits` or dropped the code, the
services' tests would stay green against their fakes, and the services would answer `503`
in production. The fake would test a behaviour that does not exist: a mock drift.

The signals already have the cure
([0046](0046-a-signal-for-the-services-leaves-as-json-under-a-type-name-of-ours.md)): a
schema and a sample per message in `docs/messages/`, a test of the monolith pinning the
body against the sample and the sample against the schema, and a copy in each service that
its CI compares with the monolith's `main`. That CI runs only on a push to the service's
`main` and on its pull requests, so a change in the monolith is seen at the service's next
pull request, not the day it happens, as 0046 says.

## Decision

- **Each answer the services tell apart has a sample in `docs/messages/`**, named after the
  endpoint and the answer:
  `workspace.meeting_access.member.sample.json`,
  `workspace.meeting_access.member_without_limits.sample.json`,
  `workspace.meeting_access.not_a_member.sample.json`,
  `workspace.meeting_access.members_token_refused.sample.json`,
  `workspace.meeting_access.service_token_refused.sample.json`. Each sample holds the
  status beside the body, `{"status": 401, "body": {...}}`, so that a fake answers from one
  file.
- **Two schemas close them**: `workspace.meeting_access.schema.json` for the answer `200`,
  `workspace.meeting_access.refused.schema.json` for the error document of a `401`; draft-07,
  `additionalProperties: false`, as in 0046. They describe the body. In the first, the
  permission is an `enum` of the values the endpoint sends; in the second, the `code` is an
  `enum`, optional, since the refused service token carries none.
- **A test of the monolith pins each real answer against its sample**, and each sample
  against its schema, as `AccessSignalWireFormTest` does for the signals. A change of an
  answer is a change of its sample and its schema in the same pull request.
- **A service's fake of the monolith answers only with these samples.** It loads the
  sample and may replace the values of the fields it holds, such as the permissions or the
  limits; a helper refuses a field the sample does not hold. The service validates nothing
  against the schema at runtime, and its tests need no JSON Schema library.
- **The service keeps a copy, as 0046 says, and compares it with the monolith's `main` on
  each pull request, on a push to its `main` and once a day**, byte for byte, every file of
  the copy, the answers' and the signals'. The comparison is a workflow of its own: a change
  in the monolith turns the service red the next morning, not at its next pull request.

## Alternatives considered

- **Consumer-driven contracts with Pact.** The textbook answer, but it needs a broker and a
  library in PHP, Go and Python, for one endpoint and two consumers.
- **An end-to-end test against the real monolith in the services' CI.** Catches every
  drift, but each service's CI then builds and seeds the monolith, and depends on its
  repository being green.
- **The services fetch the samples from the monolith in their tests, with no copy.** No
  copy to keep, but a test fails without the network, and a change in the monolith breaks a
  service's `main` with no pull request of its own to fix it in.
- **The monolith's CI fetches the services' copies and compares them.** Sees a drift before
  the merge, but an added field would block the monolith's pull request until every copy
  was updated, while the copy can only follow the monolith's `main`.
- **The endpoint in `docs/openapi.json`.** It is internal: nginx keeps it from the browser,
  and the public document would describe a route no client may call.
- **A sample for the answer `200` only.** Less to keep, but the `401` with its code is the
  answer easiest to break unseen, and the one on which Meet tells a refused member from its
  own misconfiguration.
- **Fakes that build any answer and validate it against the schema.** Free to shape each
  case, but a JSON Schema library in Go and in Python, and a shape that comes from the test
  rather than from the monolith.

## Consequences

- A new internal endpoint, or a new answer of one the services tell apart, is a schema, a
  sample, a case of the monolith's test and then a copy in each service that reads it.
- The services' fakes lose freedom: an answer the monolith cannot give cannot be faked, so a
  test of a misbehaving monolith (a body cut short, a `500`) says so in its name and keeps
  its own bytes.
- Meet and Transcript each carry a daily workflow; a red one means the monolith changed an
  answer or a signal and the copy has to follow. GitHub stops a schedule in a public
  repository after 60 days without activity there, and tells only whoever last changed the
  schedule: a service left alone that long compares again at its next pull request.
- When the switch `BILLING_LIMITS` goes, `"limits": null` is no answer the monolith can give
  a member any more: the sample `member_without_limits` and its case go with it, and the
  services' comparison fails on the missing file, which tells them to drop it too.
- The old `GET /internal/v1/workspaces/{id}/members/{userId}/meeting-access` gets no samples:
  no service asks it since 0045.
- Revisit when a third consumer or a second internal endpoint makes the copies a chore: a
  shared contract package, or Pact, would then pay for itself.
