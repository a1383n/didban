<?php

namespace App;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AvailabilityReport
{
    /** @return list<array<string,mixed>> */
    public static function between(Carbon $from, Carbon $until): array
    {
        $reports = [];
        $rounds = DB::table('rounds')->where('started', '>=', $from)->where('started', '<', $until)->whereNotNull('outcome')->selectRaw('monitor_id,outcome,count(*) as amount')->groupBy('monitor_id', 'outcome')->get()->groupBy('monitor_id');
        $incidents = DB::table('incidents')->where('opened', '<', $until)->where(fn ($q) => $q->whereNull('resolved')->orWhere('resolved', '>', $from))->get()->groupBy('monitor_id');
        foreach (DB::table('monitors')->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']) as $monitor) {
            $id = $monitor->id;
            $counts = $rounds->get($id, collect())->pluck('amount', 'outcome');
            $unknown = $counts['Unknown'] ?? 0;
            $skipped = $counts['Skipped'] ?? 0;
            $observed = $counts->sum() - $unknown - $skipped;
            $sample = DB::table('probes')->join('rounds', 'rounds.id', '=', 'round_id')->where('monitor_id', $id)->where('started', '>=', $from)->where('started', '<', $until);
            $stats = (clone $sample)->selectRaw('count(*) as assigned,count(ms) as received,avg(ms) as average')->first();
            $percentiles = [];
            foreach ([50, 95, 99] as $rank) {
                $percentiles['p'.$rank] = $stats->received ? (clone $sample)->whereNotNull('ms')->orderBy('ms')->offset((int) ceil($rank * $stats->received / 100) - 1)->value('ms') : null;
            }
            $downtime = 0;
            $durations = [];
            $events = $incidents->get($id, collect());
            foreach ($events as $incident) {
                $opened = Carbon::parse($incident->opened);
                $end = $incident->resolved ? Carbon::parse($incident->resolved) : now();
                $downtime += max(0, min($end->getTimestamp(), $until->getTimestamp()) - max($opened->getTimestamp(), $from->getTimestamp()));
                if ($incident->resolved && $end <= $until) {
                    $durations[] = $end->getTimestamp() - $opened->getTimestamp();
                }
            }
            $reports[] = ['id' => $id, 'name' => $monitor->name, 'total' => $counts->sum(), 'healthy' => $counts['Operational'] ?? 0, 'observed' => $observed, 'unknown' => $unknown, 'skipped' => $skipped, 'coverage' => $stats->assigned ? round(100 * $stats->received / $stats->assigned, 2) : null, 'average' => $stats->average !== null ? round($stats->average, 1) : null, ...$percentiles, 'incidents' => $events->count(), 'downtime' => $downtime, 'mttr' => $durations ? round(array_sum($durations) / count($durations)) : null];
        }

        return $reports;
    }
}
