<?php

namespace App\Console\Commands;

use App\Http\Services\ContextLibrary;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The context check's email (docs/context.md, 2026-12-16), sent by the server once Chriso's PC has
 * run context:refresh and deployed its entries. Writes storage/app/context-refresh.json, which the
 * daily check reads.
 *
 *   php artisan ops:context-report --result=added --ids=2026-12-12-wow-forever-class-tuning-incoming-december-15
 *   php artisan ops:context-report --result=none
 */
class ContextReport extends Command
{
    protected $signature = 'ops:context-report
        {--result= : added, none, skipped or failed}
        {--ids= : The entries added, comma separated}
        {--note= : One line on what happened}
        {--dry-run : Print the email and send nothing}
        {--to= : Send to this address instead of ADMIN_EMAIL}';

    protected $description = 'Record the context check and email the Blizzard posts it added';

    public const STATE = 'context-refresh.json';

    public function handle(ContextLibrary $library): int
    {
        $result = (string) $this->option('result');
        if (! in_array($result, ['added', 'none', 'skipped', 'failed'], true)) {
            $this->error('--result must be added, none, skipped or failed.');

            return self::FAILURE;
        }
        $ids = array_values(array_filter(explode(',', (string) $this->option('ids'))));
        $note = trim((string) $this->option('note'));
        if (! $this->option('dry-run')) {
            file_put_contents(storage_path('app/'.self::STATE), json_encode([
                'checkedAt' => now()->toIso8601String(), 'result' => $result, 'added' => count($ids), 'note' => $note,
            ], JSON_PRETTY_PRINT));
        }

        $url = rtrim((string) config('app.url'), '/').'/wow/updates#blizzard';
        $entries = array_values(array_filter($library->all(), fn ($e) => in_array($e['id'], $ids, true)));
        [$subject, $lines] = match ($result) {
            'added' => [sprintf('Context check: %d new Blizzard %s', count($entries), count($entries) === 1 ? 'post' : 'posts'),
                [...array_map(fn ($e) => $this->describe($e), $entries), "On the site: {$url}"]],
            'none' => ['Context check: nothing new from Blizzard', ['No new or changed Blizzard post worth reading since the last check.']],
            'skipped' => ['Context check: skipped', ["The check didn't run: {$note}"]],
            'failed' => ['Context check: FAILED', ["Why: {$note}", 'The full output is in the PC\'s log: E:\\MindCollector\\context\\last-run.log']],
        };
        if ($note !== '' && in_array($result, ['added', 'none'], true)) {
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

    private function describe(array $e): string
    {
        $game = ['retail' => 'Retail', 'forever' => 'Forever', 'both' => 'Retail and Forever'][$e['game']] ?? $e['game'];
        $facts = count($e['facts']);
        $classes = array_values(array_unique(array_filter(array_column($e['facts'], 'class'))));

        return sprintf("%s (%s, %s, %d %s%s)\n%s\n%s", $e['title'], $game, substr($e['published'], 0, 10), $facts, $facts === 1 ? 'fact' : 'facts',
            $classes !== [] ? ': '.implode(', ', array_slice($classes, 0, 6)) : '', $e['summary'], $e['source']['url']);
    }
}
