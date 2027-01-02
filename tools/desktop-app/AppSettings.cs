using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace MindCollector.Desktop;

/// <summary>
/// Everything the app remembers, in %APPDATA%\MindCollector Desktop\settings.json. Kept apart from
/// the developer's PowerShell app (%APPDATA%\MindCollector) so the two never share state on one PC.
/// The website key is stored encrypted for this Windows user (DPAPI), never as plain text.
/// </summary>
public sealed class AppSettings
{
    /// <summary>MINDCOLLECTOR_DATA moves it elsewhere, so a test run never touches a real install.</summary>
    public static readonly string Dir = Environment.GetEnvironmentVariable("MINDCOLLECTOR_DATA") is { Length: > 0 } custom
        ? custom
        : Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ApplicationData), "MindCollector Desktop");

    private static readonly string FilePath = Path.Combine(Dir, "settings.json");

    public string ServerUrl { get; set; } = "https://mindcollector.com";
    public string? KeyProtected { get; set; }
    public string? WowLogsDir { get; set; }
    public string? MoveTo { get; set; }
    public bool MoveLogs { get; set; } = true;

    /// <summary>
    /// Logs written before this are never sent (2026-10-12): set to two weeks before the first sync,
    /// so a new player's first connect sends their recent games, not months of them at once to a
    /// one-core server. Kept, so a later re-send (a new measure version) skips the same old logs.
    /// </summary>
    public DateTime? SendSince { get; set; }

    /// <summary>The measure version the server reported last; a higher one re-sends every kept log.</summary>
    public int ServerVersion { get; set; }

    /// <summary>Record each arena game with OBS (Recorder). Off until the player turns it on.</summary>
    public bool RecordGames { get; set; }

    /// <summary>
    /// Save each PvP fight in WoW Forever from OBS's replay buffer (ForeverRecorder, 2026-11-06). Off
    /// until the player turns it on.
    /// </summary>
    public bool RecordForever { get; set; }

    /// <summary>
    /// Record WoW with the app's own OBS scene, a Game Capture of the game, when the player's scene
    /// is only a screen capture (ObsSetup.UseWowSceneAsync, 2026-11-08). On unless turned off.
    /// </summary>
    public bool ObsGameCapture { get; set; } = true;

    /// <summary>
    /// The player's own OBS scene while the app's WoW scene is showing; null when nothing is owed back.
    /// Kept on disk so an app closed mid-recording (Windows shutting down, 2026-11-08) still puts it
    /// back the next time it stops recording, instead of OBS staying on the app's scene for good.
    /// </summary>
    public string? ObsSceneToRestore { get; set; }

    /// <summary>
    /// The sound in recordings made with the app's WoW scene (2026-11-12): "wow", WoW's own sound only
    /// (the Game Capture captures the game's audio and OBS's Desktop Audio is muted while recording, so
    /// voice chat and music aren't in it), or "everything", Desktop Audio as the player has it.
    /// </summary>
    public string RecordSound { get; set; } = "wow";

    /// <summary>OBS audio sources the app muted for a WoW-only recording, to unmute afterwards (even after a crash).</summary>
    public List<string>? ObsMutedForWow { get; set; }

    /// <summary>The app turned on game audio on the capture it added to the player's own scene, to turn off afterwards (0.6.30).</summary>
    public bool ObsOwnCaptureAudio { get; set; }

    /// <summary>
    /// The games that are on (0.8.0, Games). Empty: a new player who hasn't picked yet. Null only in a file from
    /// before 0.8.0, which Load fills in with what that player was using. Always replaced whole, never changed
    /// in place: the recorders read it from their own threads.
    /// </summary>
    public List<string>? Games { get; set; }

    public bool Plays(string game) => Games?.Contains(game) == true;

    /// <summary>The game last open, by its id (null before 0.8.0 for Midnight): the switch at the top of the menu.</summary>
    public string? Section { get; set; }

    /// <summary>StarCraft II's Accounts folder, where it saves replays (Replays); found by Replays.Detect when empty.</summary>
    public string? Sc2Dir { get; set; }

    /// <summary>Open a StarCraft II game's review by itself when the game ends. On unless turned off.</summary>
    public bool Sc2OpenNew { get; set; } = true;

    /// <summary>
    /// Install the Observer addon in WoW Forever (2026-11-09): it remembers what you look at (items,
    /// auction prices, talents) for the Looked at pages. On unless turned off. (It carried /ask until
    /// 2026-11-27; the AskOn, AskClaude, ClaudePath and AskModel settings went with it, and an old
    /// settings.json's values for them are ignored.)
    /// </summary>
    public bool ForeverObserver { get; set; } = true;

    /// <summary>
    /// Send each Forever auction house scan to the website and write everyone's prices back into the
    /// Observer addon (MarketShare, 2026-11-12). On unless turned off (Chriso's call): only the scan
    /// is sent, prices, listing counts and time left, never what the player looked at or sold.
    /// Everyone's prices come back either way.
    /// </summary>
    public bool ShareScans { get; set; } = true;

    /// <summary>
    /// Send the combat log lines of each saved Forever game (the piece ForeverLogKeeper writes into its
    /// folder) to the website, to measure and improve how fights are found (ForeverFightShare, 0.6.47).
    /// On unless turned off (Chriso's call, 2026-12-14); never video. A player who turned off sharing on
    /// Your games (users.pool_opt_out_at) is refused by the website whatever this says.
    /// </summary>
    public bool ShareForeverFights { get; set; } = true;

    /// <summary>
    /// Send the app's problems (error lines from Activity, a crash) and a daily check-in to the website
    /// (Reporter, 0.6.50), so a failure on a player's PC reaches the daily check email. On unless
    /// turned off (Chriso's call, 2026-12-24); never anything from the games, files or screen.
    /// </summary>
    public bool ReportProblems { get; set; } = true;

    /// <summary>When the last check-in reached the website (Reporter): one a day.</summary>
    public DateTime? LastCheckinUtc { get; set; }

    /// <summary>The newest version whose What's new page has been shown (WhatsNew).</summary>
    public string? WhatsNewSeen { get; set; }

    /// <summary>When a sync pass last read a round from a log (Syncer), for the check-in.</summary>
    public DateTime? LastFoundUtc { get; set; }

    /// <summary>When the website last answered a sent round (stored, skipped or refused), for the check-in.</summary>
    public DateTime? LastSentUtc { get; set; }

    /// <summary>Rounds the last pass with anything to read could not send, for the check-in.</summary>
    public int FailedRounds { get; set; }

    /// <summary>Forever's Logs folder (World of Warcraft\_forever_\Logs); found by DetectForeverLogs when empty.</summary>
    public string? ForeverLogsDir { get; set; }

    /// <summary>Forever's finished logs moved out of WoW's folder, each game's lines into its clips' folder (ForeverLogKeeper; settings.json only).</summary>
    public bool MoveForeverLogs { get; set; } = true;

    /// <summary>
    /// How much video OBS's replay buffer holds, in seconds (settings.json only): the longest fight
    /// kept whole, less the lead and the wait. 600 at 32 Mbps is about 2.4 GB of memory.
    /// </summary>
    public int ForeverBufferSeconds { get; set; } = 600;

    /// <summary>Kept before a fight's first hit, in seconds (a slider in Settings, 0-120); the clip is cut to this.</summary>
    public int ForeverLeadSeconds { get; set; } = 60;

    /// <summary>Kept after a fight's last hit, in seconds (a slider in Settings, 0-60).</summary>
    public int ForeverTailSeconds { get; set; } = 8;

    /// <summary>Where the videos go; empty means beside the moved logs (DefaultVideosDir).</summary>
    public string? VideosDir { get; set; }

    /// <summary>The most the app's own videos may take, in GB; past it the oldest go. 0 keeps them all.</summary>
    public int VideoLimitGb { get; set; } = 100;

    /// <summary>Ctrl+Shift+M, from anywhere (WoW included), marks the moment in the game being played.</summary>
    public bool MarkHotkey { get; set; } = true;

    /// <summary>The character the Games list shows; empty shows every character's games.</summary>
    public string? Character { get; set; }

    /// <summary>Notes and marks written in the app, newest last: waiting to be sent, and the recent ones shown on "This game".</summary>
    public List<AppNote> Notes { get; set; } = [];

    /// <summary>Whether the developer app's notes.json has been brought over (once).</summary>
    public bool DevNotesImported { get; set; }

    /// <summary>
    /// Developer mode (settings.json only, 2026-10-25): a copy of this project, whose local archive and
    /// database are kept up to date after each game, the job the developer app used to do. Null for
    /// every player. See README, "Developer mode".
    /// </summary>
    public string? LocalSyncDir { get; set; }

    /// <summary>Developer mode: the local user whose Watch pages are rebuilt after a game (`wow:watch-page --user=`).</summary>
    public int? LocalSyncUser { get; set; }

    /// <summary>Developer mode: logs last written before this are left alone (they were synced by the developer app).</summary>
    public DateTime? LocalSyncSince { get; set; }

    /// <summary>Held while the settings are written or the notes changed: the sync thread and the window both do both.</summary>
    [JsonIgnore]
    public readonly object Gate = new();

    /// <summary>A "videos" folder next to the moved logs, so a player's games and their videos sit together.</summary>
    public static string DefaultVideosDir(AppSettings s) =>
        Path.Combine(Path.GetDirectoryName((s.MoveTo ?? "").TrimEnd('\\', '/')) is { Length: > 0 } parent
            ? parent
            : Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.MyDocuments), "MindCollector"), "videos");

    /// <summary>Per log file (full path): how far it has been read and sent.</summary>
    public Dictionary<string, FileProgress> Files { get; set; } = new(StringComparer.OrdinalIgnoreCase);

    [JsonIgnore]
    public string? Key
    {
        get
        {
            if (string.IsNullOrEmpty(KeyProtected)) return null;
            try
            {
                var bytes = ProtectedData.Unprotect(Convert.FromBase64String(KeyProtected), null, DataProtectionScope.CurrentUser);
                return Encoding.UTF8.GetString(bytes);
            }
            catch { return null; }
        }
        set
        {
            KeyProtected = string.IsNullOrWhiteSpace(value)
                ? null
                : Convert.ToBase64String(ProtectedData.Protect(Encoding.UTF8.GetBytes(value.Trim()), null, DataProtectionScope.CurrentUser));
        }
    }

    /// <summary>Whether this Windows user has run the app before (the Store build's first run goes straight to Connect).</summary>
    public static bool Exists() => File.Exists(FilePath);

    public static AppSettings Load()
    {
        AppSettings s;
        var isNew = !File.Exists(FilePath);
        try
        {
            s = File.Exists(FilePath)
                ? JsonSerializer.Deserialize<AppSettings>(File.ReadAllText(FilePath)) ?? new AppSettings()
                : new AppSettings();
        }
        catch { s = new AppSettings(); }

        s.Files = new Dictionary<string, FileProgress>(s.Files, StringComparer.OrdinalIgnoreCase);
        if (isNew) s.Games = [];
        else if (s.Games != null) s.Games = MindCollector.Desktop.Games.Known(s.Games);
        // Someone who doesn't play Midnight has no WoW to look for, and the search goes through every drive.
        if (s.Games == null || s.Plays(MindCollector.Desktop.Games.Wow)) s.WowLogsDir ??= DetectWowLogs();
        s.Games ??= MindCollector.Desktop.Games.Before(s);
        s.MoveTo ??= Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.MyDocuments), "MindCollector", "wow-logs");
        return s;
    }

    public void Save()
    {
        lock (Gate)
        {
            Directory.CreateDirectory(Dir);
            var tmp = FilePath + ".tmp";
            File.WriteAllText(tmp, JsonSerializer.Serialize(this, new JsonSerializerOptions { WriteIndented = true }));
            File.Move(tmp, FilePath, overwrite: true);
        }
    }

    /// <summary>
    /// Where WoW is, found without asking (0.6.1, 2026-10-26: a player in China connected and the app
    /// found no WoW, so it never read a log; it had looked in two registry keys and six folders, once).
    /// In order: the running game itself, every uninstall entry naming WoW (any registry view, this
    /// user too, 魔兽世界 as well), Battle.net's own list of installed games, the usual folders, then
    /// every drive at the top and one folder down. The player can still choose it in Settings.
    /// </summary>
    public static string? DetectWowLogs()
    {
        foreach (var retail in WowRegistry.RunningRetail().Concat(WowRegistry.RetailFolders()).Concat(WowRegistry.BattleNetFolders()))
        {
            if (!Directory.Exists(retail)) continue;
            var logs = Path.Combine(retail, "Logs");
            try { Directory.CreateDirectory(logs); } catch { continue; }
            return logs;
        }
        return DetectWowLogsOld() ?? WowRegistry.DriveScan();
    }

    /// <summary>
    /// WoW Forever's Logs folder (2026-11-06): the running Forever game, then a _forever_ folder beside
    /// the retail one or wherever Battle.net and the registry say WoW is. Forever installs into the
    /// same World of Warcraft folder as retail (C:\World of Warcraft\_forever_ on Chriso's PC).
    /// </summary>
    public static string? DetectForeverLogs(string? retailLogs)
    {
        var games = WowRegistry.RunningForever().ToList();
        if (!string.IsNullOrEmpty(retailLogs) && Directory.GetParent(retailLogs.TrimEnd('\\', '/'))?.Parent is { } root)
            games.Add(Path.Combine(root.FullName, "_forever_"));
        foreach (var retail in WowRegistry.RetailFolders().Concat(WowRegistry.BattleNetFolders()))
            if (Directory.GetParent(retail) is { } r) games.Add(Path.Combine(r.FullName, "_forever_"));
        foreach (var game in games.Distinct(StringComparer.OrdinalIgnoreCase))
        {
            if (!File.Exists(Path.Combine(game, "Wow.exe"))) continue;
            var logs = Path.Combine(game, "Logs");
            try { Directory.CreateDirectory(logs); return logs; } catch { }
        }
        return null;
    }

    private static string? DetectWowLogsOld()
    {
        // Where Battle.net says WoW is (2026-10-11): finds a game on any drive, not only the usual
        // folders below. The Logs folder appears the first time WoW writes a log, so it is made here
        // when missing; WoW writes into it as it would have.
        foreach (var retail in WowRegistry.RetailFolders())
        {
            if (!Directory.Exists(retail)) continue;
            var logs = Path.Combine(retail, "Logs");
            try { Directory.CreateDirectory(logs); } catch { continue; }
            return logs;
        }

        string[] roots =
        [
            @"C:\Program Files (x86)\World of Warcraft",
            @"C:\Program Files\World of Warcraft",
            @"C:\World of Warcraft",
            @"D:\World of Warcraft",
            @"D:\Games\World of Warcraft",
            @"E:\World of Warcraft",
        ];
        foreach (var root in roots)
        {
            var logs = Path.Combine(root, "_retail_", "Logs");
            if (Directory.Exists(logs)) return logs;
        }
        return null;
    }
}

/// <summary>WoW's _retail_ folder as Battle.net records it in the registry.</summary>
internal static class WowRegistry
{
    /// <summary>
    /// The running game's own folder: wherever and however WoW is installed. Not WoW Forever's
    /// (2026-11-06): its exe is Wow.exe too, in _forever_, and taking it would point the arena sync
    /// at Forever's logs and put the arena addon into Forever.
    /// </summary>
    public static IEnumerable<string> RunningRetail() => RunningGames().Where(d => !IsForever(d)).ToList();

    /// <summary>The running WoW Forever's folder (…\World of Warcraft\_forever_), if it is running.</summary>
    public static IEnumerable<string> RunningForever() => RunningGames().Where(IsForever).ToList();

    private static bool IsForever(string dir) => Path.GetFileName(dir.TrimEnd('\\', '/')).Equals("_forever_", StringComparison.OrdinalIgnoreCase);

    private static List<string> RunningGames()
    {
        var found = new List<string>();
        foreach (var name in new[] { "Wow", "WowT", "WowB" })
        {
            foreach (var p in System.Diagnostics.Process.GetProcessesByName(name))
            {
                try { if (p.MainModule?.FileName is { } exe && Path.GetDirectoryName(exe) is { } dir) found.Add(dir); }
                catch { /* another user's process, or no access: skip it */ }
                finally { p.Dispose(); }
            }
        }
        return found;
    }

    /// <summary>
    /// Battle.net's list of installed games (ProgramData\Battle.net\Agent\product.db): each game's
    /// folder is in it as plain text, so any path naming World of Warcraft is taken.
    /// </summary>
    public static IEnumerable<string> BattleNetFolders()
    {
        var found = new List<string>();
        try
        {
            var db = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "Battle.net", "Agent", "product.db");
            if (!File.Exists(db)) return found;
            var text = System.Text.Encoding.UTF8.GetString(File.ReadAllBytes(db));
            foreach (System.Text.RegularExpressions.Match m in System.Text.RegularExpressions.Regex.Matches(text, @"[A-Za-z]:[\\/][^\x00-\x1f""<>|]*?World of Warcraft"))
                found.Add(Path.Combine(m.Value.Replace('/', '\\'), "_retail_"));
        }
        catch { }
        return found.Distinct(StringComparer.OrdinalIgnoreCase).ToList();
    }

    /// <summary>Every fixed drive, at the top and one folder down, for "World of Warcraft\_retail_\Logs".</summary>
    public static string? DriveScan()
    {
        try
        {
            foreach (var drive in DriveInfo.GetDrives().Where(d => d.DriveType == DriveType.Fixed && d.IsReady))
            {
                var roots = new List<string> { drive.RootDirectory.FullName };
                try { roots.AddRange(Directory.GetDirectories(drive.RootDirectory.FullName).Where(d => !Path.GetFileName(d).StartsWith('$'))); } catch { }
                foreach (var root in roots)
                {
                    var retail = Path.Combine(root, "World of Warcraft", "_retail_");
                    if (!Directory.Exists(retail)) continue;
                    var logs = Path.Combine(retail, "Logs");
                    try { Directory.CreateDirectory(logs); return logs; } catch { }
                }
            }
        }
        catch { }
        return null;
    }

    public static IEnumerable<string> RetailFolders()
    {
        var values = new List<string?>();
        foreach (var (hive, view) in new[]
        {
            (Microsoft.Win32.RegistryHive.LocalMachine, Microsoft.Win32.RegistryView.Registry32),
            (Microsoft.Win32.RegistryHive.LocalMachine, Microsoft.Win32.RegistryView.Registry64),
            (Microsoft.Win32.RegistryHive.CurrentUser, Microsoft.Win32.RegistryView.Default),
        })
        {
            try
            {
                using var key = Microsoft.Win32.RegistryKey.OpenBaseKey(hive, view);
                values.Add(key.OpenSubKey(@"SOFTWARE\Blizzard Entertainment\World of Warcraft")?.GetValue("InstallPath") as string);
                // Every uninstall entry naming WoW, whatever its key is called (a localised Battle.net
                // names it 魔兽世界, and the key is not always "World of Warcraft").
                using var uninstall = key.OpenSubKey(@"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall");
                foreach (var sub in uninstall?.GetSubKeyNames() ?? [])
                {
                    using var app = uninstall!.OpenSubKey(sub);
                    var name = app?.GetValue("DisplayName") as string ?? sub;
                    if (name.Contains("World of Warcraft", StringComparison.OrdinalIgnoreCase) || name.Contains("魔兽世界") || name.Contains("魔獸世界"))
                        values.Add(app?.GetValue("InstallLocation") as string);
                }
            }
            catch { }
        }
        foreach (var v in values)
        {
            if (string.IsNullOrWhiteSpace(v)) continue;
            var path = v.Trim().TrimEnd('\\', '/');
            yield return Path.GetFileName(path).Equals("_retail_", StringComparison.OrdinalIgnoreCase) ? path : Path.Combine(path, "_retail_");
        }
    }
}

public sealed class FileProgress
{
    /// <summary>Bytes read and dealt with: everything before it is sent, or was outside any round.</summary>
    public long Offset { get; set; }

    /// <summary>Length and write time when last read, to tell whether the file has changed since.</summary>
    public long SeenLength { get; set; }
    public long SeenWriteTicks { get; set; }

    /// <summary>Developer mode: how far the local archive has read this log (`wow:ingest-combatlog`).</summary>
    public long LocalOffset { get; set; }
}

/// <summary>
/// A note or a mark written in the app. Times are this PC's wall clock as "yyyy-MM-dd HH:mm:ss",
/// the combat log's clock, which is what the website files a note by when it has no game named.
/// </summary>
public sealed class AppNote
{
    public string Id { get; set; } = Guid.NewGuid().ToString("N");

    /// <summary>note, mark (a moment, perhaps with no text yet), next (for the next game) or idea (for MindCollector).</summary>
    public string Kind { get; set; } = "note";
    public string Text { get; set; } = "";
    public string At { get; set; } = "";

    /// <summary>The round it was written in (its ARENA_MATCH_START), when the app knew it.</summary>
    public string? RoundStart { get; set; }
    public int Round { get; set; }

    /// <summary>A past game it was written on (the website's lobby id), when it was.</summary>
    public string? Lobby { get; set; }

    /// <summary>The arena visit it was written in (local only): a prep-room note joins the round that follows.</summary>
    public string? Visit { get; set; }

    public bool Sent { get; set; }

    /// <summary>The website turned it down for good (a game it does not know); kept, never retried.</summary>
    public string? Refused { get; set; }
}
