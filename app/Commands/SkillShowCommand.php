<?php

declare(strict_types=1);

namespace App\Commands;

use Illuminate\Console\Command;

final class SkillShowCommand extends Command
{
    protected $signature = 'skill:show';

    protected $description = 'Show the skill that tells an AI how to use the MCP server';

    public static function text(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/resources/skill.md');
    }

    public function handle(): int
    {
        $this->line(self::text());

        return self::SUCCESS;
    }
}
