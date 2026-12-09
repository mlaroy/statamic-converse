<?php

namespace Cascadia\StatamicConverse\Tools\Concerns;

use Illuminate\Support\Facades\Gate;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Taxonomy as TaxonomyContract;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Fields\Field;

/**
 * Pro: finding taxonomies, terms and the terms field on an entry.
 */
trait HandlesTerms
{
    /**
     * A taxonomy the user can see terms in, by handle or title.
     */
    protected function findTaxonomy(StatamicUser $user, string $reference): ?TaxonomyContract
    {
        $reference = trim($reference);

        $taxonomy = Taxonomy::findByHandle($reference)
            ?? Taxonomy::all()->first(fn (TaxonomyContract $taxonomy): bool => strcasecmp($taxonomy->title(), $reference) === 0);

        return $taxonomy && Gate::forUser($user)->allows('view', $taxonomy) ? $taxonomy : null;
    }

    /**
     * A term in the taxonomy, by slug, id ("tags::waterfront") or title.
     */
    protected function findTerm(TaxonomyContract $taxonomy, string $reference): ?TermContract
    {
        $reference = trim($reference);
        $slug = str_contains($reference, '::') ? substr($reference, strpos($reference, '::') + 2) : $reference;

        return Term::find("{$taxonomy->handle()}::{$slug}")
            ?? Term::query()->where('taxonomy', $taxonomy->handle())->get()
                ->first(fn (TermContract $term): bool => strcasecmp((string) $term->title(), $reference) === 0
                    || strcasecmp((string) $term->slug(), $slug) === 0);
    }

    /**
     * The entry's field that holds terms from this taxonomy: the one named
     * after it if there is one (Statamic adds it when a collection uses the
     * taxonomy), otherwise the first terms field that allows it.
     */
    protected function termsField(EntryContract $entry, TaxonomyContract $taxonomy): ?Field
    {
        $fields = $entry->blueprint()?->fields()->all()
            ->filter(fn (Field $field): bool => $field->type() === 'terms'
                && in_array($taxonomy->handle(), $this->fieldTaxonomies($field), true));

        return $fields?->get($taxonomy->handle()) ?? $fields?->first();
    }

    /**
     * Why the assistant can't set this terms field, or null: fields the
     * publish form doesn't let people edit, and taxonomies they can't view.
     */
    protected function termsFieldRefusal(StatamicUser $user, Field $field): ?string
    {
        if (in_array($field->visibility(), ['hidden', 'computed', 'read_only'], true)) {
            return "\"{$field->display()}\" can't be edited in the control panel, so the assistant can't change it either.";
        }

        foreach ($this->fieldTaxonomies($field) as $handle) {
            $taxonomy = Taxonomy::findByHandle($handle);

            if (! $taxonomy || ! Gate::forUser($user)->allows('view', $taxonomy)) {
                return "\"{$field->display()}\" uses a taxonomy {$this->userName($user)} can't view.";
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    protected function fieldTaxonomies(Field $field): array
    {
        return array_values(array_filter((array) ($field->get('taxonomies') ?? $field->get('taxonomy') ?? [$field->handle()])));
    }

    /**
     * Whether the entry's collection uses this taxonomy.
     */
    protected function usesTaxonomy(EntryContract $entry, TaxonomyContract $taxonomy): bool
    {
        return $entry->collection()->taxonomies()->contains(fn ($used): bool => $used->handle() === $taxonomy->handle());
    }

    /**
     * @return array{id: string, title: string, collection: string, site: ?string}
     */
    protected function termSubject(TermContract $term): array
    {
        return [
            'id' => (string) $term->id(),
            'title' => (string) $term->title(),
            'collection' => $term->taxonomyHandle(),
            'site' => method_exists($term, 'locale') ? $term->locale() : null,
        ];
    }
}
