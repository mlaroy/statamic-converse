<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pro: the change record. One row per write tool call the assistant asked
 * to make, from the approval request to its approval or rejection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('statamic_converse_changes', function (Blueprint $table) {
            $table->id();
            $table->string('tool_call_id')->nullable()->index();
            $table->string('thread_id')->nullable()->index();
            $table->string('tool');
            $table->string('channel')->nullable()->index();
            $table->string('outcome', 20)->index();
            $table->string('requested_by', 64)->nullable()->index();
            $table->string('requested_by_name')->nullable();
            $table->string('decided_by', 64)->nullable()->index();
            $table->string('decided_by_name')->nullable();
            $table->text('summary')->nullable();
            $table->json('arguments')->nullable();
            $table->json('entries')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statamic_converse_changes');
    }
};
