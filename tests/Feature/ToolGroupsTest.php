<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Ai\ToolGroups;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\LoadTools;
use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;

/**
 * Pro: only the tools a conversation needs go to the model.
 */
class ToolGroupsTest extends TestCase
{
    protected ?string $edition = 'pro';

    /**
     * @param  array<int, mixed>  $messages
     * @return list<string>
     */
    private function toolsFor(array $messages): array
    {
        $sent = null;
        (new ToolGroups)->handle(new PendingStep(1, false, 'anthropic', 'test', null, $messages, app(ToolRegistry::class)->tools(), null, null), function (PendingStep $step) use (&$sent) {
            $sent = array_map(fn ($tool) => ToolNameResolver::resolve($tool), $step->tools);

            return null;
        });

        return $sent;
    }

    public function test_everyday_tools_always_go_and_groups_stay_back_until_needed(): void
    {
        $tools = $this->toolsFor([new UserMessage('Publish the About page.')]);

        $this->assertContains('search_entries', $tools);
        $this->assertContains('update_entry_fields', $tools);
        $this->assertContains('load_tools', $tools);
        $this->assertNotContains('import_csv', $tools);
        $this->assertNotContains('update_global_fields', $tools);
        $this->assertNotContains('upload_attachment', $tools);
    }

    public function test_attachments_words_earlier_calls_and_load_tools_bring_groups_in(): void
    {
        $this->assertContains('inspect_csv', $this->toolsFor([new UserMessage("Update these.\n\n[Attached CSV \"x.csv\" is kept on the server.]")]));
        $this->assertContains('upload_attachment', $this->toolsFor([new UserMessage('Use this', [Image::fromBase64(base64_encode('png'), 'image/png')])]));
        $this->assertContains('update_global_fields', $this->toolsFor([new UserMessage('Change our phone number.')]));
        $this->assertContains('tag_entries', $this->toolsFor([new UserMessage('Tag these as Waterfront.')]));

        // A card waiting for an answer keeps its tool, whatever was said.
        $this->assertContains('update_global_fields', $this->toolsFor([
            new UserMessage('Do it'),
            new AssistantMessage('', collect([new ToolCall('c1', 'update_global_fields', [])])),
        ]));

        $this->assertContains('inspect_pdf', $this->toolsFor([
            new UserMessage('Go on'),
            new AssistantMessage('', collect([new ToolCall('c2', 'load_tools', ['groups' => ['pdf']])])),
        ]));
    }

    public function test_load_tools_says_what_arrives(): void
    {
        $result = json_decode((string) (new LoadTools)->handle(new Request(['groups' => ['globals', 'nope']])), true);

        $this->assertSame(['globals'], $result['loaded']);
        $this->assertContains('get_globals', $result['tools']);
        $this->assertStringContainsString('globals (global sets', (string) (new LoadTools)->description());
    }
}
