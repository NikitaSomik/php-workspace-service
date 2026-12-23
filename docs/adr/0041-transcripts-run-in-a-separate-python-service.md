# 0041. Transcripts of meetings run in a separate Python service, Transcript, behind the same origin

- Status: accepted
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #PR

## Context

Meetings run in Meet ([0034](0034-meetings-run-in-a-separate-go-service.md)), which now
records them when their creator chooses
([go-meet-service 0005](https://github.com/NikitaSomik/go-meet-service/blob/main/docs/adr/0005-the-creator-may-record-a-meeting-and-meet-hands-the-recording-to-transcript.md)).
Turning the recordings into text needs a speech model; the open ones and the libraries
around them live in Python. The project means to show a Python service beside the PHP
monolith and the Go service.

## Decision

- **Transcripts live in their own service, Transcript, written in Python, in its own
  repository** (`py-transcript-service`). Its own decisions are recorded there.
- **Transcript keeps its data in its own database**, under its own user with no grant on
  the monolith's or Meet's tables, and refers to users, workspaces and meetings by id,
  without a foreign key ([0018](0018-modules-meet-through-contracts.md)).
- **It is public behind the same nginx and origin**, so the `access_token` cookie reaches
  it as it reaches Meet. nginx sends `GET /api/v1/meetings/{id}/transcript` to Transcript,
  with a location written before Meet's, since nginx takes the first regular expression
  that matches; the rest of `/api/v1/meetings` stays Meet's.
- **It speaks the same API**: JSON:API responses, plain JSON request bodies
  ([0008](0008-json-api-responses-plain-json-requests.md)), `404` for what is out of reach
  ([0011](0011-foreign-task-answers-404.md)).

## Alternatives considered

- **A module of this monolith.** One process less, but the model's CPU and memory would sit
  in the PHP workers' containers, and the speech libraries are not PHP's.
- **Inside Meet.** The Go service would carry a Python model or a binding to one, and the
  owner of meetings would own transcripts too.
- **A prefix of its own, `/api/v1/transcripts`.** One prefix per service in nginx, but a
  transcript, which belongs to one meeting, would be addressed apart from it.

## Consequences

- A third service to build, deploy and watch, with its own database and worker.
- nginx's order of locations now matters for `/api/v1/meetings`. No automated test covers the
  three services together, so a change of it is checked by hand on both paths.
