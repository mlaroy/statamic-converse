<?php

namespace Cascadia\StatamicConverse\Tests\Concerns;

use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Actions\ListAttachmentsAction;
use Laravel\Converse\Attachment;
use Laravel\Converse\Enums\AttachmentType;

/**
 * Calling tools directly, as a person in the CP chat, and files attached
 * in that chat. Use with HasListings (the default person is lister()).
 */
trait CallsTools
{
    /**
     * Run a tool as this person; what it told the model.
     *
     * @param  class-string  $tool
     * @return array<string, mixed>
     */
    protected function tool(string $tool, array $arguments, $user = null): array
    {
        return json_decode($this->as($user ?? $this->lister(), fn () => (new $tool)->handle(new Request($arguments))), true);
    }

    /**
     * The approval card's text for this call.
     *
     * @param  class-string  $tool
     */
    protected function reason(string $tool, array $arguments, $user = null): string
    {
        return $this->as($user ?? $this->lister(), fn () => (new $tool)->shouldRequestApproval(new Request($arguments))->reason);
    }

    /**
     * One field value, as the content tools take them.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function field(string $handle, mixed $value, array $extra = []): array
    {
        return [['handle' => $handle, 'value' => $value, ...$extra]];
    }

    /**
     * The one file attached in this chat.
     */
    protected function attachFile(string $name, string $contents, ?string $mime = null, string $id = 'att-1'): Attachment
    {
        $mime ??= match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'csv' => 'text/csv',
            'pdf' => 'application/pdf',
            default => 'image/jpeg',
        };

        Storage::fake('converse');
        Storage::disk('converse')->put('staged/'.$name, $contents);
        $attachment = new Attachment(AttachmentType::fromMimeType($mime), $mime, $name, strlen($contents), $id, null, 'converse', 'staged/'.$name);

        $this->mock(ListAttachmentsAction::class, fn ($mock) => $mock->shouldReceive('handle')->andReturn(collect([$attachment])));

        return $attachment;
    }
}
