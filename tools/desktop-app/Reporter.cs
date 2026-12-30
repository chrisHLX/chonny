using System.Text.Json;
using System.Text.RegularExpressions;

namespace MindCollector.Desktop;

/// <summary>
/// The app's problems and a daily check-in, to the website (0.6.50, 2026-12-24). Before this nothing on
/// a player's PC reported back, so the daily check email could not tell an app that stopped sending
/// from a player who stopped playing. Off when "Send the app's problems" is off in Settings
/// (AppSettings.ReportProblems, on by default: Chriso's call).
///
/// - A problem is an Activity line that says something went wrong (IsProblem): the same message is
///   one entry with a count. Sent at most every fifteen minutes, up to 50 kinds a batch; kept in
///   reports-pending.json when the app closes, and sent next time.
/// - A crash (an exception nothing caught) is written to crash.json as the app goes down, and sent on
///   its next start.
/// - The check-in, once a day: the app's and Windows' versions, when a round was last read from a log
///   and last answered by the website, the newest log's time, the rounds the last pass could not send.
///
/// Everything sent is scrubbed first (Scrub): no Windows user name in a path, no email address, no
/// key. The website scrubs again (AppReport::scrub) and keeps reports 90 days.
/// </summary>
public sealed class Reporter
{
    private sealed class Entry
    {
        public string Kind { get; set; } = "error";
        public string Message { get; set; } = "";
        public int Count { get; set; }
        public DateTime First { get; set; }
        public DateTime Last { get; set; }
    }

    private static readonly TimeSpan Every = TimeSpan.FromMinutes(15);
    private const int MaxKinds = 50;
    private static string PendingFile => Path.Combine(AppSettings.Dir, "reports-pending.json");
    private static string CrashFile => Path.Combine(AppSettings.Dir, "crash.json");

    private readonly object _gate = new();
    private readonly Dictionary<string, Entry> _pending = [];
    private readonly AppSettings _settings;
    private readonly DateTime _started = DateTime.UtcNow;
    private DateTime _lastSend = DateTime.MinValue;
    private bool _sending;

    public Reporter(AppSettings settings)
    {
        _settings = settings;
        try
        {
            if (File.Exists(PendingFile))
            {
                foreach (var e in JsonSerializer.Deserialize<List<Entry>>(File.ReadAllText(PendingFile)) ?? [])
                    _pending[e.Kind + "|" + e.Message] = e;
                File.Delete(PendingFile);
            }
        }
        catch { }
    }

    private static readonly Regex Problem = new(
        @"^\s*(Could not|Couldn't|Error:|A round was (refused|not taken)|The website refused|WoW's Logs folder was not found)|the cut failed",
        RegexOptions.IgnoreCase | RegexOptions.Compiled);

    /// <summary>An Activity line that says something went wrong. Developer mode's local archive is left out.</summary>
    public static bool IsProblem(string text) =>
        Problem.IsMatch(text) && !text.StartsWith("Local archive", StringComparison.Ordinal);

    /// <summary>Every Activity line comes here (MainForm.Log, any thread); only problems are kept.</summary>
    public void Note(string text)
    {
        if (!_settings.ReportProblems || !IsProblem(text)) return;
        Add("error", Scrub(text), 1, DateTime.UtcNow, DateTime.UtcNow);
    }

    private void Add(string kind, string message, int count, DateTime first, DateTime last)
    {
        if (message == "") return;
        lock (_gate)
        {
            var key = kind + "|" + message;
            if (!_pending.TryGetValue(key, out var e))
            {
                if (_pending.Count >= MaxKinds) return;
                _pending[key] = e = new Entry { Kind = kind, Message = message, First = first };
            }
            e.Count += count;
            // a batch that could not be sent comes back after newer ones were counted
            if (first < e.First) e.First = first;
            if (last > e.Last) e.Last = last;
        }
    }

    /// <summary>The first of the app's own methods in an exception's trace, to say where in a one-line report; null when there is none.</summary>
    public static string? InOurCode(Exception e) =>
        Regex.Match(e.StackTrace ?? "", @"MindCollector\.Desktop\.([\w.]+)") is { Success: true } m ? m.Groups[1].Value : null;

    /// <summary>As the app goes down with an exception nothing caught: kept for the next start.</summary>
    public static void WriteCrash(Exception e)
    {
        try
        {
            Directory.CreateDirectory(AppSettings.Dir);
            var frames = (e.StackTrace ?? "").Split('\n').Select(l => Regex.Replace(l.Trim(), @" in .*?:line \d+$", "")).Where(l => l != "").Take(8);
            var text = $"{e.GetType().FullName}: {e.Message}\n{string.Join("\n", frames)}";
            if (e.InnerException is { } inner) text += $"\nInner: {inner.GetType().FullName}: {inner.Message}";
            File.WriteAllText(CrashFile, JsonSerializer.Serialize(new { message = Scrub(text), at = DateTime.UtcNow }));
        }
        catch { }
    }

    /// <summary>Closing: what is not sent yet waits in a file for the next start.</summary>
    public void SaveForLater()
    {
        try
        {
            List<Entry> left;
            lock (_gate) left = [.. _pending.Values];
            if (left.Count > 0 && _settings.ReportProblems) File.WriteAllText(PendingFile, JsonSerializer.Serialize(left));
        }
        catch { }
    }

    /// <summary>
    /// Each ten-second tick: sends when a crash waits, a batch is due, or the check-in is. `now`
    /// (`--report-once`) sends what there is and the check-in straight away.
    /// </summary>
    public async Task<bool> TickAsync(CancellationToken ct, bool now = false)
    {
        if (_sending) return false;
        var key = _settings.Key;
        if (!_settings.ReportProblems)
        {
            lock (_gate) _pending.Clear();
            try { File.Delete(CrashFile); } catch { }
            return false;
        }
        if (string.IsNullOrEmpty(key)) return false;

        var force = now;
        var at = DateTime.UtcNow;
        (string Message, DateTime At)? crash = null;
        try
        {
            if (File.Exists(CrashFile))
            {
                using var doc = JsonDocument.Parse(File.ReadAllText(CrashFile));
                crash = (doc.RootElement.GetProperty("message").GetString() ?? "", doc.RootElement.GetProperty("at").GetDateTime());
            }
        }
        catch { try { File.Delete(CrashFile); } catch { } }

        // The check-in waits a minute after the start, so the first sync pass has run.
        var checkin = force || (at - _started > TimeSpan.FromMinutes(1) && (_settings.LastCheckinUtc is not { } c || at - c > TimeSpan.FromHours(23)));
        List<Entry> batch;
        lock (_gate)
        {
            batch = _pending.Count > 0 && (force || at - _lastSend >= Every) ? [.. _pending.Values] : [];
            if (batch.Count > 0) _pending.Clear();
        }
        if (crash == null && !checkin && batch.Count == 0) return false;

        var problems = batch.Select(e => (object)new { kind = e.Kind, message = e.Message, count = e.Count, first = Utc(e.First), last = Utc(e.Last) }).ToList();
        if (crash is { } x) problems.Add(new { kind = "crash", message = x.Message, count = 1, first = Utc(x.At), last = Utc(x.At) });
        var report = new
        {
            appVersion = Application.ProductVersion.Split('+')[0],
            os = Environment.OSVersion.VersionString,
            problems,
            checkin = checkin ? new
            {
                startedAt = Utc(_started),
                lastFound = Utc(_settings.LastFoundUtc),
                lastSent = Utc(_settings.LastSentUtc),
                newestLog = Utc(NewestLog()),
                failedRounds = _settings.FailedRounds,
                // Only a question for someone who plays Midnight; null otherwise.
                logsFolder = _settings.Plays(Games.Wow) ? !string.IsNullOrEmpty(_settings.WowLogsDir) && Directory.Exists(_settings.WowLogsDir) : (bool?)null,
                games = _settings.Games ?? [],
            } : null,
        };

        _sending = true;
        var taken = false;
        try
        {
            using var api = new ApiClient(_settings.ServerUrl, key);
            taken = await api.ReportAsync(report, ct);
        }
        catch { }
        finally
        {
            _sending = false;
            _lastSend = at;
        }
        if (taken)
        {
            if (crash != null) try { File.Delete(CrashFile); } catch { }
            if (checkin)
            {
                _settings.LastCheckinUtc = at;
                _settings.Save();
            }
        }
        else
        {
            // Not reached (no connection, the server down): kept for the next batch.
            foreach (var e in batch) Add(e.Kind, e.Message, e.Count, e.First, e.Last);
        }
        return taken;
    }

    private DateTime? NewestLog()
    {
        try
        {
            if (string.IsNullOrEmpty(_settings.WowLogsDir) || !Directory.Exists(_settings.WowLogsDir)) return null;
            return new DirectoryInfo(_settings.WowLogsDir).GetFiles("WoWCombatLog*.txt").Select(f => (DateTime?)f.LastWriteTimeUtc).Max();
        }
        catch { return null; }
    }

    private static string? Utc(DateTime? t) => t is { } v ? v.ToUniversalTime().ToString("yyyy-MM-dd HH:mm:ss") : null;

    private static readonly string Profile = Environment.GetFolderPath(Environment.SpecialFolder.UserProfile);

    /// <summary>No Windows user name, email address or key leaves the PC in a report.</summary>
    public static string Scrub(string text)
    {
        if (Profile.Length > 3) text = text.Replace(Profile, "%USERPROFILE%", StringComparison.OrdinalIgnoreCase);
        text = Regex.Replace(text, @"([A-Za-z]:[\\/](?:Users|Documents and Settings)[\\/])[^\\/:*?""<>|\r\n]+", "$1…", RegexOptions.IgnoreCase);
        text = Regex.Replace(text, @"[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}", "[email]", RegexOptions.IgnoreCase);
        text = Regex.Replace(text, @"([?&](?:key|api_key|token|access_token)=)[^&\s""]+", "$1[hidden]", RegexOptions.IgnoreCase);
        text = Regex.Replace(text, @"\b(Bearer\s+)\S+", "$1[hidden]", RegexOptions.IgnoreCase);
        text = Regex.Replace(text, @"\b[A-Za-z0-9_-]{40,}\b", "[hidden]");
        text = text.Trim();
        return text.Length > 1000 ? text[..1000] : text;
    }
}
