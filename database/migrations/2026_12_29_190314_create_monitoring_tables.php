<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t): void {
            $t->boolean('admin')->default(false);
        });
        Schema::create('agents', function (Blueprint $t): void {
            $t->id();
            $t->string('name')->unique();
            $t->string('region');
            $t->string('invite')->nullable()->unique();
            $t->timestamp('expires');
            $t->string('secret')->nullable()->unique();
            $t->timestamp('seen')->nullable();
            $t->boolean('revoked')->default(false);
        });
        Schema::create('monitors', function (Blueprint $t): void {
            $t->id();
            foreach (['name', 'kind', 'target', 'policy'] as $field) {
                $t->string($field);
            }
            foreach (['period', 'timeout', 'failures', 'recoveries'] as $field) {
                $t->integer($field);
            }
            $t->boolean('enabled')->default(true);
            $t->boolean('public')->default(false);
            $t->timestamp('maintenance')->nullable();
            $t->timestamp('due')->index();
            $t->string('state')->default('Unknown');
            $t->integer('streak')->default(0);
        });
        Schema::create('rounds', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('monitor_id')->constrained();
            $t->timestamp('started');
            $t->timestamp('deadline');
            $t->string('outcome')->nullable()->index();
        });
        Schema::create('probes', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignId('round_id')->constrained()->cascadeOnDelete();
            $t->foreignId('agent_id')->constrained();
            $t->unique(['round_id', 'agent_id']);
            $t->uuid('lease')->nullable();
            $t->timestamp('until')->nullable();
            $t->uuid('result')->nullable()->unique();
            $t->boolean('ok')->nullable();
            $t->integer('ms')->nullable();
            $t->string('detail')->nullable();
            $t->timestamp('checked')->nullable();
            $t->index(['agent_id', 'result']);
        });
        Schema::create('incidents', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('monitor_id')->constrained();
            $t->timestamp('opened');
            $t->text('reason');
            $t->timestamp('acknowledged')->nullable();
            $t->timestamp('resolved')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['incidents', 'probes', 'rounds', 'monitors', 'agents'] as $table) {
            Schema::dropIfExists($table);
        }Schema::table('users', function (Blueprint $t): void {
            $t->dropColumn('admin');
        });
    }
};
