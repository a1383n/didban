<?php

use App\Monitoring;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

test('schedule and ingest a bounded fleet', function (int $count): void {
    Queue::fake();
    $token = Str::random(64);
    DB::table('agents')->insert(['name' => 'simulation', 'region' => 'test', 'secret' => hash('sha256', $token), 'expires' => now(), 'seen' => now()]);
    foreach (array_chunk(range(1, $count), 50) as $chunk) {
        DB::table('monitors')->insert(array_map(fn (int $i): array => ['name' => 'service-'.$i, 'kind' => 'tcp', 'target' => 'example.test:443', 'policy' => 'all', 'period' => 300, 'timeout' => 30, 'failures' => 1, 'recoveries' => 1, 'due' => now()], $chunk));
    }
    $start = hrtime(true);
    Monitoring::tick();
    $scheduled = hrtime(true);
    $received = 0;
    while ($received < $count) {
        $jobs = $this->withToken($token)->postJson('/api/v1/agents/jobs/claim', ['limit' => 32])->assertOk()->json('jobs');
        expect($jobs)->not->toBeEmpty();
        $rows = array_map(fn (array $job): array => ['id' => $job['id'], 'lease' => $job['lease'], 'result' => (string) Str::uuid(), 'ok' => true, 'checked' => now()->toISOString(), 'ms' => 5, 'detail' => 'connected'], $jobs);
        $statuses = $this->postJson('/api/v1/agents/results', ['results' => $rows])->assertOk()->json('status');
        $received += count(array_filter($statuses, fn (string $s): bool => $s === 'accepted'));
    }
    $end = hrtime(true);
    expect($received)->toBe($count);
    if (getenv('DIDBAN_BENCHMARK')) {
        fprintf(STDERR, "monitors=%d schedule_ms=%.2f claim_and_ingest_per_second=%.2f\n", $count, ($scheduled - $start) / 1e6, $count * 1e9 / ($end - $scheduled));
    }
})->with([10, 100, 1000]);
