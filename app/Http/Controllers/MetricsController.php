<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class MetricsController extends Controller
{
    public function ready(): Response
    {
        try {
            DB::table('monitors')->limit(1)->exists();
            if (config('queue.default') === 'redis') {
                Redis::connection()->ping();
            }

            return response('ready');
        } catch (Throwable) {
            return response('unavailable', 503);
        }
    }

    public function metrics(Request $request): Response
    {
        $token = config('services.metrics_token');
        abort_unless(is_string($token) && strlen($token) >= 32 && hash_equals($token, (string) $request->bearerToken()), 403);
        $durations = DB::getDriverName() === 'sqlite' ? '(julianday(claimed)-julianday(started))*86400' : 'TIMESTAMPDIFF(SECOND,started,claimed)';
        $probes = DB::table('probes')->join('rounds', 'rounds.id', '=', 'round_id')->selectRaw("count(*) as created,count(claimed) as claimed_count,count(result) as completed,sum(case when ok=0 then 1 else 0 end) as failed,sum(duplicates) as duplicates,avg(ms) as latency,avg($durations) as waiting")->first();
        $agents = DB::table('agents')->where('enabled', true)->where('revoked', false)->whereNotNull('secret');
        $online = (clone $agents)->where('seen', '>', now()->subSeconds(90));
        $values = ['jobs_created' => $probes->created, 'jobs_claimed' => $probes->claimed_count, 'jobs_completed' => $probes->completed, 'jobs_failed' => $probes->failed, 'results_received' => $probes->completed + $probes->duplicates, 'duplicate_results' => $probes->duplicates, 'queue_wait_seconds' => $probes->waiting, 'check_duration_ms' => $probes->latency, 'connected_agents' => $online->count(), 'workers' => $online->sum('workers'), 'reconnect_attempts' => $agents->sum('reconnects'), 'buffered_results' => $agents->sum('buffered'), 'active_incidents' => DB::table('incidents')->whereNull('resolved')->count(), 'notifications_delivered' => DB::table('alerts')->whereNotNull('sent')->count(), 'notifications_failed' => DB::table('alerts')->whereNull('sent')->where('attempts', '>=', 5)->count()];
        $output = '';
        foreach ($values as $name => $value) {
            $output .= "# TYPE didban_{$name} gauge\ndidban_{$name} ".($value ?? 0)."\n";
        }

        return response($output, 200, ['Content-Type' => 'text/plain; version=0.0.4', 'Cache-Control' => 'no-store']);
    }
}
