<?php

namespace App\Http\Controllers;

use App\AvailabilityReport;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ConsoleController extends Controller
{
    public function index(Request $request): Response
    {
        if (! $request->user()) {
            return Inertia::render('Console', ['mode' => 'login', 'registration' => (bool) DB::table('settings')->where('name', 'registration')->value('value')]);
        }

        return Inertia::render('Console', ['mode' => 'console', 'admin' => (bool) $request->user()->admin, 'inviteToken' => $request->session()->get('inviteToken'),
            'socket' => config('broadcasting.default') === 'reverb' ? ['key' => config('broadcasting.connections.reverb.key'), 'port' => (int) config('services.public_port')] : null,
            'operations' => $request->user()->admin ? [
                'users' => DB::table('users')->get(['id', 'email', 'admin']),
                'audits' => DB::table('audits')->latest('id')->limit(100)->get(),
                'channels' => DB::table('channels')->get(['id', 'name', 'kind', 'enabled', 'cooldown']),
                'assignments' => DB::table('channel_monitor')->get(),
                'settings' => DB::table('settings')->pluck('value', 'name'),
                'pages' => DB::table('pages')->get(),
                'windows' => DB::table('windows')->latest('id')->limit(100)->get(),
            ] : null,
            'monitors' => DB::table('monitors')->whereNull('deleted_at')->orderBy('name')->get()->map(function (object $monitor): object {
                unset($monitor->options);

                return $monitor;
            }),
            'summary' => fn () => DB::table('probes')->join('agents', 'agents.id', '=', 'agent_id')->where('received', '>=', now()->subHours(24))->groupBy('region')->selectRaw('region,count(*) as samples, sum(case when ok=1 then 1 else 0 end) as healthy, avg(ms) as latency')->get(),
            'agentStats' => fn () => DB::table('probes')->where('received', '>=', now()->subHours(24))->groupBy('agent_id')->selectRaw('agent_id,count(*) as completed,sum(case when ok=0 then 1 else 0 end) as failed')->get(),
            'openCount' => fn () => DB::table('incidents')->whereNull('resolved')->count(),
            'assignments' => DB::table('agent_monitor')->get(),
            'agents' => DB::table('agents')->orderBy('name')->get(['id', 'name', 'region', 'seen', 'revoked', 'offline', 'enabled', 'hostname', 'os', 'architecture', 'version', 'workers', 'buffered', 'capabilities', 'reconnects']),
            'incidents' => DB::table('incidents as i')->join('monitors as m', 'm.id', '=', 'monitor_id')->latest('i.id')->limit(100)->get(['i.*', 'm.name']),
            'alerts' => DB::table('alerts')->latest('id')->limit(50)->get(['id', 'channel', 'message', 'attempts', 'sent', 'created_at', 'failure']),
            'reports' => Inertia::optional(function () use ($request): array {
                $range = $request->validate(['from' => 'required|date|before:until', 'until' => 'required|date|after:from']);

                return AvailabilityReport::between(Carbon::parse($range['from']), Carbon::parse($range['until']));
            }),
            'checks' => DB::table('probes as p')->join('rounds as r', 'r.id', '=', 'round_id')->join('agents as a', 'a.id', '=', 'agent_id')->join('monitors as m', 'm.id', '=', 'monitor_id')->whereNotNull('result')->when($request->integer('monitor'), fn ($q, $id) => $q->where('monitor_id', $id))->latest('checked')->limit(100)->get(['p.id', 'monitor_id', 'checked', 'ms', 'ok', 'detail', 'm.name', 'a.region', 'a.name as agent', 'p.certificate_expiry'])]);
    }

    public function status(?string $slug = null): Response
    {
        $page = $slug ? DB::table('pages')->where('slug', $slug)->first() : null;
        abort_if($slug !== null && ! $page, 404);
        $monitors = DB::table('monitors')->whereNull('deleted_at')->where('enabled', true)->when($page, fn ($q) => $q->whereIn('id', DB::table('page_monitor')->where('page_id', $page->id)->select('monitor_id')), fn ($q) => $q->where('public', true))->get(['id', 'name', 'state', 'maintenance']);
        $ids = $monitors->pluck('id');

        return Inertia::render('Console', ['mode' => 'public', 'title' => $page->name ?? 'Service status', 'monitors' => $monitors,
            'history' => DB::table('rounds')->whereIn('monitor_id', $ids)->whereIn('outcome', ['Operational', 'Degraded', 'Down'])->where('started', '>=', now()->subDays(30))->groupBy('monitor_id')->selectRaw("monitor_id,count(*) as total,sum(case when outcome='Operational' then 1 else 0 end) as healthy")->get(),
            'windows' => DB::table('windows')->whereIn('monitor_id', $ids)->where('ends', '>', now())->get(['monitor_id', 'message', 'starts', 'ends']),
            'events' => DB::table('incidents')->whereIn('monitor_id', $ids)->latest('opened')->limit(10)->get(['monitor_id', 'opened', 'resolved'])]);
    }

    public function register(Request $request): RedirectResponse
    {
        abort_unless(DB::table('settings')->where('name', 'registration')->value('value') && ! $request->user(), 403);
        $data = $request->validate(['email' => 'required|email|unique:users|max:180', 'password' => 'required|string|min:12|max:72']);
        Auth::login(User::create([...$data, 'name' => $data['email']]));
        $request->session()->regenerate();

        return to_route('home');
    }

    public function login(Request $request): RedirectResponse
    {
        if (! Auth::attempt($request->validate(['email' => 'required|email', 'password' => 'required|string']))) {
            return back()->withErrors(['email' => 'Invalid credentials']);
        }
        $request->session()->regenerate();

        return to_route('home');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('home');
    }

    public function invite(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->admin, 403);
        $data = $request->validate(['name' => 'required|string|max:80|unique:agents', 'region' => 'required|string|max:80']);
        $token = Str::random(64);
        DB::table('agents')->insert([...$data, 'invite' => hash('sha256', $token), 'expires' => now()->addMinutes(15)]);

        return back()->with('inviteToken', $token);
    }

    public function create(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->admin, 403);
        $data = $request->validate(['name' => 'required|string|max:80', 'kind' => 'required|in:http,tcp,tls,dns,icmp', 'target' => 'required|string|max:255', 'period' => 'required|integer|min:15|max:86400', 'timeout' => 'required|integer|min:1|max:60|lt:period', 'policy' => 'required|in:any,all,majority', 'failures' => 'required|integer|min:1|max:100', 'recoveries' => 'required|integer|min:1|max:100', 'public' => 'boolean',
            'region' => 'nullable|string|max:80|exists:agents,region',
            'id' => 'nullable|integer|exists:monitors,id', 'description' => 'nullable|string|max:1000', 'agents' => 'array', 'agents.*' => 'integer|distinct|exists:agents,id', 'redirects' => 'boolean', 'options' => 'nullable|array:body,headers,resolver,answer', 'options.body' => 'nullable|string|max:4096', 'options.headers' => 'nullable|array|max:12', 'options.headers.*' => 'string|max:512', 'options.resolver' => 'nullable|ip', 'options.answer' => 'nullable|string|max:255', 'clear_options' => 'boolean',
            'method' => 'sometimes|in:GET,HEAD,POST',
            'keyword' => 'nullable|string|max:128',
            'expected' => 'nullable|integer|min:100|max:599',
            'warning' => 'sometimes|integer|min:1|max:365',
            'record' => 'sometimes|in:ADDRESS,A,AAAA,CNAME,TXT,MX']);
        $target = $data['target'];
        $valid = match ($data['kind']) {
            'http' => filter_var($target, FILTER_VALIDATE_URL) && in_array(parse_url($target, PHP_URL_SCHEME), ['http', 'https'], true) && parse_url($target, PHP_URL_USER) === null,
            'tcp','tls' => preg_match('/^([a-z0-9._-]+|\[[a-f0-9:]+\]):([0-9]{1,5})$/iD', $target, $parts) && $parts[2] > 0 && $parts[2] <= 65535,
            default => filter_var($target, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || filter_var($target, FILTER_VALIDATE_IP)
        };
        if (($data['method'] ?? 'GET') === 'HEAD' && isset($data['keyword'])) {
            return back()->withErrors(['keyword' => 'HEAD has no response body']);
        }
        if (! $valid) {
            return back()->withErrors(['target' => 'Invalid target for selected protocol']);
        }
        foreach (array_keys($data['options']['headers'] ?? []) as $header) {
            if (in_array(strtolower((string) $header), ['host', 'transfer-encoding', 'connection', 'upgrade', 'content-length', 'proxy-authorization'], true) || preg_match('/[\r\n]/', $data['options']['headers'][$header]) || ! preg_match('/^[a-zA-Z0-9-]{1,60}$/D', (string) $header)) {
                return back()->withErrors(['options' => 'Invalid header']);
            }
        }
        DB::transaction(function () use ($data): void {
            $id = $data['id'] ?? null;
            $agents = $data['agents'] ?? [];
            $clear = $data['clear_options'] ?? false;
            unset($data['id'],$data['agents'],$data['clear_options']);
            if (! empty($data['options'])) {
                $data['options'] = Crypt::encryptString(json_encode($data['options'], JSON_THROW_ON_ERROR));
            } elseif ($clear) {
                $data['options'] = null;
            } else {
                unset($data['options']);
            }
            if ($id) {
                abort_unless(DB::table('monitors')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first() !== null, 404);
                $old = DB::table('monitors')->where('id', $id)->first();
                if (($old->target !== $data['target'] || $old->kind !== $data['kind']) && ! isset($data['options'])) {
                    $data['options'] = null;
                }
                DB::table('rounds')->where('monitor_id', $id)->whereNull('outcome')->update(['outcome' => 'Skipped']);
                DB::table('monitors')->where('id', $id)->update([...$data, 'due' => now(), 'streak' => 0]);
                DB::table('agent_monitor')->where('monitor_id', $id)->delete();
            } else {
                $id = DB::table('monitors')->insertGetId([...$data, 'due' => now()]);
            }
            foreach ($agents as $agent) {
                DB::table('agent_monitor')->insert(['agent_id' => $agent, 'monitor_id' => $id]);
            }
        }, 3);

        return back();
    }

    public function manage(Request $request, string $operation, int $id): RedirectResponse
    {
        abort_unless($request->user()?->admin, 403);
        if ($operation === 'rotate') {
            $token = Str::random(64);
            abort_unless(DB::table('agents')->where('id', $id)->where('revoked', false)->update(['secret' => null, 'invite' => hash('sha256', $token), 'expires' => now()->addMinutes(15), 'seen' => null]) === 1, 404);

            return back()->with('inviteToken', $token);
        }
        match ($operation) {
            'enable','disable' => DB::table('agents')->where('id', $id)->update(['enabled' => $operation === 'enable']),
            'delete' => DB::table('monitors')->where('id', $id)->update(['enabled' => false, 'public' => false, 'deleted_at' => now()]),
            'revoke' => DB::table('agents')->where('id', $id)->update(['revoked' => true, 'secret' => null, 'invite' => null]),
            'ack' => DB::table('incidents')->where('id', $id)->whereNull('resolved')->whereNull('acknowledged')->update(['acknowledged' => now()]),
            'pause','resume','maintain' => DB::table('monitors')->where('id', $id)->update(['enabled' => $operation !== 'pause', 'maintenance' => $operation === 'maintain' ? now()->addHour() : null, 'streak' => 0, 'due' => now()]),
            default => abort(404)
        };

        return back();
    }
}
