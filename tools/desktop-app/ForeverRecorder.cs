using System.Globalization;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;

namespace MindCollector.Desktop;

/// <summary>
/// Saves each PvP fight in WoW Forever with OBS (2026-11-06).
///
/// **Why a replay buffer.** WoW holds a fight's lines in memory and writes them only when combat
/// ends, so nothing on disk says a fight has started (measured with a probe addon: seven writes, each
/// 0.3-0.5s after a fight ended, none during one; turning logging off and on reuses the same file).
/// So the app cannot start OBS at the first hit. It runs OBS's replay buffer instead, which keeps the
/// last <see cref="AppSettings.ForeverBufferSeconds"/> (ten minutes) of video in memory and writes
/// nothing until asked, and asks for it FightFinder.Gap after the fight's last hit.
///
/// **Cut to the fight** (the same day, Chriso: "only hold 1 min before then continue till the fight is
/// over"). The saved clip is then cut (ClipCutter) to <see cref="AppSettings.ForeverLeadSeconds"/>
/// before the first hit to <see cref="AppSettings.ForeverTailSeconds"/> after the last, so a 20s duel
/// is about a minute and a half and a six-minute brawl is whole. The full clip and its timing file
/// are written first and replaced only once the cut has worked, so a failed cut leaves the full clip.
/// A fight longer than the buffer less Gap loses its start, and the timing file says so.
///
/// **Lining up.** The full clip ends when OBS was asked to save it (this PC's clock, the log's clock
/// too) and its length is read from the MP4 itself, so it starts at (asked - length). The cut starts
/// exactly its trim later. The fight's first line minus the start is where it begins in the video, as
/// rounds are for arena videos.
///
/// The replay buffer runs only while Forever is open, and is stopped when it closes if the app
/// started it. A replay buffer the player started is used and left running.
/// </summary>
public sealed class ForeverRecorder : IDisposable
{
    private readonly AppSettings _settings;
    private readonly Action<string> _log;
    private readonly System.Threading.Timer _timer;
    private readonly FightFinder _finder = new();

    private string? _file;
    private long _offset;
    private readonly List<byte> _carry = [];
    private int _busy;
    private int _ticks;
    private bool _wasRunning;
    private bool _disposed;

    private ObsClient? _obs;
    private bool _bufferOn;
    private bool _ours;
    private string? _restoreScene; // the player's own OBS scene, while the app's WoW scene feeds the buffer
    private DateTime _retryAfter = DateTime.MinValue;
    private TaskCompletionSource<string>? _saved;

    /// <summary>A fight was saved into the videos folder.</summary>
    public event Action? Saved;

    /// <summary>Forever's Logs folder was found while the app ran (its addon is still to be put in).</summary>
    public event Action? LogsFound;

    /// <summary>Why the replay buffer is not running, when Forever is open and it should be; null otherwise.</summary>
    public string? Problem { get; private set; }

    public ForeverRecorder(AppSettings settings, Action<string> log)
    {
        _settings = settings;
        _log = log;
        _timer = new System.Threading.Timer(_ => _ = TickAsync(), null, Timeout.Infinite, Timeout.Infinite);
    }

    public void Start()
    {
        // A cut the app was closed in the middle of leaves its half-written file: none runs yet, so any there is left over.
        try
        {
            var dir = Recorder.VideosDir(_settings);
            if (Directory.Exists(dir))
            {
                foreach (var f in Directory.EnumerateFiles(dir, "Forever *.cutting", SearchOption.AllDirectories)) File.Delete(f);
                // OBS's clip of a fight that went on, waiting beside the clip it was to make longer (0.6.47)
                foreach (var f in Directory.EnumerateFiles(dir, "Forever *.raw", SearchOption.AllDirectories)) File.Delete(f);
                FileIntoFolders(dir, _log);
            }
        }
        catch { }
        if (!ForeverRunning()) KeepLogs();
        _timer.Change(1000, 1000);
    }

    private int _keeping;

    /// <summary>Forever's finished logs off WoW's drive (ForeverLogKeeper), in the background: only while Forever is closed.</summary>
    private void KeepLogs()
    {
        if (!_settings.Plays(Games.Forever) || !_settings.MoveForeverLogs || Interlocked.Exchange(ref _keeping, 1) == 1) return;
        _ = Task.Run(() =>
        {
            try { if (!ForeverRunning()) ForeverLogKeeper.Run(_settings, _log); }
            catch (Exception e) { _log($"Keeping Forever's logs: {e.Message}"); }
            // the games' log pieces just written, and any not sent before, to the website (0.6.47)
            try { ForeverFightShare.SendAsync(_settings, _log, CancellationToken.None).GetAwaiter().GetResult(); }
            catch (Exception e) { _log($"Sending Forever fights: {e.Message}"); }
            finally { Interlocked.Exchange(ref _keeping, 0); }
        });
    }

    /// <summary>
    /// Clips from before 0.6.19, loose in the videos folder, moved into their games' folders (the
    /// Fights tab's grouping), each with its timing file. A clip that can't be moved (playing) stays.
    /// </summary>
    internal static int FileIntoFolders(string dir, Action<string> log)
    {
        var loose = VideoLibrary.Load(dir).Where(v => v.IsForever && v.Fight != null && Path.GetDirectoryName(v.Name) is not { Length: > 0 }).ToList();
        var moved = 0;
        foreach (var game in ForeverPages.Groups(loose))
        {
            var folder = Path.Combine(dir, ForeverPages.FolderName(game[0].Fight!.First, game[0].Fight!.Zone));
            Directory.CreateDirectory(folder);
            foreach (var v in game)
                try
                {
                    var from = Path.Combine(dir, v.Name);
                    File.Move(from, Path.Combine(folder, v.Name));
                    if (File.Exists(from + Recorder.SidecarSuffix)) File.Move(from + Recorder.SidecarSuffix, Path.Combine(folder, v.Name + Recorder.SidecarSuffix));
                    moved++;
                }
                catch (Exception e) { log($"Could not move {v.Name} into its game's folder: {e.Message}"); }
        }
        if (moved > 0) log($"Moved {moved} Forever clip{(moved == 1 ? "" : "s")} into a folder for each game.");
        return moved;
    }

    /// <summary>The folder this fight's clip goes in: the last clip's, when it's the same game, else a new one.</summary>
    private static string GameFolder(string dir, FightFinder.Fight fight)
    {
        var prev = VideoLibrary.Load(dir).Where(v => v.IsForever && v.Fight != null).MaxBy(v => v.Fight!.First);
        if (prev != null && Path.GetDirectoryName(prev.Name) is { Length: > 0 } folder
            && ForeverPages.SameGame(prev.Fight!.Zone, prev.Fight.Entered, prev.Fight.Last, fight.Zone, fight.Entered, fight.First))
            return Path.Combine(dir, folder);
        return Path.Combine(dir, ForeverPages.FolderName(fight.First, fight.Zone));
    }

    /// <summary>The next fight will be saved: OBS's replay buffer runs.</summary>
    public bool Ready => _bufferOn;

    /// <summary>How much video is held, in seconds.</summary>
    public int HeldSeconds => _settings.ForeverBufferSeconds;

    public static bool ForeverRunning() => WowRegistry.RunningForever().Any();

    private async Task TickAsync()
    {
        if (_disposed || Interlocked.Exchange(ref _busy, 1) == 1) return;
        try
        {
            if (!_settings.RecordForever || !_settings.Plays(Games.Forever))
            {
                _file = null;
                if (_bufferOn) await StopBufferAsync("recording Forever fights was turned off");
                return;
            }

            _ticks++;
            // Not found yet: the running game every tick, the whole search once a minute.
            if (_settings.ForeverLogsDir == null && (ForeverRunning() || _ticks % 60 == 1))
            {
                _settings.ForeverLogsDir = AppSettings.DetectForeverLogs(_settings.WowLogsDir);
                // Found after the app started (Forever installed or first opened later): its addon,
                // which turns the log on, goes in now, or no fight would ever be written down.
                if (_settings.ForeverLogsDir != null) LogsFound?.Invoke();
            }
            var running = ForeverRunning();
            // OBS closed or crashed under a running buffer (14 Nov): the app went on believing it ran,
            // the next save said "not running" and left it so, and no fight was saved again until the app
            // restarted. Noticed here instead, so the next tick opens OBS and starts it again.
            if (_bufferOn && _obs is not { Connected: true })
            {
                _bufferOn = false;
                _ours = false;
                _log("OBS went away while its replay buffer was running (closed, or it crashed)." + (running ? " Opening it and starting the buffer again." : ""));
            }
            var fights = ReadLog();
            if (_finder.Due(DateTime.Now) is { } due) fights.Add(due);

            if (running && !_bufferOn && DateTime.Now >= _retryAfter) await StartBufferAsync();
            foreach (var fight in fights) await SaveAsync(fight);

            if (!running && _bufferOn && _finder.Current == null) await StopBufferAsync("WoW Forever closed");
            // Forever closed and its last fight saved: its log is finished, so it can leave WoW's folder.
            if (running) _wasRunning = true;
            else if (_wasRunning && _finder.Current == null) { _wasRunning = false; KeepLogs(); }
        }
        catch (Exception e)
        {
            _log($"Forever recording: {e.Message}");
        }
        finally
        {
            Interlocked.Exchange(ref _busy, 0);
        }
    }

    // ---------------------------------------------------------------- the log

    /// <summary>The fights the new lines showed to be over. A log already there when the app starts is read from its end.</summary>
    private List<FightFinder.Fight> ReadLog()
    {
        var fights = new List<FightFinder.Fight>();
        var dir = _settings.ForeverLogsDir;
        if (string.IsNullOrEmpty(dir) || !Directory.Exists(dir)) return fights;
        // The folder is listed every fifth second, not every one: a new log file (WoW opened again)
        // is caught within that, and the known file's size check is all the other ticks need.
        var newest = _file != null && _ticks % 5 != 0 && File.Exists(_file) ? new FileInfo(_file)
            : new DirectoryInfo(dir).GetFiles("WoWCombatLog*.txt").OrderByDescending(f => f.LastWriteTimeUtc).FirstOrDefault();
        if (newest == null) return fights;

        if (!string.Equals(newest.FullName, _file, StringComparison.OrdinalIgnoreCase))
        {
            // First look: start at the end, so old fights are never saved. A new file: from its start.
            _offset = _file == null ? newest.Length : 0;
            _file = newest.FullName;
            _carry.Clear();
        }

        using var fs = new FileStream(newest.FullName, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete);
        if (fs.Length < _offset) { _offset = 0; _carry.Clear(); }
        if (fs.Length == _offset) return fights;
        fs.Seek(_offset, SeekOrigin.Begin);
        var bytes = new byte[Math.Min(fs.Length - _offset, 64L * 1024 * 1024)];
        var read = fs.Read(bytes, 0, bytes.Length);
        _offset += read;

        var start = 0;
        for (var i = 0; i < read; i++)
        {
            if (bytes[i] != (byte)'\n') continue;
            string line;
            if (_carry.Count > 0)
            {
                _carry.AddRange(new ArraySegment<byte>(bytes, start, i - start));
                line = Encoding.UTF8.GetString(_carry.ToArray());
                _carry.Clear();
            }
            else line = Encoding.UTF8.GetString(bytes, start, i - start);
            start = i + 1;
            if (_finder.Feed(line.TrimEnd('\r')) is { } f) fights.Add(f);
        }
        if (start < read) _carry.AddRange(new ArraySegment<byte>(bytes, start, read - start));
        return fights;
    }

    // ---------------------------------------------------------------- OBS

    private async Task<bool> ConnectAsync(CancellationToken ct)
    {
        if (_obs is { Connected: true }) return true;
        if (_obs != null) { await _obs.DisposeAsync(); _obs = null; }
        // A closed OBS builds its replay buffer only if its profile says so as it starts.
        if (!ObsSetup.Running() && ObsSetup.EnableReplayBufferInProfile(_settings.ForeverBufferSeconds, out var set) && !set.Contains("already"))
            _log(set);
        var (client, message) = await ObsSetup.ConnectAsync(openIfClosed: true, ct);
        if (client == null)
        {
            Problem = message;
            return false;
        }
        _obs = client;
        _obs.ReplayBufferSaved += path => _saved?.TrySetResult(path);
        _obs.ReplayBufferStateChanged += on =>
        {
            // Stopped from OBS's own window (14 Nov): the app believed it still ran, and every fight
            // after was lost without a word. A stop of the app's own asking has _bufferOn off already.
            if (on || !_bufferOn) return;
            _bufferOn = false;
            _ours = false;
            _retryAfter = DateTime.Now.AddSeconds(10);
            _log("OBS's replay buffer was stopped while WoW Forever is open. Starting it again in a moment.");
        };
        return true;
    }

    private async Task StartBufferAsync()
    {
        // long enough for a restart of OBS below (closing ~5s, opening and answering up to 30s)
        using var ct = new CancellationTokenSource(TimeSpan.FromSeconds(120));
        if (!await ConnectAsync(ct.Token))
        {
            _log($"Could not start OBS's replay buffer for WoW Forever: {Problem}");
            _retryAfter = DateTime.Now.AddMinutes(2);
            return;
        }
        if (_settings.ObsGameCapture && _restoreScene == null)
        {
            var (prior, note) = await ObsSetup.UseWowSceneAsync(_obs!, _settings, ct.Token);
            _restoreScene = prior;
            if (note != null) _log(note);
        }
        var (ours, problem, needsRestart) = await ObsSetup.StartReplayBufferAsync(_obs!, _settings.ForeverBufferSeconds, ct.Token);
        // OBS builds its replay buffer only as it starts (Cbags, 12 Nov: "close OBS and open it again").
        // The app does that itself now, unless OBS is recording or streaming something.
        if (needsRestart && !await ObsCheck.BusyAsync(_obs!, ct.Token))
        {
            _log("OBS's replay buffer was off: restarting OBS to turn it on (it wasn't recording or streaming).");
            await _obs!.DisposeAsync();
            _obs = null;
            var (restarted, why) = await ObsCheck.RestartAsync(() => ObsSetup.EnableReplayBufferInProfile(_settings.ForeverBufferSeconds, out _), ct.Token);
            if (restarted && await ConnectAsync(ct.Token))
            {
                if (_settings.ObsGameCapture)
                {
                    var (prior, note) = await ObsSetup.UseWowSceneAsync(_obs!, _settings, ct.Token);
                    _restoreScene ??= prior;
                    if (note != null) _log(note);
                }
                (ours, problem, needsRestart) = await ObsSetup.StartReplayBufferAsync(_obs!, _settings.ForeverBufferSeconds, ct.Token);
            }
            else problem = restarted ? Problem : why;
        }
        if (problem != null)
        {
            Problem = problem;
            _log(problem);
            _retryAfter = DateTime.Now.AddMinutes(2);
            return;
        }
        _bufferOn = true;
        _ours = ours;
        Problem = null;
        _log(ours
            ? $"WoW Forever is open: OBS's replay buffer is running ({_settings.ForeverBufferSeconds}s). Each PvP fight is saved when it ends."
            : "WoW Forever is open: using the replay buffer already running in OBS. Each PvP fight is saved when it ends.");
    }

    private async Task StopBufferAsync(string reason)
    {
        _bufferOn = false;
        if (_ours && _obs is { Connected: true } obs)
        {
            using var ct = new CancellationTokenSource(TimeSpan.FromSeconds(15));
            await obs.TryRequestAsync("StopReplayBuffer", null, ct.Token);
            _log($"Stopped OBS's replay buffer ({reason}).");
        }
        if (_obs is { Connected: true } still)
        {
            using var ct = new CancellationTokenSource(TimeSpan.FromSeconds(15));
            await ObsSetup.RestoreSceneAsync(still, _restoreScene, _settings, ct.Token);
        }
        _restoreScene = null;
        _ours = false;
        if (_obs != null) { await _obs.DisposeAsync(); _obs = null; }
    }

    private async Task SaveAsync(FightFinder.Fight fight)
    {
        var what = $"PvP fight at {fight.First:HH:mm:ss} {fight.Title()}";
        var (path, asked) = await SaveWithObsAsync(what);
        if (path == null) return;

        // OBS says "saved" as the file closes; its header can be a moment behind on a slow disk. Without
        // a length the clip's start is guessed from the buffer setting and it is never cut, so a few tries.
        var length = Mp4.Duration(path);
        for (var tries = 0; length == null && tries < 5; tries++)
        {
            await Task.Delay(400);
            length = Mp4.Duration(path);
        }
        var clipStart = asked - (length ?? TimeSpan.FromSeconds(HeldSeconds));

        // More of a fight already saved (0.6.47, FightFinder): its clip is made longer, from the same start.
        if (fight.SavedAs != null)
        {
            var why = WhyNotLonger(fight, clipStart, length);
            if (why == null)
            {
                MakeLonger(fight, path, clipStart, asked, length!.Value, what);
                return;
            }
            _log($"The {what} went on after it was saved, but {why}: the rest is the next clip.");
            fight.KeepOnlyContinuation();
            what = $"PvP fight at {fight.First:HH:mm:ss} {fight.Title()}";
        }

        var dir = Recorder.VideosDir(_settings);
        Directory.CreateDirectory(dir);
        var folder = GameFolder(dir, fight);
        var target = Path.Combine(folder, $"Forever {fight.First:yyyy-MM-dd HH-mm-ss}{Path.GetExtension(path)}");
        try { Directory.CreateDirectory(folder); await Task.Run(() => File.Move(path, target, overwrite: false)); path = target; }
        catch (Exception e) { _log($"Could not move the clip into {folder}: {e.Message}"); }
        fight.SavedAs = path;

        var shot = fight.Snapshot();
        WriteSidecar(path, shot, clipStart, asked, exact: length != null);
        var mb = new FileInfo(path).Length / 1048576.0;
        var lost = fight.First < clipStart ? $" Its first {(clipStart - fight.First).TotalSeconds:N0}s were before the replay: hold more minutes (ForeverBufferSeconds) to keep longer fights whole." : "";
        _log($"Saved the {what}: {Path.GetFileName(path)} ({mb:N0} MB, {(length ?? TimeSpan.Zero).TotalSeconds:N0}s).{lost}");
        Saved?.Invoke();

        // The cut runs on its own, so the next fight is never kept waiting; cuts run one after another, in order.
        if (length is { } full)
        {
            var video = path;
            Queue(() => CutAsync(video, shot, clipStart, asked, full, what));
        }
        else Recorder.KeepWithinLimit(_settings, dir, path, _log);
    }

    /// <summary>Why the saved clip of a fight that went on can't simply be made longer; null when it can.</summary>
    private string? WhyNotLonger(FightFinder.Fight fight, DateTime clipStart, TimeSpan? length)
    {
        var clip = fight.SavedAs!;
        if (length == null) return "OBS's new clip had no length to cut by";
        if (!File.Exists(clip)) return "its clip is gone (deleted or moved)";
        if (fight.First - TimeSpan.FromSeconds(_settings.ForeverLeadSeconds) < clipStart - TimeSpan.FromSeconds(1))
            return $"its start is no longer in OBS's replay ({HeldSeconds / 60} minutes)";
        try
        {
            if (File.Exists(clip + Recorder.SidecarSuffix) && JsonNode.Parse(File.ReadAllText(clip + Recorder.SidecarSuffix)) is JsonObject o && o.ContainsKey("trimmed"))
                return "you trimmed its clip";
        }
        catch { }
        return null;
    }

    /// <summary>
    /// The fight went on after its clip was saved: OBS's new clip (which still holds the start) is cut to the
    /// whole fight and takes the old clip's place and name, keeping the name and star the player gave it.
    /// </summary>
    private void MakeLonger(FightFinder.Fight fight, string saved, DateTime clipStart, DateTime clipEnd, TimeSpan full, string what)
    {
        var target = fight.SavedAs!;
        // Beside the clip, so a start after a crash clears it away (Start). A name of its own each time (0.7.0): a
        // fight that went on twice used the same one, so the second save replaced the file the first was still being
        // cut from ("the handle with which this oplock..."), and the first then deleted it ("cannot find the file").
        var raw = $"{target}.{DateTime.Now:HHmmssfff}.raw";
        try { File.Move(saved, raw, overwrite: true); }
        catch (Exception e) { _log($"Could not move OBS's clip beside the one it makes longer: {e.Message}"); raw = saved; }
        var shot = fight.Snapshot();
        Queue(() => LongerAsync(fight, shot, raw, target, clipStart, clipEnd, full, what));
    }

    private async Task LongerAsync(FightFinder.Fight live, FightFinder.Fight fight, string raw, string target, DateTime clipStart, DateTime clipEnd, TimeSpan full, string what)
    {
        var temp = target + ".cutting";
        try
        {
            var (fromStart, fromEnd) = Trim(fight, clipStart, clipEnd);
            var started = DateTime.Now;
            if (fromStart + fromEnd < TimeSpan.FromSeconds(10)) File.Move(raw, temp, overwrite: true);
            else
            {
                var why = await ClipCutter.CutAsync(raw, temp, fromStart, fromEnd, full);
                if (why != null || !File.Exists(temp))
                {
                    _log($"Could not make the clip of the {what} longer ({why ?? "the cut was not written"}); its first part stays as it was.");
                    return;
                }
            }
            var cutLength = Mp4.Duration(temp);
            var expected = full - fromStart - fromEnd;
            try { File.Move(temp, target, overwrite: true); }
            catch (IOException)
            {
                // open in the window, or another program: the longer clip goes beside it rather than be lost
                var beside = Path.Combine(Path.GetDirectoryName(target)!, Path.GetFileNameWithoutExtension(target) + " longer" + Path.GetExtension(target));
                File.Move(temp, beside, overwrite: true);
                _log($"The clip of the {what} was in use, so its longer version is beside it: {Path.GetFileName(beside)}.");
                if (ReferenceEquals(live.SavedAs, target)) live.SavedAs = beside;
                target = beside;
            }
            var start = clipStart + fromStart;
            WriteSidecar(target, fight, start, start + (cutLength ?? expected), exact: cutLength != null);
            _log($"The {what} went on: its clip is now {(cutLength ?? expected).TotalSeconds:N0}s, {(fight.First - TimeSpan.FromSeconds(_settings.ForeverLeadSeconds)):HH:mm:ss} to {(fight.Last + TimeSpan.FromSeconds(_settings.ForeverTailSeconds)):HH:mm:ss} ({(DateTime.Now - started).TotalSeconds:N0}s to cut).");
            Saved?.Invoke();
        }
        catch (Exception e)
        {
            _log($"Could not make the clip of the {what} longer: {e.Message}. Its first part stays as it was.");
        }
        finally
        {
            try { if (File.Exists(raw)) File.Delete(raw); } catch { }
            try { if (File.Exists(temp)) File.Delete(temp); } catch { }
            Recorder.KeepWithinLimit(_settings, Path.GetDirectoryName(target)!, target, _log);
        }
    }

    /// <summary>How much to take off a saved clip's start and end: the lead before the first hit, the tail after the last.</summary>
    private (TimeSpan FromStart, TimeSpan FromEnd) Trim(FightFinder.Fight fight, DateTime clipStart, DateTime clipEnd)
    {
        var fromStart = fight.First - TimeSpan.FromSeconds(_settings.ForeverLeadSeconds) - clipStart;
        var fromEnd = clipEnd - (fight.Last + TimeSpan.FromSeconds(_settings.ForeverTailSeconds));
        return (fromStart < TimeSpan.Zero ? TimeSpan.Zero : fromStart, fromEnd < TimeSpan.Zero ? TimeSpan.Zero : fromEnd);
    }

    private readonly object _queueGate = new();

    /// <summary>Cuts run one at a time and in the order asked, so a clip made longer is never overwritten by its own first cut finishing late.</summary>
    private void Queue(Func<Task> work)
    {
        lock (_queueGate)
            _lastCut = _lastCut.ContinueWith(_ => work(), CancellationToken.None, TaskContinuationOptions.None, TaskScheduler.Default).Unwrap();
    }

    /// <summary>OBS saves its buffer and says where: the file, and when the save was asked (the clip's last frame).</summary>
    private async Task<(string? Path, DateTime Asked)> SaveWithObsAsync(string what)
    {
        var asked = DateTime.Now;
        if (!_bufferOn || _obs is not { Connected: true } obs)
        {
            _bufferOn = false; // not connected: the next tick starts it again, rather than failing every fight
            _log($"Did not save the {what}: OBS's replay buffer is not running{(Problem != null ? $" ({Problem})" : "")}.");
            return (null, asked);
        }

        using var ct = new CancellationTokenSource(TimeSpan.FromSeconds(60));
        _saved = new TaskCompletionSource<string>(TaskCreationOptions.RunContinuationsAsynchronously);
        asked = DateTime.Now;
        try { await obs.RequestAsync("SaveReplayBuffer", null, ct.Token); }
        catch (ObsClient.ObsException e)
        {
            _log($"Did not save the {what}: {e.Message}");
            if (!obs.Connected) _bufferOn = false;
            return (null, asked);
        }

        string? path;
        try { path = await _saved.Task.WaitAsync(TimeSpan.FromSeconds(30)); }
        catch (TimeoutException)
        {
            var last = await obs.TryRequestAsync("GetLastReplayBufferReplay", null, ct.Token);
            path = last is { } l && l.TryGetProperty("savedReplayPath", out var p) ? p.GetString() : null;
        }
        if (path == null || !File.Exists(path))
        {
            _log($"OBS did not say where it saved the {what}.");
            return (null, asked);
        }
        return (path, asked);
    }

    private Task _lastCut = Task.CompletedTask;

    /// <summary>
    /// The saved clip cut to the lead before the first hit and the tail after the last. The full clip
    /// and its timing file stay until the cut is written, then the cut takes their name.
    /// </summary>
    private async Task CutAsync(string video, FightFinder.Fight fight, DateTime clipStart, DateTime clipEnd, TimeSpan full, string what)
    {
        var (fromStart, fromEnd) = Trim(fight, clipStart, clipEnd);
        if (fromStart + fromEnd < TimeSpan.FromSeconds(10)) { Recorder.KeepWithinLimit(_settings, Path.GetDirectoryName(video)!, video, _log); return; }
        if (!File.Exists(video)) return;   // deleted before its turn came

        try
        {
            var temp = video + ".cutting";
            var started = DateTime.Now;
            var why = await ClipCutter.CutAsync(video, temp, fromStart, fromEnd, full);
            if (why != null || !File.Exists(temp))
            {
                _log($"Kept the whole clip of the {what}: {why ?? "the cut was not written"}.");
                return;
            }
            var cutLength = Mp4.Duration(temp);
            var expected = full - fromStart - fromEnd;
            var before = new FileInfo(video).Length;
            File.Move(temp, video, overwrite: true);
            var start = clipStart + fromStart;
            WriteSidecar(video, fight, start, start + (cutLength ?? expected), exact: cutLength != null);
            _log($"Cut the {what} to {(cutLength ?? expected).TotalSeconds:N0}s ({before / 1048576.0:N0} MB to {new FileInfo(video).Length / 1048576.0:N0} MB, "
                + $"{(DateTime.Now - started).TotalSeconds:N0}s to cut; expected {expected.TotalSeconds:F2}s, the file says {cutLength?.TotalSeconds.ToString("F2", CultureInfo.InvariantCulture) ?? "?"}s).");
            Saved?.Invoke();
        }
        catch (Exception e)
        {
            _log($"Kept the whole clip of the {what}: the cut failed ({e.Message}).");
            try { File.Delete(video + ".cutting"); } catch { }
        }
        finally
        {
            Recorder.KeepWithinLimit(_settings, Path.GetDirectoryName(video)!, video, _log);
        }
    }

    private static string Clock(DateTime t) => t.ToString("yyyy-MM-dd HH:mm:ss.fff", CultureInfo.InvariantCulture);

    private void WriteSidecar(string video, FightFinder.Fight fight, DateTime clipStart, DateTime clipEnd, bool exact)
    {
        // A clip written again (cut, or made longer) keeps what the player gave it and the log it came from.
        JsonObject? before = null;
        try { if (File.Exists(video + Recorder.SidecarSuffix)) before = JsonNode.Parse(File.ReadAllText(video + Recorder.SidecarSuffix)) as JsonObject; }
        catch { }
        var json = new JsonObject
        {
            ["format"] = 1,
            ["app"] = $"MindCollector {Application.ProductVersion.Split('+')[0]}",
            ["game"] = "forever",
            ["video"] = Path.GetFileName(video),
            ["clock"] = "local time on this PC, the same clock as the combat log's own timestamps",
            // The clip's first frame: when OBS was asked to save, less the clip's length (from the MP4, or the buffer's setting when it could not be read).
            ["recordingStarted"] = Clock(clipStart),
            ["recordingStopped"] = Clock(clipEnd),
            ["timing"] = exact ? "clip length read from the file" : "clip length assumed from the buffer setting",
            ["bracket"] = $"Forever: {fight.Title()}" + (fight.Zone != null ? $" · {fight.Zone}" : ""),
            ["log"] = before?["log"]?.GetValue<string>() ?? (_file != null ? Path.GetFileName(_file) : null),
            // The fight's first PvP line, so the Videos tab has a button to jump to it.
            ["rounds"] = new JsonArray(Clock(fight.First)),
            ["fight"] = new JsonObject
            {
                ["first"] = Clock(fight.First),
                ["last"] = Clock(fight.Last),
                ["lines"] = fight.Lines,
                ["zone"] = fight.Zone,
                ["entered"] = fight.Entered is { } entered ? Clock(entered) : null,
                ["opponents"] = new JsonArray(fight.Opponents.Select(o => (JsonNode)o).ToArray()),
                ["killed"] = new JsonArray(fight.Killed.Select(o => (JsonNode)o).ToArray()),
                ["youDied"] = fight.YouDied,
                ["startCutOff"] = fight.First < clipStart,
                // more than 1: the fight went on after it was first saved, and the clip was made longer
                ["saves"] = fight.Handed,
            },
        };
        foreach (var keep in new[] { "title", "starred" })
            if (before?[keep] is { } value) json[keep] = value.DeepClone();
        try { File.WriteAllText(video + Recorder.SidecarSuffix, json.ToJsonString(new JsonSerializerOptions { WriteIndented = true })); }
        catch (Exception e) { _log($"Could not write the clip's timing file: {e.Message}"); }
    }

    /// <summary>
    /// For --replay-test: start the buffer, wait, save one clip as a fight would be, and stop. With
    /// <paramref name="goesOn"/> (--longer), the fight then goes on for that long and is saved again, as
    /// a fight whose rest came later would be: the one clip is made longer.
    /// </summary>
    public async Task<string?> TestAsync(TimeSpan wait, TimeSpan? goesOn = null)
    {
        await StartBufferAsync();
        if (!_bufferOn) return null;
        await Task.Delay(wait);
        var now = DateTime.Now;
        var fight = new FightFinder.Fight { First = now - TimeSpan.FromSeconds(Math.Min(10, wait.TotalSeconds / 2)), Last = now, Lines = 1, Zone = "Test", Handed = 1 };
        fight.Opponents.Add("Test-Clip-Test-US");
        await SaveAsync(fight);
        if (goesOn is { } more)
        {
            await _lastCut;
            await Task.Delay(more);
            fight.ContinuedAt = DateTime.Now - TimeSpan.FromSeconds(1);
            fight.LinesBefore = fight.Lines;
            fight.Last = DateTime.Now;
            fight.Lines++;
            fight.Handed++;
            await SaveAsync(fight);
        }
        await StopBufferAsync("the test ended");
        await _lastCut;
        return fight.SavedAs;
    }

    public void Dispose()
    {
        if (_disposed) return;
        _disposed = true;
        _timer.Dispose();
        try
        {
            Task.Run(async () =>
            {
                var until = DateTime.UtcNow.AddSeconds(5);
                while (Volatile.Read(ref _busy) == 1 && DateTime.UtcNow < until) await Task.Delay(50);
                if (_bufferOn) await StopBufferAsync("the app was closed");
            }).Wait(TimeSpan.FromSeconds(20));
        }
        catch { }
    }
}

/// <summary>An MP4's length, from its movie header (moov > mvhd), with no library. Null when it is not an MP4 or has no header yet.</summary>
internal static class Mp4
{
    public static TimeSpan? Duration(string path)
    {
        try
        {
            using var fs = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete);
            using var r = new BinaryReader(fs);
            return Find(r, 0, fs.Length, "moov") is { } moov && Find(r, moov.Start, moov.End, "mvhd") is { } mvhd ? ReadMvhd(r, mvhd.Start) : null;
        }
        catch { return null; }
    }

    private static (long Start, long End)? Find(BinaryReader r, long from, long to, string type)
    {
        var pos = from;
        while (pos + 8 <= to)
        {
            r.BaseStream.Seek(pos, SeekOrigin.Begin);
            var size = (long)BigEndian(r.ReadBytes(4));
            var name = Encoding.ASCII.GetString(r.ReadBytes(4));
            var header = 8L;
            if (size == 1) { size = (long)BigEndian(r.ReadBytes(8)); header = 16; }
            else if (size == 0) size = to - pos;
            if (size < header) return null;
            if (name == type) return (pos + header, pos + size);
            pos += size;
        }
        return null;
    }

    private static TimeSpan? ReadMvhd(BinaryReader r, long start)
    {
        r.BaseStream.Seek(start, SeekOrigin.Begin);
        var version = r.ReadByte();
        r.ReadBytes(3);
        ulong timescale, duration;
        if (version == 1) { r.ReadBytes(16); timescale = BigEndian(r.ReadBytes(4)); duration = BigEndian(r.ReadBytes(8)); }
        else { r.ReadBytes(8); timescale = BigEndian(r.ReadBytes(4)); duration = BigEndian(r.ReadBytes(4)); }
        return timescale == 0 ? null : TimeSpan.FromSeconds(duration / (double)timescale);
    }

    private static ulong BigEndian(byte[] b)
    {
        ulong v = 0;
        foreach (var x in b) v = (v << 8) | x;
        return v;
    }
}
