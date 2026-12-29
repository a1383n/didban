<?php

namespace App;

use App\Jobs\DeliverAlert;
use App\Jobs\EvaluateRound;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Monitoring
{
    public static function tick(): void
    {
        $windows = DB::table('windows')->where('starts', '<=', now())->where('ends', '>', now())->get();
        foreach ($windows as $window) {
            DB::table('monitors')->where('id', $window->monitor_id)->where(fn ($q) => $q->whereNull('maintenance')->orWhere('maintenance', '<', $window->ends))->update(['maintenance' => $window->ends, 'streak' => 0]);
        }
        foreach ([true, false] as $offline) {
            DB::transaction(function () use ($offline): void {
                $agents = DB::table('agents')->where('revoked', false)->where('enabled', true)->where('offline', ! $offline)->where('seen', $offline ? '<' : '>=', now()->subSeconds(90))->lockForUpdate()->get();
                foreach ($agents as $agent) {
                    DB::table('agents')->where('id', $agent->id)->update(['offline' => $offline]);
                    DeliverAlert::record($agent->name.($offline ? ' — Offline' : ' — Online'));
                }
            });
        }
        foreach (DB::table('alerts')->whereNull('sent')->where('attempts', '<', 5)->where('due', '<=', now())->limit(100)->pluck('id') as $alert) {
            DeliverAlert::dispatch($alert);
        }
        foreach (DB::table('rounds')->whereNull('outcome')->where('deadline', '<=', now())->pluck('id') as $id) {
            EvaluateRound::dispatch($id);
        }
        foreach (DB::table('monitors')->whereNull('deleted_at')->where('enabled', true)->where('due', '<=', now())->pluck('id') as $id) {
            DB::transaction(function () use ($id): void {
                $m = DB::table('monitors')->whereNull('deleted_at')->where('enabled', true)->where('due', '<=', now())->lockForUpdate()->where('id', $id)->first();
                if (! $m || $m->maintenance > now()->toDateTimeString() || DB::table('rounds')->where('monitor_id', $id)->whereNull('outcome')->exists()) {
                    return;
                }
                $deadline = now()->addSeconds($m->period);
                $round = DB::table('rounds')->insertGetId(['monitor_id' => $id, 'started' => now(), 'deadline' => $deadline]);
                foreach (DB::table('agents')->when($m->region !== null, fn ($query) => $query->where('region', $m->region))->when(DB::table('agent_monitor')->where('monitor_id', $id)->exists(), fn ($q) => $q->whereIn('id', DB::table('agent_monitor')->where('monitor_id', $id)->select('agent_id')))->whereNotNull('secret')->where('revoked', false)->where('enabled', true)->pluck('id') as $agent) {
                    DB::table('probes')->insert(['id' => Str::uuid()->toString(), 'round_id' => $round, 'agent_id' => $agent]);
                }
                DB::table('monitors')->where('id', $id)->update(['due' => $deadline]);
            });
        }
    }
}
