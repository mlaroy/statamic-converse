<?php

namespace Cascadia\StatamicConverse\Usage;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Pro: one model call's tokens (input includes cached input).
 *
 * @property ?string $user_id
 * @property ?string $user_name
 * @property int $input_tokens
 * @property ?int $cached_input_tokens
 * @property int $output_tokens
 * @property ?string $cost
 */
class UsageRecord extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'statamic_converse_usage';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'cached_input_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cost' => 'float',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeThisMonth(Builder $query, ?Carbon $now = null): void
    {
        $now ??= now();

        $query->where('created_at', '>=', $now->copy()->startOfMonth())->where('created_at', '<', $now->copy()->startOfMonth()->addMonth());
    }
}
