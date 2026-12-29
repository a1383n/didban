#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
agent=${AGENT_BIN:-../didban-agent/didban-agent}
tmp=$(mktemp -d)
pids=()
cleanup() {
 for pid in "${pids[@]}"; do kill "$pid" 2>/dev/null || true; done
 python3 -c 'import shutil,sys;shutil.rmtree(sys.argv[1])' "$tmp"
}
trap cleanup EXIT
export DB_URL="" DB_CONNECTION=sqlite DB_DATABASE="$tmp/demo.sqlite" APP_ENV=testing APP_DEBUG=false QUEUE_CONNECTION=database CACHE_STORE=array BROADCAST_CONNECTION=null MAIL_MAILER=smtp MAIL_URL=null MAIL_HOST=127.0.0.1 MAIL_PORT=19091 MAIL_USERNAME=null MAIL_PASSWORD=null MAIL_SCHEME=smtp DIDBAN_WEBHOOK="" TELEGRAM_TOKEN=""
touch "$DB_DATABASE"
php artisan migrate --no-interaction >/dev/null
python3 tests/demo_receiver.py "$tmp" >"$tmp/receiver" 2>&1 & receiver=$!
pids+=($receiver)
printf '%s\n' "$(openssl rand -hex 18)" | php artisan didban:user demo@example.test --admin
export DIDBAN_SERVER=http://127.0.0.1:18081
start_server() {
 php -S 127.0.0.1:18080 -t public >"$tmp/server" 2>&1 & serverpid=$!
 pids+=("$serverpid")
}
start_server
php artisan queue:work --sleep=1 --no-interaction >"$tmp/queue" 2>&1 & pids+=($!)
target() {
 python3 tests/demo_target.py >"$tmp/http" 2>&1 & targetpid=$!
 pids+=($targetpid)
 sleep 1
 kill -0 "$targetpid" "$serverpid"
}
target
kill -0 "$receiver"
unset DIDBAN_AGENT_TOKEN
for region in simulated-east simulated-west; do
 invitation=$(php artisan didban:invite "$region" "$region" --no-interaction)
 DIDBAN_AGENT_TOKEN="$invitation" "$agent" enroll --server "$DIDBAN_SERVER" --token-file "$tmp/$region.token"
done
start_agent() {
 DIDBAN_BUFFER="$tmp/$1" "$agent" run --config ../didban-agent/demo.yaml --token-file "$tmp/$1.token" &
 agentpid=$!
 pids+=("$agentpid")
}
start_agent simulated-east
east=$agentpid
start_agent simulated-west
west=$agentpid
php artisan didban:demo --no-interaction
verify() {
 php artisan didban:tick --no-interaction
 sleep 8
 python3 - "$DB_DATABASE" "$1" <<'PY'
import sqlite3,sys,pathlib
db=sqlite3.connect(sys.argv[1])
states=list(db.execute("select name,state from monitors"))
print(states, list(db.execute("select opened,resolved from incidents")))
assert len(states)==2 and all(s==sys.argv[2] for _,s in states)
assert db.execute("select count(distinct agent_id) from probes where result is not null").fetchone()[0]==2
assert db.execute('select sum(duplicates) from probes').fetchone()[0]>=1
messages=pathlib.Path(sys.argv[1]).with_name('messages')
expected=db.execute('select count(*) + count(resolved) from incidents').fetchone()[0]
assert (messages.read_bytes().count(b'END-OF-MAIL') if messages.exists() else 0)==expected
print('SMTP receipts',expected)
if sys.argv[2]=='Down': assert db.execute("select count(*) from incidents where resolved is null").fetchone()[0]==2
if sys.argv[2]=='Operational': assert db.execute("select count(*) from incidents where resolved is null").fetchone()[0]==0
PY
}
php artisan didban:tick --no-interaction
for i in {1..100}; do
 if [[ -f "$tmp/dropped" ]]; then break; fi
 sleep 0.05
done
test -f "$tmp/dropped"
kill "$serverpid" "$east" "$west"
wait "$east" || true
wait "$west" || true
wait "$serverpid" || true
test -n "$(find "$tmp" -name '*.json' -print -quit)"
start_server
sleep 1
start_agent simulated-east
start_agent simulated-west
west=$agentpid
echo "Restarted control plane and both agents with unacknowledged files"
verify Operational
kill "$targetpid"
sleep 10
verify Down
target
sleep 10
verify Operational
kill "$west"
wait "$west" || true
sleep 9
php artisan didban:tick --no-interaction
sleep 16
php artisan didban:tick --no-interaction
sleep 2
python3 - "$DB_DATABASE" <<'PY'
import sqlite3,sys
db=sqlite3.connect(sys.argv[1])
assert db.execute("select count(*) from rounds where outcome='Degraded'").fetchone()[0]==2
assert db.execute("select count(*) from incidents").fetchone()[0]==2
print("Single-region gap confirmed without new incidents")
PY
start_agent simulated-west
verify Operational
test -z "$(find "$tmp" -name '*.json' -print -quit)"
