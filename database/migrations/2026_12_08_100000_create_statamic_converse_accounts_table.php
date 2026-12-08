<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per Statamic user who has linked a chat account (Slack, Telegram...),
 * so Converse's linked accounts can point at them. See StatamicAccount.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('statamic_converse_accounts', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statamic_converse_accounts');
    }
};
