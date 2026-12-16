<?php

declare(strict_types=1);

namespace App\Commands;

use Illuminate\Console\Command;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

final class SkillInstallCommand extends Command
{
    protected $signature = 'skill:install {--folder= : The skills folder (default ~/.claude/skills)}';

    protected $description = 'Install the skill for Claude Code (~/.claude/skills/securenotes/SKILL.md)';

    public function handle(): int
    {
        $folder = (string) ($this->option('folder') ?: rtrim((string) getenv('HOME'), '/').'/.claude/skills');
        $path = $folder.'/securenotes/SKILL.md';
        AtomicFile::write($path, SkillShowCommand::text(), 0644);
        $this->info("Installed the skill: {$path}");

        return self::SUCCESS;
    }
}
