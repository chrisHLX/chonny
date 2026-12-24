using System.Diagnostics;

namespace MindCollector.Desktop;

/// <summary>
/// One pass over the player's logs: send every finished round not sent yet, tell the server the batch
/// is done, and move logs that are fully sent out of WoW's folder. The rules are the PowerShell app's
/// (tools/log-manager), which ran for weeks on real games:
///
/// - A log that changed in the last 8 seconds is being written; wait. (20 until 2026-10-19: safe to
///   shorten because a live log is read only to its last finished round, and it saves ~12s a game.)
/// - The newest log while WoW runs is read only up to the last finished round, and the batch is only
///   finished ("done", which assembles lobbies) when its last arena marker is an END: a Solo Shuffle
///   writes a START per round and one END per lobby, so that is true only between lobbies.
/// - A log is moved only when all of it is sent, WoW is not writing it, and it opens exclusively.
///   It is copied, its size checked, then the original deleted.
/// </summary>
public sealed class Syncer
{
    private static readonly TimeSpan Quiet = TimeSpan.FromSeconds(8);

    /** How often the server's measure version is asked when no log has anything new. */
    private static readonly TimeSpan VersionEvery = TimeSpan.FromHours(1);

    private DateTime _lastVersionCheck = DateTime.MinValue;

    private readonly AppSettings _settings;
    private readonly Action<string> _log;

    public Syncer(AppSettings settings, Action<string> log)
    {
        _settings = settings;
        _log = log;
    }

    public sealed record PassResult(int Sent, int Skipped, int Failed, bool CalledDone);

    /// <summary>
    /// How a pass is going (0.6.0, 2026-10-26): the first stranger's first sync sent 113 rounds over
    /// eight minutes while the window said only "Watching your WoW logs" and the list stayed empty,
    /// and the app stopped before the pages were asked for. Raised after every few rounds and after
    /// each log; PagesAsked when the server was just asked to build what has arrived.
    /// </summary>
    public sealed record SyncProgress(int LogsDone, int LogsTotal, int Sent, bool PagesAsked);

    public event Action<SyncProgress>? Progress;

    public static bool WowRunning() =>
        Process.GetProcessesByName("Wow").Length > 0 || Process.GetProcessesByName("WowT").Length > 0 || Process.GetProcessesByName("WowB").Length > 0;

    /// <param name="justEnded">
    /// A game's end was just read from the live log (LiveGame.Ended, 0.6.49): the newest log is read
    /// now, not after 8 quiet seconds. Safe for the same reason 8 was: a live log is read only to its
    /// last finished round, and that round's END is already in the file.
    /// </param>
    public async Task<PassResult> RunAsync(bool manual, CancellationToken ct, bool justEnded = false)
    {
        var key = _settings.Key;
        // Not connected yet: nothing to send to, and nothing worth saying every ten seconds.
        if (string.IsNullOrEmpty(key)) return new(0, 0, 0, false);
        if (string.IsNullOrEmpty(_settings.WowLogsDir) || !Directory.Exists(_settings.WowLogsDir))
        {
            _log("WoW's Logs folder was not found: set it in Settings.");
            return new(0, 0, 0, false);
        }

        using var api = new ApiClient(_settings.ServerUrl, key);

        if (_settings.SendSince == null)
        {
            _settings.SendSince = DateTime.Now.AddDays(-14);
            _settings.Save();
        }

        var logs = LogFiles();

        // A measure change on the server: send everything again, from every log still kept. Asked on
        // "Sync now" and once an hour (0.5.3, 2026-10-13): asking on every ten-second tick was 8,600
        // requests a day from each app. New games need no ask: the server measures what it is sent
        // at its own version, so only the re-send of old ones waits on it, by an hour at most.
        if (manual || DateTime.UtcNow - _lastVersionCheck > VersionEvery)
        {
            var version = await api.VersionAsync(ct);
            _lastVersionCheck = DateTime.UtcNow;
            if (version > _settings.ServerVersion)
            {
                if (_settings.ServerVersion > 0)
                {
                    _log($"The website now measures at version {version}: sending your kept logs again so every game is re-measured.");
                    _settings.Files.Clear();
                }
                _settings.ServerVersion = version;
                _settings.Save();
            }
        }
        var wow = WowRunning();
        var newest = logs.FirstOrDefault()?.FullName;
        int sent = 0, skipped = 0, failed = 0;
        bool lobbyFinished = false, anySent = false;
        var sentSinceDone = 0;
        var calledDone = false;

        // The logs this pass reads, decided before reading any, so progress can say "log 3 of 9".
        var todo = new List<FileInfo>();
        foreach (var f in logs)
        {
            f.Refresh();
            if (f.LastWriteTime < _settings.SendSince) continue;   // older than the first sync's two weeks
            var progress = _settings.Files.TryGetValue(f.FullName, out var p) ? p : new FileProgress();
            var unchanged = progress.SeenLength == f.Length && progress.SeenWriteTicks == f.LastWriteTimeUtc.Ticks;
            if (unchanged && progress.Offset >= f.Length) continue;
            if (!manual && unchanged) continue;
            if (!manual && !(justEnded && f.FullName == logs.FirstOrDefault()?.FullName) && DateTime.Now - f.LastWriteTime < Quiet) continue;
            todo.Add(f);
        }
        var logsDone = 0;

        foreach (var f in todo)
        {
            ct.ThrowIfCancellationRequested();
            var progress = _settings.Files.TryGetValue(f.FullName, out var p) ? p : new FileProgress();

            // The log can still grow only if it is the newest one and WoW is running.
            var live = wow && f.FullName == newest;
            var scan = RoundScanner.Scan(f.FullName, progress.Offset, closeOpenRound: !live);
            var failedHere = 0;
            if (scan.Rounds.Count > 0) _settings.LastFoundUtc = DateTime.UtcNow;   // for the check-in (Reporter)

            foreach (var round in scan.Rounds)
            {
                var result = await api.SendRoundAsync(round.Text, ct);
                if (result.Status is "stored" or "skipped" or "rejected") _settings.LastSentUtc = DateTime.UtcNow;
                switch (result.Status)
                {
                    case "stored":
                        sent++;
                        sentSinceDone++;
                        anySent = true;
                        if (todo.Count > 1 && sent % 5 == 0) Progress?.Invoke(new(logsDone, todo.Count, sent, false));
                        break;
                    case "skipped": skipped++; break;
                    // Refused for good (0.6.2): sending it again gets the same answer, so it does not
                    // hold the log back. Before this one refused round re-sent its whole log every
                    // pass, and the server measured every other round in it again each time.
                    case "rejected":
                        skipped++;
                        _log($"  A round was refused: {result.Reason ?? "no reason given"}");
                        break;
                    default:
                        failed++;
                        failedHere++;
                        _log($"  A round was not taken: {result.Reason ?? result.Status}");
                        break;
                }
            }

            // Only move past what was dealt with; a failed round is tried again next pass.
            if (failedHere == 0) progress.Offset = scan.NextOffset;
            progress.SeenLength = f.Length;
            progress.SeenWriteTicks = f.LastWriteTimeUtc.Ticks;
            _settings.Files[f.FullName] = progress;
            _settings.Save();

            if (scan.Rounds.Count > 0)
                _log($"{f.Name}: {scan.Rounds.Count} round(s) read, {sent} sent so far{(scan.OpenRound ? "; a game is still in progress" : "")}.");
            if (!live || scan.LastMarkerIsEnd) lobbyFinished = true;
            logsDone++;

            // A long catch-up asks for its pages log by log, so games appear while the rest is sent
            // and an app closed halfway has still had its pages built (the server also builds two
            // minutes after any upload, for apps older than this).
            var asked = false;
            if (sentSinceDone > 0 && !live && logsDone < todo.Count)
            {
                await api.DoneAsync(ct);
                sentSinceDone = 0;
                calledDone = asked = true;
            }
            if (todo.Count > 1 || sent > 0) Progress?.Invoke(new(logsDone, todo.Count, sent, asked));
        }

        if (anySent && lobbyFinished && sentSinceDone > 0)
        {
            var assembled = await api.DoneAsync(ct);
            calledDone = true;
            _log($"Sent {sent} round(s){(skipped > 0 ? $", {skipped} skipped (not a rated arena, or no combatant info)" : "")}. The website is building your pages{(assembled > 0 ? $" ({assembled} shuffle lobby(s) put together)" : "")}.");
        }
        else if (manual && sent == 0 && failed == 0)
        {
            _log("Nothing new to send.");
        }

        // Developer mode: the local archive between lobbies, never mid-shuffle (a part-lobby would
        // be stored and never rebuilt), and whenever WoW is closed.
        if (!string.IsNullOrEmpty(_settings.LocalSyncDir) && (lobbyFinished || !wow))
            await LocalSyncAsync(logs, ct);

        if (_settings.MoveLogs) MoveFinishedLogs(wow, newest);
        if (todo.Count > 0)
        {
            _settings.FailedRounds = failed;
            _settings.Save();
        }
        return new(sent, skipped, failed, calledDone);
    }

    // ------------------------------------------------------------------ developer mode

    /// <summary>A line from the local sync worth a balloon: a new patch, mostly ("WARNING: A new patch, 12.1.5 ...").</summary>
    public event Action<string>? Warning;

    /// <summary>
    /// The developer app's job (2026-10-25): every log with rounds sent since, read into this
    /// project's local archive (`wow:ingest-combatlog`), then the reviews and measures
    /// (`wow:sync --skip-ingest`), then the Watch pages when the app records. The same two steps the
    /// developer app ran (tools/log-manager), so the archive, the local database and the research
    /// tools stay as they were. A log is moved only once the archive has it (MoveFinishedLogs).
    /// </summary>
    internal async Task LocalSyncAsync(List<FileInfo> logs, CancellationToken ct)
    {
        var since = _settings.LocalSyncSince ?? DateTime.MinValue;
        var ingested = 0;
        foreach (var f in logs)
        {
            f.Refresh();
            if (!f.Exists || f.LastWriteTime < since) continue;
            if (!_settings.Files.TryGetValue(f.FullName, out var p) || p.Offset <= p.LocalOffset) continue;

            var target = p.Offset;
            var (ok, output) = await ArtisanAsync($"wow:ingest-combatlog \"{f.FullName}\"", ct);
            if (!ok)
            {
                _log($"Local archive: could not read {f.Name} (is Herd's MySQL running?). {LastLine(output)}");
                return;
            }
            p.LocalOffset = target;
            _settings.Save();
            ingested++;
            Warn(output);
        }
        if (ingested == 0) return;

        // Named, never guessed: two "Sync test" accounts made while checking 0.6.0 (26 Oct) left wow:sync
        // unable to choose, and every local build failed from 28 Oct to 22 Nov.
        var (synced, syncOut) = await ArtisanAsync("wow:sync --skip-ingest" + (_settings.LocalSyncUser is { } who ? $" --user={who}" : ""), ct);
        _log(synced ? $"Local archive: {ingested} log(s) read, reviews built. {LastLine(syncOut)}" : $"Local archive: building reviews failed. {LastLine(syncOut)}");
        Warn(syncOut);

        if (synced && _settings.RecordGames && _settings.LocalSyncUser is { } user)
        {
            var (watched, watchOut) = await ArtisanAsync($"wow:watch-page --user={user} --videos=\"{Recorder.VideosDir(_settings)}\"", ct);
            if (watched) _log($"Watch pages: {LastLine(watchOut)}");
        }
    }

    /// <summary>
    /// php.exe: on the PATH, or named inside Herd's php.bat, which is what Herd puts on the PATH
    /// (`"C:\Users\...\herd\bin\php83\php.exe" %*`). Starting a process finds only an .exe, so the
    /// batch file has to be read, as the developer app did (Resolve-PhpExe).
    /// </summary>
    private static string? PhpExe()
    {
        foreach (var dir in (Environment.GetEnvironmentVariable("PATH") ?? "").Split(';', StringSplitOptions.RemoveEmptyEntries))
        {
            try
            {
                var exe = Path.Combine(dir.Trim(), "php.exe");
                if (File.Exists(exe)) return exe;
                foreach (var script in new[] { "php.bat", "php.cmd" })
                {
                    var bat = Path.Combine(dir.Trim(), script);
                    if (!File.Exists(bat)) continue;
                    var m = System.Text.RegularExpressions.Regex.Match(File.ReadAllText(bat), "\"([^\"]+php\\.exe)\"");
                    if (m.Success && File.Exists(m.Groups[1].Value)) return m.Groups[1].Value;
                }
            }
            catch { /* a PATH entry that is not a folder */ }
        }
        return null;
    }

    private async Task<(bool Ok, string Output)> ArtisanAsync(string args, CancellationToken ct)
    {
        try
        {
            if (PhpExe() is not { } php) return (false, "php was not found on the PATH (Herd puts it there).");
            var psi = new ProcessStartInfo(php, $"-d memory_limit=2G artisan {args}")
            {
                WorkingDirectory = _settings.LocalSyncDir!,
                UseShellExecute = false,
                CreateNoWindow = true,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
            };
            using var proc = Process.Start(psi)!;
            var stdout = proc.StandardOutput.ReadToEndAsync(ct);
            var stderr = proc.StandardError.ReadToEndAsync(ct);
            using var timeout = CancellationTokenSource.CreateLinkedTokenSource(ct);
            timeout.CancelAfter(TimeSpan.FromMinutes(15));
            try { await proc.WaitForExitAsync(timeout.Token); }
            catch (OperationCanceledException)
            {
                try { proc.Kill(entireProcessTree: true); } catch { }
                return (false, "it ran for 15 minutes and was stopped");
            }
            var output = await stdout + await stderr;
            return (proc.ExitCode == 0, output);
        }
        catch (Exception e) when (e is not OperationCanceledException)
        {
            return (false, $"php could not be started: {e.Message}");
        }
    }

    /// <summary>The ingest's own warnings (a new patch or log version, docs/combat-log-ingest.md), as the developer app showed them.</summary>
    private void Warn(string output)
    {
        foreach (var line in output.Split('\n').Select(l => l.Trim()).Where(l => l.StartsWith("WARNING", StringComparison.Ordinal)).Distinct())
            Warning?.Invoke(line);
    }

    private static string LastLine(string output) =>
        output.Split('\n').Select(l => l.Trim()).LastOrDefault(l => l.Length > 0) ?? "";

    private List<FileInfo> LogFiles()
    {
        var files = new List<FileInfo>();
        foreach (var dir in new[] { _settings.WowLogsDir, _settings.MoveTo })
        {
            if (!string.IsNullOrEmpty(dir) && Directory.Exists(dir))
                files.AddRange(new DirectoryInfo(dir).GetFiles("WoWCombatLog*.txt"));
        }
        return files.OrderByDescending(f => f.LastWriteTimeUtc).ToList();
    }

    private void MoveFinishedLogs(bool wow, string? newest)
    {
        if (string.IsNullOrEmpty(_settings.MoveTo) || string.IsNullOrEmpty(_settings.WowLogsDir)) return;

        foreach (var f in new DirectoryInfo(_settings.WowLogsDir).GetFiles("WoWCombatLog*.txt"))
        {
            if (wow && f.FullName == newest) continue;
            if (!_settings.Files.TryGetValue(f.FullName, out var p) || p.Offset < f.Length) continue;
            // Developer mode: not before the local archive has read it.
            if (!string.IsNullOrEmpty(_settings.LocalSyncDir) && f.LastWriteTime >= (_settings.LocalSyncSince ?? DateTime.MinValue) && p.LocalOffset < p.Offset) continue;
            if (!OpensExclusively(f.FullName)) continue;

            Directory.CreateDirectory(_settings.MoveTo);
            var target = Path.Combine(_settings.MoveTo, f.Name);
            for (int n = 2; File.Exists(target); n++)
                target = Path.Combine(_settings.MoveTo, $"{Path.GetFileNameWithoutExtension(f.Name)}-{n}{f.Extension}");
            var partial = target + ".partial";

            try
            {
                File.Copy(f.FullName, partial, overwrite: true);
                if (new FileInfo(partial).Length != f.Length) throw new IOException("size mismatch after copy");
                File.Delete(f.FullName);
                File.Move(partial, target);

                var moved = new FileInfo(target);
                _settings.Files.Remove(f.FullName);
                _settings.Files[target] = new FileProgress { Offset = moved.Length, SeenLength = moved.Length, SeenWriteTicks = moved.LastWriteTimeUtc.Ticks, LocalOffset = moved.Length };
                _settings.Save();
                _log($"Moved {f.Name} ({f.Length / 1048576:N0} MB) to {_settings.MoveTo}.");
            }
            catch (Exception e)
            {
                try { if (File.Exists(partial)) File.Delete(partial); } catch { }
                _log($"Could not move {f.Name}: {e.Message}. Will try again later.");
            }
        }
    }

    private static bool OpensExclusively(string path)
    {
        try { using var fs = new FileStream(path, FileMode.Open, FileAccess.ReadWrite, FileShare.None); return true; }
        catch { return false; }
    }
}
