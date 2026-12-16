<?php

namespace App\Console\Commands;

use App\Console\Concerns\RegeneratesSpellKits;
use App\Http\Services\TalentSelectionService;
use App\Models\Patch;
use App\Models\Spell;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * The weekly spell-data update (2026-12-16), run by Task Scheduler on Chriso's PC: what a session
 * used to do by hand (spell-acquisition-model.md, "Refreshing raw SimC data"), with each judgement
 * that session made turned into a check that stops the run.
 *
 *  1. Skip unless the repo is clean and on the branch production runs, level with GitHub: the run
 *     commits, pushes and deploys, and must never carry someone's unfinished work with it.
 *  2. Fetch SimC's dumps (the `midnight` branch, as the 23 Nov refresh found the data-update-live
 *     branches older). Stop with "no new data" unless the dumps' build is newer than the site's
 *     (rule 6a: a refresh can roll the data backwards).
 *  3. Talent trees (best effort), regenerate the filtered dumps, import (no patch argument, rule 7),
 *     icons, bump the spell cache, kits, then matchup profiles (rules 17, 19, 31).
 *  4. Checks: the test suite fails no more than the baseline 12 (docs/rules.md), and every icon a
 *     spell names exists.
 *  5. Commit the data that changed, push, deploy (the server imports it and records spell_changes),
 *     and ask the server to email what changed (ops:spell-update-report). Every outcome is emailed,
 *     so a quiet week reads "no new game data", not silence.
 *
 *   php artisan wow:weekly-spell-refresh --dry-run    # fetch and compare builds only, change nothing
 */
class WeeklySpellRefresh extends Command
{
    use RegeneratesSpellKits;

    protected $signature = 'wow:weekly-spell-refresh
        {--branch=midnight : SimC branch to fetch}
        {--dry-run : Fetch and compare builds, then stop}
        {--no-deploy : Import and check here, but commit, push and deploy nothing}
        {--force : Import even if the build is not newer (a SimC data fix under the same build)}';

    protected $description = 'Weekly: fetch SimC spell data, import, check, commit, deploy, and email the result';

    private const SSH_KEY = '.ssh/mindcollector_deploy';

    private const SERVER = 'root@45.76.116.44';

    private const SERVER_DIR = '/var/www/mindcollector';

    /** Known failures in the suite (docs/rules.md, "Test baseline"). */
    private const TEST_BASELINE = 12;

    public function handle(): int
    {
        $this->line('Weekly spell check, '.now()->toDateTimeString());
        try {
            return $this->refresh();
        } catch (Throwable $e) {
            return $this->finish('failed', null, 'stopped by an error: '.$e->getMessage());
        }
    }

    private function refresh(): int
    {
        // 1. The repo, when this run will commit and deploy.
        if (! $this->option('no-deploy') && ! $this->option('dry-run') && ($skip = $this->repoProblem())) {
            return $this->finish('skipped', null, $skip);
        }

        // 2. The data.
        $this->step('Fetch SimC dumps ('.$this->option('branch').')', ['php', base_path('data/spelldata/fetch-simc-dumps.php'), '--branch='.$this->option('branch')]);
        $build = $this->dumpBuild();
        $current = (string) Patch::where('is_current', true)->value('build_version');
        $this->line("SimC has {$build}; the site has {$current}.");
        if (! $this->option('force') && version_compare($build, $current, '<=')) {
            return $this->finish('none', $current, '');
        }
        if ($this->option('dry-run')) {
            $this->info("[dry run] {$build} is newer: a real run would import it.");

            return self::SUCCESS;
        }

        // 3. Import.
        $this->step('Talent trees (best effort)', ['php', base_path('data/talenttrees/fetch-talent-trees.php')], fatal: false);
        $this->step('Regenerate filtered dumps', ['php', base_path('data/spelldata/regenerate-filtered.php')]);
        $this->step('Import spell data', ['php', '-d', 'memory_limit=1G', base_path('artisan'), 'import:spelldata', 'wow']);
        $this->step('Spell icons (best effort)', ['php', base_path('data/spelldata/fetch-spell-icons.php')], fatal: false);
        // The icons step can name new icon files, which the kits embed (rules 17, 19).
        app(TalentSelectionService::class)->bumpSpellCacheVersion();
        $this->info('== Spell kits');
        $this->regenerateSpellKits();
        $this->step('Matchup profiles', ['php', '-d', 'memory_limit=2G', base_path('artisan'), 'wow:build-matchup-profiles']);
        $imported = (string) Patch::where('is_current', true)->value('build_version');

        // 4. Checks.
        $missing = $this->missingIcons();
        if ($missing > 0) {
            return $this->finish('failed', $current, "{$missing} spells name an icon file that doesn't exist");
        }
        $failed = $this->testFailures();
        if ($failed > self::TEST_BASELINE) {
            return $this->finish('failed', $current, "the test suite failed {$failed} tests, the baseline is ".self::TEST_BASELINE);
        }

        // 5. Ship.
        $changed = trim($this->git(['status', '--porcelain', '--', 'data', 'storage/app/public/spell-icons']));
        if ($changed === '') {
            return $this->finish('none', $imported, "SimC's build moved to {$build} but no committed file changed");
        }
        if ($this->option('no-deploy')) {
            $this->info("Imported {$imported} and checked; --no-deploy, so nothing committed.");

            return self::SUCCESS;
        }
        $this->git(['add', '-A', '--', 'data', 'storage/app/public/spell-icons']);
        $this->git(['commit', '--quiet', '-m', "Spell data: retail {$imported} (weekly check)\n\nwow:weekly-spell-refresh: SimC {$this->option('branch')} branch, "
            ."imported, kits and matchup profiles rebuilt, no missing icons, test suite at {$failed} failures (baseline ".self::TEST_BASELINE.').']);
        $this->git(['push', '--quiet', 'origin', trim($this->git(['branch', '--show-current']))]);
        $this->line($this->ssh('cd '.self::SERVER_DIR.' && ./deploy.sh 2>&1 | tail -25', 1800));

        return $this->finish('updated', $imported, '');
    }

    /** Why this PC's repo can't be committed from and deployed as it stands, or null. */
    private function repoProblem(): ?string
    {
        $this->git(['fetch', '--quiet', 'origin']);
        $branch = trim($this->git(['branch', '--show-current']));
        $serverBranch = trim($this->ssh('cd '.self::SERVER_DIR.' && git branch --show-current'));
        $dirty = trim($this->git(['status', '--porcelain', '--untracked-files=no']));
        $behindAhead = preg_split('/\s+/', trim($this->git(['rev-list', '--left-right', '--count', "origin/{$branch}...HEAD"])));

        return match (true) {
            $branch !== $serverBranch => "the repo on the PC is on {$branch}, production runs {$serverBranch}",
            $dirty !== '' => 'the repo on the PC has uncommitted changes ('.count(explode("\n", $dirty)).' files)',
            $behindAhead !== ['0', '0'] => "the PC's {$branch} is not level with GitHub ({$behindAhead[0]} behind, {$behindAhead[1]} ahead)",
            default => null,
        };
    }

    /** Record the outcome on the server, which emails it. */
    private function finish(string $result, ?string $build, string $note): int
    {
        $this->line("Result: {$result}".($note !== '' ? " ({$note})" : ''));
        if ($this->option('dry-run') || $this->option('no-deploy')) {
            return $result === 'failed' ? self::FAILURE : self::SUCCESS;
        }
        $args = '--result='.escapeshellarg($result)
            .($build ? ' --build='.escapeshellarg($build) : '')
            .($note !== '' ? ' --note='.escapeshellarg($note) : '');
        try {
            $this->line($this->ssh('cd '.self::SERVER_DIR.' && sudo -u "$(stat -c %U storage/app)" php artisan ops:spell-update-report '.$args));
        } catch (Throwable $e) {
            $this->error('Could not reach the server to send the email: '.$e->getMessage());
        }

        return $result === 'failed' ? self::FAILURE : self::SUCCESS;
    }

    private function step(string $label, array $command, bool $fatal = true): void
    {
        $this->info("== {$label}");
        try {
            $result = Process::path(base_path())->timeout(3600)->run($command, fn ($type, $out) => $this->output->write($out));
        } catch (\Illuminate\Process\Exceptions\ProcessTimedOutException $e) {
            // A best-effort step that runs long (the icon fetch, 2026-12-16) must not sink the
            // import that already succeeded before it.
            if ($fatal) {
                throw $e;
            }
            $this->warn("  {$label} ran past an hour and was stopped; carrying on (best effort).");

            return;
        }
        if (! $result->successful() && $fatal) {
            throw new \RuntimeException("{$label} exited ".$result->exitCode());
        }
        if (! $result->successful()) {
            $this->warn("  {$label} exited ".$result->exitCode().'; carrying on (best effort).');
        }
    }

    private function git(array $args): string
    {
        $result = Process::path(base_path())->timeout(600)->run(['git', ...$args]);
        if (! $result->successful()) {
            throw new \RuntimeException('git '.implode(' ', $args).': '.trim($result->errorOutput()));
        }

        return $result->output();
    }

    private function ssh(string $remote, int $timeout = 120): string
    {
        $key = (getenv('USERPROFILE') ?: getenv('HOME')).'/'.self::SSH_KEY;
        $result = Process::timeout($timeout)->run(['ssh', '-i', $key, '-o', 'BatchMode=yes', self::SERVER, $remote]);
        if (! $result->successful()) {
            throw new \RuntimeException('ssh: '.trim($result->errorOutput() ?: $result->output()));
        }

        return $result->output();
    }

    /** The build in the fetched dumps' header ("... World of Warcraft 12.1.7.71423 Live"). */
    private function dumpBuild(): string
    {
        $head = (string) fgets(fopen(base_path('data/spelldata/raw/priest.txt'), 'r'));
        if (! preg_match('/World of Warcraft (\d+\.\d+\.\d+\.\d+)/', $head, $m)) {
            throw new \RuntimeException('No build in the dump header: '.trim($head));
        }

        return $m[1];
    }

    /** Spells on the current patch naming an icon file that isn't there. */
    private function missingIcons(): int
    {
        $dir = storage_path('app/public/spell-icons');
        $patch = Patch::where('is_current', true)->value('id');
        $missing = 0;
        foreach (Spell::where('patch_id', $patch)->whereNotNull('icon_name')->distinct()->pluck('icon_name') as $icon) {
            if (! is_file($dir.'/'.$icon)) {
                $missing++;
            }
        }

        return $missing;
    }

    private function testFailures(): int
    {
        $this->info('== Test suite');
        // This command's own environment carries the real database (Laravel exports .env into the
        // process), and a child inherits it: on 2026-12-16 that ran the suite against the local MySQL
        // database and RefreshDatabase emptied it. So the child gets every .env key removed (false
        // unsets it) and the test database named outright; Tests\TestCase also refuses anything but
        // in-memory SQLite.
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'];
        foreach (array_keys(\Dotenv\Dotenv::parse((string) file_get_contents(base_path('.env')))) as $key) {
            $env[$key] ??= false;
        }
        $result = Process::path(base_path())->env($env)->timeout(1800)
            ->run(['php', '-d', 'memory_limit=2G', base_path('artisan'), 'test']);
        // Collision may colour its summary even without a terminal: strip the escapes first.
        $out = preg_replace('/\e\[[0-9;]*m/', '', $result->output().$result->errorOutput());
        if (preg_match('/Tests:\s+(\d+) failed/', $out, $m)) {
            $this->line("  {$m[1]} failed");

            return (int) $m[1];
        }
        if (preg_match('/Tests:\s+\d+ passed/', $out)) {
            return 0;
        }

        $this->line(substr($out, -2000));

        throw new \RuntimeException('could not read the test results (exit '.$result->exitCode().')');
    }
}
