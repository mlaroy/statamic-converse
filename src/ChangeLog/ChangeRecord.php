<?php

namespace Cascadia\StatamicConverse\ChangeLog;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One write tool call the assistant asked to make: who asked, on which
 * channel, who approved or rejected it, and what changed on which entries.
 *
 * @property int $id
 * @property ?string $tool_call_id
 * @property ?string $thread_id
 * @property string $tool
 * @property ?string $channel
 * @property string $outcome
 * @property ?string $requested_by
 * @property ?string $requested_by_name
 * @property ?string $decided_by
 * @property ?string $decided_by_name
 * @property ?string $summary
 * @property ?array<string, mixed> $arguments
 * @property ?list<array<string, mixed>> $entries
 * @property ?string $error
 * @property ?Carbon $decided_at
 * @property Carbon $created_at
 */
class ChangeRecord extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $table = 'statamic_converse_changes';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'arguments' => 'array',
            'entries' => 'array',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * Asked by or decided by this Statamic user.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInvolving(Builder $query, string $user): void
    {
        $query->where(fn (Builder $query) => $query->where('requested_by', $user)->orWhere('decided_by', $user));
    }
}
