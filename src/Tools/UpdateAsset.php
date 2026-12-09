<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Assets\Asset as AssetContract;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Support\Str;
use Stringable;

/**
 * Pro: edits an existing asset's own fields (alt text, title, caption and
 * any field in its container's blueprint), with the same fieldtypes and
 * checks as update_entry_fields. Needs "edit {container} assets". It
 * doesn't rename, move or delete files.
 */
class UpdateAsset extends WriteTool
{
    use EditsFields;
    use ProOnly;

    public function name(): string
    {
        return 'update_asset_fields';
    }

    public function description(): Stringable|string
    {
        return 'Change an existing asset\'s own fields, such as its alt text, title or caption (whatever its container\'s blueprint has). Find the asset with search_assets first. It can\'t rename, move or delete files.';
    }

    protected function approvalReason(Request $request): string
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $reference = trim((string) ($request['asset'] ?? ''));

        if (! $user) {
            return "Change fields on asset {$reference}.\n\nNo one is signed in as a Statamic user for this chat, so this change can't run.";
        }

        $plan = $this->plan($user, $request);

        if (is_string($plan)) {
            return "Change fields on asset {$reference}.\n\nThis will be refused: {$plan}";
        }

        $count = count($plan['changes']);

        return "Change {$count} ".Str::plural('field', $count)." on asset {$plan['asset']->path()}:\n"
            .collect($plan['changes'])->map(fn (array $change): string => "• {$change['label']}: {$change['shown_before']} → {$change['shown_after']}")->implode("\n")
            ."\n\nEvery page that uses this file shows the new values.";
    }

    public function plannedChanges(Request $request): array
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $plan = $user ? $this->plan($user, $request) : 'nobody';

        return is_string($plan) ? [] : [[
            'subject' => $this->assetSubject($plan['asset']),
            'before' => collect($plan['changes'])->map(fn (array $change) => $change['before'])->all(),
            'after' => collect($plan['changes'])->map(fn (array $change) => $change['after'])->all(),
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

        /** @var AssetContract $asset */
        $asset = $plan['asset'];

        foreach ($plan['changes'] as $handle => $change) {
            $change['after'] === null ? $asset->remove($handle) : $asset->set($handle, $change['after']);
        }

        $asset->save();

        Container::getInstance()->make(ChangeRecorder::class)->note(
            $this->assetSubject($asset),
            collect($plan['changes'])->map(fn (array $change) => $change['before'])->all(),
            collect($plan['changes'])->map(fn (array $change) => $change['after'])->all(),
        );

        return json_encode([
            'changed' => array_keys($plan['changes']),
            'asset' => ['id' => $asset->id(), 'path' => $asset->path(), 'edit_url' => $asset->editUrl()],
            'by' => $this->userName($user),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{asset: AssetContract, changes: array<string, array<string, mixed>>}|string
     */
    protected function plan(StatamicUser $user, Request $request): array|string
    {
        $reference = trim((string) ($request['asset'] ?? ''));
        $container = trim((string) ($request['container'] ?? ''));
        $asset = Asset::find($reference)
            ?? ($container !== '' ? Asset::find("{$container}::".ltrim($reference, '/')) : null)
            ?? (AssetContainer::all()->count() === 1 ? Asset::find(AssetContainer::all()->first()->handle().'::'.ltrim($reference, '/')) : null);

        if (! $asset || ! Gate::forUser($user)->allows('view', $asset)) {
            return "There's no asset \"{$reference}\" that {$this->userName($user)} can see. Use search_assets to find it.";
        }

        if (! Gate::forUser($user)->allows('edit', $asset)) {
            return "{$this->userName($user)} doesn't have permission to edit {$asset->container()->title()} assets in the control panel.";
        }

        $requested = $this->requestedFields($request['fields'] ?? []);

        if ($requested === []) {
            return 'Say which fields to change and their new values.';
        }

        $blueprint = $asset->blueprint();
        $stored = $asset->data()->all();
        $options = $this->requestedOptions($request['fields'] ?? []);
        $values = $stored;

        foreach ($requested as $handle => $value) {
            if ($refusal = $this->fieldRefusal($blueprint, $handle)) {
                return $refusal;
            }

            [$parsed, $error] = $this->parseFieldValue($blueprint->field($handle), $value, $user, $options[$handle]['mode'] ?? 'replace', $stored[$handle] ?? null);

            if ($error) {
                return $error;
            }

            $values[$handle] = $parsed;
        }

        [$processed, $errors] = $this->validateFields($blueprint, $values, array_keys($requested));

        if ($errors !== []) {
            return 'Those values don\'t fit the asset blueprint: '.implode(' ', $errors);
        }

        $changes = [];

        foreach (array_keys($requested) as $handle) {
            $before = $stored[$handle] ?? null;
            $after = $processed[$handle] ?? null;

            if (json_encode($before) === json_encode($after)) {
                continue;
            }

            $field = $blueprint->field($handle);
            $changes[$handle] = [
                'label' => (string) $field->display(),
                'before' => $before,
                'after' => $after,
                'shown_before' => $this->describeValue($field, $before),
                'shown_after' => $this->describeNewValue($field, $after),
            ];
        }

        if ($changes === []) {
            return 'Those fields already have those values, so there\'s nothing to change.';
        }

        return ['asset' => $asset, 'changes' => $changes];
    }

    /**
     * @return array{id: string, title: string, collection: string}
     */
    protected function assetSubject(AssetContract $asset): array
    {
        return ['id' => $asset->id(), 'title' => $asset->path(), 'collection' => $asset->containerHandle()];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'asset' => $schema->string()->required()->description('The asset\'s id ("container::path") or path, from search_assets.'),
            'container' => $schema->string()->description('The container handle, if you only have a path.'),
            'fields' => $schema->array()->items($schema->object([
                'handle' => $schema->string()->required()->description('The field\'s handle, e.g. alt.'),
                'value' => $schema->string()->required()->description('The new value; empty to clear.'),
            ]))->required()->description('The fields to change.'),
        ];
    }
}
