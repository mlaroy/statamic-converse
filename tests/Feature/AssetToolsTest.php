<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecord;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\Concerns\RunsChats;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\UpdateAsset;
use Cascadia\StatamicConverse\Tools\UpdateEntry;
use Cascadia\StatamicConverse\Tools\UploadAttachment;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Actions\ListAttachmentsAction;
use Laravel\Converse\Attachment;
use Laravel\Converse\Enums\AttachmentType;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Entry;

/**
 * Pro: editing an asset's own fields, and uploads from the chat that
 * check the library for the same file first.
 */
class AssetToolsTest extends TestCase
{
    use HasListings;
    use RunsChats;

    protected ?string $edition = 'pro';

    /** What HasListings puts in every fixture asset. */
    private const LIBRARY_CONTENT = 'not really an image';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpListings();
    }

    protected function tearDown(): void
    {
        $this->tearDownListings();

        parent::tearDown();
    }

    private function tool(string $tool, array $arguments, $user): array
    {
        return json_decode($this->as($user, fn () => (new $tool)->handle(new Request($arguments))), true);
    }

    private function reason(string $tool, array $arguments, $user): string
    {
        return $this->as($user, fn () => (new $tool)->shouldRequestApproval(new Request($arguments))->reason);
    }

    private function attach(string $name, string $contents, string $mime = 'image/jpeg'): void
    {
        Storage::fake('converse');
        Storage::disk('converse')->put('staged/'.$name, $contents);
        $attachment = new Attachment(AttachmentType::fromMimeType($mime), $mime, $name, strlen($contents), 'att-1', null, 'converse', 'staged/'.$name);

        $this->mock(ListAttachmentsAction::class, fn ($mock) => $mock->shouldReceive('handle')->andReturn(collect([$attachment])));
    }

    private function png(int $red): string
    {
        $image = imagecreatetruecolor(4, 4);
        imagefill($image, 0, 0, imagecolorallocate($image, $red, 0, 0));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function uploader(array $extra = [])
    {
        return $this->lister('uploader', ['upload assets assets', ...$extra]);
    }

    // update_asset_fields

    public function test_an_assets_own_fields_can_be_changed_with_edit_permission(): void
    {
        $editor = $this->lister('asset-editor', ['edit assets assets']);
        $arguments = ['asset' => 'assets::listings/one.jpg', 'fields' => [['handle' => 'alt', 'value' => 'The front porch']]];

        $reason = $this->reason(UpdateAsset::class, $arguments, $editor);
        $this->tool(UpdateAsset::class, $arguments, $editor);

        $this->assertStringStartsWith("Change 1 field on asset listings/one.jpg:\n• Alt Text: (empty) → The front porch", $reason);
        $this->assertStringContainsString('Every page that uses this file shows the new values.', $reason);
        $this->assertSame('The front porch', Asset::find('assets::listings/one.jpg')->get('alt'));
    }

    public function test_update_asset_fields_needs_permission_and_a_real_field(): void
    {
        $viewer = $this->lister();
        $blind = $this->staff('blind', ['access cp', 'use converse assistant']);
        $editor = $this->lister('asset-editor', ['edit assets assets']);

        $this->assertStringContainsString("doesn't have permission to edit Assets assets", $this->tool(UpdateAsset::class, ['asset' => 'listings/one.jpg', 'container' => 'assets', 'fields' => [['handle' => 'alt', 'value' => 'x']]], $viewer)['error']);
        $this->assertStringContainsString("There's no asset \"assets::listings/one.jpg\"", $this->tool(UpdateAsset::class, ['asset' => 'assets::listings/one.jpg', 'fields' => [['handle' => 'alt', 'value' => 'x']]], $blind)['error']);
        $this->assertStringContainsString('no field "colour"', $this->tool(UpdateAsset::class, ['asset' => 'assets::listings/one.jpg', 'fields' => [['handle' => 'colour', 'value' => 'x']]], $editor)['error']);
    }

    public function test_the_change_log_records_the_asset_with_a_link(): void
    {
        $this->setUpChats();
        $this->lister('asset-editor', ['edit assets assets']);
        $this->modelCalls('update_asset_fields', ['asset' => 'assets::listings/one.jpg', 'fields' => [['handle' => 'alt', 'value' => 'Porch']]]);

        $thread = $this->terminal('Go', 'asset-editor');
        $this->terminal('yes', 'asset-editor', $thread);

        $record = ChangeRecord::sole();
        $this->assertSame('assets::listings/one.jpg', $record->entries[0]['id']);
        $this->assertSame(['alt' => 'Porch'], $record->entries[0]['after']);

        $this->actingAs($this->staff('admin', super: true))->get(cp_route('converse.changes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('records.0.entries.0.editUrl', fn ($url) => str_contains((string) $url, 'assets')));
    }

    // Duplicates

    public function test_an_identical_file_with_the_same_name_is_reused_not_uploaded(): void
    {
        $this->attach('one.jpg', self::LIBRARY_CONTENT);
        $this->listing('harbour-view');
        $arguments = ['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'hero'];

        $reason = $this->reason(UploadAttachment::class, $arguments, $this->uploader());
        $result = $this->tool(UploadAttachment::class, $arguments, $this->uploader());

        $this->assertStringStartsWith('Uses listings/one.jpg, already in the library (same file)', $reason);
        $this->assertSame('assets::listings/one.jpg', $result['reused']['id']);
        $this->assertSame('listings/one.jpg', Entry::find('listings-harbour-view')->get('hero'));
        $this->assertSame(['elsewhere/logo.png', 'listings/four.jpg', 'listings/one.jpg', 'listings/three.jpg', 'listings/two.jpg'], collect(Storage::disk('assets')->allFiles())->reject(fn ($f) => str_contains($f, '.meta'))->sort()->values()->all());
    }

    public function test_reusing_doesnt_need_upload_permission(): void
    {
        $this->attach('one.jpg', self::LIBRARY_CONTENT);
        $this->listing('harbour-view');

        $result = $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'hero'], $this->lister());

        $this->assertSame('assets::listings/one.jpg', $result['reused']['id']);
    }

    public function test_with_nothing_to_attach_an_identical_file_is_just_reported(): void
    {
        $this->attach('one.jpg', self::LIBRARY_CONTENT);

        $result = $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets', 'folder' => 'listings'], $this->uploader());

        $this->assertStringContainsString("It's already in the library as listings/one.jpg (the same file), so there's nothing to upload.", $result['error']);
    }

    public function test_the_same_content_under_another_name_is_offered_first(): void
    {
        $this->attach('porch.jpg', self::LIBRARY_CONTENT);
        $this->listing('harbour-view');
        $arguments = ['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'hero'];

        $asked = $this->tool(UploadAttachment::class, $arguments, $this->uploader());
        $this->assertStringContainsString('already in the library as elsewhere/logo.png, listings/four.jpg, listings/one.jpg (the same content, under another name)', $asked['error']);
        $this->assertStringContainsString('on_conflict "use_existing"', $asked['error']);

        $this->assertStringStartsWith('Uses elsewhere/logo.png, already in the library (same file)', $this->reason(UploadAttachment::class, [...$arguments, 'on_conflict' => 'use_existing'], $this->uploader()));

        // Keep both uploads it as a new file (the replace test covers a real upload).
        $this->assertStringStartsWith('Upload porch.jpg (19 B) to Assets › listings › porch.jpg (new upload)', $this->reason(UploadAttachment::class, [...$arguments, 'folder' => 'listings', 'on_conflict' => 'keep_both'], $this->uploader()));
    }

    public function test_a_different_file_with_a_taken_name_offers_keep_both_replace_or_use_existing(): void
    {
        Storage::disk('assets')->put('listings/porch.png', $this->png(10));
        AssetContainer::find('assets')->makeAsset('listings/porch.png')->save();
        $new = $this->png(200);
        $this->attach('porch.png', $new, 'image/png');
        $this->listing('harbour-view');
        $arguments = ['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'photos'];

        $asked = $this->tool(UploadAttachment::class, $arguments, $this->uploader());
        $this->assertStringContainsString('already a different file at listings/porch.png', $asked['error']);
        $this->assertStringContainsString('keep both (on_conflict "keep_both"', $asked['error']);

        // Keep both: a numbered name.
        $this->assertStringContainsString('to Assets › listings › porch-2.png (new upload)', $this->reason(UploadAttachment::class, [...$arguments, 'on_conflict' => 'keep_both'], $this->uploader()));

        // Use the existing one: an existing file, not "the same file".
        $this->assertStringStartsWith('Uses listings/porch.png, already in the library (existing file)', $this->reason(UploadAttachment::class, [...$arguments, 'on_conflict' => 'use_existing'], $this->uploader()));

        // Replace: needs edit and upload, and the card warns.
        $this->assertStringContainsString("doesn't have permission to replace", $this->tool(UploadAttachment::class, [...$arguments, 'on_conflict' => 'replace'], $this->uploader())['error']);

        $replacer = $this->uploader(['edit assets assets']);
        $this->assertStringContainsString('Every page that uses it will show the new file.', $this->reason(UploadAttachment::class, [...$arguments, 'on_conflict' => 'replace'], $replacer));
        $result = $this->tool(UploadAttachment::class, [...$arguments, 'on_conflict' => 'replace'], $replacer);

        $this->assertSame('assets::listings/porch.png', $result['replaced']['id']);
        $this->assertSame($new, Storage::disk('assets')->get('listings/porch.png'));
        $this->assertSame(['listings/porch.png'], Entry::find('listings-harbour-view')->get('photos'));
    }

    public function test_attaching_an_existing_file_says_so_on_the_card(): void
    {
        $this->listing('harbour-view');

        $reason = $this->reason(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => [['handle' => 'hero', 'value' => 'listings/one.jpg']]], $this->lister());

        $this->assertStringContainsString('• Hero: (none) → one.jpg (existing file)', $reason);
    }

    // Images: chat apps rewrite them, so compare the picture too

    private function libraryImage(string $path, string $contents): void
    {
        Storage::disk('assets')->put($path, $contents);
        AssetContainer::find('assets')->makeAsset($path)->save();
    }

    /**
     * A picture with detail (so its perceptual hash means something), as
     * a JPEG at this quality.
     */
    private function photo(int $quality): string
    {
        $image = imagecreatetruecolor(120, 80);

        for ($x = 0; $x < 120; $x++) {
            for ($y = 0; $y < 80; $y++) {
                imagesetpixel($image, $x, $y, imagecolorallocate($image, (int) (127 + 127 * sin($x / 7)), (int) (127 + 127 * cos($y / 5)), ($x * $y) % 256));
            }
        }

        ob_start();
        imagejpeg($image, null, $quality);

        return (string) ob_get_clean();
    }

    public function test_the_same_picture_from_slack_is_reused_though_slack_changed_the_bytes(): void
    {
        // The real pair: the library's photos/garden.png, and the copy Slack delivered (metadata stripped).
        $original = file_get_contents(__DIR__.'/../Fixtures/garden-original.png');
        $fromSlack = file_get_contents(__DIR__.'/../Fixtures/garden-from-slack.png');
        $this->assertNotSame(sha1($original), sha1($fromSlack));
        $this->libraryImage('listings/garden.png', $original);
        $this->attach('garden.png', $fromSlack, 'image/png');

        $reason = $this->reason(UploadAttachment::class, ['attachment_id' => 'att-1', 'folder' => 'listings', 'alt' => 'A garden'], $this->uploader(['edit assets assets']));

        $this->assertStringStartsWith('Uses listings/garden.png, already in the library (same image)', $reason);
    }

    public function test_the_same_picture_under_another_name_is_offered_not_reuploaded(): void
    {
        $this->libraryImage('listings/garden.png', file_get_contents(__DIR__.'/../Fixtures/garden-original.png'));
        $this->attach('IMG_0042.png', file_get_contents(__DIR__.'/../Fixtures/garden-from-slack.png'), 'image/png');

        $asked = $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'folder' => 'listings'], $this->uploader());

        $this->assertStringContainsString('This picture is already in the library as listings/garden.png (the same image under another name', $asked['error']);
    }

    public function test_a_picture_that_only_looks_the_same_is_never_reused_without_asking(): void
    {
        $this->libraryImage('listings/porch.jpg', $this->photo(95));
        $this->attach('porch-copy.jpg', $this->photo(60), 'image/jpeg');
        $arguments = ['attachment_id' => 'att-1', 'folder' => 'listings'];

        $asked = $this->tool(UploadAttachment::class, $arguments, $this->uploader());
        $reused = $this->reason(UploadAttachment::class, [...$arguments, 'on_conflict' => 'use_existing', 'alt' => 'Porch'], $this->uploader(['edit assets assets']));

        $this->assertStringContainsString('This looks like the same picture as listings/porch.jpg', $asked['error']);
        $this->assertStringStartsWith('Uses listings/porch.jpg, already in the library (existing file)', $reused);
    }

    public function test_different_pictures_of_the_same_size_are_different(): void
    {
        $this->libraryImage('listings/a.png', $this->png(10));
        $this->attach('b.png', $this->png(200), 'image/png');

        $this->assertStringStartsWith('Upload b.png', $this->reason(UploadAttachment::class, ['attachment_id' => 'att-1', 'folder' => 'listings'], $this->uploader()));
    }
}
