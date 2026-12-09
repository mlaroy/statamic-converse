<?php

namespace Cascadia\StatamicConverse\Usage;

use Cascadia\StatamicConverse\Support\Edition;
use Illuminate\Support\Carbon;
use Statamic\Contracts\Auth\User as StatamicUser;
use Throwable;

/**
 * Pro: this month's usage against the spending caps (config
 * statamic-converse.caps), for one person and for the whole site.
 */
class Caps
{
    public static function enabled(): bool
    {
        return Edition::isPro();
    }

    /**
     * @return array{tokens: int, cost: float}
     */
    public static function used(?string $userId = null, ?Carbon $now = null): array
    {
        try {
            $row = UsageRecord::query()->thisMonth($now)
                ->when($userId !== null, fn ($query) => $query->where('user_id', $userId))
                ->selectRaw('coalesce(sum(input_tokens), 0) + coalesce(sum(output_tokens), 0) as tokens, coalesce(sum(cost), 0) as cost')
                ->first();
        } catch (Throwable) {
            return ['tokens' => 0, 'cost' => 0.0]; // No table yet (migrations not run).
        }

        return ['tokens' => (int) ($row->tokens ?? 0), 'cost' => round((float) ($row->cost ?? 0), 4)];
    }

    /**
     * The person's own monthly limits: their roles' (most generous), super
     * users', or the default.
     *
     * @return array{tokens: ?int, cost: ?float}
     */
    public static function userLimits(StatamicUser $user): array
    {
        $caps = (array) config('statamic-converse.caps', []);
        $default = ['tokens' => static::number($caps['user_tokens'] ?? null, true), 'cost' => static::number($caps['user_cost'] ?? null)];

        if ($user->isSuper() && array_key_exists('super', $caps)) {
            return ['tokens' => static::number($caps['super']['tokens'] ?? null, true), 'cost' => static::number($caps['super']['cost'] ?? null)];
        }

        $roles = collect((array) ($caps['roles'] ?? []))
            ->filter(fn ($limits, $role) => rescue(fn () => $user->hasRole((string) $role), false, report: false));

        if ($roles->isEmpty()) {
            return $default;
        }

        $most = fn (string $key, bool $int) => $roles->contains(fn ($limits) => static::number($limits[$key] ?? null, $int) === null)
            ? null
            : $roles->map(fn ($limits) => static::number($limits[$key] ?? null, $int))->max();

        return ['tokens' => $most('tokens', true), 'cost' => $most('cost', false)];
    }

    /**
     * @return array{tokens: ?int, cost: ?float}
     */
    public static function siteLimits(): array
    {
        $caps = (array) config('statamic-converse.caps', []);

        return ['tokens' => static::number($caps['site_tokens'] ?? null, true), 'cost' => static::number($caps['site_cost'] ?? null)];
    }

    /**
     * Where this person stands this month.
     *
     * @return array{user: array<string, mixed>, site: array<string, mixed>, fraction: ?float, reached: bool, reached_by: ?string}
     */
    public static function status(StatamicUser $user, ?Carbon $now = null): array
    {
        $mine = [...static::used((string) $user->id(), $now), 'limits' => static::userLimits($user)];
        $site = [...static::used(null, $now), 'limits' => static::siteLimits()];

        $fractions = array_filter([
            'user' => static::fraction($mine),
            'site' => static::fraction($site),
        ], fn ($value) => $value !== null);

        $fraction = $fractions === [] ? null : max($fractions);
        $reachedBy = collect($fractions)->filter(fn ($value) => $value >= 1)->keys()->first();

        return ['user' => $mine, 'site' => $site, 'fraction' => $fraction, 'reached' => $reachedBy !== null, 'reached_by' => $reachedBy];
    }

    /**
     * @param  array{tokens: int, cost: float, limits: array{tokens: ?int, cost: ?float}}  $usage
     */
    public static function fraction(array $usage): ?float
    {
        $parts = array_filter([
            $usage['limits']['tokens'] !== null ? ($usage['limits']['tokens'] > 0 ? $usage['tokens'] / $usage['limits']['tokens'] : 1.0) : null,
            $usage['limits']['cost'] !== null ? ($usage['limits']['cost'] > 0 ? $usage['cost'] / $usage['limits']['cost'] : 1.0) : null,
        ], fn ($value) => $value !== null);

        return $parts === [] ? null : max($parts);
    }

    /**
     * When the limits start again: the 1st of next month, e.g. "Jan 1".
     */
    public static function resetsOn(?Carbon $now = null): string
    {
        return ($now ?? now())->copy()->startOfMonth()->addMonth()->format('M j');
    }

    protected static function number(mixed $value, bool $int = false): int|float|null
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return $int ? (int) $value : (float) $value;
    }
}
