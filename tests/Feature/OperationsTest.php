<?php

use App\AvailabilityReport;
use App\Jobs\DeliverAlert;
use App\Jobs\EvaluateRound;
use App\Models\User;
use App\Monitoring;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

test('custom destinations are encrypted and redacted and delivery respects cooldown', function (): void {
    Http::fake(['*' => Http::response([], 200)]);
    config(['services.webhook_hosts' => ['hook.example.test'], 'services.didban.webhook' => null, 'services.didban.telegram' => null]);
    $this->withoutVite()->actingAs(User::factory()->create(['admin' => true]));
    $data = ['name' => 'receiver', 'kind' => 'webhook', 'credential' => 'https://hook.example.test/secret', 'enabled' => true, 'cooldown' => 60];
    $this->post('/operations/channel', [...$data, 'credential' => 'https://localhost/unsafe'])->assertSessionHasErrors('credential');
    $this->post('/operations/channel', $data)->assertSessionHasNoErrors();
    expect(DB::table('channels')->value('credentials'))->not->toContain('/secret');
    $this->get('/')->assertDontSee('/secret');
    DeliverAlert::record('offline');
    DeliverAlert::record('offline');
    Http::assertSentCount(1);
    $this->assertDatabaseHas('alerts', ['channel' => 'custom-'.DB::table('channels')->value('id'), 'attempts' => 1]);
});
test('windows suppress work and named pages restrict published metadata', function (): void {
    $this->withoutVite()->actingAs(User::factory()->create(['admin' => true]));
    $this->artisan('didban:demo')->assertSuccessful();
    $monitor = DB::table('monitors')->where('kind', 'http')->value('id');
    $this->post('/operations/window', ['monitors' => [$monitor], 'starts' => now()->subMinute()->format('Y-m-d\TH:i'), 'ends' => now()->addHour()->format('Y-m-d\TH:i'), 'message' => 'Planned work'])->assertSessionHasNoErrors();
    Monitoring::tick();
    $this->assertDatabaseMissing('rounds', ['monitor_id' => $monitor]);
    $this->post('/operations/page', ['name' => 'Health', 'slug' => 'health', 'monitors' => [$monitor]])->assertSessionHasNoErrors();
    $this->get('/status/health')->assertOk()->assertSee('Planned work')->assertDontSee('Demo tcp')->assertDontSee('19090');
    $this->assertDatabaseCount('audits', 2);
});
test('rotation invalidates credentials and disabled agents cannot claim', function (): void {
    $this->actingAs(User::factory()->create(['admin' => true]));
    $token = Str::random(64);
    $agent = DB::table('agents')->insertGetId(['name' => 'demo', 'region' => 'local', 'expires' => now(), 'secret' => hash('sha256', $token)]);
    $this->withToken($token)->postJson('/api/v1/agents/heartbeat', ['hostname' => 'demo-host', 'workers' => 4])->assertOk();
    $this->post('/actions/disable/'.$agent)->assertRedirect();
    $this->postJson('/api/v1/agents/jobs/claim')->assertUnauthorized();
    $this->post('/actions/enable/'.$agent)->assertRedirect();
    $this->post('/actions/rotate/'.$agent)->assertSessionHas('inviteToken');
    $this->postJson('/api/v1/agents/heartbeat')->assertUnauthorized();
    $this->assertDatabaseHas('agents', ['hostname' => 'demo-host', 'workers' => 4]);
});
test('reports separate missing observations and use nearest rank latency', function (): void {
    $this->artisan('didban:demo')->assertSuccessful();
    $monitor = DB::table('monitors')->where('kind', 'http')->value('id');
    $agent = DB::table('agents')->insertGetId(['name' => 'demo', 'region' => 'local', 'expires' => now()]);
    foreach ([10, 20, 50, null] as $ms) {
        $id = DB::table('rounds')->insertGetId(['monitor_id' => $monitor, 'started' => now(), 'deadline' => now(), 'outcome' => $ms ? 'Operational' : 'Unknown']);
        DB::table('probes')->insert(['id' => Str::uuid(), 'agent_id' => $agent, 'round_id' => $id, 'ms' => $ms]);
    }
    $row = AvailabilityReport::between(Carbon::yesterday(), Carbon::tomorrow())[0];
    expect($row['p50'])->toBe(20)->and($row['p95'])->toBe(50)->and($row['coverage'])->toEqual(75)->and($row['unknown'])->toBe(1);
});
test('guests cannot read horizon or register by default', function (): void {
    $this->get('/horizon')->assertForbidden();
    $this->post('/register')->assertForbidden();
    $this->actingAs(User::factory()->create())->post('/operations/settings')->assertForbidden();
});
test('metrics are private and readiness checks the schema', function (): void {
    $this->getJson('/api/metrics')->assertForbidden();
    $token = Str::random(64);
    config(['services.metrics_token' => $token]);
    $this->withToken($token)->get('/api/metrics')->assertOk()->assertSee('didban_connected_agents');
    $this->get('/api/ready')->assertOk();
});
test('expired invites cannot enroll and oversized payloads are refused', function (): void {
    $this->actingAs(User::factory()->create(['admin' => true]))->post('/agents', ['name' => 'east', 'region' => 'simulated']);
    $invite = session('inviteToken');
    $this->travel(16)->minutes();
    $this->withToken($invite)->postJson('/api/v1/agents/enroll')->assertUnauthorized();
    $this->postJson('/api/v1/agents/results', ['x' => str_repeat('x', 66000)])->assertStatus(413);
});
test('quorum requires consecutive failures and unanimous recoveries', function (): void {
    $this->artisan('didban:demo')->assertSuccessful();
    DB::table('monitors')->where('kind', 'tcp')->update(['enabled' => false]);
    DB::table('monitors')->where('kind', 'http')->update(['policy' => 'majority', 'failures' => 2, 'recoveries' => 2]);
    foreach (['a', 'b', 'c'] as $name) {
        DB::table('agents')->insert(['name' => $name, 'region' => $name, 'secret' => hash('sha256', $name), 'expires' => now(), 'seen' => now()]);
    }
    foreach ([[false, true, true], [false, false, true], [false, false, true], [false, false, true], [true, true, true], [true, true, true]] as $i => $statuses) {
        Monitoring::tick();
        $round = DB::table('rounds')->max('id');
        foreach (DB::table('probes')->where('round_id', $round)->orderBy('agent_id')->get() as $j => $probe) {
            DB::table('probes')->where('id', $probe->id)->update(['ok' => $statuses[$j], 'result' => Str::uuid(), 'detail' => 'probe']);
        }
        EvaluateRound::dispatchSync($round);
        EvaluateRound::dispatchSync($round);
        expect(DB::table('incidents')->whereNull('resolved')->count())->toBe($i >= 2 && $i < 5 ? 1 : 0);
        $this->travel(16)->seconds();
    }
    $this->assertDatabaseCount('incidents', 1);
    $this->assertDatabaseHas('monitors', ['state' => 'Operational']);
});
test('monitor options stay secret and edits invalidate old jobs', function (): void {
    $this->withoutVite()->actingAs(User::factory()->create(['admin' => true]));
    DB::table('agents')->insert(['name' => 'demo', 'region' => 'local', 'expires' => now(), 'secret' => hash('sha256', 'agent')]);
    $data = ['name' => 'api', 'kind' => 'http', 'target' => 'https://example.test', 'method' => 'POST', 'period' => 30, 'timeout' => 3, 'failures' => 1, 'recoveries' => 2, 'policy' => 'any'];
    $this->post('/monitors', [...$data, 'options' => ['headers' => ['Host' => 'fake']]])->assertSessionHasErrors('options');
    $this->post('/monitors', [...$data, 'options' => ['headers' => ['X-Token' => 'never-in-page']]])->assertSessionHasNoErrors();
    $this->get('/')->assertDontSee('never-in-page');
    Monitoring::tick();
    $job = $this->withToken('agent')->postJson('/api/v1/agents/jobs/claim')->assertJsonPath('jobs.0.options.headers.X-Token', 'never-in-page')->json('jobs.0');
    $this->post('/monitors', [...$data, 'id' => $job['monitor_id'], 'target' => 'https://other.example.test'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('monitors', ['id' => $job['monitor_id'], 'options' => null]);
    $row = ['id' => $job['id'], 'lease' => $job['lease'], 'result' => (string) Str::uuid(), 'ok' => false, 'checked' => now()->toISOString(), 'ms' => 5, 'detail' => 'timeout'];
    $this->postJson('/api/v1/agents/results', ['results' => [$row]])->assertJsonPath('status.'.$row['result'], 'rejected');
    $this->assertDatabaseCount('incidents', 0);
});
test('telegram delivery uses the selected monitor and hides credentials', function (): void {
    Http::preventStrayRequests();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    config(['services.didban.webhook' => null, 'services.didban.telegram' => null]);
    $this->withoutVite()->actingAs(User::factory()->create(['admin' => true]));
    $this->artisan('didban:demo')->assertSuccessful();
    $monitors = DB::table('monitors')->orderBy('id')->pluck('id');
    $credential = '123:'.Str::random(32);
    $this->post('/operations/channel', ['name' => 'Ops', 'kind' => 'telegram', 'credential' => $credential, 'chat' => '-999', 'enabled' => true, 'monitors' => [$monitors[0]], 'cooldown' => 5])->assertSessionHasNoErrors();
    DeliverAlert::record('Wrong monitor', $monitors[1]);
    DeliverAlert::record('Down', $monitors[0]);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.telegram.org/bot'.$credential.'/sendMessage' && $request['text'] === 'Down' && $request['chat_id'] === '-999');
    $this->get('/')->assertDontSee($credential);
});
