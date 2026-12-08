<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Statamic users have string ids (UUIDs for flat-file users, and often for
 * database users too). The Laravel AI SDK stores the chat user as an integer
 * participant id, and Converse's linked accounts store an integer account id.
 */
return new class extends Migration
{
    /**
     * @var array<string, string>
     */
    protected array $columns = [
        'agent_conversations' => 'participant_id',
        'agent_conversation_messages' => 'participant_id',
        'converse_linked_accounts' => 'account_id',
    ];

    public function up(): void
    {
        foreach ($this->columns as $table => $column) {
            if (! Schema::connection($this->getConnection())->hasTable($table)) {
                continue;
            }

            Schema::connection($this->getConnection())->table($table, function (Blueprint $table) use ($column) {
                $column === 'account_id'
                    ? $table->string($column, 64)->change()
                    : $table->string($column, 64)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        foreach ($this->columns as $table => $column) {
            if (! Schema::connection($this->getConnection())->hasTable($table)) {
                continue;
            }

            Schema::connection($this->getConnection())->table($table, function (Blueprint $table) use ($column) {
                $column === 'account_id'
                    ? $table->unsignedBigInteger($column)->change()
                    : $table->unsignedBigInteger($column)->nullable()->change();
            });
        }
    }
};
