<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $t): void {
            $t->boolean('enabled')->default(true);
            foreach (['hostname', 'os', 'architecture', 'version', 'capabilities'] as $name) {
                $t->string($name)->nullable();
            }
            foreach (['workers', 'buffered', 'reconnects'] as $name) {
                $t->unsignedInteger($name)->default(0);
            }
        });
        Schema::table('monitors', function (Blueprint $t): void {
            $t->text('description')->nullable();
            $t->softDeletes();
            $t->boolean('redirects')->default(true);
            $t->text('options')->nullable();
        });
        Schema::table('probes', function (Blueprint $t): void {
            $t->timestamp('claimed')->nullable();
            $t->timestamp('received')->nullable()->index();
            $t->timestamp('certificate_expiry')->nullable();
            $t->unsignedInteger('duplicates')->default(0);
        });
        Schema::table('rounds', function (Blueprint $t): void {
            $t->index(['monitor_id', 'started']);
        });
        Schema::create('channels', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->string('kind');
            $t->text('credentials');
            $t->unsignedInteger('cooldown')->default(0);
            $t->boolean('enabled')->default(true);
        });
        Schema::create('pages', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
        });
        foreach (['agent', 'channel', 'page'] as $key) {
            Schema::create($key.'_monitor', function (Blueprint $t) use ($key): void {
                $t->foreignId($key.'_id')->constrained()->cascadeOnDelete();
                $t->foreignId('monitor_id')->constrained()->cascadeOnDelete();
                $t->primary([$key.'_id', 'monitor_id']);
            });
        }
        Schema::create('windows', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('monitor_id')->constrained();
            $t->string('message');
            $t->timestamp('starts');
            $t->timestamp('ends');
            $t->index(['monitor_id', 'ends']);
        });
        Schema::create('audits', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action');
            $t->string('resource')->nullable();
            $t->timestamp('created_at');
        });
        Schema::create('settings', function (Blueprint $t): void {
            $t->string('name')->primary();
            $t->string('value');
        });
        Schema::table('alerts', function (Blueprint $t): void {
            $t->foreignId('monitor_id')->nullable()->constrained();
            $t->string('failure')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('alerts', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('monitor_id');
            $t->dropColumn('failure');
        });
        foreach (['settings', 'audits', 'windows', 'page_monitor', 'channel_monitor', 'agent_monitor', 'pages', 'channels'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('rounds', function (Blueprint $t): void {
            $t->dropIndex(['monitor_id', 'started']);
        });
        Schema::table('probes', function (Blueprint $t): void {
            $t->dropIndex(['received']);
            $t->dropColumn(['claimed', 'received', 'certificate_expiry', 'duplicates']);
        });
        Schema::table('monitors', function (Blueprint $t): void {
            $t->dropColumn(['description', 'deleted_at', 'redirects', 'options']);
        });
        Schema::table('agents', function (Blueprint $t): void {
            $t->dropColumn(['enabled', 'hostname', 'os', 'architecture', 'version', 'capabilities', 'workers', 'buffered', 'reconnects']);
        });
    }
};
