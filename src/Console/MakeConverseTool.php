<?php

namespace Cascadia\StatamicConverse\Console;

use Illuminate\Console\GeneratorCommand;
use Statamic\Console\RunsInPlease;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'make:converse-tool')]
class MakeConverseTool extends GeneratorCommand
{
    use RunsInPlease;

    protected $name = 'make:converse-tool';

    protected $description = 'Create a Converse write tool that uses the Statamic safety layer (or a read-only tool with --read)';

    protected $type = 'Tool';

    protected function getStub(): string
    {
        return $this->option('read')
            ? __DIR__.'/../../stubs/converse-tool.read.stub'
            : __DIR__.'/../../stubs/converse-tool.stub';
    }

    protected function getOptions(): array
    {
        return [
            ['read', null, InputOption::VALUE_NONE, 'Create a read-only tool: no approval, and it only sees what the person can view'],
            ['force', 'f', InputOption::VALUE_NONE, 'Create the tool even if it already exists'],
        ];
    }

    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\Ai\Tools';
    }
}
