<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\AssetFingerprint;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Support\ChatFiles;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Attachment;
use Laravel\Converse\ThreadContext;
use Statamic\Assets\AssetUploader;
use Statamic\Assets\UploadedReplacementFile;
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
    use ProOnly;

    public function name(): string
    {
        return 'upload_attachment';
    }

    public function description(): Stringable|string
    {
        return 'Save a file the person attached in this chat as an asset, by the id from list_chat_files (or the attachment_id on its <attachment> tag). Give an entry and its Assets field to put it there too, all in one approval. It compares the file\'s content with the library: an identical file with the same name is reused instead of uploaded again, and anything else already there comes back as a question to ask the person. If the person didn\'t say which folder, call it first without one anyway: it reuses an identical file, or replies that a folder is needed. Only then ask the person which folder (list_asset_folders), so they\'re never asked about a file that\'s already there. Alt text is optional; write a short, plain description for images.';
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

        $size = Str::fileSizeForHumans($plan['size'], 0);

        $lines = [match ($plan['action']) {
            'reuse' => "Uses {$plan['path']}, already in the library (".match ($plan['same_content']) {
                'image' => 'same image',
                true => 'same file',
                default => 'existing file',
            }.')',
            'replace' => "Replace the file at {$this->destination($plan['container'], $plan['path'])} with {$plan['filename']} ({$size}). Every page that uses it will show the new file.",
            default => "Upload {$plan['filename']} ({$size}) to {$this->destination($plan['container'], $plan['path'])} (new upload)",
        }];

        // In a shared channel, anyone there may have posted the file.
        $thread = Container::getInstance()->make(ThreadContext::class)->thread();

        if ($plan['attachment'] && $thread && ! $thread->isDirectMessage()) {
            $lines[] = 'Posted in this channel by '.(ChatFiles::poster($thread, $plan['attachment']) ?? 'someone the assistant can\'t name').'.';
        }

        if ($plan['entry']) {
            $lines[] = 'Add it to '.$plan['field']->display().' on '.$this->label($plan['entry']).($plan['replaces'] ? ', replacing '.implode(', ', array_map('basename', $plan['replaces'])) : '');
        }

        if ($plan['alt'] !== null) {
            $lines[] = "Alt text: {$plan['alt']}";
        }

        $this->cleanUp($plan);

        return implode("\n", $lines);
    }

    public function plannedChanges(Request $request): array
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $plan = $user ? $this->plan($user, $request) : 'nobody';

        if (is_string($plan)) {
            return [];
        }

        $changes = [];

        if ($plan['action'] !== 'reuse' || $plan['alt'] !== null) {
            $changes[] = [
                'subject' => ['id' => "{$plan['container']->handle()}::{$plan['path']}", 'title' => $plan['path'], 'collection' => $plan['container']->handle()],
                'before' => $plan['action'] === 'upload' ? [] : array_filter(['size' => $plan['existing']?->size(), 'alt' => $plan['existing']?->get('alt')], fn ($v) => $v !== null),
                'after' => array_filter(['path' => $plan['path'], 'size' => $plan['action'] === 'reuse' ? null : $plan['size'], 'alt' => $plan['alt']], fn ($v) => $v !== null),
            ];
        }

        if ($plan['entry']) {
            $changes[] = ['entry' => $plan['entry'], 'after' => [$plan['field']->handle() => $plan['value']]];
        }

        $this->cleanUp($plan);

        return $changes;
    }

    public function handle(Request $request): Stringable|string
    {
        if ($pro = $this->proRefusal()) {
            return json_encode(['error' => $pro]);
        }

        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage().' Nothing was uploaded.');
        }

        $plan = $this->plan($user, $request);

        // The temporary copy goes on every path, even when saving fails.
        try {
            return $this->run($user, $request, $plan);
        } finally {
            $this->forgetPlan($plan);
        }
    }

    /**
     * @param  array<string, mixed>|string  $plan
     */
    protected function run(StatamicUser $user, Request $request, array|string $plan): Stringable|string
    {
        if ($problem = $this->approvedPlanProblem($request, $plan)) {
            return $this->error($problem);
        }

        if (is_string($plan)) {
            return $this->error($plan.' Nothing was uploaded.');
        }

        /** @var ContainerContract $container */
        $container = $plan['container'];
        $before = $plan['existing'] ? array_filter(['size' => $plan['existing']->size(), 'alt' => $plan['existing']->get('alt')], fn ($v) => $v !== null) : [];

        $asset = match ($plan['action']) {
            'reuse' => $plan['existing'],
            'replace' => $plan['existing']->reupload(new UploadedReplacementFile($plan['file'])),
            default => $container->makeAsset($plan['path'])->upload($plan['file']),
        };

        if (! $asset instanceof AssetContract) {
            return $this->error('Statamic didn\'t accept the upload. Nothing was uploaded.');
        }

        if ($plan['alt'] !== null && $asset->get('alt') !== $plan['alt']) {
            $asset->set('alt', $plan['alt'])->save();
        }

        if ($plan['action'] !== 'reuse' || $plan['alt'] !== null) {
            Container::getInstance()->make(ChangeRecorder::class)->note(
                ['id' => $asset->id(), 'title' => $asset->path(), 'collection' => $container->handle()],
                $plan['action'] === 'upload' ? [] : $before,
                array_filter(['path' => $asset->path(), 'size' => $plan['action'] === 'reuse' ? null : $asset->size(), 'alt' => $plan['alt']], fn ($v) => $v !== null),
            );
        }

        $savedAs = null;

        if ($plan['entry']) {
            $plan['entry']->set($plan['field']->handle(), $plan['stored']);
            $savedAs = $this->saveAs($plan['entry'], $user);
        }

        return json_encode(array_filter([
            match ($plan['action']) {
                'reuse' => 'reused',
                'replace' => 'replaced',
                default => 'uploaded',
            } => ['id' => $asset->id(), 'path' => $asset->path(), 'url' => $asset->absoluteUrl()],
            'note' => $plan['action'] === 'reuse' && $plan['same_content'] ? ($plan['same_content'] === 'image' ? 'This picture was already in the library (the same image; the chat app had changed the file\'s details, not the picture), so it wasn\'t uploaded again.' : 'This file was already in the library, so it wasn\'t uploaded again.') : null,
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
            return ChatFiles::notFound($thread, $id);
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

            $entry = $this->editable($entry);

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

        if (! Gate::forUser($user)->allows('view', $container)) {
            return "{$this->userName($user)} can't see {$container->title()} assets.";
        }

        try {
            $contents = $attachment->contents();
        } catch (Throwable) {
            return 'That file is no longer available. Ask the person to attach it again.';
        }

        $conflict = strtolower(trim((string) ($request['on_conflict'] ?? '')));

        // The filename, made safe the way the control panel does it.
        $original = (string) ($attachment->name() ?: basename((string) $attachment->path()));
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $wantedName = trim((string) ($request['filename'] ?? ''));
        $filename = AssetUploader::getSafeFilename($wantedName !== ''
            ? pathinfo($wantedName, PATHINFO_FILENAME).($extension !== '' ? ".{$extension}" : '')
            : $original);

        // The same file may already be in the library: compare content, never just names.
        $same = AssetFingerprint::matches([$container], AssetFingerprint::of($contents), strlen($contents))
            ->filter(fn (AssetContract $asset): bool => Gate::forUser($user)->allows('view', $asset));
        $sameName = $same->first(fn (AssetContract $asset): bool => $asset->basename() === $filename);

        if ($sameName || ($same->isNotEmpty() && $conflict === 'use_existing')) {
            return $this->reusing($user, $request, $sameName ?? $same->first(), true, $entry, $field, $container);
        }

        if ($same->isNotEmpty() && $conflict !== 'keep_both') {
            return 'This file is already in the library as '.$same->map(fn (AssetContract $asset) => $asset->path())->take(3)->implode(', ').' (the same content, under another name). Tell the person, and ask whether to use that file (on_conflict "use_existing") or upload another copy (on_conflict "keep_both").';
        }

        // Chat apps rewrite images (Slack strips metadata), so the bytes can
        // differ for the very same picture: compare what the image shows.
        if ($same->isEmpty()) {
            $pictures = AssetFingerprint::sameImage([$container], $contents);
            $visible = fn (AssetContract $asset): bool => Gate::forUser($user)->allows('view', $asset);
            [$samePicture, $lookalike] = [$pictures['same']->filter($visible)->values(), $pictures['similar']->filter($visible)->values()];
            $samePictureName = $samePicture->first(fn (AssetContract $asset): bool => $asset->basename() === $filename);
            $paths = fn ($assets) => $assets->map(fn (AssetContract $asset) => $asset->path())->take(3)->implode(', ');

            if ($samePictureName || ($samePicture->isNotEmpty() && $conflict === 'use_existing')) {
                return $this->reusing($user, $request, $samePictureName ?? $samePicture->first(), 'image', $entry, $field, $container);
            }

            if ($samePicture->isNotEmpty() && $conflict !== 'keep_both') {
                return 'This picture is already in the library as '.$paths($samePicture).' (the same image under another name; the chat app changed the file\'s details, not the picture). Tell the person, and ask whether to use that file (on_conflict "use_existing") or upload another copy (on_conflict "keep_both").';
            }

            if ($lookalike->isNotEmpty() && $conflict === 'use_existing') {
                return $this->reusing($user, $request, $lookalike->first(), false, $entry, $field, $container);
            }

            if ($lookalike->isNotEmpty() && ! in_array($conflict, ['keep_both', 'replace'], true)) {
                return 'This looks like the same picture as '.$paths($lookalike).' (perhaps resized or saved again, so it isn\'t identical). Don\'t assume: ask the person whether to use that file (on_conflict "use_existing"), keep both (on_conflict "keep_both")'.($lookalike->contains(fn (AssetContract $asset) => $asset->basename() === $filename) ? ', or replace it (on_conflict "replace")' : '').'.';
            }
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

        $path = ltrim(($folder !== '' ? $folder.'/' : '').$filename, '/');
        $action = 'upload';
        $existing = $container->asset($path);

        // A different file already has this name here.
        if ($existing) {
            switch ($conflict) {
                case 'keep_both':
                    $base = pathinfo($filename, PATHINFO_FILENAME);

                    for ($i = 2; $container->asset($path); $i++) {
                        $filename = "{$base}-{$i}".($extension !== '' ? ".{$extension}" : '');
                        $path = ltrim(($folder !== '' ? $folder.'/' : '').$filename, '/');
                    }

                    $existing = null;
                    break;
                case 'replace':
                    if (! Gate::forUser($user)->allows('reupload', $existing)) {
                        return "{$this->userName($user)} doesn't have permission to replace {$container->title()} files (it needs edit and upload).";
                    }

                    if (strtolower($existing->extension()) !== $extension) {
                        return "{$path} is a .{$existing->extension()} file, so it can only be replaced by another .{$existing->extension()} file.";
                    }

                    $action = 'replace';
                    break;
                case 'use_existing':
                    return $this->reusing($user, $request, $existing, false, $entry, $field, $container);
                default:
                    return "There's already a different file at {$path} in {$container->title()}. Ask the person whether to keep both (on_conflict \"keep_both\", the new one gets a numbered name), replace the existing file (on_conflict \"replace\"; every page using it will show the new file), or use the existing file (on_conflict \"use_existing\").";
            }
        }

        // The container's own upload rules.
        $temporary = tempnam(sys_get_temp_dir(), 'converse-upload-');
        file_put_contents($temporary, $contents);

        $file = new UploadedFile($temporary, $filename, $attachment->mimeType(), null, true);
        $rules = collect($container->validationRules())->map(fn ($rule) => \Facades\Statamic\Fields\Validator::parse($rule))->all();
        $validator = Validator::make(['file' => $file], ['file' => ['file', new AllowedFile, ...$rules]], [], ['file' => $filename]);

        if ($validator->fails()) {
            @unlink($temporary);

            return "{$container->title()} won't take {$filename}: ".implode(' ', $validator->errors()->all());
        }

        $alt = filled($request['alt'] ?? null) ? trim((string) $request['alt']) : null;
        $placement = $alt !== null && ! $container->blueprint()?->hasField('alt')
            ? "{$container->title()} assets have no alt text field."
            : $this->placement($entry, $field, $path);

        if (is_string($placement)) {
            @unlink($temporary);

            return $placement;
        }

        return [
            ...$placement,
            'action' => $action,
            'existing' => $existing,
            'same_content' => false,
            'attachment' => $attachment,
            'file' => $file,
            'filename' => $filename,
            'size' => (int) ($attachment->size() ?? filesize($temporary)),
            'container' => $container,
            'path' => $path,
            'alt' => $alt,
            'entry' => $entry,
            'field' => $field,
        ];
    }

    /**
     * Using a file already in the library instead of uploading.
     *
     * @return array<string, mixed>|string
     */
    protected function reusing(StatamicUser $user, Request $request, AssetContract $asset, bool|string $sameContent, ?EntryContract $entry, ?Field $field, ContainerContract $container): array|string
    {
        $alt = filled($request['alt'] ?? null) ? trim((string) $request['alt']) : null;

        if (! $entry && $alt === null) {
            return "It's already in the library as {$asset->path()}".match ($sameContent) {
                'image' => ' (the same image)',
                true => ' (the same file)',
                default => '',
            }.', so there\'s nothing to upload. Tell the person, and use that path if they want it on an entry.';
        }

        if ($alt !== null && $asset->get('alt') !== $alt) {
            if (! $container->blueprint()?->hasField('alt')) {
                return "{$container->title()} assets have no alt text field.";
            }

            if (! Gate::forUser($user)->allows('edit', $asset)) {
                return "{$this->userName($user)} doesn't have permission to edit {$container->title()} assets, so the alt text can't be set.";
            }
        } else {
            $alt = null;
        }

        $placement = $this->placement($entry, $field, $asset->path());

        if (is_string($placement)) {
            return $placement;
        }

        return [
            ...$placement,
            'action' => 'reuse',
            'existing' => $asset,
            'same_content' => $sameContent,
            'attachment' => null,
            'file' => null,
            'filename' => $asset->basename(),
            'size' => (int) $asset->size(),
            'container' => $container,
            'path' => $asset->path(),
            'alt' => $alt,
            'entry' => $entry,
            'field' => $field,
        ];
    }

    /**
     * Where the file goes on the entry's field, if there's an entry.
     *
     * @return array{value: mixed, stored: mixed, replaces: list<string>}|string
     */
    protected function placement(?EntryContract $entry, ?Field $field, string $path): array|string
    {
        if (! $entry) {
            return ['value' => null, 'stored' => null, 'replaces' => []];
        }

        $old = array_values(array_filter((array) $entry->get($field->handle())));
        $max = (int) $field->get('max_files');

        if (in_array($path, $old, true)) {
            return "{$this->label($entry)} already has {$path} in \"{$field->display()}\".";
        }

        if ($max === 1) {
            return ['value' => [$path], 'stored' => $path, 'replaces' => $old];
        }

        $new = [...$old, $path];

        if ($max > 0 && count($new) > $max) {
            return "\"{$field->display()}\" already holds {$max} ".Str::plural('file', $max).', so remove one first.';
        }

        return ['value' => $new, 'stored' => $new, 'replaces' => []];
    }

    /**
     * The field's whole new value follows from what's on it now, which a
     * sibling upload to the same field changes; the card says "add it to".
     */
    protected function fingerprintPlan(mixed $plan): mixed
    {
        return is_array($plan) ? array_diff_key($plan, ['value' => true, 'stored' => true]) : $plan;
    }

    protected function forgetPlan(mixed $plan): void
    {
        if (is_array($plan)) {
            $this->cleanUp($plan);
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    protected function cleanUp(array $plan): void
    {
        if (($plan['file'] ?? null) instanceof UploadedFile && is_file($plan['file']->getPathname())) {
            @unlink($plan['file']->getPathname());
        }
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
            'on_conflict' => $schema->string()->enum(['keep_both', 'replace', 'use_existing'])->description('Only after asking the person, when this tool said the file or its name is already in the library.'),
        ];
    }
}
