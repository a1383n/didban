#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
cp compose.yaml compose.metrics.yaml "$tmp/"
cp .env.example "$tmp/.env"
ln -s "$PWD/config" "$tmp/config"
cd "$tmp"
export COMPOSE_PROJECT_NAME=didbancheck$$
export COMPOSE_FILE=compose.yaml:compose.metrics.yaml
export REVERB_APP_KEY=$(openssl rand -hex 16) REVERB_APP_SECRET=$(openssl rand -hex 32) REVERB_PUBLIC_PORT=18084
export DB_PASSWORD=$(openssl rand -hex 20) DIDBAN_METRICS_TOKEN=$(openssl rand -hex 32) GRAFANA_PASSWORD=$(openssl rand -hex 22)
trap 'docker compose down -t 5 -v >/dev/null 2>&1; unlink config; unlink .env; unlink compose.yaml; unlink compose.metrics.yaml; rmdir "$tmp"' EXIT
sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|;s/127.0.0.1:8080/127.0.0.1:18083/;s/127.0.0.1:8081/127.0.0.1:18084/;s/127.0.0.1:3000/127.0.0.1:18085/" .env compose.yaml compose.metrics.yaml
docker compose run --rm web php artisan migrate --force --no-interaction
docker compose up -d --no-build
sleep 6
curl -fsS http://127.0.0.1:18083/api/ready
docker compose exec -T horizon php artisan horizon:status --no-interaction
curl -fsS -H "Authorization: Bearer $DIDBAN_METRICS_TOKEN" http://127.0.0.1:18083/api/metrics | grep didban_connected_agents
export INVITATION=$(docker compose exec -T web php artisan didban:invite concurrent simulated --no-interaction)
docker compose exec -T -e APP_ENV=testing web php artisan didban:demo --no-interaction
python3 - <<'PY'
import os, json, concurrent.futures, urllib.request, subprocess, time, uuid
def post(path,token,data):
    request = urllib.request.Request('http://127.0.0.1:18083/api/v1/agents/'+path,
        json.dumps(data).encode(),{'Authorization':'Bearer '+token,'Content-Type':'application/json','Accept':'application/json'})
    with urllib.request.urlopen(request,timeout=10) as response:
        return json.load(response)
token = post('enroll',os.environ['INVITATION'],{})['token']
subprocess.run(['docker','compose','exec','-T','web','php','artisan','didban:tick','--no-interaction'],check=True)
with concurrent.futures.ThreadPoolExecutor(8) as pool:
    batches=list(pool.map(lambda _:post('jobs/claim',token,{'limit':1}),range(8)))
jobs=[job for batch in batches for job in batch['jobs']]
assert len(jobs)==len({job['id'] for job in jobs})==2
rows=[dict(id=j['id'],lease=j['lease'],result=str(uuid.uuid4()),ok=True,ms=12,checked=time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime()),detail='connected') for j in jobs]
for i in range(2):
    assert list(post('results',token,{'results':rows})['status'].values())==['accepted']*2
print('Concurrent leases are exclusive and repeated submissions are idempotent')
PY
for i in {1..20}; do
 if curl -fsS -u "admin:$GRAFANA_PASSWORD" http://127.0.0.1:18085/api/dashboards/uid/didban-fleet |grep -q 'Didban fleet'; then break; fi
 sleep 2
done
curl -fsS -u "admin:$GRAFANA_PASSWORD" http://127.0.0.1:18085/api/dashboards/uid/didban-fleet | grep -q 'Didban fleet'
for i in {1..20}; do
 if docker compose exec -T prometheus wget -qO- 'http://localhost:9090/api/v1/query?query=didban_connected_agents' |grep -q '"__name__":"didban_connected_agents"'; then
   echo 'Prometheus scrape and Grafana provisioning verified'
   exit 0
 fi
 sleep 2
done
docker compose logs --tail=10 prometheus
exit 1
