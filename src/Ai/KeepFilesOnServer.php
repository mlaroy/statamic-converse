<?php

namespace Cascadia\StatamicConverse\Ai;

use Cascadia\StatamicConverse\Tools\ContentTools;
use Closure;
use Laravel\Ai\Files\File;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Throwable;

/**
 * Agent middleware: CSV files (and, on Pro, PDFs) attached in the chat stay
 * on the server.
 *
 * Converse hands attachments to the model. For a CSV that means the whole
 * file goes to the AI provider as text on every turn, and a file saved by
 * Excel as Windows-1252 makes some providers reject the message outright.
 * This swaps each CSV for a one-line note so the model uses inspect_csv
 * (which reads it on the server) instead. The conversation still keeps the
 * file, so the import tools can find it.
 *
 * On Pro, PDFs get the same treatment and are read with inspect_pdf: every
 * provider gets the same text whether or not it reads PDFs itself, a long
 * brochure isn't sent again on every turn, and the text comes back as
 * clearly marked document content rather than as part of the person's
 * message.
 *
 *     public function middleware(): array
 *     {
 *         return [new KeepFilesOnServer];
 *     }
 */
class KeepFilesOnServer
{
    protected const MIME_TYPES = ['text/csv', 'application/csv', 'text/tab-separated-values', 'application/vnd.ms-excel'];

    public function handle(PendingStep $step, Closure $next): mixed
    {
        // A run resumed by a chat app button has to match the one that showed the card.
        $step = (new ResumeChatAppApprovals)->adjust($step);

        return $next($step->withMessages(array_map(fn ($message) => $this->withoutCsv($message), $step->messages)));
    }

    protected function withoutCsv(mixed $message): mixed
    {
        if (! $message instanceof UserMessage || $message->attachments->isEmpty()) {
            return $message;
        }

        $kept = $message->attachments->filter(fn ($file) => $this->isCsv($file) || $this->isKeptPdf($file));

        if ($kept->isEmpty()) {
            return $message;
        }

        $how = ContentTools::enabled()
            ? 'Use list_chat_files for its id, then inspect_csv to read it.'
            : 'This assistant can\'t read CSV files.';

        $notes = $kept->map(fn (File $file) => $this->isCsv($file)
            ? '[Attached CSV "'.($file->name() ?? 'file.csv').'" is kept on the server. '.$how.']'
            : '[Attached PDF "'.($file->name() ?? 'file.pdf').'" is kept on the server. Use list_chat_files for its id, then inspect_pdf to read it.]')->implode("\n");

        return new UserMessage(trim($message->content."\n\n".$notes), $message->attachments->reject(fn ($file) => $this->isCsv($file) || $this->isKeptPdf($file))->values());
    }

    protected function isKeptPdf(mixed $file): bool
    {
        if (! $file instanceof File || ! ContentTools::enabled()) {
            return false;
        }

        $mime = strtolower((string) rescue(fn () => $file->mimeType(), null, report: false));

        return str_ends_with(strtolower((string) $file->name()), '.pdf') || strtok($mime, ';') === 'application/pdf';
    }

    protected function isCsv(mixed $file): bool
    {
        if (! $file instanceof File) {
            return false;
        }

        $name = strtolower((string) $file->name());
        $mime = strtolower((string) rescue(fn () => $file->mimeType(), null, report: false));

        try {
            return str_ends_with($name, '.csv') || str_ends_with($name, '.tsv') || in_array(strtok($mime, ';'), self::MIME_TYPES, true);
        } catch (Throwable) {
            return false;
        }
    }
}
