<?php

namespace Cascadia\StatamicConverse\Http\Controllers;

use Cascadia\StatamicConverse\Permissions;
use Cascadia\StatamicConverse\Usage\Caps;
use Cascadia\StatamicConverse\Usage\UsageRecord;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\Facades\User;
use Throwable;

/**
 * Pro: CP > Tools > Assistant > Usage. This month's tokens and estimated
 * cost per person and for the site, against the spending caps.
 */
class UsageController
{
    public function index(): Response
    {
        abort_unless(Caps::enabled(), 404);

        $viewer = User::current();
        abort_unless(Permissions::canViewUsage($viewer), 403);

        try {
            $rows = UsageRecord::query()->thisMonth()
                ->select('user_id', DB::raw('max(user_name) as user_name'), DB::raw('sum(input_tokens) as input'), DB::raw('sum(coalesce(cached_input_tokens, 0)) as cached'), DB::raw('sum(output_tokens) as output'), DB::raw('sum(cost) as cost'), DB::raw('count(*) as calls'))
                ->groupBy('user_id')
                ->get();
        } catch (Throwable) {
            $rows = collect();
        }

        $people = $rows->map(function ($row): array {
            $user = $row->user_id ? User::find($row->user_id) : null;
            $limits = $user ? Caps::userLimits($user) : ['tokens' => null, 'cost' => null];
            $tokens = (int) $row->input + (int) $row->output;

            return [
                'name' => $user?->name() ?: ($row->user_name ?: __('Nobody (scheduled or unlinked)')),
                'input' => (int) $row->input,
                'cached' => (int) $row->cached,
                'output' => (int) $row->output,
                'tokens' => $tokens,
                'cost' => $row->cost === null ? null : round((float) $row->cost, 2),
                'calls' => (int) $row->calls,
                'limit' => $this->limit($limits),
                'percent' => $this->percent(Caps::fraction(['tokens' => $tokens, 'cost' => (float) $row->cost, 'limits' => $limits])),
            ];
        })->sortByDesc('tokens')->values()->all();

        $site = Caps::used();

        return Inertia::render('statamic-converse::Usage', [
            'title' => __('Usage'),
            'assistantUrl' => cp_route('converse.assistant'),
            'month' => now()->format('F Y'),
            'resetsOn' => Caps::resetsOn(),
            'people' => $people,
            'site' => [
                'tokens' => $site['tokens'],
                'cost' => round($site['cost'], 2),
                'limit' => $this->limit(Caps::siteLimits()),
                'percent' => $this->percent(Caps::fraction([...$site, 'limits' => Caps::siteLimits()])),
            ],
        ]);
    }

    /**
     * @param  array{tokens: ?int, cost: ?float}  $limits
     */
    protected function limit(array $limits): ?string
    {
        $parts = array_filter([
            $limits['tokens'] !== null ? number_format($limits['tokens']).' tokens' : null,
            $limits['cost'] !== null ? '$'.number_format($limits['cost'], 2) : null,
        ]);

        return $parts === [] ? null : implode(' or ', $parts);
    }

    protected function percent(?float $fraction): ?int
    {
        return $fraction === null ? null : (int) floor($fraction * 100);
    }
}
