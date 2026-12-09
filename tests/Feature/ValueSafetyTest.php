<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\ApprovalText;
use Cascadia\StatamicConverse\Support\ValueSafety;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\ImportCsv;
use Cascadia\StatamicConverse\Tools\UpdateEntry;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Actions\ListAttachmentsAction;
use Laravel\Converse\Attachment;
use Laravel\Converse\Enums\AttachmentType;
use Statamic\Facades\Entry;

/**
 * H1 from the 2026-12-09 security review: HTML and links in text values.
 */
class ValueSafetyTest extends TestCase
{
    use HasListings;

    protected ?string $edition = 'pro';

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

    private function card(array $arguments): string
    {
        return $this->as($this->lister(), fn () => (new UpdateEntry)->shouldRequestApproval(new Request($arguments))->reason);
    }

    private function update(array $fields): array
    {
        return json_decode($this->as($this->lister(), fn () => (new UpdateEntry)->handle(new Request(['entry' => 'harbour-view', 'fields' => $fields]))), true);
    }

    public function test_markdown_fields_lose_raw_html_and_unsafe_links(): void
    {
        $this->listing('harbour-view');

        $this->update([['handle' => 'notes', 'value' => "Hi <script>alert(1)</script><img src=x onerror=alert(1)> [click](javascript:alert(1)) [ok](https://example.com) <https://example.com/a> `<b>code</b>`\n\n[ref]: javascript:alert(2)"]]);

        $notes = Entry::find('listings-harbour-view')->get('notes');
        $this->assertStringNotContainsString('<script', $notes);
        $this->assertStringNotContainsString('onerror', $notes);
        $this->assertStringNotContainsString('javascript:', $notes);
        $this->assertStringContainsString('[click]()', $notes);
        $this->assertStringContainsString('[ok](https://example.com)', $notes);
        $this->assertStringContainsString('<https://example.com/a>', $notes);
        $this->assertStringContainsString('`<b>code</b>`', $notes);
    }

    public function test_sites_can_allow_raw_html_in_markdown(): void
    {
        config(['statamic-converse.markdown_html' => true]);
        $this->listing('harbour-view');

        $this->update([['handle' => 'notes', 'value' => 'Hi <span class="x">there</span>']]);

        $this->assertSame('Hi <span class="x">there</span>', Entry::find('listings-harbour-view')->get('notes'));
    }

    public function test_text_with_html_or_links_is_flagged_on_the_card_and_shown_in_full(): void
    {
        $this->listing('harbour-view');
        $long = str_repeat('Lovely views of the water. ', 20).'<a href="https://evil.example/x" onclick="steal()">Read more</a>';

        $card = $this->card(['entry' => 'harbour-view', 'fields' => [['handle' => 'summary', 'value' => $long]]]);

        $this->assertStringContainsString('(Check this: it contains HTML; it contains event attributes (like onclick); it contains links: https://evil.example/x)', $card);
        $this->assertStringContainsString('Read more</a>', $card);
    }

    public function test_very_long_values_say_how_much_more_there_is(): void
    {
        $this->listing('harbour-view');

        $card = $this->card(['entry' => 'harbour-view', 'fields' => [['handle' => 'summary', 'value' => str_repeat('a', 1000)]]]);

        $this->assertStringContainsString('… (+200 more characters)', $card);
    }

    public function test_unsafe_schemes_are_called_out(): void
    {
        $this->assertSame(['contains unsafe links: javascript:steal'], ValueSafety::warnings('Go javascript:steal now'));
        $this->assertSame([], ValueSafety::warnings('Plain words: nothing to see.'));
        $this->assertFalse(ValueSafety::isSafeUrl(" java\tscript:alert(1)"));
        $this->assertFalse(ValueSafety::isSafeUrl('data:text/html;base64,xx'));
        $this->assertTrue(ValueSafety::isSafeUrl('statamic://entry::abc'));
        $this->assertTrue(ValueSafety::isSafeUrl('/about'));
        $this->assertTrue(ValueSafety::isSafeUrl('#top'));
        $this->assertTrue(ValueSafety::isSafeUrl('tel:+16045551234'));
    }

    public function test_bard_cards_list_link_targets_and_bard_drops_unsafe_ones(): void
    {
        $this->listing('harbour-view');
        $arguments = ['entry' => 'harbour-view', 'fields' => [['handle' => 'body', 'value' => 'See [our site](https://example.com/listing) and [this](vbscript:msgbox(1)).']]];

        $this->assertStringContainsString('(links: https://example.com/listing)', $this->card($arguments));

        $this->update($arguments['fields']);
        $body = json_encode(Entry::find('listings-harbour-view')->get('body'), JSON_UNESCAPED_SLASHES);

        $this->assertStringContainsString('https://example.com/listing', $body);
        $this->assertStringNotContainsString('vbscript', $body);
    }

    public function test_bard_link_marks_and_images_with_unsafe_addresses_are_removed(): void
    {
        $nodes = ValueSafety::bard([
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']], ['type' => 'bold']]],
                ['type' => 'image', 'attrs' => ['src' => 'data:image/svg+xml,<svg onload=alert(1)>']],
                ['type' => 'image', 'attrs' => ['src' => '/assets/a.png']],
            ]],
        ]);

        $this->assertSame([['type' => 'bold']], $nodes[0]['content'][0]['marks']);
        $this->assertCount(2, $nodes[0]['content']);
    }

    public function test_csv_cards_flag_rows_with_html_or_links_beyond_the_listed_ones(): void
    {
        $rows = collect(range(1, 30))->map(fn ($i) => "M{$i},Listing {$i},1,".($i === 27 ? '"<a href=""https://evil.example"">x</a>"' : 'Nice'))->implode("\n");
        $csv = "mls,title,price,summary\n{$rows}\n";
        Storage::fake('converse');
        Storage::disk('converse')->put('staged/listings.csv', $csv);
        $attachment = new Attachment(AttachmentType::Document, 'text/csv', 'listings.csv', strlen($csv), 'csv-1', null, 'converse', 'staged/listings.csv');
        $this->mock(ListAttachmentsAction::class, fn ($mock) => $mock->shouldReceive('handle')->andReturn(collect([$attachment])));

        $card = $this->as($this->lister(), fn () => (new ImportCsv)->shouldRequestApproval(new Request(['attachment_id' => 'csv-1', 'collection' => 'listings', 'mapping' => [['column' => 'mls', 'field' => 'mls'], ['column' => 'title', 'field' => 'title'], ['column' => 'price', 'field' => 'price'], ['column' => 'summary', 'field' => 'summary']], 'match_by' => 'mls', 'create_missing' => true]))->reason);

        $this->assertStringContainsString('1 row contains HTML or links, so check it: row 28 (Summary: contains HTML, contains links: https://evil.example)', $card);
    }

    public function test_a_long_single_line_is_cut_rather_than_dropped(): void
    {
        $text = "Change 1 field:\n• Summary: ".str_repeat('x', 3000);

        $fitted = ApprovalText::fit($text);

        $this->assertLessThanOrEqual(ApprovalText::LIMIT, mb_strlen($fitted));
        $this->assertStringContainsString('• Summary: xxx', $fitted);
        $this->assertStringContainsString('more characters)', $fitted);
    }
}
