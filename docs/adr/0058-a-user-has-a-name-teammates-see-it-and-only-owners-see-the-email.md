# 0058. A user has a name: teammates see it, and only owners see the email

- Status: proposed
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #PR

## Context

A user is an id, an email and a password. A list of members shows ids and roles, a task's
assignee is a number, and an email about an assignment cannot say who made it, because the
API never shows one user another's email and there is no other name
([0024](0024-the-assignee-is-told-by-email-from-the-worker.md)). An invitation has to say who
invites, and a screen has to say who works on a task.

## Decision

- **A name is required at registration**, 1 to 100 characters without line breaks or other
  control characters, those that change the direction of the text included, and with a letter
  or a digit, not unique, changed in the profile. A line break or a reversed text would let a
  name forge the text of an email, and a name of invisible characters would show nobody. `Auth` owns it and gives it through `UserDirectory`, many users in one call.
- **Every member of a workspace sees the names of its members.**
- **The email of a member is given only to who may `manage_workspace`.** Owners invite by
  email, so they need it to tell who is who. Everyone sees their own.
- **Names are read when they are shown**, not copied into other modules' tables.
- **Existing accounts get the name "User <id>"** in the migration.

## Alternatives considered

- **Every member sees every email.** Tells two people of the same name apart, and shows
  addresses to viewers, who may be guests.
- **A name taken from the email.** No new field, and part of the address becomes public.
- **An optional name.** Registration is one field shorter, and every screen needs a second way
  to show a person.

## Consequences

- Registration breaks for clients that send no name: `feat(auth)!`.
- Two members of the same name look alike to a member who is not an owner. Revisit when a team
  reports it; a picture is the usual answer.
- The email about an assignment may now say who assigned the task.
- Meet and Transcript keep only ids; the frontend takes names from the list of members, and
  someone who has left has no name there.
