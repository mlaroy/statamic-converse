<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecord;
use Cascadia\StatamicConverse\Support\BardContent;
use Cascadia\StatamicConverse\Support\ChatFiles;
use Cascadia\StatamicConverse\Tests\Concerns\CallsTools;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\Concerns\RunsChats;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\CreateEntry;
use Cascadia\StatamicConverse\Tools\ListAssetFolders;
use Cascadia\StatamicConverse\Tools\ListChatFiles;
use Cascadia\StatamicConverse\Tools\SearchAssets;
use Cascadia\StatamicConverse\Tools\UpdateEntry;
use Cascadia\StatamicConverse\Tools\UploadAttachment;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use Inertia\Inertia;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User;
use Statamic\Facades\Asset;
use Statamic\Facades\Entry;

/**
 * Pro: Bard written as Markdown, Assets fields, and files uploaded from
 * the chat.
 */
class BardAndAssetsTest extends TestCase
{
    use CallsTools;
    use HasListings;
    use RunsChats;

    protected ?string $edition = 'pro';

    /** A 1x1 transparent PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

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

    private function nodes(array $entryData): array
    {
        return array_values($entryData);
    }

    // Bard

    public function test_markdown_becomes_bard_content(): void
    {
        $this->listing('harbour-view');

        $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('body', "## The house\n\nA **bright** home with [photos](https://example.com).\n\n- Two beds\n- One bath")]);

        $body = Entry::find('listings-harbour-view')->get('body');
        $this->assertSame('heading', $body[0]['type']);
        $this->assertSame(2, $body[0]['attrs']['level']);
        $this->assertSame('paragraph', $body[1]['type']);
        $this->assertSame('bold', $body[1]['content'][1]['marks'][0]['type']);
        $this->assertSame('link', collect($body[1]['content'])->firstWhere('text', 'photos')['marks'][0]['type']);
        $this->assertSame('bulletList', $body[2]['type']);
        $this->assertSame("## The house\n\nA bright home with photos.\n\n- Two beds\n- One bath", BardContent::toText($body));
    }

    public function test_formatting_the_toolbar_doesnt_offer_is_refused_by_name(): void
    {
        $this->listing('harbour-view');

        $result = $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('body', "# Big\n\n> quoted\n\n| a | b |\n|---|---|\n| 1 | 2 |")]);

        $this->assertStringContainsString('"Body" doesn\'t offer level 1 headings, quotes', $result['error']);
        $this->assertNull(Entry::find('listings-harbour-view')->get('body'));
    }

    public function test_raw_html_and_scripts_are_stripped(): void
    {
        $this->listing('harbour-view');

        $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('body', 'Hello <script>alert(1)</script><b>there</b> [x](javascript:alert(1))')]);

        $json = json_encode(Entry::find('listings-harbour-view')->get('body'));
        $this->assertStringNotContainsString('script', $json);
        $this->assertStringNotContainsString('javascript', $json);
        // The words themselves survive.
        $this->assertStringContainsString('Hello', $json);
        $this->assertStringContainsString('there', $json);
    }

    public function test_the_approval_card_previews_old_and_new_text(): void
    {
        $this->listing('harbour-view', ['body' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Old words.']]]]]);

        $reason = $this->reason(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('body', "New words.\n\nAnd more.")]);

        $this->assertStringContainsString('Body: 1 block: "Old words." → 2 blocks: "New words. And more."', $reason);
    }

    public function test_replacing_a_field_with_sets_is_refused_and_appending_keeps_them(): void
    {
        $story = [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro.']]],
            ['type' => 'set', 'attrs' => ['id' => 'abc', 'values' => ['type' => 'quote', 'text' => 'Lovely']]],
        ];
        $this->listing('harbour-view', ['story' => $story]);

        $refused = $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('story', 'All new.')]);
        $this->assertStringContainsString('has 1 set (blocks like images or embeds)', $refused['error']);
        $this->assertStringContainsString('mode prepend or append', $refused['error']);

        $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('story', 'The end.', ['mode' => 'append'])]);

        $saved = Entry::find('listings-harbour-view')->get('story');
        $this->assertSame(['paragraph', 'set', 'paragraph'], array_column($saved, 'type'));
        $this->assertSame('quote', $saved[1]['attrs']['values']['type']);
        $this->assertSame('Lovely', $saved[1]['attrs']['values']['text']);
        $this->assertSame("Intro.\n\n[set: quote]\n\nThe end.", BardContent::toText($saved));
    }

    public function test_save_html_fields_store_html(): void
    {
        file_put_contents($this->blueprints.'/collections/listings/listing.yaml', str_replace(
            'buttons: [h2, bold, italic, anchor, unorderedlist] }',
            'buttons: [h2, bold, italic, anchor, unorderedlist], save_html: true }',
            file_get_contents($this->blueprints.'/collections/listings/listing.yaml'),
        ));
        $this->listing('harbour-view', ['body' => '<p>Old.</p>']);

        $reason = $this->reason(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('body', 'New **bold**.', ['mode' => 'append'])]);
        $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('body', 'New **bold**.', ['mode' => 'append'])]);

        $this->assertStringContainsString('1 block: "Old." → 2 blocks: "Old. New bold."', $reason);
        $this->assertSame('<p>Old.</p><p>New <strong>bold</strong>.</p>', Entry::find('listings-harbour-view')->get('body'));
    }

    public function test_the_change_log_keeps_bard_as_readable_text(): void
    {
        $this->setUpChats();
        $this->listing('harbour-view', ['body' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Old words.']]]]]);
        $this->lister();
        $this->modelCalls('update_entry_fields', ['entry' => 'harbour-view', 'fields' => $this->field('body', "## Hi\n\nNew words.")]);

        $thread = $this->terminal('Go', 'lister');
        $this->terminal('yes', 'lister', $thread);

        $record = ChangeRecord::sole();
        $this->assertSame(['body' => 'Old words.'], $record->entries[0]['before']);
        $this->assertSame(['body' => "## Hi\n\nNew words."], $record->entries[0]['after']);
    }

    // Assets fields

    public function test_search_assets_finds_files_in_containers_the_person_can_view(): void
    {
        $result = $this->tool(SearchAssets::class, ['query' => 'one']);

        $this->assertSame(['assets::listings/one.jpg'], collect($result['assets'])->pluck('id')->all());
        $this->assertSame(4, $this->tool(SearchAssets::class, ['folder' => 'listings'])['total']);
        $this->assertSame(0, $this->tool(SearchAssets::class, [], $this->staff('blind', ['access cp', 'use converse assistant']))['total']);
    }

    public function test_assets_can_be_set_added_and_removed(): void
    {
        $this->listing('harbour-view');
        $set = fn (string $value, string $mode = 'replace') => $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('photos', $value, ['mode' => $mode])]);

        $set('listings/one.jpg, assets::listings/two.jpg');
        $this->assertSame(['listings/one.jpg', 'listings/two.jpg'], Entry::find('listings-harbour-view')->get('photos'));

        $set('listings/three.jpg', 'append');
        $this->assertSame(['listings/one.jpg', 'listings/two.jpg', 'listings/three.jpg'], Entry::find('listings-harbour-view')->get('photos'));

        $set('listings/one.jpg', 'remove');
        $this->assertSame(['listings/two.jpg', 'listings/three.jpg'], Entry::find('listings-harbour-view')->get('photos'));

        $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('hero', 'elsewhere/logo.png')]);
        $this->assertSame('elsewhere/logo.png', Entry::find('listings-harbour-view')->get('hero'));
    }

    public function test_the_fields_rules_and_asset_permissions_apply(): void
    {
        $this->listing('harbour-view');
        $try = fn (string $handle, string $value, string $mode = 'replace', $user = null) => $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field($handle, $value, ['mode' => $mode])], $user)['error'] ?? null;

        $this->assertStringContainsString('only takes assets from the listings folder', $try('photos', 'elsewhere/logo.png'));
        $this->assertStringContainsString('holds at most 3 files', $try('photos', 'listings/one.jpg, listings/two.jpg, listings/three.jpg, listings/four.jpg'));
        $this->assertStringContainsString('holds at most 1 file', $try('hero', 'listings/one.jpg, listings/two.jpg'));
        $this->assertStringContainsString('no asset "listings/nope.jpg"', $try('photos', 'listings/nope.jpg'));
        $this->assertStringContainsString('search_assets', $try('photos', 'listings/one.jpg', 'replace', $this->staff('no-assets', ['access cp', 'use converse assistant', 'view listings entries', 'edit listings entries'])));
    }

    public function test_alt_text_needs_edit_permission_on_the_asset(): void
    {
        $this->listing('harbour-view');

        $refused = $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('photos', 'listings/one.jpg', ['alt' => 'The front porch'])]);
        $this->assertStringContainsString("doesn't have permission to edit Assets assets", $refused['error']);

        $editor = $this->lister('asset-editor', ['edit assets assets']);
        $reason = $this->reason(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('photos', 'listings/one.jpg', ['alt' => 'The front porch'])], $editor);
        $this->tool(UpdateEntry::class, ['entry' => 'harbour-view', 'fields' => $this->field('photos', 'listings/one.jpg', ['alt' => 'The front porch'])], $editor);

        $this->assertStringContainsString("• Photos: (none) → one.jpg (existing file)\n• Alt text on one.jpg: (empty) → The front porch", $reason);
        $this->assertSame('The front porch', Asset::find('assets::listings/one.jpg')->get('alt'));
    }

    public function test_create_entry_takes_bard_and_assets(): void
    {
        $result = $this->tool(CreateEntry::class, ['collection' => 'listings', 'title' => 'New Place', 'fields' => [
            ['handle' => 'price', 'value' => '5'],
            ['handle' => 'body', 'value' => 'Sunny and **warm**.'],
            ['handle' => 'photos', 'value' => 'listings/one.jpg'],
        ]]);

        $entry = Entry::find($result['created']['id']);
        $this->assertSame('Sunny and warm.', BardContent::toText($entry->get('body')));
        $this->assertSame(['listings/one.jpg'], $entry->get('photos'));
    }

    // Uploads from the chat

    private function attach(string $name = 'Front Porch!.png', string $contents = '', string $mime = 'image/png'): Attachment
    {
        return $this->attachFile($name, $contents ?: base64_decode(self::PNG), $mime);
    }

    public function test_temporary_upload_copies_are_removed_on_every_path(): void
    {
        $this->attach();
        $uploader = $this->lister('uploader', ['upload assets assets']);
        $before = glob(sys_get_temp_dir().'/converse-upload-*') ?: [];

        // Refused after the copy is made (whatever the container's blueprint says about alt),
        // then a plain card, then a real upload.
        $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets', 'folder' => '/', 'alt' => 'x', 'entry' => 'missing', 'field' => 'hero'], $uploader);
        $this->reason(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets', 'folder' => '/'], $uploader);
        $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets', 'folder' => '/'], $uploader);

        $this->assertSame($before, glob(sys_get_temp_dir().'/converse-upload-*') ?: []);
    }

    public function test_chat_files_know_who_posted_them(): void
    {
        $attachment = $this->attach();
        $thread = new Thread('slack', 'C123', 'test-thread', new User('U1'), directMessage: false);
        $message = new Message($thread, 'here', new User('U2', 'Pat Poster'), new \DateTimeImmutable);
        $message->attachments()->push($attachment);
        $this->mock(ConversationStore::class, fn ($mock) => $mock->shouldReceive('messages')->andReturn(LazyCollection::make([$message])));

        $this->assertSame('Pat Poster', ChatFiles::poster($thread, $attachment));
    }

    public function test_an_attached_image_is_uploaded_and_put_on_the_entry_in_one_approval(): void
    {
        $this->attach();
        $this->listing('harbour-view', ['photos' => ['listings/one.jpg']]);
        $uploader = $this->lister('uploader', ['upload assets assets']);
        $arguments = ['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'photos', 'alt' => 'The front porch'];

        $reason = $this->reason(UploadAttachment::class, $arguments, $uploader);
        $result = $this->tool(UploadAttachment::class, $arguments, $uploader);

        $this->assertStringStartsWith('Upload front-porch!.png (', $reason);
        $this->assertStringContainsString("to Assets › listings › front-porch!.png (new upload)\nAdd it to Photos on Harbour View [listings]\nAlt text: The front porch", $reason);
        $this->assertSame('assets::listings/front-porch!.png', $result['uploaded']['id']);
        $this->assertTrue(Storage::disk('assets')->exists('listings/front-porch!.png'));
        $this->assertSame('The front porch', Asset::find('assets::listings/front-porch!.png')->get('alt'));
        $this->assertSame(['listings/one.jpg', 'listings/front-porch!.png'], Entry::find('listings-harbour-view')->get('photos'));
    }

    public function test_uploads_need_permission_an_allowed_file_and_a_free_path(): void
    {
        $this->listing('harbour-view');
        $uploader = $this->lister('uploader', ['upload assets assets']);

        $this->attach();
        $this->assertStringContainsString("doesn't have permission to upload Assets assets", $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets'])['error']);
        $this->assertStringContainsString("There's no file [att-9]", $this->tool(UploadAttachment::class, ['attachment_id' => 'att-9', 'container' => 'assets'], $uploader)['error']);
        $this->attach('one.jpg', 'jpeg bytes', 'image/jpeg');
        $this->assertStringContainsString('already a different file at listings/one.jpg', $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'photos'], $uploader)['error']);

        $this->attach('tool.php', '<?php echo 1;', 'text/x-php');
        $this->assertStringContainsString("won't take tool.php", $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets', 'folder' => '/'], $uploader)['error']);
        $this->assertFalse(Storage::disk('assets')->exists('tool.php'));
    }

    public function test_an_upload_is_in_the_change_log(): void
    {
        $this->setUpChats();
        $this->attach();
        $this->listing('harbour-view');
        $this->lister('uploader', ['upload assets assets']);
        $this->modelCalls('upload_attachment', ['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'photos']);

        $thread = $this->terminal('Go', 'uploader');
        $this->terminal('yes', 'uploader', $thread);

        $record = ChangeRecord::sole();
        $entries = collect($record->entries)->keyBy('id');
        $this->assertSame('approved', $record->outcome);
        $this->assertSame('listings/front-porch!.png', $entries['assets::listings/front-porch!.png']['after']['path']);
        $this->assertSame(['photos' => ['listings/front-porch!.png']], $entries['listings-harbour-view']['after']);
    }

    public function test_a_file_sent_in_the_control_panel_chat_can_be_listed_and_uploaded(): void
    {
        $this->setUpChats();
        Storage::fake('local');
        $user = $this->lister('uploader', ['upload assets assets']);
        TestAgent::fake(['Nice photo.']);

        $chat = $this->actingAs($user)->get(cp_route('converse.assistant'))->viewData('page')['props']['chat'];
        $threadId = $chat['threadId'] ?? $chat['thread']['id'] ?? null;
        Inertia::flushShared();
        $this->actingAs($user)->withHeaders(['Accept' => 'text/event-stream'])->post('/converse/test-bot/cp', [
            'threadId' => $threadId,
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'Here is the porch'],
                ['type' => 'image', 'source' => ['type' => 'data', 'value' => self::PNG, 'mimeType' => 'image/png'], 'metadata' => ['filename' => 'porch.png']],
            ]]],
        ])->assertSuccessful();

        // The thread the web driver builds for this user and chat id.
        $thread = \Laravel\Converse\Models\Thread::query()->sole();
        $converseThread = new Thread('cp', $thread->channel, $threadId, directMessage: true, bot: 'test-bot');

        $files = json_decode(app(ThreadContext::class)->for($converseThread, fn () => (new ListChatFiles)->handle(new Request([]))), true)['files'];

        $this->assertCount(1, $files);
        $this->assertSame('porch.png', $files[0]['name']);
        $this->assertStringStartsWith('file-', $files[0]['id']);

        $result = json_decode(app(ThreadContext::class)->for($converseThread, fn () => (new UploadAttachment)->handle(new Request(['attachment_id' => $files[0]['id'], 'container' => 'assets', 'folder' => 'listings']))), true);

        $this->assertSame('assets::listings/porch.png', $result['uploaded']['id']);
        $this->assertTrue(Storage::disk('assets')->exists('listings/porch.png'));
    }

    public function test_without_a_folder_the_assistant_is_told_to_ask_first(): void
    {
        $this->attach('logo.png');
        $uploader = $this->lister('uploader', ['upload assets assets']);

        $missing = $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets'], $uploader);
        $approval = $this->as($uploader, fn () => (new UploadAttachment)->shouldRequestApproval(new Request(['attachment_id' => 'att-1', 'container' => 'assets'])));

        $this->assertStringContainsString('Ask the person which folder in Assets it should go in before uploading: the top level (folder "/") or elsewhere, listings', $missing['error']);
        $this->assertNull($approval);
        $this->assertFalse(Storage::disk('assets')->exists('logo.png'));
    }

    public function test_a_named_folder_or_the_top_level_is_used_as_is(): void
    {
        $this->attach('badge.png');
        $uploader = $this->lister('uploader', ['upload assets assets']);

        $this->assertStringContainsString('to Assets › elsewhere › badge.png (new upload)', $this->reason(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets', 'folder' => 'elsewhere'], $uploader));
        $this->assertStringContainsString('to Assets › badge.png (new upload)', $this->reason(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets', 'folder' => 'top level'], $uploader));

        $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets', 'folder' => '/'], $uploader);
        $this->assertTrue(Storage::disk('assets')->exists('badge.png'));
    }

    public function test_a_folder_that_doesnt_exist_isnt_created(): void
    {
        $this->attach('logo.png');
        $uploader = $this->lister('uploader', ['upload assets assets']);

        $result = $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets', 'folder' => 'logos'], $uploader);

        $this->assertStringContainsString('Assets has no folder "logos". The assistant can\'t create folders yet', $result['error']);
        $this->assertFalse(Storage::disk('assets')->exists('logos/logo.png'));
    }

    public function test_an_entry_field_with_its_own_folder_doesnt_need_asking(): void
    {
        $this->attach('porch.png');
        $this->listing('harbour-view');
        $uploader = $this->lister('uploader', ['upload assets assets']);

        $this->assertStringStartsWith('Upload porch.png (68 B) to Assets › listings › porch.png', $this->reason(UploadAttachment::class, ['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'photos'], $uploader));
        // Hero has no folder of its own, so it asks.
        $this->assertNull($this->as($uploader, fn () => (new UploadAttachment)->shouldRequestApproval(new Request(['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'hero']))));
        $this->assertStringContainsString('Ask the person which folder', $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'hero'], $uploader)['error']);
    }

    /**
     * An upload that should be refused: no card, the model hears why, and
     * nothing is saved or changed.
     */
    private function assertUploadRefused(array $arguments, string $refusal, $user = null): void
    {
        $user ??= $this->lister('uploader', ['upload assets assets']);
        $before = Entry::find('listings-harbour-view')->data()->all();

        $this->assertNull($this->as($user, fn () => (new UploadAttachment)->shouldRequestApproval(new Request($arguments, 'call-upload'))));
        $this->assertStringContainsString($refusal, $this->tool(UploadAttachment::class, $arguments, $user)['error']);
        $this->assertSame($before, Entry::find('listings-harbour-view')->data()->all());
        $this->assertFalse(Storage::disk('assets')->exists('listings/porch.png'));
        $this->assertFalse(Storage::disk('assets')->exists('elsewhere/porch.png'));
    }

    public function test_an_upload_onto_an_entry_the_person_cant_edit_is_refused(): void
    {
        $this->attach('porch.png');
        $this->listing('harbour-view');
        $viewer = $this->staff('viewer', ['access cp', 'use converse assistant', 'view listings entries', 'view assets assets', 'upload assets assets']);

        $this->assertUploadRefused(['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'photos'], "doesn't have permission to edit", $viewer);
    }

    public function test_a_restricted_field_only_takes_files_from_its_folder(): void
    {
        $this->attach('porch.png');
        $this->listing('harbour-view');

        $this->assertUploadRefused(['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'photos', 'container' => 'assets', 'folder' => 'elsewhere'], '"Photos" only takes files from the listings folder');
    }

    public function test_a_full_field_is_refused(): void
    {
        $this->attach('porch.png');
        $this->listing('harbour-view', ['photos' => ['listings/one.jpg', 'listings/two.jpg', 'listings/three.jpg']]);

        $this->assertUploadRefused(['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'photos'], '"Photos" already holds 3 files, so remove one first');
    }

    public function test_a_single_file_field_gets_the_new_file_in_place_of_the_old(): void
    {
        $this->attach('porch.png');
        $this->listing('harbour-view', ['hero' => 'listings/one.jpg']);
        $uploader = $this->lister('uploader', ['upload assets assets']);
        $arguments = ['attachment_id' => 'att-1', 'entry' => 'harbour-view', 'field' => 'hero', 'container' => 'assets', 'folder' => 'listings'];

        $this->assertStringContainsString('one.jpg', $this->reason(UploadAttachment::class, $arguments, $uploader));
        $this->tool(UploadAttachment::class, $arguments, $uploader);

        $this->assertSame('listings/porch.png', Entry::find('listings-harbour-view')->get('hero'));
        // The old file stays in the library; only the field changes.
        $this->assertTrue(Storage::disk('assets')->exists('listings/one.jpg'));
    }

    public function test_a_filename_keeps_the_attachments_own_extension_so_it_cant_replace_another_type(): void
    {
        $this->attach('porch.png');
        $replacer = $this->lister('replacer', ['upload assets assets', 'edit assets assets']);
        $before = Storage::disk('assets')->get('listings/one.jpg');

        $result = $this->tool(UploadAttachment::class, ['attachment_id' => 'att-1', 'container' => 'assets', 'folder' => 'listings', 'filename' => 'one.jpg', 'on_conflict' => 'replace'], $replacer);

        $this->assertSame('assets::listings/one.png', $result['uploaded']['id']);
        $this->assertSame($before, Storage::disk('assets')->get('listings/one.jpg'));
    }

    public function test_list_asset_folders_shows_the_top_level_and_every_folder(): void
    {
        $result = json_decode($this->as($this->lister(), fn () => (new ListAssetFolders)->handle(new Request([]))), true);

        $this->assertSame([['handle' => 'assets', 'title' => 'Assets', 'folders' => ['/', 'elsewhere', 'listings']]], $result['containers']);
    }
}
