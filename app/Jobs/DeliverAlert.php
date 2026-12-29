<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\ServiceChanged;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Throwable;

class DeliverAlert implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $id) {}

    public static function record(string $message, ?int $monitor = null): void
    {
        $channels = User::where('admin', true)->pluck('id')->map(fn (int $id): string => 'mail-'.$id);
        foreach (['telegram', 'webhook'] as $channel) {
            if (config('services.didban.'.$channel)) {
                $channels->push($channel);
            }
        }
        foreach ($channels as $channel) {
            self::enqueue($channel, $message, $monitor);
        }
        foreach (DB::table('channels')->where('enabled', true)->get() as $row) {
            $scope = DB::table('channel_monitor')->where('channel_id', $row->id);
            if ($scope->exists() && (! $monitor || ! $scope->where('monitor_id', $monitor)->exists())) {
                continue;
            }
            $key = 'custom-'.$row->id;
            if ($row->cooldown && DB::table('alerts')->where('channel', $key)->where('monitor_id', $monitor)->where('message', $message)->where('created_at', '>', now()->subSeconds($row->cooldown))->exists()) {
                continue;
            }
            self::enqueue($key, $message, $monitor);
        }
    }

    public static function testChannel(int $id): void
    {
        abort_unless(DB::table('channels')->where('enabled', true)->where('id', $id)->exists(), 404);
        self::enqueue('custom-'.$id, 'Didban delivery test', null);
    }

    private static function enqueue(string $channel, string $message, ?int $monitor): void
    {
        $id = DB::table('alerts')->insertGetId(['monitor_id' => $monitor, 'message' => $message, 'channel' => $channel, 'due' => now(), 'created_at' => now(), 'updated_at' => now()]);
        self::dispatch($id)->afterCommit();
    }

    public function handle(): void
    {
        $query = DB::table('alerts')->where('id', $this->id);
        if (! (clone $query)->whereNull('sent')->where('attempts', '<', 5)->where('due', '<=', now())->increment('attempts', 1, ['due' => now()->addMinutes(2), 'updated_at' => now()])) {
            return;
        }
        $row = $query->first();
        try {
            $failure = $this->send($row);
        } catch (Throwable) {
            $failure = 'Transport error';
        }
        $query->update(['sent' => $failure ? null : now(), 'failure' => $failure, 'updated_at' => now()]);
    }

    private function send(\stdClass $row): ?string
    {
        if (str_starts_with($row->channel, 'mail-')) {
            $user = User::where('admin', true)->find((int) substr($row->channel, 5));
            if (! $user) {
                return 'Recipient unavailable';
            }
            $user->notify(new ServiceChanged($row->message));

            return null;
        }
        $kind = $row->channel;
        $destination = config('services.didban.'.$kind);
        $chat = config('services.didban.chat');
        if (str_starts_with($kind, 'custom-')) {
            $channel = DB::table('channels')->where('enabled', true)->where('id', (int) substr($kind, 7))->first();
            if (! $channel) {
                return 'Channel unavailable';
            }
            $kind = $channel->kind;
            [$destination,$chat] = json_decode(Crypt::decryptString($channel->credentials), true);
            if ($kind === 'mail') {
                Notification::route('mail', $destination)->notify(new ServiceChanged($row->message));

                return null;
            }
            if ($kind === 'webhook' && ! in_array(parse_url($destination, PHP_URL_HOST), config('services.webhook_hosts'), true)) {
                return 'Host disabled';
            }
        }
        $telegram = $kind === 'telegram';
        $url = $telegram ? 'https://api.telegram.org/bot'.$destination.'/sendMessage' : $destination;
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            return 'Invalid configuration';
        }
        $response = Http::withoutRedirecting()->timeout(8)->post($url, $telegram ? ['chat_id' => $chat, 'text' => $row->message] : ['id' => $row->id, 'message' => $row->message]);

        return $response->successful() && (! $telegram || $response->json('ok')) ? null : 'HTTP '.$response->status();
    }
}
