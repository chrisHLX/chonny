<?php

namespace App\Console\Commands;

use App\Http\Controllers\AppDownloadController;
use App\Http\Controllers\TrackController;
use App\Jobs\QueueHeartbeat;
use App\Models\AppReport;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * The morning email (2026-11-23): whether the things that run on their own did run, so a failure is
 * found the next day and not weeks later. The app's local review build failed after every game from
 * 28 Oct to 22 Nov and nothing said so; this is the server's side of that lesson.
 *
 * Run by cron at 7am Sydney, the server's own clock (DEPLOY.md; docs/automation.md). Each check is
 * OK, WARN or FAIL; the email lists the ones to look at first and the subject names them. No email at
 * all means the server or its cron is down.
 *
 * 2026-11-24 (Chriso: "improve the prose and presentation"): an HTML email with a plain-text copy,
 * each line a sentence, failed jobs in words with the player they were for, uploads by player.
 *
 *   php artisan ops:daily-report --dry-run     # print it, send nothing
 */
class DailyReport extends Command
{
    protected $signature = 'ops:daily-report
        {--dry-run : Print the report and send nothing}
        {--html : Print the email\'s HTML and send nothing, to look at it in a browser}
        {--to= : Send to this address instead of ADMIN_EMAIL}
        {--wait=90 : Seconds to wait for a queue worker to answer}';

    protected $description = 'Check the jobs that run on their own and email a summary';

    /** What a status is called in the email. */
    private const LABEL = ['FAIL' => 'Failed', 'WARN' => 'Look', 'OK' => 'OK'];

    private const COLOUR = ['FAIL' => '#C0392B', 'WARN' => '#B7791F', 'OK' => '#2F855A'];

    /** Background jobs, in words, for the failed-jobs line. {player} is filled when the job has one. */
    private const JOBS = [
        'BuildCoachPages' => 'building the game pages for {player}',
        'RefreshPopulationNorms' => 'rebuilding the population norms',
        'FetchPlayerExperience' => "looking up players' rating history",
        'SyncBattlenetCharacter' => 'syncing a Battle.net character',
        'QueueHeartbeat' => "this email's own test job",
    ];

    /** @var list<array{name: string, status: string, text: string, items: list<string>}> */
    private array $checks = [];

    /** @var list<array{0: string, 1: string}> label, value */
    private array $notes = [];

    public function handle(): int
    {
        $names = ['site' => 'Website', 'queue' => 'Queue workers', 'failedJobs' => 'Failed jobs', 'leaderboards' => 'Leaderboards',
            'errors' => 'Errors logged', 'disk' => 'Disk space', 'certificate' => 'HTTPS certificate', 'spellData' => 'Spell data', 'contextCheck' => 'Context', 'desktopApp' => 'Desktop app', 'ideas' => 'Ideas from players'];
        foreach ($names as $check => $name) {
            try {
                $this->{$check}();
            } catch (Throwable $e) {
                $this->add($name, 'WARN', 'The check itself broke: '.Str::limit($this->clean($e->getMessage()), 200));
            }
        }
        try {
            $this->activity();
        } catch (Throwable $e) {
            $this->notes[] = ['Activity', 'could not be read: '.Str::limit($this->clean($e->getMessage()), 120)];
        }

        // The ones to look at first, failures before warnings; the order otherwise kept.
        $rank = ['FAIL' => 0, 'WARN' => 1, 'OK' => 2];
        $this->checks = collect($this->checks)->sortBy(fn ($c, $i) => $rank[$c['status']] * 100 + $i)->values()->all();

        $problems = collect($this->checks)->where('status', '!=', 'OK');
        $subject = $problems->isEmpty()
            ? 'MindCollector daily check: all clear'
            : 'MindCollector daily check: '.$problems->count().' to look at ('.$problems->pluck('name')->implode(', ').')';
        $text = $this->text($problems->count());

        if ($this->option('html')) {
            $this->getOutput()->write($this->html($problems->count()), false, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $this->line($subject);
        $this->line('');
        foreach (explode("\n", $text) as $line) {
            $this->line($line);
        }

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $to = $this->option('to') ?: config('mail.admin_address');
        if (! $to) {
            $this->error('No ADMIN_EMAIL set and no --to given; nothing sent.');

            return self::FAILURE;
        }

        $html = $this->html($problems->count());

        // The mail host has refused a send now and then ("451 queue file write error", 17 times
        // since June), so a failed send is tried again before giving up.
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

    /** @param  list<string>  $items */
    private function add(string $name, string $status, string $text, array $items = []): void
    {
        $this->checks[] = ['name' => $name, 'status' => $status, 'text' => $text, 'items' => $items];
    }

    /** The home page answers, as a visitor sees it. */
    private function site(): void
    {
        $url = rtrim(config('app.url'), '/').'/';
        $started = microtime(true);
        $res = Http::timeout(20)->get($url);
        $seconds = microtime(true) - $started;
        if (! $res->ok()) {
            $this->add('Website', 'FAIL', sprintf('The home page answered with error %d after %.1fs.', $res->status(), $seconds));
        } else {
            $this->add('Website', $seconds > 5 ? 'WARN' : 'OK', sprintf('The home page loaded in %.1fs%s.', $seconds, $seconds > 5 ? ', which is slow' : ''));
        }
    }

    /** A worker takes a job: one is queued and must write its token back. */
    private function queue(): void
    {
        $waiting = 0;
        foreach (['cards', 'default'] as $name) {
            $waiting += Queue::size($name);
        }
        $queued = $waiting === 0 ? 'nothing waiting' : "{$waiting} ".Str::plural('job', $waiting).' waiting';
        $token = Str::random(16);
        Cache::forget(QueueHeartbeat::KEY);
        QueueHeartbeat::dispatch($token)->onQueue('default');

        $wait = (int) $this->option('wait');
        $deadline = microtime(true) + $wait;
        do {
            if (Cache::get(QueueHeartbeat::KEY) === $token) {
                $this->add('Queue workers', 'OK', "Running: a test job went through, {$queued}.");

                return;
            }
            usleep(500000);
        } while (microtime(true) < $deadline);

        $this->add('Queue workers', 'FAIL', "A test job didn't run within {$wait}s, so the workers are stopped or far behind ({$queued}). Uploaded games won't be measured until they're back.",
            ['On the server: supervisorctl status']);
    }

    /** Jobs that gave up in the last day, in words, with the player each was for. */
    private function failedJobs(): void
    {
        $rows = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->get(['payload', 'exception']);
        if ($rows->isEmpty()) {
            $this->add('Failed jobs', 'OK', 'No background job gave up in the last 24 hours.');

            return;
        }
        $players = [];
        $kinds = $rows->map(function ($r) use (&$players) {
            $payload = json_decode($r->payload, true) ?: [];
            $job = class_basename($payload['displayName'] ?? '?');
            $player = 'a player';
            if (preg_match('/"userId";i:(\d+)/', $payload['data']['command'] ?? '', $m)) {
                $players[$m[1]] ??= DB::table('users')->where('id', $m[1])->value('name') ?? "user #{$m[1]}";
                $player = $players[$m[1]].' (#'.$m[1].')';
            }
            $what = str_replace('{player}', $player, self::JOBS[$job] ?? $job);

            return $what.': '.$this->why((string) $r->exception);
        })->countBy()->sortDesc();

        $this->add('Failed jobs', 'WARN', $rows->count().' background '.Str::plural('job', $rows->count()).' gave up in the last 24 hours.',
            [...$kinds->take(5)->map(fn ($n, $k) => ($n > 1 ? "{$n}× " : '').Str::ucfirst($k))->values()->all(), 'On the server: php artisan queue:failed']);
    }

    /** Why a job failed, in a few words where the reason is a known one. */
    private function why(string $exception): string
    {
        $first = strtok($exception, "\n") ?: '';
        if (str_contains($first, 'TimeoutExceeded') || str_contains($first, 'has timed out')) {
            return 'ran out of time';
        }
        if (str_contains($first, 'MaxAttemptsExceeded')) {
            return 'tried too many times';
        }

        return Str::limit($this->clean(preg_replace('/ in \/\S+:\d+$/', '', $first)), 140);
    }

    /** The 6pm (Sydney) cron pulled both regions' leaderboards. */
    private function leaderboards(): void
    {
        $last = DB::table('pvp_leaderboard_entries')->select('region', DB::raw('max(seen_at) as seen'))->groupBy('region')->pluck('seen', 'region');
        $stale = [];
        $parts = [];
        foreach (['us', 'eu'] as $region) {
            $seen = isset($last[$region]) ? Carbon::parse($last[$region]) : null;
            $parts[strtoupper($region)] = $seen ? $seen->diffForHumans() : 'never';
            if (! $seen || $seen->lt(now()->subHours(26))) {
                $stale[] = strtoupper($region);
            }
        }
        if (! $stale) {
            $when = count(array_unique($parts)) === 1 ? 'US and EU were both pulled '.reset($parts) : 'US was pulled '.$parts['US'].', EU '.$parts['EU'];
            $this->add('Leaderboards', 'OK', $when.'.');

            return;
        }
        $when = collect($parts)->only($stale)->map(fn ($ago, $r) => $ago === 'never' ? "{$r} has never been pulled" : "{$r} was last pulled {$ago}");
        $this->add('Leaderboards', 'FAIL', Str::ucfirst($when->implode(' and ')).', so the 6pm pull didn\'t run or failed.',
            ['The pull\'s log: storage/logs/leaderboards.log']);
    }

    /**
     * The weekly spell-data check (wow:weekly-spell-refresh on Chriso's PC, then ops:spell-update-report
     * here): when it last ran and what it found. A warning with no result recorded at all, and for a
     * skip as well as a failure (2026-12-27): it was quiet until the first result, and the first run
     * (23 Dec) was stopped midway, so a week of no spell updates showed nothing; and a skip (the repo
     * on the PC not clean) leaves the spell data as stale as a failure does.
     */
    private function spellData(): void
    {
        $this->weeklyCheck('Spell data', 'weekly spell check', SpellUpdateReport::STATE, 'spell-refresh', fn (array $state) => match ($state['result'] ?? null) {
            'updated' => 'updated the site to build '.($state['build'] ?? '?'),
            'none' => 'found no new game data (build '.($state['build'] ?? '?').')',
            'skipped' => 'was skipped: '.($state['note'] ?? ''),
            'failed' => 'failed: '.($state['note'] ?? ''),
            default => 'left no result',
        });
    }

    /**
     * One of the PC's Task Scheduler checks, from the state file its server report writes: WARN when
     * none is recorded, when the last is over 8 days old, or when it failed or was skipped.
     */
    private function weeklyCheck(string $label, string $name, string $stateFile, string $logDir, \Closure $what): void
    {
        $log = 'The PC\'s log: E:\\MindCollector\\'.$logDir.'\\last-run.log';
        $path = storage_path('app/'.$stateFile);
        if (! is_file($path)) {
            $this->add($label, 'WARN', "No {$name} has been recorded on the server yet. It runs from Task Scheduler on Chriso's PC and reports here only when it finishes, so it hasn't finished a run.", [$log]);

            return;
        }
        $state = json_decode((string) file_get_contents($path), true) ?: [];
        $at = isset($state['checkedAt']) ? Carbon::parse($state['checkedAt']) : null;
        $text = $what($state);
        if (! $at || $at->lt(now()->subDays(8))) {
            $this->add($label, 'WARN', 'The '.$name.' last ran '.($at ? $at->diffForHumans() : 'never').' and '.$text.'. It runs from Task Scheduler on Chriso\'s PC, so the PC may have been off.', [$log]);

            return;
        }
        $this->add($label, in_array($state['result'] ?? '', ['failed', 'skipped'], true) ? 'WARN' : 'OK', 'The '.$name.' ran '.$at->diffForHumans().' and '.$text.'.');
    }

    /**
     * The context check (context:refresh on Chriso's PC every 3-4 days, then ops:context-report
     * here; docs/context.md). Warns as the spell check does (weeklyCheck, 2026-12-27): it was quiet
     * until the first result and called a skip OK, and it skipped all week on a repo left unclean.
     */
    private function contextCheck(): void
    {
        $this->weeklyCheck('Context', 'context check', ContextReport::STATE, 'context', fn (array $state) => match ($state['result'] ?? null) {
            'added' => 'added '.($state['added'] ?? 0).' Blizzard '.Str::plural('post', (int) ($state['added'] ?? 0)),
            'none' => 'found nothing new from Blizzard',
            'skipped' => 'was skipped: '.($state['note'] ?? ''),
            'failed' => 'failed: '.($state['note'] ?? ''),
            default => 'left no result',
        });
    }

    /** Errors in laravel.log over the last day, the commonest first. */
    private function errors(): void
    {
        $path = storage_path('logs/laravel.log');
        if (! is_file($path)) {
            $this->add('Errors logged', 'OK', 'No errors in the last 24 hours (no log file).');

            return;
        }
        // The log grows for months: only its end is read.
        $handle = fopen($path, 'r');
        $size = filesize($path);
        fseek($handle, max(0, $size - 8 * 1048576));
        $tail = stream_get_contents($handle);
        fclose($handle);

        $since = now()->subDay()->format('Y-m-d H:i:s');
        preg_match_all('/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/m', $tail, $m, PREG_SET_ORDER);
        $recent = collect($m)->filter(fn ($x) => $x[1] >= $since)
            ->map(fn ($x) => Str::limit($this->clean(preg_replace('/ \{"exception".*$/', '', $x[3])), 120));
        if ($recent->isEmpty()) {
            $this->add('Errors logged', 'OK', 'No errors in the last 24 hours.');

            return;
        }
        $top = $recent->countBy()->sortDesc()->take(3)->map(fn ($n, $msg) => ($n > 1 ? "{$n}× " : '').$msg)->values()->all();
        $this->add('Errors logged', $recent->count() >= 20 ? 'WARN' : 'OK',
            $recent->count().' '.Str::plural('error', $recent->count()).' in the last 24 hours. The commonest:', $top);
    }

    /**
     * What the players' apps reported about themselves (app 0.6.50, 2026-12-24; app_reports): the
     * last day's problems and crashes, and from each app's newest check-in in the last week, games
     * found in the log but not sent, rounds waiting to send, and an app behind the newest version.
     * An app that has not checked in is not a problem: the player may not have played. Network
     * failures on the player's side ("No such host", a timeout) are listed but do not ask for a look.
     * Also removes reports older than AppReport::KEEP_DAYS. Quiet until the first report arrives.
     */
    private function desktopApp(): void
    {
        AppReport::where('created_at', '<', now()->subDays(AppReport::KEEP_DAYS))->delete();
        if (! AppReport::exists()) {
            return;
        }

        $since = now()->subDay();
        $name = fn (AppReport $r) => ($r->user?->name ?: 'unnamed').($r->app_version ? ' ('.$r->app_version.')' : '');
        $problems = AppReport::with('user:id,name')->whereIn('kind', ['error', 'crash'])->where('created_at', '>=', $since)->get();
        $network = fn (string $m) => (bool) preg_match('/no such host|timed out|timeout|could not reach|connection|network|ssl|an error occurred while sending|name or service not known|nodename|actively refused/i', $m);

        $items = [];
        $look = false;
        foreach ($problems->groupBy(fn ($r) => $r->kind.'|'.$r->user_id.'|'.$r->message)->sortByDesc(fn ($g) => ($g->first()->kind === 'crash' ? 1000000 : 0) + $g->sum('count')) as $group) {
            $r = $group->first();
            $n = (int) $group->sum('count');
            $crash = $r->kind === 'crash';
            $look = $look || $crash || ! $network((string) $r->message);
            $items[] = ($crash ? 'Crash: ' : '').$name($r).': '.Str::limit($this->clean((string) $r->message), 160).($n > 1 ? " ({$n}×)" : '');
        }
        $shown = array_slice($items, 0, 10);
        if (count($items) > 10) {
            $shown[] = (count($items) - 10).' more kinds of problem.';
        }

        $newest = AppDownloadController::servedVersion();
        $checkins = AppReport::with('user:id,name')->where('kind', 'checkin')->where('created_at', '>=', now()->subDays(7))
            ->orderByDesc('created_at')->get()->unique('user_id');
        foreach ($checkins as $c) {
            $d = $c->data ?? [];
            $found = isset($d['lastFound']) ? Carbon::parse($d['lastFound'], 'UTC') : null;
            $sent = isset($d['lastSent']) ? Carbon::parse($d['lastSent'], 'UTC') : null;
            if ($found && (! $sent || $found->gt($sent->copy()->addHour()))) {
                $look = true;
                $shown[] = $name($c).': found a game in the log '.$found->diffForHumans().' but '.($sent ? 'last sent one '.$sent->diffForHumans() : 'has never sent one').'.';
            }
            if (($d['failedRounds'] ?? 0) > 0) {
                $look = true;
                $shown[] = $name($c).': '.$this->counted((int) $d['failedRounds'], 'round').' could not be sent, checked in '.$c->created_at->diffForHumans().'.';
            }
            if (($d['logsFolder'] ?? null) === false) {
                $shown[] = $name($c).': the app has not found WoW\'s Logs folder.';
            }
            if ($newest && $c->app_version && version_compare($c->app_version, $newest, '<')) {
                $shown[] = $name($c).' is on '.$c->app_version.', not '.$newest.' (it updates when WoW is closed).';
            }
        }

        // Which games people have on in the app, from the check-ins of 0.8.0 and later.
        $on = $checkins->flatMap(fn ($c) => $c->data['games'] ?? [])->countBy()->sortDesc();
        if ($on->isNotEmpty()) {
            $shown[] = 'Games on this week: '.$on->map(fn ($n, $id) => (config("platform.games.{$id}.short") ?? $id).' '.$n)->implode(', ').'.';
        }

        $day = $checkins->where('created_at', '>=', $since);
        $summary = ($problems->isEmpty() ? 'No problems reported in the last 24 hours. ' : $this->counted((int) $problems->sum('count'), 'problem').' reported in the last 24 hours. ')
            .($day->isEmpty() ? 'No app checked in today' : $this->counted($day->count(), 'app').' checked in today: '.$this->names($day->map($name)))
            .'.';
        $this->add('Desktop app', $look ? 'WARN' : 'OK', $summary, $shown);
    }

    /** Room left on the disk. */
    private function disk(): void
    {
        if (app()->runningUnitTests()) {
            return; // the test machine's disk is not the server's
        }
        $free = disk_free_space(base_path());
        $total = disk_total_space(base_path());
        $pct = $free / $total * 100;
        $status = $pct < 5 ? 'FAIL' : ($pct < 15 ? 'WARN' : 'OK');
        $this->add('Disk space', $status, sprintf('%.0f GB free of %.0f GB (%.0f%%)%s.', $free / 1e9, $total / 1e9, $pct,
            $status === 'OK' ? '' : ', time to clear old installers and logs'));
    }

    /** The HTTPS certificate is renewing (certbot): days until it runs out. */
    private function certificate(): void
    {
        $host = parse_url(config('app.url'), PHP_URL_HOST);
        if (parse_url(config('app.url'), PHP_URL_SCHEME) !== 'https' || ! $host) {
            return; // local and tests: nothing to check
        }
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $socket = stream_socket_client("ssl://{$host}:443", $errno, $error, 15, STREAM_CLIENT_CONNECT, $context);
        if (! $socket) {
            $this->add('HTTPS certificate', 'WARN', "Couldn't connect to read it: {$error}");

            return;
        }
        $cert = openssl_x509_parse(stream_context_get_params($socket)['options']['ssl']['peer_certificate']);
        fclose($socket);
        $days = (int) floor(($cert['validTo_time_t'] - time()) / 86400);
        $status = $days < 3 ? 'FAIL' : ($days < 14 ? 'WARN' : 'OK');
        $this->add('HTTPS certificate', $status, $status === 'OK'
            ? "{$days} days left. It renews itself at 30."
            : "Only {$days} days left, and it should have renewed itself at 30.", $status === 'OK' ? [] : ['On the server: certbot renew --dry-run']);
    }

    /**
     * What players asked for (2027-01-02): ideas written in the app's note box or on a game's page (arena_notes, kind
     * "idea"), and the site's feedback form. Quiet on a day with none. Their words, shown as text and acted on by nobody
     * but the reader.
     */
    private function ideas(): void
    {
        $since = now()->subDay();
        $rows = DB::table('arena_notes')->where('arena_notes.kind', 'idea')->where('arena_notes.created_at', '>=', $since)
            ->leftJoin('users', 'users.id', '=', 'arena_notes.user_id')->orderBy('arena_notes.id')->get(['users.name', 'arena_notes.body'])
            ->map(fn ($n) => [$n->name, $n->body])
            ->concat(DB::table('feedback')->where('feedback.created_at', '>=', $since)
                ->leftJoin('users', 'users.id', '=', 'feedback.user_id')->orderBy('feedback.id')->get(['users.name', 'feedback.category', 'feedback.message'])
                ->map(fn ($f) => [$f->name, $f->category.': '.$f->message]));
        if ($rows->isEmpty()) {
            return;
        }
        $this->add('Ideas from players', 'OK', $this->counted($rows->count(), 'idea').' in the last 24 hours.',
            $rows->take(20)->map(fn ($r) => ($r[0] ?: 'Someone').': '.Str::limit($this->clean((string) $r[1]), 600))->all());
    }

    /** What came in, for the feel of the day; never a pass or fail. */
    private function activity(): void
    {
        $since = now()->subDay();

        $joined = DB::table('users')->where('created_at', '>=', $since)->orderBy('id')->pluck('name');
        $this->notes[] = ['New accounts', $joined->count().($joined->isEmpty() ? '' : ' ('.$this->names($joined).')')];

        $rounds = DB::table('arena_rounds')->where('arena_rounds.created_at', '>=', $since)
            ->leftJoin('users', 'users.id', '=', 'arena_rounds.user_id')
            ->select('users.name', DB::raw('count(*) as n'))->groupBy('arena_rounds.user_id', 'users.name')->orderByDesc('n')->get();
        $this->notes[] = ['Arena rounds uploaded', $this->byPlayer($rounds)];

        $scans = DB::table('forever_scans')->where('forever_scans.created_at', '>=', $since)
            ->leftJoin('users', 'users.id', '=', 'forever_scans.user_id')
            ->select('users.name', DB::raw('count(*) as n'))->groupBy('forever_scans.user_id', 'users.name')->orderByDesc('n')->get();
        $this->notes[] = ['Forever auction scans', $this->byPlayer($scans)];

        $this->cards();

        $deployed = storage_path('app/deployed-commit.txt');
        if (is_file($deployed)) {
            $this->notes[] = ['Last deploy', Carbon::createFromTimestamp(filemtime($deployed))->diffForHumans()
                .' ('.Str::limit(trim((string) file_get_contents($deployed)), 7, '').')'];
        }
    }

    /**
     * What players look at on their game cards (2026-12-02, Chriso: "set up in our failed jobs daily
     * email something that shows what tabs the players look at"). The card says when it's opened,
     * which tab is pressed and when the timeline is opened (TrackController::card): by player for the
     * day, and the tabs over the week, since a day is a handful of presses. Bots left out.
     */
    private function cards(): void
    {
        $read = fn ($since) => DB::table('page_view_events')
            ->whereIn('page', ['card_open', 'card_tab', 'card_timeline'])
            ->where('page_view_events.created_at', '>=', $since)
            ->where(fn ($q) => $q->where('is_bot', false)->orWhereNull('is_bot'))
            ->leftJoin('users', 'users.id', '=', 'page_view_events.user_id')
            ->select('page_view_events.user_id', 'users.name', 'page', 'slot', DB::raw('count(*) as n'))
            ->groupBy('page_view_events.user_id', 'users.name', 'page', 'slot')->get();
        $tabs = fn ($rows) => $rows->where('page', 'card_tab')->groupBy('slot')->map->sum('n')
            // The most pressed first; a tie in the card's own order.
            ->sortBy(fn ($n, $slot) => sprintf('%06d-%02d', 999999 - $n, (int) array_search($slot, array_keys(TrackController::CARD_TABS))))
            ->map(fn ($n, $slot) => (TrackController::CARD_TABS[$slot] ?? $slot).' '.$n)->implode(', ');

        $day = $read(now()->subDay());
        $players = $day->groupBy('user_id')->map(function ($rows) use ($tabs) {
            $opened = (int) $rows->where('page', 'card_open')->sum('n');
            $timelines = (int) $rows->where('page', 'card_timeline')->sum('n');
            $pressed = $tabs($rows);

            return ($rows->first()->name ?: 'unnamed').': '.$opened.' opened'
                .($pressed !== '' ? '; tabs '.$pressed : '; no tab pressed')
                .($timelines ? '; '.$this->counted($timelines, 'timeline') : '');
        })->values();
        $this->notes[] = ['Game cards', $players->isEmpty() ? 'none opened' : $players->implode(' · ')];

        $week = $read(now()->subDays(7));
        if ($week->isNotEmpty()) {
            $pressed = $tabs($week);
            $this->notes[] = ['Card tabs, last 7 days', ($pressed !== '' ? $pressed : 'none pressed')
                .' ('.$this->counted((int) $week->where('page', 'card_open')->sum('n'), 'card').' opened, '.$this->counted((int) $week->where('page', 'card_timeline')->sum('n'), 'timeline').')'];
        }
    }

    /**
     * "1 card", "3 timelines". Not Str::plural(..., true): that formats the count with
     * Number::format, which needs PHP's intl extension, and production has none (2026-12-10: the
     * email's Activity section stopped at "Card tabs" and dropped the rest from 2 to 10 Dec).
     */
    private function counted(int $n, string $word): string
    {
        return $n.' '.Str::plural($word, $n);
    }

    /** "9, all from Muroto" or "12: Muroto 9, Sean 3". */
    private function byPlayer(Collection $rows): string
    {
        $total = (int) $rows->sum('n');

        return match (true) {
            $total === 0 => '0',
            $rows->count() === 1 => $total.', all from '.($rows->first()->name ?: 'unnamed'),
            default => $total.': '.$this->names($rows->map(fn ($r) => ($r->name ?: 'unnamed').' '.$r->n)),
        };
    }

    /** A short list of names: the first five, then how many more. */
    private function names(iterable $names): string
    {
        $all = collect($names)->map(fn ($n) => $n ?: 'unnamed')->values();

        return $all->take(5)->implode(', ').($all->count() > 5 ? ' and '.($all->count() - 5).' more' : '');
    }

    private function headline(int $problems): string
    {
        return $problems === 0
            ? 'Everything that runs on its own ran. All '.count($this->checks).' checks passed.'
            : $problems.' of '.count($this->checks).' checks '.($problems === 1 ? 'needs' : 'need').' a look. '
                .($problems === 1 ? 'It is' : 'They are').' listed first.';
    }

    private const FOOTER = [
        "Not checked here: backups (none are automated), and players' apps older than 0.6.50 or with reporting turned off in Settings.",
        "If this email doesn't arrive one morning, the server or its schedule is down.",
    ];

    private function text(int $problems): string
    {
        $lines = [$this->headline($problems), ''];
        foreach ($this->checks as $c) {
            $lines[] = str_pad(self::LABEL[$c['status']], 7).$c['name'].': '.$c['text'];
            foreach ($c['items'] as $item) {
                $lines[] = '         - '.$item;
            }
        }
        $lines[] = '';
        $lines[] = 'In the last 24 hours';
        foreach ($this->notes as [$label, $value]) {
            $lines[] = '  '.$label.': '.$value;
        }
        $lines[] = '';
        array_push($lines, ...self::FOOTER);

        return implode("\n", $lines);
    }

    /** Inline styles only: mail clients drop style sheets. */
    private function html(int $problems): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $date = now('Australia/Sydney')->format('l j F');

        $rows = '';
        foreach ($this->checks as $c) {
            $colour = self::COLOUR[$c['status']];
            $items = '';
            foreach ($c['items'] as $item) {
                $code = str_starts_with($item, 'On the server: ') || str_starts_with($item, 'The pull');
                $items .= '<div style="margin-top:4px;font-size:13px;color:#555;">'
                    .($code ? $e(Str::before($item, ': ')).': <code style="font-family:Consolas,monospace;background:#f3f3f3;padding:1px 4px;border-radius:3px;">'.$e(Str::after($item, ': ')).'</code>' : '&bull; '.$e($item))
                    .'</div>';
            }
            $rows .= '<tr>'
                .'<td style="padding:10px 12px 10px 0;vertical-align:top;width:64px;">'
                .'<span style="display:inline-block;min-width:44px;text-align:center;padding:2px 8px;border-radius:10px;font-size:12px;font-weight:600;color:#fff;background:'.$colour.';">'.self::LABEL[$c['status']].'</span></td>'
                .'<td style="padding:10px 0;vertical-align:top;border-bottom:1px solid #eee;">'
                .'<div style="font-weight:600;color:#111;">'.$e($c['name']).'</div>'
                .'<div style="color:#333;margin-top:2px;">'.$e($c['text']).'</div>'.$items
                .'</td></tr>';
        }

        $notes = '';
        foreach ($this->notes as [$label, $value]) {
            $notes .= '<tr><td style="padding:4px 16px 4px 0;color:#666;vertical-align:top;white-space:nowrap;">'.$e($label).'</td>'
                .'<td style="padding:4px 0;color:#111;">'.$e($value).'</td></tr>';
        }

        $banner = $problems === 0 ? self::COLOUR['OK'] : self::COLOUR[collect($this->checks)->contains('status', 'FAIL') ? 'FAIL' : 'WARN'];

        return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f5f5f5;">'
            .'<div style="max-width:600px;margin:0 auto;padding:24px 16px;font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.45;">'
            .'<div style="background:#fff;border-radius:8px;overflow:hidden;border:1px solid #e5e5e5;">'
            .'<div style="height:4px;background:'.$banner.';"></div>'
            .'<div style="padding:20px 24px;">'
            .'<div style="font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:#B8860B;font-weight:600;">MindCollector daily check</div>'
            .'<div style="font-size:13px;color:#888;margin-top:2px;">'.$e($date).'</div>'
            .'<p style="font-size:17px;color:#111;margin:14px 0 8px;">'.$e($this->headline($problems)).'</p>'
            .'<table role="presentation" style="width:100%;border-collapse:collapse;">'.$rows.'</table>'
            .'<h3 style="font-size:14px;margin:22px 0 6px;color:#111;">In the last 24 hours</h3>'
            .'<table role="presentation" style="border-collapse:collapse;font-size:14px;">'.$notes.'</table>'
            .'</div></div>'
            .'<p style="font-size:12px;color:#888;margin:14px 4px 0;">'.implode('<br>', array_map($e, self::FOOTER)).'</p>'
            .'</div></body></html>';
    }

    /** API keys appear in some logged URLs (Gemini's ?key=): never mailed. */
    private function clean(string $text): string
    {
        return preg_replace('/([?&](?:key|api_key|token|access_token)=)[^&\s"]+/i', '$1[hidden]', $text);
    }
}
