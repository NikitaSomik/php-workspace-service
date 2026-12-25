#!/usr/bin/env bash
# Drives the running monolith as a client would: two users, a workspace, a task, and the
# other user refused it. Prints each step; exits 1 at the first unexpected status.
set -euo pipefail
BASE=${BASE:-http://localhost}
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

expect() {
  local want=$1 step=$2
  shift 2
  local got
  got=$(curl -s -o "$WORK/body" -w '%{http_code}' -H 'Content-Type: application/json' -H "Origin: $BASE" "$@")
  echo "$step: $got"
  if [ "$got" != "$want" ]; then
    echo "expected $want, got: $(head -c 500 "$WORK/body")" >&2
    exit 1
  fi
}
field() { python3 -c 'import json,sys; d=json.load(open(sys.argv[1]))["data"]; print(eval(sys.argv[2]))' "$WORK/body" "$1"; }

# The monolith lets an address register ten users an hour, so each run logs in the same two
# users and registers them only when they do not exist yet.
for who in owner stranger; do
  credentials="{\"name\":\"Smoke $who\",\"email\":\"smoke-$who@example.com\",\"password\":\"correct-horse-battery-staple\"}"
  status=$(curl -s -o /dev/null -w '%{http_code}' -c "$WORK/$who" -H 'Content-Type: application/json' -d "$credentials" "$BASE/api/v1/auth/login")
  if [ "$status" != 204 ]; then
    expect 201 "register $who in the monolith" -d "$credentials" "$BASE/api/v1/auth/register"
    expect 204 "log in $who" -c "$WORK/$who" -d "$credentials" "$BASE/api/v1/auth/login"
  else
    echo "log in $who: 204"
  fi
done

expect 201 "create a workspace" -b "$WORK/owner" -d '{"name":"Ærøskøbing"}' "$BASE/api/v1/workspaces"
workspace=$(field 'd["id"]')
expect 201 "create a task" -b "$WORK/owner" -d '{"title":"Prüfung"}' "$BASE/api/v1/workspaces/$workspace/tasks"
task=$(field 'd["id"]')
expect 200 "read the task" -b "$WORK/owner" "$BASE/api/v1/tasks/$task"
expect 404 "the stranger reads the task" -b "$WORK/stranger" "$BASE/api/v1/tasks/$task"
echo "workspace $workspace, task $task"
