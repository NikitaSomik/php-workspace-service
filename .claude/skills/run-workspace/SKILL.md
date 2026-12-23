---
name: run-workspace
description: Start the monolith (php-workspace-service) and drive it over HTTP - users, a workspace, a task, a refused stranger - locally or in a Claude Code cloud session. Use to see a change working in the running app, for /run and /verify, and before Meet or Transcript are started beside it.
---

# Run the monolith

The monolith answers on `http://localhost` (nginx, port 80). Its internal endpoints answer
only inside Docker, on `nginx:8080`. Mailpit is on `http://127.0.0.1:8025`, RabbitMQ's
console on `http://127.0.0.1:15672` (`guest` / `guest`), the S3 storage on
`http://127.0.0.1:9000`, its console on `http://127.0.0.1:9001/rustfs/console/` (`workspace` /
`workspace-secret`); `S3_HOST_PORT` and `S3_CONSOLE_HOST_PORT` move these two ports.

## Start

Locally, the first time, as the README's Quick start says:

```sh
make build
make up
docker compose exec app php bin/console lexik:jwt:generate-keypair
make migrate
```

Then `make up` alone. Meet and Transcript need two tokens in `.env.local`; add them once:

```sh
for token in MEET_SERVICE_TOKEN TRANSCRIPT_SERVICE_TOKEN; do
  grep -q "^$token=" .env.local 2>/dev/null || echo "$token=$(openssl rand -hex 32)" >> .env.local
done
```

In a cloud session (`CLAUDE_CODE_REMOTE=true`) Docker is installed but not started, Docker
Hub limits the session's address, and Alpine's CDN is closed, so `make build` fails there.
Run instead, from the repository root:

```sh
.claude/skills/run-workspace/cloud-up.sh
```

It starts Docker with `mirror.gcr.io` as its registry mirror, builds an Ubuntu image with
PHP 8.5 in place of `docker/php`, installs `vendor/`, writes the tokens and the key pair,
starts the stack and runs the migrations. It takes about five minutes the first time and
seconds after; run it again at any time. It refuses to run outside a cloud session, where
it would replace the local app image and Docker's settings.

Ready means `docker compose ps` shows every service `Up`, a request to
`http://localhost/api/v1/profile` answers `401`, and the buckets were created: locally
`docker compose ps -a s3-buckets` shows `Exited (0)`; in a cloud session `cloud-up.sh` stops
with an error when they were not.

## Drive it

```sh
.claude/skills/run-workspace/smoke.sh
```

It logs in two users, `smoke-owner@example.com` and `smoke-stranger@example.com`,
registering them on the first run, creates a workspace and a task as the first, reads the
task, and checks that the second user gets `404` for it. Each step prints its status; the
script exits `1` at the first unexpected one, with the body. It can be run again on the
same database. Registration is limited to ten users an hour per address; a `429` there is
cleared with `docker compose exec app php bin/console cache:pool:clear cache.rate_limiter`.

For the change at hand, add the requests that reach it, in the same way: `curl` with the
cookie jar of a logged-in user (`-c` at login, `-b` after), `Content-Type:
application/json`, and `Origin: http://localhost` on a request that changes something.
Email addresses must be ASCII: the validator refuses `MÜLLER@example.com`.

## Stop

```sh
make down
```

Never `docker compose down -v`: it deletes the database and the stored files.

## When it fails

- `502` from nginx: the app container is not up yet, or, in a cloud session, an image built
  by an older `cloud-up.sh` that serves php-fpm on a socket; remove the image
  (`docker rmi workspace-app`) and run `cloud-up.sh` again.
- `401` on login right after `make up`: the key pair is missing; generate it as above.
- An internal endpoint answering `401` to Meet or Transcript: their `.env.local` holds a
  different token than this one's.
