<?php

namespace Cascadia\StatamicConverse\Console;

use Illuminate\Console\GeneratorCommand;
use Statamic\Console\RunsInPlease;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'make:converse-tool')]
class MakeConverseTool extends GeneratorCommand
{
    use RunsInPlease;

    protected $name = 'make:converse-tool';

    protected $description = 'Create a Converse write tool that uses the Statamic safety layer';

    protected $type = 'Tool';

    protected function getStub(): string
    {
        return __DIR__.'/../../stubs/converse-tool.stub';
    }

    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\Ai\Tools';
    }
}
