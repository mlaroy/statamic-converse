<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Support\ChatFiles;
use Cascadia\StatamicConverse\Tools\Concerns\ActsAsStatamicUser;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Attachment;
use Laravel\Converse\ThreadContext;
use Statamic\Support\Str;
use Stringable;

/**
 * Pro: the files attached in this chat, with the ids upload_attachment
 * takes. Works in the control panel chat and in chat apps.
 */
class ListChatFiles implements Tool
{
    use ActsAsStatamicUser;
    use ProOnly;

    public function name(): string
    {
        return 'list_chat_files';
    }

    public function description(): Stringable|string
    {
        return 'List the files (images, PDFs...) attached in this chat, newest first, with the id to pass to upload_attachment.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($pro = $this->proRefusal()) {
            return json_encode(['error' => $pro]);
        }

        try {
            $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage());
        }

        $thread = Container::getInstance()->make(ThreadContext::class)->thread();
        $files = ChatFiles::in($thread);
        $failed = ChatFiles::unavailable($thread);

        return json_encode(array_filter([
            'files' => $files->map(fn (Attachment $file): array => array_filter([
                'id' => $file->reference(),
                'name' => $file->label(),
                'type' => $file->type()->value,
                'media_type' => $file->mediaType(),
                'size' => $file->size() !== null ? Str::fileSizeForHumans($file->size(), 0) : null,
            ]))->all(),
            // Sent, but never downloaded: say so plainly, don't guess why.
            'not_downloaded' => $failed->map(fn (Attachment $file): array => [
                'name' => $file->label(),
                'note' => ChatFiles::couldntDownload($thread, $file),
            ])->values()->all() ?: null,
        ], fn ($value) => $value !== null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
