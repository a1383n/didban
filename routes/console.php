<?php

use App\Jobs\DeliverAlert;
use App\Models\User;
use App\Monitoring;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call([Monitoring::class, 'tick'])->everyFiveSeconds()->name('didban-tick')->withoutOverlapping(1);
Artisan::command('didban:tick', function (): void {
    Monitoring::tick();
});
Artisan::command('didban:user {email} {--admin}', function (): void {
    $email = $this->argument('email');
    $password = $this->secret('Password (12+ characters)');
    validator(compact('email', 'password'), ['email' => 'required|email|unique:users', 'password' => 'required|string|min:12'])->validate();
    $user = new User(['name' => $email, 'email' => $email, 'password' => $password]);
    $user->admin = $this->option('admin') === true;
    $user->save();
});

Artisan::command('didban:invite {name} {region}', function (): void {
    $token = Str::random(64);
    DB::table('agents')->insert(['name' => $this->argument('name'), 'region' => $this->argument('region'), 'invite' => hash('sha256', $token), 'expires' => now()->addMinutes(15)]);
    $this->line($token);
});
Artisan::command('didban:demo', function (): void {
    if (! app()->environment(['local', 'testing'])) {
        $this->error('Local only');

        return;
    }
    foreach (['http' => 'http://127.0.0.1:19090', 'tcp' => '127.0.0.1:19090'] as $kind => $target) {
        DB::table('monitors')->insert(['name' => 'Demo '.$kind, 'target' => $target, 'kind' => $kind, 'period' => 15, 'timeout' => 3, 'failures' => 1, 'recoveries' => 1, 'policy' => 'all', 'due' => now(), 'public' => true]);
    }
});
Artisan::command('didban:test-alert', function (): void {
    DeliverAlert::record('Didban delivery test');
});

Schedule::command('horizon:snapshot')->everyFiveMinutes()->when(fn (): bool => config('queue.default') === 'redis');
Schedule::call(function (): void {
    $days = (int) (DB::table('settings')->where('name', 'retention')->value('value') ?? 90);
    $before = now()->subDays($days);
    DB::table('rounds')->whereNotNull('outcome')->where('deadline', '<', $before)->delete();
    DB::table('alerts')->whereNotNull('sent')->where('sent', '<', $before)->delete();
    DB::table('audits')->where('created_at', '<', $before)->delete();
})->daily()->name('didban-retention')->withoutOverlapping();
