<?php

namespace App\Http\Controllers;

use App\Jobs\EvaluateRound;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FleetController extends Controller
{
    public function enroll(Request $request): JsonResponse
    {
        $secret = Str::random(64);
        abort_unless(DB::table('agents')->where('invite', hash('sha256', (string) $request->bearerToken()))->where('expires', '>', now())->where('revoked', false)->where('enabled', true)->update(['invite' => null, 'secret' => hash('sha256', $secret), 'seen' => now()]) === 1, 401);

        return response()->json(['token' => $secret])->header('Cache-Control', 'no-store');
    }

    private function identity(Request $request): int
    {
        $id = DB::table('agents')->where('secret', hash('sha256', (string) $request->bearerToken()))->where('revoked', false)->where('enabled', true)->value('id');
        abort_unless($id, 401);

        return $id;
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $id = $this->identity($request);
        if ($request->isMethod('post')) {
            $metadata = $request->validate(['hostname' => 'sometimes|string|max:255', 'os' => 'sometimes|string|max:32', 'architecture' => 'sometimes|string|max:32', 'version' => 'sometimes|string|max:32', 'capabilities' => 'sometimes|string|max:128', 'workers' => 'sometimes|integer|min:0|max:32', 'buffered' => 'sometimes|integer|min:0|max:1000000', 'reconnects' => 'sometimes|integer|min:0|max:2147483647']);
            DB::table('agents')->where('id', $id)->update([...$metadata, 'seen' => now()]);
        }

        return response()->json(['agent_id' => $id, 'version' => 1]);
    }

    public function claim(Request $request): JsonResponse
    {
        $id = $this->identity($request);
        $limit = $request->validate(['limit' => 'sometimes|integer|min:1|max:32'])['limit'] ?? 1;

        return DB::transaction(function () use ($id, $limit): JsonResponse {
            $jobs = DB::table('probes as p')->join('rounds as r', 'r.id', '=', 'p.round_id')->join('monitors as m', 'm.id', '=', 'r.monitor_id')->where('agent_id', $id)->whereNull('result')->whereNull('outcome')->whereNull('deleted_at')->where('enabled', true)->where('deadline', '>', now())->where(fn ($q) => $q->whereNull('maintenance')->orWhere('maintenance', '<=', now()))->where(fn ($q) => $q->whereNull('until')->orWhere('until', '<=', now()))->orderBy('deadline')->limit($limit)->lock(true)->get(['p.id', 'monitor_id', 'kind', 'target', 'timeout', 'method', 'keyword', 'expected', 'warning', 'record', 'redirects', 'options']);
            foreach ($jobs as $job) {
                $job->redirects = (bool) $job->redirects;
                $job->options = $job->options ? json_decode(Crypt::decryptString($job->options)) : null;
                $job->lease = Str::uuid()->toString();
                DB::table('probes')->where('id', $job->id)->update(['claimed' => now(), 'lease' => $job->lease, 'until' => now()->addSeconds($job->timeout + 5)]);
            }

            return response()->json(['jobs' => $jobs]);
        });
    }

    public function results(Request $request): JsonResponse
    {
        $id = $this->identity($request);
        $rows = $request->validate(['results' => 'required|array|max:32', 'results.*.id' => 'required|uuid', 'results.*.lease' => 'required|uuid', 'results.*.result' => 'required|uuid|distinct', 'results.*.ok' => 'required|boolean', 'results.*.ms' => 'required|integer|min:0|max:3600000', 'results.*.certificate_expiry' => 'nullable|date|after:1970-01-01|before:2038-01-01', 'results.*.checked' => 'required|date|after:2000-01-01|before:2038-01-01', 'results.*.detail' => 'required|string|max:80|regex:/^[A-Za-z0-9 ._-]+$/'])['results'];
        $status = [];
        foreach ($rows as $row) {
            $status[$row['result']] = DB::transaction(function () use ($row, $id): string {
                $p = DB::table('probes')->where('agent_id', $id)->lockForUpdate()->where('id', $row['id'])->first();
                if (! $p || $p->lease !== $row['lease']) {
                    return 'rejected';
                }
                if ($p->result) {
                    if ($p->result === $row['result']) {
                        DB::table('probes')->where('id', $p->id)->increment('duplicates');
                    }

                    return $p->result === $row['result'] ? 'accepted' : 'rejected';
                }
                $r = DB::table('rounds')->lockForUpdate()->where('id', $p->round_id)->first();
                if ($r->outcome || $r->deadline <= now()->toDateTimeString() || $p->until <= now()->toDateTimeString() || DB::table('probes')->where('result', $row['result'])->exists()) {
                    return 'rejected';
                }
                DB::table('probes')->where('id', $p->id)->update([...array_intersect_key($row, array_flip(['result', 'ok', 'ms', 'detail'])), 'received' => now(), 'certificate_expiry' => isset($row['certificate_expiry']) ? Carbon::parse($row['certificate_expiry'])->utc() : null, 'checked' => Carbon::parse($row['checked'])->utc()]);
                EvaluateRound::dispatch($p->round_id)->afterCommit();

                return 'accepted';
            });
        }

        return response()->json(['status' => $status]);
    }
}
