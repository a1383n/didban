<?php

use App\Models\User;
use App\Monitoring;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

test('viewer cannot provision agents', function (): void {
    $this->actingAs(User::factory()->create())->post('/agents')->assertForbidden();
    $this->postJson('/api/v1/agents/jobs/claim')->assertUnauthorized();
});
test('one time enrollment, ownership, leases and durable receipts', function (): void {
    $this->actingAs(User::factory()->create(['admin' => true]));
    $api = '/api/v1/agents/';
    foreach (['east', 'west'] as $name) {
        $this->post('/agents', ['name' => $name, 'region' => $name])->assertSessionHas('inviteToken');
        $invite = session('inviteToken');
        $tokens[$name] = $this->withToken($invite)->postJson($api.'enroll')->assertOk()->json('token');
        $this->postJson($api.'enroll')->assertUnauthorized();
    }
    $this->post('/monitors', ['name' => 'site', 'kind' => 'http', 'target' => 'https://example.org', 'period' => 30, 'timeout' => 2, 'failures' => 1, 'recoveries' => 1, 'policy' => 'any'])->assertSessionHasNoErrors();
    Monitoring::tick();
    Monitoring::tick();
    $this->assertDatabaseCount('probes', 2);
    $claim = fn (): array => $this->withToken($tokens['east'])->postJson($api.'jobs/claim')->assertOk()->json('jobs');
    $job = $claim()[0];
    expect($claim())->toBe([]);
    $this->travel(8)->seconds();
    $new = $claim()[0];
    $result = ['id' => $job['id'], 'lease' => $job['lease'], 'result' => (string) Str::uuid(), 'ok' => false, 'checked' => now()->toISOString(), 'ms' => 10, 'detail' => 'timeout'];
    $send = fn (string $name, array $row): string => $this->withToken($tokens[$name])->postJson($api.'results', ['results' => [$row]])->assertOk()->json('status.'.$row['result']);
    expect($send('east', $result))->toBe('rejected');
    $result['lease'] = $new['lease'];
    expect($send('west', $result))->toBe('rejected');
    expect($send('east', $result))->toBe('accepted');
    expect($send('east', $result))->toBe('accepted');
    $this->travel(25)->seconds();
    Monitoring::tick();
    $this->assertDatabaseCount('incidents', 1);
    $this->assertDatabaseHas('monitors', ['state' => 'Down']);
    $this->post('/actions/revoke/'.DB::table('agents')->where('name', 'east')->value('id'))->assertRedirect();
    $this->withToken($tokens['east'])->postJson($api.'heartbeat')->assertUnauthorized();
});

test('offline and recovery alerts are deduplicated and retried', function (): void {
    config(['services.didban.webhook' => 'https://example.test/events', 'services.didban.telegram' => null]);
    Http::fake(['*' => Http::sequence()->pushStatus(503)->pushStatus(204)->pushStatus(204)]);
    DB::table('agents')->insert(['name' => 'demo', 'region' => 'local', 'seen' => now()->subMinutes(3), 'expires' => now()]);
    Monitoring::tick();
    Monitoring::tick();
    $this->assertDatabaseCount('alerts', 1);
    $this->assertDatabaseHas('alerts', ['attempts' => 1, 'sent' => null]);
    $this->travel(121)->seconds();
    DB::table('agents')->update(['seen' => now()]);
    Monitoring::tick();
    $this->assertDatabaseCount('alerts', 2);
    expect(DB::table('alerts')->whereNotNull('sent')->count())->toBe(2);
});
test('public status hides targets and private services', function (): void {
    $this->withoutVite();
    $this->artisan('didban:demo')->assertSuccessful();
    DB::table('monitors')->where('kind', 'tcp')->update(['public' => false]);
    $this->get('/status')->assertOk()->assertSee('Demo http')->assertDontSee('Demo tcp')->assertDontSee('19090');
    $this->actingAs(User::factory()->create())->get('/')->assertOk();
});

test('regional schedules isolate work and keep protocol options', function (): void {
    $this->actingAs(User::factory()->create(['admin' => true]));
    foreach (['north', 'south'] as $name) {
        DB::table('agents')->insert(['name' => $name, 'region' => $name, 'expires' => now(), 'secret' => hash('sha256', $name)]);
    }
    $this->post('/monitors', ['name' => 'api', 'region' => 'north', 'kind' => 'http', 'target' => 'https://example.test', 'method' => 'GET', 'expected' => 202, 'keyword' => 'ready', 'period' => 30, 'timeout' => 3, 'failures' => 1, 'recoveries' => 2, 'policy' => 'all'])->assertSessionHasNoErrors();
    Monitoring::tick();
    $this->assertDatabaseCount('probes', 1);
    $this->withToken('south')->postJson('/api/v1/agents/jobs/claim')->assertExactJson(['jobs' => []]);
    $this->withToken('north')->postJson('/api/v1/agents/jobs/claim')->assertJsonPath('jobs.0.expected', 202)->assertJsonPath('jobs.0.keyword', 'ready');
});

test('administrator creation requires credentials and session logout is effective', function (): void {
    $this->withoutVite();
    $email = 'admin@example.test';
    $password = Str::random(24);
    $this->artisan('didban:user', ['email' => $email, '--admin' => true])->expectsQuestion('Password (12+ characters)', $password)->assertSuccessful();
    $this->post('/login', compact('email', 'password'))->assertRedirect('/');
    $this->assertAuthenticated();
    $this->post('/agents', ['name' => 'test', 'region' => 'test'])->assertSessionHas('inviteToken');
    $this->post('/logout')->assertRedirect('/');
    $this->assertGuest();
});
