<?php

namespace App\Http\Controllers;

use App\Jobs\DeliverAlert;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OperationsController extends Controller
{
    public function channel(Request $request): RedirectResponse
    {
        $data = $request->validate(['id' => 'nullable|integer|exists:channels,id', 'name' => 'required|string|max:80', 'kind' => 'required|in:mail,telegram,webhook', 'credential' => 'nullable|string|max:2048', 'chat' => 'nullable|string|max:80', 'cooldown' => 'required|integer|min:0|max:86400', 'enabled' => 'required|boolean', 'monitors' => 'array', 'monitors.*' => 'integer|distinct|exists:monitors,id']);
        $secret = $data['credential'] ?? '';
        $previous = DB::table('channels')->where('id', $data['id'] ?? 0)->first();
        if ($secret === '' && $previous && $previous->kind === $data['kind']) {
            [$secret,$data['chat']] = json_decode(Crypt::decryptString($previous->credentials), true);
        }
        $valid = match ($data['kind']) {
            default => false,
            'mail' => filter_var($secret, FILTER_VALIDATE_EMAIL),
            'telegram' => preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $secret) && ! empty($data['chat']),
            'webhook' => filter_var($secret, FILTER_VALIDATE_URL) && parse_url($secret, PHP_URL_SCHEME) === 'https' && ! parse_url($secret, PHP_URL_USER) && ! parse_url($secret, PHP_URL_PORT) && in_array(parse_url($secret, PHP_URL_HOST), config('services.webhook_hosts'), true)
        };
        if (! $valid) {
            throw ValidationException::withMessages(['credential' => 'Invalid destination or host outside the configured allowlist']);
        }
        DB::transaction(function () use ($data, $secret): void {
            $values = ['name' => $data['name'], 'kind' => $data['kind'], 'enabled' => $data['enabled'], 'cooldown' => $data['cooldown'], 'credentials' => Crypt::encryptString(json_encode([$secret, $data['chat'] ?? null], JSON_THROW_ON_ERROR))];
            $id = $data['id'] ?? null;
            if ($id) {
                DB::table('channels')->where('id', $id)->update($values);
            } else {
                $id = DB::table('channels')->insertGetId($values);
            }
            $this->assign('channel', $id, $data['monitors'] ?? []);
        });

        return back();
    }

    public function window(Request $request): RedirectResponse
    {
        $data = $request->validate(['monitors' => 'required|array|min:1', 'monitors.*' => 'integer|distinct|exists:monitors,id', 'starts' => 'required|date_format:Y-m-d\\TH:i', 'ends' => 'required|date_format:Y-m-d\\TH:i|after:starts|after:now', 'message' => 'required|string|max:180']);
        foreach ($data['monitors'] as $monitor) {
            DB::table('windows')->insert(['monitor_id' => $monitor, 'starts' => str_replace('T', ' ', $data['starts']).':00', 'ends' => str_replace('T', ' ', $data['ends']).':00', 'message' => $data['message']]);
        }

        return back();
    }

    public function page(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:100', 'slug' => 'required|alpha_dash:ascii|max:64|unique:pages', 'monitors' => 'required|array|min:1', 'monitors.*' => 'integer|distinct|exists:monitors,id']);
        DB::transaction(function () use ($data): void {
            $id = DB::table('pages')->insertGetId(['name' => $data['name'], 'slug' => $data['slug']]);
            $this->assign('page', $id, $data['monitors']);
        });

        return back();
    }

    /** @param list<int> $monitors */
    private function assign(string $type, int $id, array $monitors): void
    {
        DB::table($type.'_monitor')->where($type.'_id', $id)->delete();
        foreach ($monitors as $monitor) {
            DB::table($type.'_monitor')->insert([$type.'_id' => $id, 'monitor_id' => $monitor]);
        }
    }

    public function account(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|email|unique:users|max:180', 'password' => 'required|string|min:12|max:72', 'admin' => 'boolean']);
        $user = new User(['name' => $data['email'], 'email' => $data['email'], 'password' => $data['password']]);
        $user->admin = $request->boolean('admin');
        $user->save();

        return back();
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate(['retention' => 'required|integer|min:7|max:3650', 'registration' => 'required|boolean', 'login_limit' => 'required|integer|min:3|max:20']);
        foreach ($data as $name => $value) {
            DB::table('settings')->updateOrInsert(['name' => $name], ['value' => (int) $value]);
        }

        return back();
    }

    public function operate(Request $request, string $operation, int $id): RedirectResponse
    {
        abort_if(in_array($operation, ['promote', 'demote', 'remove-user'], true) && $request->user()?->id === $id, 403);
        match ($operation) {
            'promote','demote' => DB::table('users')->where('id', $id)->update(['admin' => $operation === 'promote']),
            'remove-user' => DB::table('users')->where('id', $id)->delete(),
            'remove-channel' => DB::table('channels')->where('id', $id)->delete(),
            'test-channel' => DeliverAlert::testChannel($id),
            'remove-page' => DB::table('pages')->where('id', $id)->delete(),
            'cancel-window' => $this->cancelWindow($id),
            default => abort(404)
        };

        return back();
    }

    private function cancelWindow(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $window = DB::table('windows')->where('id', $id)->where('ends', '>', now())->lockForUpdate()->first();
            abort_if(! $window, 404);
            DB::table('windows')->where('id', $id)->update(['ends' => now()]);
            $next = DB::table('windows')->where('monitor_id', $window->monitor_id)->where('starts', '<=', now())->where('ends', '>', now())->max('ends');
            DB::table('monitors')->where('id', $window->monitor_id)->where('maintenance', $window->ends)->update(['maintenance' => $next, 'due' => now()]);
        });
    }
}
