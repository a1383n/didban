<?php

namespace App\Jobs;

use App\Events\FleetUpdated;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class EvaluateRound implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $id) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            $r = DB::table('rounds')->whereNull('outcome')->lockForUpdate()->where('id', $this->id)->first();
            if (! $r) {
                return;
            }
            $m = DB::table('monitors')->lockForUpdate()->where('id', $r->monitor_id)->first();
            $checks = DB::table('probes')->join('agents', 'agents.id', '=', 'agent_id')->where('round_id', $this->id)->get(['region', 'name', 'ok', 'detail']);
            $n = $checks->count();
            $missing = $checks->whereNull('ok')->count();
            if (($missing || ! $n) && $r->deadline > now()->toDateTimeString()) {
                return;
            }
            $failed = $checks->filter(fn (object $p): bool => $p->ok !== null && ! $p->ok);
            $threshold = match ($m->policy) {
                'any' => 1,'all' => $n,default => intdiv($n, 2) + 1
            };
            $down = $n > 0 && $failed->count() >= $threshold;
            $healthy = $n && ! $missing && ! $failed->count();
            $outcome = $down ? 'Down' : ($healthy ? 'Operational' : ($n === $missing ? 'Unknown' : 'Degraded'));
            if (! $m->enabled || $m->maintenance > now()->toDateTimeString()) {
                $outcome = 'Skipped';
            }
            DB::table('rounds')->where('id', $this->id)->update(['outcome' => $outcome]);
            if ($outcome === 'Skipped') {
                return;
            }
            $streak = $down ? max(0, $m->streak) + 1 : ($healthy ? min(0, $m->streak) - 1 : 0);
            $open = DB::table('incidents')->where('monitor_id', $m->id)->whereNull('resolved')->first();
            $event = null;
            if (! $open && $streak >= $m->failures) {
                DB::table('incidents')->insert(['monitor_id' => $m->id, 'opened' => now(), 'reason' => $failed->map(fn (object $p): string => "$p->name ($p->region) $p->detail")->implode(', ')]);
                $event = 'Down';
            } elseif ($open && -$streak >= $m->recoveries) {
                DB::table('incidents')->where('id', $open->id)->update(['resolved' => now()]);
                $event = 'Recovered';
            }
            $state = $event === 'Recovered' ? 'Operational' : (($open || $event) ? 'Down' : ($down ? 'Degraded' : $outcome));
            DB::table('monitors')->where('id', $m->id)->update(['state' => $state, 'streak' => $streak]);
            if (config('broadcasting.default') === 'reverb') {
                FleetUpdated::dispatch();
            }
            if ($event) {
                DeliverAlert::record("$m->name — $event", $m->id);
            }
        });
    }
}
