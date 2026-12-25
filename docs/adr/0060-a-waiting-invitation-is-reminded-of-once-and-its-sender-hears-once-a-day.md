# 0060. A waiting invitation is reminded of once, and its sender hears once a day of those that failed

- Status: proposed
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #PR

## Context

An invitation lives 7 days
([0055](0055-a-person-joins-a-workspace-by-accepting-an-invitation-sent-to-their-email.md)) and
holds a place meanwhile. People miss an email, and an owner does not open the list of
invitations every day to see who declined or never answered.

## Decision

- **The person invited gets one reminder, two days before the invitation expires**, if it still
  waits. It counts among the messages of
  [0059](0059-emails-are-limited-for-people-who-do-not-answer-not-invitations.md).
- **Whoever sent the invitation gets an email only when there is something to do:** once a day,
  one summary of theirs that were declined or expired, and only while they may still
  `manage_workspace`.
- **Nobody is emailed about an accepted invitation.** Fifty people joining would be fifty
  emails, and the list of members shows them.
- **Both run from Symfony Scheduler**, which the application does not have yet. They come after
  the first launch.

## Alternatives considered

- **An email to the owner for each answer.** Immediate, and noise exactly when a team is
  joining.
- **Several reminders.** More people answer, and more of them report the message as spam.
- **No reminder.** Nothing to schedule, and the owner has to notice and send again.

## Consequences

- Until this is built, the owner learns of a declined or expired invitation from the list only.
- The reminder needs a new link, since only the hash of the first is kept
  ([0057](0057-the-worker-creates-an-invitations-link-as-it-sends-the-email.md)); the link in the
  first email stops working then.
