<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\ActsAsStatamicUser;
use Cascadia\StatamicConverse\Tools\Concerns\HandlesTerms;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Stringable;

/**
 * Pro: a taxonomy's terms, if the user can view them. With no taxonomy,
 * the taxonomies they can view.
 */
class ListTerms implements Tool
{
    use ActsAsStatamicUser;
    use HandlesTerms;
    use ProOnly;

    public const MAX_RESULTS = 100;

    public function name(): string
    {
        return 'list_terms';
    }

    public function description(): Stringable|string
    {
        return 'List the terms in a taxonomy (tags, categories...), optionally matching a search. Leave the taxonomy empty to list the taxonomies.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($pro = $this->proRefusal()) {
            return json_encode(['error' => $pro]);
        }

        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage());
        }

        $reference = trim((string) ($request['taxonomy'] ?? ''));

        if ($reference === '') {
            return json_encode([
                'taxonomies' => Taxonomy::all()
                    ->filter(fn ($taxonomy) => $this->findTaxonomy($user, $taxonomy->handle()))
                    ->map(fn ($taxonomy) => ['handle' => $taxonomy->handle(), 'title' => $taxonomy->title()])
                    ->values()->all(),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $taxonomy = $this->findTaxonomy($user, $reference);

        if (! $taxonomy) {
            return $this->error("There's no taxonomy [{$reference}] that {$this->userName($user)} can view.");
        }

        $query = mb_strtolower(trim((string) ($request['query'] ?? '')));

        $terms = Term::query()->where('taxonomy', $taxonomy->handle())->get()
            ->filter(fn (TermContract $term): bool => $query === ''
                || str_contains(mb_strtolower((string) $term->title()), $query)
                || str_contains((string) $term->slug(), $query))
            ->sortBy(fn (TermContract $term) => mb_strtolower((string) $term->title()))
            ->values();

        return json_encode([
            'taxonomy' => ['handle' => $taxonomy->handle(), 'title' => $taxonomy->title()],
            'total' => $terms->count(),
            'terms' => $terms->take(self::MAX_RESULTS)->map(fn (TermContract $term): array => [
                'slug' => $term->slug(),
                'title' => (string) $term->title(),
            ])->all(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'taxonomy' => $schema->string()->description('The taxonomy\'s handle or title, e.g. "tags". Leave empty to list taxonomies.'),
            'query' => $schema->string()->description('Only terms whose title or slug contains this.'),
        ];
    }
}
