# 0042. Transcript asks the internal meeting-access endpoint, with a service token of its own

- Status: accepted
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #155

## Context

Whoever may `view` a workspace may read the transcripts of its meetings
([py-transcript-service 0007](https://github.com/NikitaSomik/py-transcript-service/blob/main/docs/adr/0007-a-transcript-is-read-by-a-member-who-may-view-the-workspace.md)).
Meet already learns a member's permissions from
`/internal/v1/workspaces/{id}/members/{userId}/meeting-access`, authenticated by
`MEET_SERVICE_TOKEN` ([0036](0036-meet-asks-the-monolith-for-permissions-and-limits.md)).

## Decision

- **Transcript asks the same endpoint**: the answer's permissions are what it needs; it
  reads no limits from it.
- **Transcript has its own service token, `TRANSCRIPT_SERVICE_TOKEN`**, accepted on
  `/internal` beside Meet's. Each token can be changed or revoked alone, and the logs tell
  the callers apart.
- Everything else of 0036 holds for Transcript: the endpoint stays internal, nothing is
  kept for the next request, and when the monolith does not answer Transcript refuses with
  `503`.

## Alternatives considered

- **Sharing Meet's token.** Nothing to add here, but a token leaked from either service
  opens the endpoint to both, and the callers cannot be told apart.
- **An endpoint of its own for transcripts.** It would answer the same permissions under a
  second route.
- **Asking Meet whether the user may read the meeting.** Meet would become a proxy of the
  monolith's answer, with two calls per read and two services to fail.

## Consequences

- One more secret to hold in two environments.
- The endpoint's name says meetings while it serves transcripts too; it stays right for as
  long as a transcript is a meeting's.
