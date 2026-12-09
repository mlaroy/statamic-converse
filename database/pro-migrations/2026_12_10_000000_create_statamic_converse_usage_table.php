<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pro: tokens used per model call, for usage reports and spending caps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('statamic_converse_usage', function (Blueprint $table) {
            $table->id();
            $table->string('user_id', 64)->nullable()->index();
            $table->string('user_name')->nullable();
            $table->string('channel')->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('cached_input_tokens')->nullable();
            $table->unsignedInteger('cache_write_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost', 12, 6)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statamic_converse_usage');
    }
};
