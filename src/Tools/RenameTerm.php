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
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Facades\Site;
use Statamic\Facades\Term;
use Statamic\Support\Str;
use Stringable;

/**
 * Pro: renames a term. The slug only changes when the person asks for it,
 * since links and entries use it (Statamic updates the entries itself).
 * Needs the "edit {taxonomy} terms" permission.
 */
class RenameTerm extends WriteTool
{
    use HandlesTerms;
    use ProOnly;

    public function name(): string
    {
        return 'rename_term';
    }

    public function description(): Stringable|string
    {
        return 'Rename a taxonomy term. Only pass a new slug if the person asked to change the slug too.';
    }

    protected function approvalReason(Request $request): string
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $reference = trim((string) ($request['term'] ?? ''));

        if (! $user) {
            return "Rename \"{$reference}\".\n\nNo one is signed in as a Statamic user for this chat, so this change can't run.";
        }

        $plan = $this->plan($user, $request);

        if (is_string($plan)) {
            return "Rename \"{$reference}\".\n\nThis will be refused: {$plan}";
        }

        return "Rename a {$plan['term']->taxonomy()->title()} term:\n"
            .collect($plan['after'])->map(fn ($value, $key) => '• '.ucfirst($key).": {$plan['before'][$key]} → {$value}")->implode("\n");
    }

    public function plannedChanges(Request $request): array
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $plan = $user ? $this->plan($user, $request) : 'nobody';

        return is_string($plan) ? [] : [[
            'subject' => $this->termSubject($plan['term']),
            'before' => $plan['before'],
            'after' => $plan['after'],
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
            return $this->error($e->getMessage().' Nothing was changed.');
        }

        $plan = $this->plan($user, $request);

        if ($problem = $this->approvedPlanProblem($request, $plan)) {
            $this->forgetPlan($plan);

            return $this->error($problem);
        }

        if (is_string($plan)) {
            return $this->error($plan.' Nothing was changed.');
        }

        $term = $plan['term'];
        $subject = $this->termSubject($term);

        if (isset($plan['after']['title'])) {
            $term->set('title', $plan['after']['title']);
        }

        if (isset($plan['after']['slug'])) {
            $term->slug($plan['after']['slug']);
        }

        $term->updateLastModified($user)->save();

        Container::getInstance()->make(ChangeRecorder::class)->note(
            [...$subject, 'id' => (string) $term->id(), 'title' => (string) $term->title()],
            $plan['before'],
            $plan['after'],
        );

        return json_encode([
            'renamed' => ['id' => $term->id(), 'title' => (string) $term->title(), 'slug' => $term->slug()],
            'by' => $this->userName($user),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{term: TermContract, before: array<string, string>, after: array<string, string>}|string
     */
    protected function plan(StatamicUser $user, Request $request): array|string
    {
        $reference = trim((string) ($request['taxonomy'] ?? ''));
        $taxonomy = $this->findTaxonomy($user, $reference);

        if (! $taxonomy) {
            return "There's no taxonomy [{$reference}] that {$this->userName($user)} can view.";
        }

        $term = $this->findTerm($taxonomy, (string) ($request['term'] ?? ''));

        if (! $term) {
            return "{$taxonomy->title()} has no term [{$request['term']}].";
        }

        if (method_exists($term, 'in') && ! method_exists($term, 'locale')) {
            $term = $term->in($taxonomy->sites()->first() ?? Site::default()->handle());
        }

        if (! Gate::forUser($user)->allows('edit', $term)) {
            return "{$this->userName($user)} doesn't have permission to edit {$taxonomy->title()} terms in the control panel.";
        }

        $before = [];
        $after = [];
        $title = trim((string) ($request['title'] ?? ''));

        if ($title !== '' && $title !== (string) $term->title()) {
            $before['title'] = (string) $term->title();
            $after['title'] = $title;
        }

        $slug = trim((string) ($request['slug'] ?? ''));

        if ($slug !== '') {
            $slug = Str::slug($slug, '-', Site::get($taxonomy->sites()->first() ?? Site::default()->handle())?->lang());

            if ($slug !== $term->slug()) {
                if (Term::find("{$taxonomy->handle()}::{$slug}")) {
                    return "{$taxonomy->title()} already has a term with the slug \"{$slug}\".";
                }

                $before['slug'] = $term->slug();
                $after['slug'] = $slug;
            }
        }

        if ($after === []) {
            return 'That term already has that name, so there\'s nothing to change.';
        }

        return ['term' => $term, 'before' => $before, 'after' => $after];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'taxonomy' => $schema->string()->required()->description('The taxonomy\'s handle or title.'),
            'term' => $schema->string()->required()->description('The term\'s slug or current title.'),
            'title' => $schema->string()->required()->description('The new title.'),
            'slug' => $schema->string()->description('A new slug, only if the person asked to change it.'),
        ];
    }
}
