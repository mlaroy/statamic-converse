<?php

namespace Cascadia\StatamicConverse\Tools\Concerns;

use Cascadia\StatamicConverse\Support\BardContent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Globals\GlobalSet as GlobalSetContract;
use Statamic\Contracts\Globals\Variables;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Fields\Field;

/**
 * Pro: global sets, one site's localization at a time. Statamic 6 has one
 * permission per set, "edit {handle} globals", for seeing and changing it,
 * plus access to the site on multisite (its GlobalSetVariablesPolicy).
 * Without it a set is treated as if it doesn't exist.
 */
trait HandlesGlobals
{
    /**
     * Global sets the person can open in at least one of its sites.
     *
     * @return Collection<int, GlobalSetContract>
     */
    protected function viewableGlobalSets(StatamicUser $user)
    {
        return GlobalSet::all()
            ->filter(fn (GlobalSetContract $set): bool => $set->sites()
                ->contains(fn ($site) => ($variables = $set->in($site)) && Gate::forUser($user)->allows('view', $variables)))
            ->values();
    }

    /**
     * One site's values of a global set the person can edit, or why not.
     */
    protected function findGlobals(StatamicUser $user, string $reference, ?string $site = null): Variables|string
    {
        $reference = trim($reference);
        $set = GlobalSet::findByHandle($reference)
            ?? GlobalSet::all()->first(fn (GlobalSetContract $set): bool => strcasecmp((string) $set->title(), $reference) === 0);

        $missing = "There's no global set [{$reference}] that {$this->userName($user)} can see.";

        if (! $set) {
            return $missing;
        }

        $site = trim((string) $site) ?: ($set->sites()->contains(Site::default()->handle()) ? Site::default()->handle() : $set->sites()->first());

        if (! $set->sites()->contains($site)) {
            return "{$set->title()} isn't used on the site [{$site}]. Its sites: ".$set->sites()->implode(', ').'.';
        }

        $variables = $set->in($site);

        if (! $variables || ! Gate::forUser($user)->allows('view', $variables)) {
            return $set->sites()->count() > 1 && $this->viewableGlobalSets($user)->contains(fn ($viewable) => $viewable->handle() === $set->handle())
                ? "{$this->userName($user)} can't edit {$set->title()} on the {$site} site."
                : $missing;
        }

        return $variables;
    }

    /**
     * "Globals › Site settings", plus the site on multisite.
     */
    protected function globalsLabel(Variables $variables): string
    {
        return 'Globals › '.$variables->globalSet()->title().(Site::multiEnabled() ? " ({$variables->locale()})" : '');
    }

    /**
     * Values for the model: Bard as readable text with sets in place, and
     * values inherited from another site marked as such.
     *
     * @return array{values: array<string, mixed>, inherited: list<string>, fields: list<array<string, mixed>>}
     */
    protected function readableGlobals(Variables $variables): array
    {
        $blueprint = $variables->blueprint();
        $all = $variables->values()->all();
        $own = $variables->data()->all();
        $inherited = $variables->hasOrigin() ? array_values(array_diff(array_keys($all), array_keys($own))) : [];

        // Fields hidden in the blueprint aren't sent, as with get_entry.
        $hidden = $blueprint?->fields()->all()->filter(fn (Field $field): bool => $field->visibility() === 'hidden')->keys()->all() ?? [];
        $inherited = array_values(array_diff($inherited, $hidden));

        $values = collect($all)
            ->except(['updated_by', 'updated_at', ...$hidden])
            ->map(function ($value, $handle) use ($blueprint) {
                $field = $blueprint?->field($handle);

                return $field && $field->type() === 'bard' && (is_array($value) || is_string($value))
                    ? BardContent::readable($value, $field)
                    : $value;
            })
            ->all();

        $fields = $blueprint?->fields()->all()
            ->reject(fn (Field $field): bool => $field->visibility() === 'hidden')
            ->map(fn (Field $field): array => array_filter([
                'handle' => $field->handle(),
                'type' => $field->type(),
                'empty' => blank($all[$field->handle()] ?? null),
                'inherited' => in_array($field->handle(), $inherited, true) ?: null,
                'assistant_can_set' => $this->fieldRefusal($blueprint, $field->handle()) === null,
            ], fn ($value) => $value !== null))
            ->values()
            ->all() ?? [];

        return ['values' => $values, 'inherited' => $inherited, 'fields' => $fields];
    }

    /**
     * @return array{id: string, title: string, collection: string, site: string}
     */
    protected function globalsSubject(Variables $variables): array
    {
        return [
            'id' => 'globals:'.$variables->globalSet()->handle().':'.$variables->locale(),
            'title' => 'Globals › '.$variables->globalSet()->title(),
            'collection' => 'globals',
            'site' => $variables->locale(),
        ];
    }
}
