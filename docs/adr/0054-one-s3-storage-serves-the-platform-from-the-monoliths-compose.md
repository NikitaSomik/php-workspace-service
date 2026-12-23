# 0054. One S3 storage serves the whole platform, run by the monolith's compose, with a bucket for each kind of file

- Status: accepted
- Date: YYYY-MM-DD — when the decision reached `main`, taken from git history
- Implemented in: #193, #PR

## Context

A recorded meeting passes from one service to another as files: LiveKit's Egress, run by
Meet, writes each participant's audio
([go-meet-service 0005](https://github.com/NikitaSomik/go-meet-service/blob/main/docs/adr/0005-the-creator-may-record-a-meeting-and-meet-hands-the-recording-to-transcript.md)),
and Transcript reads it and deletes it
([py-transcript-service 0006](https://github.com/NikitaSomik/py-transcript-service/blob/main/docs/adr/0006-audio-is-read-through-audiostore-and-deleted-once-the-job-is-final.md)).
Both must reach the same storage. The only one so far is the RustFS in Transcript's own
compose, on a network Meet is not on, and nothing creates its bucket.

The services already meet on `workspace-network`, which this repository's compose creates
with nginx and RabbitMQ on it. Docker gives every container on a network a name there: on
two networks set up like the platform's, a container on the shared one that looked up
`worker` was given the monolith's worker and Transcript's together.

## Decision

- **One S3 storage serves the platform.** It runs in this repository's compose, on
  `workspace-network`, under the name `s3`. Development runs RustFS, as Transcript does
  ([py-transcript-service 0011](https://github.com/NikitaSomik/py-transcript-service/blob/main/docs/adr/0011-recordings-are-kept-in-s3-storage-run-by-rustfs-in-development.md)).
- **The server is shared, the buckets are not.** A bucket holds one kind of file. The
  first is `recordings`: Egress writes it, Transcript reads it and empties it. Files of
  another kind get a bucket of their own.
- **A bucket is not versioned.** Transcript deletes a recording by its key, and a versioned
  bucket would keep the audio as an older version
  ([py-transcript-service 0011](https://github.com/NikitaSomik/py-transcript-service/blob/main/docs/adr/0011-recordings-are-kept-in-s3-storage-run-by-rustfs-in-development.md)).
- **A one-shot container creates the buckets** when the stack starts, and changes nothing
  when they exist. No service creates a bucket.
- **Development uses one key for everyone.** Production gives each user of a bucket its own
  key with only the rights it needs: Egress writes to `recordings`, Transcript reads and
  deletes there, Meet has no key.
- **A service that needs the storage joins `workspace-network`** by its
  `compose.monolith.yaml`, as Meet does. A container whose name in its own compose is taken
  there also gets one that says whose it is: Transcript's worker is `transcript-worker`.
- **Transcript keeps a RustFS of its own** for its tests and for running alone. Beside the
  monolith it uses the shared one.
- **Production takes a managed S3 storage.** Only the address and the keys change.

## Alternatives considered

- **A storage for each service.** Nothing shared, but every recording would be copied from
  Meet's to Transcript's, with retries of its own and two copies of a voice to delete.
- **An infrastructure layer of its own**, a compose or a repository that runs the storage
  and later the observability stack. The cleanest owner, but one more thing to start before
  anything works, for a single container today.
- **A second shared network for the storage alone.** Transcript's worker would not be on a
  network with the monolith's database and Redis, and the double `worker` would not arise,
  but every service would join one more network, and the names are settled by an alias.

## Consequences

- When the storage is down, nothing is recorded or transcribed. Meetings themselves go on.
- Meet records only beside the monolith's stack; alone it runs without Egress.
- Transcript's worker can reach the monolith's database and Redis over the network, as Meet
  can already. In development nothing keeps it out: the database's password is a default
  in a tracked file, and Redis, which holds the cache, the blocklist of logged-out tokens
  and the rate limits, has none. Production has to close both.
- In development one key opens every bucket, so a service that touches another's files is
  caught by review, not by the storage.
- Revisit where it runs with the first deploy, or when the observability stack is built,
  whichever comes first: both ask for a layer that belongs to no service.
