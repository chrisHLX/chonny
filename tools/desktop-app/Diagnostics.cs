using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;

namespace MindCollector.Desktop;

/// <summary>
/// Switches that run without the window and write what they found to a text file in the app's
/// data folder (MINDCOLLECTOR_DATA, or %APPDATA%\MindCollector Desktop):
///
///   MindCollector.exe --check-log "path\to\WoWCombatLog-....txt"
///       Lists every arena round the app would send from that log: when it starts, its bracket and
///       its size. Sends nothing. What a tester runs when "my games did not show up".
///
///   MindCollector.exe --install-addon --logs FOLDER [--replace] [--forever]
///       Installs or updates the arena-log addon for that WoW Logs folder, as the app does at start;
///       with --forever, WoW Forever's addon (FOLDER is then ...\_forever_\Logs).
///
///   MindCollector.exe --sync-once --server URL --key KEY --logs FOLDER [--move FOLDER]
///       One sync pass with these settings, as the window's timer would run it. For checking a
///       build end to end against a test server.
///
///   MindCollector.exe --check-recorder LOG [LOG...]
///       Replays logs through the recorder's rules and lists where each video would start and stop
///       and where each round would fall in it. Records nothing.
///
///   MindCollector.exe --obs-test [SECONDS]
///       Finds OBS, opens it, connects, and says what it records. With SECONDS, records that long
///       into the videos folder exactly as a game would be (timing file included).
///
///   MindCollector.exe --check-forever LOG
///       Replays a WoW Forever log and lists every PvP fight the app would save. Records nothing.
///
///   MindCollector.exe --replay-test [SECONDS]
///       Starts OBS's replay buffer, waits, saves one clip as a Forever fight would be, and stops.
/// </summary>
internal static class Diagnostics
{
    public static int CheckLog(string path)
    {
        var report = new StringBuilder();
        try
        {
            var scan = RoundScanner.Scan(path, 0, closeOpenRound: true);
            report.AppendLine($"{Path.GetFileName(path)}: {scan.Rounds.Count} round(s)");
            foreach (var r in scan.Rounds)
            {
                var first = r.Text.AsSpan(0, r.Text.IndexOf('\n') is var i && i > 0 ? i : r.Text.Length).ToString();
                var stamp = first.Split("  ")[0];
                var bracket = first.Split(',').ElementAtOrDefault(3) ?? "?";
                var lines = r.Text.Count(c => c == '\n') + 1;
                var ended = r.Text.Contains("ARENA_MATCH_END,") ? "" : "  (closed by the next round's start)";
                report.AppendLine($"  {stamp,-26} {bracket,-20} {lines,7} lines  {Encoding.UTF8.GetByteCount(r.Text) / 1024,6} KB{ended}");
            }
            Write("check-log.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("check-log.txt", report + $"Error: {e.Message}");
            return 1;
        }
    }

    public static int SyncOnce(string[] args)
    {
        string? Arg(string name) => Array.IndexOf(args, name) is var i && i >= 0 && i + 1 < args.Length ? args[i + 1] : null;
        var log = new StringBuilder();

        var settings = AppSettings.Load();
        settings.ServerUrl = Arg("--server") ?? settings.ServerUrl;
        if (Arg("--key") is { } key) settings.Key = key;
        settings.WowLogsDir = Arg("--logs") ?? settings.WowLogsDir;
        if (Arg("--move") is { } move) settings.MoveTo = move;
        settings.Save();

        try
        {
            var syncer = new Syncer(settings, line => log.AppendLine(line));
            syncer.Progress += p => log.AppendLine($"  progress: log {p.LogsDone} of {p.LogsTotal}, {p.Sent} sent{(p.PagesAsked ? ", pages asked for" : "")}");
            var result = syncer.RunAsync(manual: true, CancellationToken.None).GetAwaiter().GetResult();
            log.AppendLine($"Result: sent {result.Sent}, skipped {result.Skipped}, failed {result.Failed}, done called: {result.CalledDone}");
            Write("sync-once.txt", log.ToString());
            return result.Failed > 0 ? 2 : 0;
        }
        catch (Exception e)
        {
            Write("sync-once.txt", log + $"Error: {e.GetType().Name}: {e.Message}");
            return 1;
        }
    }

    /// <summary>
    /// `--report-once --server URL --key KEY` (0.6.50): what Reporter sends, straight away: three Activity
    /// lines (two of them problems, one twice, one with a path under the Windows user's folder), a
    /// crash, and the check-in. Run with MINDCOLLECTOR_DATA set. report-once.txt says what was kept and
    /// whether the website took it.
    /// </summary>
    public static int ReportOnce(string[] args)
    {
        string? Arg(string name) => Array.IndexOf(args, name) is var i && i >= 0 && i + 1 < args.Length ? args[i + 1] : null;
        var log = new StringBuilder();
        var settings = AppSettings.Load();
        settings.ServerUrl = Arg("--server") ?? settings.ServerUrl;
        if (Arg("--key") is { } key) settings.Key = key;
        settings.ReportProblems = true;
        settings.Save();
        try
        {
            var reporter = new Reporter(settings);
            var home = Environment.GetFolderPath(Environment.SpecialFolder.UserProfile);
            foreach (var line in new[] { "Sent 3 round(s). The website is building your pages.", $"Could not move WoWCombatLog-1.txt into {home}\\Videos: in use", $"Could not move WoWCombatLog-1.txt into {home}\\Videos: in use", "Error: No such host is known. (mindcollector.com:443)" })
            {
                var problem = Reporter.IsProblem(line);
                log.AppendLine($"{(problem ? "problem" : "not one")}: {line}");
                reporter.Note(line);
            }
            try { throw new InvalidOperationException("a test crash from --report-once"); }
            catch (Exception e) { Reporter.WriteCrash(e); }
            var taken = reporter.TickAsync(CancellationToken.None, now: true).GetAwaiter().GetResult();
            log.AppendLine(taken ? "The website took the report." : "Not taken: kept for the next try.");
            Write("report-once.txt", log.ToString());
            return taken ? 0 : 2;
        }
        catch (Exception e)
        {
            Write("report-once.txt", log + $"Error: {e.GetType().Name}: {e.Message}");
            return 1;
        }
    }

    /// <summary>`--install-addon --logs FOLDER [--replace]`: what the app does at start, reported to install-addon.txt.</summary>
    public static int InstallAddon(string logsDir, bool replace, bool forever = false, bool observer = false)
    {
        try
        {
            var outcome = AddonInstaller.Ensure(observer ? AddonInstaller.Observer : forever ? AddonInstaller.Forever : AddonInstaller.Arena, logsDir, replace);
            Write("install-addon.txt", $"{outcome.State}: {outcome.Message}{Environment.NewLine}{outcome.Folder}");
            return outcome.State is AddonInstaller.State.NoWow or AddonInstaller.State.DifferentCopy ? 2 : 0;
        }
        catch (Exception e)
        {
            Write("install-addon.txt", $"Error: {e.Message}");
            return 1;
        }
    }

    /// <summary>
    /// `--check-recorder LOG [LOG...]`: replays logs through GameTrigger on their own clock, as if
    /// each had appeared while the app ran, and reports when each video would start and stop and
    /// where each round would fall in it. Records nothing. Logs are taken in the order given.
    /// </summary>
    public static int CheckRecorder(IEnumerable<string> paths)
    {
        var report = new StringBuilder();
        var trigger = new GameTrigger();
        DateTime cursor = DateTime.MinValue, videoStart = DateTime.MinValue;
        var videos = 0;

        void TickUntil(DateTime target)
        {
            while (trigger.Recording && cursor < target)
            {
                cursor = cursor.AddSeconds(1);
                var (act, why) = trigger.OnTick(cursor, wowRunning: true);
                if (act == GameTrigger.Act.None) continue;
                var length = cursor - videoStart;
                report.AppendLine(act == GameTrigger.Act.Discard
                    ? $"  {cursor:HH:mm:ss}  thrown away ({why}) after {length:mm\\:ss}"
                    : $"  {cursor:HH:mm:ss}  stop: {why}. Video {length:h\\:mm\\:ss} long, {trigger.Rounds.Count} round(s), {trigger.Bracket}");
                if (act == GameTrigger.Act.Stop) videos++;
                trigger.Reset();
            }
            if (cursor < target) cursor = target;
        }

        try
        {
            foreach (var path in paths)
            {
                using var reader = new StreamReader(new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete));
                var first = true;
                string? line;
                while ((line = reader.ReadLine()) != null)
                {
                    if (GameTrigger.LineTime(line) is not { } t) continue;
                    TickUntil(t);
                    if (first)
                    {
                        first = false;
                        report.AppendLine($"{Path.GetFileName(path)} (first line {t:dd MMM HH:mm:ss})");
                        if (trigger.OnArriving(t) == GameTrigger.Act.Start)
                        {
                            videoStart = t;
                            report.AppendLine($"  {t:HH:mm:ss}  start: a new log appeared");
                        }
                    }
                    trigger.OnActivity(t);
                    var kind = GameTrigger.Classify(line);
                    if (kind == GameTrigger.LineKind.Arriving && trigger.OnArriving(t) == GameTrigger.Act.Start)
                    {
                        videoStart = t;
                        report.AppendLine($"  {t:HH:mm:ss}  start: zoning into arena {GameTrigger.ZoneOf(line)}");
                    }
                    else if (kind == GameTrigger.LineKind.Start)
                    {
                        if (trigger.EndsUnfinishedGame(GameTrigger.BracketOf(line)))
                        {
                            report.AppendLine($"  {t:HH:mm:ss}  stop: the next game started (no END). Video {t - videoStart:h\\:mm\\:ss} long, {trigger.Rounds.Count} round(s), {trigger.Bracket}");
                            videos++;
                            trigger.Reset();
                        }
                        var wasRecording = trigger.Recording;
                        trigger.OnMatchStart(t, t, GameTrigger.BracketOf(line));
                        if (!wasRecording)
                        {
                            videoStart = t;
                            report.AppendLine($"  {t:HH:mm:ss}  start: ARENA_MATCH_START");
                        }
                        report.AppendLine($"  {t:HH:mm:ss.fff}  round {trigger.Rounds.Count} ({GameTrigger.BracketOf(line)}) at {(t - videoStart).TotalSeconds:F1}s into the video");
                    }
                    else if (kind == GameTrigger.LineKind.End)
                    {
                        trigger.OnMatchEnd(t);
                        report.AppendLine($"  {t:HH:mm:ss}  ARENA_MATCH_END");
                    }
                }
            }
            TickUntil(cursor.AddMinutes(10));   // after the last log: nothing more is written
            report.AppendLine($"{videos} video(s).");
            Write("check-recorder.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("check-recorder.txt", report + $"Error: {e.Message}");
            return 1;
        }
    }

    /// <summary>
    /// `--obs-test [SECONDS]`: finds OBS, turns its remote control on if it is off and OBS is closed,
    /// opens it, connects, and reports what it records. With SECONDS, records that long through the
    /// same start and stop a game gets (Recorder.RecordForAsync), into the videos folder.
    /// </summary>
    public static int ObsTest(string[] args)
    {
        var report = new StringBuilder();
        var seconds = args.Length > 1 && int.TryParse(args[1], out var n) ? n : 0;
        try
        {
            var config = ObsSetup.ReadConfig();
            report.AppendLine($"OBS: {ObsSetup.ExePath() ?? "not found"}; open: {ObsSetup.Running()}");
            report.AppendLine($"WebSocket settings: found {config.Exists}, enabled {config.Enabled}, port {config.Port}, password {(config.Password != null ? "set" : "none")}");

            var (client, message) = ObsSetup.ConnectAsync(openIfClosed: true, CancellationToken.None).GetAwaiter().GetResult();
            report.AppendLine(message);
            if (client == null) { Write("obs-test.txt", report.ToString()); return 2; }
            using (var ct = new CancellationTokenSource(TimeSpan.FromSeconds(20)))
            {
                report.AppendLine($"obs-websocket {client.WebSocketVersion}");
                report.AppendLine($"Records as: {ObsSetup.RecordFormatAsync(client, ct.Token).GetAwaiter().GetResult() ?? "(not said)"}");
                var dir = client.TryRequestAsync("GetRecordDirectory", null, ct.Token).GetAwaiter().GetResult();
                report.AppendLine($"OBS's own folder: {(dir is { } d && d.TryGetProperty("recordDirectory", out var rd) ? rd.GetString() : "(not said)")}");
            }
            client.DisposeAsync().AsTask().GetAwaiter().GetResult();

            if (seconds > 0)
            {
                var settings = AppSettings.Load();
                report.AppendLine($"Recording {seconds}s into {Recorder.VideosDir(settings)}:");
                var recorder = new Recorder(settings, line => report.AppendLine("  " + line));
                recorder.RecordForAsync(TimeSpan.FromSeconds(seconds)).GetAwaiter().GetResult();
                using var ct = new CancellationTokenSource(TimeSpan.FromSeconds(20));
                var (after, _) = ObsSetup.ConnectAsync(openIfClosed: false, ct.Token).GetAwaiter().GetResult();
                if (after != null)
                {
                    var dir = after.TryRequestAsync("GetRecordDirectory", null, ct.Token).GetAwaiter().GetResult();
                    report.AppendLine($"OBS's own folder afterwards: {(dir is { } d && d.TryGetProperty("recordDirectory", out var rd) ? rd.GetString() : "(not said)")}");
                    after.DisposeAsync().AsTask().GetAwaiter().GetResult();
                }
            }
            Write("obs-test.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("obs-test.txt", report + $"Error: {e.GetType().Name}: {e.Message}");
            return 1;
        }
    }

    /// <summary>
    /// `--check-forever LOG`: replays a WoW Forever log through FightFinder on its own clock and lists
    /// every PvP fight it would save (when, how long, who, deaths) and the hostile players it saw in
    /// fights too small to save. Records nothing.
    /// </summary>
    public static int CheckForever(string path)
    {
        var report = new StringBuilder();
        try
        {
            // A folder: every log in it, one after another, and the totals (0.6.47).
            var logs = Directory.Exists(path) ? Directory.GetFiles(path, "WoWCombatLog*.txt").OrderBy(f => f, StringComparer.OrdinalIgnoreCase).ToList() : [path];
            int total = 0, longer = 0;
            foreach (var log in logs)
            {
                var fights = ReplayForever(log, out var lines);
                total += fights.Count;
                longer += fights.Count(f => f.Handed > 1);
                report.AppendLine($"{Path.GetFileName(log)}: {lines} lines, {fights.Count} PvP fight(s) to save");
                foreach (var f in fights)
                    report.AppendLine($"  {f.First:MM-dd HH:mm:ss.fff} to {f.Last:HH:mm:ss.fff} ({(f.Last - f.First).TotalSeconds,5:F1}s, {f.Lines,4} lines)  {f.Title()}{(f.Zone != null ? $"  [{f.Zone}]" : "")}"
                        + (f.Handed > 1 ? $"  (went on after it was due: saved {f.Handed} times, one clip)" : ""));
            }
            if (logs.Count > 1) report.AppendLine($"All {logs.Count} logs: {total} fights, {longer} of them went on after they were first due.");
            Write("check-forever.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("check-forever.txt", report + $"Error: {e.Message}");
            return 1;
        }
    }

    /// <summary>
    /// One log through FightFinder on the log's own clock: a fight is due when the app would find it due.
    /// The whole log is read at once, so lines WoW wrote late come in time here; a fight handed out and then
    /// taken up again is one fight, one clip.
    /// </summary>
    private static List<FightFinder.Fight> ReplayForever(string path, out int lines)
    {
        var finder = new FightFinder();
        var fights = new List<FightFinder.Fight>();
        void Add(FightFinder.Fight f) { if (!fights.Contains(f)) fights.Add(f); }
        DateTime? lastTime = null;
        using var reader = new StreamReader(new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete));
        string? line;
        lines = 0;
        while ((line = reader.ReadLine()) != null)
        {
            lines++;
            if (GameTrigger.LineTime(line) is { } t)
            {
                if (finder.Due(t) is { } due) Add(due);
                lastTime = t;
            }
            if (finder.Feed(line) is { } f) Add(f);
        }
        if (lastTime is { } end && finder.Due(end + TimeSpan.FromMinutes(5)) is { } tail) Add(tail);
        return fights;
    }

    /// <summary>
    /// `--replay-test [SECONDS]`: starts OBS's replay buffer as WoW Forever would (turning it on in
    /// OBS's profile if OBS is closed), waits SECONDS (20 by default), saves one clip into the videos
    /// folder as a fight would be (timing file included), and stops the buffer.
    /// </summary>
    public static int ReplayTest(string[] args)
    {
        var report = new StringBuilder();
        var seconds = args.Length > 1 && int.TryParse(args[1], out var n) ? n : 20;
        // --longer SECONDS: the fight goes on that long after its first save, and its clip is made longer (0.6.47)
        var longer = Array.IndexOf(args, "--longer") is var li && li >= 0 && li + 1 < args.Length && int.TryParse(args[li + 1], out var l) ? l : (int?)null;
        try
        {
            var settings = AppSettings.Load();
            report.AppendLine($"OBS: {ObsSetup.ExePath() ?? "not found"}; open: {ObsSetup.Running()}; profile: {ObsSetup.ProfileIni() ?? "not found"}");
            report.AppendLine($"Buffer {settings.ForeverBufferSeconds}s, waiting {seconds}s{(longer is { } g ? $", then the fight goes on {g}s more" : "")}, saving into {Recorder.VideosDir(settings)}:");
            var recorder = new ForeverRecorder(settings, line => report.AppendLine("  " + line));
            var clip = recorder.TestAsync(TimeSpan.FromSeconds(seconds), longer is { } more ? TimeSpan.FromSeconds(more) : null).GetAwaiter().GetResult();
            if (recorder.Problem != null) report.AppendLine($"Problem: {recorder.Problem}");
            if (clip != null && File.Exists(clip))
            {
                report.AppendLine($"The clip: {clip}, {new FileInfo(clip).Length / 1048576.0:N1} MB, length read from the file: {Mp4.Duration(clip)?.TotalSeconds.ToString("F3") ?? "(could not read)"}s");
                var sidecar = clip + Recorder.SidecarSuffix;
                if (File.Exists(sidecar)) report.AppendLine(File.ReadAllText(sidecar));
                var others = Directory.GetFiles(Path.GetDirectoryName(clip)!).Where(f => VideoLibrary.IsVideo(f) && f != clip).ToList();
                report.AppendLine($"Other videos in its folder: {(others.Count == 0 ? "none" : string.Join(", ", others.Select(Path.GetFileName)))}");
            }
            Write("replay-test.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("replay-test.txt", report + $"Error: {e.GetType().Name}: {e.Message}");
            return 1;
        }
    }

    /// <summary>--forever-pages VIDEOS OUT: the biggest Forever game's page and its middle clip's page, written as group.html and clip.html.</summary>
    public static int ForeverPagesShot(string videos, string outDir)
    {
        var game = ForeverPages.Groups(VideoLibrary.Load(videos).Where(v => v.IsForever)).MaxBy(g => g.Count);
        if (game == null) return 1;
        Directory.CreateDirectory(outDir);
        File.WriteAllText(Path.Combine(outDir, "group.html"), ForeverPages.Group(game));
        var i = game.Count / 2;
        var v = game[i];
        var place = new FightPlace(i + 1, game.Count, i > 0 ? game[i - 1].Name : null, i < game.Count - 1 ? game[i + 1].Name : null, game[0].Name, game[0].Fight?.Zone ?? "Fights");
        File.WriteAllText(Path.Combine(outDir, "clip.html"), VideoLibrary.Page(v, v.Fight!.Title, null, place: place));
        var last = game[^1];
        File.WriteAllText(Path.Combine(outDir, "clip-last.html"), VideoLibrary.Page(last, last.Fight!.Title, null,
            place: new FightPlace(game.Count, game.Count, game[^2].Name, null, game[0].Name, game[0].Fight?.Zone ?? "Fights")));
        return 0;
    }

    /// <summary>--send-forever-fights: ForeverFightShare once, with the settings as they are (send-forever-fights.txt).</summary>
    public static int SendForeverFights()
    {
        var report = new StringBuilder();
        try
        {
            var settings = AppSettings.Load();
            report.AppendLine($"Sending from {Recorder.VideosDir(settings)} to {settings.ServerUrl} (sharing {(settings.ShareForeverFights ? "on" : "off")}):");
            var done = ForeverFightShare.SendAsync(settings, line => report.AppendLine("  " + line), CancellationToken.None).GetAwaiter().GetResult();
            report.AppendLine($"{done} game piece(s) sent in full.");
            Write("send-forever-fights.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("send-forever-fights.txt", report + $"Error: {e.GetType().Name}: {e.Message}");
            return 1;
        }
    }

    /// <summary>--cut SOURCE TARGET FROM_START_SECONDS FROM_END_SECONDS: ClipCutter on its own, the full error into cut.txt.</summary>
    public static int Cut(string[] args)
    {
        var report = new StringBuilder();
        try
        {
            var length = Mp4.Duration(args[1]) ?? TimeSpan.Zero;
            report.AppendLine($"{args[1]}: {length.TotalSeconds:F2}s, {new FileInfo(args[1]).Length / 1048576.0:N0} MB");
            var file = Windows.Storage.StorageFile.GetFileFromPathAsync(Path.GetFullPath(args[1])).AsTask().GetAwaiter().GetResult();
            var p = Windows.Media.MediaProperties.MediaEncodingProfile.CreateFromFileAsync(file).AsTask().GetAwaiter().GetResult();
            report.AppendLine($"container {p.Container?.Subtype ?? "none"}");
            report.AppendLine(p.Video is { } v ? $"video {v.Subtype} {v.Width}x{v.Height} {v.FrameRate.Numerator}/{v.FrameRate.Denominator} fps, {v.Bitrate} b/s, profile {v.ProfileId}" : "video none");
            report.AppendLine(p.Audio is { } a ? $"audio {a.Subtype} {a.ChannelCount}ch {a.SampleRate} Hz {a.BitsPerSample} bit, {a.Bitrate} b/s" : "audio none");
            var started = DateTime.Now;
            var why = ClipCutter.CutAsync(args[1], args[2], TimeSpan.FromSeconds(double.Parse(args[3], System.Globalization.CultureInfo.InvariantCulture)),
                TimeSpan.FromSeconds(double.Parse(args[4], System.Globalization.CultureInfo.InvariantCulture)), length).GetAwaiter().GetResult();
            report.AppendLine(why ?? $"Cut in {(DateTime.Now - started).TotalSeconds:N1}s: {args[2]} is {Mp4.Duration(args[2])?.TotalSeconds:F2}s, {new FileInfo(args[2]).Length / 1048576.0:N0} MB");
        }
        catch (Exception e)
        {
            report.AppendLine(e.ToString());
        }
        File.WriteAllText(Path.Combine(AppContext.BaseDirectory, "cut.txt"), report.ToString());
        Console.WriteLine(report);
        return 0;
    }

    /// <summary>
    /// `--clip-test DIR NAME FROM TO [delete]` (0.6.36): on a test copy of a videos folder, names and stars
    /// the clip, trims it to FROM-TO seconds as the page's Save trim does, and reports its length and timing
    /// file before and after; with "delete", sends it to the Recycle Bin last. Writes clip-test.txt.
    /// </summary>
    /// <summary>
    /// `--game-test DIR TITLE [delete]` (0.6.51): on a test copy of a videos folder, names the first
    /// Forever game with more than one fight, reads it back, writes its page to game-test.html, takes
    /// the name off again, names it once more, and with `delete` sends the whole game to the Recycle
    /// Bin and checks its clips and folder are gone (game-test.txt). Uses ClipTools as the window does.
    /// </summary>
    public static int GameTest(string[] args)
    {
        var report = new StringBuilder();
        try
        {
            var (dir, title) = (Path.GetFullPath(args[1]), args[2]);
            List<VideoEntry> Game(string first) => ForeverPages.Groups(VideoLibrary.Load(dir).Where(v => v.IsForever)).First(g => g[0].Name == first);
            var groups = ForeverPages.Groups(VideoLibrary.Load(dir).Where(v => v.IsForever)).ToList();
            foreach (var g in groups) report.AppendLine($"game: {g[0].Name} ({g.Count} fights, {g[0].Fight?.Zone}) named: {g[0].GameTitle ?? "-"}");
            var game = groups.First(g => g.Count > 1);
            var first = game[0].Name;

            ClipTools.SetGameTitle(dir, game, "  " + title + "\n  ");
            game = Game(first);
            report.AppendLine($"named: every clip says {string.Join(" | ", game.Select(v => v.GameTitle ?? "-").Distinct())}");
            var html = ForeverPages.Group(game, toast: "test");
            File.WriteAllText(Path.Combine(AppSettings.Dir, "game-test.html"), html);
            report.AppendLine($"page: title shown {html.Contains("<h1>" + System.Net.WebUtility.HtmlEncode(title.Trim()) + "</h1>")}, zone kept under it {html.Contains("id=\"mc-orig\" class=\"muted\">")}, buttons' script {html.Contains("window.MC_GAME=")}");

            ClipTools.SetGameTitle(dir, game, "");
            game = Game(first);
            report.AppendLine($"name taken off: {game.All(v => v.GameTitle == null)}");
            ClipTools.SetGameTitle(dir, game, title);
            game = Game(first);

            if (args.Contains("delete"))
            {
                var folder = Path.GetDirectoryName(VideoLibrary.FullPath(dir, first)!)!;
                var why = ClipTools.DeleteGameAsync(dir, game).GetAwaiter().GetResult();
                var left = VideoLibrary.Load(dir).Count(v => game.Any(x => x.Name == v.Name));
                report.AppendLine($"deleted: {(why ?? "no problem")}; clips left {left}; folder gone {!Directory.Exists(folder)}; other games still there {VideoLibrary.Load(dir).Count(v => v.IsForever)}");
            }
            Write("game-test.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("game-test.txt", report + $"Error: {e.GetType().Name}: {e.Message}");
            return 1;
        }
    }

    public static int ClipTest(string[] args)
    {
        var report = new StringBuilder();
        try
        {
            var (dir, name) = (Path.GetFullPath(args[1]), args[2]);
            var from = double.Parse(args[3], System.Globalization.CultureInfo.InvariantCulture);
            var to = double.Parse(args[4], System.Globalization.CultureInfo.InvariantCulture);
            VideoEntry Entry() => VideoLibrary.Load(dir).First(v => v.Name == name);
            void Say(string when)
            {
                var v = Entry();
                var path = Path.Combine(dir, name);
                report.AppendLine($"{when}: {Mp4.Duration(path)?.TotalSeconds:F2}s, {new FileInfo(path).Length / 1048576.0:N1} MB, started {v.Started:HH:mm:ss.fff}, "
                    + $"rounds {string.Join(", ", v.Rounds.Select(r => (r - v.Started).TotalSeconds.ToString("F2")))}s in, name \"{v.Custom}\", starred {v.Starred}");
            }
            Say("before");
            ClipTools.SetTitle(dir, name, "  A test	name  ");
            ClipTools.SetStarred(dir, name, true);
            Say("named and starred");
            var started = DateTime.Now;
            var ticks = 0;
            var why = ClipTools.TrimAsync(dir, Entry(), from, to, _ => ticks++).GetAwaiter().GetResult();
            report.AppendLine(why ?? $"trimmed in {(DateTime.Now - started).TotalSeconds:N1}s ({ticks} progress reports); expected {to - from:F2}s");
            Say("after");
            report.AppendLine(File.ReadAllText(Path.Combine(dir, name) + Recorder.SidecarSuffix));
            ClipTools.SetTitle(dir, name, "");
            report.AppendLine($"name cleared: \"{Entry().Custom}\"");
            if (args.Contains("delete"))
            {
                var gone = ClipTools.DeleteAsync(dir, Entry()).GetAwaiter().GetResult();
                report.AppendLine(gone ?? $"deleted: video there {File.Exists(Path.Combine(dir, name))}, timing file there {File.Exists(Path.Combine(dir, name) + Recorder.SidecarSuffix)}");
            }
        }
        catch (Exception e) { report.AppendLine(e.ToString()); }
        File.WriteAllText(Path.Combine(AppContext.BaseDirectory, "clip-test.txt"), report.ToString());
        Console.WriteLine(report);
        return 0;
    }

    /// <summary>`--clip-page DIR NAME OUT [rename|trim|delete]`: the clip's page as the app draws it (0.6.36).</summary>
    public static int ClipPage(string[] args)
    {
        var v = VideoLibrary.Load(Path.GetFullPath(args[1])).First(x => x.Name == args[2]);
        var original = v.Fight?.Title ?? (v.Bracket ?? "Video").Replace("Rated ", "");
        File.WriteAllText(args[3], VideoLibrary.Page(v, original, null, args.Length > 4 ? args[4] : null, args.Length > 5 ? args[5] : null));
        return 0;
    }

    /// <summary>
    /// `--obs-scene-test [SECONDS]`: what a recording would switch OBS to (ObsSetup.UseWowSceneAsync),
    /// held for SECONDS (default 10), then put back as a recording's end does (obs-scene-test.txt).
    /// </summary>
    public static int ObsSceneTest(string[] args)
    {
        var lines = new List<string>();
        try
        {
            var hold = args.Length >= 2 && int.TryParse(args[1], out var s) ? s : 10;
            using var ct = new CancellationTokenSource(TimeSpan.FromSeconds(60 + hold));
            var (client, message) = ObsSetup.ConnectAsync(openIfClosed: false, ct.Token).GetAwaiter().GetResult();
            lines.Add(message);
            if (client == null) { Write("obs-scene-test.txt", string.Join(Environment.NewLine, lines)); return 2; }
            string? Scene() => client.TryRequestAsync("GetCurrentProgramScene", null, ct.Token).GetAwaiter().GetResult() is { } c
                && c.TryGetProperty("currentProgramSceneName", out var n) ? n.GetString() : null;
            lines.Add($"Before: \"{Scene()}\"");
            var (previous, note) = ObsSetup.UseWowSceneAsync(client, null, ct.Token).GetAwaiter().GetResult();
            lines.Add($"Switched: {(previous == null ? "no" : $"yes, from \"{previous}\"")}; now \"{Scene()}\"");
            if (note != null) lines.Add(note);
            Thread.Sleep(TimeSpan.FromSeconds(hold));
            ObsSetup.RestoreSceneAsync(client, previous, null, ct.Token).GetAwaiter().GetResult();
            lines.Add($"After: \"{Scene()}\"");
            client.DisposeAsync().AsTask().GetAwaiter().GetResult();
            Write("obs-scene-test.txt", string.Join(Environment.NewLine, lines));
            return 0;
        }
        catch (Exception e)
        {
            lines.Add($"Error: {e.Message}");
            Write("obs-scene-test.txt", string.Join(Environment.NewLine, lines));
            return 1;
        }
    }

    /// <summary>`--replay-stop`: stops OBS's replay buffer, for one an app that was killed left running (replay-stop.txt).</summary>
    /// <summary>
    /// --settings-shot PATH: draws the Settings window, with this PC's settings, to a PNG and leaves
    /// without showing it or saving anything. For checking the layout after a change.
    /// </summary>
    /// <summary>`--library-shot PATH [query]` (0.6.36): the Videos list with sample rows, its search and Starred, and the clip menu, drawn off-screen.</summary>
    public static int LibraryShot(string[] args)
    {
        ApplicationConfiguration.Initialize();
        using var form = new Form { StartPosition = FormStartPosition.Manual, Location = new Point(-10000, -10000), ShowInTaskbar = false, Size = new Size(380 + 260, 520), BackColor = Theme.Frame, FormBorderStyle = FormBorderStyle.None };
        var library = new RoundPanel { Dock = DockStyle.Left, Width = 380, Padding = new Padding(8, 6, 8, 8) };
        var list = new LibraryList { Dock = DockStyle.Fill };
        var filter = new ClipFilter();
        var title = new Label { Dock = DockStyle.Top, Height = 44, Font = Theme.Heading, ForeColor = Theme.Ink, BackColor = Theme.Panel, TextAlign = ContentAlignment.MiddleLeft, Padding = new Padding(10, 0, 0, 0), Text = "Your videos   5" };
        library.Controls.Add(list);
        library.Controls.Add(filter);
        library.Controls.Add(title);
        form.Controls.Add(library);
        list.Items.Add(new LibraryRow("Comeback vs RMD", "Crawlordx · 3v3 · Sun 25 Oct, 17:11 · 0:26", "Won", 1, "video:a", true));
        list.Items.Add(new LibraryRow("Crawlordx · 3v3", "Sun 25 Oct, 17:51 · 2:14", "Lost", -1, "video:b"));
        list.Items.Add(new LibraryRow("Skylake · Solo Shuffle", "Mon 26 Oct, 20:03 · 18:40 · on YouTube", "4-2", 1, "video:c", true));
        list.Items.Add(new LibraryRow("Crawlordx · 2v2", "Tue 27 Oct, 21:15 · 3:02", "Won", 1, "video:d"));
        list.Items.Add(new LibraryRow("Skylake · 3v3", "Wed 28 Oct, 13:34 · 4:51", "Lost", -1, "video:e"));
        form.Show();
        list.SelectedIndex = 0;
        list.MenuIndex = 2;
        list.Focus();   // as in the app, where the list or the page has the cursor, not the search box
        if (args.Length > 2) { foreach (Control c in filter.Controls) foreach (Control t in c.Controls) if (t is TextBox box) box.Text = args[2]; }
        Application.DoEvents();
        using var bmp = new Bitmap(form.Width, form.Height);
        form.DrawToBitmap(bmp, new Rectangle(Point.Empty, form.Size));
        // the menu, drawn beside the list
        var menu = DarkMenu.Create();
        DarkMenu.Item(menu, "Open", () => { }, bold: true);
        DarkMenu.Item(menu, "Rename…", () => { }, "F2");
        DarkMenu.Item(menu, "Remove star", () => { });
        DarkMenu.Item(menu, "Trim…", () => { });
        DarkMenu.Line(menu);
        DarkMenu.Item(menu, "Show in folder", () => { });
        DarkMenu.Line(menu);
        DarkMenu.Item(menu, "Delete…", () => { }, "Del", danger: true);
        menu.Show(new Point(-9000, -9000));
        Application.DoEvents();
        using (var g = Graphics.FromImage(bmp))
        using (var mb = new Bitmap(menu.Width, menu.Height))
        {
            menu.DrawToBitmap(mb, new Rectangle(Point.Empty, menu.Size));
            g.DrawImage(mb, 400, 170);
        }
        menu.Close();
        bmp.Save(args[1], System.Drawing.Imaging.ImageFormat.Png);
        return 0;
    }

    /// <summary>--settings-shot PATH [WIDTH]: the settings window as a PNG, at WIDTH to check long lines wrap.</summary>
    /// <summary>
    /// `--settings-test` (with MINDCOLLECTOR_DATA set): flips every switch and moves every slider in Settings but
    /// Account's (Start with Windows is the PC's own), and checks each reached settings.json. settings-test.txt.
    /// </summary>
    public static int SettingsTest()
    {
        if (Environment.GetEnvironmentVariable("MINDCOLLECTOR_DATA") == null) { Write("settings-test.txt", "Set MINDCOLLECTOR_DATA first: this changes settings."); return 2; }
        ApplicationConfiguration.Initialize();
        static IEnumerable<Control> All(Control c) => c.Controls.Cast<Control>().SelectMany(x => All(x).Prepend(x));
        static string Kept() => File.ReadAllText(Path.Combine(AppSettings.Dir, "settings.json"));
        static void Wait(int ms) { var until = DateTime.Now.AddMilliseconds(ms); while (DateTime.Now < until) { Application.DoEvents(); Thread.Sleep(15); } }
        var said = new List<string>();
        var bad = 0;
        var both = AppSettings.Load();
        both.Games = Games.All.Select(g => g.Id).ToList();   // every section is there
        both.Save();
        foreach (var section in new[] { "Games", "Arena games", "Recording", "WoW Forever", "StarCraft II" })
        {
            using var form = new SettingsForm(AppSettings.Load(), section) { ShowInTaskbar = false };
            form.StartPosition = FormStartPosition.Manual;
            form.Location = new Point(-10000, -10000);
            form.Show();
            Wait(50);
            var names = All(form).Where(c => c is ToggleSwitch or GoldSlider && c.Enabled).Select(c => c.AccessibleName ?? "").ToList();
            foreach (var name in names)
            {
                for (var turn = 0; turn < 2; turn++)   // there and back, found again each time as a section redraws
                {
                    var before = Kept();
                    var c = All(form).First(x => x is ToggleSwitch or GoldSlider && x.AccessibleName == name);
                    if (c is ToggleSwitch t) t.Checked = !t.Checked;
                    else if (c is GoldSlider s) s.Set(turn == 0 ? s.Value + 10 : s.Value - 10);
                    Wait(700);
                    var ok = Kept() != before;
                    if (!ok) bad++;
                    said.Add($"{(ok ? "kept" : "NOT KEPT")}  {section} > {name} ({(turn == 0 ? "changed" : "back")})");
                }
            }
        }
        Write("settings-test.txt", string.Join(Environment.NewLine, said));
        return bad == 0 ? 0 : 1;
    }

    public static int SettingsShot(string path, int? width = null, string section = "Account")
    {
        ApplicationConfiguration.Initialize();
        using var form = new SettingsForm(AppSettings.Load(), section);
        form.StartPosition = FormStartPosition.Manual;
        form.Location = new Point(-10000, -10000);
        form.ShowInTaskbar = false;
        form.Show();
        if (width is { } w) form.Width = w;
        Application.DoEvents();
        using var bmp = new Bitmap(form.Width, form.Height);
        form.DrawToBitmap(bmp, new Rectangle(Point.Empty, form.Size));
        bmp.Save(path, System.Drawing.Imaging.ImageFormat.Png);
        return 0;
    }

    public static int ReplayStop()
    {
        try
        {
            using var ct = new CancellationTokenSource(TimeSpan.FromSeconds(20));
            var (client, message) = ObsSetup.ConnectAsync(openIfClosed: false, ct.Token).GetAwaiter().GetResult();
            if (client == null) { Write("replay-stop.txt", message); return 2; }
            var stopped = client.TryRequestAsync("StopReplayBuffer", null, ct.Token).GetAwaiter().GetResult() != null;
            client.DisposeAsync().AsTask().GetAwaiter().GetResult();
            Write("replay-stop.txt", stopped ? "Stopped OBS's replay buffer." : "OBS's replay buffer was not running.");
            return 0;
        }
        catch (Exception e)
        {
            Write("replay-stop.txt", $"Error: {e.Message}");
            return 1;
        }
    }

    /// <summary>
    /// `--check-live LOG [FROM-LINE]`: replays a log through LiveGame, as "This game" reads it, and
    /// lists each round's players (team, spec, name, you) as they stood when the next round began or
    /// the game ended. For checking the reading against a game whose teams are known.
    /// From 0.6.49 also each "game ended" (LiveGame.Ended, when the app now sends), and for the first
    /// eight, what the sender would find in the log cut off at that line: the game must be there.
    /// </summary>
    public static int CheckLive(string path, int fromLine)
    {
        var report = new StringBuilder();
        var live = new LiveGame();
        var empty = new Dictionary<string, System.Text.Json.JsonElement>();
        (string Spec, List<string> Them)? matchup = null;   // as "This game" asks the website for your plays (0.7.0)
        void Dump(string why)
        {
            var s = live.Snapshot(empty);
            if ((int)(s["round"] ?? 0) == 0) return;
            report.AppendLine($"{s["zone"]} · {s["bracket"]} · round {s["round"]} ({why})");
            foreach (var p in s["players"]!.AsArray())
                report.AppendLine($"    {p!["side"],-5} {p["name"],-16} {p["spec"],-24} {((bool)p["you"]! ? "you" : "")}");
            report.AppendLine(matchup is { } m ? $"    plays asked for: {m.Spec} against {string.Join(", ", m.Them)}" : "    plays never asked for");
            matchup = null;
        }
        var n = 0;
        long pos = 0;
        var ends = new List<(int Line, long Offset)>();
        live.Ended += () => { ends.Add((n, pos)); report.AppendLine($"  >> game ended at line {n}: the app sends now"); };
        try
        {
            // Bytes per line end, so each "ended" knows where in the file it stood.
            int eol;
            using (var fs = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete))
            {
                int b, prev = 0;
                while ((b = fs.ReadByte()) >= 0 && b != '\n') prev = b;
                eol = prev == '\r' ? 2 : 1;
            }
            using var reader = new StreamReader(new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete), new UTF8Encoding(false), detectEncodingFromByteOrderMarks: false);
            string? line;
            while ((line = reader.ReadLine()) != null)
            {
                pos += Encoding.UTF8.GetByteCount(line) + eol;
                if (++n < fromLine) continue;
                if (line.Contains("ARENA_MATCH_START,", StringComparison.Ordinal)) Dump("before the next round");
                live.OnLine(line);
                if (n % 50 == 0) matchup ??= live.Matchup();
                if (line.Contains("ARENA_MATCH_END,", StringComparison.Ordinal)) { Dump("at the end"); report.AppendLine(); }
            }
            report.AppendLine($"{ends.Count} game end(s). What the sender finds in the log as it stood at each (WoW running, so only finished rounds):");
            var cut = Path.Combine(Path.GetTempPath(), $"mc-check-live-{Environment.ProcessId}.txt");
            var before = 0;
            try
            {
                foreach (var (at, offset) in ends.Take(8))
                {
                    using (var src = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete))
                    using (var dst = new FileStream(cut, FileMode.Create))
                    {
                        var buf = new byte[1 << 20];
                        for (long left = offset; left > 0;)
                        {
                            var got = src.Read(buf, 0, (int)Math.Min(buf.Length, left));
                            if (got <= 0) break;
                            dst.Write(buf, 0, got);
                            left -= got;
                        }
                    }
                    var scan = RoundScanner.Scan(cut, 0, closeOpenRound: false);
                    report.AppendLine($"    line {at}: {scan.Rounds.Count} round(s) ready, {scan.Rounds.Count - before} new; last marker an END: {scan.LastMarkerIsEnd}; a round left open: {scan.OpenRound}");
                    before = scan.Rounds.Count;
                }
            }
            finally { File.Delete(cut); }
            Write("check-live.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("check-live.txt", report + $"Error: {e.Message}");
            return 1;
        }
    }

    /// <summary>
    /// `--check-notes --server URL --key KEY [PLAYER...]`: the notes path end to end, with this data
    /// folder's settings. Brings the developer app's notes over (once), adds a note, a mark written
    /// about afterwards and a next-game note, sends them, and asks the website about PLAYERs.
    /// </summary>
    public static int CheckNotes(string[] args)
    {
        string? Arg(string name) => Array.IndexOf(args, name) is var i && i >= 0 && i + 1 < args.Length ? args[i + 1] : null;
        var report = new StringBuilder();
        try
        {
            var settings = AppSettings.Load();
            settings.ServerUrl = Arg("--server") ?? settings.ServerUrl;
            if (Arg("--key") is { } key) settings.Key = key;
            var notes = new NoteBook(settings, line => report.AppendLine("  log: " + line));
            notes.ImportDevNotes();
            notes.Add("note", "check-notes: a note with no game");
            var mark = notes.Add("mark", "");
            notes.Write(mark.Id, "check-notes: a mark written about afterwards");
            notes.Add("next", "check-notes: for the next game");

            using var api = new ApiClient(settings.ServerUrl, settings.Key!);
            notes.FlushAsync(api, CancellationToken.None).GetAwaiter().GetResult();
            foreach (var n in settings.Notes)
                report.AppendLine($"{n.Kind,-5} {n.At}  sent={n.Sent} refused={n.Refused ?? "-"}  {n.Text}");

            var players = args.SkipWhile(a => a != "--players").Skip(1).ToList();
            if (players.Count > 0)
            {
                var (known, pending) = api.PlayersAsync(players, CancellationToken.None).GetAwaiter().GetResult();
                foreach (var (name, x) in known) report.AppendLine($"known   {name}: {x.GetRawText()}");
                foreach (var name in pending) report.AppendLine($"pending {name}");
            }
            Write("check-notes.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("check-notes.txt", report + $"Error: {e.GetType().Name}: {e.Message}");
            return 1;
        }
    }

    /// <summary>
    /// `--local-sync-once LOG --dir PROJECT [--user N]`: developer mode's local sync on one log, as if
    /// all of it had just been sent: `wow:ingest-combatlog`, `wow:sync --skip-ingest`, and the Watch
    /// pages with --user. Both commands skip what the archive already has, so it is safe to repeat.
    /// </summary>
    public static int LocalSyncOnce(string[] args)
    {
        string? Arg(string name) => Array.IndexOf(args, name) is var i && i >= 0 && i + 1 < args.Length ? args[i + 1] : null;
        var report = new StringBuilder();
        try
        {
            var log = new FileInfo(args[1]);
            var settings = AppSettings.Load();
            settings.LocalSyncDir = Arg("--dir");
            settings.LocalSyncUser = int.TryParse(Arg("--user"), out var u) ? u : null;
            settings.LocalSyncSince = null;
            settings.Files[log.FullName] = new FileProgress { Offset = log.Length, SeenLength = log.Length, LocalOffset = 0 };
            var syncer = new Syncer(settings, line => report.AppendLine(line));
            syncer.Warning += w => report.AppendLine("balloon: " + w);
            var started = DateTime.Now;
            syncer.LocalSyncAsync([log], CancellationToken.None).GetAwaiter().GetResult();
            report.AppendLine($"Local offset now {settings.Files[log.FullName].LocalOffset} of {log.Length}; {(DateTime.Now - started).TotalSeconds:N0}s.");
            Write("local-sync-once.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("local-sync-once.txt", report + $"Error: {e.GetType().Name}: {e.Message}");
            return 1;
        }
    }

    /// <summary>
    /// `--check-record-light`: what the Recording light would say now (record-light.txt), and its four
    /// states drawn off-screen (record-light.png), so it can be checked without the window open.
    /// </summary>
    public static int CheckRecordLight()
    {
        var problem = ObsSetup.Problem();
        Write("record-light.txt", $"OBS open: {ObsSetup.Running()}; Safe Mode: {ObsSetup.InSafeMode()}\n"
            + $"With recording on, the light would say: {(problem == null ? "Ready to record" : "Not recording: " + problem)}\n");

        using var bar = new Panel { BackColor = Theme.Frame, Size = new Size(760, 60) };
        var x = 12;
        foreach (var (state, why) in new[] { (RecordLight.State.Recording, (string?)null), (RecordLight.State.Ready, null), (RecordLight.State.Problem, problem ?? ObsSetup.SafeModeMessage), (RecordLight.State.Off, null) })
        {
            var light = new RecordLight();
            light.Set(state, why);
            light.Location = new Point(x, 12);
            bar.Controls.Add(light);
            x += light.Width + 12;
        }
        var activity = Theme.Button("Activity");
        activity.Location = new Point(x, 12);
        bar.Controls.Add(activity);
        // And the right of the bar at the window's 900px minimum (58% of it, less the bar's padding):
        // Settings, Website, Activity and the widest light must fit.
        var widest = new RecordLight();
        widest.Set(RecordLight.State.Ready, null);
        var need = new[] { "Settings", "Website", "Activity" }.Sum(t => Theme.Button(t).Width + 8) + widest.Width + 8;
        File.AppendAllText(Path.Combine(AppSettings.Dir, "record-light.txt"), $"At 900px the right of the bar has {(int)((900 - 16 - 32) * 0.58)}px; it needs {need}px.\n");

        using var bmp = new Bitmap(bar.Width, bar.Height);
        bar.CreateControl();
        bar.DrawToBitmap(bmp, new Rectangle(Point.Empty, bar.Size));
        Directory.CreateDirectory(AppSettings.Dir);
        bmp.Save(Path.Combine(AppSettings.Dir, "record-light.png"), System.Drawing.Imaging.ImageFormat.Png);
        return 0;
    }

    /// <summary>
    /// --check-observer [FILE]: reads the Observer addon's saved data (Forever's, found as the app finds
    /// it, or FILE) and lists what the Looked at and Ask pages would show (check-observer.txt).
    /// </summary>
    /// <summary>
    /// `--context-pages OBSERVERFILE OUTDIR [SERVER]` (2026-12-16): fetches Blizzard's Forever posts
    /// (ForeverContext) and writes the From Blizzard overview, its longest post, and the looked-at item
    /// Blizzard said most about, as HTML files to look at in a browser. Set MINDCOLLECTOR_DATA so the
    /// fetched copy isn't kept in a real install.
    /// </summary>
    public static int ContextPagesCheck(string[] args)
    {
        var data = ObserverData.Load(args[1]);
        var outDir = args[2];
        var server = args.Length > 3 ? args[3] : "https://mindcollector.com";
        var context = new ForeverContext();
        context.RefreshAsync(server, CancellationToken.None).GetAwaiter().GetResult();
        Directory.CreateDirectory(outDir);
        var report = new StringBuilder($"{context.Posts.Count} posts, {context.Posts.Sum(p => p.Facts.Count)} facts; problem: {context.Problem ?? "none"}\n");
        File.WriteAllText(Path.Combine(outDir, "context-overview.html"), ContextPages.Overview(context));
        var looked = new Dictionary<string, (string Key, string Name)>();
        foreach (var s in data?.Subjects.Where(x => x.Kind == "item") ?? []) looked.TryAdd(ForeverContext.Key(s.Name), (s.Key, s.Name));
        if (context.Posts.OrderByDescending(p => p.Facts.Count).FirstOrDefault() is { } post)
            File.WriteAllText(Path.Combine(outDir, "context-post.html"), ContextPages.Post(post, looked));
        if (data != null)
        {
            var items = data.Subjects.Where(x => x.Kind == "item")
                .Select(x => (Subject: x, Said: context.ForItem(x.Name)))
                .OrderByDescending(x => x.Said.Count(y => !y.Fact.Every)).ThenByDescending(x => x.Subject.Looks).ToList();
            foreach (var (s, said) in items.Where(x => x.Said.Any(y => !y.Fact.Every)).Take(15))
                report.AppendLine($"{s.Name}: {said.Count(y => !y.Fact.Every)} named, {said.Count} in all");
            if (items.FirstOrDefault() is { Subject: { } item, Said: { } itemSaid })
                File.WriteAllText(Path.Combine(outDir, "context-item.html"), ObserverPages.Subject(data, item, itemSaid));
        }
        File.WriteAllText(Path.Combine(outDir, "context-pages.txt"), report.ToString());
        return 0;
    }

    public static int CheckObserver(string? file)
    {
        var report = new StringBuilder();
        try
        {
            var settings = AppSettings.Load();
            settings.ForeverLogsDir ??= AppSettings.DetectForeverLogs(settings.WowLogsDir);
            file ??= ObserverData.FindFile(settings.ForeverLogsDir);
            report.AppendLine($"File: {file ?? "none found"}");
            var data = ObserverData.Load(file);
            if (data == null) { Write("check-observer.txt", report.ToString()); return 2; }
            report.AppendLine($"Saved {data.Saved:yyyy-MM-dd HH:mm:ss}; {data.Subjects.Count} things looked at; {data.Prices.Count} price histories");
            foreach (var g in data.Subjects.GroupBy(x => x.Kind).OrderByDescending(g => g.Count())) report.AppendLine($"  {g.Key}: {g.Count()}");
            report.AppendLine(data.LastScan is { } sc ? $"Last scan {sc.At:yyyy-MM-dd HH:mm}: {sc.Auctions} auctions, {sc.Prices.Count} items" : "No full scan yet");
            report.AppendLine();
            foreach (var s in data.Subjects.Where(x => x.Kind is "item" or "talent").OrderByDescending(x => x.Last).Take(25))
            {
                var first = ObserverData.FirstPricedLook(s);
                var now = s.ItemId is { } id ? data.Latest(id) : null;
                var price = first?.Price is { } was && now != null ? $"{ObserverPages.Money(was)} -> {ObserverPages.Money(now.Min)}" : now != null ? ObserverPages.Money(now.Min) : "";
                report.AppendLine($"{s.Last:dd MMM HH:mm}  {s.Kind,-6} {s.Name,-32} x{s.Looks,-3} {price,-20} {s.LastLook?.Why ?? s.LastLook?.Guess}");
            }
            // the pages themselves, so they can be looked at in a browser
            File.WriteAllText(Path.Combine(AppSettings.Dir, "check-observer.html"), ObserverPages.LookedOverview(data, settings));
            var item = data.Subjects.Where(x => x.Kind == "item").OrderByDescending(x => x.Looks).FirstOrDefault();
            if (item != null) File.WriteAllText(Path.Combine(AppSettings.Dir, "check-observer-item.html"), ObserverPages.Subject(data, item));
            Write("check-observer.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("check-observer.txt", report + $"Error: {e}");
            return 1;
        }
    }

    /// <summary>
    /// --gear-json FILE OUTDIR: the addon's item sweep in FILE as MarketShare sends it, one JSON file per part
    /// (items-1.json...), and gear-json.txt with the counts. Nothing is sent.
    /// </summary>
    public static int GearJson(string[] args)
    {
        var report = new StringBuilder();
        try
        {
            var (file, dir) = (args[1], args[2]);
            if (SavedVariables.Read(file).GetValueOrDefault("MindCollectorObserverDB") is not Dictionary<object, object?> db
                || db.GetValueOrDefault("items") is not Dictionary<object, object?> sweep || sweep.GetValueOrDefault("build") is not string build)
            {
                Write("gear-json.txt", "No item sweep in " + file);
                return 2;
            }
            Directory.CreateDirectory(dir);
            var parts = MarketShare.ItemsJson(sweep, build);
            for (var i = 0; i < parts.Count; i++)
            {
                File.WriteAllText(Path.Combine(dir, $"items-{i + 1}.json"), parts[i], new UTF8Encoding(false));
                using var doc = JsonDocument.Parse(parts[i]);
                report.AppendLine($"Part {i + 1}: {doc.RootElement.GetProperty("items").EnumerateObject().Count()} items, {doc.RootElement.GetProperty("gone").GetArrayLength()} refused, {parts[i].Length:N0} bytes");
            }
            Write("gear-json.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("gear-json.txt", report + $"Error: {e}");
            return 1;
        }
    }

    /// <summary>
    /// --share-market FILE SERVER KEY OUT.lua [REGION REALM FACTION]: the Observer's last scan in FILE as
    /// MarketShare sends it, sent to SERVER with KEY, then that market's pooled prices written to OUT.lua
    /// as the addon would get them (share-market.txt). The market words stand in for a scan saved before
    /// the addon recorded where it was. For checking against a local site; nothing in settings changes.
    /// </summary>
    /// <summary>
    /// --scan-json FILE KEY OUT: one scan of the Observer's saved data (lastScan, prevScan, or otherScans.House) as
    /// the app would send it, written to OUT, sending nothing. For checking a packed scan (0.6.40) reads the same.
    /// </summary>
    public static int ScanJsonOffline(string[] args)
    {
        var (file, key, outFile) = (args[1], args[2], args[3]);
        if (SavedVariables.Read(file).GetValueOrDefault("MindCollectorObserverDB") is not Dictionary<object, object?> db) return 2;
        var parts = key.Split('.');
        var scan = db.GetValueOrDefault(parts[0]) as Dictionary<object, object?>;
        if (parts.Length > 1) scan = scan?.GetValueOrDefault(parts[1]) as Dictionary<object, object?>;
        if (scan == null) return 3;
        var t = scan.GetValueOrDefault("t") switch { long l => l, double d => (long)d, _ => 0L };
        var (json, items) = MarketShare.ScanJson(scan, "US", "", scan.GetValueOrDefault("faction") as string ?? "Horde", t);
        File.WriteAllText(outFile, json);
        return items > 0 ? 0 : 4;
    }

    public static int ShareMarket(string[] args)
    {
        var report = new StringBuilder();
        try
        {
            var (file, server, key, outLua) = (args[1], args[2], args[3], args[4]);
            if (SavedVariables.Read(file).GetValueOrDefault("MindCollectorObserverDB") is not Dictionary<object, object?> db
                || db.GetValueOrDefault("lastScan") is not Dictionary<object, object?> scan)
            {
                Write("share-market.txt", "No lastScan in " + file);
                return 2;
            }
            var region = scan.GetValueOrDefault("region") as string ?? (args.Length > 5 ? args[5] : "US");
            var realm = scan.GetValueOrDefault("realm") as string ?? (args.Length > 6 ? args[6] : "Unknown");
            var faction = scan.GetValueOrDefault("faction") as string ?? (args.Length > 7 ? args[7] : "Horde");
            var t = scan.GetValueOrDefault("t") switch { long l => l, double d => (long)d, _ => 0L };
            var (json, items) = MarketShare.ScanJson(scan, region, realm, faction, t);
            report.AppendLine($"Scan {DateTimeOffset.FromUnixTimeSeconds(t).LocalDateTime:yyyy-MM-dd HH:mm} of {region}/{realm}/{faction}: {items} items, {json.Length:N0} bytes of JSON");
            using var doc0 = JsonDocument.Parse(json);
            var withBands = doc0.RootElement.GetProperty("items").EnumerateArray().Count(r => r.GetArrayLength() == 7);
            report.AppendLine($"  {withBands} items carry time-left bands");
            foreach (var r in doc0.RootElement.GetProperty("items").EnumerateArray().Take(3)) report.AppendLine("  " + r.GetRawText());

            using var api = new ApiClient(server, key);
            var (status, reason) = api.ShareScanAsync(json, CancellationToken.None).GetAwaiter().GetResult();
            report.AppendLine($"Sent: {status}{(reason != null ? " (" + reason + ")" : "")}");
            using var pooled = api.MarketAsync(region, realm, faction, CancellationToken.None).GetAwaiter().GetResult();
            if (pooled == null) { report.AppendLine("No pooled prices came back."); Write("share-market.txt", report.ToString()); return 3; }
            var lua = MarketShare.MarketLua(pooled.RootElement);
            File.WriteAllText(outLua, lua, new UTF8Encoding(false));
            report.AppendLine($"Pooled: {pooled.RootElement.GetProperty("items").EnumerateObject().Count()} items, {pooled.RootElement.GetProperty("players")} players; {lua.Length:N0} chars of Lua in {outLua}");
            Write("share-market.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("share-market.txt", report + $"Error: {e}");
            return 1;
        }
    }

    /// <summary>
    /// --rec-test [SECONDS] [FPS] [wow|everything|none] [MBPS]: the app's own recorder (NativeRecorder) on
    /// the running WoW window for SECONDS (10), into rec-test.mp4 in the data folder; what it captured,
    /// encoded, repeated and dropped, its sound, and this process's CPU time while it ran (rec-test.txt).
    /// </summary>
    public static int RecTest(string[] args)
    {
        var report = new StringBuilder();
        try
        {
            var seconds = args.Length > 1 && int.TryParse(args[1], out var s) ? s : 10;
            var fps = args.Length > 2 && int.TryParse(args[2], out var f) ? f : 60;
            var sound = args.Length > 3 ? args[3] : "wow";
            var mbps = args.Length > 4 && int.TryParse(args[4], out var m) ? m : 25;
            var fine = args.Length > 5 && args[5] == "fine";
            var hwnd = NativeRecorder.FindWow();
            if (hwnd == IntPtr.Zero) { Write("rec-test.txt", "No WoW window found."); return 2; }
            var path = Path.Combine(AppSettings.Dir, "rec-test.mp4");
            var cpu = System.Diagnostics.Process.GetCurrentProcess().TotalProcessorTime;
            var r = NativeRecorder.RecordAsync(hwnd, path, TimeSpan.FromSeconds(seconds), new NativeRecorder.Options(fps, (uint)mbps * 1_000_000, sound, fine)).GetAwaiter().GetResult();
            cpu = System.Diagnostics.Process.GetCurrentProcess().TotalProcessorTime - cpu;
            report.AppendLine($"{r.Width}x{r.Height}, asked {seconds}s at {fps} fps, {mbps} Mbps, sound: {sound}; took {r.Took.TotalSeconds:F1}s");
            report.AppendLine($"WoW drew {r.Captured} frames ({r.Captured / Math.Max(r.Length.TotalSeconds, 0.001):F1} a second); encoded {r.Encoded} at a steady {fps}, {r.Repeated} of them repeats; dropped {r.Dropped}; clock late {r.Late} times");
            report.AppendLine($"video {r.Length.TotalSeconds:F2}s, {r.Encoded / Math.Max(r.Length.TotalSeconds, 0.001):F1} fps encoded, {r.Bytes / 1048576.0:F1} MB ({r.Bytes * 8 / Math.Max(r.Length.TotalSeconds, 0.001) / 1e6:F1} Mbps)");
            report.AppendLine($"this process's CPU time: {cpu.TotalSeconds:F2}s over {r.Took.TotalSeconds:F1}s ({cpu.TotalSeconds / r.Took.TotalSeconds / Environment.ProcessorCount * 100:F1}% of the whole CPU)");
            if (r.Audio != null) report.AppendLine(r.Audio);
            if (r.Error != null) report.AppendLine($"error: {r.Error}");
            // a still from the middle, to see it is the game and not a black or torn frame
            try
            {
                var file = Windows.Storage.StorageFile.GetFileFromPathAsync(path).AsTask().GetAwaiter().GetResult();
                var clip = Windows.Media.Editing.MediaClip.CreateFromFileAsync(file).AsTask().GetAwaiter().GetResult();
                var comp = new Windows.Media.Editing.MediaComposition();
                comp.Clips.Add(clip);
                using var still = comp.GetThumbnailAsync(clip.OriginalDuration / 2, 960, 540, Windows.Media.Editing.VideoFramePrecision.NearestFrame).AsTask().GetAwaiter().GetResult();
                using var input = still.AsStreamForRead();
                using var output = File.Create(Path.Combine(AppSettings.Dir, "rec-test.png"));
                input.CopyTo(output);
                report.AppendLine($"Windows reads it as {clip.OriginalDuration.TotalSeconds:F2}s; still at the middle: rec-test.png");
                foreach (var t in clip.EmbeddedAudioTracks)
                {
                    var p = t.GetAudioEncodingProperties();
                    report.AppendLine($"sound track in the file: {p.Subtype} {p.SampleRate} Hz x{p.ChannelCount}, {p.Bitrate / 1000} kbps");
                }
                if (clip.EmbeddedAudioTracks.Count == 0) report.AppendLine("no sound track in the file");
            }
            catch (Exception e) { report.AppendLine($"still: {e.Message}"); }
            Write("rec-test.txt", report.ToString());
            return r.Error == null ? 0 : 1;
        }
        catch (Exception e)
        {
            Write("rec-test.txt", report + $"Error: {e}");
            return 1;
        }
    }

    /// <summary>
    /// --obs-check [forever] [restart]: Settings' Set up OBS without the window (ObsCheck): sets OBS up
    /// and records a test, a Forever replay save too with "forever". Restarts of OBS are answered no
    /// unless "restart" is given (obs-check.txt).
    /// </summary>
    public static int ObsCheckRun(bool forever, bool restart)
    {
        var report = new StringBuilder();
        try
        {
            var settings = AppSettings.Load();
            var outcome = ObsCheck.SetUpAndTestAsync(settings, forever, q => { report.AppendLine($"asked: {q.Split(Environment.NewLine[^1])[0]} -> {(restart ? "yes" : "no")}"); return restart; },
                line => report.AppendLine("  " + line), CancellationToken.None).GetAwaiter().GetResult();
            report.AppendLine(outcome.Ready ? "READY" : "NOT READY");
            foreach (var l in outcome.Lines) report.AppendLine("= " + l);
            Write("obs-check.txt", report.ToString());
            return outcome.Ready ? 0 : 2;
        }
        catch (Exception e)
        {
            Write("obs-check.txt", report + $"Error: {e}");
            return 1;
        }
    }

    /// <summary>
    /// --obs-audio: read-only, every OBS input that can carry sound, its kind, whether it's muted, its
    /// volume, and a game capture's capture_audio; the special inputs and the current scene's items
    /// (obs-audio.txt). For an echo: the same sound recorded twice, by Game Capture and desktop audio.
    /// </summary>
    public static int ObsAudio()
    {
        var report = new StringBuilder();
        try
        {
            var (obs, message) = ObsSetup.ConnectAsync(false, CancellationToken.None).GetAwaiter().GetResult();
            report.AppendLine(message);
            if (obs == null) { Write("obs-audio.txt", report.ToString()); return 1; }
            using var _ = new DisposeAsyncGuard(obs);
            var ct = CancellationToken.None;
            var special = obs.TryRequestAsync("GetSpecialInputs", null, ct).GetAwaiter().GetResult();
            report.AppendLine($"special: {special}");
            var scene = obs.TryRequestAsync("GetCurrentProgramScene", null, ct).GetAwaiter().GetResult();
            var sceneName = scene?.GetProperty("currentProgramSceneName").GetString();
            report.AppendLine($"scene: {sceneName}");
            if (sceneName != null && obs.TryRequestAsync("GetSceneItemList", new JsonObject { ["sceneName"] = sceneName }, ct).GetAwaiter().GetResult() is { } items)
                foreach (var i in items.GetProperty("sceneItems").EnumerateArray())
                    report.AppendLine($"  item: {i.GetProperty("sourceName")} enabled={i.GetProperty("sceneItemEnabled")}");
            var list = obs.RequestAsync("GetInputList", null, ct).GetAwaiter().GetResult();
            foreach (var input in list.GetProperty("inputs").EnumerateArray())
            {
                var name = input.GetProperty("inputName").GetString()!;
                var kind = input.GetProperty("inputKind").GetString();
                var q = new JsonObject { ["inputName"] = name };
                var mute = obs.TryRequestAsync("GetInputMute", q, ct).GetAwaiter().GetResult();
                var vol = obs.TryRequestAsync("GetInputVolume", new JsonObject { ["inputName"] = name }, ct).GetAwaiter().GetResult();
                var set = obs.TryRequestAsync("GetInputSettings", new JsonObject { ["inputName"] = name }, ct).GetAwaiter().GetResult();
                var tracks = obs.TryRequestAsync("GetInputAudioTracks", new JsonObject { ["inputName"] = name }, ct).GetAwaiter().GetResult();
                var monitor = obs.TryRequestAsync("GetInputAudioMonitorType", new JsonObject { ["inputName"] = name }, ct).GetAwaiter().GetResult();
                report.AppendLine($"{name} [{kind}] muted={mute?.GetProperty("inputMuted")} db={vol?.GetProperty("inputVolumeDb")} tracks={tracks?.GetProperty("inputAudioTracks")} monitor={monitor?.GetProperty("monitorType")}");
                report.AppendLine($"    settings: {set?.GetProperty("inputSettings")}");
            }
            foreach (var key in new[] { "RecTracks", "RecEncoder", "RecFormat2", "RecQuality" })
                report.AppendLine($"profile {key}: {ObsSetup.ProfileParameterAsync(obs, "SimpleOutput", key, ct).GetAwaiter().GetResult()}");
            Write("obs-audio.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("obs-audio.txt", report + $"Error: {e}");
            return 1;
        }
    }

    /// <summary>--file-forever DIR: moves DIR's loose Forever clips into a folder per game (as the app does at start), then lists DIR (file-forever.txt). For a test copy.</summary>
    public static int FileForever(string dir)
    {
        var report = new StringBuilder();
        var moved = ForeverRecorder.FileIntoFolders(dir, l => report.AppendLine("log: " + l));
        report.AppendLine($"moved {moved}");
        foreach (var d in Directory.EnumerateDirectories(dir).OrderBy(x => x))
            report.AppendLine($"{Path.GetFileName(d)}: {Directory.EnumerateFiles(d, "*.mp4").Count()} clips, {Directory.EnumerateFiles(d, "*.json").Count()} timing files");
        report.AppendLine($"loose: {Directory.EnumerateFiles(dir).Count()} files");
        foreach (var v in VideoLibrary.Load(dir).Where(v => v.IsForever).Take(2))
            report.AppendLine($"name {v.Name} -> url {VideoLibrary.Url(v.Name)} -> path {VideoLibrary.FullPath(dir, v.Name)}");
        report.AppendLine($"outside: {VideoLibrary.FullPath(dir, Path.Combine("..", "x.mp4")) ?? "refused"}");
        Write("file-forever.txt", report.ToString());
        return 0;
    }

    /// <summary>--keep-forever-logs LOGS VIDEOS ARCHIVE: ForeverLogKeeper on test copies, then what each game folder holds.</summary>
    public static int KeepForeverLogs(string logs, string videos, string archive)
    {
        var report = new StringBuilder();
        var sw = System.Diagnostics.Stopwatch.StartNew();
        var (pieces, moved) = ForeverLogKeeper.Run(logs, videos, archive, l => report.AppendLine("log: " + l));
        report.AppendLine($"pieces {pieces}, moved {moved}, {sw.Elapsed.TotalSeconds:N1}s");
        foreach (var d in Directory.EnumerateDirectories(videos).OrderBy(x => x))
            foreach (var f in Directory.EnumerateFiles(d, "WoWCombatLog*"))
            {
                var lines = File.ReadLines(f).ToList();
                report.AppendLine($"{Path.GetFileName(d)}\\{Path.GetFileName(f)}: {new FileInfo(f).Length / 1024:N0} KB, {lines.Count} lines, {lines.FirstOrDefault()?[..Math.Min(60, lines[0].Length)]} .. {lines.LastOrDefault()?[..Math.Min(40, lines[^1].Length)]}");
            }
        report.AppendLine($"left in logs: {Directory.EnumerateFiles(logs).Count()}, in archive: {(Directory.Exists(archive) ? Directory.EnumerateFiles(archive).Count() : 0)}");
        Write("keep-forever-logs.txt", report.ToString());
        return 0;
    }

    /// <summary>--fight-groups DIR: how the Fights tab groups the Forever clips in DIR (fight-groups.txt).</summary>
    public static int FightGroups(string dir)
    {
        var report = new StringBuilder();
        foreach (var g in ForeverPages.Groups(VideoLibrary.Load(dir).Where(v => v.IsForever)))
        {
            var (k, d) = ForeverPages.Tally(g);
            report.AppendLine($"{g[0].Fight!.Zone} {ForeverPages.FoughtAt(g[0]):ddd d MMM HH:mm} to {g[^1].Fight!.Last:HH:mm}: {g.Count} fights, {k}-{d}");
        }
        Write("fight-groups.txt", report.ToString());
        return 0;
    }

    private sealed class DisposeAsyncGuard(ObsClient obs) : IDisposable
    {
        public void Dispose() => obs.DisposeAsync().AsTask().GetAwaiter().GetResult();
    }

    /// <summary>
    /// --loudness FILE: the sound track decoded to 16-bit PCM (Windows' own transcoder into a WAV beside
    /// the data folder) and measured: overall loudness (RMS, dBFS) and the peak, per second too (loudness.txt).
    /// </summary>
    public static int Loudness(string path)
    {
        var report = new StringBuilder();
        try
        {
            var src = Windows.Storage.StorageFile.GetFileFromPathAsync(Path.GetFullPath(path)).AsTask().GetAwaiter().GetResult();
            var folder = Windows.Storage.StorageFolder.GetFolderFromPathAsync(AppSettings.Dir).AsTask().GetAwaiter().GetResult();
            var dst = folder.CreateFileAsync("loudness.wav", Windows.Storage.CreationCollisionOption.ReplaceExisting).AsTask().GetAwaiter().GetResult();
            var profile = Windows.Media.MediaProperties.MediaEncodingProfile.CreateWav(Windows.Media.MediaProperties.AudioEncodingQuality.High);
            profile.Audio = Windows.Media.MediaProperties.AudioEncodingProperties.CreatePcm(48000, 2, 16);
            var prepared = new Windows.Media.Transcoding.MediaTranscoder().PrepareFileTranscodeAsync(src, dst, profile).AsTask().GetAwaiter().GetResult();
            if (!prepared.CanTranscode) { Write("loudness.txt", $"cannot decode: {prepared.FailureReason}"); return 1; }
            prepared.TranscodeAsync().AsTask().GetAwaiter().GetResult();
            var bytes = File.ReadAllBytes(dst.Path);
            var data = 44;
            for (var i = 12; i + 8 < bytes.Length; i += 8 + BitConverter.ToInt32(bytes, i + 4))
                if (bytes[i] == 'd' && bytes[i + 1] == 'a' && bytes[i + 2] == 't' && bytes[i + 3] == 'a') { data = i + 8; break; }
            var samples = (bytes.Length - data) / 2;
            double sum = 0, peak = 0, secSum = 0;
            var perSecond = new List<string>();
            for (var i = 0; i < samples; i++)
            {
                var v = BitConverter.ToInt16(bytes, data + i * 2) / 32768.0;
                sum += v * v; secSum += v * v;
                peak = Math.Max(peak, Math.Abs(v));
                if ((i + 1) % 96000 == 0) { perSecond.Add($"{10 * Math.Log10(secSum / 96000 + 1e-12):F1}"); secSum = 0; }
            }
            report.AppendLine($"{Path.GetFileName(path)}: {samples / 96000.0:F1}s of sound, loudness {10 * Math.Log10(sum / Math.Max(samples, 1) + 1e-12):F1} dBFS, peak {20 * Math.Log10(peak + 1e-12):F1} dBFS");
            report.AppendLine("each second (dBFS): " + string.Join(" ", perSecond));
            Write("loudness.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("loudness.txt", report + $"Error: {e.Message}");
            return 1;
        }
    }

    /// <summary>--probe FILE: a video's size, frame rate, bitrate and sound as Windows reads them, and a still from its middle (probe.txt, probe.png).</summary>
    public static int Probe(string path, bool full = false)
    {
        var report = new StringBuilder();
        try
        {
            var file = Windows.Storage.StorageFile.GetFileFromPathAsync(path).AsTask().GetAwaiter().GetResult();
            var clip = Windows.Media.Editing.MediaClip.CreateFromFileAsync(file).AsTask().GetAwaiter().GetResult();
            var v = clip.GetVideoEncodingProperties();
            var bytes = new FileInfo(path).Length;
            report.AppendLine($"{Path.GetFileName(path)}: {clip.OriginalDuration.TotalSeconds:F2}s, {bytes / 1048576.0:F1} MB ({bytes * 8 / clip.OriginalDuration.TotalSeconds / 1e6:F1} Mbps overall)");
            report.AppendLine($"video: {v.Subtype} {v.Width}x{v.Height}, {v.FrameRate.Numerator / (double)Math.Max(v.FrameRate.Denominator, 1):F2} fps, profile {v.ProfileId}, {v.Bitrate / 1e6:F1} Mbps");
            foreach (var t in clip.EmbeddedAudioTracks)
            {
                var a = t.GetAudioEncodingProperties();
                report.AppendLine($"sound: {a.Subtype} {a.SampleRate} Hz x{a.ChannelCount}, {a.Bitrate / 1000} kbps");
            }
            var comp = new Windows.Media.Editing.MediaComposition();
            comp.Clips.Add(clip);
            using var still = comp.GetThumbnailAsync(clip.OriginalDuration / 2, full ? (int)v.Width : 960, full ? (int)v.Height : 540, Windows.Media.Editing.VideoFramePrecision.NearestFrame).AsTask().GetAwaiter().GetResult();
            using var input = still.AsStreamForRead();
            using var output = File.Create(Path.Combine(AppSettings.Dir, "probe.png"));
            input.CopyTo(output);
            Write("probe.txt", report.ToString());
            return 0;
        }
        catch (Exception e)
        {
            Write("probe.txt", report + $"Error: {e.Message}");
            return 1;
        }
    }

    private static void Write(string name, string text)
    {
        Directory.CreateDirectory(AppSettings.Dir);
        File.WriteAllText(Path.Combine(AppSettings.Dir, name), text);
    }
}
