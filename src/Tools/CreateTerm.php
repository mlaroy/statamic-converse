<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\HandlesTerms;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Taxonomies\Taxonomy as TaxonomyContract;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Facades\Site;
use Statamic\Facades\Term;
use Statamic\Support\Str;
use Stringable;

/**
 * Pro: adds a term to a taxonomy, e.g. a new tag. Needs the "create
 * {taxonomy} terms" permission.
 */
class CreateTerm extends WriteTool
{
    use HandlesTerms;
    use ProOnly;

    public function name(): string
    {
        return 'create_term';
    }

    public function description(): Stringable|string
    {
        return 'Add a new term to a taxonomy (a tag, category...). Check list_terms first so you don\'t make a duplicate.';
    }

    protected function approvalReason(Request $request): string
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $title = trim((string) ($request['title'] ?? ''));
        $taxonomy = trim((string) ($request['taxonomy'] ?? ''));

        if (! $user) {
            return "Add \"{$title}\" to {$taxonomy}.\n\nNo one is signed in as a Statamic user for this chat, so this change can't run.";
        }

        $plan = $this->plan($user, $request);

        return is_string($plan)
            ? "Add \"{$title}\" to {$taxonomy}.\n\nThis will be refused: {$plan}"
            : "Add the term \"{$plan['title']}\" (slug: {$plan['slug']}) to {$plan['taxonomy']->title()}.";
    }

    public function plannedChanges(Request $request): array
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $plan = $user ? $this->plan($user, $request) : 'nobody';

        return is_string($plan) ? [] : [[
            'subject' => ['id' => "{$plan['taxonomy']->handle()}::{$plan['slug']}", 'title' => $plan['title'], 'collection' => $plan['taxonomy']->handle(), 'site' => $plan['site']],
            'before' => [],
            'after' => ['title' => $plan['title'], 'slug' => $plan['slug']],
        ]];
    }

    public function handle(Request $request): Stringable|string
    {
        if ($pro = $this->proRefusal()) {
            return json_encode(['error' => $pro]);
        }

        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage().' Nothing was created.');
        }

        $plan = $this->plan($user, $request);

        if ($problem = $this->approvedPlanProblem($request, $plan)) {
            $this->forgetPlan($plan);

            return $this->error($problem);
        }

        if (is_string($plan)) {
            return $this->error($plan.' Nothing was created.');
        }

        $term = Term::make()->taxonomy($plan['taxonomy'])->in($plan['site']);
        $term->published(true)->data(['title' => $plan['title']]);
        $term->term()->slug($plan['slug']);
        $term->updateLastModified($user)->save();

        Container::getInstance()->make(ChangeRecorder::class)->note($this->termSubject($term), [], ['title' => $plan['title'], 'slug' => $plan['slug']]);

        return json_encode([
            'created' => ['id' => $term->id(), 'title' => $plan['title'], 'slug' => $plan['slug'], 'taxonomy' => $plan['taxonomy']->handle()],
            'by' => $this->userName($user),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{taxonomy: TaxonomyContract, site: string, title: string, slug: string}|string
     */
    protected function plan(StatamicUser $user, Request $request): array|string
    {
        $reference = trim((string) ($request['taxonomy'] ?? ''));
        $taxonomy = $this->findTaxonomy($user, $reference);

        if (! $taxonomy) {
            return "There's no taxonomy [{$reference}] that {$this->userName($user)} can view.";
        }

        $site = $taxonomy->sites()->first() ?? Site::default()->handle();

        if (! Gate::forUser($user)->allows('create', [TermContract::class, $taxonomy, Site::get($site)])) {
            return "{$this->userName($user)} doesn't have permission to create {$taxonomy->title()} terms in the control panel.";
        }

        $title = trim((string) ($request['title'] ?? ''));

        if ($title === '') {
            return 'A new term needs a title.';
        }

        $slug = Str::slug(trim((string) ($request['slug'] ?? '')) ?: $title, '-', Site::get($site)?->lang());

        if ($slug === '') {
            return 'A new term needs a title with letters or numbers in it.';
        }

        if ($existing = Term::find("{$taxonomy->handle()}::{$slug}")) {
            return "{$taxonomy->title()} already has \"{$existing->title()}\" (slug: {$slug}).";
        }

        return ['taxonomy' => $taxonomy, 'site' => $site, 'title' => $title, 'slug' => $slug];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'taxonomy' => $schema->string()->required()->description('The taxonomy\'s handle or title, e.g. "tags".'),
            'title' => $schema->string()->required()->description('The new term\'s title.'),
            'slug' => $schema->string()->description('Only if the person asked for a particular slug; otherwise it\'s made from the title.'),
        ];
    }
}
