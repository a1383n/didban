<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->string('region')->nullable();
            $table->string('method')->default('GET');
            $table->string('keyword')->nullable();
            $table->integer('expected')->nullable();
            $table->integer('warning')->default(7);
            $table->string('record')->default('ADDRESS');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->dropColumn(['region', 'method', 'keyword', 'expected', 'warning', 'record']);
        });
    }
};
