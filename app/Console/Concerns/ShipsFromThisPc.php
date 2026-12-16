<?php

namespace App\Console\Concerns;

use Illuminate\Support\Facades\Process;

/**
 * For jobs that run on Chriso's PC from Task Scheduler, then commit, push and deploy what they made:
 * the weekly spell check (wow:weekly-spell-refresh) and the context check (context:refresh). See
 * docs/automation.md, "On Chriso's PC".
 */
trait ShipsFromThisPc
{
    protected function serverDir(): string
    {
        return '/var/www/mindcollector';
    }

    /** Why this PC's repo can't be committed from and deployed as it stands, or null. */
    protected function repoProblem(): ?string
    {
        $this->git(['fetch', '--quiet', 'origin']);
        $branch = trim($this->git(['branch', '--show-current']));
        $serverBranch = trim($this->ssh('cd '.$this->serverDir().' && git branch --show-current'));
        $dirty = trim($this->git(['status', '--porcelain', '--untracked-files=no']));
        $behindAhead = preg_split('/\s+/', trim($this->git(['rev-list', '--left-right', '--count', "origin/{$branch}...HEAD"])));

        return match (true) {
            $branch !== $serverBranch => "the repo on the PC is on {$branch}, production runs {$serverBranch}",
            $dirty !== '' => 'the repo on the PC has uncommitted changes ('.count(explode("\n", $dirty)).' files)',
            $behindAhead !== ['0', '0'] => "the PC's {$branch} is not level with GitHub ({$behindAhead[0]} behind, {$behindAhead[1]} ahead)",
            default => null,
        };
    }

    /** Commit the given paths, push, and run ./deploy.sh on the server; returns deploy's last lines. */
    protected function commitPushDeploy(array $paths, string $message): string
    {
        $this->git(['add', '-A', '--', ...$paths]);
        $this->git(['commit', '--quiet', '-m', $message]);
        $this->git(['push', '--quiet', 'origin', trim($this->git(['branch', '--show-current']))]);

        return $this->ssh('cd '.$this->serverDir().' && ./deploy.sh 2>&1 | tail -25', 1800);
    }

    /** An artisan command on the server, as the user that owns storage. */
    protected function serverArtisan(string $command, int $timeout = 120): string
    {
        return $this->ssh('cd '.$this->serverDir().' && sudo -u "$(stat -c %U storage/app)" php artisan '.$command, $timeout);
    }

    protected function git(array $args): string
    {
        $result = Process::path(base_path())->timeout(600)->run(['git', ...$args]);
        if (! $result->successful()) {
            throw new \RuntimeException('git '.implode(' ', $args).': '.trim($result->errorOutput()));
        }

        return $result->output();
    }

    protected function ssh(string $remote, int $timeout = 120): string
    {
        $key = (getenv('USERPROFILE') ?: getenv('HOME')).'/.ssh/mindcollector_deploy';
        $result = Process::timeout($timeout)->run(['ssh', '-i', $key, '-o', 'BatchMode=yes', 'root@45.76.116.44', $remote]);
        if (! $result->successful()) {
            throw new \RuntimeException('ssh: '.trim($result->errorOutput() ?: $result->output()));
        }

        return $result->output();
    }
}
