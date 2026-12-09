<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Tools\Request;

/**
 * Approval reasons carry entry titles and tool arguments, so the CP must show
 * them as text. Statamic's Description, Alert, Subheading and ErrorMessage
 * render their text prop as HTML; there's no JS test setup, so these tests
 * read the Vue sources and the built bundle.
 */
class ApprovalRenderingTest extends TestCase
{
    private function source(string $path): string
    {
        return File::get(__DIR__.'/../../resources/js/'.$path);
    }

    public function test_the_reason_keeps_raw_html_characters_as_text(): void
    {
        $title = '<img src=x onerror="alert(1)"> & Co';
        $this->entry('pages', 'about', published: false, data: ['title' => $title]);
        $user = $this->staff('super', super: true);

        $reason = $this->as($user, fn () => (new PublishEntries)
            ->shouldRequestApproval(new Request(['entries' => ['about']]))->reason);

        $this->assertStringContainsString($title, $reason);
    }

    public function test_the_approval_card_renders_the_reason_as_text(): void
    {
        $card = $this->source('components/converse/ApprovalCard.vue');

        $this->assertStringContainsString('{{ approval.reason }}', $card);
        $this->assertStringNotContainsString('v-html', $card);
        $this->assertDoesNotMatchRegularExpression('/:text="[^"]*approval\.reason/', $card);
    }

    public function test_no_component_gets_a_bound_text_prop(): void
    {
        foreach (File::allFiles(__DIR__.'/../../resources/js') as $file) {
            $this->assertDoesNotMatchRegularExpression('/(\s:|v-bind:)text=/', $file->getContents(), $file->getFilename().' binds a text prop; use the slot so it renders as text.');
        }
    }

    public function test_v_html_is_only_used_for_converses_escaped_markdown(): void
    {
        foreach (File::allFiles(__DIR__.'/../../resources/js') as $file) {
            preg_match_all('/v-html="([^"]*)"/', $file->getContents(), $matches);

            foreach ($matches[1] as $expression) {
                $this->assertStringStartsWith('renderStreamingMarkdown(', $expression, $file->getFilename());
            }
        }
    }

    public function test_the_built_bundle_does_not_pass_the_reason_as_html(): void
    {
        $manifest = json_decode(File::get(__DIR__.'/../../public/build/manifest.json'), true);
        $bundle = File::get(__DIR__.'/../../public/build/'.$manifest['resources/js/cp.js']['file']);

        $this->assertStringContainsString('approval.reason', $bundle);
        $this->assertDoesNotMatchRegularExpression('/(text|innerHTML):\s*[\w.]*approval\.reason/', $bundle);
    }

    public function test_the_details_toggle_is_a_statamic_button_not_a_raw_details_element(): void
    {
        $card = $this->source('components/converse/ApprovalCard.vue');

        $this->assertStringNotContainsString('<details', $card);
        $this->assertStringNotContainsString('<summary', $card);
        $this->assertMatchesRegularExpression('/<Button[^>]*variant="ghost"[^>]*:aria-expanded=[^>]*>\s*Details\s*<\/Button>/', $card);
        $this->assertStringContainsString("detailsOpen ? 'chevron-down' : 'chevron-right'", $card);
        $this->assertStringContainsString('v-if="detailsOpen"', $card);
    }
}
