<?php

namespace App\Console\Commands;

use App\Http\Services\GameUpdatesService;
use App\Models\Patch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The weekly spell-data check's email (2026-12-16), sent by the server once Chriso's PC has run
 * wow:weekly-spell-refresh (docs/automation.md). The PC can't send mail; the server can, and it
 * reads the changes from its own database, which its deploy has just imported.
 *
 * Every run writes storage/app/spell-refresh.json (when, what happened, the build), which the daily
 * email reads: a week with no check, because the PC was off or the task broke, shows there.
 *
 *   php artisan ops:spell-update-report --result=updated --build=12.1.7.71423
 *   php artisan ops:spell-update-report --result=none --note="SimC still has 12.1.7.71423"
 *   php artisan ops:spell-update-report --result=failed --note="tests: 14 failed, the baseline is 12"
 */
class SpellUpdateReport extends Command
{
    protected $signature = 'ops:spell-update-report
        {--result= : updated, none, skipped or failed}
        {--build= : The game build the check ended on}
        {--note= : One line on what happened}
        {--dry-run : Print the email and send nothing}
        {--to= : Send to this address instead of ADMIN_EMAIL}';

    protected $description = 'Record the weekly spell-data check and email what it changed';

    public const STATE = 'spell-refresh.json';

    public function handle(GameUpdatesService $updates): int
    {
        $result = (string) $this->option('result');
        if (! in_array($result, ['updated', 'none', 'skipped', 'failed'], true)) {
            $this->error('--result must be updated, none, skipped or failed.');

            return self::FAILURE;
        }
        $build = $this->option('build') ?: Patch::where('is_current', true)->value('build_version');
        $note = trim((string) $this->option('note'));

        if (! $this->option('dry-run')) {
            file_put_contents(storage_path('app/'.self::STATE), json_encode([
                'checkedAt' => now()->toIso8601String(), 'result' => $result, 'build' => $build, 'note' => $note,
            ], JSON_PRETTY_PRINT));
        }

        $url = rtrim((string) config('app.url'), '/').'/wow/updates';
        $latest = $result === 'updated' ? ($updates->updates(1)[0] ?? null) : null;
        [$subject, $lines] = match ($result) {
            'updated' => $this->updated($build, $latest, $url),
            'none' => ["Weekly spell check: no new game data (still {$build})", [
                "SimC's game data is still build {$build}, the one the site already has. Nothing to import this week.",
            ]],
            'skipped' => ['Weekly spell check: skipped', ["The check didn't run this week: {$note}"]],
            'failed' => ['Weekly spell check: FAILED, nothing deployed', [
                "The check stopped before deploying, so the site still has build {$build}.",
                "Why: {$note}",
                'The full output is in the PC\'s log: E:\\MindCollector\\spell-refresh\\last-run.log',
            ]],
        };
        if ($note !== '' && in_array($result, ['updated', 'none'], true)) {
            $lines[] = $note;
        }

        $text = implode("\n\n", $lines);
        $this->line($subject);
        $this->line('');
        $this->line($text);
        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $to = $this->option('to') ?: config('mail.admin_address');
        if (! $to) {
            $this->error('No ADMIN_EMAIL set and no --to given; nothing sent.');

            return self::FAILURE;
        }
        $html = '<div style="font-family:Segoe UI,Arial,sans-serif;font-size:15px;line-height:1.5;color:#1a1a1a;max-width:640px">'
            .implode('', array_map(fn ($l) => '<p>'.nl2br(e($l)).'</p>', $lines)).'</div>';
        for ($try = 1; $try <= 3; $try++) {
            try {
                Mail::send([], [], fn ($m) => $m->to($to)->subject($subject)->html($html)->text($text));
                $this->info("Sent to {$to}.");

                return self::SUCCESS;
            } catch (Throwable $e) {
                $this->warn("Send {$try} failed: ".$e->getMessage());
                if ($try < 3) {
                    sleep(app()->runningUnitTests() ? 0 : 60);
                }
            }
        }

        return self::FAILURE;
    }

    /** @return array{0: string, 1: list<string>} */
    private function updated(?string $build, ?array $latest, string $url): array
    {
        if ($latest === null) {
            return ["Weekly spell check: updated to {$build}", [
                "The site now has build {$build}. No spell a player presses changed in a way the Updates page lists.",
            ]];
        }
        $lines = [sprintf('The site now has build %s: %d %s changed, %d stronger and %d weaker.',
            $build, $latest['spells'], $latest['spells'] === 1 ? 'spell' : 'spells', $latest['buffs'], $latest['nerfs'])];
        $byClass = [];
        foreach ($latest['classes'] as $class) {
            $names = array_map(fn ($s) => $s['spell']->display_name.($s['buff'] === true ? ' (stronger)' : ($s['buff'] === false ? ' (weaker)' : '')), array_slice($class['spells'], 0, 6));
            $more = count($class['spells']) - count($names);
            $byClass[] = $class['name'].': '.implode(', ', $names).($more > 0 ? " and {$more} more" : '');
        }
        $lines[] = implode("\n", $byClass);
        $lines[] = "Every change, with the numbers: {$url}";

        return [sprintf('Weekly spell check: %s, %d %s changed', $build, $latest['spells'], $latest['spells'] === 1 ? 'spell' : 'spells'), $lines];
    }
}
