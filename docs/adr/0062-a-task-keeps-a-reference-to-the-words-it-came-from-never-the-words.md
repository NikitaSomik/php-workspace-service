# 0062. A task keeps a reference to the words it came from, never the words

- Status: accepted
- Date: 2026-12-30
- Implemented in: #217

## Context

Tasks are agreed on in meetings, and a recorded meeting has a transcript in Transcript
([0041](0041-transcripts-run-in-a-separate-python-service.md)). A member who creates a task
from what was said wants both ways back: from the task to the words, and from the transcript
to the tasks already made of it. The monolith keeps no meetings and no transcripts, and
Transcript has no id for a phrase: it answers with who said it and when, to the millisecond.

## Decision

- **A task may have an origin: the meeting, the user who spoke and the moment**
  (`origin: {meeting_id, user_id, said_at}`), all three or `null`. The words themselves are
  read from Transcript, which checks the access of whoever asks.
- **The origin is given when the task is created and never changes.** An update does not
  take it. Tasks created before have none.
- **Its format is checked, its truth is not.** The monolith does not ask Meet or Transcript
  whether the meeting exists or the words were said. A wrong origin leads nowhere and shows
  nobody anything they could not read before.
- **The moment is stored to the millisecond, in UTC**, in a `TIMESTAMP(3) WITH TIME ZONE`
  column through a Doctrine type of our own: Doctrine's drops the fraction, and the words
  would not be found again by it. A moment without a time zone, finer than a
  millisecond, or outside the years 2000 to 2999, is a `422`.
- **The tasks of a meeting are found with `filter[meeting]`**, among the tasks of the
  workspace and together with the other filters. The partial index
  `(workspace_id, origin_meeting_id)` holds only the tasks that have an origin.

## Alternatives considered

- **A copy of the words, sent by the client.** The quote would always be there, in one
  request. But anyone could put words in a colleague's mouth, and a transcript removed on
  request would live on in the tasks.
- **A copy the monolith fetches from Transcript.** Nothing to forge, but no task could be
  created from a transcript while Transcript is down, the monolith would call a service that
  calls it, and the copy would still outlive the transcript.
- **Asking Meet whether the meeting belongs to the workspace.** It guards against nothing:
  the origin gives no access. It would cost a call and a new way to fail.

## Consequences

- Showing the quote takes a request to Transcript, and without its answer the task shows no
  quote.
- A meeting is an id without a foreign key, as another module's records are
  ([0018](0018-modules-meet-through-contracts.md)); it may name a meeting of another
  workspace or none at all, and the client has to say that the words were not found.
- A transcript written again with other moments would leave its tasks pointing at nothing.
  A meeting has one transcript today; a way to write it again would make an id of the phrase
  necessary.
- Tasks from another source, such as a message, would need an origin of another kind, and
  this record would be revisited.
