<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Support\ChatFiles;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Attachment;
use Laravel\Converse\ThreadContext;
use Statamic\Assets\AssetUploader;
use Statamic\Contracts\Assets\Asset as AssetContract;
use Statamic\Contracts\Assets\AssetContainer as ContainerContract;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\AssetContainer;
use Statamic\Fields\Field;
use Statamic\Rules\AllowedFile;
use Statamic\Support\Str;
use Stringable;
use Throwable;

/**
 * Pro: saves a file someone attached in the chat (an image, a PDF) as an
 * asset, and optionally puts it on an entry's Assets field, in one
 * approval. The field's container and folder are used when there's an
 * entry; the container's own upload rules apply (allowed file types and
 * any validation set on the container), the filename is made safe the way
 * the control panel does it, and the person needs upload permission for
 * the container (and edit permission for the entry).
 */
class UploadAttachment extends WriteTool
{
    use EditsFields;

    public function name(): string
    {
        return 'upload_attachment';
    }

    public function description(): Stringable|string
    {
        return 'Save a file the person attached in this chat as an asset, by the id from list_chat_files (or the attachment_id on its <attachment> tag). Give an entry and its Assets field to put it there too, all in one approval. If the person didn\'t say which folder and the container has folders, ask them first (list_asset_folders). Alt text is optional; write a short, plain description for images.';
    }

    protected function approvalReason(Request $request): string
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $heading = 'Upload a file from this chat.';

        if (! $user) {
            return $heading."\n\nNo one is signed in as a Statamic user for this chat, so this change can't run.";
        }

        $plan = $this->plan($user, $request);

        if (is_string($plan)) {
            return $heading."\n\nThis will be refused: {$plan}";
        }

        $lines = [
            "Upload {$plan['filename']} (".Str::fileSizeForHumans($plan['size'], 0).') to '.$this->destination($plan['container'], $plan['path']),
        ];

        if ($plan['entry']) {
            $lines[] = 'Add it to '.$plan['field']->display().' on '.$this->label($plan['entry']).($plan['replaces'] ? ', replacing '.implode(', ', array_map('basename', $plan['replaces'])) : '');
        }

        if ($plan['alt'] !== null) {
            $lines[] = "Alt text: {$plan['alt']}";
        }

        @unlink($plan['file']->getPathname());

        return implode("\n", $lines);
    }

    public function plannedChanges(Request $request): array
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $plan = $user ? $this->plan($user, $request) : 'nobody';

        if (is_string($plan)) {
            return [];
        }

        $changes = [[
            'subject' => ['id' => "{$plan['container']->handle()}::{$plan['path']}", 'title' => $plan['filename'], 'collection' => $plan['container']->handle()],
            'before' => [],
            'after' => array_filter(['path' => $plan['path'], 'size' => $plan['size'], 'alt' => $plan['alt']], fn ($v) => $v !== null),
        ]];

        if ($plan['entry']) {
            $changes[] = ['entry' => $plan['entry'], 'after' => [$plan['field']->handle() => $plan['value']]];
        }

        @unlink($plan['file']->getPathname());

        return $changes;
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage().' Nothing was uploaded.');
        }

        $plan = $this->plan($user, $request);

        if (is_string($plan)) {
            return $this->error($plan.' Nothing was uploaded.');
        }

        /** @var ContainerContract $container */
        $container = $plan['container'];

        $asset = $container->makeAsset($plan['path'])->upload($plan['file']);

        if (! $asset instanceof AssetContract) {
            return $this->error('Statamic didn\'t accept the upload. Nothing was uploaded.');
        }

        if ($plan['alt'] !== null) {
            $asset->set('alt', $plan['alt'])->save();
        }

        Container::getInstance()->make(ChangeRecorder::class)->note(
            ['id' => $asset->id(), 'title' => $asset->basename(), 'collection' => $container->handle()],
            [],
            array_filter(['path' => $asset->path(), 'size' => $asset->size(), 'alt' => $plan['alt']], fn ($v) => $v !== null),
        );

        $savedAs = null;

        if ($plan['entry']) {
            $plan['entry']->set($plan['field']->handle(), $plan['stored']);
            $savedAs = $this->saveAs($plan['entry'], $user);
        }

        return json_encode(array_filter([
            'uploaded' => ['id' => $asset->id(), 'path' => $asset->path(), 'url' => $asset->absoluteUrl()],
            'entry' => $plan['entry'] ? $this->summarize($plan['entry']) : null,
            'saved_as' => $savedAs,
            'by' => $this->userName($user),
        ]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{attachment: Attachment, file: UploadedFile, filename: string, size: int, container: ContainerContract, path: string, alt: ?string, entry: ?EntryContract, field: ?Field, value: mixed, stored: mixed, replaces: list<string>}|string
     */
    protected function plan(StatamicUser $user, Request $request): array|string
    {
        $thread = Container::getInstance()->make(ThreadContext::class)->thread();
        $id = trim((string) ($request['attachment_id'] ?? ''));

        $attachment = ChatFiles::find($thread, $id);

        if (! $attachment) {
            return "There's no file [{$id}] attached in this chat. list_chat_files shows the ones there are.";
        }

        // Where it goes: the entry's field, or a container and folder.
        $entry = null;
        $field = null;

        if (filled($request['entry'] ?? null)) {
            $entry = $this->findEntry($user, (string) $request['entry'], $request['collection'] ?? null);

            if (! $entry) {
                return $this->missingEntry($user, (string) $request['entry'], $request['collection'] ?? null);
            }

            if ($refusal = $this->refusal($user, $entry, ['edit'])) {
                return $refusal;
            }

            $field = $entry->blueprint()->field((string) ($request['field'] ?? ''));

            if (! $field || $field->type() !== 'assets') {
                $fields = $entry->blueprint()->fields()->all()->filter(fn (Field $field) => $field->type() === 'assets')->keys()->implode(', ');

                return "Name the entry's Assets field to put it in".($fields !== '' ? " ({$fields})" : ' (this entry has none)').'.';
            }

            $container = $this->assetContainerFor($field);
            $fieldFolder = trim((string) $field->get('folder'), '/');
            $folder = $this->chosenFolder($request) ?? ($fieldFolder !== '' ? $fieldFolder : null);

            if ($field->get('restrict') && $fieldFolder !== '' && $folder !== $fieldFolder && ! Str::startsWith((string) $folder, $fieldFolder.'/')) {
                return "\"{$field->display()}\" only takes files from the {$fieldFolder} folder.";
            }
        } else {
            $wanted = trim((string) ($request['container'] ?? ''));
            $container = $wanted !== ''
                ? AssetContainer::all()->first(fn (ContainerContract $container) => $container->handle() === $wanted || strcasecmp($container->title(), $wanted) === 0)
                : (AssetContainer::all()->count() === 1 ? AssetContainer::all()->first() : null);
            $folder = $this->chosenFolder($request);
        }

        if (! $container) {
            return 'Say which asset container to upload to.';
        }

        if (! Gate::forUser($user)->allows('store', [AssetContract::class, $container])) {
            return "{$this->userName($user)} doesn't have permission to upload {$container->title()} assets in the control panel.";
        }

        // Where in the container: the person decides, unless there's only the top level.
        $folders = $container->folders()->sort()->values();

        if ($folder === null) {
            if ($folders->isNotEmpty()) {
                return "Ask the person which folder in {$container->title()} it should go in before uploading: the top level (folder \"/\") or ".$folders->take(20)->implode(', ').($folders->count() > 20 ? ' (list_asset_folders has them all)' : '').'. Then call this again with that folder.';
            }

            $folder = '';
        }

        if ($folder !== '' && ! $folders->contains($folder)) {
            return "{$container->title()} has no folder \"{$folder}\". The assistant can't create folders yet, so pick an existing one (list_asset_folders), or create it in the control panel first.";
        }

        // The filename, made safe the way the control panel does it.
        $original = (string) ($attachment->name() ?: basename((string) $attachment->path()));
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $wantedName = trim((string) ($request['filename'] ?? ''));
        $filename = AssetUploader::getSafeFilename($wantedName !== ''
            ? pathinfo($wantedName, PATHINFO_FILENAME).($extension !== '' ? ".{$extension}" : '')
            : $original);
        $path = ltrim(($folder !== '' ? $folder.'/' : '').$filename, '/');

        if ($container->asset($path)) {
            return "There's already a file at {$path} in {$container->title()}. Give it another filename, or use the existing one with update_entry_fields.";
        }

        // The container's own upload rules.
        try {
            $temporary = tempnam(sys_get_temp_dir(), 'converse-upload-');
            file_put_contents($temporary, $attachment->contents());
        } catch (Throwable) {
            return 'That file is no longer available. Ask the person to attach it again.';
        }

        $file = new UploadedFile($temporary, $filename, $attachment->mimeType(), null, true);
        $rules = collect($container->validationRules())->map(fn ($rule) => \Facades\Statamic\Fields\Validator::parse($rule))->all();
        $validator = Validator::make(['file' => $file], ['file' => ['file', new AllowedFile, ...$rules]], [], ['file' => $filename]);

        if ($validator->fails()) {
            @unlink($temporary);

            return "{$container->title()} won't take {$filename}: ".implode(' ', $validator->errors()->all());
        }

        $alt = filled($request['alt'] ?? null) ? trim((string) $request['alt']) : null;

        if ($alt !== null && ! $container->blueprint()?->hasField('alt')) {
            return "{$container->title()} assets have no alt text field.";
        }

        $value = null;
        $stored = null;
        $replaces = [];

        if ($entry) {
            $old = array_values(array_filter((array) $entry->get($field->handle())));
            $max = (int) $field->get('max_files');

            if ($max === 1) {
                $replaces = $old;
                $new = [$path];
            } else {
                $new = [...$old, $path];

                if ($max > 0 && count($new) > $max) {
                    return "\"{$field->display()}\" already holds {$max} ".Str::plural('file', $max).', so remove one first.';
                }
            }

            $value = $new;
            $stored = $max === 1 ? $path : $new;
        }

        return [
            'attachment' => $attachment,
            'file' => $file,
            'filename' => $filename,
            'size' => (int) ($attachment->size() ?? filesize($temporary)),
            'container' => $container,
            'path' => $path,
            'alt' => $alt,
            'entry' => $entry,
            'field' => $field,
            'value' => $value,
            'stored' => $stored,
            'replaces' => $replaces,
        ];
    }

    /**
     * The folder the request names: "" for the top level, null when it
     * doesn't say (so the person gets asked).
     */
    protected function chosenFolder(Request $request): ?string
    {
        $folder = $request['folder'] ?? null;

        if ($folder === null) {
            return null;
        }

        $folder = trim((string) $folder);

        if (in_array(strtolower($folder), ['/', 'top', 'top level', 'root'], true)) {
            return '';
        }

        return $folder === '' ? null : trim($folder, '/');
    }

    /**
     * "Assets › logos › cascadia-logo.png"
     */
    protected function destination(ContainerContract $container, string $path): string
    {
        return implode(' › ', [$container->title(), ...explode('/', $path)]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'attachment_id' => $schema->string()->required()->description('The file\'s id from list_chat_files, or the attachment_id on its <attachment> tag. Never invent one.'),
            'entry' => $schema->string()->description('The entry to put it on (id, slug, URL or exact title).'),
            'field' => $schema->string()->description('That entry\'s Assets field handle (see describe_collection).'),
            'container' => $schema->string()->description('Without an entry: the asset container to upload to.'),
            'folder' => $schema->string()->description('The folder the person chose, e.g. "logos", or "/" for the top level. Ask them if they didn\'t say and the container has folders (list_asset_folders). With an entry field that has its own folder, leave it out.'),
            'filename' => $schema->string()->description('A new filename, only if the person asked for one.'),
            'alt' => $schema->string()->description('Alt text for an image: a short, plain description.'),
        ];
    }
}
