<?php

namespace Cascadia\StatamicConverse\Support;

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Converse\Attachment;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Thread;
use Throwable;

/**
 * Pro: the files people attached in this conversation, with an id each.
 *
 * Chat apps (Slack, Telegram...) keep them in Converse's own messages, with
 * the attachment_id the model sees on <attachment> tags. The control panel
 * chat hands files straight to the model and the AI SDK keeps them on the
 * conversation's messages instead, with no id; those get a stable
 * "file-..." id here. Only this thread's own conversation is read.
 */
class ChatFiles
{
    public const MAX_MESSAGES = 50;

    /**
     * @return Collection<int, Attachment>
     */
    public static function in(?Thread $thread): Collection
    {
        if (! $thread) {
            return collect();
        }

        $fromChat = rescue(fn () => $thread->attachments(self::MAX_MESSAGES), collect(), report: false);

        return collect($fromChat)
            ->concat(static::fromAgentConversation($thread))
            ->filter(fn ($file) => $file instanceof Attachment && $file->isStored() && $file->reference() !== null)
            ->unique(fn (Attachment $file) => $file->reference())
            ->values();
    }

    /**
     * Who posted a file, by name (or chat id), from the chat's own messages.
     * Null when it isn't known (the control panel chat has one person).
     */
    public static function poster(?Thread $thread, Attachment $file): ?string
    {
        if (! $thread) {
            return null;
        }

        return rescue(function () use ($thread, $file) {
            foreach (Container::getInstance()->make(ConversationStore::class)->messages($thread, self::MAX_MESSAGES) as $message) {
                if (collect($message->attachments())->contains(fn (Attachment $posted) => $posted->reference() === $file->reference())) {
                    $user = $message->user();

                    return (string) ($user->name() ?: $user->id());
                }
            }

            return null;
        }, null, report: false);
    }

    public static function find(?Thread $thread, string $id): ?Attachment
    {
        $id = trim($id);

        // An image inside a PDF from this chat: "<pdf id>.image-<n>" (inspect_pdf lists them).
        if (preg_match('/^(.+)\.image-(\d+)$/', $id, $match)) {
            return static::pdfImage($thread, $match[1], (int) $match[2]);
        }

        return static::in($thread)->first(fn (Attachment $file): bool => $file->reference() === $id);
    }

    /**
     * Files people sent that couldn't be downloaded from the chat app (each
     * with Converse's reason in unavailable()).
     *
     * @return Collection<int, Attachment>
     */
    public static function unavailable(?Thread $thread): Collection
    {
        if (! $thread) {
            return collect();
        }

        return rescue(fn () => collect(Container::getInstance()->make(ConversationStore::class)->messages($thread, self::MAX_MESSAGES))
            ->flatMap(fn ($message) => method_exists($message, 'unavailableAttachments') ? $message->unavailableAttachments() : [])
            ->filter(fn ($file) => $file instanceof Attachment)
            ->values(), collect(), report: false);
    }

    /**
     * What to say when a file id isn't found: plainly that a file couldn't
     * be downloaded, when that's what happened, so it isn't mistaken for a
     * broken or protected file.
     */
    public static function notFound(?Thread $thread, string $id): string
    {
        $failed = static::unavailable($thread);
        $match = $failed->first(fn (Attachment $file) => $file->reference() === trim($id) || $file->label() === trim($id)) ?? ($failed->count() === 1 ? $failed->first() : null);

        if ($match) {
            return static::couldntDownload($thread, $match);
        }

        return "There's no file [{$id}] attached in this chat. list_chat_files shows the ones there are.";
    }

    public static function couldntDownload(?Thread $thread, Attachment $file): string
    {
        $driver = $thread ? (string) (config("converse.connections.{$thread->connection()}.driver") ?? $thread->connection()) : '';
        $app = in_array($driver, ['', 'web', 'terminal'], true) ? 'the chat' : Str::headline($driver);

        return "I couldn't download {$file->label()} from {$app}, so I haven't read it (it isn't that the file is damaged). Ask the person to send it again.";
    }

    public static function isPdf(Attachment $file): bool
    {
        return $file->mediaType() === 'application/pdf' || str_ends_with(strtolower((string) $file->name()), '.pdf');
    }

    /**
     * A JPEG image taken out of a PDF in this chat, as an attachment of its
     * own, so upload_attachment can save it with the usual checks.
     */
    protected static function pdfImage(?Thread $thread, string $pdfId, int $number): ?Attachment
    {
        $pdf = static::in($thread)->first(fn (Attachment $file): bool => $file->reference() === $pdfId);

        if (! $pdf || ! static::isPdf($pdf)) {
            return null;
        }

        $image = rescue(fn () => collect(PdfFile::parse($pdf->contents())->images)->firstWhere('number', $number), null, report: false);

        if (! $image || ! $image['extractable']) {
            return null;
        }

        $base = pathinfo((string) ($pdf->name() ?: 'document.pdf'), PATHINFO_FILENAME);

        return new Attachment(
            type: AttachmentType::Image,
            mimeType: 'image/jpeg',
            name: "{$base}-image-{$number}.jpg",
            size: strlen($image['contents']),
            id: "{$pdfId}.image-{$number}",
            contents: $image['contents'],
        );
    }

    /**
     * @return Collection<int, Attachment>
     */
    protected static function fromAgentConversation(Thread $thread): Collection
    {
        try {
            $conversation = Container::getInstance()->make(ConversationStore::class)->agentConversation($thread);

            if (! $conversation) {
                return collect();
            }

            return ConversationMessage::query()
                ->where('conversation_id', $conversation)
                ->where('role', 'user')
                ->latest()
                ->limit(self::MAX_MESSAGES)
                ->get()
                ->flatMap(fn (ConversationMessage $message) => (array) $message->attachments)
                ->filter(fn ($file) => is_array($file) && is_string($file['path'] ?? null) && is_string($file['disk'] ?? null))
                ->map(function (array $file): Attachment {
                    $mime = rescue(fn () => Storage::disk($file['disk'])->mimeType($file['path']), null, report: false) ?: Attachment::DEFAULT_MIME_TYPE;

                    return new Attachment(
                        type: AttachmentType::fromMimeType($mime),
                        mimeType: $mime,
                        name: (string) ($file['name'] ?? basename($file['path'])),
                        size: rescue(fn () => Storage::disk($file['disk'])->size($file['path']), null, report: false),
                        id: 'file-'.substr(sha1($file['disk'].':'.$file['path']), 0, 12),
                        disk: $file['disk'],
                        path: $file['path'],
                    );
                });
        } catch (Throwable) {
            return collect();
        }
    }
}
